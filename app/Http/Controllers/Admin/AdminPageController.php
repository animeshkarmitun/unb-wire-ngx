<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\DashboardService;
use App\Services\DocxImportService;
use App\Services\RbacService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminPageController extends Controller
{
    public function dashboard(DashboardService $dashboardService): View
    {
        return view('admin.dashboard', $dashboardService->getData(auth()->user()));
    }

    public function exportReport(DashboardService $dashboardService): StreamedResponse
    {
        return $dashboardService->exportReportCsv(auth()->user());
    }

    public function importSample(DocxImportService $docx): Response
    {
        return response($docx->generateSample(), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="UNB-wire-news-sample.docx"',
        ]);
    }

    public function news(string $language, RbacService $rbac): View
    {
        abort_unless(in_array($language, ['en', 'bn'], true), 404);

        // COS-63: Bangla News is gated by the stories_bn module, not 'stories'.
        abort_unless($rbac->can(auth()->user(), $rbac->storiesModuleFor($language), 'view'), 403);

        return view('admin.news', ['language' => $language]);
    }

    public function service(string $service, RbacService $rbac): View
    {
        abort_unless(in_array($service, ['en', 'bn'], true), 404);

        // COS-63: language-aware service page gate.
        abort_unless($rbac->can(auth()->user(), $rbac->storiesModuleFor($service), 'view'), 403);

        return view('admin.service', ['service' => $service]);
    }
}
