<?php

namespace App\Procurement;

use App\Models\User;
use App\Procurement\Models\Addendum;
use App\Procurement\Models\Clarification;
use App\Procurement\Models\SourcingEvent;
use App\Procurement\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Questions, answers and addenda on an issued event (ADR-0044 Phase 4):
 * everything in writing, on the platform, and the same for every bidder.
 * A shared answer reaches every invited supplier without saying who asked.
 */
final class Clarifications
{
    /** A supplier asks (portal), or staff record a question of their own (supplier null). */
    public static function ask(SourcingEvent $event, ?Supplier $supplier, string $question, User $by): Clarification
    {
        if ($event->status !== 'issued') {
            throw ValidationException::withMessages(['question' => 'Questions are asked while the event is open.']);
        }
        if ($supplier !== null && $event->questions_due_at !== null && $event->questions_due_at->isPast()) {
            throw ValidationException::withMessages(['question' => 'The deadline for questions has passed.']);
        }
        if (trim($question) === '') {
            throw ValidationException::withMessages(['question' => 'Write the question.']);
        }

        return DB::transaction(function () use ($event, $supplier, $question, $by) {
            $clarification = Clarification::query()->create([
                'sourcing_event_id' => $event->id, 'supplier_id' => $supplier?->id, 'asked_by' => $by->id, 'question' => trim($question), 'shared' => true,
            ]);
            AuditTrail::record('sourcing.question', $event, $by, ['supplier' => $supplier?->name]);

            return $clarification;
        });
    }

    /** Answer once; a shared answer goes to every invited supplier, a private one to the asker only. */
    public static function answer(Clarification $clarification, string $answer, bool $shared, User $by): void
    {
        $event = SourcingEvent::query()->findOrFail($clarification->sourcing_event_id);
        if ($clarification->answered_at !== null) {
            throw ValidationException::withMessages(['answer' => 'Already answered: publish an addendum to change what was said.']);
        }
        if (! in_array($event->status, ['issued', 'closed'], true)) {
            throw ValidationException::withMessages(['answer' => 'Answers are given while the event is open.']);
        }
        if (trim($answer) === '') {
            throw ValidationException::withMessages(['answer' => 'Write the answer.']);
        }
        if (! $shared && $clarification->supplier_id === null) {
            $shared = true;
        }

        DB::transaction(function () use ($clarification, $event, $answer, $shared, $by) {
            $clarification->forceFill(['answer' => trim($answer), 'shared' => $shared, 'answered_by' => $by->id, 'answered_at' => now()])->save();
            AuditTrail::record('sourcing.answered', $event, $by, ['shared' => $shared]);
            $to = $shared ? $event->invited()->pluck('suppliers.id')->all() : [$clarification->supplier_id];
            foreach ($to as $supplierId) {
                Notifications::later(SupplierNotices::class, 'answered', [$event->id, (string) $supplierId]);
            }
        });
    }

    /**
     * What a supplier may read: shared answers, and its own questions.
     *
     * @return Collection<int, Clarification>
     */
    public static function visibleTo(SourcingEvent $event, string $supplierId): Collection
    {
        return Clarification::query()->where('sourcing_event_id', $event->id)
            ->where(fn ($q) => $q->where('supplier_id', $supplierId)->orWhere(fn ($q) => $q->where('shared', true)->whereNotNull('answered_at')))
            ->orderBy('created_at')->get();
    }

    /**
     * Publish a numbered addendum, possibly moving the deadline. Every
     * invited supplier is told; offers already in stay, and may be replaced.
     */
    public static function publishAddendum(SourcingEvent $event, string $title, string $body, ?string $newDueAt, User $by): Addendum
    {
        if (trim($title) === '' || trim($body) === '') {
            throw ValidationException::withMessages(['body' => 'Give the addendum a title and its text.']);
        }
        $due = $newDueAt !== null && $newDueAt !== '' ? CarbonImmutable::parse($newDueAt) : null;
        if ($due !== null && $due->isPast()) {
            throw ValidationException::withMessages(['new_due_at' => 'Set a deadline in the future.']);
        }

        return DB::transaction(function () use ($event, $title, $body, $due, $by) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            if ($event->status !== 'issued') {
                throw ValidationException::withMessages(['body' => 'Addenda are published while the event is open.']);
            }
            $previous = $event->quotes_due_at;
            if ($due !== null && $event->questions_due_at !== null && $event->questions_due_at->gt($due)) {
                throw ValidationException::withMessages(['new_due_at' => 'The deadline cannot come before the deadline for questions.']);
            }
            $addendum = Addendum::query()->create([
                'sourcing_event_id' => $event->id, 'number' => (int) Addendum::query()->where('sourcing_event_id', $event->id)->max('number') + 1,
                'title' => trim($title), 'body' => trim($body), 'previous_due_at' => $due !== null ? $previous : null, 'new_due_at' => $due, 'published_by' => $by->id,
            ]);
            if ($due !== null) {
                $event->forceFill(['quotes_due_at' => $due])->save();
            }
            AuditTrail::record('sourcing.addendum', $event, $by, ['number' => $addendum->number, 'title' => $addendum->title, 'due' => $due?->toIso8601String()]);
            Notifications::later(SupplierNotices::class, 'eventChanged', [$event->id, "Addendum {$addendum->number}: {$addendum->title}"]);

            return $addendum;
        });
    }
}
