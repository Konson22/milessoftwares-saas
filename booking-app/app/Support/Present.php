<?php

namespace App\Support;

use App\Models\Booking;
use App\Models\BookingLine;
use App\Models\Resource;
use App\Models\ResourceType;
use App\Models\User;
use App\Services\BookingVisibility;

/**
 * The shapes pages receive. Booking details are filtered here by
 * BookingVisibility, so a page can never show what its viewer may not see.
 */
final class Present
{
    /**
     * @return array<string, mixed>
     */
    public static function booking(Booking $booking, User $viewer): array
    {
        $full = BookingVisibility::canSeeDetails($viewer, $booking);
        $summary = $full || BookingVisibility::canSeeSummary($viewer, $booking);
        $local = Clock::local($booking->starts_at);
        $booking->loadMissing('lines.resource.type');

        return [
            'id' => $booking->id,
            'reference' => $full ? $booking->reference : null,
            'visibility' => $full ? 'full' : ($summary ? 'summary' : 'occupancy'),
            'title' => $summary ? $booking->title : ($booking->is_confidential ? 'Private meeting' : 'Reserved'),
            'purpose' => $full ? $booking->purpose : null,
            'status' => $booking->status->value,
            'resources' => $booking->lines->map(fn (BookingLine $l) => [
                'id' => $l->resource_id,
                'name' => $l->resource->name,
                'code' => $l->resource->code,
                'kind' => $l->resource->type->kind->value,
                'type' => $l->resource->type->name,
                'quantity' => $l->quantity,
                'pooled' => $l->resource->isPooled(),
                'approval' => $full ? $l->approval->value : null,
            ])->values()->all(),
            'resourceLabel' => $booking->describeResources(),
            'organizer' => $full ? ['id' => $booking->organizer_id, 'name' => $booking->organizer->name] : null,
            'department' => $summary && $booking->department ? ['id' => $booking->department->id, 'name' => $booking->department->name, 'code' => $booking->department->code] : null,
            'date' => $local?->toDateString(),
            'dateLabel' => Clock::date($booking->starts_at),
            'endDate' => Clock::local($booking->ends_at)?->toDateString(),
            'endDateLabel' => Clock::date($booking->ends_at),
            'multiDay' => Clock::date($booking->starts_at) !== Clock::date($booking->ends_at->subSecond()),
            'start' => Clock::time($booking->starts_at),
            'end' => Clock::time($booking->ends_at),
            'startsAt' => Clock::iso($booking->starts_at),
            'endsAt' => Clock::iso($booking->ends_at),
            'participants' => $full ? $booking->participants : null,
            'isConfidential' => $booking->is_confidential,
            'isRecurring' => $booking->series_id !== null,
            'approvalMethod' => $full ? $booking->approval_method : null,
            'createdAt' => $full ? Clock::dateTime($booking->created_at) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function resource(Resource $resource): array
    {
        $resource->loadMissing('type');

        return [
            'id' => $resource->id,
            'name' => $resource->name,
            'code' => $resource->code,
            'typeId' => $resource->resource_type_id,
            'type' => $resource->type->name,
            'kind' => $resource->type->kind->value,
            'location' => $resource->location,
            'pooled' => $resource->isPooled(),
            'quantity' => $resource->quantity,
            'seats' => $resource->seats,
            'hoursMode' => $resource->hours_mode->value,
            'status' => $resource->status->value,
            'statusLabel' => $resource->status->label(),
            'approvalPolicy' => $resource->approval_policy->value,
            'approvalLabel' => $resource->approval_policy->label(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function type(ResourceType $type): array
    {
        return [
            'id' => $type->id,
            'name' => $type->name,
            'code' => $type->code,
            'kind' => $type->kind->value,
            'kindLabel' => $type->kind->label(),
            'description' => $type->description,
            'capacityMode' => $type->capacity_mode->value,
            'hoursMode' => $type->hours_mode->value,
            'approvalPolicy' => $type->approval_policy?->value,
            'rules' => (object) ($type->rules ?? []),
            'fields' => $type->fields ?? [],
            'isActive' => $type->is_active,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function user(User $user): array
    {
        $member = $user->member;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $member?->phone,
            'jobTitle' => $member?->job_title,
            'department' => $member?->department ? ['id' => $member->department->id, 'name' => $member->department->name] : null,
        ];
    }
}
