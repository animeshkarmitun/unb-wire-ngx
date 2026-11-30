<?php

namespace App\Services;

use App\Events\StoryPublished;
use App\Jobs\FanoutStory;
use App\Jobs\GenerateEnTags;
use App\Models\Story;
use App\Models\StoryNote;
use App\Models\User;
use App\Repositories\AuditLogRepository;
use App\Support\FeedCache;
use App\Support\IndexOutbox;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class StoryService
{
    private const TRANSITIONS = [
        'draft' => ['in_review', 'killed'],
        'in_review' => ['changes_requested', 'approved', 'killed'],
        'changes_requested' => ['draft', 'in_review', 'killed'],
        'approved' => ['published', 'killed'],
        'published' => ['killed', 'archived'],
        'killed' => [],
        'archived' => [],
    ];

    public function __construct(
        private RevisionService $revisions,
        private AuditLogRepository $audit,
        private NotificationService $notifications,
    ) {}

    public function createDraft(array $data, User $actor): Story
    {
        if (isset($data['body_html'])) {
            $data['body_html'] = HtmlSanitizer::clean($data['body_html']);
        }
        $data = array_merge($data, [
            'status' => 'draft',
            'owner_id' => $actor->id,
            'created_by' => $actor->id,
            'version' => 1,
            'body_text' => HtmlSanitizer::text($data['body_html'] ?? ''),
        ]);
        $data['body_fingerprint'] = DuplicateDetectionService::fingerprint($data['body_text']);

        $story = DB::transaction(function () use ($data, $actor) {
            $story = Story::create($data);
            $this->revisions->snapshot($story, $actor);
            $story->events()->create([
                'actor_id' => $actor->id,
                'action' => 'created',
                'from_status' => null,
                'to_status' => 'draft',
            ]);

            return $story;
        });

        if (($data['language'] ?? 'en') === 'bn') {
            GenerateEnTags::dispatch($story->id, $actor->id);
        }

        IndexOutbox::enqueue('staff', $story->public_id);

        return $story;
    }

    public function updateDraft(Story $story, array $data, int $expectedVersion, User $actor): Story
    {
        if ((int) $story->version !== $expectedVersion) {
            throw new ConflictHttpException('Version conflict — stale save');
        }
        if (isset($data['body_html'])) {
            $data['body_html'] = HtmlSanitizer::clean($data['body_html']);
            $data['body_text'] = HtmlSanitizer::text($data['body_html']);
            $data['body_fingerprint'] = DuplicateDetectionService::fingerprint($data['body_text']);
            if (! empty($story->ai_touched['body']) && $data['body_html'] !== $story->body_html) {
                $ai = $story->ai_touched;
                unset($ai['body']);
                $data['ai_touched'] = empty($ai) ? null : $ai;
            }
        }

        $story = DB::transaction(function () use ($story, $data, $actor) {
            // COS-77: a save on a published story is a correction — mark it so
            // clients can tell the text changed after they may have used it.
            if ($story->status === 'published') {
                $data['corrected_at'] = now();
            }
            $story->update(array_merge($data, ['version' => $story->version + 1]));
            $this->revisions->snapshot($story->refresh(), $actor);

            return $story;
        });

        if ($story->status === 'published') {
            IndexOutbox::enqueue('main', $story->public_id);
            dispatch(new FanoutStory($story->id))->afterResponse();
            FeedCache::bump();
        }

        IndexOutbox::enqueue('staff', $story->public_id);

        return $story;
    }

    public function acquireLock(Story $story, User $actor): void
    {
        $story->update(['locked_by' => $actor->id, 'locked_at' => now()]);
    }

    public function takeOver(Story $story, User $actor, ?int $expectedVersion = null): void
    {
        if ($expectedVersion !== null && (int) $story->version !== $expectedVersion) {
            throw new ConflictHttpException('Version conflict — story has been modified');
        }

        $prev = $story->lockedBy ?? $story->owner;
        $prevName = $prev ? $prev->name : ($story->locked_by ? "user #{$story->locked_by}" : 'previous owner');
        DB::transaction(function () use ($story, $actor, $prevName) {
            $story->update([
                'locked_by' => $actor->id,
                'locked_at' => now(),
                'owner_id' => $actor->id,
            ]);
            $story->notes()->create([
                'user_id' => $actor->id,
                'kind' => 'system',
                'is_internal' => true,
                'body' => "Taken over by {$actor->name} from {$prevName} — shift handover",
            ]);
            $story->events()->create([
                'actor_id' => $actor->id,
                'action' => 'handover',
                'from_status' => $story->status,
                'to_status' => $story->status,
                'payload' => ['from_user' => $prevName, 'to_user' => $actor->name],
            ]);
            $this->audit->log('handover', 'Story', $story->id, ['from' => $prevName, 'to' => $actor->name]);
        });

        if ($prev && $prev->id !== $actor->id) {
            $this->notifications->notifyHandover($story->id, $story->headline, $actor->id, $prev);
        }
    }

    public function addNote(Story $story, string $body, User $actor, ?string $kind = null): StoryNote
    {
        return app(NoteService::class)->add($story, $actor, $body, $kind);
    }

    public function publishThroughWorkflow(
        Story $story,
        User $actor,
        ?Carbon $customPublishedAt = null,
        string $gate = 'manual',
    ): Story {
        return DB::transaction(function () use ($story, $actor, $customPublishedAt, $gate) {
            if ($story->status === 'changes_requested' || $story->status === 'draft') {
                $story = $this->transition($story, 'in_review', $actor, $gate);
            }
            if ($story->status === 'in_review') {
                $story = $this->transition($story, 'approved', $actor, $gate);
            }
            if ($story->status === 'approved') {
                $story = $this->transition($story, 'published', $actor, $gate, $customPublishedAt);
            }

            return $story;
        });
    }

    public function transition(
        Story $story,
        string $to,
        User $actor,
        string $gate = 'manual',
        ?Carbon $customPublishedAt = null
    ): Story {
        $from = $story->status;
        $allowed = self::TRANSITIONS[$from] ?? [];
        if (! in_array($to, $allowed, true)) {
            throw new UnprocessableEntityHttpException("Invalid transition {$from} → {$to}");
        }
        $aiGate = null;
        if ($to === 'published') {
            if ($customPublishedAt !== null && $customPublishedAt->isFuture()) {
                throw new UnprocessableEntityHttpException('Backdate publication timestamp cannot be in the future. Use embargo for future scheduling.');
            }
            if (! empty($story->ai_touched) && ! $story->is_breaking) {
                $cfg = DB::table('settings')->where('key', 'ai.desk')->value('value');
                $cfg = is_string($cfg) ? json_decode($cfg, true) : $cfg;
                $allowAuto = ! empty($cfg['autoPublish']) && in_array($story->loadMissing('category')->category?->name_en, (array) ($cfg['autoCats'] ?? []), true);
                if (! $allowAuto) {
                    throw new UnprocessableEntityHttpException('AI-touched fields require review before publish');
                }
                $gate = 'auto';
                $aiGate = 'skipped_auto_allowlist';
            } elseif (! empty($story->ai_touched)) {
                $aiGate = 'skipped_breaking';
            }
            if ($story->embargo_until && $story->embargo_until->isFuture()) {
                throw new UnprocessableEntityHttpException('Embargo still active');
            }
        }

        $updated = DB::transaction(function () use ($story, $from, $to, $actor, $gate, $aiGate, $customPublishedAt) {
            $extra = [];
            $isBackdated = false;
            if ($to === 'published') {
                if ($customPublishedAt !== null) {
                    $extra['published_at'] = $customPublishedAt;
                    $isBackdated = true;
                } elseif (! $story->published_at) {
                    $extra['published_at'] = now();
                }
            }
            $story->update(array_merge(['status' => $to, 'version' => $story->version + 1], $extra));
            $this->revisions->snapshot($story, $actor);
            $action = match ($to) {
                'published' => $gate === 'auto' ? 'auto_published' : 'published',
                'killed' => 'killed',
                'archived' => 'archived',
                default => $to === 'in_review' ? 'sent_to_review' : $to,
            };

            $eventPayload = null;
            if ($to === 'published') {
                $eventPayload = array_filter(['gate' => $gate, 'ai_gate' => $aiGate]);
                if ($isBackdated) {
                    $eventPayload['is_backdated'] = true;
                    $eventPayload['backdated_to'] = $customPublishedAt->toIso8601String();
                    $eventPayload['published_at_wallclock'] = now()->toIso8601String();
                }
            }

            $story->events()->create([
                'actor_id' => $actor->id,
                'action' => $action,
                'from_status' => $from,
                'to_status' => $to,
                'payload' => $eventPayload,
            ]);

            $auditPayload = ['from' => $from, 'to' => $to];
            if ($isBackdated) {
                $auditPayload['is_backdated'] = true;
                $auditPayload['backdated_to'] = $customPublishedAt->toIso8601String();
            }

            $this->audit->log(
                $action,
                'Story',
                $story->id,
                $auditPayload,
            );
            if ($to === 'published') {
                event(new StoryPublished($story));

                DB::table('index_outbox')->insert([
                    'index_name' => 'main',
                    'op' => 'upsert',
                    'document_id' => $story->public_id,
                    'status' => 'pending',
                    'attempts' => 0,
                    'created_at' => now(),
                ]);
                if ($gate === 'scheduler' || app()->runningInConsole()) {
                    dispatch(new FanoutStory($story->id));
                } else {
                    dispatch(new FanoutStory($story->id))->afterResponse();
                }
            }
            if ($to === 'killed') {
                DB::table('index_outbox')->insert([
                    'index_name' => 'main',
                    'op' => 'delete',
                    'document_id' => $story->public_id,
                    'status' => 'pending',
                    'attempts' => 0,
                    'created_at' => now(),
                ]);
                if ($gate === 'scheduler' || app()->runningInConsole()) {
                    dispatch(new FanoutStory($story->id));
                } else {
                    dispatch(new FanoutStory($story->id))->afterResponse();
                }
            }
            if ($to === 'archived') {
                DB::table('index_outbox')->insert([
                    [
                        'index_name' => 'main',
                        'op' => 'delete',
                        'document_id' => $story->public_id,
                        'status' => 'pending',
                        'attempts' => 0,
                        'created_at' => now(),
                    ],
                    [
                        'index_name' => 'archive',
                        'op' => 'upsert',
                        'document_id' => $story->public_id,
                        'status' => 'pending',
                        'attempts' => 0,
                        'created_at' => now(),
                    ],
                ]);
            }

            // Editorial notifications — centralized so every caller triggers them
            match ($to) {
                'in_review' => $this->notifications->notifyReviewRequested($story->id, $story->headline, $actor->id),
                'approved', 'changes_requested', 'published', 'killed' => $this->notifications->notifyStatusChange($story->id, $to, $actor->id, $story->headline),
                default => null,
            };

            return $story->refresh();
        });

        if (in_array($to, ['published', 'killed', 'archived'], true)) {
            FeedCache::bump();
        }

        IndexOutbox::enqueue('staff', $story->public_id);

        return $updated;
    }
}
