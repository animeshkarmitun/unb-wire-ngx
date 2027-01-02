<?php

namespace App\Livewire\Admin\Concerns;

use App\Services\DocxImportService;
use App\Services\RbacService;
use Illuminate\Validation\ValidationException;

trait HandlesWizardDocxImport
{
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
}
