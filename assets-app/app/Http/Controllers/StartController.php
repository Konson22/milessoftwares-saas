<?php

namespace App\Http\Controllers;

use App\Logbook\Organization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * The organization dashboard ({workspace}/assets/resources/overview).
 * Someone who cannot see the organization goes to the Logbooks dashboard.
 */
class StartController extends Controller
{
    public function __invoke(Request $request, OrganizationController $organization): Response|RedirectResponse
    {
        if (! Organization::reachesArea()) {
            return to_route('home');
        }

        return $organization->dashboard($request);
    }
}
