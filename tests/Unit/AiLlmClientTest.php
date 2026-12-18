<?php

namespace Tests\Unit;

use App\AI\AiLlmClient;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiLlmClientTest extends TestCase
{
    public function test_provider_failover_uses_each_providers_configured_model(): void
    {
        Config::set([
            'services.ai.provider' => 'groq',
            'services.groq.key' => 'groq-test-key',
            'services.groq.harvest_model' => 'groq-harvest-model',
            'services.openrouter.key' => 'openrouter-test-key',
            'services.openrouter.model' => 'openrouter-fallback-model',
        ]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), 'api.groq.com') === true) {
                return Http::response(['error' => 'unavailable'], 503);
            }

            return Http::response([
                'choices' => [['message' => ['content' => '{"text":"ok"}']]],
            ]);
        });

        $completion = app(AiLlmClient::class)->completeJson([
            ['role' => 'user', 'content' => 'Explain the report.'],
        ]);

        $this->assertSame('openrouter-fallback-model', $completion['model']);
        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'api.groq.com') === true
                && ($request->data()['model'] ?? null) === 'groq-harvest-model';
        });
        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'openrouter.ai') === true
                && ($request->data()['model'] ?? null) === 'openrouter-fallback-model';
        });
    }
}
