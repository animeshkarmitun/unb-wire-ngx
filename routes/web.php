<?php

use App\Http\Controllers\Admin\AdminPageController;
use App\Http\Controllers\Admin\StoryReaderController;
use App\Http\Controllers\MediaFileController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome');

Route::get('/admin', [AdminPageController::class, 'dashboard'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::get('/admin/export-report', [AdminPageController::class, 'exportReport'])
    ->middleware(['auth', 'verified', 'rbac:clients,view'])
    ->name('admin.export-report');

Route::view('/admin/roles', 'admin.roles')
    ->middleware(['auth', 'verified', 'rbac:settings,view'])
    ->name('admin.roles');

Route::view('/admin/packages', 'admin.packages')
    ->middleware(['auth', 'verified', 'rbac:packages,view'])
    ->name('admin.packages');

Route::view('/admin/clients', 'admin.clients')
    ->middleware(['auth', 'verified', 'rbac:clients,view'])
    ->name('admin.clients');

Route::get('/admin/news/import-sample', [AdminPageController::class, 'importSample'])
    ->middleware(['auth', 'verified', 'rbac:stories,create'])
    ->name('admin.news.import-sample');

Route::get('/admin/news/{language}', [AdminPageController::class, 'news'])
    ->middleware(['auth', 'verified'])
    ->name('admin.news');

Route::view('/admin/photos', 'admin.photos')
    ->middleware(['auth', 'verified', 'rbac:media,view'])
    ->name('admin.photos');

Route::view('/admin/ai-settings', 'admin.ai-settings')
    ->middleware(['auth', 'verified', 'rbac:settings,view'])
    ->name('admin.ai-settings');

// COS-63: language-aware gate lives in AddNews::mount (stories vs stories_bn)
// because the wizard decides the module from the story/selected language.
Route::view('/admin/add-news', 'admin.add-news')
    ->middleware(['auth', 'verified'])
    ->name('admin.add-news');

Route::view('/admin/ap-photos', 'admin.ap-photos')
    ->middleware(['auth', 'verified', 'rbac:media,view'])
    ->name('admin.ap-photos');

Route::view('/admin/distribution', 'admin.distribution')
    ->middleware(['auth', 'verified', 'rbac:distribution,view'])
    ->name('admin.distribution');

Route::get('/admin/service/{service}', [AdminPageController::class, 'service'])
    ->middleware(['auth', 'verified'])
    ->name('admin.service');

Route::get('/admin/story/{publicId}', [StoryReaderController::class, 'show'])
    ->middleware(['auth', 'verified'])
    ->name('admin.story');

Route::view('/admin/preferences', 'admin.preferences')
    ->middleware(['auth', 'verified'])
    ->name('admin.preferences');

Route::view('/admin/delivery-settings', 'admin.delivery-settings')
    ->middleware(['auth', 'verified', 'rbac:distribution,view'])
    ->name('admin.delivery-settings');

Route::view('/admin/audit', 'admin.audit')
    ->middleware(['auth', 'verified', 'rbac:audit,view'])
    ->name('admin.audit');

Route::view('/admin/notifications', 'admin.notifications')
    ->middleware(['auth', 'verified'])
    ->name('admin.notifications');

Route::get('/admin/media/{asset}/file', [MediaFileController::class, 'staff'])
    ->middleware(['auth', 'verified', 'rbac:media,view'])->name('admin.media.file');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
});

require __DIR__.'/auth.php';
