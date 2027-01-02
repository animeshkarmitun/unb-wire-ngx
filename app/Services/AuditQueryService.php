<?php

namespace App\Services;

use App\Repositories\AuditLogRepository;
use App\Repositories\StoryRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class AuditQueryService
{
    public function __construct(
        private AuditLogRepository $repo,
        private ?StoryRepository $stories = null,
    ) {}

    public function forEntity(string $entityType, int|string $entityId, int $perPage = 25): LengthAwarePaginator
    {
        return $this->repo->forEntity($entityType, $entityId, $perPage);
    }

    public function search(
        ?int $actorId = null,
        ?string $action = null,
        ?string $entityType = null,
        ?int $entityId = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        int $perPage = 25,
    ): LengthAwarePaginator {
        return $this->repo->search($actorId, $action, $entityType, $entityId, $dateFrom, $dateTo, $perPage);
    }

    /**
     * Resolve actor names and story public IDs for the current audit page.
     *
     * @return array{actorNames: array<int|string, string>, storyPublicIds: array<int|string, string>}
     */
    public function resolvePageContext(LengthAwarePaginator $results): array
    {
        $collection = $results->getCollection();
        $actorIds = $collection->pluck('actor_id')->filter()->unique();
        $storyIds = $collection->where('entity_type', 'Story')->pluck('entity_id')->filter()->unique();

        return [
            'actorNames' => $this->repo->actorNamesByIds($actorIds),
            'storyPublicIds' => ($this->stories ?? app(StoryRepository::class))->publicIdsByIds($storyIds),
        ];
    }
}
