<?php

namespace App\Http\Requests;

use App\Enums\RecurrenceFrequency;
use App\Models\User;
use App\Services\RecurrenceRule;
use App\Support\People;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class BookingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $time = ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'];

        return [
            'lines' => ['required', 'array', 'min:1', 'max:20'],
            'lines.*.resource_id' => ['required', 'integer', 'distinct', Tenant::exists('resources')],
            'lines.*.quantity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'title' => ['required', 'string', 'max:200'],
            'purpose' => ['nullable', 'string', 'max:2000'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'start_time' => $time,
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'end_time' => ['required', 'regex:/^(([01]\d|2[0-3]):[0-5]\d|24:00)$/'],
            'participants' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'department_id' => ['nullable', 'integer', Tenant::exists('departments')->where('is_active', true)],
            // Someone who uses Booking in this workspace.
            'organizer_id' => ['nullable', 'uuid', fn (string $attribute, mixed $value, \Closure $fail) => $value === $this->user()?->getAuthIdentifier() || in_array($value, People::ids(), true) ? null : $fail('Choose someone who uses Booking in this workspace.')],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'is_confidential' => ['boolean'],
            'scope' => ['nullable', Rule::in(['single', 'future', 'all'])],

            'recurring' => ['boolean'],
            'recurrence.frequency' => ['required_if_accepted:recurring', Rule::enum(RecurrenceFrequency::class)],
            'recurrence.interval' => ['nullable', 'integer', 'min:1', 'max:12'],
            'recurrence.weekdays' => ['nullable', 'array'],
            'recurrence.weekdays.*' => ['integer', 'between:1,7'],
            'recurrence.until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'recurrence.count' => ['nullable', 'integer', 'min:2', 'max:'.RecurrenceRule::maxOccurrences()],
            'recurrence.excluded_dates' => ['nullable', 'array'],
            'recurrence.excluded_dates.*' => ['date_format:Y-m-d'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function ($validator) {
            if ($this->boolean('recurring') && ! $this->input('recurrence.until') && ! $this->input('recurrence.count')) {
                $validator->errors()->add('recurrence.until', 'Give an end date or a number of occurrences.');
            }
            $startDate = (string) $this->input('start_date');
            $endDate = (string) ($this->input('end_date') ?: $startDate);
            if ($this->input('start_time') && $this->input('end_time') && $this->input('end_time') !== '24:00'
                && $endDate === $startDate && $this->input('end_time') <= $this->input('start_time')) {
                $validator->errors()->add('end_time', 'The end must be after the start.');
            }
        }];
    }

    /**
     * The validated booking fields, with the organizer forced to the
     * requester unless they may book on someone else's behalf.
     *
     * @return array<string, mixed>
     */
    public function bookingData(): array
    {
        /** @var User $user */
        $user = $this->user();
        $data = $this->safe()->except(['recurring', 'recurrence', 'scope']);
        $data['end_date'] = ($data['end_date'] ?? null) ?: $data['start_date'];

        if (! $user->hasPermission('bookings.manage_all') || empty($data['organizer_id'])) {
            $data['organizer_id'] = $user->id;
        }

        return $data;
    }

    public function rule(): ?RecurrenceRule
    {
        if (! $this->boolean('recurring')) {
            return null;
        }

        return new RecurrenceRule(
            RecurrenceFrequency::from((string) $this->input('recurrence.frequency')),
            (int) ($this->input('recurrence.interval') ?: 1),
            array_values(array_map('intval', (array) $this->input('recurrence.weekdays', []))),
            CarbonImmutable::parse((string) $this->input('start_date')),
            $this->input('recurrence.until') ? CarbonImmutable::parse((string) $this->input('recurrence.until')) : null,
            $this->input('recurrence.count') ? (int) $this->input('recurrence.count') : null,
        );
    }

    /**
     * @return list<string>
     */
    public function excludedDates(): array
    {
        return array_values(array_map('strval', (array) $this->input('recurrence.excluded_dates', [])));
    }
}
