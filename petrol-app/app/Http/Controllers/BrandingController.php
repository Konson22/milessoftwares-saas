<?php

namespace App\Http\Controllers;

use App\Models\Workspace;
use App\Petrol\PrintedDocuments;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The workspace's logo, shown in settings and printed on documents. */
class BrandingController extends Controller
{
    public function logo(): StreamedResponse
    {
        $path = Workspace::current()?->logo_path;
        abort_unless(is_string($path) && Storage::disk(PrintedDocuments::LOGO_DISK)->exists($path), 404);

        return Storage::disk(PrintedDocuments::LOGO_DISK)->response($path, null, ['Cache-Control' => 'private, max-age=604800']);
    }
}
