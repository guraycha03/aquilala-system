<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * One place that decides whether a product belongs in a cost quotation.
 *
 * The product page button, the quotation form, the AJAX product list, the
 * saved-quotation validation and the calculation engine all read this same
 * rule. A product is quotable only when it is an active, in-stock agricultural
 * input that is linked to at least one crop and one season.
 */
class QuotableProductService
{
    /**
     * Top-level category groups allowed in a cost quotation.
     *
     * Packaging, storage, tools and machinery are deliberately excluded: they
     * are not per-hectare farm inputs and the engine has no meaningful rate
     * for them.
     */
    public const CATEGORIES = [
        'Seeds and Planting Materials',
        'Seeds',
        'Fertilizer',
        'Fertilizers',
        'Crop Protection',
        'Soil Amendments',
        'Irrigation',
    ];

    public function isQuotable(Product $product): bool
    {
        return $this->reason($product) === null;
    }

    /**
     * Human-readable reason the product cannot be quoted, or null when it can.
     */
    public function reason(Product $product): ?string
    {
        if ($product->trashed()) {
            return 'Archived product';
        }

        if ($product->status === 'out_of_stock' || (float) $product->stock_quantity <= 0) {
            return 'Out of stock';
        }

        if ($product->status === 'discontinued') {
            return 'Discontinued product';
        }

        if ($product->status !== 'active') {
            return 'Not active';
        }

        $group = $product->top_category_group;
        if (in_array($group, self::CATEGORIES, true) === false) {
            return 'Not a cost-quotation input';
        }

        if ($this->cropsFor($product) === []) {
            return 'No crops linked to this product';
        }

        if ($this->compatibleCropsFor($product) === []) {
            return 'No compatible crop and season configured';
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    public function cropsFor(Product $product): array
    {
        $product->loadMissing(['cropTypes', 'decisionFormulas']);

        $tagged = $product->cropTypes
            ->pluck('crop_type')
            ->map(fn ($name) => self::normalizeCrop($name))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($tagged !== []) {
            return $tagged;
        }

        return $product->decisionFormulas
            ->pluck('crop_type')
            ->map(fn ($name) => self::normalizeCrop($name))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return array<int, string> wet/dry only
     */
    public function seasonsFor(Product $product, array $crops = []): array
    {
        $product->loadMissing('decisionFormulas');

        $formulas = $product->decisionFormulas;
        if ($crops !== []) {
            $normalized = array_map(fn ($crop) => self::normalizeCrop($crop), $crops);
            $formulas = $formulas->filter(
                fn ($formula) => in_array(self::normalizeCrop($formula->crop_type), $normalized, true)
            );
        }

        $formulaSeasons = $formulas->pluck('season')
            ->filter(fn ($season) => in_array($season, ['wet', 'dry'], true))
            ->unique()
            ->values()
            ->all();

        $recommended = $product->recommended_season;
        $recommendedSeasons = match ($recommended) {
            'both' => ['wet', 'dry'],
            'wet', 'dry' => [$recommended],
            default => $formulaSeasons,
        };

        // A formula is the source of truth for seasons when one exists for
        // these crops. The product-level season is an additional restriction,
        // not permission to use a formula in a different season.
        $seasons = $formulaSeasons === []
            ? $recommendedSeasons
            : array_values(array_intersect($formulaSeasons, $recommendedSeasons));

        return array_values(array_intersect(['wet', 'dry'], $seasons));
    }

    /**
     * Crop tags are only useful when that crop and product share at least one
     * valid planting season.
     *
     * @return array<int, string>
     */
    public function compatibleCropsFor(Product $product): array
    {
        $library = app(CropLibraryService::class);

        return array_values(array_filter(
            $this->cropsFor($product),
            function (string $crop) use ($product, $library): bool {
                $seasons = $this->seasonsFor($product, [$crop]);
                $cropSeasons = $library->forName($crop)['seasons'] ?? ['wet', 'dry'];

                return array_intersect($seasons, $cropSeasons) !== [];
            }
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function contextFor(Product $product): array
    {
        $reason = $this->reason($product);
        $crops = $reason === null ? $this->compatibleCropsFor($product) : [];
        $seasonsByCrop = [];
        foreach ($crops as $crop) {
            $librarySeasons = app(CropLibraryService::class)->forName($crop)['seasons'] ?? ['wet', 'dry'];
            $seasonsByCrop[$crop] = array_values(array_intersect(
                $this->seasonsFor($product, [$crop]),
                $librarySeasons
            ));
        }

        return [
            'id' => (int) $product->id,
            'name' => $product->display_name,
            'category' => $product->category_display_name,
            'quotable' => $reason === null,
            'reason' => $reason,
            'crops' => $crops,
            'seasons' => array_values(array_unique(array_merge(...array_values($seasonsByCrop ?: [[]])))),
            'seasons_by_crop' => $seasonsByCrop,
        ];
    }

    /**
     * Product details for the quotation form selector.
     *
     * @return array<string, mixed>
     */
    public function selectionOptionFor(Product $product): array
    {
        $context = $this->contextFor($product);
        $product->loadMissing('cropVarieties');
        $varietiesByCrop = $product->cropVarieties
            ->groupBy(fn ($tag) => self::normalizeCrop($tag->crop_type))
            ->map(fn ($tags) => $tags->pluck('variety_key')->unique()->values()->all())
            ->all();

        return [
            'id' => (int) $product->id,
            'name' => $product->display_name,
            'sku' => $product->sku,
            'price' => $product->price,
            'price_unit' => $product->price_unit,
            'stock_quantity' => $product->stock_quantity,
            'stock_unit' => $product->stock_unit,
            'brand' => $product->brand,
            'category' => $product->category_display_name,
            'in_stock' => $product->stock_quantity > 0,
            'crops' => $context['crops'],
            'seasons_by_crop' => $context['seasons_by_crop'],
            'variety_restricted_by_crop' => app(ProductVarietyService::class)->isSeedProduct($product)
                ? array_fill_keys(array_keys($varietiesByCrop), true)
                : [],
            'varieties_by_crop' => $varietiesByCrop,
        ];
    }

    /**
     * @param  Collection<int, Product>|array<int, Product>  $products
     * @return array<int, Product>
     */
    public function filterQuotable($products): array
    {
        return collect($products)
            ->filter(fn (Product $product) => $this->isQuotable($product))
            ->values()
            ->all();
    }

    public function isCompatible(
        Product $product,
        string $cropType,
        string $season,
        ?string $varietyKey = null
    ): bool {
        if ($this->isQuotable($product) === false) {
            return false;
        }

        $crop = self::normalizeCrop($cropType);
        $crops = array_map(fn ($name) => self::normalizeCrop($name), $this->compatibleCropsFor($product));
        if (in_array($crop, $crops, true) === false) {
            return false;
        }

        $librarySeasons = app(CropLibraryService::class)->forName($crop)['seasons'] ?? ['wet', 'dry'];

        return in_array($season, $this->seasonsFor($product, [$crop]), true) === true
            && in_array($season, $librarySeasons, true) === true
            && app(ProductVarietyService::class)->supports($product, $crop, $varietyKey);
    }

    public static function normalizeCrop(?string $crop): string
    {
        return ucwords(strtolower(trim((string) $crop)));
    }
}
