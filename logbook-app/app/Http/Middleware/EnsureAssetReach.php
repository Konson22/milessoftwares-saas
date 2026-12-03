<?php

namespace App\Http\Middleware;

use App\Logbook\Assets;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Brief §4 (ADR-0039 B3): any route naming an asset ({resource}) answers
 * 404 when the asset is outside the member's branch or department reach,
 * so direct URLs and API calls cannot open it.
 */
class EnsureAssetReach
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->route('resource');
        if (is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 && ! Assets::reaches($id)) {
            abort(404);
        }

        return $next($request);
    }
}
