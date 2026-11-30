<?php

namespace App\Jobs;

use App\Models\Story;
use App\Repositories\IndexOutboxRepository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ProcessIndexOutbox implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct()
    {
        $this->onQueue('outbox');
    }

    public function handle(): void
    {
        $batch = (int) config('services.meilisearch.batch_size', 50);
        $outbox = app(IndexOutboxRepository::class);
        $rows = $outbox->getPendingBatch($batch);

        if ($rows->isNotEmpty()) {
            $outbox->markBatchProcessing($rows->pluck('id')->map(fn ($id) => (int) $id)->all());

            $stories = Story::whereIn('public_id', $rows->pluck('document_id'))->get()->keyBy('public_id');
            $host = config('services.meilisearch.host');
            $key = config('services.meilisearch.key');

            foreach ($rows as $row) {
                try {
                    if ($host && $key) {
                        $payload = $this->buildPayload($row, $stories->get($row->document_id));
                        if ($row->op === 'delete') {
                            Http::withHeaders(['Authorization' => "Bearer {$key}"])->delete("{$host}/indexes/{$row->index_name}/documents/{$row->document_id}")->throw();
                        } else {
                            $docs = $payload ? [$payload] : [['id' => $row->document_id, 'objectID' => $row->document_id]];
                            Http::withHeaders(['Authorization' => "Bearer {$key}"])->post("{$host}/indexes/{$row->index_name}/documents", $docs)->throw();
                        }
                    }
                    $outbox->markDone((int) $row->id);
                } catch (\Throwable $e) {
                    Log::error('index_outbox failed', ['id' => $row->id, 'error' => $e->getMessage()]);
                    $attempts = ((int) $row->attempts) + 1;
                    if ($attempts >= 3) {
                        $outbox->markFailed((int) $row->id);
                    } else {
                        $outbox->markPending((int) $row->id);
                    }
                }
            }
        }
        $outbox->purgeCompleted(7);
    }

    private function buildPayload(object $row, ?Story $story): ?array
    {
        if (! in_array($row->index_name, ['main', 'archive', 'staff']) || ! $story) {
            return null;
        }

        return [
            'id' => $story->public_id,
            'objectID' => $story->public_id,
            'headline' => $story->headline,
            'brief' => $story->brief,
            'body_text' => $story->body_text,
            'language' => $story->language,
            'search_tags' => (array) ($story->en_search_tags ?? []),
            'category_id' => $story->category_id,
            'published_at' => $story->published_at?->toIso8601String(),
            'is_breaking' => $story->is_breaking,
            'status' => $story->status,
        ];
    }

    public static function lagSeconds(): ?int
    {
        return self::lagFromOldestTimestamp(
            DB::table('index_outbox')->where('status', 'pending')->min('created_at')
        );
    }

    public static function lagFromOldestTimestamp(mixed $oldest): ?int
    {
        if (! $oldest) {
            return 0;
        }

        try {
            $oldestDt = Carbon::parse($oldest)->setTimezone('UTC');
        } catch (\Throwable $e) {
            Log::warning('ProcessIndexOutbox invalid outbox timestamp', ['created_at' => $oldest, 'error' => $e->getMessage()]);

            return null;
        }

        $delta = now('UTC')->getTimestamp() - $oldestDt->getTimestamp();

        return max(0, $delta);
    }
}
