<?php

namespace Tests\Feature;

use App\AI\AiLlmClient;
use App\AI\Prompts\HarvestReportPrompt;
use App\Models\GeneratedHarvestReport;
use App\Models\HarvestReport;
use App\Models\User;
use App\Services\HarvestReportInsightService;
use App\Services\HarvestReportNarrationService;
use App\Services\HarvestReportTextService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * Saved Actual Harvest Reports with deterministic explanations.
 *
 * The contract being defended: numbers are computed by PHP and frozen with
 * the report, plain templates word them without any external service, both
 * languages are stored at once, and later viewing/downloading stays offline.
 */
class GeneratedHarvestReportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $otherAdmin;

    private User $farmer;

    protected function setUp(): void
    {
        parent::setUp();

        // The developer .env has real keys; tests must never call a provider.
        Config::set('services.groq.key', null);
        Config::set('services.openrouter.key', null);

        $this->admin = $this->makeUser('Report Admin', 'admin');
        $this->otherAdmin = $this->makeUser('Other Admin', 'admin');
        $this->farmer = $this->makeUser('Report Farmer', 'farmer');
    }

    public function test_all_harvest_reports_has_one_generator_link_carrying_current_filters(): void
    {
        $this->seedHarvests();

        $html = $this->actingAs($this->admin)
            ->get(route('admin.harvests.reports', ['crop' => 'Rice', 'season' => 'wet']))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($html, 'class="btn-ai-report"'));
        $this->assertStringContainsString(
            e(route('admin.harvests.reports.generate') . '?crop=Rice&season=wet'),
            $html
        );
    }

    public function test_nav_lists_the_generator_under_report_and_request(): void
    {
        $item = collect(config('admin-nav.harvest.items'))
            ->first(fn (array $item) => $item['label'] === 'Generate report');

        $this->assertNotNull($item, 'Generate report is missing from the Report and Request dropdown.');
        $this->assertContains('admin.harvests.reports.generate', $item['routes']);
    }

    public function test_generator_is_admin_only_and_shows_an_empty_saved_list(): void
    {
        $this->actingAs($this->farmer)
            ->get(route('admin.harvests.reports.generate'))
            ->assertForbidden();

        $this->actingAs($this->otherAdmin)
            ->get(route('admin.harvests.reports.generate'))
            ->assertOk()
            ->assertSee('Report Scope', false)
            ->assertSee('Generate report');

        $this->actingAs($this->otherAdmin)
            ->get(route('admin.harvests.reports.generate', ['tab' => 'saved']))
            ->assertOk()
            ->assertSee('No Saved Harvest Reports Yet')
            ->assertSee('AI Insight', false);
    }

    public function test_generate_stays_focused_on_reporting_with_multiyear_filters(): void
    {
        $this->seedHarvests();

        $html = $this->actingAs($this->admin)
            ->get(route('admin.harvests.reports.generate', [
                'years' => ['2025', '2026'],
                'season' => 'wet',
            ]))
            ->assertOk()
            ->getContent();

        foreach ([
            'Harvest Report Generation',
            'Report Scope',
            'Generate report',
            'AI Insight',
            'id="ahr-ai-insight-open"',
        ] as $fragment) {
            $this->assertStringContainsString($fragment, $html);
        }

        // The charts were moved to the Harvest Performance page; the report
        // page now holds only the narrative and its supporting metrics.
        foreach ([
            'Year-by-Year Seasonal Performance',
            'Crop Output &amp; Unit Cost',
            'Wet vs. Dry Season',
        ] as $fragment) {
            $this->assertStringNotContainsString($fragment, $html);
        }

        $this->assertStringContainsString('2 records', $html);
        $this->assertStringNotContainsString('Leave a filter', $html);

        // Years are plain chips; filtering now happens in the browser with no
        // loader, fragment request, or full reload.
        $this->assertStringContainsString('ahr-year-chip', $html);
        $this->assertStringNotContainsString('ahr-year-tile', $html);
        $this->assertStringNotContainsString('ahr-year-meta', $html);
        $this->assertStringNotContainsString('window.location.href = url;', $html);
        $this->assertStringNotContainsString('ahr-filter-status', $html);
        $this->assertStringNotContainsString('Could not update the report', $html);
        $this->assertStringNotContainsString('incoming.id = id', $html);
        $this->assertStringNotContainsString("'X-AQ-Filter-Fragment'", $html);
        $this->assertStringContainsString('id="ahr-scope-data"', $html);
        $this->assertStringContainsString('data-filter-season=', $html);
        $this->assertStringContainsString('data-year-chip', $html);
        $this->assertStringContainsString('data-crop-chip', $html);
        $this->assertStringNotContainsString('<a class="ahr-year-chip', $html);
        $this->assertStringNotContainsString('<a class="ahr-season-btn', $html);
        $this->assertStringContainsString('<button type="button" class="ahr-year-chip', $html);
        $this->assertStringContainsString('<button type="button" class="ahr-season-btn', $html);
        $this->assertStringContainsString('ahr-i-chevron-down', $html);
        $this->assertStringContainsString('--ahr-line-sage', $html);
        $this->assertStringNotContainsString('border-color: var(--ahr-primary)', $html);

        // The generate tab is deliberately lean: title, tabs, then Report Scope.
        $titleAt = strpos($html, '>Harvest Report Generation</h1>');
        $topbarAt = strpos($html, 'class="ahr-topbar');
        $scopeAt = strpos($html, 'Report Scope');

        $this->assertNotFalse($titleAt);
        $this->assertNotFalse($topbarAt);
        $this->assertNotFalse($scopeAt);
        $this->assertLessThan($topbarAt, $titleAt);
        $this->assertLessThan($scopeAt, $topbarAt);
        $this->assertStringNotContainsString('Performance at a glance', $html);
        $this->assertStringNotContainsString('id="ahr-preview"', $html);

        // The old studio wording and underlined text controls are gone.
        $this->assertStringNotContainsString('AI report studio', $html);
        $this->assertStringNotContainsString('Ready to write your report', $html);
        $this->assertStringContainsString(
            '.ahr-link-btn { border: 0; background: none; padding: 0; cursor: pointer; font: inherit; font-size: 11.5px; font-weight: 600; color: var(--ahr-primary); text-decoration: none; }',
            $html
        );
        $this->assertStringContainsString('data-filter-toggle', $html);
        $this->assertStringNotContainsString('ahr-spinner', $html);
        $this->assertStringContainsString('id="ahr-generating-overlay"', $html);
        $this->assertStringContainsString('Preparing your report', $html);
        $this->assertStringContainsString("matches('#ahr-generate-form')", $html);
        $this->assertStringNotContainsString('id="ahr-kpi-year"', $html);
        $this->assertStringNotContainsString('Print / Export PDF', $html);
    }

    public function test_filter_requests_return_only_the_changing_fragments(): void
    {
        $this->seedHarvests();

        $response = $this->actingAs($this->admin)
            ->get(route('admin.harvests.reports.generate', ['season' => 'dry']), [
                'X-AQ-Filter-Fragment' => '1',
            ])
            ->assertOk()
            ->assertJsonStructure(['scopeHtml', 'previewHtml', 'recordsHtml', 'scopeText', 'url']);

        $data = $response->json();

        $this->assertStringContainsString('Report Scope', $data['scopeHtml']);
        $this->assertStringNotContainsString('Total Harvest Volume', $data['previewHtml']);
        $this->assertStringNotContainsString('Yield Efficiency &amp; Area', $data['previewHtml']);
        $this->assertStringNotContainsString('Production Expenses', $data['previewHtml']);
        $this->assertStringContainsString('Dry', $data['scopeText']);
        $this->assertStringNotContainsString('<html', $data['scopeHtml']);
        $this->assertStringNotContainsString('Ready to write your report', $data['previewHtml']);
    }

    public function test_harvest_performance_page_carries_the_charts_moved_off_the_ai_report(): void
    {
        $this->seedHarvests();

        $this->actingAs($this->admin)
            ->get(route('admin.harvests.index'))
            ->assertOk()
            ->assertSee('Year-by-Year Seasonal Performance')
            ->assertSee('Crop Output & Unit Cost', false)
            ->assertDontSee('Wet vs. Dry Season')
            // The chart fills the card instead of letterboxing a small chart
            // inside a fixed-height scroll box.
            ->assertSee('viewBox="0 0 1100 280"', false)
            ->assertSee('width:100%; height:auto; min-width:960px', false)
            ->assertDontSee('height:200px; overflow-x:auto', false)
            // All three metric buttons now switch real chart panels.
            ->assertSee('data-metric-panel="yield"', false)
            ->assertSee('data-metric-panel="rate" hidden', false)
            ->assertSee('data-metric-panel="expenses" hidden', false)
            ->assertSee('window.__aqMetricSwitchBound', false)
            // Expense axis labels are short and left-aligned so the peso sign
            // never runs off the left edge of the chart.
            ->assertSee('text-anchor="start"', false)
            ->assertSee('₱27k', false)
            ->assertSee('₱29k', false)
            // Wet season reads as a muted, matte blue rather than green or a
            // bright sky tone.
            ->assertSee('fill="#A9C9DF"', false)
            ->assertSee('background:#A9C9DF', false)
            ->assertSee('color:#55799B', false)
            ->assertSee('fill="#E3C9AF"', false)
            ->assertSee('background:#E3C9AF', false)
            ->assertSee('color:#8F6B4B', false)
            ->assertDontSee('fill="#1d8a3e"', false)
            ->assertDontSee('fill="#38BDF8"', false)
            ->assertDontSee('fill="#b45309"', false)
            ->assertDontSee('fill="#C08A5E"', false)
            ->assertDontSee('fill="#D2A47C"', false)
            ->assertDontSee('fill="#7BA7C7"', false)
            ->assertDontSee('fill="#D8B08A"', false)
            ->assertDontSee('rgba(180, 83, 9, ', false)
            ->assertDontSee('rgba(123, 167, 199, ', false)
            ->assertDontSee('rgba(216, 176, 138, ', false)
            ->assertDontSee('opacity=".9"', false)
            ->assertDontSee('seasonColor(s, 0.72)', false);
    }

    public function test_expenses_chart_uses_two_decimal_abbreviations(): void
    {
        $this->seedHarvests();
        HarvestReport::create([
            'user_id' => $this->farmer->id,
            'crop_type' => 'Rice',
            'season' => 'wet',
            'harvest_date' => '2027-06-10',
            'land_area' => 1,
            'actual_yield_metric_tons' => 1,
            'actual_total_expenses' => 1720000,
        ]);

        $html = $this->actingAs($this->admin)
            ->get(route('admin.harvests.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('₱1.72M', $html);
        $this->assertStringContainsString('text-anchor="start"', $html);
        $this->assertStringNotContainsString('₱1,720,000', $html);
    }

    public function test_scoped_csv_export_and_saved_report_deletion(): void
    {
        $this->seedHarvests();

        $csv = $this->actingAs($this->admin)
            ->get(route('admin.harvests.reports.generate.export', [
                'years' => ['2026'],
                'season' => 'wet',
            ]))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=utf-8');

        $this->assertStringContainsString('Rice', $csv->getContent());
        $this->assertStringContainsString('Corn', $csv->getContent());
        $this->assertStringNotContainsString('2025-03-05', $csv->getContent());

        $saved = $this->generateSavedReport();

        // Deletion is confirmed inside the app, never with a browser alert.
        $savedHtml = $this->actingAs($this->admin)
            ->get(route('admin.harvests.reports.generate', ['tab' => 'saved']))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString("confirm('Remove this saved report?')", $savedHtml);
        $this->assertStringContainsString('id="ahr-delete-modal"', $savedHtml);
        $this->assertStringContainsString('data-delete-trigger', $savedHtml);
        $this->assertStringContainsString('>Saved Reports</h2>', $savedHtml);
        $this->assertStringNotContainsString('Archived reports', $savedHtml);
        $this->assertStringNotContainsString('Prepared from the figures recorded for this scope', $savedHtml);

        // The saved list uses one download link that follows the report's
        // selected language, not separate EN/TL links.
        $this->assertSame(1, substr_count($savedHtml, '>Download report</a>'));
        $this->assertStringNotContainsString('Download EN', $savedHtml);
        $this->assertStringNotContainsString('Download TL', $savedHtml);
        $this->assertStringContainsString('lang=' . $saved->default_language, $savedHtml);

        // While the request runs, a centred in-app progress card replaces the
        // confirmation dialog so the deletion is unmistakable.
        $this->assertStringContainsString('id="ahr-delete-loading"', $savedHtml);
        $this->assertStringContainsString('class="ahr-delete-spinner"', $savedHtml);
        $this->assertStringContainsString('Deleting report', $savedHtml);
        $this->assertStringContainsString('id="ahr-delete-loading-name"', $savedHtml);

        $this->actingAs($this->otherAdmin)
            ->delete(route('admin.harvests.reports.generated.destroy', $saved))
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->delete(route('admin.harvests.reports.generated.destroy', $saved))
            ->assertRedirectContains('tab=saved');

        $this->assertSame(0, GeneratedHarvestReport::count());
    }

    public function test_generating_a_report_freezes_the_scoped_figures_and_both_languages(): void
    {
        $this->seedHarvests();

        $this->actingAs($this->admin)
            ->post(route('admin.harvests.reports.generate.store'), [
                'title' => 'Wet Rice 2026',
                'default_language' => 'tl',
                'filters' => [
                    'crop' => 'Rice',
                    'season' => 'wet',
                ],
            ])
            ->assertRedirectContains('/admin/harvests/reports/generated/');

        $saved = GeneratedHarvestReport::firstOrFail();

        $this->assertSame($this->admin->id, $saved->user_id);
        $this->assertSame('Report Admin', $saved->context['prepared_by']);
        $this->assertSame('Wet Rice 2026', $saved->title);
        $this->assertSame('tl', $saved->default_language);
        $this->assertSame(['crop' => 'Rice', 'season' => 'wet'], collect($saved->filters)->except('_report_ids')->all());
        $this->assertCount(1, $saved->filters['_report_ids']);
        $this->assertSame(1, $saved->context['totals']['reports']);
        $this->assertEquals(6.0, $saved->context['totals']['yield_tons']);

        foreach ([$saved->narrative_en, $saved->narrative_tl] as $narrative) {
            $this->assertStringContainsString('6.00', $narrative);
            $this->assertStringContainsString('1', $narrative);
            $this->assertStringNotContainsString('offline', strtolower($narrative));
            $this->assertStringNotContainsString('unavailable', strtolower($narrative));
        }

        $this->assertStringContainsString('Executive Summary', $saved->narrative_en);
        $this->assertStringContainsString('Buod ng Tagapagpaganap', $saved->narrative_tl);
        $this->assertSame('template', $saved->source);
        $this->assertNull($saved->model);
    }

    public function test_report_narrative_uses_formal_association_wording(): void
    {
        $context = [
            'coverage' => [
                'reports' => 2,
                'farmers' => 1,
                'first_harvest' => '2026-06-10',
                'last_harvest' => '2026-07-20',
                'weather_events_logged' => 0,
            ],
            'totals' => [
                'reports' => 2,
                'farmers' => 1,
                'area_ha' => 2.5,
                'yield_tons' => 12.5,
                'yield_per_ha' => 5.0,
                'expenses_php' => 25000.0,
                'expenses_per_ton' => 2000.0,
            ],
            'by_crop' => [['crop' => 'Rice', 'yield_tons' => 12.5]],
            'by_season' => [['season' => 'wet', 'label' => 'Wet Season', 'yield_tons' => 12.5]],
            'recent_vs_previous' => null,
        ];

        $narrative = app(HarvestReportTextService::class)->compose($context);

        foreach ([
            'Aquilala Irrigators Association, Inc.',
            'hereby submits',
            'Production Performance',
            'Crop and Seasonal Distribution',
            'Member Participation',
            'Data Verification',
            'Recommendations',
            '12.50 MT',
        ] as $fragment) {
            $this->assertStringContainsString($fragment, $narrative['en']);
        }

        foreach ([
            'Inihaharap ng Aquilala Irrigators Association, Inc.',
            'Pagganap sa Produksiyon',
            'Mga Rekomendasyon',
        ] as $fragment) {
            $this->assertStringContainsString($fragment, $narrative['tl']);
        }

        foreach ([
            'This report covers',
            'report(s)',
            'farmer(s)',
            'digest',
            'leaderboard',
            'weather claim',
            'Recommended Next Steps',
        ] as $fragment) {
            $this->assertStringNotContainsString($fragment, $narrative['en']);
            $this->assertStringNotContainsString($fragment, $narrative['tl']);
        }

        $this->assertSame('template', $narrative['source']);
    }

    public function test_generation_never_calls_the_llm(): void
    {
        $this->seedHarvests();

        $this->mock(AiLlmClient::class, function ($mock) {
            $mock->shouldNotReceive('completeJson');
        });

        $this->actingAs($this->admin)
            ->post(route('admin.harvests.reports.generate.store'), [
                'title' => 'Offline report',
                'default_language' => 'en',
                'filters' => ['season' => 'wet'],
            ])
            ->assertRedirectContains('/admin/harvests/reports/generated/');

        $saved = GeneratedHarvestReport::firstOrFail();

        $this->assertSame('template', $saved->source);
        $this->assertNull($saved->model);
    }

    public function test_report_prompt_accepts_array_filter_values(): void
    {
        $text = HarvestReportPrompt::user([], 'Scope', [
            'years' => ['2025', '2026'],
            'season' => 'wet',
        ]);

        $this->assertStringContainsString('Years: 2025, 2026', $text);
        $this->assertStringContainsString('Season: wet', $text);
    }

    public function test_default_report_title_no_longer_says_actual(): void
    {
        $this->seedHarvests();

        $this->actingAs($this->admin)
            ->post(route('admin.harvests.reports.generate.store'), [
                'default_language' => 'en',
                'filters' => ['years' => ['2026']],
            ])
            ->assertRedirect();

        $saved = GeneratedHarvestReport::firstOrFail();
        $title = $saved->title;

        $this->assertStringStartsWith('Harvest Report —', $title);
        $this->assertStringNotContainsString('Actual', $title);

        // Even older stored titles are shortened in the saved file list.
        $savedHtml = $this->actingAs($this->admin)
            ->get(route('admin.harvests.reports.generate', ['tab' => 'saved']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('>Harvest Report</h3>', $savedHtml);
        $this->assertStringNotContainsString('Actual Harvest Report', $savedHtml);
        $this->assertStringNotContainsString('Years: 2026', $savedHtml);

        // The page heading is short too; the years remain only inside the paper.
        $showHtml = $this->actingAs($this->admin)
            ->get(route('admin.harvests.reports.generated.show', $saved))
            ->assertOk()
            ->getContent();
        preg_match('/<h1 class="ahr-h1">(.*?)<\/h1>/s', $showHtml, $headingMatch);
        $heading = $headingMatch[1] ?? '';

        $this->assertSame('Harvest Report', $heading);
        $this->assertStringNotContainsString('Actual', $heading);
        $this->assertStringNotContainsString('Years:', $heading);
        $this->assertStringContainsString('Years:', $showHtml);
    }

    public function test_empty_selection_does_not_create_a_saved_report(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.harvests.reports.generate.store'), [
                'title' => 'Nothing',
                'default_language' => 'en',
                'filters' => ['crop' => 'Mango'],
            ])
            ->assertRedirect(route('admin.harvests.reports.generate', ['crop' => 'Mango']))
            ->assertSessionHas('error');

        $this->assertSame(0, GeneratedHarvestReport::count());
    }

    public function test_show_and_download_use_the_saved_copy_without_calling_the_model(): void
    {
        $this->seedHarvests();

        $saved = $this->generateSavedReport();

        // Showing and downloading read the frozen text. If either tried to
        // recompose it, this mock would fail the test.
        $this->mock(HarvestReportTextService::class, function ($mock) {
            $mock->shouldNotReceive('compose');
        });

        $show = $this->actingAs($this->admin)
            ->get(route('admin.harvests.reports.generated.show', $saved))
            ->assertOk();

        $show->assertSee($saved->title)
            ->assertSee('data-lang-panel="en"', false)
            ->assertSee('data-lang-panel="tl"', false)
            ->assertSee('data-lang-btn="tl"', false)
            ->assertSee('class="ahr-lang-switch"', false)
            ->assertSee('id="ahr-overview-toggle"', false)
            ->assertSee('All pages')
            ->assertSee('Download report')
            ->assertDontSee('Print / Export PDF')
            ->assertDontSee('window.print()', false)
            ->assertDontSee('Download EN')
            ->assertDontSee('Download TL')
            ->assertDontSee('AI Harvest Report · Saved copy')
            ->assertDontSee('AI offline', false);

        $showHtml = $show->getContent();
        // Two language panels are rendered up front; only one is visible.
        $this->assertSame(6, substr_count($showHtml, 'class="rp-sheet-frame"'));
        $this->assertStringContainsString("classList.toggle('overview')", $showHtml);
        $this->assertStringContainsString('ahr-report-paper-host.overview .rp-document', $showHtml);

        $download = $this->actingAs($this->admin)
            ->get(route('admin.harvests.reports.generated.download', [$saved, 'lang' => 'tl']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $pdf = $download->getContent();

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('-tl.pdf', (string) $download->headers->get('Content-Disposition'));
        $this->assertGreaterThan(1000, strlen($pdf));
        $this->assertSame(3, preg_match_all('/\/Type\s*\/Page\b/', $pdf));
    }

    public function test_report_language_choice_is_saved_and_used_for_download(): void
    {
        $this->seedHarvests();
        $saved = $this->generateSavedReport();

        $this->actingAs($this->admin)
            ->post(route('admin.harvests.reports.generated.language', $saved), ['language' => 'tl'])
            ->assertOk()
            ->assertJson(['language' => 'tl']);

        $this->assertSame('tl', $saved->fresh()->default_language);

        $showHtml = $this->actingAs($this->admin)
            ->get(route('admin.harvests.reports.generated.show', $saved))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-language="tl"', $showHtml);
        $this->assertStringContainsString('data-lang-panel="en" hidden', $showHtml);
        $this->assertStringNotContainsString('data-lang-panel="tl" hidden', $showHtml);
        $this->assertStringContainsString('Download report', $showHtml);
        $this->assertStringContainsString('id="ahr-download-confirm"', $showHtml);
        $this->assertStringContainsString('data-download-base-name=', $showHtml);
        $this->assertStringContainsString('-tl.pdf', $showHtml);

        $download = $this->actingAs($this->admin)
            ->get(route('admin.harvests.reports.generated.download', $saved))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF-', $download->getContent());
    }

    public function test_an_admin_cannot_read_another_admins_saved_report(): void
    {
        $this->seedHarvests();
        $saved = $this->generateSavedReport();

        $this->actingAs($this->otherAdmin)
            ->get(route('admin.harvests.reports.generated.show', $saved))
            ->assertForbidden();

        $this->actingAs($this->otherAdmin)
            ->get(route('admin.harvests.reports.generated.download', [$saved, 'lang' => 'en']))
            ->assertForbidden();
    }

    public function test_grounded_model_wording_is_saved_with_its_model_name(): void
    {
        $raw = json_encode([
            'en' => "### Executive Summary\nThis selection has 2 reports and 12.50 MT recorded.\n",
            'tl' => "### Buod ng Tagapagpaganap\nMay 2 ulat at 12.50 MT na naitala sa napiling tala.\n",
        ], JSON_UNESCAPED_UNICODE);

        $this->mock(AiLlmClient::class, function ($mock) use ($raw) {
            $mock->shouldReceive('completeJson')->once()->andReturn([
                'raw' => $raw,
                'model' => 'test-model',
            ]);
        });

        $result = app(HarvestReportNarrationService::class)->generate(
            $this->narrationContext(),
            'Grounded report',
            []
        );

        $this->assertSame('ai', $result['source']);
        $this->assertSame('test-model', $result['model']);
        $this->assertStringContainsString('12.50 MT', $result['en']);
        $this->assertStringContainsString('12.50 MT', $result['tl']);
    }

    public function test_ungrounded_model_wording_falls_back_to_the_deterministic_narrative(): void
    {
        $raw = json_encode([
            'en' => "### Executive Summary\nThis selection has 99 reports and 999.00 MT recorded.\n",
            'tl' => "### Buod ng Tagapagpaganap\nMay 99 ulat at 999.00 MT na naitala.\n",
        ], JSON_UNESCAPED_UNICODE);

        $this->mock(AiLlmClient::class, function ($mock) use ($raw) {
            $mock->shouldReceive('completeJson')->once()->andReturn([
                'raw' => $raw,
                'model' => 'drifting-model',
            ]);
        });

        $result = app(HarvestReportNarrationService::class)->generate(
            $this->narrationContext(),
            'Drifting report',
            []
        );

        $this->assertSame('fallback', $result['source']);
        $this->assertNull($result['model']);
        $this->assertStringContainsString('12.50', $result['en']);
        $this->assertStringContainsString('12.50', $result['tl']);
        $this->assertStringNotContainsString('999.00', $result['en']);
        $this->assertStringNotContainsString('999.00', $result['tl']);
    }

    public function test_saved_report_view_exposes_the_ai_insight_drawer(): void
    {
        $this->seedHarvests();
        $saved = $this->generateSavedReport();

        $showHtml = $this->actingAs($this->admin)
            ->get(route('admin.harvests.reports.generated.show', $saved))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="ahr-ai-insight-open"', $showHtml);
        $this->assertStringContainsString('id="ahr-ai-insight-panel"', $showHtml);
        $this->assertStringContainsString('AI Insight', $showHtml);
        $this->assertStringNotContainsString('Report Guide', $showHtml);
        $this->assertStringContainsString('aria-label="Close AI insight"', $showHtml);
        $this->assertStringNotContainsString('Supplementary explanation', $showHtml);
        $this->assertStringContainsString(
            e(route('admin.harvests.reports.generated.insight', $saved)),
            $showHtml
        );
        $this->assertStringContainsString("host.getAttribute('data-insight-url')", $showHtml);
    }

    public function test_insight_uses_deterministic_explanation_when_no_provider_is_configured(): void
    {
        $this->seedHarvests();
        $saved = $this->generateSavedReport();

        // No provider key is configured in setUp(), so the real client returns
        // null without any network call and the fallback path is exercised.
        $payload = $this->actingAs($this->admin)
            ->postJson(route('admin.harvests.reports.generated.insight', $saved), ['language' => 'en'])
            ->assertOk()
            ->json();

        $this->assertSame('fallback', $payload['source']);
        $this->assertSame('Guide from saved figures', $payload['source_label']);
        $this->assertSame('en', $payload['language']);
        $this->assertArrayHasKey('content', $payload);
        $this->assertStringContainsString('9.50 MT', $payload['headline']);
        $this->assertStringContainsString('2 harvest records', $payload['summary']);
        $this->assertCount(4, $payload['stats']);
        $this->assertSame('9.50 MT', $payload['stats'][0]['value']);
        $this->assertSame('₱2,842.11', $payload['stats'][3]['value']);
        $this->assertCount(4, $payload['sections']);
        $this->assertSame('Best year', $payload['sections'][0]['title']);
        $this->assertStringContainsString('Rice', $payload['sections'][2]['text']);
        $this->assertCount(2, $payload['charts']);
        $this->assertSame('season', $payload['charts'][0]['key']);
        $this->assertCount(3, $payload['takeaways']);
        $this->assertStringContainsString('Ask your officer', $payload['question']);
        $this->assertStringContainsString('9.50 MT', $payload['text']);
        $this->assertStringContainsString('Rice', $payload['text']);
        $this->assertStringContainsString('Best year', $payload['text']);
        $this->assertStringContainsString('Wet vs dry season', $payload['text']);
        $this->assertStringContainsString('Top crops', $payload['text']);
        $this->assertStringContainsString('Land and cost', $payload['text']);
        $this->assertStringContainsString('MT = metric ton', $payload['glossary']);
        $this->assertFalse($payload['cached']);

        $cached = $this->actingAs($this->admin)
            ->postJson(route('admin.harvests.reports.generated.insight', $saved), ['language' => 'en'])
            ->assertOk()
            ->json();

        $this->assertFalse($cached['cached']);
        $this->assertSame($payload['text'], $cached['text']);
        $this->assertSame([], $saved->fresh()->aiInsightFor('en'));
    }

    public function test_fallback_guide_uses_plain_tagalog_cards(): void
    {
        $this->seedHarvests();
        $saved = $this->generateSavedReport();

        $payload = $this->actingAs($this->admin)
            ->postJson(route('admin.harvests.reports.generated.insight', $saved), ['language' => 'tl'])
            ->assertOk()
            ->json();

        $this->assertSame('fallback', $payload['source']);
        $this->assertSame('tl', $payload['language']);
        $this->assertStringContainsString('Ang ulat na ito ay may 9.50 MT', $payload['headline']);
        $this->assertSame('Kabuuang ani', $payload['stats'][0]['label']);
        $this->assertSame('Pinakamalakas na taon', $payload['sections'][0]['title']);
        $this->assertSame('Tag-araw at tag-ulan', $payload['sections'][1]['title']);
        $this->assertSame('Pangunahing pananim', $payload['sections'][2]['title']);
        $this->assertStringContainsString('Itanong sa opisyal', $payload['question']);
        $this->assertStringContainsString('MT = metric ton', $payload['glossary']);
        $this->assertStringNotContainsString('Report scope', $payload['text']);
    }

    public function test_saved_report_fallback_is_retried_when_a_provider_becomes_available(): void
    {
        $this->seedHarvests();
        $saved = $this->generateSavedReport();

        $unavailable = Mockery::mock(AiLlmClient::class);
        $unavailable->shouldReceive('completeJson')->once()->andReturn(null);
        $unavailable->shouldReceive('available')->once()->andReturn(false);
        $unavailable->shouldReceive('provider')->once()->andReturn('groq');

        $fallback = (new HarvestReportInsightService($unavailable))->forReport($saved->fresh(), 'en');
        $this->assertSame('fallback', $fallback['source']);
        $this->assertSame([], $saved->fresh()->aiInsightFor('en'));

        $raw = json_encode([
            'headline' => 'This report shows 9.50 MT of harvest from 2 records, led by Rice.',
            'summary' => 'This guide looks at 2 harvest records from 2 farmers. It covers 2026. The figures come only from the saved records in this report.',
            'sections' => [
                ['title' => 'Best year', 'text' => '2026 had 9.50 MT from 2 records. There is no other year in this selection to compare.'],
                ['title' => 'Wet vs dry season', 'text' => 'All recorded harvest came from the wet season: 9.50 MT. No dry-season records are in this selection.'],
                ['title' => 'Top crops', 'text' => 'Rice was the top crop with 6.00 MT (63%). Corn came next with 3.50 MT (37%).'],
                ['title' => 'Land and cost', 'text' => '2.50 ha produced 9.50 MT, or about 3.80 MT per hectare. Average spending was ₱2,842.11 per MT.'],
            ],
            'takeaways' => [
                '2026 had 9.50 MT.',
                'The wet season produced all 9.50 MT.',
                'Rice was the biggest crop with 6.00 MT.',
            ],
            'question' => 'Ask your officer: What was different in 2026?',
        ], JSON_UNESCAPED_UNICODE);

        $available = Mockery::mock(AiLlmClient::class);
        $available->shouldReceive('completeJson')->once()->andReturn([
            'raw' => $raw,
            'model' => 'available-model',
        ]);
        $payload = (new HarvestReportInsightService($available))->forReport($saved->fresh(), 'en');

        $this->assertSame('ai', $payload['source']);
        $this->assertSame('available-model', $payload['model']);
    }

    public function test_preview_insight_uses_the_current_filter_selection_and_llm(): void
    {
        $this->seedHarvests();
        Config::set('services.ai.provider', 'groq');
        Config::set('services.groq.key', 'test-key');
        Config::set('services.groq.harvest_model', 'harvest-test-model');
        $raw = json_encode([
            'headline' => 'This report shows 6.00 MT of harvest from 1 record, led by Rice.',
            'summary' => 'This guide looks at 1 harvest record from 1 farmer. It covers 2026 and focuses on Rice records and the wet season. The figures come only from the saved records in this report.',
            'sections' => [
                ['title' => 'Best year', 'text' => '2026 had 6.00 MT from 1 record. There is no other year in this selection to compare.'],
                ['title' => 'Wet vs dry season', 'text' => 'All recorded harvest came from the wet season: 6.00 MT. No dry-season records are in this selection.'],
                ['title' => 'Top crops', 'text' => 'Rice was the top crop with 6.00 MT (100%). It was the only crop in this selection.'],
                ['title' => 'Land and cost', 'text' => '1.50 ha produced 6.00 MT, or about 4.00 MT per hectare. Average spending was ₱3,000.00 per MT.'],
            ],
            'takeaways' => [
                '2026 had 6.00 MT.',
                'The wet season produced all 6.00 MT.',
                'Rice was the biggest crop with 6.00 MT.',
            ],
            'question' => 'Ask your officer: What was different in 2026?',
        ], JSON_UNESCAPED_UNICODE);

        Http::fake([
            'api.groq.com/*' => Http::response([
                'choices' => [['message' => ['content' => $raw]]],
            ]),
        ]);

        $payload = $this->actingAs($this->admin)
            ->postJson(route('admin.harvests.reports.generate.insight'), [
                'filters' => [
                    'q' => '',
                    'farmer' => '',
                    'month' => '',
                    'year' => '',
                    'crop' => '',
                    'years' => ['2026'],
                    'crops' => ['Rice'],
                    'season' => 'wet',
                    'filtersOpen' => true,
                ],
                'language' => 'en',
            ])
            ->assertOk()
            ->json();

        $this->assertSame('ai', $payload['source']);
        $this->assertSame('harvest-test-model', $payload['model']);
        $this->assertSame('AI-assisted guide', $payload['source_label']);
        $this->assertStringContainsString('6.00 MT', $payload['headline']);
        $this->assertStringContainsString('6.00 MT', $payload['text']);
        Http::assertSent(function ($request) {
            $messages = $request->data()['messages'] ?? [];
            $userMessage = collect($messages)->firstWhere('role', 'user')['content'] ?? '';

            return str_contains($request->url(), 'api.groq.com') === true
                && ($request->data()['model'] ?? null) === 'harvest-test-model'
                && str_contains($userMessage, '"yield_tons": "6.00"') === true;
        });
    }

    public function test_insight_rejects_a_crop_year_pairing_that_is_not_in_the_report(): void
    {
        $this->seedHarvests();
        Config::set('services.ai.provider', 'groq');
        Config::set('services.groq.key', 'test-key');
        Config::set('services.groq.harvest_model', 'harvest-test-model');
        $raw = json_encode([
            'headline' => 'Rice led the harvest with 6.00 MT in 2026.',
            'summary' => 'This guide looks at 1 harvest record from 1 farmer. It covers 2026 and focuses on Rice records and the wet season. The figures come only from the saved records in this report.',
            'sections' => [
                ['title' => 'Best year', 'text' => '2026 had 6.00 MT from 1 record. There is no other year in this selection to compare.'],
                ['title' => 'Wet vs dry season', 'text' => 'All recorded harvest came from the wet season: 6.00 MT. No dry-season records are in this selection.'],
                ['title' => 'Top crops', 'text' => 'Rice was the top crop with 6.00 MT (100%). It was the only crop in this selection.'],
                ['title' => 'Land and cost', 'text' => '1.50 ha produced 6.00 MT, or about 4.00 MT per hectare. Average spending was ₱3,000.00 per MT.'],
            ],
            'takeaways' => [
                '2026 had 6.00 MT.',
                'The wet season produced all 6.00 MT.',
                'Rice was the biggest crop with 6.00 MT.',
            ],
            'question' => 'Ask your officer: What was different in 2026?',
        ], JSON_UNESCAPED_UNICODE);

        Http::fake([
            'api.groq.com/*' => Http::response([
                'choices' => [['message' => ['content' => $raw]]],
            ]),
        ]);

        $payload = $this->actingAs($this->admin)
            ->postJson(route('admin.harvests.reports.generate.insight'), [
                'filters' => [
                    'q' => '',
                    'farmer' => '',
                    'month' => '',
                    'year' => '',
                    'crop' => '',
                    'years' => ['2026'],
                    'crops' => ['Rice'],
                    'season' => 'wet',
                    'filtersOpen' => true,
                ],
                'language' => 'en',
            ])
            ->assertOk()
            ->json();

        $this->assertSame('fallback', $payload['source']);
        $this->assertSame('Guide from saved figures', $payload['source_label']);
        $this->assertStringContainsString('6.00 MT', $payload['text']);
        $this->assertStringNotContainsString('Rice led the harvest with 6.00 MT in 2026', $payload['text']);
    }

    public function test_grounded_ai_insight_is_cached_per_language(): void
    {
        $this->seedHarvests();
        $saved = $this->generateSavedReport();
        $raw = json_encode([
            'headline' => 'This report shows 9.50 MT of harvest from 2 records, led by Rice.',
            'summary' => 'This guide looks at 2 harvest records from 2 farmers. It covers 2026. The figures come only from the saved records in this report.',
            'sections' => [
                ['title' => 'Best year', 'text' => '2026 had 9.50 MT from 2 records. There is no other year in this selection to compare.'],
                ['title' => 'Wet vs dry season', 'text' => 'All recorded harvest came from the wet season: 9.50 MT. No dry-season records are in this selection.'],
                ['title' => 'Top crops', 'text' => 'Rice was the top crop with 6.00 MT (63%). Corn came next with 3.50 MT (37%).'],
                ['title' => 'Land and cost', 'text' => '2.50 ha produced 9.50 MT, or about 3.80 MT per hectare. Average spending was ₱2,842.11 per MT.'],
            ],
            'takeaways' => [
                '2026 had 9.50 MT.',
                'The wet season produced all 9.50 MT.',
                'Rice was the biggest crop with 6.00 MT.',
            ],
            'question' => 'Ask your officer: What was different in 2026?',
        ], JSON_UNESCAPED_UNICODE);

        $this->mock(AiLlmClient::class, function ($mock) use ($raw) {
            $mock->shouldReceive('completeJson')->once()->andReturn([
                'raw' => $raw,
                'model' => 'llama-3.3-insight',
            ]);
        });

        $payload = $this->actingAs($this->admin)
            ->postJson(route('admin.harvests.reports.generated.insight', $saved), ['language' => 'en'])
            ->assertOk()
            ->json();

        $this->assertSame('ai', $payload['source']);
        $this->assertSame('llama-3.3-insight', $payload['model']);
        $this->assertSame('AI-assisted guide', $payload['source_label']);

        $again = $this->actingAs($this->admin)
            ->postJson(route('admin.harvests.reports.generated.insight', $saved), ['language' => 'en'])
            ->assertOk()
            ->json();

        $this->assertTrue($again['cached']);
        $this->assertSame($payload['text'], $again['text']);
    }

    public function test_ungrounded_ai_insight_falls_back_to_saved_figures(): void
    {
        $this->seedHarvests();
        $saved = $this->generateSavedReport();
        $raw = json_encode([
            'text' => "- What the report shows: 99 records and 999.00 MT are saved.\n"
                . "- Why the figures matter: Rice contributes 888.00 MT.\n"
                . "- Data note: Official figures remain in the saved report.",
        ], JSON_UNESCAPED_UNICODE);

        $this->mock(AiLlmClient::class, function ($mock) use ($raw) {
            $mock->shouldReceive('completeJson')->once()->andReturn([
                'raw' => $raw,
                'model' => 'drifting-insight',
            ]);
        });

        $payload = $this->actingAs($this->admin)
            ->postJson(route('admin.harvests.reports.generated.insight', $saved), ['language' => 'tl'])
            ->assertOk()
            ->json();

        $this->assertSame('fallback', $payload['source']);
        $this->assertNull($payload['model']);
        $this->assertSame('tl', $payload['language']);
        $this->assertStringContainsString('9.50 MT', $payload['text']);
        $this->assertStringNotContainsString('999.00', $payload['text']);
    }

    public function test_another_admin_cannot_request_a_saved_report_insight(): void
    {
        $this->seedHarvests();
        $saved = $this->generateSavedReport();

        $this->actingAs($this->otherAdmin)
            ->postJson(route('admin.harvests.reports.generated.insight', $saved), ['language' => 'en'])
            ->assertForbidden();
    }

    // ── Helpers ───────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function narrationContext(): array
    {
        return [
            'coverage' => [
                'reports' => 2,
                'farmers' => 2,
                'crops' => ['Rice'],
                'seasons' => ['wet'],
            ],
            'totals' => [
                'reports' => 2,
                'farmers' => 2,
                'area_ha' => 3.0,
                'yield_tons' => 12.5,
                'yield_per_ha' => 4.167,
                'expenses_php' => 25000.0,
                'expenses_per_ton' => 2000.0,
            ],
            'by_crop' => [],
            'by_season' => [],
            'weather_events' => [],
            'recent_vs_previous' => null,
        ];
    }

    private function generateSavedReport(): GeneratedHarvestReport
    {
        $this->actingAs($this->admin)
            ->post(route('admin.harvests.reports.generate.store'), [
                'title' => 'Saved Wet Report',
                'default_language' => 'en',
                'filters' => ['season' => 'wet'],
            ])
            ->assertRedirect();

        return GeneratedHarvestReport::firstOrFail();
    }

    private function makeUser(string $name, string $role): User
    {
        return User::create([
            'name' => $name,
            'first_name' => explode(' ', $name)[0],
            'last_name' => explode(' ', $name)[1] ?? 'Test',
            'email' => strtolower(str_replace(' ', '_', $name)) . '_' . uniqid() . '@example.com',
            'role' => $role,
            'password' => 'password123',
        ]);
    }

    private function seedHarvests(): void
    {
        foreach ([
            ['user_id' => $this->farmer->id, 'crop_type' => 'Rice', 'season' => 'wet', 'harvest_date' => '2026-06-10', 'land_area' => 1.5, 'actual_yield_metric_tons' => 6.0, 'actual_total_expenses' => 18000],
            ['user_id' => $this->farmer->id, 'crop_type' => 'Corn', 'season' => 'wet', 'harvest_date' => '2026-07-20', 'land_area' => 1.0, 'actual_yield_metric_tons' => 3.5, 'actual_total_expenses' => 9000],
            ['user_id' => $this->farmer->id, 'crop_type' => 'Rice', 'season' => 'dry', 'harvest_date' => '2025-03-05', 'land_area' => 1.0, 'actual_yield_metric_tons' => 4.0, 'actual_total_expenses' => 10000],
        ] as $row) {
            HarvestReport::create($row);
        }
    }
}
