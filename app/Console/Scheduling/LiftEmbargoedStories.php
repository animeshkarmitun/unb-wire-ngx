<?php

namespace App\Console\Scheduling;

use App\Jobs\ProcessIndexOutbox;
use App\Models\Story;
use App\Models\User;
use App\Services\StoryService;
use Illuminate\Support\Facades\Log;

class LiftEmbargoedStories
{
    public function handle(?StoryService $stories = null): array
    {
        $stories ??= app(StoryService::class);
        $fallbackActor = null;
        $lifted = [];

        Story::query()
            ->with(['owner', 'category'])
            ->where('embargo_until', '<=', now())
            ->where('status', 'approved')
            ->cursor()
            ->each(function (Story $s) use ($stories, &$fallbackActor, &$lifted) {
                $actor = $s->owner
                    ?? ($s->created_by ? User::find($s->created_by) : null)
                    ?? ($fallbackActor ??= User::where('status', 'active')->orderByDesc('is_superadmin')->first());

                if (! $actor) {
                    Log::warning('LiftEmbargoedStories skipped story without valid actor', ['story_id' => $s->public_id]);

                    return;
                }

                $stories->transition($s, 'published', $actor, 'scheduler');
                $lifted[] = $s->public_id;
            });

        if ($lifted !== []) {
            ProcessIndexOutbox::dispatch();
        }

        return $lifted;
    }
}
