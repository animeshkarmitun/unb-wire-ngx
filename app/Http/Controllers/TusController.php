<?php

namespace App\Http\Controllers;

use App\Http\Requests\TusCreateRequest;
use App\Models\User;
use App\Services\Media\UploadSessionService;
use App\Services\RbacService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TusController extends Controller
{
    public function __construct(
        private UploadSessionService $sessions,
        private RbacService $rbac,
    ) {}

    public function create(TusCreateRequest $request): Response
    {
        $id = $this->sessions->createSession(
            $request->user(),
            (string) $request->input('kind', 'photo'),
            (string) $request->input('filename', 'upload.bin'),
            (int) ($request->header('Upload-Length') ?? $request->input('upload_length')),
        );

        return response('', 201)
            ->header('Location', url("/api/uploads/{$id}"))
            ->header('Tus-Resumable', '1.0.0');
    }

    public function head(Request $request, string $id): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            abort(403);
        }
        $this->rbac->assertCan($user, 'media', 'create');

        $session = $this->sessions->findOwnedSession($id, $user);

        return response('', 200)
            ->header('Upload-Offset', (string) $session->offset_bytes)
            ->header('Upload-Length', (string) $session->size_bytes)
            ->header('Tus-Resumable', '1.0.0');
    }

    public function patch(Request $request, string $id): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            abort(403);
        }
        $this->rbac->assertCan($user, 'media', 'create');

        $offset = (int) $request->header('Upload-Offset', 0);
        if ($offset < 0) {
            return response('Invalid Upload-Offset', 400)->header('Tus-Resumable', '1.0.0');
        }

        $result = $this->sessions->appendChunk($id, $user, $offset, (string) $request->getContent());
        if ($result['status'] !== 204) {
            return response((string) ($result['message'] ?? 'Error'), $result['status'])
                ->header('Tus-Resumable', '1.0.0');
        }

        return response('', 204)
            ->header('Upload-Offset', (string) $result['offset'])
            ->header('Tus-Resumable', '1.0.0');
    }
}
