<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Times are stored in UTC (timestamptz) and entered and shown in the
 * organization's time zone (Settings, default Africa/Juba).
 */
final class Clock
{
    public static function tz(): string
    {
        return Settings::timezone();
    }

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::tz());
    }

    public static function today(): CarbonImmutable
    {
        return self::now()->startOfDay();
    }

    /**
     * A local date (Y-m-d) and time (H:i) to a UTC instant.
     */
    public static function at(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d H:i', $date.' '.substr($time, 0, 5), self::tz())->utc();
    }

    public static function local(?\DateTimeInterface $instant): ?CarbonImmutable
    {
        return $instant === null ? null : CarbonImmutable::instance($instant)->setTimezone(self::tz());
    }

    /** ISO 8601 with the organization's offset, for the browser. */
    public static function iso(?\DateTimeInterface $instant): ?string
    {
        return self::local($instant)?->toIso8601String();
    }

    public static function date(?\DateTimeInterface $instant): ?string
    {
        return self::local($instant)?->format((string) Settings::get('date_format'));
    }

    public static function time(?\DateTimeInterface $instant): ?string
    {
        return self::local($instant)?->format((string) Settings::get('time_format'));
    }

    public static function dateTime(?\DateTimeInterface $instant): ?string
    {
        return $instant === null ? null : self::date($instant).' '.self::time($instant);
    }

    /**
     * Start (inclusive) and end (exclusive) of a local date range, in UTC.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function range(string $from, string $to): array
    {
        return [
            CarbonImmutable::parse($from, self::tz())->startOfDay()->utc(),
            CarbonImmutable::parse($to, self::tz())->addDay()->startOfDay()->utc(),
        ];
    }
}
