<?php

namespace App\Http\Controllers;

use App\Support\Settings;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The workspace's logo, shown in Booking's header and on printed reports. */
class BrandingController extends Controller
{
    public function logo(): StreamedResponse
    {
        $path = Settings::get('organization_logo');
        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, max-age=604800']);
    }
}
