<?php

namespace App\Modules\Organizations\Http\Controllers;

use App\Modules\Organizations\Support\OrganizationLogos;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves business logos from the auth host, to every app. A file is never
 * replaced under the same name, so it can be cached for good.
 */
class OrganizationLogoController
{
    public function __invoke(string $file): StreamedResponse
    {
        $path = OrganizationLogos::DIRECTORY.'/'.$file;
        $disk = Storage::disk('local');

        abort_unless($disk->exists($path), 404);

        return $disk->response($path, $file, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
