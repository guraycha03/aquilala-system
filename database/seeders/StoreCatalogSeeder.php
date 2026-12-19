<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Crop;
use App\Models\DecisionFormula;
use App\Models\FertilizerDetail;
use App\Models\Product;
use App\Models\ProductApplication;
use App\Models\User;
use Illuminate\Database\Seeder;

class StoreCatalogSeeder extends Seeder
{
    /**
     * Seed the demo store owner (Maya Santos — Oakridge Farm & Feed) with a
     * realistic, current-day agricultural input catalog. Every crop-consumable
     * has DecisionFormula records so it is instantly detectable on the
     * farmer quotation page, plus optional fertilizer details and
     * application advice for richer product detail pages.
     */
    public function run(): void
    {
        $cats = Category::pluck('id', 'slug')->toArray();

        $stores = [
            [
                'email'          => 'maya@gmail.com',
                'name'           => 'Maya Santos',
                'first_name'     => 'Maya',
                'last_name'      => 'Santos',
                'prefix'         => 'OKR',
                'price_factor'   => 1.00,
                'stock_factor'   => 1.00,
                'store_name'     => 'Oakridge Farm & Feed',
                'address'        => 'Zone 1, San Francisco (Pulot)',
                'barangay'       => 'San Francisco (Pulot)',
                'city'           => 'Bulan',
                'province'       => 'Sorsogon',
                'contact_number' => '0917-123-4567',
            ],
        ];

        $catalog = $this->catalog();

        foreach ($stores as $storeDef) {
            $owner = $this->createStoreOwner($storeDef);

            foreach ($catalog as $item) {
                $this->seedProductForStore($item, $storeDef, $owner, $cats);
            }
        }

        $this->command->info(
            'Store catalog seeded: ' . count($stores) . ' stores, '
            . Product::count() . ' total products, '
            . DecisionFormula::count() . ' decision formulas.'
        );
    }

    // ─────────────────────────────────────────────────────────────
    //  HELPERS
    // ─────────────────────────────────────────────────────────────

    private function createStoreOwner(array $def): User
    {
        return User::updateOrCreate(
            ['email' => $def['email']],
            [
                'name'           => $def['name'],
                'first_name'     => $def['first_name'],
                'middle_initial' => $def['middle_initial'] ?? null,
                'last_name'      => $def['last_name'],
                'role'           => 'store_owner',
                'store_name'     => $def['store_name'],
                'address'        => $def['address'],
                'barangay'       => $def['barangay'],
                'city'           => $def['city'],
                'province'       => $def['province'],
                'contact_number' => $def['contact_number'],
            ]
        );
    }

    private function seedProductForStore(array $item, array $storeDef, User $owner, array $cats): Product
    {
        $sku   = $storeDef['prefix'] . '-' . $item['sku'];
        $price = round($item['price'] * $storeDef['price_factor'], 2);
        $stock = max(1, (int) round($item['stock_quantity'] * $storeDef['stock_factor']));

        $product = Product::updateOrCreate(
            ['sku' => $sku],
            [
                'user_id'            => $owner->id,
                'category_id'        => $cats[$item['cat_slug']] ?? null,
                'category'           => $item['category'],
                'name'               => $item['name'],
                'brand'              => $item['brand'],
                'product_type'       => $item['product_type'],
                'description'        => $item['description'],
                'package_size'       => $item['package_size'] ?? 1,
                'package_unit'       => $item['package_unit'] ?? 'piece',
                'packaging_type'     => $item['packaging_type'] ?? 'None',
                'price'              => $price,
                'price_unit'         => $item['price_unit'],
                'stock_quantity'     => $stock,
                'stock_unit'         => $item['stock_unit'],
                'reorder_threshold'  => $item['reorder_threshold'],
                'recommended_season' => $item['recommended_season'] ?? 'both',
                'status'             => 'active',
            ]
        );

        if (empty($item['npk']) === false) {
            FertilizerDetail::updateOrCreate(
                ['product_id' => $product->id],
                [
                    'nitrogen_percentage'   => $item['npk'][0],
                    'phosphorus_percentage' => $item['npk'][1],
                    'potassium_percentage'  => $item['npk'][2],
                    'form_type'             => $item['form_type'] ?? 'Granular',
                    'application_rate_min'  => $item['fert_rate_min'] ?? null,
                    'application_rate_max'  => $item['fert_rate_max'] ?? null,
                    'application_rate_unit' => $item['fert_rate_unit'] ?? 'kg/ha',
                    'application_method'    => $item['fert_method'] ?? null,
                    'application_timing'    => $item['fert_timing'] ?? null,
                ]
            );
        }

        foreach ($item['applications'] ?? [] as $app) {
            $crop = Crop::whereRaw('LOWER(name) = ?', [strtolower($app['crop'])])->first();
            ProductApplication::updateOrCreate(
                ['product_id' => $product->id, 'crop_id' => $crop?->id],
                [
                    'application_rate_min'  => $app['rate_min'],
                    'application_rate_max'  => $app['rate_max'] ?? $app['rate_min'],
                    'application_rate_unit' => $app['unit'] ?? 'kg/ha',
                    'application_method'    => $app['method'] ?? 'Broadcasting',
                    'application_timing'    => $app['timing'] ?? null,
                    'notes'                 => $app['notes'] ?? null,
                ]
            );
        }

        // DecisionFormula records are what make a product appear in
        // the farmer quotation page for a given crop + season.
        foreach ($item['formulas'] ?? [] as $f) {
            DecisionFormula::updateOrCreate(
                ['crop_type' => $f['crop'], 'season' => $f['season'], 'product_id' => $product->id],
                [
                    'rate_per_hectare' => $f['rate'],
                    'unit'             => $f['unit'],
                    'notes'            => $f['notes'] ?? null,
                ]
            );
        }

        return $product;
    }

    // ─────────────────────────────────────────────────────────────
    //  CATALOG DEFINITION (shared template, per-store SKU prefix)
    // ─────────────────────────────────────────────────────────────

    private function catalog(): array
    {
        return array_merge(
            $this->catalogFertilizers(),
            $this->catalogSeeds(),
            $this->catalogCropProtection(),
            $this->catalogTools(),
            $this->catalogFeed(),
        );
    }

