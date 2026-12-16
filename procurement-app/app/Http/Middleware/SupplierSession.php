<?php

namespace App\Http\Middleware;

use App\Procurement\Models\SupplierContact;
use App\Procurement\SupplierPortal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Miles\PlatformClient\Tenancy\CurrentTenant;
use Symfony\Component\HttpFoundation\Response;

/**
 * The supplier portal (ADR-0044 Phase 3): open only when the organization
 * has opened it; signed in on the "supplier" guard, for this workspace.
 * The contact the person acts as is put on the request; pages that need a
 * company (everything but home, join and register) refuse without one.
 */
class SupplierSession
{
    public const TENANT = 'supplier.tenant';

    public const VERIFIED = 'supplier.email_verified';

    public const CURRENT = 'supplier.current';

    public function handle(Request $request, Closure $next, string $needs = 'company'): Response
    {
        abort_unless(SupplierPortal::enabled(), 404);
        $tenant = app(CurrentTenant::class)->require();
        $guard = Auth::guard('supplier');

        if ($guard->guest() || $request->session()->get(self::TENANT) !== $tenant->id) {
            $guard->logout();
            $request->session()->put('url.intended', $request->fullUrl());

            return redirect()->route('supplier.login');
        }
        $user = $guard->user();
        // This request only: $request->user() is the supplier's person; the member guard is never touched.
        $request->setUserResolver(fn () => $user);

        $contacts = SupplierPortal::contactsOf((string) $user->getAuthIdentifier());
        $contact = $contacts->firstWhere('id', $request->session()->get(self::CURRENT)) ?? $contacts->first();
        if ($contact === null && $needs === 'company') {
            return redirect()->route('supplier.home');
        }
        $request->attributes->set('supplierContact', $contact);

        Inertia::share('supplierPortal', [
            'user' => ['name' => $user->getAttribute('name'), 'email' => $user->getAttribute('email')],
            'company' => $contact === null ? null : ['id' => $contact->supplier_id, 'name' => $contact->supplier->name, 'role' => $contact->role],
            'companies' => $contacts->map(fn (SupplierContact $c) => ['contactId' => $c->id, 'name' => $c->supplier->name])->values()->all(),
        ]);

        return $next($request);
    }
}
