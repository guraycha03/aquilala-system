<?php

namespace App\Services;

use App\AI\AiLlmClient;
use App\AI\Prompts\HarvestReportInsightPrompt;
use App\Models\GeneratedHarvestReport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * On-demand, plain-language guide for an already-saved harvest report.
 *
 * The official report is already written deterministically by
 * HarvestReportTextService. This service only reads that frozen snapshot and
 * explains it in the viewer. The model writes the friendly wording, while PHP
 * supplies the figures, chart values and fallback copy. If the model is
 * unavailable or its answer drifts from the saved figures, the same visual
 * guide is built entirely from the report.
 */
class HarvestReportInsightService
{
    /**
     * Bump this when the cached shape changes so older text-only entries are
     * regenerated instead of being rendered by the new card layout.
     */
    private const CACHE_VERSION = 2;

    public function __construct(private readonly AiLlmClient $llm) {}

    /**
     * @return array<string, mixed>
     */
    public function forReport(GeneratedHarvestReport $report, string $language): array
    {
        $language = $language === 'tl' ? 'tl' : 'en';
        $digest = $this->digest($report);
        $hash = hash('sha256', json_encode($digest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $cached = $report->aiInsightFor($language);
        $cachedContent = $cached['content'] ?? null;

        if (
            is_array($cachedContent) === true
            && ($cached['version'] ?? 0) === self::CACHE_VERSION
            && ($cached['source'] ?? null) === 'ai'
            && ($cached['hash'] ?? null) === $hash
            && $this->hasContentShape($cachedContent)
        ) {
            return $this->result(
                $cachedContent,
                'ai',
                isset($cached['model']) ? (string) $cached['model'] : null,
                true,
                $language
            );
        }

        $result = $this->generate($digest, $language);

        if ($result['source'] === 'ai') {
            $this->cache($report, $language, [
                'content' => $result['content'],
                'source' => $result['source'],
                'model' => $result['model'],
                'hash' => $hash,
                'version' => self::CACHE_VERSION,
                'generated_at' => now()->toIso8601String(),
            ]);
        }

        return $result;
    }

    /**
     * Generate an uncached insight for the current report-builder selection.
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $visual
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function forPreview(array $context, array $visual, array $filters, string $language): array
    {
        $language = $language === 'tl' ? 'tl' : 'en';
        $digest = $this->digestData($context, $visual, $filters, '');

        return $this->generate($digest, $language);
    }

    /**
     * Build the visual guide without waiting for a provider.
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $visual
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function fallbackForPreview(array $context, array $visual, array $filters, string $language = 'en'): array
    {
        $language = $language === 'tl' ? 'tl' : 'en';
        $digest = $this->digestData($context, $visual, $filters, '');

        return $this->result($this->content($digest, $language), 'fallback', null, false, $language);
    }

    /**
     * @param  array<string, mixed>  $digest
     * @return array<string, mixed>
     */
    private function generate(array $digest, string $language): array
    {
        $fallback = $this->content($digest, $language);

        if ((int) $digest['reports'] === 0) {
            return $this->result($fallback, 'fallback', null, false, $language);
        }

        try {
            $completion = $this->llm->completeJson(
                [
                    ['role' => 'system', 'content' => HarvestReportInsightPrompt::system()],
                    ['role' => 'user', 'content' => HarvestReportInsightPrompt::user($digest, $language)],
                ]
            );

            if (is_array($completion) === false) {
                if ($this->llm->available() === false) {
                    Log::warning('Harvest report insight is using the report-based guide because no AI provider key is configured.', [
                        'provider' => $this->llm->provider(),
                    ]);
                }

                return $this->result($fallback, 'fallback', null, false, $language);
            }

            $decoded = $this->decode((string) ($completion['raw'] ?? ''));

            if ($this->acceptable($decoded, $digest)) {
                return $this->result(
                    $this->compose($fallback, $decoded),
                    'ai',
                    $completion['model'] ?? null,
                    false,
                    $language
                );
            }

            Log::warning('Harvest report insight model reply failed the grounding checks.', [
                'model' => $completion['model'] ?? null,
                'decoded_json' => is_array($decoded),
                'sections' => is_array($decoded['sections'] ?? null) ? count($decoded['sections']) : 0,
            ]);
        } catch (Throwable $error) {
            Log::warning('Harvest report insight generation failed.', [
                'exception' => $error::class,
            ]);
        }

        return $this->result($fallback, 'fallback', null, false, $language);
    }

    /**
     * The same report figures the paper renders, prepared for the guide.
     *
     * @return array<string, mixed>
     */
    private function digest(GeneratedHarvestReport $report): array
    {
        $context = is_array($report->context) ? $report->context : [];
        $visual = is_array($context['visual'] ?? null) ? $context['visual'] : [];
        $filters = is_array($report->filters) ? $report->filters : [];

        return $this->digestData(
            $context,
            $visual,
            $filters,
            $report->created_at?->format('F j, Y') ?? ''
        );
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $visual
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function digestData(
        array $context,
        array $visual,
        array $filters,
        string $issuedOn
    ): array {
        $totals = is_array($context['totals'] ?? null) ? $context['totals'] : [];

        // These are the same aggregates the paper itself renders, so every
        // explanation point can be checked against a figure on the report.
        $cropRows = $visual['by_crop'] ?? ($context['by_crop'] ?? []);
        $crops = collect(is_array($cropRows) ? $cropRows : [])
            ->sortByDesc(fn ($row) => (float) ($row['total_yield_mt'] ?? 0))
            ->values();

        $yearRows = $visual['by_year'] ?? [];
        $years = collect(is_array($yearRows) ? $yearRows : [])
            ->sortByDesc(fn ($row) => (float) ($row['total_yield_mt'] ?? 0))
            ->values();

        $selectedYears = $filters['years'] ?? (isset($filters['year']) ? [$filters['year']] : []);
        $selectedYears = array_values(array_filter(array_map('strval', is_array($selectedYears) ? $selectedYears : [])));
        $coverageCrops = is_array($context['coverage']['crops'] ?? null)
            ? count($context['coverage']['crops'])
            : 0;

        $topCrop = $crops->first();
        $topYear = $years->first();
        $runnerUpYear = $years->skip(1)->first();
        $totalYield = (float) ($totals['yield_tons'] ?? ($visual['total_yield_mt'] ?? 0));
        $wetYield = (float) (($visual['wet_summary'] ?? [])['total_yield_mt'] ?? 0);
        $dryYield = (float) (($visual['dry_summary'] ?? [])['total_yield_mt'] ?? 0);
        $wetShare = (int) ($visual['wet_share_pct'] ?? ($totalYield > 0 ? round($wetYield / $totalYield * 100) : 0));
        $dryShare = (int) ($visual['dry_share_pct'] ?? ($totalYield > 0 ? 100 - $wetShare : 0));
        $costPerTon = trim((string) ($totals['expenses_per_ton'] ?? ($visual['cost_per_mt'] ?? '')));
        $topThreeShare = (int) round($crops->take(3)->sum(fn ($row) => (float) ($row['share_pct'] ?? 0)));
        $yearSpan = $this->yearSpan($selectedYears, $years);

        return [
            'years' => $selectedYears,
            'year_span' => $yearSpan,
            'season' => (string) ($filters['season'] ?? 'all'),
            'filter_crop' => (string) ($filters['crop'] ?? ''),
            'reports' => (int) ($totals['reports'] ?? ($visual['total_records'] ?? 0)),
            'farmers' => (int) ($totals['farmers'] ?? ($visual['total_farmers'] ?? 0)),
            'crops' => (int) ($coverageCrops > 0 ? $coverageCrops : $crops->count()),
            'yield_tons' => number_format($totalYield, 2, '.', ''),
            'area_ha' => number_format((float) ($totals['area_ha'] ?? ($visual['total_area_ha'] ?? 0)), 2, '.', ''),
            'yield_per_ha' => number_format((float) ($totals['yield_per_ha'] ?? ($visual['avg_yield_per_ha'] ?? 0)), 2, '.', ''),
            'cost_per_mt' => $costPerTon !== '' ? number_format((float) $costPerTon, 2, '.', '') : '',
            'cost_display' => $costPerTon !== '' ? '₱' . number_format((float) $costPerTon, 2) : '',
            'wet_yield_mt' => number_format($wetYield, 2, '.', ''),
            'dry_yield_mt' => number_format($dryYield, 2, '.', ''),
            'wet_share_pct' => $wetShare,
            'dry_share_pct' => $dryShare,
            'top_crop' => is_array($topCrop) ? (string) ($topCrop['crop_type'] ?? '') : '',
            'top_crop_yield_mt' => is_array($topCrop) ? number_format((float) ($topCrop['total_yield_mt'] ?? 0), 2, '.', '') : '0.00',
            'top_crop_share_pct' => is_array($topCrop) ? (int) ($topCrop['share_pct'] ?? 0) : 0,
            'top_crops_combined_pct' => $topThreeShare,
            'top_year' => is_array($topYear) ? (int) ($topYear['year'] ?? 0) : 0,
            'top_year_yield_mt' => is_array($topYear) ? number_format((float) ($topYear['total_yield_mt'] ?? 0), 2, '.', '') : '0.00',
            'top_year_records' => is_array($topYear) ? (int) ($topYear['record_count'] ?? 0) : 0,
            'top_year_gap_mt' => is_array($topYear) && is_array($runnerUpYear)
                ? number_format(max(0, (float) ($topYear['total_yield_mt'] ?? 0) - (float) ($runnerUpYear['total_yield_mt'] ?? 0)), 2, '.', '')
                : '',
            'runner_up_year' => is_array($runnerUpYear) ? (int) ($runnerUpYear['year'] ?? 0) : 0,
            'runner_up_yield_mt' => is_array($runnerUpYear) ? number_format((float) ($runnerUpYear['total_yield_mt'] ?? 0), 2, '.', '') : '0.00',
            'crop_breakdown' => $crops->take(4)->map(fn ($row) => [
                'crop' => (string) ($row['crop_type'] ?? ''),
                'yield_mt' => number_format((float) ($row['total_yield_mt'] ?? 0), 2, '.', ''),
                'share_pct' => (int) ($row['share_pct'] ?? 0),
                'yield_per_ha' => number_format((float) ($row['yield_per_ha'] ?? 0), 2, '.', ''),
            ])->all(),
            'year_breakdown' => $years->take(4)->map(fn ($row) => [
                'year' => (int) ($row['year'] ?? 0),
                'yield_mt' => number_format((float) ($row['total_yield_mt'] ?? 0), 2, '.', ''),
                'area_ha' => number_format((float) ($row['total_area_ha'] ?? 0), 2, '.', ''),
                'records' => (int) ($row['record_count'] ?? 0),
                'yield_per_ha' => isset($row['total_yield_mt'], $row['total_area_ha'])
                    && (float) $row['total_area_ha'] > 0
                        ? number_format((float) $row['total_yield_mt'] / (float) $row['total_area_ha'], 2, '.', '')
                        : '0.00',
            ])->all(),
            'first_harvest' => (string) ($visual['first_harvest'] ?? ''),
            'last_harvest' => (string) ($visual['last_harvest'] ?? ''),
            'issued_on' => $issuedOn,
        ];
    }

    /**
     * @param  array<int, string>  $selectedYears
     * @param  Collection<int, array<string, mixed>>  $years
     */
    private function yearSpan(array $selectedYears, Collection $years): string
    {
        $values = array_values(array_filter($selectedYears, fn ($year) => trim((string) $year) !== ''));

        if ($values === []) {
            $values = $years->pluck('year')->map(fn ($year) => (string) $year)->all();
        }

        $values = array_values(array_unique(array_filter($values, fn ($year) => is_numeric($year))));
        sort($values, SORT_NUMERIC);

        if ($values === []) {
            return '';
        }

        if (count($values) === 1) {
            return (string) $values[0];
        }

        return $values[0] . ' to ' . $values[count($values) - 1];
    }

    /**
     * @param  array<string, mixed>  $fallback
     * @param  array<string, mixed>  $decoded
     * @return array<string, mixed>
     */
    private function compose(array $fallback, array $decoded): array
    {
        $icons = ['calendar', 'sun', 'sprout', 'coins'];
        $tones = ['gold', 'blue', 'green', 'amber'];
        $charts = ['', 'season', 'crops', ''];
        $sections = [];

        foreach (array_values($decoded['sections']) as $index => $section) {
            $sections[] = [
                'icon' => $icons[$index] ?? 'sparkles',
                'tone' => $tones[$index] ?? 'sage',
                'title' => trim((string) ($section['title'] ?? '')),
                'text' => trim((string) ($section['text'] ?? '')),
                'highlight' => (string) ($fallback['sections'][$index]['highlight'] ?? ''),
                'chart' => $charts[$index] ?? '',
            ];
        }

        $takeaways = array_values(array_filter(
            array_map(fn ($takeaway) => trim((string) $takeaway), (array) $decoded['takeaways']),
            fn ($takeaway) => $takeaway !== ''
        ));

        return array_merge($fallback, [
            'headline' => trim((string) ($decoded['headline'] ?? $fallback['headline'])),
            'summary' => trim((string) ($decoded['summary'] ?? $fallback['summary'])),
            'sections' => $sections,
            'takeaways' => $takeaways,
            'question' => trim((string) ($decoded['question'] ?? $fallback['question'])),
        ]);
    }

    /**
     * @param  array<string, mixed>  $digest
     */
    private function hasUnsupportedCropYearPairing(string $text, array $digest): bool
    {
        $crops = collect(is_array($digest['crop_breakdown'] ?? null) ? $digest['crop_breakdown'] : [])
            ->map(fn ($row) => trim((string) ($row['crop'] ?? '')))
            ->filter(fn ($crop) => $crop !== '')
            ->values()
            ->all();

        if ($crops === []) {
            return false;
        }

        $clauses = preg_split('/(?<=[.!?])\s+|\r?\n+|\s+(?:and|but|while|whereas)\s+/i', $text) ?: [];

        foreach ($clauses as $clause) {
            if (preg_match('/\b(?:19|20)\d{2}\b/', $clause) !== 1) {
                continue;
            }

            // A scope sentence such as "It covers 2026 and focuses on Rice
            // records" is fine. Only reject a clause that turns the year and
            // crop into a production claim, or that says a crop happened "in"
            // a year. A summary may safely say "Rice is the top crop and 2022
            // had the biggest harvest" because those are separate clauses.
            $hasYearPreposition = preg_match('/\b(?:in|during|for|of)\s+(?:19|20)\d{2}\b/i', $clause) === 1;
            $isProductionClaim = preg_match(
                '/\bMT\b|\b(?:produced|yield(?:ed)?|harvest(?:ed)?|led|grew|grown|planted|top\s+crops?|main\s+crops?)\b/i',
                $clause
            ) === 1;

            if (! $hasYearPreposition && ! $isProductionClaim) {
                continue;
            }

            foreach ($crops as $crop) {
                if (mb_stripos($clause, $crop) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>|null  $decoded
     * @param  array<string, mixed>  $digest
     */
    private function acceptable(?array $decoded, array $digest): bool
    {
        if (is_array($decoded) === false) {
            return false;
        }

        $headline = trim((string) ($decoded['headline'] ?? ''));
        $summary = trim((string) ($decoded['summary'] ?? ''));
        $sections = $decoded['sections'] ?? null;
        $takeaways = $decoded['takeaways'] ?? null;
        $question = trim((string) ($decoded['question'] ?? ''));

        if ($headline === '' || mb_strlen($headline) > 160) {
            return false;
        }

        if ($summary === '' || mb_strlen($summary) > 320) {
            return false;
        }

        if (is_array($sections) === false || count($sections) !== 4) {
            return false;
        }

        foreach ($sections as $section) {
            if (is_array($section) === false) {
                return false;
            }

            $title = trim((string) ($section['title'] ?? ''));
            $text = trim((string) ($section['text'] ?? ''));

            if ($title === '' || mb_strlen($title) > 60 || $text === '' || mb_strlen($text) > 360) {
                return false;
            }
        }

        if (is_array($takeaways) === false || count($takeaways) < 2 || count($takeaways) > 4) {
            return false;
        }

        foreach ($takeaways as $takeaway) {
            $takeaway = trim((string) $takeaway);
            if ($takeaway === '' || mb_strlen($takeaway) > 160) {
                return false;
            }
        }

        if ($question === '' || mb_strlen($question) > 180) {
            return false;
        }

        $combined = implode("\n", array_merge(
            [$headline, $summary, $question],
            array_map(fn ($section) => trim((string) ($section['title'] ?? '')) . ': ' . trim((string) ($section['text'] ?? '')), $sections),
            array_map(fn ($takeaway) => trim((string) $takeaway), $takeaways)
        ));

        if (str_contains($combined, '```') === true || str_contains($combined, 'SUGGEST:') === true) {
            return false;
        }

        // Crop totals and year totals are separate facts in the report. The
        // guide must not invent a pairing such as "Rice led in 2026" unless the
        // context actually contains that combination.
        if ($this->hasUnsupportedCropYearPairing($combined, $digest)) {
            return false;
        }

        if ((string) $digest['cost_per_mt'] !== '' && str_contains($combined, '₱') === false) {
            return false;
        }

        // Land is not produced. Reject "produced 107.85 ha" instead of showing
        // an awkward sentence to a farmer.
        if (preg_match('/\b(?:produced|yielded|gave)\s+[\d,.]+\s*ha\b/i', $combined) === 1) {
            return false;
        }

        foreach (['tonnes', 't/ha', 'ha⁻¹', ' t,'] as $forbidden) {
            if (str_contains(mb_strtolower($combined), $forbidden) === true) {
                return false;
            }
        }

        foreach (['snapshot', 'deterministic', 'enhancement', 'fallback', 'model', 'prompt'] as $forbidden) {
            if (str_contains(mb_strtolower($combined), $forbidden) === true) {
                return false;
            }
        }

        // The stat cards already show total harvest and report count. Requiring
        // them again in the prose made the model fail for no reader benefit, so
        // the checks focus on the crop, year and season figures that carry the
        // explanation.
        $requiredFigures = [];

        if ((string) $digest['top_crop'] !== '') {
            $requiredFigures[] = (string) $digest['top_crop'];
            $requiredFigures[] = (string) $digest['top_crop_yield_mt'];
        }

        $wet = (float) $digest['wet_yield_mt'];
        $dry = (float) $digest['dry_yield_mt'];

        if ($wet > 0) {
            $requiredFigures[] = (string) $digest['wet_yield_mt'];
        }

        if ($dry > 0) {
            $requiredFigures[] = (string) $digest['dry_yield_mt'];
        }

        if ((int) $digest['top_year'] > 0) {
            $requiredFigures[] = (string) $digest['top_year'];
            $requiredFigures[] = (string) $digest['top_year_yield_mt'];
        }

        foreach (array_unique($requiredFigures) as $figure) {
            if ($figure !== '' && str_contains($combined, $figure) === false) {
                return false;
            }
        }

        return substr_count($combined, 'MT') >= 3;
    }

    /**
     * @param  array<string, mixed>  $digest
     * @return array<string, mixed>
     */
    private function content(array $digest, string $language): array
    {
        $isTagalog = $language === 'tl';
        $stats = $this->stats($digest, $isTagalog);
        $charts = $this->charts($digest, $isTagalog);
        $sections = $this->sections($digest, $isTagalog);
        $topYear = (int) ($digest['top_year'] ?? 0);
        $seasonLeader = $this->seasonLeader($digest);
        $topCrop = (string) ($digest['top_crop'] ?? '');
        $takeaways = [];

        if ($topYear > 0) {
            $takeaways[] = $isTagalog
                ? "Ang {$topYear} ang pinakamalakas na taon."
                : "{$topYear} was the strongest year in this report.";
        }

        if ($seasonLeader === 'dry') {
            $takeaways[] = $isTagalog
                ? 'Mas marami ang ani sa tag-araw.'
                : 'The dry season produced more harvest.';
        } elseif ($seasonLeader === 'wet') {
            $takeaways[] = $isTagalog
                ? 'Mas marami ang ani sa tag-ulan.'
                : 'The wet season produced more harvest.';
        } elseif ($seasonLeader === 'equal') {
            $takeaways[] = $isTagalog
                ? 'Halos pareho ang ani sa tag-araw at tag-ulan.'
                : 'The two seasons produced about the same.';
        }

        if ($topCrop !== '') {
            $takeaways[] = $isTagalog
                ? "Ang {$topCrop} ang pinakamalaking pananim."
                : "{$topCrop} was the biggest crop.";
        }

        if ($takeaways === []) {
            $takeaways[] = $isTagalog
                ? 'Tingnan ang mga bilang sa ulat bago magpasya.'
                : 'Check the report figures before making a decision.';
        }

        $question = $topYear > 0
            ? ($isTagalog
                ? "Itanong sa opisyal: Ano ang ginawa noong {$topYear} na puwedeng ulitin?"
                : "Ask your officer: What was different in {$topYear}?")
            : ($isTagalog
                ? 'Itanong sa opisyal: Ano ang puwede nating pagbutihin sa susunod na ani?'
                : 'Ask your officer: What can we improve next season?');

        $content = [
            'headline' => $this->headline($digest, $isTagalog),
            'summary' => $this->summary($digest, $isTagalog),
            'stats' => $stats,
            'sections' => $sections,
            'charts' => $charts,
            'takeaways' => array_slice($takeaways, 0, 3),
            'question' => $question,
            'note' => $this->note($digest, $isTagalog),
            'glossary' => $isTagalog
                ? 'MT = metric ton · ha = ektarya · MT/ha = metric ton bawat ektarya'
                : 'MT = metric ton · ha = hectare · MT/ha = metric tons per hectare',
        ];

        return $content;
    }

    /**
     * @param  array<string, mixed>  $digest
     */
    private function headline(array $digest, bool $isTagalog): string
    {
        $topCrop = (string) ($digest['top_crop'] ?? '');

        if ($topCrop !== '') {
            return $isTagalog
                ? "Ang ulat na ito ay may {$digest['yield_tons']} MT na ani, na pinangunahan ng {$topCrop}."
                : "This report shows {$digest['yield_tons']} MT of harvest, led by {$topCrop}.";
        }

        return $isTagalog
            ? "Ang ulat na ito ay may {$digest['yield_tons']} MT na ani mula sa {$digest['reports']} talaan."
            : "This report shows {$digest['yield_tons']} MT of harvest from {$digest['reports']} records.";
    }

    /**
     * @param  array<string, mixed>  $digest
     */
    private function summary(array $digest, bool $isTagalog): string
    {
        $scope = [];

        if ((string) ($digest['filter_crop'] ?? '') !== '') {
            $scope[] = $isTagalog
                ? 'mga talaan ng ' . $digest['filter_crop']
                : $digest['filter_crop'] . ' records';
        }

        if (in_array((string) ($digest['season'] ?? 'all'), ['wet', 'dry'], true) === true) {
            $scope[] = $isTagalog
                ? ((string) $digest['season'] === 'wet' ? 'tag-ulan' : 'tag-araw')
                : ((string) $digest['season'] === 'wet' ? 'the wet season' : 'the dry season');
        }

        $parts = $isTagalog
            ? ["Titingnan ng gabay na ito ang {$digest['reports']} talaan ng ani mula sa {$digest['farmers']} magsasaka."]
            : ["This guide looks at {$digest['reports']} harvest records from {$digest['farmers']} farmers."];

        if ((string) ($digest['year_span'] ?? '') !== '') {
            $parts[] = $isTagalog
                ? "Sakop nito ang {$digest['year_span']}."
                : "It covers {$digest['year_span']}.";
        }

        if ($scope !== []) {
            $parts[] = $isTagalog
                ? 'Nakatuon ito sa ' . implode(' at ', $scope) . '.'
                : 'It focuses on ' . implode(' and ', $scope) . '.';
        }

        $parts[] = $isTagalog
            ? 'Ang mga bilang ay mula lamang sa naka-save na ulat.'
            : 'The figures come only from the saved records in this report.';

        return implode(' ', $parts);
    }

    /**
     * @param  array<string, mixed>  $digest
     * @return array<int, array<string, string>>
     */
    private function stats(array $digest, bool $isTagalog): array
    {
        $stats = [
            [
                'label' => $isTagalog ? 'Kabuuang ani' : 'Total harvest',
                'value' => number_format((float) $digest['yield_tons'], 2) . ' MT',
                'hint' => $isTagalog ? "{$digest['reports']} talaan" : "{$digest['reports']} records",
                'icon' => 'chart',
            ],
            [
                'label' => $isTagalog ? 'Lupa' : 'Farm land',
                'value' => number_format((float) $digest['area_ha'], 2) . ' ha',
                'hint' => $isTagalog ? "{$digest['farmers']} magsasaka" : "{$digest['farmers']} farmers",
                'icon' => 'layers',
            ],
            [
                'label' => $isTagalog ? 'Ani bawat ektarya' : 'Yield per hectare',
                'value' => number_format((float) $digest['yield_per_ha'], 2) . ' MT/ha',
                'hint' => $isTagalog ? 'Karaniwan sa ulat na ito' : 'Average in this report',
                'icon' => 'trend',
            ],
        ];

        if ((string) ($digest['cost_per_mt'] ?? '') !== '') {
            $stats[] = [
                'label' => $isTagalog ? 'Karaniwang gastos' : 'Average cost',
                'value' => '₱' . number_format((float) $digest['cost_per_mt'], 2),
                'hint' => $isTagalog ? 'Bawat MT, mula sa gastos' : 'Per MT, from saved expenses',
                'icon' => 'coins',
            ];
        } else {
            $stats[] = [
                'label' => $isTagalog ? 'Magsasaka' : 'Farmers covered',
                'value' => (string) $digest['farmers'],
                'hint' => $isTagalog ? 'Sa ulat na ito' : 'In this report',
                'icon' => 'users',
            ];
        }

        return $stats;
    }

    /**
     * @param  array<string, mixed>  $digest
     * @return array<int, array<string, mixed>>
     */
    private function charts(array $digest, bool $isTagalog): array
    {
        $charts = [];
        $wet = (float) $digest['wet_yield_mt'];
        $dry = (float) $digest['dry_yield_mt'];

        if ($wet > 0 || $dry > 0) {
            $charts[] = [
                'key' => 'season',
                'title' => $isTagalog ? 'Ani kada panahon' : 'Harvest by season',
                'items' => [
                    [
                        'label' => $isTagalog ? 'Tag-araw' : 'Dry season',
                        'value' => $digest['dry_yield_mt'] . ' MT',
                        'pct' => max(0, min(100, (int) $digest['dry_share_pct'])),
                        'tone' => 'dry',
                    ],
                    [
                        'label' => $isTagalog ? 'Tag-ulan' : 'Wet season',
                        'value' => $digest['wet_yield_mt'] . ' MT',
                        'pct' => max(0, min(100, (int) $digest['wet_share_pct'])),
                        'tone' => 'wet',
                    ],
                ],
            ];
        }

        $crops = collect(is_array($digest['crop_breakdown'] ?? null) ? $digest['crop_breakdown'] : [])
            ->take(3)
            ->values();

        if ($crops->isNotEmpty()) {
            $charts[] = [
                'key' => 'crops',
                'title' => $isTagalog ? 'Pangunahing pananim' : 'Top crops',
                'items' => $crops->map(fn ($crop) => [
                    'label' => (string) $crop['crop'],
                    'value' => $crop['yield_mt'] . ' MT',
                    'pct' => max(0, min(100, (int) $crop['share_pct'])),
                    'tone' => 'crop',
                ])->all(),
            ];
        }

        return $charts;
    }

    /**
     * @param  array<string, mixed>  $digest
     * @return array<int, array<string, string>>
     */
    private function sections(array $digest, bool $isTagalog): array
    {
        $topYear = (int) ($digest['top_year'] ?? 0);
        $topYearYield = (string) ($digest['top_year_yield_mt'] ?? '');
        $nextYear = (int) ($digest['runner_up_year'] ?? 0);
        $nextYield = (string) ($digest['runner_up_yield_mt'] ?? '');
        $gap = (string) ($digest['top_year_gap_mt'] ?? '');
        $topYearRecords = (int) ($digest['top_year_records'] ?? 0);

        $hasYearComparison = $nextYear > 0 && $gap !== '' && (float) $gap > 0;

        if ($topYear > 0) {
            $bestYearText = $isTagalog
                ? ($hasYearComparison
                    ? "Ang {$topYear} ang may pinakamalaking ani: {$topYearYield} MT. Mas mataas ito ng {$gap} MT kaysa {$nextYear} ({$nextYield} MT). Hindi sinasabi ng talaan kung bakit."
                    : "Ang {$topYear} ay may {$topYearYield} MT mula sa {$topYearRecords} talaan. Walang ibang taon sa saklaw na ito na maihahambing.")
                : ($hasYearComparison
                    ? "{$topYear} had the biggest harvest: {$topYearYield} MT. That was {$gap} MT more than {$nextYear} ({$nextYield} MT). The records do not say why."
                    : "{$topYear} had {$topYearYield} MT from {$topYearRecords} records. There is no other year in this selection to compare.");
        } else {
            $bestYearText = $isTagalog
                ? 'Walang breakdown ng taon ang naka-save na talaan.'
                : 'The saved records do not include a year breakdown.';
        }

        $wet = (float) $digest['wet_yield_mt'];
        $dry = (float) $digest['dry_yield_mt'];
        $leader = $this->seasonLeader($digest);

        if ($leader === 'dry' || $leader === 'wet') {
            $dryLabel = $isTagalog ? 'Tag-araw' : 'Dry season';
            $wetLabel = $isTagalog ? 'Tag-ulan' : 'Wet season';
            $seasonText = $leader === 'dry'
                ? ($isTagalog
                    ? "Mas maraming ani sa tag-araw: {$digest['dry_yield_mt']} MT ({$digest['dry_share_pct']}%), kaysa {$digest['wet_yield_mt']} MT ({$digest['wet_share_pct']}%) sa tag-ulan."
                    : "The dry season produced more: {$digest['dry_yield_mt']} MT ({$digest['dry_share_pct']}%), compared with {$digest['wet_yield_mt']} MT ({$digest['wet_share_pct']}%) in the wet season.")
                : ($isTagalog
                    ? "Mas maraming ani sa tag-ulan: {$digest['wet_yield_mt']} MT ({$digest['wet_share_pct']}%), kaysa {$digest['dry_yield_mt']} MT ({$digest['dry_share_pct']}%) sa tag-araw."
                    : "The wet season produced more: {$digest['wet_yield_mt']} MT ({$digest['wet_share_pct']}%), compared with {$digest['dry_yield_mt']} MT ({$digest['dry_share_pct']}%) in the dry season.");
        } elseif ($leader === 'equal') {
            $seasonText = $isTagalog
                ? "Halos pareho ang ani sa tag-araw ({$digest['dry_yield_mt']} MT) at tag-ulan ({$digest['wet_yield_mt']} MT)."
                : "The two seasons were close: dry season {$digest['dry_yield_mt']} MT and wet season {$digest['wet_yield_mt']} MT.";
        } elseif ($wet > 0) {
            $seasonText = $isTagalog
                ? "Lahat ng natalang ani ay sa tag-ulan: {$digest['wet_yield_mt']} MT. Walang talaan ng tag-araw sa saklaw na ito."
                : "All recorded harvest came from the wet season: {$digest['wet_yield_mt']} MT. No dry-season records are in this selection.";
        } elseif ($dry > 0) {
            $seasonText = $isTagalog
                ? "Lahat ng natalang ani ay sa tag-araw: {$digest['dry_yield_mt']} MT. Walang talaan ng tag-ulan sa saklaw na ito."
                : "All recorded harvest came from the dry season: {$digest['dry_yield_mt']} MT. No wet-season records are in this selection.";
        } else {
            $seasonText = $isTagalog
                ? 'Walang breakdown ng panahon ang naka-save na talaan.'
                : 'The saved records do not include a season breakdown.';
        }

        $crops = collect(is_array($digest['crop_breakdown'] ?? null) ? $digest['crop_breakdown'] : [])
            ->take(3)
            ->values();

        if ($crops->isNotEmpty()) {
            $first = $crops[0];
            $cropText = $isTagalog
                ? "Ang {$first['crop']} ang nanguna sa {$first['yield_mt']} MT ({$first['share_pct']}%)."
                : "{$first['crop']} was the top crop with {$first['yield_mt']} MT ({$first['share_pct']}%).";

            if ($crops->count() >= 3) {
                $second = $crops[1];
                $third = $crops[2];
                $cropText .= $isTagalog
                    ? " Sumunod ang {$second['crop']} at {$third['crop']}. Ang tatlong ito ay {$digest['top_crops_combined_pct']}% ng ani."
                    : " {$second['crop']} and {$third['crop']} came next. Together, the top three crops made up {$digest['top_crops_combined_pct']}% of the harvest.";
            } elseif ($crops->count() === 2) {
                $second = $crops[1];
                $cropText .= $isTagalog
                    ? " Sumunod ang {$second['crop']} na may {$second['yield_mt']} MT ({$second['share_pct']}%)."
                    : " {$second['crop']} came next with {$second['yield_mt']} MT ({$second['share_pct']}%).";
            } else {
                $cropText .= $isTagalog
                    ? ' Ito lamang ang pananim sa saklaw na ito.'
                    : ' It was the only crop in this selection.';
            }
        } else {
            $cropText = $isTagalog
                ? 'Walang breakdown ng pananim ang naka-save na talaan.'
                : 'The saved records do not include a crop breakdown.';
        }

        $costDisplay = (string) ($digest['cost_display'] ?? '');
        $landText = $isTagalog
            ? "{$digest['area_ha']} ha ang nagbigay ng {$digest['yield_tons']} MT, o humigit-kumulang {$digest['yield_per_ha']} MT bawat ektarya."
            : "{$digest['area_ha']} ha produced {$digest['yield_tons']} MT, or about {$digest['yield_per_ha']} MT per hectare.";
        $landText .= $costDisplay !== ''
            ? ($isTagalog
                ? " Ang karaniwang gastos ay {$costDisplay} bawat MT."
                : " Average spending was {$costDisplay} per MT.")
            : ($isTagalog
                ? ' Walang nakatalang gastos para sa saklaw na ito.'
                : ' Spending is not recorded for this selection.');

        return [
            [
                'icon' => 'calendar',
                'tone' => 'gold',
                'title' => $isTagalog ? 'Pinakamalakas na taon' : 'Best year',
                'text' => $bestYearText,
                'highlight' => $topYear > 0 ? (string) $topYear : '',
            ],
            [
                'icon' => 'sun',
                'tone' => 'blue',
                'title' => $isTagalog ? 'Tag-araw at tag-ulan' : 'Wet vs dry season',
                'text' => $seasonText,
                'highlight' => $leader === 'dry'
                    ? ($isTagalog ? 'Tag-araw' : 'Dry season')
                    : ($leader === 'wet'
                        ? ($isTagalog ? 'Tag-ulan' : 'Wet season')
                        : ''),
                'chart' => 'season',
            ],
            [
                'icon' => 'sprout',
                'tone' => 'green',
                'title' => $isTagalog ? 'Pangunahing pananim' : 'Top crops',
                'text' => $cropText,
                'highlight' => (string) ($digest['top_crop'] ?? ''),
                'chart' => 'crops',
            ],
            [
                'icon' => 'coins',
                'tone' => 'amber',
                'title' => $isTagalog ? 'Lupa at gastos' : 'Land and cost',
                'text' => $landText,
                'highlight' => $digest['yield_per_ha'] . ' MT/ha',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $digest
     */
    private function seasonLeader(array $digest): string
    {
        $wet = (float) $digest['wet_yield_mt'];
        $dry = (float) $digest['dry_yield_mt'];

        if ($wet <= 0 && $dry <= 0) {
            return '';
        }

        if (abs($wet - $dry) < 0.005) {
            return 'equal';
        }

        return $dry > $wet ? 'dry' : 'wet';
    }

    /**
     * @param  array<string, mixed>  $digest
     */
    private function note(array $digest, bool $isTagalog): string
    {
        $issuedOn = (string) ($digest['issued_on'] ?? '');

        if ($isTagalog) {
            return $issuedOn !== ''
                ? "Ang gabay na ito ay batay sa ulat na nai-save noong {$issuedOn}. Ang papel ng ulat pa rin ang opisyal na talaan."
                : 'Ginagamit lamang ng gabay na ito ang mga bilang sa ulat. Ang papel ng ulat pa rin ang opisyal na talaan.';
        }

        return $issuedOn !== ''
            ? "This guide is based on the report saved on {$issuedOn}. The report paper is still the official record."
            : 'This guide uses only the figures in the report. The report paper is still the official record.';
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function plainText(array $content): string
    {
        $lines = [
            (string) ($content['headline'] ?? ''),
            (string) ($content['summary'] ?? ''),
        ];

        foreach ((array) ($content['sections'] ?? []) as $section) {
            $title = trim((string) ($section['title'] ?? ''));
            $text = trim((string) ($section['text'] ?? ''));

            if ($title !== '' || $text !== '') {
                $lines[] = $title !== '' ? "{$title}: {$text}" : $text;
            }
        }

        $takeaways = array_values(array_filter((array) ($content['takeaways'] ?? []), fn ($line) => trim((string) $line) !== ''));
        if ($takeaways !== []) {
            $lines[] = 'Remember: ' . implode(' ', array_map('strval', $takeaways));
        }

        if ((string) ($content['question'] ?? '') !== '') {
            $lines[] = (string) $content['question'];
        }

        if ((string) ($content['note'] ?? '') !== '') {
            $lines[] = (string) $content['note'];
        }

        return implode("\n", array_values(array_filter($lines, fn ($line) => trim((string) $line) !== '')));
    }

    /**
     * Backward-compatible shape check for cached entries.
     *
     * @param  array<string, mixed>  $content
     */
    private function hasContentShape(array $content): bool
    {
        return is_string($content['headline'] ?? null) === true
            && is_string($content['summary'] ?? null) === true
            && is_array($content['stats'] ?? null) === true
            && is_array($content['sections'] ?? null) === true
            && is_array($content['charts'] ?? null) === true
            && is_array($content['takeaways'] ?? null) === true
            && is_string($content['question'] ?? null) === true
            && is_string($content['note'] ?? null) === true
            && is_string($content['glossary'] ?? null) === true;
    }

    /**
     * @param  array<string, mixed>|null  $raw
     */
    private function decode(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        $raw = preg_replace('/```(?:json|markdown)?/i', '', $raw);
        $raw = trim((string) $raw);

        if (preg_match('/\{.*\}/s', $raw, $match) !== 1) {
            return null;
        }

        $decoded = json_decode($match[0], true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function cache(GeneratedHarvestReport $report, string $language, array $entry): void
    {
        $insights = is_array($report->ai_insights) ? $report->ai_insights : [];
        $insights[$language] = $entry;

        $report->update(['ai_insights' => $insights]);
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private function result(array $content, string $source, ?string $model, bool $cached, string $language): array
    {
        return [
            'content' => $content,
            'headline' => $content['headline'] ?? '',
            'summary' => $content['summary'] ?? '',
            'stats' => $content['stats'] ?? [],
            'sections' => $content['sections'] ?? [],
            'charts' => $content['charts'] ?? [],
            'takeaways' => $content['takeaways'] ?? [],
            'question' => $content['question'] ?? '',
            'note' => $content['note'] ?? '',
            'glossary' => $content['glossary'] ?? '',
            'text' => $this->plainText($content),
            'source' => $source,
            'source_label' => $source === 'ai' ? 'AI-assisted guide' : 'Guide from saved figures',
            'model' => $model,
            'cached' => $cached,
            'language' => $language,
        ];
    }
}