    private function catalogFertilizers(): array
    {
        return [
            // FERTILIZERS & SOIL AMENDMENTS
            // ══════════════════════════════════════════════════════
            [
                'sku' => 'UREA-46-50',
                'name' => 'Urea Fertilizer (46-0-0)',
                'brand' => 'Atlas',
                'cat_slug' => 'nitrogen-fertilizer',
                'category' => 'Fertilizer',
                'product_type' => 'Fertilizer',
                'price' => 2150,
                'price_unit' => 'per sack',
                'stock_quantity' => 120,
                'stock_unit' => 'sacks',
                'package_size' => 50,
                'package_unit' => 'kg',
                'packaging_type' => 'Sack',
                'reorder_threshold' => 25,
                'recommended_season' => 'both',
                'npk' => [46, 0, 0],
                'form_type' => 'Granular',
                'fert_rate_min' => 100,
                'fert_rate_max' => 150,
                'fert_rate_unit' => 'kg/ha',
                'fert_method' => 'Split application: 50% basal + 50% top-dress',
                'fert_timing' => 'Tillering (21–30 DAT) and panicle initiation (45–50 DAT)',
                'description' => 'High-nitrogen granular fertilizer (46% N) for rapid vegetative growth. Best applied during tillering and panicle initiation of rice and corn.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 100, 'rate_max' => 150, 'unit' => 'kg/ha', 'method' => 'Split application', 'timing' => 'Tillering to panicle initiation'],
                    ['crop' => 'Corn', 'rate_min' => 120, 'rate_max' => 180, 'unit' => 'kg/ha', 'method' => 'Side-dressing', 'timing' => 'V6–V10 stage'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 3.00, 'unit' => 'Sacks'],
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 4.00, 'unit' => 'Sacks'],
                    ['crop' => 'Corn', 'season' => 'wet', 'rate' => 3.50, 'unit' => 'Sacks'],
                    ['crop' => 'Corn', 'season' => 'dry', 'rate' => 4.00, 'unit' => 'Sacks'],
                ],
            ],
            [
                'sku' => 'COMP-141414-50',
                'name' => 'Complete Fertilizer (14-14-14)',
                'brand' => 'Atlas',
                'cat_slug' => 'complete-fertilizer',
                'category' => 'Fertilizer',
                'product_type' => 'Fertilizer',
                'price' => 1780,
                'price_unit' => 'per sack',
                'stock_quantity' => 95,
                'stock_unit' => 'sacks',
                'package_size' => 50,
                'package_unit' => 'kg',
                'packaging_type' => 'Sack',
                'reorder_threshold' => 20,
                'recommended_season' => 'both',
                'npk' => [14, 14, 14],
                'form_type' => 'Granular',
                'fert_rate_min' => 200,
                'fert_rate_max' => 300,
                'fert_rate_unit' => 'kg/ha',
                'fert_method' => 'Broadcasting during land preparation',
                'fert_timing' => 'Basal application before transplanting or sowing',
                'description' => 'Balanced NPK compound for basal application. Supports root development, tillering, and grain filling across rice, corn, and vegetables.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 200, 'rate_max' => 300, 'unit' => 'kg/ha', 'method' => 'Broadcasting', 'timing' => 'Final land preparation'],
                    ['crop' => 'Corn', 'rate_min' => 250, 'rate_max' => 350, 'unit' => 'kg/ha', 'method' => 'Broadcasting', 'timing' => 'Land preparation'],
                    ['crop' => 'Vegetables', 'rate_min' => 150, 'rate_max' => 250, 'unit' => 'kg/ha', 'method' => 'Band placement', 'timing' => 'Before transplanting'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 4.00, 'unit' => 'Sacks'],
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 5.00, 'unit' => 'Sacks'],
                    ['crop' => 'Corn', 'season' => 'wet', 'rate' => 4.00, 'unit' => 'Sacks'],
                    ['crop' => 'Corn', 'season' => 'dry', 'rate' => 5.00, 'unit' => 'Sacks'],
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 3.00, 'unit' => 'Sacks'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 3.00, 'unit' => 'Sacks'],
                ],
            ],
            [
                'sku' => 'AMS-2100-50',
                'name' => 'Ammonium Sulfate (21-0-0)',
                'brand' => 'Philphos',
                'cat_slug' => 'nitrogen-fertilizer',
                'category' => 'Fertilizer',
                'product_type' => 'Fertilizer',
                'price' => 1480,
                'price_unit' => 'per sack',
                'stock_quantity' => 60,
                'stock_unit' => 'sacks',
                'package_size' => 50,
                'package_unit' => 'kg',
                'packaging_type' => 'Sack',
                'reorder_threshold' => 12,
                'recommended_season' => 'both',
                'npk' => [21, 0, 0],
                'form_type' => 'Granular',
                'fert_rate_min' => 80,
                'fert_rate_max' => 120,
                'fert_rate_unit' => 'kg/ha',
                'fert_method' => 'Top-dressing',
                'fert_timing' => 'Early tillering for rice; pre-flower for onion',
                'description' => 'Nitrogen fertilizer with sulfur. Ideal for top-dressing and for acidifying soils around onion and high-value crops.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 80, 'rate_max' => 120, 'unit' => 'kg/ha', 'method' => 'Top-dress', 'timing' => 'Early tillering'],
                    ['crop' => 'Corn', 'rate_min' => 80, 'rate_max' => 120, 'unit' => 'kg/ha', 'method' => 'Side-dress', 'timing' => 'V6 stage'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Sacks'],
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 2.00, 'unit' => 'Sacks'],
                    ['crop' => 'Corn', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Sacks'],
                    ['crop' => 'Corn', 'season' => 'dry', 'rate' => 2.50, 'unit' => 'Sacks'],
                    ['crop' => 'Onion', 'season' => 'dry', 'rate' => 4.00, 'unit' => 'Sacks'],
                ],
            ],
            [
                'sku' => 'MOP-0060-50',
                'name' => 'Muriate of Potash (0-0-60)',
                'brand' => 'Atlas',
                'cat_slug' => 'micronutrient-fertilizer',
                'category' => 'Fertilizer',
                'product_type' => 'Fertilizer',
                'price' => 1650,
                'price_unit' => 'per sack',
                'stock_quantity' => 55,
                'stock_unit' => 'sacks',
                'package_size' => 50,
                'package_unit' => 'kg',
                'packaging_type' => 'Sack',
                'reorder_threshold' => 12,
                'recommended_season' => 'both',
                'npk' => [0, 0, 60],
                'form_type' => 'Granular',
                'fert_rate_min' => 50,
                'fert_rate_max' => 100,
                'fert_rate_unit' => 'kg/ha',
                'fert_method' => 'Broadcasting or top-dressing',
                'fert_timing' => 'Panicle initiation to flowering',
                'description' => 'High-potassium fertilizer. Strengthens stems, improves disease resistance, and enhances grain and fruit quality.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 50, 'rate_max' => 100, 'unit' => 'kg/ha', 'method' => 'Broadcasting', 'timing' => 'Panicle initiation'],
                    ['crop' => 'Banana', 'rate_min' => 100, 'rate_max' => 150, 'unit' => 'kg/ha', 'method' => 'Ring method', 'timing' => 'Once every 2–3 months'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 1.00, 'unit' => 'Sacks'],
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 1.50, 'unit' => 'Sacks'],
                    ['crop' => 'Corn', 'season' => 'dry', 'rate' => 1.50, 'unit' => 'Sacks'],
                    ['crop' => 'Fruits', 'season' => 'dry', 'rate' => 1.50, 'unit' => 'Sacks'],
                    ['crop' => 'Banana', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Sacks'],
                ],
            ],
            [
                'sku' => 'NPK-16200-50',
                'name' => 'NPK Fertilizer (16-20-0)',
                'brand' => 'Philphos',
                'cat_slug' => 'complete-fertilizer',
                'category' => 'Fertilizer',
                'product_type' => 'Fertilizer',
                'price' => 1950,
                'price_unit' => 'per sack',
                'stock_quantity' => 70,
                'stock_unit' => 'sacks',
                'package_size' => 50,
                'package_unit' => 'kg',
                'packaging_type' => 'Sack',
                'reorder_threshold' => 15,
                'recommended_season' => 'both',
                'npk' => [16, 20, 0],
                'form_type' => 'Granular',
                'fert_rate_min' => 150,
                'fert_rate_max' => 250,
                'fert_rate_unit' => 'kg/ha',
                'fert_method' => 'Broadcasting or side-dressing',
                'fert_timing' => 'Basal and early vegetative growth',
                'description' => 'Phosphorus-rich NPK ideal for root establishment and early flowering of rice, corn, banana, and vegetables.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 150, 'rate_max' => 200, 'unit' => 'kg/ha', 'method' => 'Broadcasting', 'timing' => 'Basal'],
                    ['crop' => 'Corn', 'rate_min' => 200, 'rate_max' => 250, 'unit' => 'kg/ha', 'method' => 'Band placement', 'timing' => 'At planting'],
                    ['crop' => 'Banana', 'rate_min' => 150, 'rate_max' => 250, 'unit' => 'kg/ha', 'method' => 'Ring method', 'timing' => 'Establishment and shooting'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 3.00, 'unit' => 'Sacks'],
                    ['crop' => 'Corn', 'season' => 'wet', 'rate' => 3.00, 'unit' => 'Sacks'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 3.00, 'unit' => 'Sacks'],
                    ['crop' => 'Banana', 'season' => 'wet', 'rate' => 4.00, 'unit' => 'Sacks'],
                ],
            ],
            [
                'sku' => 'SUPERPHOS-00200-50',
                'name' => 'Superphosphate (0-20-0)',
                'brand' => 'Philphos',
                'cat_slug' => 'complete-fertilizer',
                'category' => 'Fertilizer',
                'product_type' => 'Fertilizer',
                'price' => 1250,
                'price_unit' => 'per sack',
                'stock_quantity' => 40,
                'stock_unit' => 'sacks',
                'package_size' => 50,
                'package_unit' => 'kg',
                'packaging_type' => 'Sack',
                'reorder_threshold' => 10,
                'recommended_season' => 'both',
                'npk' => [0, 20, 0],
                'form_type' => 'Granular',
                'fert_rate_min' => 100,
                'fert_rate_max' => 200,
                'fert_rate_unit' => 'kg/ha',
                'fert_method' => 'Broadcasting at planting',
                'fert_timing' => 'Basal, incorporated into the soil',
                'description' => 'Phosphorus-only fertilizer for legumes, root crops, and fruit set. Works best incorporated before planting.',
                'applications' => [
                    ['crop' => 'Legumes', 'rate_min' => 100, 'rate_max' => 200, 'unit' => 'kg/ha', 'method' => 'Broadcasting', 'timing' => 'At planting'],
                    ['crop' => 'Vegetables', 'rate_min' => 100, 'rate_max' => 200, 'unit' => 'kg/ha', 'method' => 'Band placement', 'timing' => 'At transplanting'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Sacks'],
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 3.00, 'unit' => 'Sacks'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 3.00, 'unit' => 'Sacks'],
                    ['crop' => 'Legumes', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Sacks'],
                ],
            ],
            [
                'sku' => 'MICRO-ZNSULF-1',
                'name' => 'Zinc Sulfate Micronutrient (33% Zn)',
                'brand' => 'Agri-Cool',
                'cat_slug' => 'micronutrient-fertilizer',
                'category' => 'Fertilizer',
                'product_type' => 'Micronutrient',
                'price' => 120,
                'price_unit' => 'per pack',
                'stock_quantity' => 120,
                'stock_unit' => 'packs',
                'package_size' => 1,
                'package_unit' => 'kg',
                'packaging_type' => 'Pack',
                'reorder_threshold' => 15,
                'recommended_season' => 'both',
                'description' => 'Prevents zinc deficiency in lowland rice and corn, especially on alkaline soils. Mix into soil or foliar spray.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 10, 'rate_max' => 25, 'unit' => 'kg/ha', 'method' => 'Soil incorporation', 'timing' => 'Basal'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 1.00, 'unit' => 'Packs'],
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Packs'],
                    ['crop' => 'Corn', 'season' => 'wet', 'rate' => 1.00, 'unit' => 'Packs'],
                ],
            ],
            [
                'sku' => 'FOL-GROMORE-1',
                'name' => 'Foliar Fertilizer Grow More (14-40-13)',
                'brand' => 'Grow More',
                'cat_slug' => 'micronutrient-fertilizer',
                'category' => 'Fertilizer',
                'product_type' => 'Micronutrient',
                'price' => 180,
                'price_unit' => 'per pack',
                'stock_quantity' => 200,
                'stock_unit' => 'packs',
                'package_size' => 1,
                'package_unit' => 'kg',
                'packaging_type' => 'Pack',
                'reorder_threshold' => 20,
                'recommended_season' => 'both',
                'npk' => [14, 40, 13],
                'description' => 'Water-soluble foliar fertilizer for flowering and fruit set. Boom sprayer or knapsack application on vegetables, rice, and corn.',
                'applications' => [
                    ['crop' => 'Vegetables', 'rate_min' => 1, 'rate_max' => 2, 'unit' => 'kg/ha', 'method' => 'Foliar spray', 'timing' => 'Every 7–14 days'],
                    ['crop' => 'Rice', 'rate_min' => 1, 'rate_max' => 2, 'unit' => 'kg/ha', 'method' => 'Foliar spray', 'timing' => 'Panicle initiation'],
                ],
                'formulas' => [
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 1.00, 'unit' => 'Packs'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Packs'],
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 1.00, 'unit' => 'Packs'],
                    ['crop' => 'Corn', 'season' => 'wet', 'rate' => 1.00, 'unit' => 'Packs'],
                ],
            ],
            [
                'sku' => 'ORG-VERMICAST-25',
                'name' => 'Vermicast Organic Fertilizer',
                'brand' => 'VermiGrow',
                'cat_slug' => 'organic-fertilizer',
                'category' => 'Fertilizer',
                'product_type' => 'Organic Fertilizer',
                'price' => 260,
                'price_unit' => 'per sack',
                'stock_quantity' => 200,
                'stock_unit' => 'sacks',
                'package_size' => 25,
                'package_unit' => 'kg',
                'packaging_type' => 'Sack',
                'reorder_threshold' => 25,
                'recommended_season' => 'both',
                'description' => 'Premium vermicompost rich in NPK and beneficial microbes. Improves soil structure and water retention. Safe for organic farming.',
                'applications' => [
                    ['crop' => 'Vegetables', 'rate_min' => 500, 'rate_max' => 1000, 'unit' => 'kg/ha', 'method' => 'Broadcasting', 'timing' => 'Land preparation'],
                    ['crop' => 'Fruits', 'rate_min' => 500, 'rate_max' => 800, 'unit' => 'kg/ha', 'method' => 'Ring method', 'timing' => 'Establishment'],
                ],
                'formulas' => [
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 15.00, 'unit' => 'Sacks'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 15.00, 'unit' => 'Sacks'],
                    ['crop' => 'Fruits', 'season' => 'wet', 'rate' => 20.00, 'unit' => 'Sacks'],
                    ['crop' => 'Fruits', 'season' => 'dry', 'rate' => 20.00, 'unit' => 'Sacks'],
                ],
            ],
            [
                'sku' => 'ORG-SUPERHUMUS-25',
                'name' => 'Super Humus Organic Fertilizer',
                'brand' => 'Superhumus',
                'cat_slug' => 'organic-fertilizer',
                'category' => 'Fertilizer',
                'product_type' => 'Organic Fertilizer',
                'price' => 450,
                'price_unit' => 'per sack',
                'stock_quantity' => 120,
                'stock_unit' => 'sacks',
                'package_size' => 25,
                'package_unit' => 'kg',
                'packaging_type' => 'Sack',
                'reorder_threshold' => 20,
                'recommended_season' => 'both',
                'description' => 'Decomposed organic matter enriched with humic and fulvic acids. Ideal soil conditioner for rice, corn, and vegetables.',
                'applications' => [
                    ['crop' => 'Vegetables', 'rate_min' => 500, 'rate_max' => 750, 'unit' => 'kg/ha', 'method' => 'Broadcasting', 'timing' => 'Land preparation'],
                    ['crop' => 'Rice', 'rate_min' => 500, 'rate_max' => 750, 'unit' => 'kg/ha', 'method' => 'Broadcasting', 'timing' => 'Final land preparation'],
                    ['crop' => 'Corn', 'rate_min' => 500, 'rate_max' => 750, 'unit' => 'kg/ha', 'method' => 'Broadcasting', 'timing' => 'Land preparation'],
                ],
                'formulas' => [
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 10.00, 'unit' => 'Sacks'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 10.00, 'unit' => 'Sacks'],
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 8.00, 'unit' => 'Sacks'],
                    ['crop' => 'Corn', 'season' => 'wet', 'rate' => 8.00, 'unit' => 'Sacks'],
                    ['crop' => 'Fruits', 'season' => 'wet', 'rate' => 15.00, 'unit' => 'Sacks'],
                    ['crop' => 'Fruits', 'season' => 'dry', 'rate' => 15.00, 'unit' => 'Sacks'],
                ],
            ],
            [
                'sku' => 'ORG-BION-500',
                'name' => 'Bio-N Nitrogen Biofertilizer',
                'brand' => 'BIOTECH',
                'cat_slug' => 'organic-fertilizer',
                'category' => 'Fertilizer',
                'product_type' => 'Organic Fertilizer',
                'price' => 150,
                'price_unit' => 'per bottle',
                'stock_quantity' => 150,
                'stock_unit' => 'bottles',
                'package_size' => 500,
                'package_unit' => 'mL',
                'packaging_type' => 'Bottle',
                'reorder_threshold' => 15,
                'recommended_season' => 'both',
                'description' => 'Biofertilizer packed with nitrogen-fixing bacteria. Reduces urea requirement by 30–50% when coated onto seeds before planting.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 1, 'rate_max' => 2, 'unit' => 'L/ha', 'method' => 'Seed coating', 'timing' => 'Before sowing'],
                    ['crop' => 'Corn', 'rate_min' => 1, 'rate_max' => 2, 'unit' => 'L/ha', 'method' => 'Seed coating', 'timing' => 'Before planting'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 4.00, 'unit' => 'Bottles'],
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 4.00, 'unit' => 'Bottles'],
                    ['crop' => 'Corn', 'season' => 'wet', 'rate' => 4.00, 'unit' => 'Bottles'],
                ],
            ],
            [
                'sku' => 'SOIL-LIME-25',
                'name' => 'Agricultural Lime (Calcium Carbonate)',
                'brand' => 'Agri-Lime',
                'cat_slug' => 'soil-amendments',
                'category' => 'Soil Amendments',
                'product_type' => 'Soil Amendment',
                'price' => 320,
                'price_unit' => 'per sack',
                'stock_quantity' => 80,
                'stock_unit' => 'sacks',
                'package_size' => 25,
                'package_unit' => 'kg',
                'packaging_type' => 'Sack',
                'reorder_threshold' => 15,
                'recommended_season' => 'both',
                'description' => 'Raises soil pH in acidic (peat/organic) fields, improves nutrient availability, and supplies calcium for better tillering.',
                'applications' => [
                    ['crop' => 'Vegetables', 'rate_min' => 500, 'rate_max' => 1000, 'unit' => 'kg/ha', 'method' => 'Broadcasting', 'timing' => 'Before planting'],
                    ['crop' => 'Rice', 'rate_min' => 500, 'rate_max' => 1000, 'unit' => 'kg/ha', 'method' => 'Broadcasting', 'timing' => 'Land preparation'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 5.00, 'unit' => 'Sacks'],
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 5.00, 'unit' => 'Sacks'],
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 5.00, 'unit' => 'Sacks'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 5.00, 'unit' => 'Sacks'],
                    ['crop' => 'Corn', 'season' => 'wet', 'rate' => 5.00, 'unit' => 'Sacks'],
                ],
            ],

            // ══════════════════════════════════════════════════════
        ];
    }

    private function catalogSeeds(): array
    {
        return [
            // SEEDS & PLANTING MATERIALS
            // ══════════════════════════════════════════════════════
            [
                'sku' => 'SEED-RC222-25',
                'name' => 'NSIC Rc222 Rice Seeds',
                'brand' => 'PhilRice',
                'cat_slug' => 'rice-seeds',
                'category' => 'Seeds',
                'product_type' => 'Seeds',
                'price' => 1450,
                'price_unit' => 'per sack',
                'stock_quantity' => 85,
                'stock_unit' => 'sacks',
                'package_size' => 25,
                'package_unit' => 'kg',
                'packaging_type' => 'Sack',
                'reorder_threshold' => 15,
                'recommended_season' => 'wet',
                'description' => 'Flood-tolerant certified rice seed ideal for wet season lowland planting. Maturity: 120–125 days. Potential yield: 4.5–5.5 tons/ha.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 20, 'rate_max' => 25, 'unit' => 'kg/ha', 'method' => 'Drum seeding or transplanting', 'timing' => 'Wet season planting window'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Sacks'],
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 2.50, 'unit' => 'Sacks'],
                ],
            ],
            [
                'sku' => 'SEED-RC216-25',
                'name' => 'NSIC Rc216 Rice Seeds',
                'brand' => 'PhilRice',
                'cat_slug' => 'rice-seeds',
                'category' => 'Seeds',
                'product_type' => 'Seeds',
                'price' => 1650,
                'price_unit' => 'per sack',
                'stock_quantity' => 60,
                'stock_unit' => 'sacks',
                'package_size' => 25,
                'package_unit' => 'kg',
                'packaging_type' => 'Sack',
                'reorder_threshold' => 15,
                'recommended_season' => 'dry',
                'description' => 'High-yielding inbred rice for dry season irrigated conditions. Maturity: 115–120 days. Potential yield: 5.0–6.0 tons/ha. Excellent grain quality.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 25, 'rate_max' => 30, 'unit' => 'kg/ha', 'method' => 'Drum seeding or transplanting', 'timing' => 'Dry season planting window'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 2.50, 'unit' => 'Sacks'],
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Sacks'],
                ],
            ],
            [
                'sku' => 'SEED-RC302-25',
                'name' => 'NSIC Rc302 (Submarino) Rice Seeds',
                'brand' => 'PhilRice',
                'cat_slug' => 'rice-seeds',
                'category' => 'Seeds',
                'product_type' => 'Seeds',
                'price' => 1550,
                'price_unit' => 'per sack',
                'stock_quantity' => 50,
                'stock_unit' => 'sacks',
                'package_size' => 25,
                'package_unit' => 'kg',
                'packaging_type' => 'Sack',
                'reorder_threshold' => 12,
                'recommended_season' => 'wet',
                'description' => 'Submerge-tolerant rice variety for flood-prone lowland fields. Recovers after 14 days submerged. Maturity: 115–120 days.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 20, 'rate_max' => 30, 'unit' => 'kg/ha', 'method' => 'Drum seeding or transplanting', 'timing' => 'Wet season'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Sacks'],
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 2.00, 'unit' => 'Sacks'],
                ],
            ],
            [
                'sku' => 'SEED-CORNNK-20',
                'name' => 'NK 8828 Hybrid Corn Seeds',
                'brand' => 'Syngenta',
                'cat_slug' => 'corn-seeds',
                'category' => 'Seeds',
                'product_type' => 'Seeds',
                'price' => 2950,
                'price_unit' => 'per sack',
                'stock_quantity' => 40,
                'stock_unit' => 'sacks',
                'package_size' => 20,
                'package_unit' => 'kg',
                'packaging_type' => 'Sack',
                'reorder_threshold' => 10,
                'recommended_season' => 'both',
                'description' => 'Premium hybrid corn for grain production. Excellent standability and uniform ear loading. Potential yield: 8–10 tons/ha.',
                'applications' => [
                    ['crop' => 'Corn', 'rate_min' => 8, 'rate_max' => 10, 'unit' => 'kg/ha', 'method' => 'Precision planting (2 seeds per hill)', 'timing' => 'Anytime with adequate moisture'],
                ],
                'formulas' => [
                    ['crop' => 'Corn', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Sacks'],
                    ['crop' => 'Corn', 'season' => 'dry', 'rate' => 2.50, 'unit' => 'Sacks'],
                ],
            ],
            [
                'sku' => 'SEED-SWEETCORN-1',
                'name' => 'Aelah Sweet Corn Seeds',
                'brand' => 'Syngenta',
                'cat_slug' => 'corn-seeds',
                'category' => 'Seeds',
                'product_type' => 'Seeds',
                'price' => 1250,
                'price_unit' => 'per pack',
                'stock_quantity' => 55,
                'stock_unit' => 'packs',
                'package_size' => 1,
                'package_unit' => 'kg',
                'packaging_type' => 'Pack',
                'reorder_threshold' => 12,
                'recommended_season' => 'both',
                'description' => 'Sweet corn variety prized for fresh market. High sugar content, tender kernels. Maturity: 75–80 days. Suitable for direct seeding.',
                'applications' => [
                    ['crop' => 'Corn', 'rate_min' => 5, 'rate_max' => 7, 'unit' => 'kg/ha', 'method' => 'Direct seeding', 'timing' => 'Wet or dry season'],
                ],
                'formulas' => [
                    ['crop' => 'Corn', 'season' => 'wet', 'rate' => 1.50, 'unit' => 'Packs'],
                    ['crop' => 'Corn', 'season' => 'dry', 'rate' => 1.50, 'unit' => 'Packs'],
                    ['crop' => 'Sweet Corn', 'season' => 'wet', 'rate' => 1.50, 'unit' => 'Packs'],
                    ['crop' => 'Sweet Corn', 'season' => 'dry', 'rate' => 1.50, 'unit' => 'Packs'],
                ],
            ],
            [
                'sku' => 'SEED-TOMATO-500',
                'name' => 'RAMGO F1 Tomato Seeds',
                'brand' => 'RAMGO',
                'cat_slug' => 'vegetable-seeds',
                'category' => 'Seeds',
                'product_type' => 'Seeds',
                'price' => 1900,
                'price_unit' => 'per pack',
                'stock_quantity' => 30,
                'stock_unit' => 'packs',
                'package_size' => 500,
                'package_unit' => 'g',
                'packaging_type' => 'Packet',
                'reorder_threshold' => 8,
                'recommended_season' => 'dry',
                'description' => 'High-germination F1 hybrid tomato. Fruit weight: 120–150 g. Resistant to bacterial wilt and Fusarium wilt. Ideal for dry season.',
                'applications' => [
                    ['crop' => 'Vegetables', 'rate_min' => 50, 'rate_max' => 100, 'unit' => 'g/ha', 'method' => 'Seedling tray to field', 'timing' => '4–6 weeks before transplanting'],
                ],
                'formulas' => [
                    ['crop' => 'Tomato', 'season' => 'dry', 'rate' => 2.00, 'unit' => 'Packs'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 2.00, 'unit' => 'Packs'],
                ],
            ],
            [
                'sku' => 'SEED-EGGPLANT-250',
                'name' => 'RAMGO F1 Eggplant Seeds',
                'brand' => 'RAMGO',
                'cat_slug' => 'vegetable-seeds',
                'category' => 'Seeds',
                'product_type' => 'Seeds',
                'price' => 1300,
                'price_unit' => 'per pack',
                'stock_quantity' => 45,
                'stock_unit' => 'packs',
                'package_size' => 250,
                'package_unit' => 'g',
                'packaging_type' => 'Packet',
                'reorder_threshold' => 10,
                'recommended_season' => 'dry',
                'description' => 'High-yield F1 eggplant. Fruit length: 20–25 cm, dark purple and glossy. Resistant to fruit and shoot borer.',
                'applications' => [
                    ['crop' => 'Vegetables', 'rate_min' => 30, 'rate_max' => 50, 'unit' => 'g/ha', 'method' => 'Seedling tray to field', 'timing' => '4–6 weeks before transplanting'],
                ],
                'formulas' => [
                    ['crop' => 'Eggplant', 'season' => 'dry', 'rate' => 1.50, 'unit' => 'Packs'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 1.50, 'unit' => 'Packs'],
                ],
            ],
            [
                'sku' => 'SEED-AMPALAYA-200',
                'name' => 'F1 Ampalaya Seeds',
                'brand' => 'East-West Seed',
                'cat_slug' => 'vegetable-seeds',
                'category' => 'Seeds',
                'product_type' => 'Seeds',
                'price' => 1450,
                'price_unit' => 'per pack',
                'stock_quantity' => 35,
                'stock_unit' => 'packs',
                'package_size' => 200,
                'package_unit' => 'g',
                'packaging_type' => 'Packet',
                'reorder_threshold' => 8,
                'recommended_season' => 'wet',
                'description' => 'Bittergourd F1 hybrid with high yield potential. Fruit length: 25–35 cm, dark green, excellent shelf life. Requires trellising.',
                'applications' => [
                    ['crop' => 'Vegetables', 'rate_min' => 20, 'rate_max' => 40, 'unit' => 'g/ha', 'method' => 'Direct sowing or transplanting', 'timing' => 'Wet season with trellis'],
                ],
                'formulas' => [
                    ['crop' => 'Ampalaya (Bitter Gourd)', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Packs'],
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Packs'],
                ],
            ],
            [
                'sku' => 'SEED-PECHAY-100',
                'name' => 'Pechay (Bok Choy) Seeds',
                'brand' => 'East-West Seed',
                'cat_slug' => 'vegetable-seeds',
                'category' => 'Seeds',
                'product_type' => 'Seeds',
                'price' => 160,
                'price_unit' => 'per pack',
                'stock_quantity' => 80,
                'stock_unit' => 'packs',
                'package_size' => 100,
                'package_unit' => 'g',
                'packaging_type' => 'Packet',
                'reorder_threshold' => 12,
                'recommended_season' => 'both',
                'description' => 'Fast-maturing leafy vegetable. Harvest at 25–35 days. High germination rate, heat tolerant, ideal for backyard and commercial planting.',
                'applications' => [
                    ['crop' => 'Vegetables', 'rate_min' => 2, 'rate_max' => 3, 'unit' => 'kg/ha', 'method' => 'Direct seeding or transplanting', 'timing' => 'Year-round'],
                ],
                'formulas' => [
                    ['crop' => 'Pechay (Bok Choy)', 'season' => 'wet', 'rate' => 1.00, 'unit' => 'Packs'],
                    ['crop' => 'Pechay (Bok Choy)', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Packs'],
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 1.00, 'unit' => 'Packs'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Packs'],
                ],
            ],
            [
                'sku' => 'SEED-SITAW-500',
                'name' => 'Sitaw (String Beans) Seeds',
                'brand' => 'East-West Seed',
                'cat_slug' => 'vegetable-seeds',
                'category' => 'Seeds',
                'product_type' => 'Seeds',
                'price' => 620,
                'price_unit' => 'per pack',
                'stock_quantity' => 60,
                'stock_unit' => 'packs',
                'package_size' => 500,
                'package_unit' => 'g',
                'packaging_type' => 'Packet',
                'reorder_threshold' => 10,
                'recommended_season' => 'wet',
                'description' => 'High-yielding pole sitaw variety. Long tender pods, excellent eating quality. Requires trellis. Harvest at 45–55 days.',
                'applications' => [
                    ['crop' => 'Vegetables', 'rate_min' => 15, 'rate_max' => 25, 'unit' => 'kg/ha', 'method' => 'Direct sowing with trellis', 'timing' => 'Wet season'],
                ],
                'formulas' => [
                    ['crop' => 'Sitaw (String Beans)', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Packs'],
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Packs'],
                ],
            ],
            [
                'sku' => 'SDLG-CALAMANSI',
                'name' => 'Calamansi Seedlings (Budded)',
                'brand' => 'Local Nursery',
                'cat_slug' => 'fruit-seedlings',
                'category' => 'Seeds',
                'product_type' => 'Seedling',
                'price' => 150,
                'price_unit' => 'per piece',
                'stock_quantity' => 500,
                'stock_unit' => 'pieces',
                'package_size' => 1,
                'package_unit' => 'piece',
                'packaging_type' => 'Bag',
                'reorder_threshold' => 50,
                'recommended_season' => 'wet',
                'description' => 'Budded calamansi seedlings, 6–8 months old. Fruit bearing in 2–3 years. Spacing: 5 m × 5 m. Yield: 15–25 kg/tree/year.',
                'applications' => [
                    ['crop' => 'Coconut', 'rate_min' => 400, 'rate_max' => 400, 'unit' => 'pieces/ha', 'method' => 'Planting hole method', 'timing' => 'Wet season for best establishment'],
                ],
                'formulas' => [
                    ['crop' => 'Calamansi', 'season' => 'wet', 'rate' => 400.00, 'unit' => 'Pieces'],
                    ['crop' => 'Fruits', 'season' => 'wet', 'rate' => 400.00, 'unit' => 'Pieces'],
                    ['crop' => 'Fruits', 'season' => 'dry', 'rate' => 400.00, 'unit' => 'Pieces'],
                ],
            ],
            [
                'sku' => 'SDLG-BANANA',
                'name' => 'Lakatan Banana Tissue-Cultured Plantlets',
                'brand' => 'Dole',
                'cat_slug' => 'fruit-seedlings',
                'category' => 'Seeds',
                'product_type' => 'Seedling',
                'price' => 85,
                'price_unit' => 'per piece',
                'stock_quantity' => 800,
                'stock_unit' => 'pieces',
                'package_size' => 1,
                'package_unit' => 'piece',
                'packaging_type' => 'Bag',
                'reorder_threshold' => 80,
                'recommended_season' => 'both',
                'description' => 'Disease-free tissue-cultured Lakatan plantlets. Spacing: 2 m × 3 m. First harvest in 12–14 months. Yield: 15–25 kg per bunch.',
                'applications' => [
                    ['crop' => 'Banana', 'rate_min' => 1667, 'rate_max' => 1667, 'unit' => 'pieces/ha', 'method' => 'Planting hole method', 'timing' => 'Year-round, best during wet season'],
                ],
                'formulas' => [
                    ['crop' => 'Banana', 'season' => 'wet', 'rate' => 1667.00, 'unit' => 'Pieces'],
                    ['crop' => 'Banana', 'season' => 'dry', 'rate' => 1667.00, 'unit' => 'Pieces'],
                    ['crop' => 'Fruits', 'season' => 'wet', 'rate' => 1667.00, 'unit' => 'Pieces'],
                    ['crop' => 'Fruits', 'season' => 'dry', 'rate' => 1667.00, 'unit' => 'Pieces'],
                ],
            ],
            [
                'sku' => 'SDLG-CACAO',
                'name' => 'Cacao Grafted Seedlings',
                'brand' => 'DTI Agri Nursery',
                'cat_slug' => 'fruit-seedlings',
                'category' => 'Seeds',
                'product_type' => 'Seedling',
                'price' => 250,
                'price_unit' => 'per piece',
                'stock_quantity' => 300,
                'stock_unit' => 'pieces',
                'package_size' => 1,
                'package_unit' => 'piece',
                'packaging_type' => 'Bag',
                'reorder_threshold' => 30,
                'recommended_season' => 'wet',
                'description' => 'Grafted cacao seedlings of high-yielding clones (UF18, BR25). Bearing in 2–3 years. Spacing: 3 m × 3 m. Ideal under coconut shade.',
                'applications' => [
                    ['crop' => 'Cacao', 'rate_min' => 1000, 'rate_max' => 1000, 'unit' => 'pieces/ha', 'method' => 'Planting hole method', 'timing' => 'Wet season'],
                ],
                'formulas' => [
                    ['crop' => 'Cacao', 'season' => 'wet', 'rate' => 1000.00, 'unit' => 'Pieces'],
                    ['crop' => 'Fruits', 'season' => 'wet', 'rate' => 1000.00, 'unit' => 'Pieces'],
                ],
            ],

            // ══════════════════════════════════════════════════════
        ];
    }

    private function catalogCropProtection(): array
    {
        return [
            // CROP PROTECTION
            // ══════════════════════════════════════════════════════
            [
                'sku' => 'PROT-KARATE-1L',
                'name' => 'Karate Lambda-Cyhalothrin',
                'brand' => 'Syngenta',
                'cat_slug' => 'insecticide',
                'category' => 'Crop Protection',
                'product_type' => 'Insecticide',
                'price' => 490,
                'price_unit' => 'per bottle',
                'stock_quantity' => 75,
                'stock_unit' => 'bottles',
                'package_size' => 1,
                'package_unit' => 'L',
                'packaging_type' => 'Bottle',
                'reorder_threshold' => 15,
                'recommended_season' => 'both',
                'description' => 'Broad-spectrum contact insecticide for stem borers, leafhoppers, and armyworms in rice and corn. PHI: 14 days.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 200, 'rate_max' => 300, 'unit' => 'mL/ha', 'method' => 'Foliar spray', 'timing' => 'At pest threshold'],
                    ['crop' => 'Corn', 'rate_min' => 200, 'rate_max' => 300, 'unit' => 'mL/ha', 'method' => 'Foliar spray', 'timing' => 'Whorl stage'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 1.50, 'unit' => 'Bottles'],
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Bottles'],
                    ['crop' => 'Corn', 'season' => 'wet', 'rate' => 1.50, 'unit' => 'Bottles'],
                    ['crop' => 'Corn', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Bottles'],
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Bottles'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 1.50, 'unit' => 'Bottles'],
                ],
            ],
            [
                'sku' => 'PROT-CONFIDOR-200',
                'name' => 'Confidor Imidacloprid',
                'brand' => 'Bayer',
                'cat_slug' => 'insecticide',
                'category' => 'Crop Protection',
                'product_type' => 'Insecticide',
                'price' => 395,
                'price_unit' => 'per bottle',
                'stock_quantity' => 65,
                'stock_unit' => 'bottles',
                'package_size' => 200,
                'package_unit' => 'mL',
                'packaging_type' => 'Bottle',
                'reorder_threshold' => 12,
                'recommended_season' => 'both',
                'description' => 'Systemic insecticide for aphids, whiteflies, and jassids in vegetables and corn. Low toxicity to beneficial insects when applied correctly.',
                'applications' => [
                    ['crop' => 'Vegetables', 'rate_min' => 100, 'rate_max' => 200, 'unit' => 'mL/ha', 'method' => 'Foliar or drench', 'timing' => 'Early infestation'],
                ],
                'formulas' => [
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Bottles'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 1.50, 'unit' => 'Bottles'],
                    ['crop' => 'Tomato', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Bottles'],
                    ['crop' => 'Corn', 'season' => 'dry', 'rate' => 1.50, 'unit' => 'Bottles'],
                    ['crop' => 'Fruits', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Bottles'],
                ],
            ],
            [
                'sku' => 'PROT-DECIS-250',
                'name' => 'Decis 2.5 EC',
                'brand' => 'Bayer',
                'cat_slug' => 'insecticide',
                'category' => 'Crop Protection',
                'product_type' => 'Insecticide',
                'price' => 360,
                'price_unit' => 'per bottle',
                'stock_quantity' => 70,
                'stock_unit' => 'bottles',
                'package_size' => 250,
                'package_unit' => 'mL',
                'packaging_type' => 'Bottle',
                'reorder_threshold' => 12,
                'recommended_season' => 'both',
                'description' => 'Fast-acting pyrethroid insecticide for caterpillars, fruit borers, and leaf folders in rice and vegetables.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 200, 'rate_max' => 300, 'unit' => 'mL/ha', 'method' => 'Foliar spray', 'timing' => 'Egg hatch'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 1.00, 'unit' => 'Bottles'],
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 1.50, 'unit' => 'Bottles'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Bottles'],
                    ['crop' => 'Fruits', 'season' => 'wet', 'rate' => 1.00, 'unit' => 'Bottles'],
                ],
            ],
            [
                'sku' => 'PROT-SELECTRON-1L',
                'name' => 'Selecron Profenofos',
                'brand' => 'Syngenta',
                'cat_slug' => 'insecticide',
                'category' => 'Crop Protection',
                'product_type' => 'Insecticide',
                'price' => 520,
                'price_unit' => 'per bottle',
                'stock_quantity' => 45,
                'stock_unit' => 'bottles',
                'package_size' => 1,
                'package_unit' => 'L',
                'packaging_type' => 'Bottle',
                'reorder_threshold' => 10,
                'recommended_season' => 'both',
                'description' => 'Ovicidal organophosphate insecticide for brown planthoppers, leaf folders, and stemborers in rice and vegetables.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 500, 'rate_max' => 750, 'unit' => 'mL/ha', 'method' => 'Foliar spray', 'timing' => 'At pest threshold'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 1.50, 'unit' => 'Bottles'],
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Bottles'],
                    ['crop' => 'Corn', 'season' => 'wet', 'rate' => 1.50, 'unit' => 'Bottles'],
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Bottles'],
                ],
            ],
            [
                'sku' => 'PROT-BEAM-500',
                'name' => 'Beam Tricyclazole',
                'brand' => 'FMC',
                'cat_slug' => 'fungicide',
                'category' => 'Crop Protection',
                'product_type' => 'Fungicide',
                'price' => 440,
                'price_unit' => 'per sachet',
                'stock_quantity' => 60,
                'stock_unit' => 'sachets',
                'package_size' => 500,
                'package_unit' => 'g',
                'packaging_type' => 'Sachet',
                'reorder_threshold' => 12,
                'recommended_season' => 'wet',
                'description' => 'Systemic fungicide for rice blast control. Applied preventively at booting and heading stages. Dosage: 300–400 g/ha.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 300, 'rate_max' => 400, 'unit' => 'g/ha', 'method' => 'Foliar spray', 'timing' => 'Booting to heading'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 1.50, 'unit' => 'Sachets'],
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Sachets'],
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 1.50, 'unit' => 'Sachets'],
                ],
            ],
            [
                'sku' => 'PROT-SAAF-250',
                'name' => 'Saaf Carbendazim + Mancozeb',
                'brand' => 'Indofil',
                'cat_slug' => 'fungicide',
                'category' => 'Crop Protection',
                'product_type' => 'Fungicide',
                'price' => 195,
                'price_unit' => 'per sachet',
                'stock_quantity' => 65,
                'stock_unit' => 'sachets',
                'package_size' => 250,
                'package_unit' => 'g',
                'packaging_type' => 'Sachet',
                'reorder_threshold' => 15,
                'recommended_season' => 'both',
                'description' => 'Broad-spectrum systemic + contact fungicide for blast, sheath blight, and leaf spot. Preventive and curative action.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 300, 'rate_max' => 400, 'unit' => 'g/ha', 'method' => 'Foliar spray', 'timing' => 'Disease onset'],
                    ['crop' => 'Onion', 'rate_min' => 300, 'rate_max' => 500, 'unit' => 'g/ha', 'method' => 'Foliar spray', 'timing' => 'Purple blotch onset'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 1.50, 'unit' => 'Sachets'],
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Sachets'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Sachets'],
                    ['crop' => 'Onion', 'season' => 'dry', 'rate' => 2.00, 'unit' => 'Sachets'],
                ],
            ],
            [
                'sku' => 'PROT-ROUNDUP-1L',
                'name' => 'Roundup Glyphosate',
                'brand' => 'Bayer',
                'cat_slug' => 'herbicide',
                'category' => 'Crop Protection',
                'product_type' => 'Herbicide',
                'price' => 335,
                'price_unit' => 'per bottle',
                'stock_quantity' => 90,
                'stock_unit' => 'bottles',
                'package_size' => 1,
                'package_unit' => 'L',
                'packaging_type' => 'Bottle',
                'reorder_threshold' => 15,
                'recommended_season' => 'both',
                'description' => 'Non-selective systemic herbicide for pre-planting weed control. Translocates to roots for complete weed elimination.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 1500, 'rate_max' => 2000, 'unit' => 'mL/ha', 'method' => 'Foliar spray', 'timing' => 'Pre-planting / zero-tillage'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 1.00, 'unit' => 'Bottles'],
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 1.50, 'unit' => 'Bottles'],
                    ['crop' => 'Corn', 'season' => 'dry', 'rate' => 1.50, 'unit' => 'Bottles'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Bottles'],
                ],
            ],
            [
                'sku' => 'PROT-STOMP-1L',
                'name' => 'Stomp Pendimethalin',
                'brand' => 'BASF',
                'cat_slug' => 'herbicide',
                'category' => 'Crop Protection',
                'product_type' => 'Herbicide',
                'price' => 395,
                'price_unit' => 'per bottle',
                'stock_quantity' => 70,
                'stock_unit' => 'bottles',
                'package_size' => 1,
                'package_unit' => 'L',
                'packaging_type' => 'Bottle',
                'reorder_threshold' => 12,
                'recommended_season' => 'both',
                'description' => 'Pre-emergence herbicide for annual grasses and broadleaf weeds in rice and corn. Barrier action on the soil surface.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 1500, 'rate_max' => 2000, 'unit' => 'mL/ha', 'method' => 'Foliar spray', 'timing' => 'Before weed emergence'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 1.50, 'unit' => 'Bottles'],
                    ['crop' => 'Corn', 'season' => 'wet', 'rate' => 1.50, 'unit' => 'Bottles'],
                    ['crop' => 'Corn', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Bottles'],
                ],
            ],
            [
                'sku' => 'PROT-RELTE-500',
                'name' => 'Relte Molluscicide (Niclosamide)',
                'brand' => 'Bayer',
                'cat_slug' => 'insecticide',
                'category' => 'Crop Protection',
                'product_type' => 'Molluscicide',
                'price' => 250,
                'price_unit' => 'per pack',
                'stock_quantity' => 80,
                'stock_unit' => 'packs',
                'package_size' => 500,
                'package_unit' => 'g',
                'packaging_type' => 'Pack',
                'reorder_threshold' => 15,
                'recommended_season' => 'wet',
                'description' => 'Molluscicide for golden apple snail (golden kuhol) control in rice paddies. Apply before or after transplanting to flooded fields.',
                'applications' => [
                    ['crop' => 'Rice', 'rate_min' => 500, 'rate_max' => 750, 'unit' => 'g/ha', 'method' => 'Broadcast on water surface', 'timing' => 'Before transplanting'],
                ],
                'formulas' => [
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 1.50, 'unit' => 'Packs'],
                    ['crop' => 'Rice', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Packs'],
                ],
            ],

            // ══════════════════════════════════════════════════════
        ];
    }

    private function catalogTools(): array
    {
        return [
            // FARM TOOLS, IRRIGATION & EQUIPMENT
            // ══════════════════════════════════════════════════════
            [
                'sku' => 'TOOL-KNAP16',
                'name' => 'Manual Knapsack Sprayer',
                'brand' => 'Fieldking',
                'cat_slug' => 'farm-tools',
                'category' => 'Farm Tools',
                'product_type' => 'Tool',
                'price' => 850,
                'price_unit' => 'per unit',
                'stock_quantity' => 25,
                'stock_unit' => 'units',
                'package_size' => 16,
                'package_unit' => 'L',
                'packaging_type' => 'Box',
                'reorder_threshold' => 8,
                'recommended_season' => 'both',
                'description' => '16-liter manual pump sprayer for pesticides, herbicides, and foliar fertilizers. Brass nozzle with adjustable mist/stream.',
                'applications' => [
                    ['crop' => 'Vegetables', 'rate_min' => 1, 'rate_max' => 2, 'unit' => 'units/ha', 'method' => 'Foliar application', 'timing' => 'Throughout crop cycle'],
                ],
                'formulas' => [
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 1.00, 'unit' => 'Units'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Units'],
                    ['crop' => 'Rice', 'season' => 'wet', 'rate' => 1.00, 'unit' => 'Units'],
                ],
            ],
            [
                'sku' => 'TOOL-BOLO14',
                'name' => 'Stainless Steel Bolo Knife (14 in)',
                'brand' => 'Mora',
                'cat_slug' => 'farm-tools',
                'category' => 'Farm Tools',
                'product_type' => 'Tool',
                'price' => 350,
                'price_unit' => 'per piece',
                'stock_quantity' => 50,
                'stock_unit' => 'pieces',
                'package_size' => 1,
                'package_unit' => 'piece',
                'packaging_type' => 'None',
                'reorder_threshold' => 10,
                'recommended_season' => 'both',
                'description' => 'Heavy-duty stainless steel bolo for clearing, harvesting, and general farm use. Full tang, ergonomic wood handle.',
                'applications' => [],
                'formulas' => [
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 1.00, 'unit' => 'Pieces'],
                ],
            ],
            [
                'sku' => 'IRR-PIPE2-3M',
                'name' => 'HDPE Irrigation Pipe (2 in)',
                'brand' => 'TurboFlux',
                'cat_slug' => 'irrigation',
                'category' => 'Irrigation',
                'product_type' => 'Irrigation',
                'price' => 180,
                'price_unit' => 'per piece',
                'stock_quantity' => 200,
                'stock_unit' => 'pieces',
                'package_size' => 3,
                'package_unit' => 'm',
                'packaging_type' => 'None',
                'reorder_threshold' => 30,
                'recommended_season' => 'both',
                'description' => 'UV-stabilized HDPE pipe for main irrigation lines. Chemical-resistant, durable, and easy to join with compression fittings.',
                'applications' => [],
                'formulas' => [
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 2.00, 'unit' => 'Pieces'],
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 2.00, 'unit' => 'Pieces'],
                ],
            ],
            [
                'sku' => 'IRR-DRIP100',
                'name' => 'Drip Irrigation Kit',
                'brand' => 'RainFit',
                'cat_slug' => 'irrigation',
                'category' => 'Irrigation',
                'product_type' => 'Irrigation',
                'price' => 1850,
                'price_unit' => 'per kit',
                'stock_quantity' => 30,
                'stock_unit' => 'kits',
                'package_size' => 100,
                'package_unit' => 'm',
                'packaging_type' => 'Box',
                'reorder_threshold' => 5,
                'recommended_season' => 'dry',
                'description' => 'Complete 100-meter drip irrigation kit for water-efficient vegetable farming. Reduces water use by up to 60%.',
                'applications' => [],
                'formulas' => [
                    ['crop' => 'Vegetables', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Kits'],
                    ['crop' => 'Vegetables', 'season' => 'wet', 'rate' => 1.00, 'unit' => 'Kits'],
                    ['crop' => 'Fruits', 'season' => 'dry', 'rate' => 1.00, 'unit' => 'Kits'],
                ],
            ],

            // ══════════════════════════════════════════════════════
        ];
    }

    private function catalogFeed(): array
    {
        return [
            // ANIMAL FEED & POST-HARVEST
            // ══════════════════════════════════════════════════════
            [
                'sku' => 'FEED-LAYER-25',
                'name' => 'Chicken Layer Mash',
                'brand' => 'B-Meg',
                'cat_slug' => 'animal-feed',
                'category' => 'Animal Feed',
                'product_type' => 'Feed',
                'price' => 980,
                'price_unit' => 'per sack',
                'stock_quantity' => 40,
                'stock_unit' => 'sacks',
                'package_size' => 25,
                'package_unit' => 'kg',
                'packaging_type' => 'Sack',
                'reorder_threshold' => 10,
                'recommended_season' => 'both',
                'description' => 'Complete mash feed for laying hens (18–20% protein). Supports high egg production, strong shells, and flock health.',
                'applications' => [],
                'formulas' => [],
            ],
            [
                'sku' => 'FEED-PIGSG-25',
                'name' => 'Pig Starter/Grower Feed',
                'brand' => 'B-Meg',
                'cat_slug' => 'animal-feed',
                'category' => 'Animal Feed',
                'product_type' => 'Feed',
                'price' => 1150,
                'price_unit' => 'per sack',
                'stock_quantity' => 35,
                'stock_unit' => 'sacks',
                'package_size' => 25,
                'package_unit' => 'kg',
                'packaging_type' => 'Sack',
                'reorder_threshold' => 10,
                'recommended_season' => 'both',
                'description' => 'High-performance starter/grower for pigs (weanling to 40 kg). 18% protein with added lysine for lean muscle development.',
                'applications' => [],
                'formulas' => [],
            ],
            [
                'sku' => 'POST-PPSACK25',
                'name' => 'PP Rice Grain Sack (25 kg)',
                'brand' => 'SackMaster',
                'cat_slug' => 'post-harvest-and-storage',
                'category' => 'Post-Harvest and Storage',
                'product_type' => 'Post-Harvest',
                'price' => 450,
                'price_unit' => 'per pack',
                'stock_quantity' => 100,
                'stock_unit' => 'packs',
                'package_size' => 25,
                'package_unit' => 'pcs',
                'packaging_type' => 'Pack',
                'reorder_threshold' => 20,
                'recommended_season' => 'both',
                'description' => 'Durable woven polypropylene sacks for palay, corn, and vegetable packing. Double-stitched for heavy loads.',
                'applications' => [],
                'formulas' => [],
            ],
        ];
    }
}
