<?php

namespace App\Events;

use App\Models\Story;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class StoryPublished implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $publicId;

    public string $headline;

    public ?string $summary;

    public ?string $categoryName;

    public bool $isBreaking;

    public string $language;

    public string $publishedAtIso;

    public function __construct(public Story $story)
    {
        $story->loadMissing('category');
        $this->publicId = (string) $story->public_id;
        $this->headline = (string) $story->headline;
        $this->summary = $story->brief;
        $this->categoryName = $story->category?->name_en ?? $story->category?->slug;
        $this->isBreaking = (bool) $story->is_breaking;
        $this->language = (string) $story->language;
        $this->publishedAtIso = ($story->published_at ?? now())->toIso8601String();
    }

    public function broadcastOn(): array
    {
        return [new Channel('wire.'.$this->language)];
    }

    public function broadcastWith(): array
    {
        return [
            'public_id' => $this->publicId,
            'headline' => $this->headline,
            'summary' => $this->summary,
            'category' => $this->categoryName,
            'is_breaking' => $this->isBreaking,
            'published_at' => $this->publishedAtIso,
        ];
    }
}
