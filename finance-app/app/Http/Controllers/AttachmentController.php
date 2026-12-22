<?php

namespace App\Http\Controllers;

use App\Finance\Attachments;
use App\Models\Attachment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Adds supporting documents to journals, bills, invoices and payment
 * requests, and hands them back. Permissions follow the record's kind
 * (App\Finance\Attachments::SUBJECTS); tenant scoping finds only this
 * organization's records.
 */
class AttachmentController extends Controller
{
    public function store(Request $request, string $subjects, string $id, Attachments $attachments): RedirectResponse
    {
        $entry = Attachments::SUBJECTS[$subjects] ?? abort(404);
        $user = $this->user($request);
        abort_unless(Attachments::canAdd($user, $subjects), 403);
        $subject = $entry['model']::query()->findOrFail($id);
        $request->validate(['file' => Attachments::RULES, 'document_type' => ['nullable', Rule::in(array_keys(Attachments::TYPES))]]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        $attachment = $attachments->add($subject, $file, $user, $request->input('document_type') ?: null);

        return back()->with('success', "{$attachment->name} attached.");
    }

    public function download(Request $request, Attachment $attachment): StreamedResponse
    {
        abort_unless(Attachments::canView($request->user(), $attachment->subject_type), 403);
        $disk = Storage::disk(Attachments::DISK);
        abort_unless($disk->exists($attachment->path), 404);
        // Evidence is served only as it was uploaded.
        abort_if($attachment->sha256 !== null && ! hash_equals($attachment->sha256, hash('sha256', (string) $disk->get($attachment->path))), 409, 'This document no longer matches what was uploaded.');

        return $disk->download($attachment->path, $attachment->name, ['Content-Type' => $attachment->mime]);
    }
}
