<?php

namespace App\Http\Controllers;

use App\Finance\Delegations;
use App\Finance\Money;
use App\Models\ApprovalDelegation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Miles\PlatformClient\Api\NotVisible;
use Miles\PlatformClient\Api\PlatformApi;
use Miles\PlatformClient\Api\PlatformUnavailable;

/**
 * An approver hands payment or journal approval to a colleague for a period
 * (App\Finance\Delegations); shown on the payment requests and journal
 * approvals pages.
 */
class DelegationController extends Controller
{
    public function store(Request $request, Delegations $delegations, PlatformApi $platform): RedirectResponse
    {
        $data = $request->validate([
            'scope' => ['nullable', Rule::in(array_keys(Delegations::SCOPES))],
            'delegate' => ['required', 'email'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date'],
            'max' => ['nullable', 'string', Money::rule()],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $scope = $data['scope'] ?? Delegations::PAYMENT;

        $delegate = $this->member(mb_strtolower($data['delegate']), $platform, $scope);
        $delegation = $delegations->create(
            $this->user($request),
            $delegate,
            CarbonImmutable::parse($data['starts_on'])->startOfDay(),
            CarbonImmutable::parse($data['ends_on'])->startOfDay(),
            ($data['max'] ?? null) === null ? null : Money::toMinor((string) $data['max']),
            $data['reason'],
            $scope,
        );
        $what = match ($scope) {
            Delegations::JOURNAL => 'journals',
            Delegations::BILL => 'bills',
            default => 'payments',
        };

        return back()->with('success', "{$delegate->name} may approve {$what} in your place until {$delegation->ends_on->toDateString()}.");
    }

    public function revoke(Request $request, ApprovalDelegation $delegation, Delegations $delegations): RedirectResponse
    {
        $delegations->revoke($delegation, $this->user($request));

        return back()->with('success', 'Delegation revoked.');
    }

    /** A member who has signed in to Finance and sees what they would approve. */
    private function member(string $email, PlatformApi $platform, string $scope): User
    {
        [$sees, $what] = match ($scope) {
            Delegations::JOURNAL => ['finance.journals.view', 'journals'],
            Delegations::BILL => ['finance.payables.view', 'bills'],
            default => ['finance.payments.view', 'payment requests'],
        };
        $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();
        $refused = ValidationException::withMessages(['delegate' => "They must be a member who has signed in to Finance and can see {$what}."]);
        if ($user === null) {
            throw $refused;
        }

        try {
            $access = $platform->effectiveAccess($this->organizationId(), $user->id);
        } catch (NotVisible) {
            throw $refused;
        } catch (PlatformUnavailable) {
            throw ValidationException::withMessages(['delegate' => 'The platform could not be reached to check them; try again.']);
        }
        if (! $access->allowed || ! ($access->isOwner || $access->has($sees))) {
            throw $refused;
        }

        return $user;
    }
}
