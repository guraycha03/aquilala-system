<?php

namespace App\Services;

use App\AI\AiLlmClient;
use App\AI\AiResponseValidatorAi;
use App\AI\Prompts\HarvestQaPrompt;
use App\Helpers\SeasonHelper;
use App\Models\ActivityLog;
use App\Models\FarmerCrop;
use App\Models\HarvestReport;
use App\Models\Member;
use App\Models\WeatherLog;
use App\Services\WeatherService;
use App\Support\HarvestDigestRow;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * HarvestInsightService — powers the admin "AI Harvest Insights" chat.
 *
 * Split in two halves, mirroring how the rest of the app treats the model:
 *
 *   1. context() is pure PHP over harvest_reports. It is the only thing that
 *      touches the database, and it produces every number the chat may cite.
 *   2. ask() hands that digest to the LLM for wording and reasoning about the
 *      question the administrator actually typed.
 *
 * If the model is unavailable, empty, or returns something unusable, the
 * caller gets fallback() — the same headings built straight from context().
 * A null model reply is a normal outcome here, never an exception.
 */
class HarvestInsightService
{
    /**
     * The report has five sections of real analysis; the default 1200-token
     * budget of AiLlmClient trims that off mid-sentence.
     */
    private const MAX_TOKENS = 2500;

    /** How many farmers appear in each leaderboard. */
    private const TOP_FARMERS = 8;

    /** Rows of a farmer's own dossier that go to the model, newest first. */
    private const FOCUS_REPORTS = 20;

    private const FOCUS_PLANTINGS = 20;

    private const FOCUS_ACTIVITY = 30;

    /**
     * The only activity types the chat may reason with: planting, growth-stage
     * changes, land, and the harvest record itself. Logins, quotations and
     * store reviews say nothing about a yield.
     */
    private const FARM_ACTIVITY_TYPES = [
        ActivityLog::TYPE_CROP_PLANTED,
        ActivityLog::TYPE_CROP_UPDATED,
        ActivityLog::TYPE_CROP_HARVESTED,
        ActivityLog::TYPE_CROP_DELETED,
        ActivityLog::TYPE_LAND_UPDATED,
        ActivityLog::TYPE_HARVEST_CREATED,
        ActivityLog::TYPE_HARVEST_DELETED,
    ];

    public function __construct(
        private readonly AiLlmClient $llm,
        private readonly CropLibraryService $crops,
        private readonly AiResponseValidatorAi $validatorAi,
    ) {}

    /**
     * Deterministic digest of the harvest_reports table.
     *
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->digest($this->loadReports());
    }

    /**
     * Build the same digest over an explicitly chosen set of rows.
     *
     * Saved AI harvest reports use this so their figures, narrative and
     * download all describe the filtered records the officer selected, not a
     * fresh read of the whole table.
     *
     * @param  Collection<int, \App\Models\HarvestReport>  $reports
     * @return array<string, mixed>
     */
    public function contextForReports(Collection $reports): array
    {
        $context = $this->digest(
            $reports->map(fn (\App\Models\HarvestReport $report) => HarvestDigestRow::from($report))->values()
        );

        // These dashboard keys are read from the whole table by design. A saved
        // report has its own scope, so leave them empty rather than freezing a
        // chart the report never shows.
        foreach (['harvestGraphYear', 'harvestGraphMonth', 'harvestGraphWeek', 'harvestGraphDays'] as $key) {
            $context[$key] = [];
        }

        return $context;
    }

    /**
     * @param  Collection<int, HarvestDigestRow>  $reports
     * @return array<string, mixed>
     */
    private function digest(Collection $reports): array
    {
        $memberCount = Member::count();

        if ($reports->isEmpty()) {
            return [
                'coverage' => ['reports' => 0, 'farmers' => 0, 'crops' => []],
                'membership' => ['active_members' => $memberCount],
            ];
        }

        $coverage = [
            'reports'       => $reports->count(),
            'farmers'       => $reports->map(fn (HarvestDigestRow $report) => $report->reporterKey())->unique()->count(),
            'crops'         => $reports->pluck('crop_type')->filter()->unique()->sort()->values()->all(),
            'seasons'       => $reports->pluck('season')->filter()->unique()->sort()->values()->all(),
            'first_harvest' => $this->dateOf($reports->first()->harvest_date),
            'last_harvest'  => $this->dateOf($reports->last()->harvest_date),
        ];

        $periods = $this->periods($reports);
        $weather = $this->weatherEvents($reports, $periods);
        $periods = $this->attachWeather($periods, $weather);

        return [
            'coverage'           => $coverage + [
                // Lets the reader (and the model) see at a glance whether the
                // admin has actually kept a weather log yet.
                'weather_events_logged' => count($weather),
                'weather_events_overlapping' => count(array_filter(
                    $weather,
                    fn (array $event) => $event['overlapping_periods'] !== []
                )),
            ],
            'membership'         => ['active_members' => $memberCount],
            'totals'             => $this->summarize($reports),
            'periods'            => $periods,
            'recent_vs_previous' => $this->recentVsPrevious($periods),
            'by_season'          => $this->bySeason($reports),
            'by_crop'            => $this->byCrop($reports),
            'top_farmers_by_reports' => $this->topFarmers($reports, 'reports'),
            'top_farmers_by_yield'   => $this->topFarmers($reports, 'yield'),
            // Every farmer, worst yield per hectare last. The leaderboards
            // above only show who did well; this is what answers "who did
            // badly, and why" once farmer_focus zooms into one of them.
            'farmers'           => $this->farmers($reports),
            'varieties'          => $this->varieties($reports),
            'weather_events'     => $weather,
            'climatology_reference' => $this->climatology($coverage['seasons']),
            'harvestGraphYear'   => $this->harvestGraphYear(),
            'harvestGraphMonth'  => $this->harvestGraphMonth(),
            'harvestGraphWeek'   => $this->harvestGraphWeek(),
            'harvestGraphDays'   => $this->harvestGraphDays(),
        ];
    }

    private function loadReports(): Collection
    {
        // Reduced to plain rows on the way in (see HarvestDigestRow): every
        // aggregation below then runs on already-loaded floats and strings
        // instead of paying Eloquent's per-cell access cost on each pass.
        return HarvestReport::with(['farmer', 'member'])
            ->orderBy('harvest_date')
            ->get()
            ->map(fn (HarvestReport $report) => HarvestDigestRow::from($report))
            ->values();
    }

    /**
     * The period list alone, for the full-history page. The landing page's
     * "Full view" used to open this as a dialog; it is a page now, and it
     * should not have to rebuild every other slice of the digest (farmers,
     * varieties, weather, climatology) just to draw one chart.
     *
     * @return array<int, array<string, mixed>>
     */
    public function historyPeriods(): array
    {
        return $this->periods($this->loadReports());
    }

    /**
     * Answer one question from the chat on the AI Harvest Insights subpage.
     *
     * The digest is rebuilt for every turn so an answer can never be based on
     * a stale snapshot. Alongside it the subject of the question is resolved —
     * a farmer named here, a farmer named earlier in the conversation, or the
     * best/worst performer when the question asks for a ranking — and that
     * farmer's own rows are attached as `farmer_focus`. It is what makes a
     * bare "why" come back with that farmer's area, cadence, season mix and
     * planting records instead of a fresh overview.
     *
     * @param  array<int, array{role: string, content: string}>  $history  Prior turns, oldest first.
     * @return array{source: string, reply: string, context: array<string, mixed>}
     */
    public function ask(string $message, array $history = []): array
    {
        $greetingPrefix = null;
        $trimmedMessage = trim($message);
        $afterGreeting = preg_replace(
            '/^(?:magandang\s+(?:umaga|hapon|gabi)|good\s+(?:morning|afternoon|evening)|hello|hi|hey)\b\s*(?:po|ka)?[!,.?\s]*/iu',
            '',
            $trimmedMessage
        );

        if (is_string($afterGreeting) === true && trim($afterGreeting) !== '' && preg_replace('/\s+/u', ' ', trim($afterGreeting)) !== preg_replace('/\s+/u', ' ', $trimmedMessage)) {
            $greetingPrefix = $this->greetingReplyFlexible($trimmedMessage);
            $message = trim($afterGreeting);
        }

        if ($this->isGreetingFlexible($message) || $this->isIdentityQuestion($message)) {
            return [
                'source'  => 'conversation',
                'reply'   => $this->isIdentityQuestion($message)
                    ? ($this->isSelfRecognitionQuestion($message)
                        ? ($this->isTaglish($message)
                            ? 'Kilala kita bilang naka-sign in na administrador ng Aquilala para sa session na ito. Gumagamit lang ako ng makikita sa account mo sa system; hindi ako nag-iinfer o nagbubunyag ng personal na pagkakakilanlan higit pa roon.'
                            : 'I know you as the signed-in Aquilala administrator for this session. I can use only what this account makes available in the system; I do not infer or reveal personal identity beyond that.')
                        : ($this->isTaglish($message)
                            ? 'AI assistant lang ako ng Aquilala, hindi ako tunay na tao o agronomist. Maaari akong tumulong sa mga datos ng sistema, konsepto ng pagsasaka, trends, at praktikal na tanong na may kaugnayan sa inyong gawain.'
                            : 'I am Aquilala’s administrative insight assistant (an AI, not a real person or agronomist). I can discuss Aquilala system records, explain general agricultural concepts, help interpret trends, and think through practical questions that relate to your work.'))
                    : $this->greetingReplyFlexible($message),
                'context' => [],
            ];
        }

        if ($this->isLanguageCapabilityQuestion($message)) {
            return [
                'source'  => 'conversation',
                'reply'   => $this->isTaglish($message)
                    ? 'Oo, pwede akong mag-Tagalog at Taglish. Maaari mo akong kausapin sa Tagalog, Taglish, o Ingles, at sasagot ako sa wika na mas kumportable sa iyo. Huwag mag-atubiling magtanong sa pinakakumportable mong wika.'
                    : 'Yes, I can answer in Tagalog and Taglish. You can talk to me in Tagalog, Taglish, or English, and I will reply in the language that is most comfortable for you.',
                'context' => [],
            ];
        }

        if ($this->isSystemHelpQuestion($message)) {
            return [
                'source'  => 'conversation',
                'reply'   => $this->systemHelpReply($message),
                'context' => [],
            ];
        }

        if ($this->isTimeQuestion($message)) {
            $now = Carbon::now(config('app.timezone'));
            return [
                'source'  => 'conversation',
                'reply'   => 'Ngayon ay **' . $now->format('g:i A, d F Y') . '** sa **' . $now->timezoneName . '**.',
                'context' => [],
            ];
        }

        if ($this->isDayQuestion($message)) {
            $now = Carbon::now(config('app.timezone'));
            return [
                'source'  => 'conversation',
                'reply'   => 'Ngayon ay **' . $now->format('l, d F Y') . '**.',
                'context' => [],
            ];
        }

        if ($this->isTimeQuestion($message)) {
            $now = Carbon::now(config('app.timezone'));
            return [
                'source'  => 'conversation',
                'reply'   => 'Ngayon ay **' . $now->format('g:i A, d F Y') . '** sa **' . $now->timezoneName . '**.',
                'context' => [],
            ];
        }

        if ($this->isWhyQuestion($message)) {
            return [
                'source'  => 'conversation',
                'reply'   => 'Hindi ko masasagot iyan dahil ang sakop ko ay mga tala ng Aquilala — mga ani, season, aktibidad ng magsasaka, gastos, at tala ng panahon. Maaari mo akong tanungin tungkol doon. Maaari mo rin kitang gabayan sa mga page kung may kailangan mo.',
                'context' => [],
            ];
        }

        if (($dateOffset = $this->dateQuestionOffset($message)) !== null) {
            $date = Carbon::now(config('app.timezone'))->addDays($dateOffset);

            return [
                'source'  => 'conversation',
                'reply'   => ($dateOffset === 0 ? 'Today' : ($dateOffset === 1 ? 'Tomorrow' : ($dateOffset === -1 ? 'Yesterday' : $date->isoFormat('dddd'))))
                    . ' is **' . $date->isoFormat('dddd, MMMM D, YYYY') . '**.',
                'context' => [],
            ];
        }

        if (($pageReply = $this->pageLinkReply($message)) !== null) {
            return $pageReply;
        }

        if (preg_match('/\b(?:what\s+day\s+is\s+it|what\s+is\s+today(?:\'s)?\s+date|today\'s?\s+date)\b/iu', $message) === 1) {
            $date = Carbon::now(config('app.timezone'));
            $reply = 'Today is **' . $date->isoFormat('dddd, MMMM D, YYYY') . '**.';
            if (preg_match('/\bweather\b/iu', $message) === 1) {
                $reply .= "\n\n" . $this->weatherSummary($message);
            }
            return [
                'source'  => 'conversation',
                'reply'   => $reply,
                'context' => [],
            ];
        }

        if (preg_match('/\bweather\b/iu', $message) === 1) {
            $context = $this->context();

            if (($context['coverage']['weather_events_logged'] ?? 0) === 0) {
                return $this->weatherAnswer($message);
            }
        }

        if ($this->isAcknowledgement($message)) {
            return [
                'source'  => 'conversation',
                'reply'   => $this->acknowledgementReply($message, $history),
                'context' => [],
            ];
        }

        $context = $this->context();

        if (isset($context) === false) {
            $context = $this->context();
        }

        if ($this->isFarmerActivityQuestion($message)) {
            return $this->farmerActivityAnswer($message);
        }

        if (($yearAnswer = $this->yearScopedAnswer($message, $context)) !== null) {
            return $yearAnswer;
        }


        if (($ageQuestion = $this->memberAgeQuestion($message)) !== null) {
            $minimumAge = $ageQuestion['minimum_age'];
            $members = Member::query()
                ->whereNotNull('birth_date')
                ->get(['birth_date'])
                ->filter(fn (Member $member) => $member->birth_date?->age >= $minimumAge);

            return [
                'source'  => 'data',
                'reply'   => 'There are **' . number_format($members->count()) . '** active members aged **' . $minimumAge . '** and above. Members without a recorded birth date are not included.',
                'context' => [
                    'membership' => $context['membership'] ?? ['active_members' => 0],
                    'age_filter' => ['minimum_age' => $minimumAge, 'matching_members' => $members->count()],
                ],
            ];
        }

        if ($this->isMemberCountQuestion($message)) {
            return [
                'source'  => 'data',
                'reply'   => 'There are **' . number_format((int) ($context['membership']['active_members'] ?? 0)) . '** active members in the association. Archived members are not included.',
                'context' => ['membership' => $context['membership'] ?? ['active_members' => 0]],
            ];
        }

        if ($this->isMemberListFollowup($message, $history)) {
            $members = Member::query()
                ->orderBy('name')
                ->get()
                ->map(fn (Member $member) => $member->fullName())
                ->filter()
                ->values()
                ->all();

            return [
                'source'  => 'data',
                'reply'   => $this->memberListReply($members),
                'context' => [
                    'membership' => $context['membership'] ?? ['active_members' => 0],
                    'member_names' => $members,
                ],
            ];
        }

        if (($clarification = $this->clarificationFor($message, $history)) !== null) {
            return [
                'source' => 'clarification',
                'reply' => $clarification['reply'],
                'clarification' => $clarification['options'],
                'context' => [],
            ];
        }

        $parsedMonth = $this->parseRequestedMonth($message);

        if ($this->isFarmerActivityQuestion($message) === false
            && $this->previousMessageIsFarmerActivity($history)
            && $parsedMonth !== null) {
            return $this->farmerActivityAnswer($message);
        }

        if ($this->isFarmerActivityQuestion($message) === false
            && $this->previousMessageIsFarmerActivity($history)
            && preg_match('/\b(?:i\s+mean|i\s+meant|october|september|november|december|january|february|march|april|may|june|july|august)\b/iu', $message) === 1) {
            return $this->farmerActivityAnswer($message);
        }

        if ($parsedMonth !== null && preg_match('/\b(report|harvest|harvests|overview|summary|review|records|comparison|compare)\b/iu', $message) === 1) {
            return $this->harvestMonthAnswer($message);
        }

        if (($context['coverage']['reports'] ?? 0) === 0) {
            return [
                'source'  => 'fallback',
                'reply'   => 'No harvest reports have been recorded yet, so there is nothing to analyse.',
                'context' => $context,
            ];
        }

        if (($focus = $this->focusFarmer($context, $message, $history)) !== null) {
            $context['farmer_focus'] = $focus;
        }

        $reply = null;
        $feedback = '';

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $userContent = HarvestQaPrompt::user($context, $message, $history);

            if ($feedback !== '') {
                $userContent .= "\n\nYour previous answer was rejected because: " . $feedback
                    . "\nWrite a corrected answer that actually responds to the question, stays proportional, and acknowledges what the user asked.";
            }

            $completion = $this->llm->completeJson(
                [
                    ['role' => 'system', 'content' => HarvestQaPrompt::system()],
                    ['role' => 'user', 'content' => $userContent],
                ],
                self::MAX_TOKENS,
                60,
                ($harvestModel = trim((string) env('GROQ_MODEL_HARVEST', ''))) !== ''
                    ? $harvestModel
                    : null
            );

            $candidate = $this->decode($completion['raw'] ?? '', 'reply');

            if ($candidate === null || $candidate === '') {
                break;
            }

            $reply = $candidate;

            $ai2 = $this->validatorAi->validate(
                $message,
                'admin',
                $reply,
                $context,
            );

            if ($ai2 === null) {
                break;
            }

            if ($ai2['verdict'] === AiResponseValidatorAi::VERDICT_ACCEPT) {
                break;
            }

            if ($ai2['verdict'] === AiResponseValidatorAi::VERDICT_REVISE) {
                if ($ai2['suggested_answer'] !== '' && $ai2['suggested_answer'] !== null) {
                    $reply = $ai2['suggested_answer'];
                }
                break;
            }

            $feedback = $ai2['reason'] ?? 'the answer did not address the user\'s question';

            if ($attempt === 3) {
                $reply = $this->unrelatedAnswer($message);
            }
        }

