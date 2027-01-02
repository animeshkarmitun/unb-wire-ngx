<?php

namespace App\Livewire\Admin\Concerns;

use App\Repositories\CategoryRepository;
use App\Repositories\StoryRepository;
use App\Services\AiService;
use App\Services\HtmlSanitizer;
use App\Services\RbacService;

trait HandlesWizardAi
{
    public function closeAiDrawer(): void
    {
        $this->aiPack = null;
    }

    public function callAi(string $kind, ?AiService $svc = null): void
    {
        $svc = $svc ?? app(AiService::class);
        $this->aiLoading = true;
        $pack = $svc->call($kind, [
            'headline' => $this->headline,
            'brief' => $this->brief,
            'text' => $this->aiRawText ?: (HtmlSanitizer::text($this->bodyHtml) ?: $this->brief),
            'category' => $this->categoryId,
        ], auth()->id(), $this->storyId);
        $this->aiLoading = false;

        if (isset($pack['error'])) {
            $this->dispatch('toast', message: $pack['error']);

            return;
        }

        $this->aiPack = $pack;
        $this->dispatch('ai-pack-ready', pack: $pack, kind: $kind);
        $this->dispatch('toast', message: 'AI suggestion ready');
    }

    public function applyAi(string $field): void
    {
        if (! $this->aiPack) {
            return;
        }

        if ($field === 'headline' && isset($this->aiPack['headline'])) {
            $this->headline = $this->aiPack['headline'];
            $this->aiTouched['headline'] = true;
        }
        if ($field === 'brief' && isset($this->aiPack['brief'])) {
            $this->brief = $this->aiPack['brief'];
            $this->aiTouched['brief'] = true;
        }
        if ($field === 'body' && isset($this->aiPack['body'])) {
            $this->bodyHtml = HtmlSanitizer::clean($this->aiPack['body']);
            $this->aiTouched['body'] = true;
            $this->dispatch('quill-set-content', html: $this->bodyHtml);
        }
        if ($field === 'category' && isset($this->aiPack['category']['name'])) {
            $cat = app(CategoryRepository::class)->findByNameLike((string) $this->aiPack['category']['name']);
            if ($cat) {
                $this->categoryId = (string) $cat->id;
                $this->aiTouched['category'] = true;
            }
        }
        if ($field === 'tags' && ! empty($this->aiPack['tags'])) {
            foreach ($this->aiPack['tags'] as $t) {
                $this->addTag($t);
            }
            $this->aiTouched['tags'] = true;
        }

        $this->dispatch('toast', message: 'Applied AI '.$field);
        $this->dispatch('story-updated');
        $this->autosave();

        if ($this->storyId) {
            $story = app(StoryRepository::class)->findOrFail($this->storyId);
            app(AiService::class)->recordAppliedEvent($story, $field, auth()->id());
        }
    }

    public function confirmEnTags(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), $this->storiesModule(), 'edit');
        if (! $this->storyId || $this->enTagSuggestions === []) {
            return;
        }
        app(StoryRepository::class)->findOrFail($this->storyId)->update(['en_search_tags' => $this->enTagSuggestions]);
        $this->dispatch('toast', message: 'Search tags confirmed — used for search indexing only');
    }
}
