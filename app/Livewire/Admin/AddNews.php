<?php

namespace App\Livewire\Admin;

use App\Repositories\CategoryRepository;
use App\Repositories\MediaRepository;
use App\Repositories\PackageRepository;
use App\Repositories\StoryRepository;
use App\Services\AiService;
use App\Services\DocxImportService;
use App\Services\HtmlSanitizer;
use App\Services\Media\MediaUploadService;
use App\Services\NoteService;
use App\Services\RbacService;
use App\Services\RevisionService;
use App\Services\StoryService;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AddNews extends Component
{
    use WithFileUploads;

    public bool $showServerHistory = false;

    public int $restoreTarget = 0;

    // Stepper state (1: Write, 2: Media, 3: Organize & access, 4: Review & publish)
    public int $step = 1;

    public ?int $storyId = null;

    public int $version = 1;

    public string $status = 'draft';

    public string $language = 'en';

    // Step 1: Write fields
    public string $headline = '';

    public string $subHead = '';

    public string $datelineCity = 'Dhaka';

    public string $datelineAt = '';

    public string $brief = '';

    public string $bodyHtml = '';

    public string $priority = 'routine';

    public bool $isBreaking = false;

    public string $embargoUntil = '';

    public string $author = 'UNB Desk';

    public string $aiRawText = '';

    // Backdate publishing
    public bool $isBackdated = false;

    public ?string $backdatedAt = null;

    // COS-76: editor "Needs work" send-back
    public bool $showNeedsWorkForm = false;

    public string $needsWorkComment = '';

    // Step 2: Media fields
    public ?int $featuredMediaId = null;

    public string $featuredCaption = '';

    public array $attachedMedia = []; // Array of ['id' => int, 'cap' => string, 'role' => string, 'rights' => string, 'type' => string, 'grad' => string, 'src' => ?string]

    public array $selectedMediaIds = [];

    public $mediaUpload; // Livewire temporary upload

    public $archiveUpload; // Upload tile inside the archive modal

    public string $uploadMode = 'attach';

    // COS-6: story accompanying images convert to WebP by default unless
    // the uploader explicitly opts to keep the original image format.
    public bool $keepOriginalFormat = false;

    // Step 3: Organize & Access fields
    public string $categoryId = '';

    public string $subCategoryId = '';

    public array $tags = []; // Array of tag names e.g. ['bangladesh', 'dhaka']

    public array $newsTypes = []; // e.g. ['has_video', 'top_news', 'trending', 'editors_pick', 'slider', 'special']

    public string $access = 'standard'; // 'standard' | 'exclusive'

    public array $exclusiveTiers = ['Premium', 'Standard'];

    public array $exclusiveClients = [];

    // Step 4 & Workflow fields
    public array $aiTouched = [];

    public array $dupMatches = [];

    public array $enTagSuggestions = [];

    public bool $dupBlocked = false;

    public string $dupOverrideReason = '';

    public ?array $aiPack = null;

    public bool $aiLoading = false;

    public string $noteBody = '';

    public ?string $successState = null; // 'published' | 'sent' | null

    public ?int $ownerId = null;

    public string $ownerName = '';

    public string $ownerRole = '';

    public bool $previewCollapsed = true; // prototype contract: live preview starts collapsed

    // Document import (.docx -> mapping preview -> wizard fields)
    public bool $docOpen = false;

    public string $docError = '';

    public $docUpload;

    public ?array $docImport = null;

    public array $docAssignment = [];

    public function togglePreview(): void
    {
        $this->previewCollapsed = ! $this->previewCollapsed;
    }

    public function mount(?int $id = null, ?string $language = null): void
    {
        $user = auth()->user();
        if ($language === 'bn' || $language === 'en') {
            $this->language = $language;
        }
        $rbac = app(RbacService::class);
        $rbac->assertCan($user, $rbac->storiesModuleFor($this->language), 'create');

        $this->ownerId = $user?->id;
        $this->ownerName = $user?->name ?? 'Desk User';
        $this->ownerRole = $user?->role?->name ?? 'Staff';
        $this->datelineAt = now()->setTimezone('Asia/Dhaka')->format('Y-m-d\TH:i');

        $repo = app(StoryRepository::class);
        if ($id) {
            $s = $repo->findWithAllRelations($id);
            if (! $s) {
                return;
            }

            $this->storyId = $s->id;
            $this->version = (int) $s->version;
            $this->status = $s->status;
            $this->language = $s->language;
            $rbac->assertCan($user, $rbac->storiesModuleFor($this->language), 'edit');

            $this->headline = $s->headline;
            $this->subHead = $s->sub_head ?? '';
            $this->datelineCity = $s->dateline_city ?? 'Dhaka';
            $this->datelineAt = $s->dateline_at ? $s->dateline_at->setTimezone('Asia/Dhaka')->format('Y-m-d\TH:i') : $this->datelineAt;
            $this->brief = $s->brief;
            $this->bodyHtml = $s->body_html;
            $this->priority = $s->priority;
            $this->isBreaking = $s->is_breaking;
            $this->embargoUntil = $s->embargo_until ? $s->embargo_until->setTimezone('Asia/Dhaka')->format('Y-m-d\TH:i') : '';
            if ($s->published_at) {
                $this->backdatedAt = $s->published_at->setTimezone('Asia/Dhaka')->format('Y-m-d\TH:i');
            }
            $this->categoryId = (string) $s->category_id;
            $this->subCategoryId = (string) ($s->sub_category_id ?? '');
            $this->aiTouched = $s->ai_touched ?? [];
            $this->ownerId = $s->owner_id;
            $this->ownerName = $s->owner?->name ?? $this->ownerName;
            $this->ownerRole = $s->owner?->role?->name ?? $this->ownerRole;
            $this->tags = $s->tags->pluck('name')->toArray();

            foreach ($repo->getAttachedMedia($s->id) as $m) {
                $item = [
                    'id' => (int) $m->id,
                    'cap' => $m->caption_override ?: ($m->caption ?: $m->title),
                    'role' => $m->role,
                    'rights' => 'story',
                    'type' => $m->kind === 'video' ? 'video' : 'photo',
                    'grad' => 'g'.(($m->id % 8) + 1),
                    'src' => $m->staffUrl(),
                ];
                if ($m->role === 'featured') {
                    $this->featuredMediaId = (int) $m->id;
                    $this->featuredCaption = $item['cap'];
                }
                $this->attachedMedia[] = $item;
                $this->selectedMediaIds[] = (int) $m->id;
            }
        } else {
            $lastUsed = $repo->lastCategoryIdForOwner((int) $user->id);
            if ($lastUsed && app(CategoryRepository::class)->findById($lastUsed)) {
                $this->categoryId = (string) $lastUsed;
            }
        }
    }

    public function next(): void
    {
        $this->validateStep();
        if ($this->step < 4) {
            $this->step++;
        }
        $this->autosave();
    }

    public function prev(): void
    {
        if ($this->step > 1) {
            $this->step--;
        }
    }

    public function go(int $stepNumber): void
    {
        if ($stepNumber >= 1 && $stepNumber <= 4) {
            $this->step = $stepNumber;
            $this->autosave();
        }
    }

    private function validateStep(): void
    {
        if ($this->step === 1) {
            $this->validate([
                'headline' => 'required|max:300',
                'brief' => 'required|max:280',
            ], [
                'headline.required' => 'Headline is required to proceed.',
                'brief.required' => 'Brief / Intro is required.',
            ]);
        }

        if ($this->step === 3 && empty($this->categoryId)) {
            $firstCat = app(CategoryRepository::class)->findFirstRoot();
            if ($firstCat) {
                $this->categoryId = (string) $firstCat->id;
            }
        }
    }

    public function setLanguage(string $lang): void
    {
        if (in_array($lang, ['en', 'bn'], true)) {
            $this->language = $lang;
            $this->dispatch('language-changed', language: $lang);
            $this->autosave();
        }
    }

    public function updatedHeadline(): void
    {
        unset($this->aiTouched['headline']);
        $this->dispatch('story-updated');
    }

    public function updatedBrief(): void
    {
        unset($this->aiTouched['brief']);
        $this->dispatch('story-updated');
    }

    public function updatedBodyHtml(): void
    {
        unset($this->aiTouched['body']);
        $this->dispatch('story-updated');
    }

    public function updatedCategoryId(): void
    {
        $this->subCategoryId = '';
        unset($this->aiTouched['category']);
        $this->resetErrorBag('categoryId');
        $this->dispatch('story-updated');
    }

    public function updatedPriority(string $val): void
    {
        $this->isBreaking = ($val === 'flash');
        $this->dispatch('story-updated');
    }

    public function updatedMediaUpload(): void
    {
        if (! $this->mediaUpload) {
            return;
        }
        $this->uploadMedia($this->uploadMode ?? 'attach');
    }

    public function syncBody(string $html): void
    {
        $this->bodyHtml = HtmlSanitizer::clean($html);
        $this->pruneInlineBodyAttachments();
        unset($this->aiTouched['body']);
        $this->dispatch('story-updated');
    }

    /** Auto-prune role-`body` attachments whose embed is no longer in the text. */
    private function pruneInlineBodyAttachments(): void
    {
        if (preg_match_all('/<img\b[^>]*\bdata-media-id="(\d+)"[^>]*>/i', $this->bodyHtml, $mm)) {
            $bodyIds = collect($mm[1])->map(fn ($v) => (int) $v);
        } else {
            $bodyIds = collect();
        }
        $this->attachedMedia = array_values(array_filter($this->attachedMedia, function ($m) use ($bodyIds) {
            return ($m['role'] ?? '') !== 'body' || $bodyIds->contains((int) $m['id']);
        }));
    }

    public function openDocImport(): void
    {
        $this->docOpen = true;
    }

    public function closeDocImport(): void
    {
        $this->docOpen = false;
        $this->docError = '';
        $this->docUpload = null;
        $this->docImport = null;
        $this->docAssignment = [];
        $this->resetErrorBag('docUpload');
    }

    public function updatedDocUpload(): void
    {
        if (! $this->docUpload) {
            return;
        }
        $this->docError = '';
        try {
            $this->validate([
                'docUpload' => 'required|file|mimes:docx|max:10240',
            ], [
                'docUpload.mimes' => 'Only Word (.docx) documents are supported.',
                'docUpload.max' => 'Document is larger than the 10 MB limit.',
            ]);
        } catch (ValidationException $e) {
            $this->docUpload = null;
            $this->docError = collect($e->errors())->flatten()->implode(' ') ?: 'Upload failed.';
            $this->resetErrorBag('docUpload');

            return;
        }

        try {
            $this->docImport = app(DocxImportService::class)->extract($this->docUpload->getRealPath());
        } catch (\RuntimeException $e) {
            $this->docUpload = null;
            $this->docImport = null;
            $this->docAssignment = [];
            $this->docError = match ($e->getMessage()) {
                'empty' => 'This document has no readable text.',
                'too_long' => 'Document is too long (max '.DocxImportService::MAX_PARAGRAPHS.' paragraphs) — split it before importing.',
                default => 'Not a valid Word (.docx) file — re-save it from Word and try again.',
            };

            return;
        }

        $this->docImport['file_name'] = $this->docUpload->getClientOriginalName();
        $this->docAssignment = $this->docImport['assignment'];
        $this->docUpload = null;
    }

    public function applyDocImport(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), $this->storiesModule(), 'edit');
        if (! $this->docImport) {
            return;
        }

        try {
            $payload = app(DocxImportService::class)->mapAssignmentToStoryPayload(
                $this->docImport,
                $this->docAssignment,
                $this->brief
            );
        } catch (\RuntimeException) {
            $this->docError = 'Assign a headline block first.';

            return;
        }

        $this->headline = $payload['headline'];
        $this->subHead = $payload['sub_head'];
        if ($payload['author'] !== null) {
            $this->author = $payload['author'];
        }
        if ($payload['dateline_city'] !== null) {
            $this->datelineCity = $payload['dateline_city'];
        }
        $this->bodyHtml = $payload['body_html'];
        $this->brief = $payload['brief'];

        foreach (['headline', 'brief', 'body'] as $key) {
            unset($this->aiTouched[$key]);
        }

        $this->closeDocImport();
        $this->dispatch('quill-set-content', html: $this->bodyHtml);
        $this->dispatch('toast', message: 'Document imported into story');
        $this->dispatch('story-updated');
        $this->autosave();
    }

    public function addTag(string $tagName): void
    {
        $clean = strtolower(trim(ltrim($tagName, '#')));
        if ($clean && ! in_array($clean, $this->tags, true)) {
            $this->tags[] = $clean;
            $this->dispatch('story-updated');
            $this->autosave();
        }
    }

    public function removeTag(string $tagName): void
    {
        $this->tags = array_values(array_diff($this->tags, [$tagName]));
        $this->dispatch('story-updated');
        $this->autosave();
    }

    public function setFeatured(int $assetId, string $caption = '', ?string $src = null): void
    {
        $this->featuredMediaId = $assetId;
        $this->featuredCaption = $caption;
        if (! in_array($assetId, $this->selectedMediaIds, true)) {
            $this->selectedMediaIds[] = $assetId;
        }

        $asset = null;
        if (! $src) {
            $asset = app(MediaRepository::class)->findById($assetId);
            $src = $asset?->staffUrl();
        }

        $found = false;
        foreach ($this->attachedMedia as &$item) {
            if ($item['id'] === $assetId) {
                $item['role'] = 'featured';
                if ($src) {
                    $item['src'] = $src;
                }
                if ($caption) {
                    $item['cap'] = $caption;
                }
                $found = true;
                break;
            }
        }
        unset($item);

        if (! $found) {
            $asset = $asset ?? app(MediaRepository::class)->findById($assetId);
            $this->attachedMedia[] = [
                'id' => $assetId,
                'cap' => $caption ?: ($asset?->caption ?: 'Featured #'.$assetId),
                'role' => 'featured',
                'rights' => 'story',
                'type' => ($asset?->kind === 'video') ? 'video' : 'photo',
                'grad' => 'g'.(($assetId % 8) + 1),
                'src' => $src,
            ];
        }

        $this->dispatch('toast', message: 'Featured image set');
        $this->dispatch('story-updated');
        $this->autosave();
    }

    public function toggleMedia(int $id, string $caption = '', string $kind = 'photo', ?string $src = null): void
    {
        if (in_array($id, $this->selectedMediaIds, true)) {
            $this->selectedMediaIds = array_values(array_diff($this->selectedMediaIds, [$id]));
            $this->attachedMedia = array_values(array_filter($this->attachedMedia, fn ($m) => $m['id'] !== $id));
            if ($this->featuredMediaId === $id) {
                $this->featuredMediaId = null;
                $this->featuredCaption = '';
            }
        } else {
            $this->selectedMediaIds[] = $id;
            if (! $src) {
                $asset = app(MediaRepository::class)->findById($id);
                $src = $asset?->staffUrl();
            }
            $this->attachedMedia[] = [
                'id' => $id,
                'cap' => $caption ?: 'Photo #'.$id,
                'role' => 'inline',
                'rights' => 'story',
                'type' => $kind === 'video' ? 'video' : 'photo',
                'grad' => 'g'.(($id % 8) + 1),
                'src' => $src,
            ];
        }
        $this->dispatch('story-updated');
        $this->autosave();
    }

    public function attachInline(int $id, string $caption = '', string $kind = 'photo', ?string $src = null): void
    {
        if (! app(MediaRepository::class)->findById($id)) {
            return;
        }
        if (in_array($id, $this->selectedMediaIds, true)) {
            foreach ($this->attachedMedia as &$item) {
                if ((int) $item['id'] === $id && $item['role'] !== 'featured') {
                    $item['role'] = 'body';
                }
            }
            unset($item);

            return;
        }
        $this->selectedMediaIds[] = $id;
        $this->attachedMedia[] = [
            'id' => $id,
            'cap' => $caption ?: 'Photo #'.$id,
            'role' => 'body',
            'rights' => 'story',
            'type' => $kind === 'video' ? 'video' : 'photo',
            'grad' => 'g'.(($id % 8) + 1),
            'src' => $src,
        ];
        $this->dispatch('story-updated');
    }

    public function clearMedia(): void
    {
        $this->selectedMediaIds = [];
        $this->attachedMedia = [];
        $this->featuredMediaId = null;
        $this->featuredCaption = '';
        $this->dispatch('story-updated');
        $this->autosave();
    }

    public function updateAttachedMedia(int $index, string $caption, string $rights = 'story'): void
    {
        if (! isset($this->attachedMedia[$index])) {
            return;
        }
        $this->attachedMedia[$index]['cap'] = $caption;
        $this->attachedMedia[$index]['rights'] = $rights;

        if ($this->attachedMedia[$index]['id'] === $this->featuredMediaId) {
            $this->featuredCaption = $caption;
        }

        $this->dispatch('story-updated');
        $this->autosave();
    }

    public function promoteToFeatured(int $index): void
    {
        if (! isset($this->attachedMedia[$index])) {
            return;
        }
        $item = $this->attachedMedia[$index];
        $this->featuredMediaId = $item['id'];
        $this->featuredCaption = $item['cap'];
        $this->dispatch('toast', message: 'Promoted to featured image');
        $this->dispatch('story-updated');
        $this->autosave();
    }

    public function uploadMedia(string $mode = 'featured'): void
    {
        $maxKb = (int) ($this->mediaUpload && str_starts_with($this->mediaUpload->getMimeType() ?? '', 'video/') ? 204800 : 51200);

        $this->validate([
            'mediaUpload' => 'required|file|mimes:jpg,jpeg,png,webp,mp4|max:'.$maxKb,
        ]);

        $file = $this->mediaUpload;
        $isVideo = str_starts_with($file->getMimeType(), 'video/');
        $asset = app(MediaUploadService::class)->storeWizardAsset($file, $this->keepOriginalFormat, auth()->id());

        if ($mode === 'featured') {
            $this->featuredMediaId = $asset->id;
            $this->featuredCaption = $asset->title;
            $this->dispatch('toast', message: 'Featured image uploaded');
        } else {
            $this->dispatch('toast', message: 'Media attached');
        }

        $this->selectedMediaIds[] = $asset->id;
        $this->attachedMedia[] = [
            'id' => $asset->id,
            'cap' => $asset->title,
            'role' => $mode === 'featured' ? 'featured' : 'inline',
            'rights' => 'story',
            'type' => $isVideo ? 'video' : 'photo',
            'grad' => 'g'.(($asset->id % 8) + 1),
            'src' => $asset->staffUrl(),
        ];

        $this->mediaUpload = null;
        $this->dispatch('story-updated');
        $this->dispatch('media-uploaded');
        $this->autosave();
    }

    public function updatedArchiveUpload(): void
    {
        if (! $this->archiveUpload) {
            return;
        }
        $isVideo = str_starts_with($this->archiveUpload->getMimeType() ?? '', 'video/');
        try {
            $this->validate([
                'archiveUpload' => 'required|file|mimes:'.($isVideo ? 'mp4' : 'jpg,jpeg,png,webp').'|max:'.($isVideo ? 204800 : 51200),
            ], [
                'archiveUpload.mimes' => $isVideo ? 'Only MP4 videos are supported.' : 'Only JPG, PNG or WEBP images are supported.',
            ]);
        } catch (ValidationException $e) {
            $this->archiveUpload = null;
            $this->resetErrorBag('archiveUpload');
            $this->dispatch('toast', message: collect($e->errors())->flatten()->first() ?: 'Upload failed.');

            return;
        }

        $asset = app(MediaUploadService::class)->storeWizardAsset($this->archiveUpload, $this->keepOriginalFormat, auth()->id());
        $this->archiveUpload = null;
        $this->dispatch('archive-uploaded',
            id: $asset->id,
            cap: $asset->title,
            kind: $isVideo ? 'video' : 'photo',
            src: $asset->staffUrl(),
        );
    }

    private function storiesModule(): string
    {
        return app(RbacService::class)->storiesModuleFor($this->language);
    }

    public function reorderMedia(array $order): void
    {
        $reordered = [];
        foreach ($order as $idx) {
            if (isset($this->attachedMedia[$idx])) {
                $reordered[] = $this->attachedMedia[$idx];
            }
        }
        if (count($reordered) === count($this->attachedMedia)) {
            $this->attachedMedia = $reordered;
            $this->autosave();
        }
    }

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

    public function autosave(?RbacService $rbac = null, ?StoryService $stories = null): void
    {
        $rbac = $rbac ?? app(RbacService::class);
        $stories = $stories ?? app(StoryService::class);

        $rbac->assertCan(auth()->user(), $this->storiesModule(), 'edit');

        $this->pruneInlineBodyAttachments();

        $res = $stories->saveWizardDraft($this->storyId, [
            'language' => $this->language,
            'headline' => $this->headline,
            'sub_head' => $this->subHead,
            'brief' => $this->brief,
            'body_html' => $this->bodyHtml,
            'category_id' => $this->categoryId,
            'sub_category_id' => $this->subCategoryId,
            'dateline_city' => $this->datelineCity,
            'dateline_at' => $this->datelineAt,
            'is_breaking' => $this->isBreaking,
            'priority' => $this->priority,
            'embargo_until' => $this->embargoUntil,
            'ai_touched' => $this->aiTouched,
            'featured_media_id' => $this->featuredMediaId,
            'featured_caption' => $this->featuredCaption,
            'attached_media' => $this->attachedMedia,
            'tags' => $this->tags,
        ], auth()->user());

        $this->bodyHtml = $res['clean_html'];
        $this->storyId = $res['story']->id;
        $this->status = $res['story']->status;
        $this->version = (int) $res['story']->version;
        $this->dupMatches = $res['dup_matches'];
        $this->enTagSuggestions = $res['en_tag_suggestions'];

        $this->dispatch('draft-autosaved', [
            'id' => $this->storyId,
            'time' => now()->format('g:i A'),
        ]);
    }

    public function takeOver(?StoryService $stories = null): void
    {
        $stories = $stories ?? app(StoryService::class);
        if ($this->storyId) {
            $s = app(StoryRepository::class)->findOrFail($this->storyId);
            $stories->takeOver($s, auth()->user());
            $this->ownerId = auth()->id();
            $this->ownerName = auth()->user()->name;
            $this->ownerRole = auth()->user()->role?->name ?? 'Staff';
            $this->dispatch('toast', message: 'You have taken ownership of this story');
        }
    }

    public function sendToReview(?RbacService $rbac = null, ?StoryService $svc = null): void
    {
        $rbac = $rbac ?? app(RbacService::class);
        $svc = $svc ?? app(StoryService::class);

        $rbac->assertCan(auth()->user(), $this->storiesModule(), 'edit');

        $this->validate([
            'headline' => 'required',
            'brief' => 'required',
            'categoryId' => 'required',
        ]);

        $this->autosave($rbac, $svc);
        $s = app(StoryRepository::class)->findOrFail($this->storyId);
        $svc->transition($s, 'in_review', auth()->user());
        $this->status = 'in_review';
        $this->successState = 'sent';
        $this->dispatch('toast', message: 'Sent for review to the desk editor');
    }

    public function toggleNeedsWorkForm(bool $open = true): void
    {
        $this->showNeedsWorkForm = $open;
        if (! $open) {
            $this->needsWorkComment = '';
        }
    }

    public function requestChanges(?RbacService $rbac = null, ?StoryService $svc = null): void
    {
        $rbac = $rbac ?? app(RbacService::class);
        $svc = $svc ?? app(StoryService::class);

        $rbac->assertCan(auth()->user(), $this->storiesModule(), 'edit');

        $this->validate([
            'needsWorkComment' => 'required|min:5',
        ], [
            'needsWorkComment.required' => 'Please write what needs to be fixed',
            'needsWorkComment.min' => 'Please describe the changes needed (at least 5 characters)',
        ]);

        $s = app(StoryRepository::class)->findOrFail($this->storyId);

        if ($s->status !== 'in_review' || (int) $s->owner_id === (int) auth()->id()) {
            $this->dispatch('toast', message: 'This story cannot be sent back right now');

            return;
        }

        $svc->transition($s, 'changes_requested', auth()->user());
        app(NoteService::class)->add($s, auth()->user(), $this->needsWorkComment);

        $this->status = 'changes_requested';
        $this->showNeedsWorkForm = false;
        $this->needsWorkComment = '';
        $this->successState = 'needs_work';
        $this->dispatch('toast', message: 'Story sent back to '.$this->ownerName.' with your comment');
    }

    public function publish(?RbacService $rbac = null, ?StoryService $svc = null): void
    {
        $rbac = $rbac ?? app(RbacService::class);
        $svc = $svc ?? app(StoryService::class);

        $rbac->assertCan(auth()->user(), $this->storiesModule(), 'publish');

        try {
            $this->validate([
                'headline' => 'required',
                'brief' => 'required',
                'categoryId' => 'required',
            ]);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $msgs) {
                $this->addError($field, $msgs[0] ?? 'This field is required');
            }
            $labels = ['headline' => 'Headline', 'brief' => 'Brief / intro', 'categoryId' => 'Category'];
            $missing = collect(array_keys($e->errors()))->map(fn ($f) => $labels[$f] ?? $f)->implode(', ');
            $this->dispatch('toast', message: 'Publish blocked — required fields missing: '.$missing.'. Switch to Step 1 / Step 3 to fill them.');

            return;
        }

        $customPublishedAt = null;
        if ($this->isBackdated) {
            if (empty($this->backdatedAt)) {
                $this->addError('backdatedAt', 'Please select a publication date and time');
                $this->dispatch('toast', message: 'Publish blocked — please select a backdate publication time');

                return;
            }
            try {
                $parsed = Carbon::parse($this->backdatedAt, 'Asia/Dhaka');
                if ($parsed->isFuture()) {
                    $this->addError('backdatedAt', 'Backdate publication time cannot be in the future. For future publication, use Embargo on Step 3.');
                    $this->dispatch('toast', message: 'Backdate cannot be in the future. For future scheduling, use Embargo.');

                    return;
                }
                $customPublishedAt = $parsed->utc();
            } catch (\Throwable) {
                $this->addError('backdatedAt', 'Invalid date/time format');

                return;
            }
        }

        $this->autosave($rbac, $svc);
        $s = app(StoryRepository::class)->findOrFail($this->storyId);

        try {
            $result = $svc->publishWithDuplicateGuard($s, auth()->user(), $customPublishedAt, $this->dupOverrideReason);
        } catch (HttpExceptionInterface $e) {
            $this->dispatch('toast', message: $e->getMessage());

            return;
        } catch (\Throwable $e) {
            Log::warning('AddNews::publish failed', ['story_id' => $this->storyId, 'error' => $e->getMessage()]);
            $this->dispatch('toast', message: 'Failed to publish story. Please try again.');

            return;
        }

        $this->dupMatches = $result['dupes'];
        if ($result['blocked']) {
            $this->dupBlocked = true;
            $this->dispatch('toast', message: 'Similar story detected — a valid override reason (5–500 chars) is required to publish');

            return;
        }

        $this->dupBlocked = false;
        $this->status = $result['story']->status;
        $this->version = (int) $result['story']->version;

        if ($this->status === 'published') {
            $this->successState = 'published';
            $this->dispatch('toast', message: 'Story successfully published to wire feed');
        }
    }

    public function quickPublish(?RbacService $rbac = null, ?StoryService $svc = null): void
    {
        $this->publish($rbac, $svc);
    }

    public function addNote(): void
    {
        $this->validate(['noteBody' => 'required|min:2|max:2000']);
        if (! $this->storyId) {
            $this->autosave();
        }

        $story = app(StoryRepository::class)->findOrFail($this->storyId);
        app(NoteService::class)->add($story, auth()->user(), $this->noteBody);

        $this->noteBody = '';
        $this->dispatch('toast', message: 'Note added to newsroom thread');
    }

    public function listVersions(): array
    {
        return $this->storyId
            ? app(StoryService::class)->listVersionHistory($this->storyId)
            : [];
    }

    public function restoreVersion(int $version): void
    {
        if (! $this->storyId) {
            return;
        }
        app(RbacService::class)->assertCan(auth()->user(), $this->storiesModule(), 'edit');
        $story = app(StoryRepository::class)->findOrFail($this->storyId);
        $restored = app(RevisionService::class)->restore($story, $version, auth()->user(), $story->version);
        $this->headline = $restored->headline;
        $this->subHead = $restored->sub_head ?? '';
        $this->brief = $restored->brief ?? '';
        $this->bodyHtml = $restored->body_html ?? '';
        $this->version = (int) $restored->version;
        $this->showServerHistory = false;
        $this->dispatch('quill-set-content', html: $this->bodyHtml);
        $this->dispatch('toast', message: "Restored to v{$version}");
    }

    public function render(): View
    {
        $catRepo = app(CategoryRepository::class);
        $cats = $catRepo->rootCategories();
        $subs = $this->categoryId ? $catRepo->subcategoriesOf((int) $this->categoryId) : collect();
        $media = app(MediaRepository::class)->libraryAssets(24);
        $notes = $this->storyId ? app(StoryRepository::class)->internalNotes($this->storyId) : collect();
        $distributionTiers = app(PackageRepository::class)->distributionPreviewTiers();
        $selectedCategoryName = null;
        if ($this->categoryId) {
            $selectedCategoryName = $cats->firstWhere('id', (int) $this->categoryId)?->name_en
                ?? $catRepo->findById((int) $this->categoryId)?->name_en;
        }

        return view('livewire.admin.add-news', compact('cats', 'subs', 'media', 'notes', 'distributionTiers', 'selectedCategoryName'));
    }
}
