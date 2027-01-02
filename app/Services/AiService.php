<?php

namespace App\Services;

use App\Models\AiGeneration;
use App\Models\Story;
use App\Services\Ai\AiProvider;
use App\Services\Ai\FactGuard;
use App\Services\Ai\OpenAiProvider;
use App\Services\Ai\StubAiProvider;
use App\Services\Ai\WireStyleLinter;
use Illuminate\Support\Facades\DB;

class AiService
{
    private AiProvider $provider;

    public function __construct(?AiProvider $provider = null)
    {
        $this->provider = $provider ?? $this->resolveProvider();
    }

    public function call(string $kind, array $payload, int $userId, ?int $storyId = null): array
    {
        $settings = DB::table('settings')->where('key', 'ai.desk')->first();
        $cfg = $settings ? (is_string($settings->value) ? json_decode($settings->value, true) : $settings->value) : [];

        if (! empty($cfg['killed'])) {
            return ['error' => 'AI kill switch is ON'];
        }

        $deskKey = ($payload['language'] ?? 'en') === 'bn' ? 'preeditBn' : 'preeditEn';
        if (isset($cfg[$deskKey]) && ! $cfg[$deskKey]) {
            return ['error' => 'AI disabled for this desk'];
        }

        $cap = (int) ($cfg['monthlyCap'] ?? 500000);
        $monthStart = now()->startOfMonth()->toDateString();
        $used = (int) DB::table('ai_token_usage_daily')->where('date', '>=', $monthStart)->sum('tokens');
        if ($used >= $cap) {
            return ['error' => 'Monthly AI token budget exceeded'];
        }

        $payload['stylePrompt'] = $cfg['stylePrompt'] ?? null;

        $result = $this->provider->call($kind, $payload);

        if ($result->isError()) {
            return ['error' => $result->error];
        }

        $newFacts = app(FactGuard::class)->extract(
            (string) ($payload['text'] ?? ''),
            trim(($result->headline ?? '').' '.($result->brief ?? '').' '.strip_tags((string) ($result->body ?? ''))),
        );

        AiGeneration::create([
            'story_id' => $storyId,
            'user_id' => $userId,
            'kind' => $kind,
            'prompt_version' => 'v1',
            'model' => $result->model,
            'input_hash' => hash('sha256', json_encode($payload)),
            'pack' => $result->toPack(),
            'new_facts' => $newFacts ?: null,
            'tokens_in' => $result->tokensIn,
            'tokens_out' => $result->tokensOut,
            'cost_micros' => $result->costMicros,
            'applied' => null,
            'created_at' => now(),
        ]);

        $totalTokens = $result->tokensIn + $result->tokensOut;
        DB::table('ai_token_usage_daily')->upsert([
            'date' => now()->toDateString(),
            'scope' => 'desk:en',
            'kind' => $kind,
            'tokens' => $totalTokens,
            'cost_micros' => $result->costMicros,
        ], ['date', 'scope', 'kind'], [
            'tokens' => DB::raw('ai_token_usage_daily.tokens + '.((int) $totalTokens)),
            'cost_micros' => DB::raw('ai_token_usage_daily.cost_micros + '.((int) $result->costMicros)),
        ]);

        $pack = $result->toPack();
        $pack['style_lint'] = app(WireStyleLinter::class)->lint(
            $pack['headline'] ?? null,
            $pack['body'] ?? null,
            ($payload['language'] ?? 'en') === 'bn',
        );
        $pack['new_facts'] = $newFacts;

        return $pack;
    }

    /**
     * @return array<int, string>
     */
    public function suggestionsForStory(int $storyId): array
    {
        $row = AiGeneration::where('story_id', $storyId)->where('kind', 'en_tags')->latest('id')->first();
        $pack = $row?->pack ?? null;
        $pack = is_string($pack) ? json_decode($pack, true) : $pack;
        $tags = is_array($pack) ? ($pack['tags'] ?? []) : [];

        return is_array($tags)
            ? array_values(array_filter($tags, fn ($t) => is_string($t) && $t !== ''))
            : [];
    }

    public function monthlyUsageSummary(int $monthlyCap): array
    {
        $monthStart = now()->startOfMonth()->toDateString();
        $rollups = DB::table('ai_token_usage_daily')
            ->where('date', '>=', $monthStart)
            ->get();

        $tokensEn = (int) $rollups->where('scope', 'desk:en')->sum('tokens');
        $tokensBn = (int) $rollups->where('scope', 'desk:bn')->sum('tokens');
        $tokensPhotos = (int) $rollups->where('scope', 'photos')->sum('tokens');
        $totalTokens = $tokensEn + $tokensBn + $tokensPhotos;

        $callsEn = (int) DB::table('ai_generations')
            ->join('stories', 'stories.id', '=', 'ai_generations.story_id')
            ->where('ai_generations.created_at', '>=', $monthStart)
            ->where('stories.language', 'en')
            ->count();
        $callsBn = (int) DB::table('ai_generations')
            ->join('stories', 'stories.id', '=', 'ai_generations.story_id')
            ->where('ai_generations.created_at', '>=', $monthStart)
            ->where('stories.language', 'bn')
            ->count();
        $callsPhotos = 0;

        $costEst = round($totalTokens / 1000 * 13.4);
        $usagePercent = $monthlyCap > 0 ? min(100, (int) round(($totalTokens / $monthlyCap) * 100)) : 0;

        return [
            'totalTokens' => $totalTokens,
            'tokensEn' => $tokensEn,
            'tokensBn' => $tokensBn,
            'tokensPhotos' => $tokensPhotos,
            'callsEn' => $callsEn,
            'callsBn' => $callsBn,
            'callsPhotos' => $callsPhotos,
            'costEst' => $costEst,
            'usagePercent' => $usagePercent,
        ];
    }

    public function recordAppliedEvent(Story $story, string $field, ?int $actorId = null): void
    {
        $story->events()->create([
            'actor_id' => $actorId ?? auth()->id(),
            'action' => 'ai_applied',
            'from_status' => $story->status,
            'to_status' => $story->status,
            'payload' => ['fields' => [$field]],
        ]);
    }

    private function resolveProvider(): AiProvider
    {
        $driver = config('services.openai.driver', 'stub');

        if ($driver === 'openai' && config('services.openai.api_key')) {
            return new OpenAiProvider;
        }

        return new StubAiProvider;
    }
}
