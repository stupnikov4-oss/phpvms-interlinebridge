<?php

namespace Modules\InterlineBridge\Support;

/**
 * A REPORT THAT ENDED AT AN ALTERNATE (1.0.4).
 *
 * When phpVMS handles a diversion itself (Admin > Settings > "Handle diversions"), it closes the report on the airport
 * of the landing and takes the flight off the report. The freight was on board all the same - so the module has to
 * know such a report for what it is.
 *
 * A diversion is known from the programs only, never by a guess:
 *   1. vmsACARS sent the report field "diversion-airport" and the report is closed on that airport;
 *   2. the note of phpVMS "DIVERTED FROM X TO Y", with the planned arrival kept as the alternate of the report.
 * Where the report was going: the airport the note names, else the alternate of the report, else the note of
 * Disposable Special "DIVERTED (X > Y)".
 */
final class Diversion
{
    /** The slug of the report field vmsACARS sends. */
    public const FIELD = 'diversion-airport';

    public static function up($v): string
    {
        return strtoupper(trim((string) $v));
    }

    /** $r: arr_airport_id, alt_airport_id, notes of a report; $field: the value of its "diversion-airport" field. */
    public static function is(object $r, ?string $field): bool
    {
        $arr = self::up($r->arr_airport_id ?? '');
        if ($arr === '') {
            return false;
        }
        if (self::up($field) === $arr) {
            return true;
        }

        return stripos((string) ($r->notes ?? ''), 'DIVERTED FROM ') !== false && self::up($r->alt_airport_id ?? '') !== '';
    }

    /** Where the report was going before it diverted; null - it is not a diversion, or the report does not say. */
    public static function planned(object $r, ?string $field): ?string
    {
        if (!self::is($r, $field)) {
            return null;
        }
        $arr = self::up($r->arr_airport_id ?? '');
        $notes = (string) ($r->notes ?? '');
        if (preg_match('/DIVERTED FROM ([A-Z0-9]{3,5}) TO [A-Z0-9]{3,5}/i', $notes, $m) && self::up($m[1]) !== $arr) {
            return self::up($m[1]);
        }
        $alt = self::up($r->alt_airport_id ?? '');
        if ($alt !== '' && $alt !== $arr) {
            return $alt;
        }
        if (preg_match('/DIVERTED \(([A-Z0-9]{3,5}) > [A-Z0-9]{3,5}\)/i', $notes, $m) && self::up($m[1]) !== $arr) {
            return self::up($m[1]);
        }

        return null;
    }
}
