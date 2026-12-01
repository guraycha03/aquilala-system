<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\DecisionFormula;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\User;
use App\Services\QuotableProductService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuotationProductSelectionTest extends TestCase
{
    use RefreshDatabase;

    private User $store;

    private User $farmer;

    private Product $riceFertilizer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = User::create([
            'name' => 'Green Valley Store',
            'first_name' => 'Green',
            'last_name' => 'Valley',
            'email' => 'quote-store-'.uniqid().'@example.com',
            'role' => 'store_owner',
            'password' => 'password123',
        ]);
        $this->farmer = User::create([
            'name' => 'Juan Dela Cruz',
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'email' => 'quote-farmer-'.uniqid().'@example.com',
            'role' => 'farmer',
            'password' => 'password123',
        ]);

        $fertilizer = Category::create([
            'name' => 'Fertilizer',
            'slug' => 'quotation-fertilizer-'.uniqid(),
        ]);
        $this->riceFertilizer = Product::create([
            'user_id' => $this->store->id,
            'category_id' => $fertilizer->id,
            'category' => 'Fertilizer',
            'name' => 'Rice Urea',
            'sku' => 'RICE-UREA-'.uniqid(),
            'price' => 100,
            'stock_quantity' => 20,
            'reorder_threshold' => 2,
            'recommended_season' => 'both',
            'status' => 'active',
        ]);
        $this->riceFertilizer->cropTypes()->create(['crop_type' => 'Rice']);
        DecisionFormula::create([
            'crop_type' => 'Rice',
            'season' => 'wet',
            'product_id' => $this->riceFertilizer->id,
            'rate_per_hectare' => 4,
            'unit' => 'kg',
        ]);
    }

    public function test_product_link_opens_a_crop_and_season_specific_form_with_that_product_preselected(): void
    {
        $this->actingAs($this->farmer)
            ->get(route('farmer.products.show', $this->riceFertilizer))
            ->assertOk()
            ->assertSee(route('farmer.quotations.request', ['product_id' => $this->riceFertilizer->id]), false);

        $this->actingAs($this->farmer)
            ->get(route('farmer.quotations.request', ['product_id' => $this->riceFertilizer->id]))
            ->assertOk()
            ->assertSee('Rice Urea')
            ->assertSee('seasons_by_crop', false)
            ->assertSee('Rice');

        $context = app(QuotableProductService::class)->contextFor($this->riceFertilizer->fresh([
            'category.parent',
            'cropTypes',
            'decisionFormulas',
        ]));
        $this->assertSame(['Rice'], $context['crops']);
        $this->assertSame(['wet'], $context['seasons_by_crop']['Rice']);
    }

    public function test_products_endpoint_only_returns_products_compatible_with_the_selected_crop_and_season(): void
    {
        $tools = Category::create([
            'name' => 'Farm Tools',
            'slug' => 'quotation-tools-'.uniqid(),
        ]);
        $tool = Product::create([
            'user_id' => $this->store->id,
            'category_id' => $tools->id,
            'category' => 'Farm Tools',
            'name' => 'Rice Hoe',
            'sku' => 'RICE-HOE-'.uniqid(),
            'price' => 50,
            'stock_quantity' => 10,
            'reorder_threshold' => 1,
            'recommended_season' => 'both',
            'status' => 'active',
        ]);
        $tool->cropTypes()->create(['crop_type' => 'Rice']);

        $wetProducts = $this->actingAs($this->farmer)->getJson(
            route('farmer.quotations.products', ['crop_type' => 'Rice', 'season' => 'wet'])
        )->assertOk()->json();

        $dryProducts = $this->getJson(
            route('farmer.quotations.products', ['crop_type' => 'Rice', 'season' => 'dry'])
        )->assertOk()->json();

        $this->assertSame([$this->riceFertilizer->id], array_column($wetProducts, 'id'));
        $this->assertSame([], $dryProducts);
    }

    public function test_selected_product_is_saved_with_its_configured_quantity(): void
    {
        $response = $this->actingAs($this->farmer)->post(route('farmer.quotations.store'), [
            'crop_type' => 'Rice',
            'season' => 'wet',
            'land_area' => 1,
            'soil_type' => 'clay_loam',
            'weather_context' => 'normal',
            'selected_product_ids' => json_encode([$this->riceFertilizer->id]),
            'valid_days' => 7,
        ]);

        $response->assertRedirect();
        $item = QuotationItem::query()->firstOrFail();
        $this->assertSame($this->riceFertilizer->id, $item->product_id);
        $this->assertSame(4.0, (float) $item->calculated_quantity);
    }

    public function test_selected_product_is_rejected_when_the_formula_does_not_cover_the_chosen_season(): void
    {
        $this->actingAs($this->farmer)->from(route('farmer.quotations.request'))->post(
            route('farmer.quotations.store'),
            [
                'crop_type' => 'Rice',
                'season' => 'dry',
                'land_area' => 1,
                'soil_type' => 'clay_loam',
                'weather_context' => 'normal',
                'selected_product_ids' => json_encode([$this->riceFertilizer->id]),
                'valid_days' => 7,
            ]
        )->assertRedirect(route('farmer.quotations.request'))
            ->assertSessionHasErrors('selected_product_ids');

        $this->assertDatabaseCount('quotations', 0);
    }

    public function test_removed_product_is_not_silently_added_back_to_an_empty_selection(): void
    {
        $this->actingAs($this->farmer)->from(route('farmer.quotations.request'))->post(
            route('farmer.quotations.store'),
            [
                'crop_type' => 'Rice',
                'season' => 'wet',
                'land_area' => 1,
                'soil_type' => 'clay_loam',
                'weather_context' => 'normal',
                'selected_product_ids' => '[]',
                'deselected_product_ids' => json_encode([$this->riceFertilizer->id]),
                'valid_days' => 7,
            ]
        )->assertRedirect(route('farmer.quotations.request'))
            ->assertSessionHasErrors('selected_products');

        $this->assertDatabaseCount('quotations', 0);
    }

    public function test_removed_product_is_excluded_when_the_engine_auto_suggests_other_products(): void
    {
        $alternative = Product::create([
            'user_id' => $this->store->id,
            'category_id' => $this->riceFertilizer->category_id,
            'category' => 'Fertilizer',
            'name' => 'Rice NPK',
            'sku' => 'RICE-NPK-'.uniqid(),
            'price' => 50,
            'stock_quantity' => 20,
            'reorder_threshold' => 2,
            'recommended_season' => 'both',
            'status' => 'active',
        ]);
        DecisionFormula::create([
            'crop_type' => 'Rice',
            'season' => 'wet',
            'product_id' => $alternative->id,
            'rate_per_hectare' => 2,
            'unit' => 'kg',
        ]);

        $response = $this->actingAs($this->farmer)->post(route('farmer.quotations.store'), [
            'crop_type' => 'Rice',
            'season' => 'wet',
            'land_area' => 1,
            'soil_type' => 'clay_loam',
            'weather_context' => 'normal',
            'selected_product_ids' => '[]',
            'deselected_product_ids' => json_encode([$this->riceFertilizer->id]),
            'valid_days' => 7,
        ]);

        $response->assertRedirect();
        $quotationId = Quotation::query()->latest('id')->value('id');
        $this->assertNotNull($quotationId);
        $this->assertDatabaseHas('quotation_items', [
            'quotation_id' => $quotationId,
            'product_id' => $alternative->id,
        ]);
        $this->assertDatabaseMissing('quotation_items', [
            'quotation_id' => $quotationId,
            'product_id' => $this->riceFertilizer->id,
        ]);
    }

    public function test_new_products_can_be_tagged_with_recommended_crops(): void
    {
        $this->actingAs($this->store)
            ->get(route('store.products.create'))
            ->assertOk()
            ->assertSee('name="crop_types[]"', false)
            ->assertSee('type="checkbox"', false)
            ->assertSee('Rice');

        $this->actingAs($this->store)
            ->post(route('store.products.store'), [
                'name' => 'Corn Seed',
                'sku' => 'CORN-SEED-'.uniqid(),
                'category_id' => $this->riceFertilizer->category_id,
                'price' => 100,
                'stock_quantity' => 10,
                'reorder_threshold' => 1,
                'recommended_season' => 'both',
                'status' => 'active',
                'crop_types' => ['Rice'],
            ])
            ->assertRedirect(route('store.storefront.index'));

        $product = Product::query()->where('name', 'Corn Seed')->firstOrFail();
        $this->assertDatabaseHas('product_crop_types', [
            'product_id' => $product->id,
            'crop_type' => 'Rice',
        ]);
    }

    public function test_edit_crop_checkboxes_show_saved_tags(): void
    {
        $response = $this->actingAs($this->store)
            ->get(route('store.products.edit', $this->riceFertilizer));

        $response->assertOk();
        $html = $response->getContent();
        $this->assertTrue(str_contains($html, 'type="checkbox"'), 'The crop list should use checkboxes.');
        $this->assertMatchesRegularExpression(
            '/<input[^>]*value="Rice"[^>]*checked(?:="checked")?[^>]*>/',
            $html,
            'Saved crop tags should be checked.'
        );
    }

    public function test_updating_edit_crop_checkboxes_syncs_saved_tags(): void
    {
        $this->actingAs($this->store)
            ->put(route('store.products.update', $this->riceFertilizer), [
                'name' => $this->riceFertilizer->name,
                'sku' => $this->riceFertilizer->sku,
                'category_id' => $this->riceFertilizer->category_id,
                'price' => $this->riceFertilizer->price,
                'stock_quantity' => $this->riceFertilizer->stock_quantity,
                'reorder_threshold' => $this->riceFertilizer->reorder_threshold,
                'recommended_season' => 'both',
                'status' => 'active',
                'crop_types' => ['Corn'],
            ])
            ->assertRedirect();

        $this->assertDatabaseMissing('product_crop_types', [
            'product_id' => $this->riceFertilizer->id,
            'crop_type' => 'Rice',
        ]);
        $this->assertDatabaseHas('product_crop_types', [
            'product_id' => $this->riceFertilizer->id,
            'crop_type' => 'Corn',
        ]);
    }
}
