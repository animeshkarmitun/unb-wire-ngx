<?php

namespace App\Console\Scheduling;

use App\Jobs\ProcessIndexOutbox;
use App\Models\Story;
use App\Models\User;
use App\Services\StoryService;
use Illuminate\Support\Facades\Log;

class SweepArchivedStories
{
    public function handle(?StoryService $stories = null): array
    {
        $stories ??= app(StoryService::class);
        $fallbackActor = null;
        $archived = [];

        Story::query()
            ->with(['owner', 'category'])
            ->where('status', 'published')
            ->where('published_at', '<', now()->subMonths(12))
            ->chunkById(100, function ($batch) use ($stories, &$fallbackActor, &$archived) {
                foreach ($batch as $s) {
                    $actor = $s->owner
                        ?? ($s->created_by ? User::find($s->created_by) : null)
                        ?? ($fallbackActor ??= User::where('status', 'active')->orderByDesc('is_superadmin')->first());

                    if (! $actor) {
                        Log::warning('SweepArchivedStories skipped story without valid actor', ['story_id' => $s->public_id]);

                        continue;
                    }

                    $stories->transition($s, 'archived', $actor, 'scheduler');
                    $archived[] = $s->public_id;
                }
            });

        if ($archived !== []) {
            ProcessIndexOutbox::dispatch();
        }

        return $archived;
    }
}
