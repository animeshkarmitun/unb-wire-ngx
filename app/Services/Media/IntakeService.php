<?php

namespace App\Services\Media;

use App\Jobs\GenerateDerivatives;
use App\Models\MediaAsset;
use App\Models\MediaBatch;
use App\Models\UploadSession;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

class IntakeService
{
    private const BLOCKED_MIMES = [
        'text/html',
        'application/xhtml+xml',
        'image/svg+xml',
        'application/x-php',
        'text/x-php',
        'application/x-httpd-php',
        'application/javascript',
        'text/javascript',
        'application/x-sh',
        'text/x-shellscript',
        'application/x-executable',
        'application/x-dosexec',
    ];

    public function ingest(string $sessionId): MediaAsset
    {
        $session = UploadSession::findOrFail($sessionId);
        $relativePath = "uploads/{$sessionId}";
        $head = $this->readHeadBytes($relativePath);

        $this->assertSafeContent($head);

        $tmpPath = Storage::disk('local')->path($relativePath);
        $checksum = hash_file('sha256', $tmpPath);
        $ext = strtolower(pathinfo($session->filename, PATHINFO_EXTENSION)) ?: 'bin';
        $detectedMime = $this->detectMimeFromBytes($head);
        $extMime = match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            default => 'application/octet-stream',
        };
        $mime = ($detectedMime && (str_starts_with($detectedMime, 'image/') || str_starts_with($detectedMime, 'video/') || str_starts_with($detectedMime, 'audio/') || $detectedMime === 'application/pdf'))
            ? $detectedMime
            : $extMime;
        $dest = 'media/uploads/'.Str::ulid().'.'.$ext;
        $stream = fopen($tmpPath, 'rb');
        Storage::disk('local')->put($dest, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }

        $batch = MediaBatch::create([
            'uploader_id' => $session->user_id,
            'event_label' => Str::limit((string) $session->filename, 160),
            'urgency' => 'routine',
            'status' => 'pending',
            'submitted_at' => now(),
        ]);

        $asset = MediaAsset::create([
            'public_id' => (string) Str::ulid(),
            'batch_id' => $batch->id,
            'kind' => str_starts_with($mime, 'video/') ? 'video' : 'photo',
            'status' => 'field',
            'source' => 'field',
            'title' => Str::limit((string) $session->filename, 120),
            'caption' => '',
            'credit_line' => '',
            'mime' => $mime,
            'size_bytes' => (int) $session->size_bytes,
            'checksum' => (string) $checksum,
            'storage_disk' => 'local',
            'original_path' => $dest,
            'uploaded_by' => $session->user_id,
        ]);

        Storage::disk('local')->delete("uploads/{$sessionId}");
        GenerateDerivatives::dispatch($asset->id);

        return $asset;
    }

    private function readHeadBytes(string $relativePath): string
    {
        $stream = Storage::disk('local')->readStream($relativePath);
        if (! is_resource($stream)) {
            return '';
        }

        try {
            return (string) fread($stream, 8192);
        } finally {
            fclose($stream);
        }
    }

    private function detectMimeFromBytes(string $bytes): ?string
    {
        if ($bytes === '' || ! function_exists('finfo_open')) {
            return null;
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if (! $finfo) {
            return null;
        }
        try {
            $mime = finfo_buffer($finfo, $bytes);

            return is_string($mime) ? strtolower($mime) : null;
        } finally {
            finfo_close($finfo);
        }
    }

    private function assertSafeContent(string $head): void
    {
        $mime = $this->detectMimeFromBytes($head);
        if ($mime !== null && in_array($mime, self::BLOCKED_MIMES, true)) {
            throw new InvalidArgumentException("Uploaded file has a disallowed MIME type: {$mime}");
        }

        if (preg_match('/^\s*(?:<!doctype\s+html\b|<html\b|<script\b|<svg\b|<\?php\b)/i', $head) === 1) {
            throw new InvalidArgumentException('Uploaded file has a disallowed executable or HTML/SVG content signature.');
        }
    }
}
