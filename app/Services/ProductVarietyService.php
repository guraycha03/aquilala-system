<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;

class ProductVarietyService
{
    public const CATEGORIES = [
        'Seeds',
        'Seeds and Planting Materials',
    ];

    public function isSeedCategory(?Category $category): bool
    {
        $group = $category?->parent?->name ?? $category?->name;

        return in_array($group, self::CATEGORIES, true) === true;
    }

    public function isSeedProduct(Product $product): bool
    {
        $category = $product->relationLoaded('category') === true
            ? $product->getRelation('category')
            : $product->category()->with('parent')->first();

        return $this->isSeedCategory($category);
    }

    public function supports(Product $product, string $cropType, ?string $varietyKey): bool
    {
        if ($varietyKey === null || $this->isSeedProduct($product) === false) {
            return true;
        }

        $product->loadMissing('cropVarieties');
        $crop = QuotableProductService::normalizeCrop($cropType);
        $supportedKeys = $product->cropVarieties
            ->filter(fn ($tag) => QuotableProductService::normalizeCrop($tag->crop_type) === $crop)
            ->pluck('variety_key')
            ->unique()
            ->values()
            ->all();

        // No variety tags means the seed is not limited to specific varieties.
        return $supportedKeys === [] || in_array($varietyKey, $supportedKeys, true) === true;
    }

    /**
     * Normalize saved variety selections and discard varieties for unselected crops.
     *
     * @return array<int, array{crop_type: string, variety_key: string}>
     */
    public function normalizeSelections(array $selections, array $selectedCrops, ?Category $category): array
    {
        if ($this->isSeedCategory($category) === false) {
            return [];
        }

        $library = app(CropLibraryService::class);
        $tags = [];
        foreach ($selections as $cropName => $varietyKeys) {
            $crop = $library->forName((string) $cropName)['name'] ?? null;
            if ($crop === null || in_array($crop, $selectedCrops, true) === false || is_array($varietyKeys) === false) {
                continue;
            }

            $validKeys = collect($library->varietiesFor($crop))
                ->pluck('key')
                ->reject(fn ($key) => $key === CropLibraryService::GENERAL_VARIETY_KEY)
                ->all();

            foreach (array_unique($varietyKeys) as $key) {
                if (is_string($key) === true && in_array($key, $validKeys, true) === true) {
                    $tags[] = ['crop_type' => $crop, 'variety_key' => $key];
                }
            }
        }

        return $tags;
    }

    /**
     * Return field-level validation errors for product variety selections.
     *
     * @return array<string, string>
     */
    public function selectionErrors(array $selections, array $selectedCrops, ?Category $category): array
    {
        if ($selections === []) {
            return [];
        }

        $errors = [];
        if ($this->isSeedCategory($category) === false) {
            return ['crop_varieties' => 'Only seeds and planting products can have variety restrictions.'];
        }

        $library = app(CropLibraryService::class);
        foreach ($selections as $cropName => $varietyKeys) {
            $crop = $library->forName((string) $cropName)['name'] ?? null;
            if ($crop === null || in_array($crop, $selectedCrops, true) === false) {
                $errors["crop_varieties.{$cropName}"] = 'Choose varieties only for crops selected above.';

                continue;
            }
            if (is_array($varietyKeys) === false) {
                $errors["crop_varieties.{$cropName}"] = 'Select valid varieties for this crop.';

                continue;
            }

            $validKeys = collect($library->varietiesFor($crop))
                ->pluck('key')
                ->reject(fn ($key) => $key === CropLibraryService::GENERAL_VARIETY_KEY)
                ->all();
            foreach ($varietyKeys as $key) {
                if (is_string($key) === false || in_array($key, $validKeys, true) === false) {
                    $errors["crop_varieties.{$cropName}"] = 'Select varieties from the crop library.';

                    break;
                }
            }
        }

        return $errors;
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function optionsByCrop(array $cropNames): array
    {
        $library = app(CropLibraryService::class);

        return collect($cropNames)
            ->mapWithKeys(fn ($crop) => [
                $crop => array_values(array_filter(
                    $library->varietiesFor($crop),
                    fn ($variety) => $variety['key'] !== CropLibraryService::GENERAL_VARIETY_KEY
                )),
            ])
            ->all();
    }
}
