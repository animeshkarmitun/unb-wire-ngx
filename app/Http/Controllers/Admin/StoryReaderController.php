<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Repositories\StoryRepository;
use App\Services\RbacService;
use Illuminate\Contracts\View\View;

class StoryReaderController extends Controller
{
    public function show(string $publicId, RbacService $rbac, StoryRepository $stories): View
    {
        $story = $stories->findByPublicIdOrFail($publicId);

        // COS-63: gate by the story's language module.
        abort_unless($rbac->can(auth()->user(), $rbac->storiesModuleFor($story->language), 'view'), 403);

        return view('admin.story', ['publicId' => $publicId, 'story' => $story]);
    }
}
