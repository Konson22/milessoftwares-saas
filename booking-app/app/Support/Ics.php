<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * A minimal iCalendar (RFC 5545) writer for invites and subscription
 * feeds. Times are written in UTC, so no VTIMEZONE is needed; calendar
 * apps show them in the reader's own zone.
 *
 * An event: uid, start, end, summary, and optionally description,
 * location, url, status (CONFIRMED, TENTATIVE, CANCELLED), sequence.
 */
final class Ics
{
    /**
     * @param  list<array{uid: string, start: DateTimeInterface, end: DateTimeInterface, summary: string, description?: string|null, location?: string|null, url?: string|null, status?: string, sequence?: int}>  $events
     */
    public static function calendar(string $name, array $events, string $method = 'PUBLISH'): string
    {
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Miles Global Softwares//Miles Booking//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:'.$method,
            'X-WR-CALNAME:'.self::text($name),
            // Ask subscribing apps to refresh hourly (most poll less often).
            'REFRESH-INTERVAL;VALUE=DURATION:PT1H',
            'X-PUBLISHED-TTL:PT1H',
        ];
        $stamp = self::utc(now());

        foreach ($events as $e) {
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:'.$e['uid'];
            $lines[] = 'DTSTAMP:'.$stamp;
            $lines[] = 'DTSTART:'.self::utc($e['start']);
            $lines[] = 'DTEND:'.self::utc($e['end']);
            $lines[] = 'SEQUENCE:'.($e['sequence'] ?? 0);
            $lines[] = 'SUMMARY:'.self::text($e['summary']);
            if (! empty($e['description'])) {
                $lines[] = 'DESCRIPTION:'.self::text($e['description']);
            }
            if (! empty($e['location'])) {
                $lines[] = 'LOCATION:'.self::text($e['location']);
            }
            if (! empty($e['url'])) {
                $lines[] = 'URL:'.$e['url'];
            }
            $lines[] = 'STATUS:'.($e['status'] ?? 'CONFIRMED');
            $lines[] = 'TRANSP:OPAQUE';
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $lines))."\r\n";
    }

    private static function utc(DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->utc()->format('Ymd\THis\Z');
    }

    /** Escapes a TEXT value (RFC 5545 §3.3.11). */
    public static function text(string $value): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\;', '\,', '\n', '\n', '\n'], $value);
    }

    /** Folds a content line at 75 octets without splitting a character. */
    private static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }

        $out = [];
        $current = '';
        $limit = 75;
        foreach (mb_str_split($line) as $char) {
            if (strlen($current) + strlen($char) > $limit) {
                $out[] = $current;
                $current = '';
                $limit = 74; // continuation lines start with a space
            }
            $current .= $char;
        }
        $out[] = $current;

        return implode("\r\n ", $out);
    }
}
