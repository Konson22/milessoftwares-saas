<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A booking (or block) that breaks a rule or meets another reservation.
 * Rendered as a validation error with the reasons, any free alternatives
 * and, for series, the occurrences that failed (bootstrap/app.php).
 */
class BookingConflict extends RuntimeException
{
    /**
     * @param  list<array{code: string, message: string}>  $problems
     * @param  list<array<string, mixed>>  $alternatives
     * @param  list<array{date: string, problems: list<array{code: string, message: string}>}>  $occurrences
     */
    public function __construct(
        public readonly array $problems,
        public readonly array $alternatives = [],
        public readonly array $occurrences = [],
        ?string $message = null,
    ) {
        parent::__construct($message ?? ($problems[0]['message'] ?? 'The booking could not be saved.'));
    }

    public static function raced(): self
    {
        return new self([[
            'code' => 'conflict',
            'message' => 'Someone else reserved this hall for an overlapping time a moment ago. Choose another time or hall.',
        ]]);
    }

    /**
     * @return list<string>
     */
    public function messages(): array
    {
        $messages = array_map(fn (array $p) => $p['message'], $this->problems);

        foreach ($this->occurrences as $occurrence) {
            foreach ($occurrence['problems'] as $problem) {
                $messages[] = $occurrence['date'].': '.$problem['message'];
            }
        }

        return array_values(array_unique($messages));
    }
}
