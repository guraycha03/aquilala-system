<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrandDashboardLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_aquilala_brand_links_to_dashboard_from_header_and_sidebar(): void
    {
        $farmer = User::create([
            'name' => 'Brand Link Farmer',
            'first_name' => 'Brand',
            'last_name' => 'Link',
            'email' => 'brand_link_farmer@example.com',
            'role' => 'farmer',
            'password' => 'password123',
        ]);

        $html = $this->actingAs($farmer)
            ->get(route('farmer.recommendations.index'))
            ->assertOk()
            ->getContent();

        $href = 'href="'.route('dashboard.redirect').'"';

        $this->assertGreaterThanOrEqual(2, substr_count($html, $href));

        // Both brand links (the mobile header brand and the sidebar brand)
        // must be labelled for screen readers. The wording may carry a brand
        // prefix, so assert on the meaning rather than one exact string.
        $this->assertSame(
            2,
            preg_match_all('/aria-label="[^"]*Go to your dashboard"/', $html),
            'Expected both brand links to carry a dashboard aria-label'
        );
    }
}
