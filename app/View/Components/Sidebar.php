<?php

namespace App\View\Components;

use App\Repositories\StoryRepository;
use App\Services\RbacService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\View\Component;
use Illuminate\View\View;

class Sidebar extends Component
{
    public bool $showPipeline;

    public string $pipelineLang;

    public int $inReviewCount;

    private RbacService $rbac;

    private ?Authenticatable $user;

    public function __construct(RbacService $rbac, StoryRepository $stories, ?int $inReviewCount = null)
    {
        $this->rbac = $rbac;
        $this->user = auth()->user();
        $this->showPipeline = $this->can('stories') || $this->can('stories_bn');
        $this->pipelineLang = $this->can('stories') ? 'en' : 'bn';
        $this->inReviewCount = $this->showPipeline
            ? ($inReviewCount ?? $stories->countByStatus('in_review'))
            : 0;
    }

    /**
     * COS-65: sidebar mirrors server-side RBAC — a link only shows when the
     * role can actually open the page.
     */
    public function can(string $module): bool
    {
        return $this->user !== null && $this->rbac->can($this->user, $module, 'view');
    }

    public function render(): View
    {
        return view('components.sidebar');
    }
}
