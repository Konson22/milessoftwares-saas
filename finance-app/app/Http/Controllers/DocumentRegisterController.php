<?php

namespace App\Http\Controllers;

use App\Finance\Attachments;
use App\Models\Attachment;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every supporting document of one type (contracts by default) across the records the member may
 * see, with a link to the record it supports (RFQ 5.13.06).
 */
class DocumentRegisterController extends Controller
{
    public function index(Request $request): Response
    {
        $type = $request->validate(['type' => ['nullable', Rule::in(array_keys(Attachments::TYPES))]])['type'] ?? 'contract';
        $words = array_filter(array_keys(Attachments::SUBJECTS), fn (string $word) => Attachments::canView($request->user(), Attachments::SUBJECTS[$word]['type']));
        $words = array_combine(array_map(fn (string $word) => Attachments::SUBJECTS[$word]['type'], $words), $words);

        $documents = Attachment::query()->with('uploader:id,name')
            ->where('document_type', $type)->whereIn('subject_type', array_keys($words))
            ->latest('created_at')->limit(500)->get()
            ->map(fn (Attachment $attachment) => [
                'id' => $attachment->id,
                'name' => $attachment->name,
                'record' => str_replace('_', ' ', $attachment->subject_type),
                'recordUrl' => in_array($words[$attachment->subject_type], Attachments::LINKED, true) ? route("{$words[$attachment->subject_type]}.show", $attachment->subject_id) : null,
                'uploadedBy' => $attachment->uploader->name,
                'uploadedAt' => $attachment->created_at->toDateString(),
            ]);

        return Inertia::render('documents/index', [
            'type' => $type,
            'types' => Attachments::TYPES,
            'documents' => $documents,
        ]);
    }
}