        if ($greetingPrefix !== null && $reply !== null) {
            $reply = $greetingPrefix . "\n\n" . $reply;
        }

        return [
            'source'  => $reply !== null ? 'ai' : 'fallback',
            'reply'   => $reply !== null
                ? $reply
                : ($this->llm->available()
                    ? $this->fallbackFor($context, $message)
                    : (isset($context['farmer_focus']) === true
                        ? $this->focusFallback($context['farmer_focus'])
                        : ($this->isHarvestDataQuestion($message)
                            ? 'AI is temporarily unavailable right now. Please check your internet connection and try again in a moment.'
                            : $this->unrelatedAnswer($message)))),
            'context' => $context,
        ];
    }

    private function isSystemHelpQuestion(string $message): bool
    {
        return preg_match(
            '/\b(how\s+(?:do|can|to)\s+(?:i|we|you)?\s*(?:use|navigate|find|open|get\s+started)|what\s+can\s+you\s+(?:do|help)|what\s+is\s+this|how\s+does\s+this\s+work|use\s+this|this\s+system|what\s+can\s+you\s+do|ano\s+ang\s+pwede|ano\s+kaya|pwede|magtanong|magsaya|mong|gawin|gagawin|tulong|tumulong)\b/iu',
            $message
        ) === 1;
    }

    private function isLanguageCapabilityQuestion(string $message): bool
    {
        return preg_match(
            '/\b(pwede\s+ka\s+magtagalog|pwede\s+ba\s+magtagalog|can\s+you\s+(?:speak|use|answer\s+in)\s+(?:tagalog|taglish)|magtagalog\s+ka(?:\s+ba)?|tagalog\s+ka(?:\s+ba)?|do\s+you\s+(?:speak|know)\s+tagalog)\b/iu',
            trim($message)
        ) === 1;
    }

    private function systemHelpReply(string $message): string
    {
        return "I can help you work with Aquilala’s records and pages.\n\n"
            . "**Things I can help with**\n"
            . "- Harvest performance, seasons, crops, costs, and farmer activity\n"
            . "- Planting requests, members, audit/activity pages\n"
            . "- Showing the page link for the area you need\n"
            . "- Explaining how a page or record works\n\n"
            . "Tell me what you would like to do next, and I will guide you through it.";
    }

    private function isGreetingFlexible(string $message): bool
    {
        $normalized = trim((string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $message));
        $normalized = trim((string) preg_replace('/\s+/u', ' ', $normalized));

        if ($normalized === '' || mb_strlen($normalized) > 45) {
            return false;
        }

        return preg_match(
            '/\b(good\s+(morning|afternoon|evening)|hello|hi|hey|greetings|morning|afternoon|evening|how\s+are\s+you|magandang\s+(umaga|hapon|gabi)|kumusta)\b/iu',
            $normalized
        ) === 1;
    }

    private function greetingReplyFlexible(string $message): string
    {
        $normalized = mb_strtolower(trim((string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $message)));

        if (str_contains($normalized, 'gabi') === true) {
            return 'Magandang gabi! Naririto ako upang tumulong sa mga tala at tanong tungkol sa Aquilala at pagsasaka.';
        }

        if (str_contains($normalized, 'hapon') === true) {
            return 'Magandang hapon! Naririto ako upang tumulong sa mga tala at tanong tungkol sa Aquilala at pagsasaka.';
        }

        if (str_contains($normalized, 'umaga') === true || str_contains($normalized, 'magandang') === true) {
            return 'Magandang umaga! Naririto ako upang tumulong sa mga tala at tanong tungkol sa Aquilala at pagsasaka.';
        }

        if (str_contains($normalized, 'kumusta') === true) {
            return 'Mabuti naman, salamat sa pagtatanong. Naririto ako upang tumulong sa Aquilala.';
        }

        if (str_contains($normalized, 'good evening') === true || str_contains($normalized, 'evening') === true) {
            return 'Good evening! I am here and ready to help you review Aquilala’s records or talk through a farming question.';
        }

        if (str_contains($normalized, 'good afternoon') === true || str_contains($normalized, 'afternoon') === true) {
            return 'Good afternoon! I am here and ready to help you review Aquilala’s records or talk through a farming question.';
        }

        if (str_contains($normalized, 'good morning') === true || str_contains($normalized, 'morning') === true) {
            return 'Good morning! I am here and ready to help you review Aquilala’s records or talk through a farming question.';
        }

        if (str_contains($normalized, 'how are you') === true) {
            return "I'm doing well, thank you. I am here to help with Aquilala's records and farming questions.";
        }

        return 'Hello. I’m here and ready to help you review Aquilala’s harvest records or talk through a farming question.';
    }

    private function isGreeting(string $message): bool
    {
        return preg_match(
            '/^(?:hi|hello|hey|greetings|good\s+(?:morning|afternoon|evening)|how\s+are\s+you)(?:\s+there)?[!?.\s]*$/iu',
            trim($message)
        ) === 1;
    }

    private function greetingReply(string $message): string
    {
        $text = mb_strtolower(trim($message));

        if (str_contains($text, 'good morning') === true) {
            return 'Good morning! I’m here and ready to help you review Aquilala’s harvest records or talk through a farming question.';
        }

        if (str_contains($text, 'good afternoon') === true) {
            return 'Good afternoon! I’m here and ready to help you review Aquilala’s harvest records or talk through a farming question.';
        }

        if (str_contains($text, 'good evening') === true) {
            return 'Good evening! I’m here and ready to help you review Aquilala’s harvest records or talk through a farming question.';
        }

        if (str_contains($text, 'how are you') === true) {
            return 'I’m doing well, thank you. I’m here to help with Aquilala’s records, farming questions, and anything you would like to look into.';
        }

        return 'Hello. I’m here and ready to help you review Aquilala’s harvest records or talk through a farming question.';
    }

    private function isAcknowledgement(string $message): bool
    {
        $text = mb_strtolower(trim((string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $message)));
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        if ($text === '') {
            return false;
        }

        $allowed = ['ok', 'okay', 'alright', 'got it', 'sure', 'fine', 'great', 'cool',
            'thanks', 'thank you', 'thankyou', 'yes', 'no', 'understood', 'gotcha',
            'salamat', 'salamatpo', 'salamatpo.', 'salamatpang', 'maramingsalamat', 'po',
            'okna', 'okaylang', 'tapos', 'taposna', 'oo', 'hindi', 'na'];

        $tokens = explode(' ', $text);

        if (count($tokens) > 5) {
            return false;
        }

        foreach ($tokens as $token) {
            if (in_array($token, $allowed, true) === false) {
                return false;
            }
        }

        return true;
    }


    private function acknowledgementReply(string $message, array $history): string
    {
        $lower = mb_strtolower(trim($message));

        $lastUserQuestion = '';
        foreach (array_reverse($history) as $turn) {
            if (($turn['role'] ?? '') === 'user' && trim((string) ($turn['content'] ?? '')) !== '') {
                $lastUserQuestion = trim((string) $turn['content']);
                break;
            }
        }

        if (preg_match('/\b(salamat|thanks|thank\s+you)\b/i', $lower)) {
            return 'Walang anuman. Naririto ako kapag may kailangan ka sa Aquilala at mga tala ng samahan.';
        }

        if ($lastUserQuestion !== '') {
            return 'Understood. I will hold onto that thread — just ask when you want to continue from "' . mb_substr($lastUserQuestion, 0, 60) . '".';
        }

        return 'Understood. I am here whenever you need anything else about Aquilala’s records.';
    }

    private function isFollowUpContinuation(string $message): bool
    {
        $text = trim($message);
        if ($text === '' || mb_strlen($text) > 40) {
            return false;
        }

        return preg_match(
            '/^(?:why|how|what|which|who|explain|and|then|also|tell\s+me\s+more)(?:\s+\w+){0,6}[?!.]*$/iu',
            $text
        ) === 1;
    }


    private function isTaglish(string $message): bool
    {
        $lower = mb_strtolower(trim($message));

        foreach (['magandang', 'kumusta', 'salamat', ' paano ', ' paano', 'tulong', 'tayo', 'ikaw', 'aking', 'ano ang', ' ang ', ' sa ', ' po ', ' po', ' ba ', 'muna', 'talaga'] as $token) {
            if (str_contains(' ' . $lower . ' ', ' ' . trim($token) . ' ') === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{source: string, reply: string, context: array<string, mixed>}|null
     */
    private function taglishAssist(string $message, array $history): ?array
    {
        if ($this->llm->available() === false) {
            return null;
        }

        $context = $this->context();
        $completion = $this->llm->completeJson([
            ['role' => 'system', 'content' => 'You are Aquilala\'s administrative insight assistant. You may discuss Aquilala harvest records, general agricultural concepts, trends, and system pages. If the user writes in Tagalog or Taglish, answer helpfully in the same language. Do not invent numbers, weather events, farmer facts, or system data. Never mention user roles, permissions, or internal implementation. If the request is outside this scope, politely say you cannot answer it from Aquilala records.'],
            ['role' => 'user', 'content' => 'Question: ' . $message . "

Verified context summary: " . $this->taglishContextSummary($context) . "

Keep the answer to three sentences or fewer."],
        ], 500);

        if ($completion === null) {
            return null;
        }

        $reply = $this->decode($completion['raw'] ?? '', 'reply');

        if ($reply === null || trim($reply) === '') {
            return null;
        }

        $ai2 = $this->validatorAi->validate($message, 'admin', $reply, $context);

        if ($ai2 !== null && $ai2['verdict'] === AiResponseValidatorAi::VERDICT_REJECT) {
            return null;
        }

        if ($ai2 !== null && $ai2['verdict'] === AiResponseValidatorAi::VERDICT_REVISE) {
            if ($ai2['suggested_answer'] !== '' && $ai2['suggested_answer'] !== null) {
                $reply = $ai2['suggested_answer'];
            }
        }

        return [
            'source'  => 'ai',
            'reply'   => $reply,
            'context' => [],
        ];
    }

    private function taglishContextSummary(array $context): string
    {
        $coverage = $context['coverage'] ?? [];

        return sprintf(
            '%d reports, %d farmers, %s to %s',
            (int) ($coverage['reports'] ?? 0),
            (int) ($coverage['farmers'] ?? 0),
            (string) ($coverage['first_harvest'] ?? '-'),
            (string) ($coverage['last_harvest'] ?? '-')
        );
    }

    private function isTimeQuestion(string $message): bool
    {
        return preg_match('/\b(?:anong\s+oras|oras\s+na|kailan)\b/iu', $message) === 1;
    }

    private function isWhyQuestion(string $message): bool
    {
        $text = trim((string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $message));
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        if ($text === '' || mb_strlen($text) > 25) {
            return false;
        }

        return preg_match('/\bbakit\b/iu', $text) === 1;
    }


    private function isDayQuestion(string $message): bool
    {
        $lower = mb_strtolower(trim($message));
        if ($lower === '' || mb_strlen($lower) > 60) {
            return false;
        }

        return preg_match('/\b(?:anong\s+araw|araw\s+ba|anong\s+petsa|petsa\s+ba)\b/iu', $lower) === 1;
    }

    /**
     * @return array{0: int, 1: int}|null  [month, year]
     */
    private function parseRequestedMonth(string $message): ?array
    {
        $lower = mb_strtolower($message);
        $months = [
            'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4,
            'may' => 5, 'june' => 6, 'july' => 7, 'august' => 8,
            'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
            'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4,
            'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'sept' => 9,
            'oct' => 10, 'nov' => 11, 'dec' => 12,
        ];

        $year = null;
        if (preg_match('/\b(19\d{2}|20\d{2})\b/u', $lower, $match) === 1) {
            $year = (int) $match[1];
        }

        foreach ($months as $name => $number) {
            if (preg_match('/\b' . preg_quote($name, '/') . '\b/u', $lower) === 1) {
                return [$number, $year ?: (int) Carbon::now(config('app.timezone'))->year];
            }
        }

        if (preg_match('/\bthis\s+month\b|ang\s+buwan\s+na\s+ito/iu', $lower) === 1) {
            $now = Carbon::now(config('app.timezone'));

            return [(int) $now->month, (int) $now->year];
        }

        if (preg_match('/\blast\s+month\b|nakaraang\s+buwan/iu', $lower) === 1) {
            $month = Carbon::now(config('app.timezone'))->subMonthNoOverflow();

            return [(int) $month->month, (int) $month->year];
        }

        return null;
    }

    private function previousMessageIsFarmerActivity(array $history): bool
    {
        foreach (array_reverse($history) as $turn) {
            if (($turn['role'] ?? null) !== 'user') {
                continue;
            }

            return $this->isFarmerActivityQuestion((string) ($turn['content'] ?? ''));
        }

        return false;
    }

    /**
     * @return array{source: string, reply: string, context: array<string, mixed>}
     */
    private function harvestMonthAnswer(string $message): array
    {
        $parsed = $this->parseRequestedMonth($message);

        if ($parsed === null) {
            return [
                'source'  => 'clarification',
                'reply'   => 'Pwede mo bang sabihin kung anong buwan at taon ang gusto mong tingnan?',
                'context' => [],
            ];
        }

        [$month, $year] = $parsed;

        $reports = \App\Models\HarvestReport::query()
            ->whereYear('harvest_date', $year)
            ->whereMonth('harvest_date', $month)
            ->with(['farmer', 'member'])
            ->get();

        $monthName = Carbon::create($year, $month, 1)->format('F Y');

        if ($reports->isEmpty()) {
            return [
                'source'  => 'data',
                'reply'   => "Walang naitalang harvest report para sa **{$monthName}**.",
                'context' => ['month' => $monthName, 'reports' => 0],
            ];
        }

        $totalYield = (float) $reports->sum('actual_yield_metric_tons');
        $totalArea = (float) $reports->sum('land_area');
        $yieldPerHectare = $totalArea > 0 ? round($totalYield / $totalArea, 3) : null;
        $crops = $reports->pluck('crop_type')->filter()->unique()->sort()->values()->all();
        $farmerCount = $reports->map(fn (\App\Models\HarvestReport $report) => $report->reporterKey())->unique()->count();

        $lines = [
            "## Harvest report for {$monthName}",
            '',
            '**' . number_format($reports->count()) . '** reports from **' . $farmerCount . '** farmers, covering **' . implode(', ', $crops) . '**.',
            '**' . number_format($totalYield, 2) . ' MT** total yield from **' . number_format($totalArea, 2) . ' ha**'
                . ($yieldPerHectare !== null ? ' (**' . $yieldPerHectare . ' MT/ha**)' : '') . '.',
        ];

        return [
            'source'  => 'data',
            'reply'   => implode("\n", $lines),
            'context' => ['month' => $monthName, 'reports' => $reports->count()],
        ];
    }

    private function targetYearFromMessage(string $message): ?int



    {
        $lower = mb_strtolower(trim($message));

        if (preg_match('/\bthis\s+year\b/u', $lower) === 1) {
            return (int) Carbon::now(config('app.timezone'))->year;
        }

        if (preg_match('/\blast\s+year\b/u', $lower) === 1) {
            return (int) Carbon::now(config('app.timezone'))->year - 1;
        }

        if (preg_match('/\b(19\d{2}|20\d{2})\b/u', $lower, $match) === 1) {
            return (int) $match[1];
        }

        return null;
    }

    /**
     * @return array{source: string, reply: string, context: array<string, mixed>}|null
     */
    private function yearScopedAnswer(string $message, array $context): ?array
    {
        $year = $this->targetYearFromMessage($message);

        if ($year === null) {
            return null;
        }

        if (preg_match('/\b(overview|summary|activity|activities|harvest|harvests|season|seasons|performance|report|review|trend|trends)\b/iu', $message) !== 1) {
            return null;
        }

        $periods = collect($context['periods'] ?? [])
            ->filter(fn (array $period) => (int) ($period['year'] ?? 0) === $year)
            ->values();

        if ($periods->isEmpty()) {
            return [
                'source' => 'data',
                'reply'  => 'No harvest reports were recorded in **' . $year . '**, so there is nothing to summarise for that year.',
                'context' => ['year' => $year],
            ];
        }

        $totalReports = (int) $periods->sum('reports');
        $totalYield   = (float) $periods->sum('yield_tons');
        $totalArea    = (float) $periods->sum('area_ha');
        $yieldPerHa   = $totalArea > 0 ? round($totalYield / $totalArea, 3) : null;

        $lines = [
            '### ' . $year . ' harvest overview',
            '',
            '**' . number_format($totalReports) . '** reports across **' . $periods->count() . '** period'
                . ($periods->count() === 1 ? '' : 's') . ', covering **' . number_format($totalArea, 2) . ' ha**, '
                . '**' . number_format($totalYield, 2) . ' MT** total yield'
                . ($yieldPerHa !== null ? ' (' . $yieldPerHa . ' MT/ha)' : '') . '.',
            '',
        ];

        foreach ($periods as $period) {
            $label = (string) ($period['label'] ?? ($year . ' season'));
            $lines[] = '- **' . $label . '**: ' . number_format((int) $period['reports']) . ' reports, '
                . number_format((float) $period['yield_tons'], 2) . ' MT'
                . (isset($period['yield_per_ha']) === true && $period['yield_per_ha'] !== null
                    ? ' (' . $period['yield_per_ha'] . ' MT/ha)'
                    : '')
                . '.';
        }

        $lines[] = '';
        $lines[] = 'Ask about a different year or a specific crop/farmer if you want to go deeper.';

        return [
            'source'  => 'data',
            'reply'   => implode("\n", $lines),
            'context' => ['year' => $year],
        ];
    }

    private function isFarmerActivityQuestion(string $message): bool
    {
        return preg_match(
            '/\b(?:activity|activities|action|actions|update|updates|submission|submissions|recent|today|this\s+(?:week|month|year))\b/iu',
            $message
        ) === 1;
    }


    /**
     * Answer current farmer activity from audit rows, not from harvest history.
     *
     * @return array{source: string, reply: string, context: array<string, mixed>}
     */
    private function farmerActivityAnswer(string $message): array
    {
        $timezone = config('app.timezone');
        [$start, $end, $label] = $this->activityWindow($message, $timezone);

        $activities = ActivityLog::query()
            ->with(['actor', 'user'])
            ->whereIn('type', self::FARM_ACTIVITY_TYPES)
            ->where(function ($query) {
                $query->whereHas('actor', fn ($actor) => $actor->where('role', 'farmer'))
                    ->orWhere(function ($legacy) {
                        $legacy->whereNull('actor_id')
                            ->whereHas('user', fn ($user) => $user->where('role', 'farmer'));
                    });
            })
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->latest('created_at')
            ->get();

        $rows = $activities->map(function (ActivityLog $activity): array {
            $farmer = $activity->actor ?? $activity->user;
            $farmerName = $farmer
                ? trim(implode(' ', array_filter([$farmer->first_name, $farmer->last_name])))
                : '';

            return [
                'farmer' => $farmer?->name ?: ($farmerName ?: 'A farmer'),
                'type' => $activity->type,
                'description' => $activity->description,
                'recorded_at' => $activity->created_at?->timezone(config('app.timezone'))->format('g:i A'),
            ];
        })->values()->all();

        // Drop duplicated audit rows (the same event is logged more than once
        // in some paths) so the answer stays focused on what actually changed.
        $rows = array_values(array_unique($rows, SORT_REGULAR));
        $rows = collect($rows)->unique(fn (array $row) => $row['farmer'] . '|' . $row['description'])->values()->all();

        if ($rows === []) {
            return [
                'source' => 'data',
                'reply' => 'I checked the farmer activity records for **' . $label . '**, and no new planting, crop, land, or harvest activity has been recorded yet.',
                'context' => ['farmer_activity' => ['period' => $label, 'count' => 0, 'items' => []]],
            ];
        }

        $shown = array_slice($rows, 0, 8);
        $hidden = count($rows) - count($shown);

        $lines = collect($shown)->map(
            fn (array $row) => '- **' . $row['farmer'] . '**: ' . $row['description']
                . ($row['recorded_at'] ? ' (' . $row['recorded_at'] . ')' : '')
        )->implode("\n");

        $reply = 'I found **' . number_format(count($rows)) . '** farmer '
            . (count($rows) === 1 ? 'activity' : 'activities') . ' recorded in **' . $label . '**:'
            . "\n" . $lines;

        if ($hidden > 0) {
            $reply .= "\n…plus " . number_format($hidden) . " more recent entr" . ($hidden === 1 ? 'y' : 'ies') . ".";
        }

        return [
            'source' => 'data',
            'reply' => $reply,
            'context' => ['farmer_activity' => ['period' => $label, 'count' => count($rows), 'items' => $rows]],
        ];
    }

    private function activityWindow(string $message, string $timezone): array
    {
        $now = Carbon::now($timezone);
        $lower = mb_strtolower($message);

        $parsed = $this->parseRequestedMonth($message);

        if ($parsed !== null && preg_match('/\b(?:today|yesterday|week)\b/u', $lower) !== 1) {
            [$month, $year] = $parsed;
            $start = Carbon::create($year, $month, 1, 0, 0, 0, $timezone)->startOfMonth();
            $end = $start->copy()->addMonth();

            return [$start, $end, Carbon::create($year, $month, 1)->format('F Y')];
        }

        if (preg_match('/\byesterday\b/u', $lower) === 1) {
            $start = $now->copy()->subDay()->startOfDay();
            $end = $start->copy()->addDay();
            return [$start, $end, 'Yesterday'];
        }

        if (preg_match('/\btoday\b/u', $lower) === 1) {
            $start = $now->copy()->startOfDay();
            $end = $start->copy()->addDay();
            return [$start, $end, 'Today'];
        }

        if (preg_match('/\bthis\s+week\b/u', $lower) === 1) {
            $start = $now->copy()->startOfWeek();
            $end = $start->copy()->addWeek();
            return [$start, $end, 'This Week'];
        }

        if (preg_match('/\blast\s+week\b/u', $lower) === 1) {
            $start = $now->copy()->subWeek()->startOfWeek();
            $end = $start->copy()->addWeek();
            return [$start, $end, 'Last Week'];
        }

        if (preg_match('/\blast\s+month\b/u', $lower) === 1) {
            $month = $now->copy()->subMonthNoOverflow();
            $start = $month->copy()->startOfMonth();
            $end = $start->copy()->addMonth();
            return [$start, $end, $month->format('F Y')];
        }

        if (preg_match('/\bthis\s+month\b/u', $lower) === 1 || preg_match('/\bmonth\b/u', $lower) === 1) {
            $start = $now->copy()->startOfMonth();
            $end = $start->copy()->addMonth();
            return [$start, $end, $now->format('F Y')];
        }

        if (preg_match('/\blast\s+year\b/u', $lower) === 1) {
            $start = $now->copy()->subYear()->startOfYear();
            $end = $start->copy()->addYear();
            return [$start, $end, (string) ($now->year - 1)];
        }

        if (preg_match('/\bthis\s+year\b/u', $lower) === 1 || preg_match('/\byear\b/u', $lower) === 1) {
            $start = $now->copy()->startOfYear();
            $end = $start->copy()->addYear();
            return [$start, $end, (string) $now->year];
        }

        $start = $now->copy()->startOfMonth();
        $end = $start->copy()->addMonth();
        return [$start, $end, $now->format('F Y')];
    }

    private function isIdentityQuestion(string $message): bool
    {
        return preg_match(
            '/^(?:who\s+are\s+you|who\s+r\s+u|who\s+u|do\s+you\s+know\s+who\s+i\s+am|do\s+you\s+recognize\s+me|what\s+are\s+you|what\s+can\s+you\s+do|what\s+do\s+you\s+do|tell\s+me\s+about\s+yourself|sino\s+ka(?:\s+ba)?|ano\s+ka(?:\s+ba)?|ai\s+ka\s+ba|ikaw\s+ba\s+ang\s+ai|tunay\s+ka\s+ba)[!?.\s]*$/iu',
            trim($message)
        ) === 1;
    }

    private function isSelfRecognitionQuestion(string $message): bool
    {
        return preg_match(
            '/^(?:do\s+you\s+know\s+who\s+i\s+am|do\s+you\s+recognize\s+me)[!?.\s]*$/iu',
            trim($message)
        ) === 1;
    }

    private function dateQuestionOffset(string $message): ?int
    {
        $text = mb_strtolower(trim($message));

        if (preg_match(
            '/^(?:what\s+(?:day|date)\s+is\s+it(?:\s+(?:today|now))?|what\s+is\s+today(?:\x27s)?\s+date|what\s+day\s+are\s+we\s+on)[!?.\s]*$/iu',
            $text
        ) === 1 || $text === 'today') {
            return 0;
        }

        if (in_array($text, ['tomorrow', 'what day is tomorrow', "what is tomorrow's date"], true) === true) {
            return 1;
        }

        if (in_array($text, ['yesterday', 'what day was yesterday', "what was yesterday's date"], true) === true) {
            return -1;
        }

        if (in_array($text, ['the day after tomorrow', 'day after tomorrow'], true) === true) {
            return 2;
        }

        return null;
    }

    private function isMemberCountQuestion(string $message): bool
    {
        return preg_match(
            '/\b(?:how\s+many|number\s+of|count\s+of|total)\b.*\bmembers?\b|\bmembers?\b.*\b(?:how\s+many|count|number|total)\b/iu',
            trim($message)
        ) === 1;
    }

    /**
     * Recognize short member-age questions even when the administrator types
     * common keyboard errors such as "amny" or "adn".
     *
     * @return array{minimum_age: int}|null
     */
    private function memberAgeQuestion(string $message): ?array
    {
        $text = mb_strtolower(trim($message));
        $text = strtr($text, [
            'memebers' => 'members',
            'membres'  => 'members',
            'amny'     => 'many',
            'adn'      => 'and',
            'agge'     => 'age',
            'ages'     => 'age',
        ]);

        if (preg_match('/\bmembers?\b/u', $text) !== 1 && preg_match('/\b(?:many|count|number)\b/u', $text) !== 1) {
            return null;
        }

        if (preg_match('/\b(?:age|aged|years?)\b/u', $text) !== 1) {
            return null;
        }

        if (preg_match('/\b(\d{1,3})\s*(?:\+|and\s+up|or\s+older|or\s+above)\b/u', $text, $match) !== 1) {
            return null;
        }

        return ['minimum_age' => max(0, (int) $match[1])];
    }

    /**
     * Return choices instead of guessing when a short question could refer to
     * more than one system subject.
     *
     * @return array{reply: string, options: array<int, array{label: string, question: string}>}|null
     */
    private function clarificationFor(string $message, array $history = []): ?array
    {
        $text = mb_strtolower(trim($message));
        $text = strtr($text, [
            'amny' => 'many',
            'adn' => 'and',
            'aga' => 'age',
            'agge' => 'age',
        ]);

        if (preg_match('/\b(?:who|how\s+many|how\s+much)\b.*\b\d{1,3}\b.*\b(?:age|aged|and\s+up|older|above)\b/iu', $text) === 1) {
            return [
                'reply' => 'I want to make sure I understood that correctly. What would you like to find?',
                'options' => [
                    ['label' => 'Members aged 50 and above', 'question' => 'How many members are aged 50 and above?'],
                    ['label' => 'Members aged 50 and above by name', 'question' => 'Who are the members aged 50 and above?'],
                    ['label' => 'Something else', 'question' => ''],
                ],
            ];
        }

        $isShortFollowup = collect($history)->contains(
            fn (array $turn) => ($turn['role'] ?? null) === 'assistant'
        );

        if (! $isShortFollowup
            && mb_strlen($text) <= 24
            && preg_match('/\b(?:who|what|which|how|why)\b/iu', $text) === 1) {
            return [
                'reply' => 'I’m not certain what you mean yet. Choose a topic or clarify it in your own words.',
                'options' => [
                    ['label' => 'Members and accounts', 'question' => 'Tell me about the association members and user accounts.'],
                    ['label' => 'Harvest performance', 'question' => 'Summarise the association harvest performance.'],
                    ['label' => 'Crops and seasons', 'question' => 'Show me the crop and season trends.'],
                    ['label' => 'Something else', 'question' => ''],
                ],
            ];
        }

        return null;
    }

    /**
     * Resolve a short follow-up such as "who are they?" against the preceding
     * member-count turn instead of treating it as an unrelated question.
     *
     * @param  array<int, array{role: string, content: string}> $history
     */
    private function isMemberListFollowup(string $message, array $history): bool
    {
        if (preg_match('/^(?:who\s+are\s+they|who\s+are\s+the\s+members|list\s+the\s+members|show\s+(?:me\s+)?the\s+members)[!?.\s]*$/iu', trim($message)) !== 1) {
            return false;
        }

        return collect($history)->contains(function (array $turn) {
            return ($turn['role'] ?? null) === 'user'
                && $this->isMemberCountQuestion((string) ($turn['content'] ?? ''));
        });
    }

    /**
     * @param  array<int, string> $members
     */
    private function memberListReply(array $members): string
    {
        if ($members === []) {
            return 'There are no active members in the association. Archived members are not included.';
        }

        return 'The **' . number_format(count($members)) . '** active members are:' . "\n"
            . implode("\n", array_map(fn (string $name) => '- **' . $name . '**', $members))
            . "\n\nArchived members are not included.";
    }

    /**
     * The fallback that matches the question actually asked: the farmer
     * dossier when one was resolved, the five-section overview otherwise.
     *
     * @param  array<string, mixed>  $context
     */
    private function fallbackFor(array $context, string $message): string
    {
        if (isset($context['farmer_focus']) === true) {
            return $this->focusFallback($context['farmer_focus']);
        }

        if ($this->isHarvestDataQuestion($message) === false) {
            return $this->unrelatedAnswer($message);
        }

        return $this->fallback($context);
    }

    private function weatherSummary(string $message): string
    {
        $weather = WeatherService::getCurrentWeather();

        if (empty($weather['is_available']) === true) {
            return 'Current weather for **Bulan, Sorsogon** is temporarily unavailable. Please try again in a moment.';
        }

        $temperature = isset($weather['temperature']) ? round((float) $weather['temperature'], 1) . '°C' : 'n/a';
        $condition = (string) ($weather['condition'] ?? 'unknown conditions');
        $humidity = $weather['humidity'] ?? null;
        $wind = $weather['wind_speed'] ?? null;
        $updated = (string) ($weather['updated_at'] ?? '');

        $lines = [
            '**Bulan, Sorsogon** right now: **' . $temperature . ' · ' . $condition . '**'
                . ($humidity !== null ? ', humidity **' . $humidity . '%**' : '')
                . ($wind !== null ? ', wind **' . $wind . ' km/h**' : '')
                . ($updated !== '' ? ' (updated ' . $updated . ')' : '') . '.',
        ];

        if (preg_match('/\bforecast\b/iu', $message) === 1) {
            $forecast = WeatherService::getHourlyForecast();

            if ($forecast !== []) {
                $samples = array_values(array_intersect_key($forecast, array_flip([0, 3, 7])));

                if ($samples !== []) {
                    $lines[] = '';
                    $lines[] = 'Next up:';

                    foreach ($samples as $hour) {
                        $lines[] = '- ' . (string) ($hour['time'] ?? '?')
                            . ': ' . (isset($hour['temperature']) ? round((float) $hour['temperature'], 1) . '°C' : 'n/a')
                            . ', ' . (string) ($hour['condition'] ?? 'n/a')
                            . ' (' . (int) ($hour['rain_prob'] ?? 0) . '% rain).';
                    }
                }
            }
        }

        $lines[] = '';
        $lines[] = 'This is a live OpenWeather reading for Bulan, Sorsogon, not a harvest-records answer.';

        return implode("\n", $lines);
    }

    /**
     * @return array{source: string, reply: string, context: array<string, mixed>}
     */
    private function weatherAnswer(string $message): array
    {
        if (preg_match('/\b(tokyo|manila|cebu|davao|makati|quezon|baguio)\b/iu', $message) === 1) {
            return [
                'source' => 'fallback',
                'reply'  => $this->unrelatedAnswer($message),
                'context' => [],
            ];
        }

        return [
            'source'  => 'data',
            'reply'   => $this->weatherSummary($message),
            'context' => ['weather' => WeatherService::getCurrentWeather()],
        ];
    }

    /**
     * @return array{source: string, reply: string, context: array<string, mixed>}|null
     */
    private function pageLinkReply(string $message): ?array
    {
        $pages = $this->adminPageCatalog();
        if ($pages === []) {
            return null;
        }

        $lower = mb_strtolower(trim($message));

        $hasTrigger = str_contains($lower, 'page')
            || str_contains($lower, 'where') === true
            || str_contains($lower, 'find') === true
            || str_contains($lower, 'link') === true
            || str_contains($lower, 'open') === true
            || str_contains($lower, 'navigate') === true
            || str_contains($lower, 'menu') === true
            || str_contains($lower, 'location') === true
            || str_contains($lower, 'go to') === true
            || str_contains($lower, 'take me') === true
            || str_contains($lower, 'pano') === true
            || str_contains($lower, 'paano') === true
            || str_contains($lower, 'makikita') === true
            || str_contains($lower, 'saan') === true
            || str_contains($lower, 'punntahan') === true
            || str_contains($lower, 'dark') === true
            || str_contains($lower, 'mode') === true
            || str_contains($lower, 'theme') === true
            || str_contains($lower, 'schedule') === true
            || str_contains($lower, 'meeting') === true;

        if (! $hasTrigger) {
            return null;
        }

        $messageWords = array_values(array_unique(preg_split('/\s+/u', preg_replace('/[^a-z0-9\s]+/iu', ' ', $lower) ?? '') ?: []));
        $matches = [];

        $aliases = [
            'Appearance' => ['dark mode', 'display theme', 'sidebar color', 'theme', 'kulay'],
            'Members' => ['members list', 'lista ng mga member', 'member list', 'mga member'],
            'Weather Log' => ['weather log', 'weather history', 'tala ng panahon'],
            'Calendar' => ['calendar', 'schedule', 'meeting', 'event'],
            'Events' => ['events', 'meeting', 'schedule'],
            'Harvest Reports' => ['reports', 'report for october', 'reports for october'],
            'General Settings' => ['settings', 'appearance', 'dark mode', 'theme'],
            'View Crop Trends' => ['crop trends', 'planted crops', 'harvested crops', 'quotation crops', 'varieties'],
        ];

        foreach ($pages as $label => $routeName) {
            $labelLower = mb_strtolower($label);
            $labelWords = array_values(array_unique(preg_split('/\s+/u', preg_replace('/[^a-z0-9\s]+/iu', ' ', $labelLower) ?? '') ?: []));
            $extraWords = [];

            if (isset($aliases[$label]) === true) {
                foreach ($aliases[$label] as $alias) {
                    $extraWords = array_merge($extraWords, preg_split('/\s+/u', preg_replace('/[^a-z0-9\s]+/iu', ' ', mb_strtolower($alias)) ?? '') ?: []);
                }
            }

            $stopWords = ['ako', 'ang', 'ang', 'sa', 'ng', 'mga', 'po', 'ba', 'kung', 'at', 'na', 'kong'];
            $significantMessageWords = array_values(array_diff($messageWords, $stopWords));
            $significantAllWords = array_values(array_diff(array_merge($labelWords, $extraWords), $stopWords));

            $score = count(array_intersect($significantAllWords, $significantMessageWords));

            if ($score === 0) {
                foreach ($aliases[$label] ?? [] as $alias) {
                    if (str_contains($lower, mb_strtolower($alias)) === true) {
                        $score = max($score, 2);
                    }
                }
            }

            if ($score > 0) {
                $matches[$label] = ['route' => $routeName, 'score' => $score];
            }
        }

        if ($matches === [] && preg_match('/\bpages?\b/iu', $lower) === 1) {
            foreach ($pages as $label => $routeName) {
                $matches[$label] = ['route' => $routeName, 'score' => 1];
            }
        }

        if ($matches === []) {
            return null;
        }

        uasort($matches, fn (array $left, array $right): int => $right['score'] <=> $left['score']);
        $matches = array_slice($matches, 0, 8, true);

        $descriptions = [
            'Dashboard' => 'where you can see the overall association overview.',
            'AI Harvest Insights' => 'where you can chat about harvest data and trends.',
            'Members' => 'where you can view, search, and manage members.',
            'Import Members' => 'where you can import member records.',
            'Import Uploads' => 'where you can check import files and previews.',
            'All Users' => 'where you can view and manage user accounts.',
            'Create Account' => 'where you can create and register a new account.',
            'Harvest Performance' => 'where you can review harvest performance.',
            'Harvest Reports' => 'where you can filter, search, and archive harvest reports.',
            'Planting Requests' => 'where you can confirm or reject planting requests.',
            'Calendar' => 'where you can view the association calendar.',
            'Events' => 'where you can manage association events.',
            'Planting Seasons' => 'where you can configure planting seasons.',
            'Product Catalog' => 'where you can manage products and inputs.',
            'Stores' => 'where you can manage store owners and paperwork.',
            'View Crop Trends' => 'where you can review planted, harvested and quoted crops and their varieties.',
            'General Settings' => 'where you can open the settings hub.',
            'Season Settings' => 'where you can set season parameters.',
            'Appearance' => 'where you can change sidebar colors and display mode.',
            'Weather Log' => 'where you can log typhoons, floods, and weather events.',
            'Archive' => 'where you can restore archived records.',
            'Audit Log' => 'where you can review user audit activity.',
            'Activity History' => 'where you can check activity timelines.',
        ];

        $links = [];

        foreach ($matches as $label => $details) {
            try {
                $url = route((string) $details['route']);
            } catch (\Throwable $e) {
                continue;
            }

            $links[] = '- [' . $label . '](' . $url . ') — ' . ($descriptions[$label] ?? 'Open this page directly.');
        }

        if ($links === []) {
            return null;
        }

        return [
            'source'  => 'conversation',
            'reply'   => "Here are the page links that match your request. Open the one that fits what you need:\n" . implode("\n", $links),
            'context' => [],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function adminPageCatalog(): array
    {
        $pages = [
            'Dashboard' => 'dashboard.admin',
            'AI Harvest Insights' => 'admin.harvests.ai',
            'Members' => 'admin.members.index',
            'Import Members' => 'admin.members.import',
            'All Users' => 'admin.users.index',
            'Create Account' => 'admin.users.create',
            'Harvest Performance' => 'admin.harvests.index',
            'Harvest Reports' => 'admin.harvests.reports',
            'Planting Requests' => 'admin.plantings.index',
            'Calendar' => 'admin.calendar.index',
            'Events' => 'admin.calendar.events',
            'Planting Seasons' => 'admin.operations.seasons',
            'Product Catalog' => 'admin.operations.catalog',
            'Stores' => 'admin.stores.index',
            'View Crop Trends' => 'admin.quotations.index',
            'General Settings' => 'admin.settings.index',
            'Season Settings' => 'admin.settings.seasons',
            'Appearance' => 'admin.settings.interface',
            'Weather Log' => 'admin.settings.weather',
            'Archive' => 'admin.archive',
            'Audit Log' => 'admin.audit.index',
            'Activity History' => 'admin.activity.index',
        ];

        $available = [];

        foreach ($pages as $label => $routeName) {
            if (\Illuminate\Support\Facades\Route::has($routeName)) {
                $available[$label] = $routeName;
            }
        }

        return $available;
    }

    /**
     * A clear, human-like answer when the question is unrelated to harvest
     * records and the system cannot help. The user is told exactly why, in one
     or two sentences, and what the assistant can do instead.
     */
    private function unrelatedAnswer(string $message): string
    {
        if ($this->isTaglish($message)) {
            return 'Hindi ko masasagot iyan mula sa datos ng Aquilala. Maaari mo akong tanungin tungkol sa mga ani, season, aktibidad ng magsasaka, gastos, miyembro, tala ng panahon, at mga page ng sistema. Maaari mo rin kitang gabayan kung paano gamitin ang system.';
        }
        $lower = mb_strtolower(trim($message));

        // Greetings and courtesy get a human-like reply back, not a refusal.
        if (preg_match('/\b(good\s+(morning|afternoon|evening)|hello|hi|hey|good\s+day)\b/i', $lower) === 1) {
            return $this->greetingReplyFlexible($message);
        }

        // Thanks and identity get a short, direct reply.
        if (preg_match('/\b(thanks|thank\s+you)\b/i', $lower)) {
            return 'You are welcome. I am here to help with Aquilala’s harvest records — yields, seasons, crops, farmers, costs, and the activity log.';
        }

        if (preg_match('/\b(who\s+are\s+you|what\s+are\s+you|what\s+can\s+you\s+do)\b/i', $lower)) {
            return 'I am Aquilala’s administrative insight assistant. I can discuss the association’s harvest records, explain general agricultural concepts, help interpret trends, and think through practical questions that relate to your work.';
        }

        return "I cannot answer that from Aquilala’s data. I can help with harvest yields, seasons, crops, farmers, costs, member counts, activity logs, weather records, and page navigation (including the harvest records UI). Ask me about one of those, or ask me to show the page you need.";
    }

    private function isHarvestDataQuestion(string $message): bool
    {
        // Weather forecasts, other cities, and future-tense queries are not
        // about Aquilala's recorded harvest data, even though the words
        // "weather" and "today" appear in them.
        if (preg_match('/\b(?:forecast|temperature|tokyo|manila|tomorrow)\b/iu', $message) === 1) {
            return false;
        }

        return preg_match(
            '/\b(harvest|yield|crop|season|farmer|plant|planting|report|cost|expense|weather|rain|flood|drought|typhoon|area|hectare|ton|tonne|rice|corn|eggplant|tomato|performance|trend|compare|highest|lowest|best|worst|summary|summarise|summarize|overview|data|activity|activities|action|actions|update|updates|submission|submissions|today|recent|how\s+many|how\s+much)\b/iu',
            $message
        ) === 1;
    }

    // ────────────────────────────────────────────────────────────────
    //  Context builders
    // ────────────────────────────────────────────────────────────────

    /**
     * One aggregate row per harvest year + season, ordered chronologically.
     *
     * @param  Collection<int, HarvestDigestRow>  $reports
     * @return array<int, array<string, mixed>>
     */
    private function periods(Collection $reports): array
    {
        return $reports
            ->groupBy(fn (HarvestDigestRow $r) => $r->harvest_date->format('Y') . '-' . $r->season)
            ->map(function (Collection $rows, string $key) {
                [$year, $season] = explode('-', $key);
                $first = Carbon::parse($rows->min('harvest_date'));

                return $this->summarize($rows) + [
                    'label'        => $year . ' ' . ucfirst($season) . ' Season',
                    'year'         => (int) $year,
                    'season'       => $season,
                    'first_harvest' => $this->dateOf($rows->min('harvest_date')),
                    'last_harvest'  => $this->dateOf($rows->max('harvest_date')),
                    '_sort'        => $first->timestamp,
                ];
            })
            ->sortBy('_sort')
            ->map(fn (array $period) => Arr::except($period, '_sort'))
            ->values()
            ->all();
    }

    /**
     * Totals for a set of reports: area, yield, yield/ha, expenses, cost/ton.
     *
     * @param  Collection<int, HarvestDigestRow>  $rows
     * @return array<string, mixed>
     */
    private function summarize(Collection $rows): array
    {
        $area    = (float) $rows->sum('land_area');
        $yield   = (float) $rows->sum('actual_yield_metric_tons');
        $spend   = (float) $rows->sum('actual_total_expenses');

        return [
            'reports'          => $rows->count(),
            'farmers'          => $rows->map(fn (HarvestDigestRow $report) => $report->reporterKey())->unique()->count(),
            'area_ha'          => round($area, 2),
            'yield_tons'       => round($yield, 2),
            'yield_per_ha'     => $area > 0 ? round($yield / $area, 3) : null,
            'expenses_php'     => round($spend, 2),
            'expenses_per_ha'  => $area > 0 ? round($spend / $area, 2) : null,
            'expenses_per_ton' => $yield > 0 ? round($spend / $yield, 2) : null,
        ];
    }

    /**
     * Latest period against the one before it — the "recent vs past" question.
     *
     * @param  array<int, array<string, mixed>>  $periods
     * @return array<string, mixed>|null
     */
    private function recentVsPrevious(array $periods): ?array
    {
        if (count($periods) < 2) {
            return null;
        }

        $recent   = $periods[count($periods) - 1];
        $previous = $periods[count($periods) - 2];

        return [
            'recent_label'        => $recent['label'],
            'previous_label'      => $previous['label'],
            'recent_reports'      => $recent['reports'],
            'previous_reports'    => $previous['reports'],
            'recent_yield_per_ha' => $recent['yield_per_ha'],
            'previous_yield_per_ha' => $previous['yield_per_ha'],
            'yield_per_ha_change_pct' => $this->pctChange($previous['yield_per_ha'], $recent['yield_per_ha']),
            'recent_expenses_per_ton' => $recent['expenses_per_ton'],
            'previous_expenses_per_ton' => $previous['expenses_per_ton'],
            'expenses_per_ton_change_pct' => $this->pctChange($previous['expenses_per_ton'], $recent['expenses_per_ton']),
            'yield_tons_change_pct' => $this->pctChange((float) $previous['yield_tons'], (float) $recent['yield_tons']),
        ];
    }

    /**
     * @param  Collection<int, HarvestDigestRow>  $reports
     * @return array<string, mixed>
     */
    private function bySeason(Collection $reports): array
    {
        return $reports
            ->groupBy('season')
            ->map(fn (Collection $rows, string $season) => $this->summarize($rows) + [
                'label' => $season === 'wet' ? 'Wet Season' : 'Dry Season',
            ])
            ->sortBy(fn ($summary, string $season) => $season === 'dry' ? 0 : 1)
            ->toArray();
    }

    /**
     * Per-crop totals plus that crop's own latest-vs-previous movement, so the
     * model can separate "everything fell" from "one crop dragged the average".
     *
     * @param  Collection<int, HarvestDigestRow>  $reports
     * @return array<int, array<string, mixed>>
     */
    private function byCrop(Collection $reports): array
    {
        return $reports
            ->groupBy('crop_type')
            ->map(function (Collection $rows, string $crop) {
                $summary = $this->summarize($rows);
                $series  = $this->periods($rows);

                $recent   = $series[count($series) - 1] ?? null;
                $previous = count($series) >= 2 ? $series[count($series) - 2] : null;

                return $summary + [
                    'crop'                 => $crop,
                    'period_count'         => count($series),
                    'recent_label'         => $recent['label'] ?? null,
                    'recent_yield_per_ha'  => $recent['yield_per_ha'] ?? null,
                    'previous_yield_per_ha' => $previous['yield_per_ha'] ?? null,
                    'yield_per_ha_change_pct' => $previous
                        ? $this->pctChange($previous['yield_per_ha'], $recent['yield_per_ha'])
                        : null,
                ];
            })
            ->sortByDesc('yield_tons')
            ->values()
            ->all();
    }

    /**
     * Two leaderboards: most reports filed, and most yield produced. They are
     * computed separately on purpose — they frequently disagree, and that
     * disagreement is worth showing.
     *
     * @param  Collection<int, HarvestDigestRow>  $reports
     * @return array<int, array<string, mixed>>
     */
    private function topFarmers(Collection $reports, string $ranking): array
    {
        $farmers = $reports
            ->groupBy(fn (HarvestDigestRow $report) => $report->reporterKey())
            ->map(fn (Collection $rows) => Arr::except($this->summarize($rows), ['farmers', 'expenses_per_ha'])
                + ['farmer' => $rows->first()->reporterName()]);

        $sorted = $ranking === 'yield'
            ? $farmers->sortByDesc('yield_tons')
            : $farmers->sortByDesc('reports');

        return $sorted
            ->take(self::TOP_FARMERS)
            ->values()
            ->all();
    }

    /**
     * One row per farmer with harvest reports, ordered by yield per hectare
     * (best first, no farmer dropped), with their own season and crop splits.
     *
     * Yield per hectare is the ranking key on purpose: total yield mostly
     * measures how much land someone farms, which is exactly the wrong yard
     * stick for "who performed worst".
     *
     * @param  Collection<int, HarvestDigestRow>  $reports
     * @return array<int, array<string, mixed>>
     */
    private function farmers(Collection $reports): array
    {
        return $reports
            ->groupBy(fn (HarvestDigestRow $report) => $report->reporterKey())
            ->map(function (Collection $rows) {
                $summary = Arr::except($this->summarize($rows), ['farmers']);

                return $summary + [
                    'farmer'        => $rows->first()->reporterName(),
                    'seasons'       => $this->splitBy($rows, 'season'),
                    'crops'         => $this->splitBy($rows, 'crop_type'),
                    'period_labels' => array_column($this->periods($rows), 'label'),
                    'first_harvest' => $this->dateOf($rows->min('harvest_date')),
                    'last_harvest'  => $this->dateOf($rows->max('harvest_date')),
                ];
            })
            ->sortByDesc(fn (array $row) => $row['yield_per_ha'] === null ? -1.0 : (float) $row['yield_per_ha'])
            ->values()
            ->all();
    }

    /**
     * Reports grouped by one column, each group as report count + yield/ha,
     * so a farmer's own wet-vs-dry or rice-vs-corn split can be compared
     * against the association's.
     *
     * @param  Collection<int, HarvestDigestRow>  $rows
     * @return array<string, array{reports: int, yield_per_ha: float|null}>
     */
    private function splitBy(Collection $rows, string $column): array
    {
        return $rows
            ->filter(fn (HarvestDigestRow $row) => trim((string) $row->getAttribute($column)) !== '')
            ->groupBy($column)
            ->map(fn (Collection $group) => [
                'reports'      => $group->count(),
                'yield_per_ha' => $this->summarize($group)['yield_per_ha'],
            ])
            ->toArray();
    }

    /**
     * Variety detail, reachable only through farmer_crops rows that were linked
     * back to a harvest report. Returns [] when nothing is linked, which the
     * prompt treats as "do not discuss varieties".
     *
     * @param  Collection<int, HarvestDigestRow>  $reports
     * @return array<int, array<string, mixed>>
     */
    private function varieties(Collection $reports): array
    {
        $linked = FarmerCrop::with('crop')
            ->whereIn('harvest_report_id', $reports->pluck('id')->all())
            ->get();

        if ($linked->isEmpty()) {
            return [];
        }

        return $linked
            ->groupBy(fn (FarmerCrop $crop) => trim((string) $crop->variety) !== ''
                ? trim((string) $crop->variety)
                : 'Unspecified variety')
            ->map(function (Collection $rows, string $name) {
                $first  = $rows->first();
                $area   = (float) $rows->sum('land_area');
                $yield  = (float) $rows->sum('actual_yield');
                $note   = $first->variety_key
                    ? ($this->crops->varietyByKey($first->crop?->name, $first->variety_key)['note'] ?? null)
                    : null;

                return [
                    'variety'        => $name,
                    'crop'           => $first->crop?->name,
                    'linked_batches' => $rows->count(),
                    'area_ha'        => round($area, 2),
                    'yield_tons'     => round($yield, 2),
                    'yield_per_ha'   => $area > 0 ? round($yield / $area, 3) : null,
                    'note'           => $note,
                ];
            })
            ->sortByDesc('linked_batches')
            ->values()
            ->all();
    }

    /**
     * Every logged weather event, each tagged with the harvest periods its
     * date range falls inside.
     *
     * This is the bridge that lets the analysis answer "why" instead of only
     * "what". An event with an empty `overlapping_periods` is still reported —
     * it just sits outside the recorded harvest range, and the prompt is told
     * not to use it to explain a period.
     *
     * @param  Collection<int, HarvestDigestRow>  $reports
     * @param  array<int, array<string, mixed>>  $periods
     * @return array<int, array<string, mixed>>
     */
    private function weatherEvents(Collection $reports, array $periods): array
    {
        $events = WeatherLog::orderBy('start_date')->orderBy('id')->get();

        if ($events->isEmpty() || $periods === []) {
            return [];
        }

        return $events
            ->map(function (WeatherLog $event) use ($periods) {
                $overlapping = collect($periods)
                    ->filter(fn (array $period) => $event->overlaps(
                        Carbon::parse($period['first_harvest']),
                        Carbon::parse($period['last_harvest'])
                    ))
                    ->pluck('label')
                    ->values()
                    ->all();

                return [
                    'type'               => $event->event_type,
                    'label'              => $event->typeLabel(),
                    'severity'           => $event->severity,
                    'severity_label'     => $event->severityLabel(),
                    'title'              => $event->title,
                    'dates'              => $event->dateRangeLabel(),
                    'notes'              => $event->notes,
                    'overlapping_periods' => $overlapping,
                ];
            })
            ->all();
    }

    /**
     * Hang each period's weather events off the period itself, so the model
     * sees the two together rather than having to join them mentally.
     *
     * @param  array<int, array<string, mixed>>  $periods
     * @param  array<int, array<string, mixed>>  $events
     * @return array<int, array<string, mixed>>
     */
    private function attachWeather(array $periods, array $events): array
    {
        if ($events === []) {
            return array_map(fn (array $period) => $period + ['weather_events' => []], $periods);
        }

        return array_map(function (array $period) use ($events) {
            return $period + [
                'weather_events' => array_values(array_filter(
                    $events,
                    fn (array $event) => in_array($period['label'], $event['overlapping_periods'], true)
                )),
            ];
        }, $periods);
    }

    /**
     * Normal Bicol climate for whichever seasons appear in the data. This is
     * documented climatology from SeasonHelper — a seasonal characteristic,
     * never a record of a weather event.
     *
     * @param  array<int, string>  $seasons
     * @return array<string, mixed>
     */
    private function climatology(array $seasons): array
    {
        $out = [];

        if (in_array('wet', $seasons, true) === true) {
            $habagat = SeasonHelper::getClimateInfo(Carbon::create(2025, 7, 1));
            $amihan  = SeasonHelper::getClimateInfo(Carbon::create(2025, 12, 1));

            $out['wet'] = [
                'label'           => 'Wet Season',
                'months'          => SeasonHelper::getSeasonMonths('wet'),
                'habagat_jun_oct' => $habagat['typical_weather'],
                'amihan_nov_jan'  => $amihan['typical_weather'],
                'standard_advice' => $habagat['recommendation'],
            ];
        }

        if (in_array('dry', $seasons, true) === true) {
            $taginit = SeasonHelper::getClimateInfo(Carbon::create(2025, 3, 1));
            $prep    = SeasonHelper::getClimateInfo(Carbon::create(2025, 5, 1));

            $out['dry'] = [
                'label'           => 'Dry Season',
                'months'          => SeasonHelper::getSeasonMonths('dry'),
                'taginit_feb_apr' => $taginit['typical_weather'],
                'transition_may'  => $prep['typical_weather'],
                'standard_advice' => $taginit['recommendation'],
            ];
        }

        return $out;
    }

    // ────────────────────────────────────────────────────────────────
    //  Subject resolution — what makes a bare "why" mean something
    // ────────────────────────────────────────────────────────────────

    /**
     * Build `farmer_focus`: one farmer's own rows plus the facts that could
     * explain their yield, ready to be read as questions rather than verdicts.
     *
     * Returns null when nothing in the question or the conversation names or
     * ranks a farmer — a question about a season or a crop needs no dossier.
     *
     * @param  array<string, mixed>  $context
     * @param  array<int, array{role: string, content: string}>  $history
     * @return array<string, mixed>|null
     */
    private function focusFarmer(array $context, string $message, array $history): ?array
    {
        $farmers = $context['farmers'] ?? [];

        if ($farmers === []) {
            return null;
        }

        $subject = $this->resolveSubject($farmers, $message, $history);

        if ($subject === null) {
            return null;
        }

        $name = $subject['farmer'];
        $row  = collect($farmers)->firstWhere('farmer', $name);

        if ($row === null) {
            return null;
        }

        $reports = $this->loadReports()
            ->filter(fn (HarvestDigestRow $report) => $report->reporterName() === $name)
            ->values();

        if ($reports->isEmpty()) {
            return null;
        }

        // Plantings and activity live on the account, so member-filed
        // history (no user_id yet) simply has none to show.
        $reporterId = $reports->first()->user_id;

        $plantings = $reporterId === null ? collect() : FarmerCrop::with('crop')
            ->where('user_id', $reporterId)
            ->get()
            ->sortByDesc(fn (FarmerCrop $crop) => $crop->planting_date?->getTimestamp() ?? 0)
            ->take(self::FOCUS_PLANTINGS)
            ->values();

        $activity = $reporterId === null ? collect() : ActivityLog::whereIn('type', self::FARM_ACTIVITY_TYPES)
            ->where('user_id', $reporterId)
            ->orderByDesc('created_at')
            ->limit(self::FOCUS_ACTIVITY)
            ->get();

        $against = $this->againstAssociation($row, $context);

        return [
            'farmer'             => $name,
            'resolved_by'        => $subject['resolved_by'],
            'summary'            => $row,
            'vs_association'     => $against,
            'reports'            => $this->focusReports($reports),
            'plantings'          => $this->focusPlantings($plantings),
            'activity_log'       => $this->focusActivity($activity),
            'candidate_readings' => $this->candidateReadings($row, $against, $plantings, $activity, $context),
        ];
    }

    /**
     * Which farmer is this turn about, walking the question first and the
     * conversation backwards after it — newest text wins, and within a text
     * the farmer named first wins.
     *
     * A farmer name always beats a ranking word, so an answer that says
     * "Juan Cruz has the lowest yield" followed by "why" stays on Juan Cruz
     * instead of re-deriving whoever happens to rank worst today.
     *
     * @param  array<int, array<string, mixed>>  $farmers
     * @param  array<int, array{role: string, content: string}>  $history
     * @return array{farmer: string, resolved_by: string}|null
     */
    private function resolveSubject(array $farmers, string $message, array $history): ?array
    {
        $texts = [$message];

        foreach (array_reverse($history) as $turn) {
            // Only the farmer's own follow-up turns may carry a subject forward.
            // Assistant messages can name farmers incidentally, and letting them
            // supply the subject makes unrelated follow-up questions drift into
            // that farmer's dossier. A short follow-up such as a bare "why"
            // may still use them, because the previous answer is exactly what
            // the administrator refers to then.
            if (($turn['role'] ?? null) === 'assistant' && $this->isFollowUpContinuation($message) === false) {
                continue;
            }

            if (($turn['role'] ?? null) !== 'user' && ($turn['role'] ?? null) !== 'assistant') {
                continue;
            }

            $texts[] = (string) ($turn['content'] ?? '');
        }

        foreach ($texts as $index => $text) {
            if (trim($text) === '') {
                continue;
            }

            if (($named = $this->firstMention($text, $farmers)) !== null) {
                return [
                    'farmer'      => $named,
                    'resolved_by' => $index === 0
                        ? 'named in this question'
                        : 'named earlier in the conversation',
                ];
            }

            if (($ranking = $this->resolveRanking($text)) !== null) {
                $ranked = $this->rankedFarmer($farmers, $ranking[0], $ranking[1]);

                if ($ranked !== null) {
                    return [
                        'farmer'      => $ranked,
                        'resolved_by' => $index === 0
                            ? 'ranking asked for in this question'
                            : 'ranking asked for earlier in the conversation',
                    ];
                }
            }
        }

        return null;
    }

    /**
     * The farmer whose name appears first in $text, matching the full name
     * before falling back to any distinctive part of it.
     *
     * A name part shared by two farmers ("Farmer" in both "Farmer Ana" and
     * "Farmer Ben") identifies nobody, so those parts are dropped — otherwise
     * the word "farmer" in an ordinary question would pick an arbitrary
     * farmer instead of letting the ranking rules run.
     *
     * @param  array<int, array<string, mixed>>  $farmers
     */
    private function firstMention(string $text, array $farmers): ?string
    {
        $partsByFarmer = [];
        $partCounts    = [];

        foreach ($farmers as $farmer) {
            $name = (string) ($farmer['farmer'] ?? '');

            if ($name === '' || $name === 'Unknown farmer') {
                continue;
            }

            foreach (preg_split('/\s+/', $name) as $part) {
                $key = mb_strtolower($part);

                $partsByFarmer[$name][$key] = $part;
                $partCounts[$key] = ($partCounts[$key] ?? 0) + 1;
            }
        }

        $closest   = null;
        $closestAt = PHP_INT_MAX;

        foreach ($partsByFarmer as $name => $parts) {
            $at = null;

            if (preg_match('/\b' . preg_quote($name, '/') . '\b/u', $text, $m, PREG_OFFSET_CAPTURE) === 1) {
                $at = $m[0][1];
            } else {
                foreach ($parts as $key => $part) {
                    // Four characters or more keeps "Ana" from matching
                    // "analysis"; a shared part matches nobody.
                    if (mb_strlen($part) < 4 || $partCounts[$key] > 1) {
                        continue;
                    }

                    if (preg_match('/\b' . preg_quote($part, '/') . '\b/u', $text, $m, PREG_OFFSET_CAPTURE) === 1) {
                        if ($at === null || $m[0][1] < $at) {
                            $at = $m[0][1];
                        }
                    }
                }
            }

            if ($at !== null && $at < $closestAt) {
                $closestAt = $at;
                $closest = $name;
            }
        }

        return $closest;
    }

    /**
     * Ranking words, most specific first: cadence words pin the metric to
     * report count, performance words to yield per hectare.
     *
     * @return array{0: string, 1: string}|null  Column and direction.
     */
    private function resolveRanking(string $text): ?array
    {
        $lower = mb_strtolower($text);

        $rules = [
            ['/\b(fewest|least|fewer|rarely|seldom|infrequent\w*|least often|lowest number)\b/', 'reports', 'asc'],
            ['/\b(most reports|most often|most frequently|frequent\w*|often|highest number|most active)\b/', 'reports', 'desc'],
            ['/\b(worst|lowest|bottom|weakest|poorest|smallest yield|lowest yield|least productive|underperform\w*)\b/', 'yield_per_ha', 'asc'],
            ['/\b(best|highest|top|leading|leader|strongest|highest yield|top yield|most productive|outperform\w*)\b/', 'yield_per_ha', 'desc'],
        ];

        foreach ($rules as [$pattern, $column, $direction]) {
            if (preg_match($pattern, $lower) === 1) {
                return [$column, $direction];
            }
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $farmers
     */
    private function rankedFarmer(array $farmers, string $column, string $direction): ?string
    {
        $sorted = collect($farmers)->sortBy(
            fn (array $row) => (float) ($row[$column] ?? -1),
            SORT_NUMERIC,
            $direction === 'desc'
        );

        return $sorted->first()['farmer'] ?? null;
    }

    /**
     * The farmer against the association, expressed only as numbers the
     * digest already holds — nothing here is an opinion.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function againstAssociation(array $row, array $context): array
    {
        $totals   = $context['totals'] ?? [];
        $coverage = $context['coverage'] ?? [];
        $farmers  = $context['farmers'] ?? [];

        $reportsPerFarmer = ($coverage['farmers'] ?? 0) > 0
            ? round($coverage['reports'] / $coverage['farmers'], 2)
            : null;

        $areaPerReport = $row['reports'] > 0
            ? round($row['area_ha'] / $row['reports'], 2)
            : null;

        $associationAreaPerReport = ($coverage['reports'] ?? 0) > 0
            ? round(($totals['area_ha'] ?? 0) / $coverage['reports'], 2)
            : null;

        $yieldRank = collect($farmers)->search(fn (array $other) => $other['farmer'] === $row['farmer']);
        $reportOrder = collect($farmers)->sortByDesc('reports')->values();
        $reportRank = $reportOrder->search(fn (array $other) => $other['farmer'] === $row['farmer']);

        return [
            'yield_per_ha' => [
                'farmer'        => $row['yield_per_ha'],
                'association'   => $totals['yield_per_ha'] ?? null,
                'pct_vs'        => $this->pctChange($totals['yield_per_ha'] ?? null, $row['yield_per_ha']),
                'rank_of'       => $yieldRank === false ? null : $yieldRank + 1,
                'farmers_total' => count($farmers),
            ],
            'total_yield_tons' => [
                'farmer'      => $row['yield_tons'],
                'association' => $totals['yield_tons'] ?? null,
            ],
            'area_per_report_ha' => [
                'farmer'      => $areaPerReport,
                'association' => $associationAreaPerReport,
                'pct_vs'      => $this->pctChange($associationAreaPerReport, $areaPerReport),
            ],
            'reports' => [
                'farmer'            => $row['reports'],
                'association_avg'   => $reportsPerFarmer,
                'pct_vs'            => $this->pctChange($reportsPerFarmer, $row['reports']),
                'rank_of'           => $reportRank === false ? null : $reportRank + 1,
            ],
            'expenses_per_ton' => [
                'farmer'      => $row['expenses_per_ton'],
                'association' => $totals['expenses_per_ton'] ?? null,
                'pct_vs'      => $this->pctChange($totals['expenses_per_ton'] ?? null, $row['expenses_per_ton']),
            ],
        ];
    }

    /**
     * @param  Collection<int, HarvestDigestRow>  $reports
     * @return array<int, array<string, mixed>>
     */
    private function focusReports(Collection $reports): array
    {
        return $reports
            ->reverse()
            ->take(self::FOCUS_REPORTS)
            ->map(function (HarvestDigestRow $report) {
                $area  = (float) $report->land_area;
                $yield = (float) $report->actual_yield_metric_tons;

                return [
                    'harvest_date'  => $this->dateOf($report->harvest_date),
                    'crop'          => $report->crop_type,
                    'season'        => $report->season,
                    'area_ha'       => round($area, 2),
                    'yield_tons'    => round($yield, 2),
                    'yield_per_ha'  => $area > 0 ? round($yield / $area, 3) : null,
                    'expenses_php'  => round((float) $report->actual_total_expenses, 2),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, FarmerCrop>  $plantings
     * @return array<int, array<string, mixed>>
     */
    private function focusPlantings(Collection $plantings): array
    {
        return $plantings
            ->map(function (FarmerCrop $crop) {
                $note = $crop->variety_key
                    ? ($this->crops->varietyByKey($crop->crop?->name, $crop->variety_key)['note'] ?? null)
                    : null;

                return [
                    'crop'              => $crop->crop?->name,
                    'variety'           => $crop->variety ?: null,
                    'variety_note'      => $note,
                    'planting_date'     => $crop->planting_date?->format('M d, Y'),
                    'season'            => $crop->season,
                    'growth_stage'      => $crop->growth_stage,
                    'growth_stage_label' => $crop->growth_stage_label,
                    'best_season'       => $this->crops->infoFor($crop->crop?->name)['best_season'] ?? null,
                    'land_area_ha'      => $crop->land_area !== null ? round((float) $crop->land_area, 2) : null,
                    'actual_yield_tons' => $crop->actual_yield !== null ? round((float) $crop->actual_yield, 2) : null,
                    'harvest_date'      => $crop->actual_harvest_date?->format('M d, Y'),
                    'linked_report'     => $crop->harvest_report_id !== null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, ActivityLog>  $activity
     * @return array<int, array<string, mixed>>
     */
    private function focusActivity(Collection $activity): array
    {
        return $activity
            ->map(fn (ActivityLog $log) => [
                'date'        => $log->created_at->format('M d, Y'),
                'type'        => $log->type,
                'description' => $log->description,
            ])
            ->values()
            ->all();
    }

    /**
     * Facts about this farmer, written by PHP so the model can only choose
     * between readings the records support — never invent one of its own.
     *
     * Every line is a comparison or a count. The model is told to label each
     * it repeats as "worth verifying", because none of them is a cause.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $against
     * @param  Collection<int, FarmerCrop>  $plantings
     * @param  Collection<int, ActivityLog>  $activity
     * @param  array<string, mixed>  $context
     * @return array<int, string>
     */
    private function candidateReadings(array $row, array $against, Collection $plantings, Collection $activity, array $context): array
    {
        $readings = [];

        $readings[] = sprintf(
            'Yield per hectare **%s MT/ha** against the association\'s **%s MT/ha** — **%s**, ranked **%d of %d** farmers.',
            $row['yield_per_ha'] !== null ? number_format((float) $row['yield_per_ha'], 3) : '—',
            $against['yield_per_ha']['association'] !== null ? number_format((float) $against['yield_per_ha']['association'], 3) : '—',
            $this->pctLabel($against['yield_per_ha']['pct_vs']),
            $against['yield_per_ha']['rank_of'] ?? 0,
            $against['yield_per_ha']['farmers_total']
        );

        $readings[] = sprintf(
            'Harvested **%s ha** over **%d** reports — **%s ha** per report against the association average of **%s ha** (**%s**).',
            number_format((float) $row['area_ha'], 2),
            $row['reports'],
            $against['area_per_report_ha']['farmer'] !== null ? number_format((float) $against['area_per_report_ha']['farmer'], 2) : '—',
            $against['area_per_report_ha']['association'] !== null ? number_format((float) $against['area_per_report_ha']['association'], 2) : '—',
            $this->pctLabel($against['area_per_report_ha']['pct_vs'])
        );

        $readings[] = sprintf(
            '**%d** harvest reports filed against an association average of **%s** per farmer (**%s**, ranked **%d of %d** by report count).',
            $row['reports'],
            $against['reports']['association_avg'] ?? 0,
            $this->pctLabel($against['reports']['pct_vs']),
            $against['reports']['rank_of'] ?? 0,
            count($context['farmers'] ?? [])
        );

        // Season split — is the shortfall concentrated in one season?
        foreach ($row['seasons'] as $season => $split) {
            $association = $context['by_season'][$season] ?? null;

            $readings[] = sprintf(
                '%s: **%d** reports at **%s MT/ha**, against the association\'s **%s** at **%s MT/ha**.',
                ucfirst($season) . ' season',
                $split['reports'],
                $split['yield_per_ha'] !== null ? number_format((float) $split['yield_per_ha'], 3) : '—',
                $association['label'] ?? $season,
                ($association['yield_per_ha'] ?? null) !== null ? number_format((float) $association['yield_per_ha'], 3) : '—'
            );
        }

        // Crop split — is one crop dragging the average down?
        foreach ($row['crops'] as $crop => $split) {
            $association = collect($context['by_crop'] ?? [])->firstWhere('crop', $crop);

            $readings[] = sprintf(
                '%s: **%d** reports at **%s MT/ha**, against the association\'s **%s MT/ha** for this crop.',
                $crop,
                $split['reports'],
                $split['yield_per_ha'] !== null ? number_format((float) $split['yield_per_ha'], 3) : '—',
                ($association['yield_per_ha'] ?? null) !== null ? number_format((float) $association['yield_per_ha'], 3) : '—'
            );
        }

        foreach ($this->plantingReadings($plantings) as $reading) {
            $readings[] = $reading;
        }

        foreach ($this->activityReadings($plantings, $activity, $row) as $reading) {
            $readings[] = $reading;
        }

        return $readings;
    }

    /**
     * What the crop batches say: how often he plants, whether anything is
     * still growing or failed, and whether a batch went in against the crop's
     * own documented season.
     *
     * @param  Collection<int, FarmerCrop>  $plantings
     * @return array<int, string>
     */
    private function plantingReadings(Collection $plantings): array
    {
        if ($plantings->isEmpty()) {
            return ['No crop batches are on record for this farmer, so planting frequency, growth stage and variety cannot be assessed from this data.'];
        }

        $readings = [sprintf(
            '**%d** crop batches on record: %s.',
            $plantings->count(),
            $plantings->countBy('growth_stage')
                ->map(fn (int $count, string $stage) => '**' . $count . '** ' . ($stage !== '' ? $stage : 'unstaged'))
                ->values()
                ->implode(', ')
        )];

        $failed = $plantings->where('growth_stage', 'failed')->count();
        if ($failed > 0) {
            $readings[] = sprintf('**%d** of those batches are recorded as **failed**, so they produced no harvest.', $failed);
        }

        $growing = $plantings
            ->reject(fn (FarmerCrop $crop) => in_array($crop->growth_stage, ['harvested', 'failed'], true))
            ->count();
        if ($growing > 0) {
            $readings[] = sprintf(
                '**%d** batches are still growing and have not reached harvest, so they contribute nothing to the yield recorded so far.',
                $growing
            );
        }

        $mismatched = $plantings->filter(function (FarmerCrop $crop) {
            $best = $this->crops->infoFor($crop->crop?->name)['best_season'] ?? null;

            if ($best === null || $best === '' || in_array($best, ['Wet & Dry', 'Year-round'], true) === true) {
                return false;
            }

            $suitsWet = mb_strtolower($best) === 'wet';

            return $suitsWet
                ? $crop->season !== 'wet'
                : $crop->season !== 'dry';
        });

        if ($mismatched->isNotEmpty()) {
            $readings[] = sprintf(
                '**%d** batch%s planted in a season the crop directory does **not** list as its best season: %s. Worth checking what was planted when.',
                $mismatched->count(),
                $mismatched->count() === 1 ? '' : 'es',
                $mismatched
                    ->take(4)
                    ->map(fn (FarmerCrop $crop) => sprintf(
                        '**%s** in the **%s** season (directory best season: **%s**)',
                        $crop->crop?->name ?? 'Unknown crop',
                        $crop->season,
                        $this->crops->infoFor($crop->crop?->name)['best_season'] ?? '—'
                    ))
                    ->implode('; ')
            );
        }

        $varietyCounts = $plantings
            ->filter(fn (FarmerCrop $crop) => trim((string) $crop->variety) !== '')
            ->groupBy(fn (FarmerCrop $crop) => $crop->variety);

        if ($varietyCounts->isEmpty()) {
            $readings[] = 'No variety is recorded on any of these batches, so variety cannot be considered as a factor.';
        } else {
            foreach ($varietyCounts->take(3) as $variety => $group) {
                $note = $group->first()->variety_key
                    ? ($this->crops->varietyByKey($group->first()->crop?->name, $group->first()->variety_key)['note'] ?? null)
                    : null;

                $readings[] = sprintf(
                    'Variety **%s** on **%d** batch%s%s.',
                    $variety,
                    $group->count(),
                    $group->count() === 1 ? '' : 'es',
                    $note !== null ? ' — crop library note: **' . $note . '**' : ''
                );
            }
        }

        return $readings;
    }

    /**
     * What the activity log says about cadence — how often planting and
     * harvesting actually happened, and whether anything is missing.
     *
     * @param  Collection<int, FarmerCrop>  $plantings
     * @param  Collection<int, ActivityLog>  $activity
     * @param  array<string, mixed>  $row
     * @return array<int, string>
     */
    private function activityReadings(Collection $plantings, Collection $activity, array $row): array
    {
        if ($activity->isEmpty()) {
            return ['No planting, growth-stage, land or harvest activity is logged for this farmer, so planting cadence cannot be assessed from this data.'];
        }

        $readings = [sprintf(
            '**%d** planting, growth-stage, land or harvest entries in the activity log, newest **%s**, oldest **%s**.',
            $activity->count(),
            $activity->first()->created_at->format('M d, Y'),
            $activity->last()->created_at->format('M d, Y')
        )];

        $planted = $activity
            ->where('type', ActivityLog::TYPE_CROP_PLANTED)
            ->sortBy('created_at')
            ->values();

        if ($planted->isNotEmpty()) {
            $first = $planted->first()->created_at;
            $last  = $planted->last()->created_at;
            $years = max(1, round($first->diffInDays($last) / 365, 1));

            $readings[] = sprintf(
                '**%d** `crop.planted` entries between **%s** and **%s** — roughly **%s** planting events a year.',
                $planted->count(),
                $first->format('M d, Y'),
                $last->format('M d, Y'),
                round($planted->count() / $years, 1)
            );

            $gaps = $planted
                ->slice(1)
                ->map(fn (ActivityLog $log, int $index) => (int) $planted[$index]->created_at->diffInDays($log->created_at));

            if ($gaps->isNotEmpty()) {
                $readings[] = sprintf(
                    'Longest gap between two recorded plantings: **%d days**.',
                    (int) $gaps->max()
                );
            }
        }

        $harvestLogs = $activity->where('type', ActivityLog::TYPE_HARVEST_CREATED)->count();

        if ($harvestLogs !== $row['reports']) {
            $readings[] = sprintf(
                'The activity log holds **%d** `harvest.created` entries while the harvest report table holds **%d** reports for this farmer — worth reconciling.',
                $harvestLogs,
                $row['reports']
            );
        }

        $linked = $plantings->whereNotNull('harvest_report_id')->count();
        if ($plantings->isNotEmpty() && $linked < $plantings->count()) {
            $readings[] = sprintf(
                'Only **%d** of **%d** crop batches are linked to a harvest report, so some plantings never reached a recorded harvest.',
                $linked,
                $plantings->count()
            );
        }

        return $readings;
    }

    /**
     * Offline answer for a question about one farmer: the comparison, then
     * the readings, each marked as something to verify rather than a cause.
     *
     * @param  array<string, mixed>  $focus
     */
    private function focusFallback(array $focus): string
    {
        $against = $focus['vs_association'] ?? [];
        $summary = $focus['summary'] ?? [];

        $lines = [sprintf(
            '**%s** — **%d** reports, **%s ha**, **%s MT** total, **%s MT/ha**, against the association\'s **%s MT/ha** (**%s**).',
            $focus['farmer'],
            $summary['reports'] ?? 0,
            number_format((float) ($summary['area_ha'] ?? 0), 2),
            number_format((float) ($summary['yield_tons'] ?? 0), 2),
            isset($summary['yield_per_ha']) === true && $summary['yield_per_ha'] !== null
                ? number_format((float) $summary['yield_per_ha'], 3)
                : '—',
            ($against['yield_per_ha']['association'] ?? null) !== null
                ? number_format((float) $against['yield_per_ha']['association'], 3)
                : '—',
            $this->pctLabel($against['yield_per_ha']['pct_vs'] ?? null)
        )];

        $lines[] = '';
        $lines[] = 'Worth verifying from the records:';

        foreach (($focus['candidate_readings'] ?? []) as $reading) {
            $lines[] = '- ' . $reading;
        }

        $lines[] = '';
        $lines[] = 'The model is offline, so these are the recorded facts rather than a reading of them. Nothing above is a stated cause — each one needs checking against the field before it explains anything.';

        return implode("\n", $lines);
    }

    // ────────────────────────────────────────────────────────────────
    //  Model round-trip
    // ────────────────────────────────────────────────────────────────

    /**
     * Pull the answer out of a completion.
     *
     * The model is asked for {"reply": "…"} and usually obeys. When it wraps
     * that in prose or code fences the envelope is still found. When it drops
     * the envelope entirely and answers in plain sentences, those sentences
     * are kept — a real, on-topic answer beats the generic report — and only
     * an empty or envelope-shaped-but-empty response falls through to null so
     * the caller can use fallback().
     */
    private function decode(string $raw, string $field = 'insight'): ?string
    {
        $raw = trim($raw);

        if ($raw === '') {
            return null;
        }

        $raw = preg_replace('/```(?:json|markdown)?/i', '', $raw);
        $raw = trim((string) $raw);

        $envelope = null;

        if (preg_match('/\{.*\}/s', $raw, $match) === 1) {
            $decoded = json_decode($match[0], true);

            if (is_array($decoded) === true) {
                $envelope = $decoded;
            }
        }

        if ($envelope !== null) {
            $text = $envelope[$field] ?? null;

            // The model named the key something else — take its single answer
            // rather than throwing away a good reply over a label.
            if (is_string($text) === false || trim($text) === '') {
                foreach ($envelope as $key => $value) {
                    if (is_string($value) === true && trim($value) !== '' && in_array($key, ['error', 'errors', 'refusal'], true) === false) {
                        $text = $value;
                        break;
                    }
                }
            }

            if (is_string($text) === false || trim($text) === '') {
                return null;
            }
        } else {
            // Plain prose: no envelope to decode, so the whole reply is the
            // answer — unless it is only a stray brace fragment.
            $text = $raw;
        }

        // Belt and braces: the prompt forbids these, but a stray one would
        // render as literal junk on an admin page.
        $text = preg_replace('/\[[ \t\x{00A0}]*SUGGEST:[^\]]*\]/iu', '', $text);

        return trim((string) $text);
    }

    // ────────────────────────────────────────────────────────────────
    //  Deterministic fallback
    // ────────────────────────────────────────────────────────────────

    /**
     * Same five headings, written straight from context(). Shown when the
     * model is offline or returned nothing usable — still 100% real data.
     *
     * @param  array<string, mixed>  $context
     */
    public function fallback(array $context): string
    {
        $coverage = $context['coverage'] ?? [];

        if ((int) ($coverage['reports'] ?? 0) === 0) {
            return "### Performance Snapshot\n\n"
                . "- No harvest reports have been recorded yet, so there is nothing to analyse.";
        }

        $totals  = $context['totals'] ?? [];
        $changes = $context['recent_vs_previous'] ?? null;
        $lines   = [];

        // ── Performance Snapshot ──
        $lines[] = '### Performance Snapshot';
        $lines[] = sprintf(
            '- **%d** harvest reports from **%d** farmers covering **%s**, recorded **%s** to **%s**.',
            $coverage['reports'],
            $coverage['farmers'],
            implode(', ', $coverage['crops'] ?? ['—']) ?: '—',
            $coverage['first_harvest'] ?? '—',
            $coverage['last_harvest'] ?? '—'
        );
        $lines[] = '- **' . number_format((float) $totals['yield_tons'], 2) . ' MT** total yield from **'
            . number_format((float) $totals['area_ha'], 2) . ' ha** — **'
            . ($totals['yield_per_ha'] !== null ? number_format((float) $totals['yield_per_ha'], 3) . ' MT/ha**' : 'not calculable (no area recorded)')
            . '.';
        $lines[] = '- **₱' . number_format((float) $totals['expenses_php'], 0) . '** recorded expenses — **₱'
            . ($totals['expenses_per_ton'] !== null ? number_format((float) $totals['expenses_per_ton'], 0) : '—')
            . '** per tonne of yield.';

        // ── Recent vs. Past ──
        $lines[] = '';
        $lines[] = '### Recent vs. Past';

        if ($changes === null) {
            $lines[] = '- Only **one** harvest period is recorded, so there is nothing to compare against yet.';
        } elseif ($changes['yield_per_ha_change_pct'] === null) {
            $lines[] = sprintf(
                '- **%s** against **%s**, but yield per hectare is not comparable — one of them has no harvested area recorded.',
                $changes['recent_label'],
                $changes['previous_label']
            );
        } else {
            $lines[] = sprintf(
                '- **%s** against **%s**: **%s** vs **%s** MT/ha (**%s%s**).',
                $changes['recent_label'],
                $changes['previous_label'],
                $changes['recent_yield_per_ha'] !== null ? number_format((float) $changes['recent_yield_per_ha'], 3) : '—',
                $changes['previous_yield_per_ha'] !== null ? number_format((float) $changes['previous_yield_per_ha'], 3) : '—',
                $changes['yield_per_ha_change_pct'] >= 0 ? '+' : '',
                $changes['yield_per_ha_change_pct'] . '%'
            );
            $lines[] = sprintf(
                '- Period volume: **%d** reports against **%d** reports, total yield **%s**.',
                $changes['recent_reports'],
                $changes['previous_reports'],
                $changes['yield_tons_change_pct'] === null
                    ? 'unchanged in percentage terms (previous period recorded zero yield)'
                    : sprintf('%s%s', $changes['yield_tons_change_pct'] >= 0 ? '+' : '', $changes['yield_tons_change_pct'] . '%')
            );
        }

        // ── What The Data Suggests ──
        $lines[] = '';
        $lines[] = '### What The Data Suggests';

        foreach ($this->seasonContrasts($context) as $contrast) {
            $lines[] = $contrast;
        }

        foreach (array_slice($context['by_crop'] ?? [], 0, 3) as $crop) {
            if ($crop['yield_per_ha_change_pct'] === null) {
                continue;
            }
            $lines[] = sprintf(
                '- **%s**: **%s** MT/ha in **%s**, against **%s** MT/ha previously (**%s%s**). Worth verifying: what changed for this crop between those two periods.',
                $crop['crop'],
                $crop['recent_yield_per_ha'] !== null ? number_format((float) $crop['recent_yield_per_ha'], 3) : '—',
                $crop['recent_label'] ?? 'the recent period',
                $crop['previous_yield_per_ha'] !== null ? number_format((float) $crop['previous_yield_per_ha'], 3) : '—',
                $crop['yield_per_ha_change_pct'] >= 0 ? '+' : '',
                $crop['yield_per_ha_change_pct'] . '%'
            );
        }

        foreach ($this->weatherLines($context) as $line) {
            $lines[] = $line;
        }

        // ── Farmers To Recognise ──
        $lines[] = '';
        $lines[] = '### Farmers To Recognise';

        $byReports = array_slice($context['top_farmers_by_reports'] ?? [], 0, 3);
        if ($byReports === []) {
            $lines[] = '- No farmer records to rank yet.';
        } else {
            foreach ($byReports as $rank => $farmer) {
                $lines[] = sprintf(
                    '- #%d **%s** — **%d** reports, **%s** MT total yield.',
                    $rank + 1,
                    $farmer['farmer'],
                    $farmer['reports'],
                    number_format((float) $farmer['yield_tons'], 2)
                );
            }
        }

        // ── Recommended Follow-Up ──
        $lines[] = '';
        $lines[] = '### Recommended Follow-Up';

        if (($context['coverage']['weather_events_logged'] ?? 0) === 0) {
            $lines[] = '- Log typhoons, floods and droughts under Settings → Weather Log — without dated events, no yield movement can be attributed with confidence.';
        } elseif (($context['coverage']['weather_events_overlapping'] ?? 0) === 0) {
            $lines[] = '- The logged weather events all fall outside your recorded harvest dates. Check their dates, or add the ones you are missing, so periods can be correlated.';
        } else {
            $lines[] = '- Confirm the logged weather events above against field records before treating any of them as the reason a period moved.';
        }

        if (empty($context['varieties']) === true) {
            $lines[] = '- Link crop batches to their harvest reports so variety notes (including flood-tolerant stock) become analysable.';
        } else {
            $lines[] = '- Review the linked variety notes above against the crops that moved most between periods.';
        }
        $lines[] = '- Ask the leading farmers above what they did differently, and record the answer against their next harvest.';

        return implode("\n", $lines);
    }

    /**
     * Weather bullets for the deterministic fallback — the same evidence the
     * prompt hands to the model, written out by PHP instead.
     *
     * Logged events are stated as logged facts with their dates. Cause is
     * never asserted; each line is explicitly framed as something to verify.
     *
     * @param  array<string, mixed>  $context
     * @return array<int, string>
     */
    private function weatherLines(array $context): array
    {
        $events = $context['weather_events'] ?? [];

        if ($events === []) {
            return ['- Worth verifying: no weather events are logged against your harvest dates, so no cause here can be confirmed from this data alone.'];
        }

        $overlapping = array_values(array_filter(
            $events,
            fn (array $event) => $event['overlapping_periods'] !== []
        ));

        if ($overlapping === []) {
            return [sprintf(
                '- **%d** weather event%s logged, but none of them fall inside a recorded harvest range, so they cannot yet be tied to a period.',
                count($events),
                count($events) === 1 ? '' : 's'
            )];
        }

        $lines = [];
        foreach (array_slice($overlapping, 0, 4) as $event) {
            $lines[] = sprintf(
                '- **%s** (%s, %s) was logged **%s** and falls inside **%s**%s. Worth verifying against field records before treating it as the reason that period moved.',
                $event['title'],
                $event['label'],
                $event['severity_label'],
                $event['dates'],
                implode(' and ', $event['overlapping_periods']),
                $event['notes'] !== null ? ' — ' . $event['notes'] : ''
            );
        }

        $beyond = count($overlapping) - min(4, count($overlapping));
        if ($beyond > 0) {
            $lines[] = sprintf('- And **%d** more logged event%s inside recorded harvest ranges.', $beyond, $beyond === 1 ? '' : 's');
        }

        return $lines;
    }

    /**
     * Wet-vs-dry contrast lines, computed once and reused by the fallback.
     *
     * @param  array<string, mixed>  $context
     * @return array<int, string>
     */
    private function seasonContrasts(array $context): array
    {
        $seasons = $context['by_season'] ?? [];

        if (count($seasons) < 2) {
            $only = array_values($seasons)[0] ?? null;

            return $only
                ? [sprintf('- Only **%s** harvests are recorded, so wet-vs-dry cannot be compared.', $only['label'])]
                : [];
        }

        $wet   = $seasons['wet'] ?? null;
        $dry   = $seasons['dry'] ?? null;

        if ($wet === null || $dry === null || $wet['yield_per_ha'] === null || $dry['yield_per_ha'] === null) {
            return ['- Not enough area recorded in both seasons to compare yield per hectare.'];
        }

        $gap = $this->pctChange((float) $dry['yield_per_ha'], (float) $wet['yield_per_ha']);

        return [sprintf(
            '- **Wet Season** (**%s** MT/ha over **%d** reports) vs **Dry Season** (**%s** MT/ha over **%d** reports) — **%s%s**. Worth verifying: season, crop mix, and variety notes behind each side of that gap.',
            number_format((float) $wet['yield_per_ha'], 3),
            $wet['reports'],
            number_format((float) $dry['yield_per_ha'], 3),
            $dry['reports'],
            $gap >= 0 ? '+' : '',
            $gap . '%'
        )];
    }

    // ────────────────────────────────────────────────────────────────
    //  Small helpers
    // ────────────────────────────────────────────────────────────────

    /**
     * Percentage change from $from to $to, rounded to one decimal. Null when
     * the baseline is missing or zero — 0 is not a meaningful denominator.
     */
    private function pctChange(mixed $from, mixed $to): ?float
    {
        if ($from === null || $to === null || (float) $from == 0.0) {
            return null;
        }

        return round(((float) $to - (float) $from) / (float) $from * 100, 1);
    }

    private function dateOf(mixed $date): ?string
    {
        if ($date === null) {
            return null;
        }

        return Carbon::parse($date)->format('M d, Y');
    }

    /**
     * "+12.4%" / "-38.2%" / "—" — a percentage change has no direction worth
     * showing when the baseline was missing or zero.
     */
    private function pctLabel(?float $pct): string
    {
        if ($pct === null) {
            return '—';
        }

        return ($pct >= 0 ? '+' : '') . $pct . '%';
    }

    /**
     * Harvest graph data for the past 12 months (year view).
     * Matches AuthController logic for admin dashboard.
     *
     * @return array<int, array{label: string, count: int, yield: float, expenses: float}>
     */
    private function harvestGraphYear(): array
    {
        $harvestDaily = $this->loadHarvestDaily();
        $harvestByMonth = $harvestDaily->groupBy(fn ($row, $key) => substr((string) $key, 0, 7));

        $monthRows = function (Carbon $month) use ($harvestByMonth) {
            return $harvestByMonth->get($month->format('Y-m'), collect());
        };

        return collect(range(11, 0))
            ->map(function ($i) use ($monthRows) {
                $m = now()->startOfMonth()->subMonths($i);
                $rows = $monthRows($m);

                return [
                    'label' => $m->format('M'),
                    'count' => (int) $rows->sum('total'),
                    'yield' => (float) $rows->sum('yield'),
                    'expenses' => (float) $rows->sum('expenses'),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Harvest graph data for current month (days 1 through today).
     *
     * @return array<int, array{label: string, count: int, yield: float, expenses: float}>
     */
    private function harvestGraphMonth(): array
    {
        $harvestDaily = $this->loadHarvestDaily();

        $dayRow = fn ($d) => $harvestDaily->get($d->toDateString());

        return collect(range(0, (int) now()->day - 1))
            ->map(function ($d) use ($dayRow) {
                $day = now()->startOfMonth()->addDays($d);
                $row = $dayRow($day);

                return [
                    'label' => (string) $day->day,
                    'count' => (int) ($row->total ?? 0),
                    'yield' => (float) ($row->yield ?? 0),
                    'expenses' => (float) ($row->expenses ?? 0),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Harvest graph data for past 7 days (week view).
     *
     * @return array<int, array{label: string, count: int, yield: float, expenses: float}>
     */
    private function harvestGraphWeek(): array
    {
        $harvestDaily = $this->loadHarvestDaily();

        $dayRow = fn ($d) => $harvestDaily->get($d->toDateString());

        return collect(range(6, 0))
            ->map(function ($i) use ($dayRow) {
                $day = now()->subDays($i);
                $row = $dayRow($day);

                return [
                    'label' => $day->format('D j'),
                    'count' => (int) ($row->total ?? 0),
                    'yield' => (float) ($row->yield ?? 0),
                    'expenses' => (float) ($row->expenses ?? 0),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Harvest graph data for last 30 days.
     *
     * @return array<int, array{label: string, count: int, yield: float, expenses: float}>
     */
    private function harvestGraphDays(): array
    {
        $harvestDaily = $this->loadHarvestDaily();

        $dayRow = fn ($d) => $harvestDaily->get($d->toDateString());

        return collect(range(29, 0))
            ->map(function ($i) use ($dayRow) {
                $day = now()->subDays($i);
                $row = $dayRow($day);

                return [
                    'label' => $day->format('M j'),
                    'count' => (int) ($row->total ?? 0),
                    'yield' => (float) ($row->yield ?? 0),
                    'expenses' => (float) ($row->expenses ?? 0),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Load daily aggregated harvest data keyed by date string (Y-m-d).
     *
     * @return \Illuminate\Support\Collection<string, object{total: int, yield: float, expenses: float}>
     */
    private function loadHarvestDaily(): Collection
    {
        return HarvestReport::selectRaw('
                harvest_date,
                count(*) as total,
                sum(actual_yield_metric_tons) as yield,
                sum(actual_total_expenses) as expenses
            ')
            ->groupBy('harvest_date')
            ->orderBy('harvest_date')
            ->get()
            ->keyBy('harvest_date');
    }
}
