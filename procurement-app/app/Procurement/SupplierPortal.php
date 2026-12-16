<?php

namespace App\Procurement;

use App\Models\User;
use App\Models\Workspace;
use App\Procurement\Models\Supplier;
use App\Procurement\Models\SupplierContact;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The supplier portal (ADR-0044 Phase 3): who acts for a supplier, how a
 * company registers itself, and its qualification.
 *
 * - A contact is a Central account tied to one supplier of this
 *   organization. Invitations are by email; the invitee accepts signed in
 *   with a verified Central address equal to the one invited, so a
 *   forwarded link is useless to anyone else.
 * - A self-registered company starts inactive and pending qualification:
 *   it competes only once the organization qualifies it.
 * - Qualification is decided by the organization's people, never by the
 *   supplier, and lasts the organization's qualification period.
 */
final class SupplierPortal
{
    public const INVITATION_DAYS = 14;

    /** Days before a qualification ends that its contacts are reminded. */
    public const REMIND_DAYS = [30, 7];

    public static function enabled(): bool
    {
        return Workspace::settings()->supplier_portal;
    }

    /**
     * Invites someone to act for the supplier. Returns the token (shown
     * once, emailed; only its hash is kept).
     *
     * @return array{0: SupplierContact, 1: string}
     */
    public static function invite(Supplier $supplier, string $email, ?string $name, string $role, ?User $by, ?SupplierContact $byContact = null): array
    {
        if (! self::enabled()) {
            throw ValidationException::withMessages(['email' => 'Open the supplier portal in Settings first.']);
        }
        if (! array_key_exists($role, SupplierContact::ROLES)) {
            throw ValidationException::withMessages(['role' => 'Administrator or bidder.']);
        }
        $email = mb_strtolower(trim($email));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['email' => 'Give a valid email address.']);
        }
        // A supplier's own administrator adds colleagues; the organization adds anyone.
        if ($byContact !== null && ($byContact->role !== 'admin' || $byContact->supplier_id !== $supplier->id)) {
            throw ValidationException::withMessages(['email' => 'Only the company\'s portal administrators invite colleagues.']);
        }

        return DB::transaction(function () use ($supplier, $email, $name, $role, $by) {
            $contact = SupplierContact::query()->where('supplier_id', $supplier->id)->where('email', $email)->lockForUpdate()->first();
            if ($contact !== null && $contact->status === 'active') {
                throw ValidationException::withMessages(['email' => "{$email} already acts for {$supplier->name}."]);
            }
            $token = Str::random(48);
            $contact ??= new SupplierContact(['supplier_id' => $supplier->id, 'email' => $email]);
            $contact->fill([
                'name' => $name !== null && trim($name) !== '' ? trim($name) : $contact->name,
                'role' => $role, 'status' => 'invited', 'user_id' => null, 'revoked_at' => null,
                'token_hash' => hash('sha256', $token), 'token_expires_at' => now()->addDays(self::INVITATION_DAYS),
                'invited_by' => $by?->id,
            ])->save();
            AuditTrail::record('supplier.contact_invited', $supplier, $by, ['email' => $email, 'role' => SupplierContact::ROLES[$role]]);
            Notifications::later(SupplierNotices::class, 'invitation', [$contact->id, $token]);

            return [$contact, $token];
        });
    }

    public static function revoke(SupplierContact $contact, ?User $by, ?SupplierContact $byContact = null): void
    {
        if ($byContact !== null && ($byContact->role !== 'admin' || $byContact->supplier_id !== $contact->supplier_id)) {
            abort(404);
        }
        if ($byContact !== null && $byContact->id === $contact->id) {
            throw ValidationException::withMessages(['contact' => 'Ask a colleague or the organization to remove you.']);
        }
        DB::transaction(function () use ($contact, $by) {
            $contact->forceFill(['status' => 'revoked', 'revoked_at' => now(), 'token_hash' => null, 'token_expires_at' => null])->save();
            AuditTrail::record('supplier.contact_revoked', $contact->supplier, $by, ['email' => $contact->email]);
        });
    }

    /** The invitation behind a token, while it can still be accepted. */
    public static function invitation(string $token): ?SupplierContact
    {
        $contact = SupplierContact::query()->with('supplier')->where('token_hash', hash('sha256', $token))->first();

        return $contact !== null && $contact->status === 'invited' && $contact->token_expires_at?->isFuture() ? $contact : null;
    }

    /**
     * Ties an invitation to the signed-in Central account. The address must
     * be the one invited, and verified on Central.
     */
    public static function accept(string $token, User $user, bool $emailVerified): SupplierContact
    {
        return DB::transaction(function () use ($token, $user, $emailVerified) {
            $contact = self::invitation($token);
            if ($contact === null) {
                throw ValidationException::withMessages(['token' => 'This invitation is no longer valid. Ask for a new one.']);
            }
            $contact = SupplierContact::query()->lockForUpdate()->findOrFail($contact->id);
            if (! $emailVerified || mb_strtolower((string) $user->email) !== $contact->email) {
                throw ValidationException::withMessages(['token' => "This invitation is for {$contact->email}. Sign in with that address (verified) to accept it."]);
            }
            $contact->forceFill([
                'user_id' => $user->id, 'name' => $user->name, 'status' => 'active', 'accepted_at' => now(),
                'token_hash' => null, 'token_expires_at' => null,
            ])->save();
            AuditTrail::record('supplier.contact_joined', $contact->supplier, $user, ['email' => $contact->email]);

            return $contact;
        });
    }

    /**
     * A company registers itself (when the organization allows it): a new
     * supplier, inactive and pending qualification, with the person as its
     * portal administrator and its declarations recorded.
     *
     * @param  array<string, mixed>  $data
     */
    public static function register(array $data, User $user, bool $emailVerified): Supplier
    {
        $settings = Workspace::settings();
        if (! $settings->supplier_portal || ! $settings->supplier_self_registration) {
            abort(404);
        }
        if (! $emailVerified) {
            throw ValidationException::withMessages(['name' => 'Verify your email address on your account first.']);
        }
        if (SupplierContact::query()->where('user_id', $user->id)->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['name' => 'You already act for a supplier here.']);
        }
        $declarations = self::declarations($data, $user);

        return DB::transaction(function () use ($data, $user, $declarations) {
            $supplier = Suppliers::save(null, [...$data, 'email' => $data['email'] ?? $user->email], $user);
            $supplier->forceFill([
                'status' => 'inactive', 'status_reason' => 'Registered in the supplier portal; waiting for qualification.',
                'qualification' => 'pending', 'registered_via' => 'portal', 'declarations' => $declarations,
            ])->save();
            SupplierContact::query()->create([
                'supplier_id' => $supplier->id, 'user_id' => $user->id, 'email' => mb_strtolower((string) $user->email),
                'name' => $user->name, 'role' => 'admin', 'status' => 'active', 'accepted_at' => now(),
            ]);
            AuditTrail::record('supplier.registered', $supplier, $user, ['via' => 'portal']);
            Notifications::later(Notices::class, 'qualificationRequested', [$supplier->id]);

            return $supplier;
        });
    }

    /**
     * The supplier's own declarations (ADR-0044): ethics, anti-fraud and
     * anti-corruption, no exclusion or sanctions, conflicts of interest
     * disclosed, and an optional sustainability statement. All required.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function declarations(array $data, User $by): array
    {
        $required = [
            'ethics' => 'Confirm you follow the supplier code of conduct.',
            'anti_fraud' => 'Confirm the anti-fraud and anti-corruption declaration.',
            'no_exclusion' => 'Confirm the company is not excluded, debarred or sanctioned.',
            'conflicts_disclosed' => 'Confirm any conflict of interest is disclosed below.',
        ];
        $given = (array) ($data['declarations'] ?? []);
        $errors = [];
        foreach ($required as $key => $message) {
            if (! filter_var($given[$key] ?? false, FILTER_VALIDATE_BOOL)) {
                $errors["declarations.{$key}"] = $message;
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            ...array_fill_keys(array_keys($required), true),
            'conflicts' => self::text($given['conflicts'] ?? null, 2000),
            'sustainability' => self::text($given['sustainability'] ?? null, 5000),
            'declared_by' => $by->name, 'declared_at' => now()->toIso8601String(),
        ];
    }

    /** The supplier asks to be (re)qualified, after updating its documents. */
    public static function requestQualification(Supplier $supplier, User $by): void
    {
        DB::transaction(function () use ($supplier, $by) {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);
            if ($supplier->qualification === 'pending') {
                throw ValidationException::withMessages(['qualification' => 'Qualification is already being reviewed.']);
            }
            if ($supplier->isQualified() && $supplier->qualified_until !== null && $supplier->qualified_until->gt(CarbonImmutable::today()->addDays(max(self::REMIND_DAYS)))) {
                throw ValidationException::withMessages(['qualification' => 'The qualification is current. Ask for renewal in the last month.']);
            }
            $supplier->forceFill(['qualification' => 'pending'])->save();
            AuditTrail::record('supplier.qualification_requested', $supplier, $by);
            Notifications::later(Notices::class, 'qualificationRequested', [$supplier->id]);
        });
    }

    /**
     * The organization's decision. Qualifying needs every required document
     * verified and in date; it lasts the qualification period and activates
     * a self-registered supplier. Rejecting needs a reason.
     */
    public static function decide(Supplier $supplier, string $decision, ?string $note, User $by): void
    {
        if (! in_array($decision, ['qualified', 'rejected'], true)) {
            throw ValidationException::withMessages(['decision' => 'Qualify or reject.']);
        }
        if ($decision === 'rejected' && trim((string) $note) === '') {
            throw ValidationException::withMessages(['note' => 'Say why the supplier is not qualified.']);
        }
        // Nobody qualifies a company they act for.
        if (SupplierContact::query()->where('supplier_id', $supplier->id)->where('user_id', $by->id)->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['decision' => 'You act for this supplier: someone else decides.']);
        }

        DB::transaction(function () use ($supplier, $decision, $note, $by) {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);
            if ($decision === 'qualified' && ! SupplierDocuments::complete($supplier)) {
                throw ValidationException::withMessages(['decision' => 'Every required document must be verified and in date first.']);
            }
            $until = $decision === 'qualified' ? CarbonImmutable::today()->addMonths(Workspace::settings()->qualification_months) : null;
            $supplier->forceFill([
                'qualification' => $decision, 'qualified_until' => $until,
                'qualification_decided_by' => $by->id, 'qualification_decided_at' => now(),
                'qualification_note' => $note !== null && trim($note) !== '' ? trim($note) : null,
            ]);
            // A self-registered company starts trading once qualified (a suspension is never lifted here).
            if ($decision === 'qualified' && $supplier->registered_via === 'portal' && $supplier->status === 'inactive') {
                $supplier->forceFill(['status' => 'active', 'status_reason' => null]);
            }
            $supplier->save();
            AuditTrail::record('supplier.'.$decision, $supplier, $by, ['until' => $until?->toDateString(), 'note' => $note]);
            Notifications::later(SupplierNotices::class, 'qualificationDecided', [$supplier->id]);
        });
    }

    /**
     * Daily: qualifications past their date expire; contacts are reminded
     * 30 and 7 days before. Returns how many expired.
     */
    public static function expireQualifications(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();
        $expired = 0;
        foreach (Supplier::query()->where('qualification', 'qualified')->whereNotNull('qualified_until')->whereDate('qualified_until', '<', $today->toDateString())->get() as $supplier) {
            DB::transaction(function () use ($supplier) {
                $supplier->forceFill(['qualification' => 'expired'])->save();
                AuditTrail::record('supplier.qualification_expired', $supplier, null);
            });
            $expired++;
        }
        foreach (self::REMIND_DAYS as $days) {
            foreach (Supplier::query()->where('qualification', 'qualified')->whereDate('qualified_until', $today->addDays($days)->toDateString())->pluck('id') as $id) {
                SupplierNotices::qualificationEnding((string) $id, $days);
            }
        }

        return $expired;
    }

    /**
     * The active contacts a person holds here, with their suppliers.
     *
     * @return Collection<int, SupplierContact>
     */
    public static function contactsOf(string $userId): Collection
    {
        return SupplierContact::query()->with('supplier')->where('user_id', $userId)->where('status', 'active')->get();
    }

    private static function text(mixed $value, int $max): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
    }
}
