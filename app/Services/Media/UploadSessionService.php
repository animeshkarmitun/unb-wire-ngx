<?php

namespace App\Services\Media;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class UploadSessionService
{
    public function createSession(User $user, string $kind, string $filename, int $sizeBytes): string
    {
        $id = (string) Str::uuid();
        DB::table('upload_sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'kind' => $kind,
            'filename' => $filename,
            'size_bytes' => $sizeBytes,
            'offset_bytes' => 0,
            'status' => 'active',
            'meta' => json_encode(['filename' => $filename]),
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    public function findOwnedSession(string $id, User $user): object
    {
        $session = DB::table('upload_sessions')->where('id', $id)->first();
        if (! $session) {
            abort(404);
        }
        if ((int) $session->user_id !== $user->id) {
            abort(403);
        }

        return $session;
    }

    /**
     * @return array{status: int, offset: int, completed: bool, message?: string}
     */
    public function appendChunk(string $id, User $user, int $offset, string $chunk): array
    {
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
                return ['status' => 409, 'offset' => (int) $s->offset_bytes, 'completed' => false, 'message' => 'Conflict'];
            }
            if ($s->status === 'completed' && $chunkLen === 0 && $offset === (int) $s->size_bytes) {
                return ['status' => 204, 'offset' => (int) $s->offset_bytes, 'completed' => false];
            }
            if ($s->status !== 'active') {
                return ['status' => 409, 'offset' => (int) $s->offset_bytes, 'completed' => false, 'message' => 'Upload session is no longer active'];
            }
            if ($s->expires_at && Carbon::parse($s->expires_at)->isPast()) {
                return ['status' => 410, 'offset' => (int) $s->offset_bytes, 'completed' => false, 'message' => 'Upload session expired'];
            }

            $newOffset = $offset + $chunkLen;
            if ($newOffset > (int) $s->size_bytes) {
                return ['status' => 413, 'offset' => (int) $s->offset_bytes, 'completed' => false, 'message' => 'Payload exceeds declared Upload-Length'];
            }

            $fullPath = Storage::disk('local')->path("uploads/{$id}");
            if (! is_dir(dirname($fullPath))) {
                mkdir(dirname($fullPath), 0755, true);
            }
            $fh = fopen($fullPath, 'c+b');
            if ($fh === false) {
                throw new HttpException(500, 'Unable to open upload buffer');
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

            return ['status' => 204, 'offset' => $newOffset, 'completed' => $completed];
        });

        if ($result['completed']) {
            app(IntakeService::class)->ingest($id);
        }

        return $result;
    }
}
