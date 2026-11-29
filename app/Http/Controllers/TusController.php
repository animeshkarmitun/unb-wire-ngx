<?php

namespace App\Http\Controllers;

use App\Http\Requests\TusCreateRequest;
use App\Models\User;
use App\Services\Media\IntakeService;
use App\Services\RbacService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class TusController extends Controller
{
    public function create(TusCreateRequest $request)
    {
        $id = (string) Str::uuid();
        DB::table('upload_sessions')->insert([
            'id' => $id,
            'user_id' => $request->user()->id,
            'kind' => $request->input('kind', 'photo'),
            'filename' => $request->input('filename', 'upload.bin'),
            'size_bytes' => (int) ($request->header('Upload-Length') ?? $request->input('upload_length')),
            'offset_bytes' => 0,
            'status' => 'active',
            'meta' => json_encode(['filename' => $request->input('filename', 'upload')]),
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response('', 201)->header('Location', url("/api/uploads/{$id}"))->header('Tus-Resumable', '1.0.0');
    }

    public function head(Request $request, string $id)
    {
        $user = $request->user();
        if (! $user instanceof User) {
            abort(403);
        }
        app(RbacService::class)->assertCan($user, 'media', 'create');

        $s = DB::table('upload_sessions')->where('id', $id)->first();
        if (! $s) {
            abort(404);
        }
        if ((int) $s->user_id !== $user->id) {
            abort(403);
        }

        return response('', 200)->header('Upload-Offset', (string) $s->offset_bytes)->header('Upload-Length', (string) $s->size_bytes)->header('Tus-Resumable', '1.0.0');
    }

    public function patch(Request $request, string $id)
    {
        $user = $request->user();
        if (! $user instanceof User) {
            abort(403);
        }
        app(RbacService::class)->assertCan($user, 'media', 'create');

        $offset = (int) $request->header('Upload-Offset', 0);
        if ($offset < 0) {
            return response('Invalid Upload-Offset', 400)->header('Tus-Resumable', '1.0.0');
        }

        $chunk = $request->getContent();
        $chunkLen = strlen($chunk);

        $result = DB::transaction(function () use ($id, $user, $offset, $chunk, $chunkLen) {
            $s = DB::table('upload_sessions')->where('id', $id)->lockForUpdate()->first();
            if (! $s) {
                abort(404);
            }
            if ((int) $s->user_id !== $user->id) {
                abort(403);
            }
            if ($offset !== (int) $s->offset_bytes) {
                return response('Conflict', 409)->header('Tus-Resumable', '1.0.0');
            }
            if ($s->status === 'completed' && $chunkLen === 0 && $offset === (int) $s->size_bytes) {
                return response('', 204)->header('Upload-Offset', (string) $s->offset_bytes)->header('Tus-Resumable', '1.0.0');
            }
            if ($s->status !== 'active') {
                return response('Upload session is no longer active', 409)->header('Tus-Resumable', '1.0.0');
            }
            if ($s->expires_at && Carbon::parse($s->expires_at)->isPast()) {
                return response('Upload session expired', 410)->header('Tus-Resumable', '1.0.0');
            }

            $newOffset = $offset + $chunkLen;
            if ($newOffset > (int) $s->size_bytes) {
                return response('Payload exceeds declared Upload-Length', 413)->header('Tus-Resumable', '1.0.0');
            }

            $path = "uploads/{$id}";
            $fullPath = Storage::disk('local')->path($path);
            if (! is_dir(dirname($fullPath))) {
                mkdir(dirname($fullPath), 0755, true);
            }
            $fh = fopen($fullPath, 'c+b');
            if ($fh === false) {
                abort(500, 'Unable to open upload buffer');
            }
            try {
                fseek($fh, $offset);
                fwrite($fh, $chunk);
            } finally {
                fclose($fh);
            }

            DB::table('upload_sessions')->where('id', $id)->update(['offset_bytes' => $newOffset, 'updated_at' => now()]);
            $completed = $newOffset >= (int) $s->size_bytes;
            if ($completed) {
                DB::table('upload_sessions')->where('id', $id)->update(['status' => 'completed']);
            }

            return ['offset' => $newOffset, 'completed' => $completed];
        });

        if ($result instanceof Response) {
            return $result;
        }

        if ($result['completed']) {
            app(IntakeService::class)->ingest($id);
        }

        return response('', 204)->header('Upload-Offset', (string) $result['offset'])->header('Tus-Resumable', '1.0.0');
    }
}
