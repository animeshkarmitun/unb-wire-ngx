<?php

namespace App\View\Components;

use App\Repositories\StoryRepository;
use App\Services\RbacService;
use Illuminate\View\Component;
use Illuminate\View\View;

class AdminLayout extends Component
{
    public int $inReviewCount = 0;

    public function __construct(RbacService $rbac, StoryRepository $stories)
    {
        $user = auth()->user();
        if ($user && ($rbac->can($user, 'stories', 'view') || $rbac->can($user, 'stories_bn', 'view'))) {
            $this->inReviewCount = $stories->countByStatus('in_review');
        }
    }

    /**
     * Get the view / contents that represents the component.
     */
    public function render(): View
    {
        return view('layouts.admin');
    }
}
