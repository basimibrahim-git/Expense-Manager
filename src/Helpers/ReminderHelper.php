<?php

namespace App\Helpers;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Pure date logic for reminders (no database, no clock), used by the cron job and the pages.
 */
class ReminderHelper
{
    /**
     * A recurring reminder moves to its next date once it is MORE than this many days past.
     * Monthly/yearly: the "3 days overdue" follow-up and its one-day retry (day 4) must be over.
     * Weekly: the due-day email and its one-day retry must be over. Daily: as soon as the day is over.
     */
    private const ADVANCE_AFTER_DAYS = ['daily' => 0, 'weekly' => 1, 'monthly' => 4, 'yearly' => 4];

    /**
     * Days relative to the due date on which an email goes out. Short recurrences get fewer
     * emails, so the follow-ups of one occurrence never overlap the warnings of the next.
     *
     * @return int[]
     */
    public static function emailOffsets(string $recurrence): array
    {
        return match ($recurrence) {
            'daily'  => [0],
            'weekly' => [-3, 0],
            default  => [-7, -3, 0, 3],
        };
    }

    /**
     * Calendar days from $from to $to, ignoring the time of day (negative when $to is earlier).
     */
    public static function daysBetween(string $from, string $to): int
    {
        $utc = new DateTimeZone('UTC');
        $a = new DateTimeImmutable(substr($from, 0, 10), $utc);
        $b = new DateTimeImmutable(substr($to, 0, 10), $utc);
        return (int) $a->diff($b)->format('%r%a');
    }

    /**
     * The date $count periods after $date ('Y-m-d H:i:s'), keeping the time of day. Days that do not
     * exist are clamped to the month end (31 Jan -> 28 Feb). $day overrides the day of the month to
     * aim for (see anchorDay). Null when $recurrence does not repeat.
     */
    public static function nextDate(string $date, string $recurrence, int $count = 1, ?int $day = null): ?string
    {
        $dt = new DateTimeImmutable($date, new DateTimeZone('UTC'));
        switch ($recurrence) {
            case 'daily':
                return $dt->modify("+{$count} days")->format('Y-m-d H:i:s');
            case 'weekly':
                return $dt->modify('+' . ($count * 7) . ' days')->format('Y-m-d H:i:s');
            case 'monthly':
            case 'yearly':
                $months = $recurrence === 'yearly' ? $count * 12 : $count;
                $first = $dt->modify('first day of this month')->modify("+{$months} months");
                $day = min($day ?? (int) $dt->format('j'), (int) $first->format('t'));
                return $first->format('Y-m-') . sprintf('%02d', $day) . $dt->format(' H:i:s');
        }
        return null;
    }

    /**
     * Day of the month a reminder is meant for. $stored (reminders.anchor_day) keeps the 31st across
     * short months; it is ignored when it does not fit $date, i.e. when the user chose another day.
     */
    public static function anchorDay(string $date, ?int $stored): int
    {
        $dt = new DateTimeImmutable($date, new DateTimeZone('UTC'));
        $day = (int) $dt->format('j');
        return $stored !== null && min($stored, (int) $dt->format('t')) === $day ? $stored : $day;
    }

    /**
     * New date for a recurring reminder whose current occurrence is over: the first occurrence that is
     * today or later, however many were missed. Null when the reminder must stay where it is.
     */
    public static function advance(string $date, string $recurrence, string $today, ?int $anchorDay = null): ?string
    {
        $after = self::ADVANCE_AFTER_DAYS[$recurrence] ?? null;
        if ($after === null || self::daysBetween($date, $today) <= $after) {
            return null;
        }
        // Always count from the original date, so 31 Jan gives 31 Mar even when February was missed.
        $count = 1;
        do {
            $next = self::nextDate($date, $recurrence, $count++, self::anchorDay($date, $anchorDay));
        } while (substr($next, 0, 10) < substr($today, 0, 10));
        return $next;
    }
}
