<?php

namespace Modules\InterlineBridge\Services;

use Carbon\Carbon;

/**
 * READING WHAT THE BRIDGE SAYS.
 *
 * The Bridge's API guide describes the requests, but of the answers it shows only one (the delivered feed).
 * So the answers are read tolerantly - the list of pieces is looked for under the names the Bridge uses on its
 * open pages and in its guide - and strictly: every value is somebody else's text and is checked and cleaned
 * here before the site stores or shows it. A piece without a usable id, gateway or destination is not a piece.
 *
 * THE REAL SHAPES ARE KNOWN SINCE 13.12.2026 - the keeper of the Bridge sent an example of every answer (the
 * examples are kept with the tests): GET /me - {member: {code, name, site}}; a list - {shipments: [...]};
 * a piece - id, from_va, ref, gateway, dest, dest_name, description, lb, pcs, shc, shipper, consignee, note,
 * arrived_flight, handed_at, status (waiting, claimed, delivered), carrier_va, carrier_pilot, carrier_flight,
 * claimed_at, delivered_at ... - a value not set is an empty string; a claim, a release, a delivery and one piece
 * asked for - {shipment, history}; an error - {error} under a 4xx status. Weights are pounds, times UTC.
 * (Handing freight of our own over to the Bridge is not part of this module, so those answers are not read here.)
 * The tolerant reading stays: the day an answer changes its shape, the site still reads it or refuses to act on it.
 *
 * Nothing here talks to the network or to the database.
 */
class BridgeParse
{
    public const LB_KG = 0.45359237;

    /** Names under which an answer may carry its list of pieces. */
    public const LIST_KEYS = ['shipments', 'pieces', 'waiting', 'carrying', 'sent', 'deliveries', 'items', 'results', 'data'];

    public const MAX_ITEMS = 500;

    /** How the delivered feed says a delivery came about (the API guide of the Bridge). */
    public const CONFIRMED_BY = ['flight_report', 'api', 'manual', 'unknown'];

    /** The longest give-back time the site believes: a year of hours. */
    public const GIVEBACK_MAX = 8760;

    /** What the Bridge calls the states of a piece -> what the site calls them. */
    public const STATUS = [
        'waiting' => 'waiting', 'open' => 'waiting', 'available' => 'waiting', 'handed' => 'waiting', 'handed_over' => 'waiting',
        'claimed' => 'claimed', 'taken' => 'claimed', 'carrying' => 'claimed', 'in_transit' => 'claimed',
        'delivered' => 'delivered', 'done' => 'delivered',
        'withdrawn' => 'withdrawn', 'removed' => 'withdrawn',
        'expired' => 'expired', 'dropped' => 'expired',
    ];

    /**
     * The list of pieces of an answer, each one normalised. Null - the answer is not a list of pieces at all
     * (so "the Bridge shows nothing" and "we could not read the Bridge" are never mixed up).
     *
     * @return array<int, array>|null
     */
    public static function pieces(?array $data, ?string $prefer = null): ?array
    {
        $raw = self::rawList($data, $prefer);
        if ($raw === null) {
            return null;
        }
        $out = [];
        foreach (array_slice($raw, 0, self::MAX_ITEMS) as $x) {
            if ($p = self::piece($x)) {
                $out[] = $p;
            }
        }

        return $out;
    }

    /**
     * The raw list inside an answer, or null when there is none. The list is the answer itself, or stands under
     * one of the names of LIST_KEYS - as it is, or grouped (by gateway, by member: an object whose every value is
     * a list of pieces; the groups are laid end to end) - or one level down, under "data".
     */
    public static function rawList(?array $data, ?string $prefer = null, bool $inner = false): ?array
    {
        if ($data === null) {
            return null;
        }
        if (array_is_list($data)) {
            return self::listOfRows($data) ? $data : null;
        }
        $keys = self::LIST_KEYS;
        if ($prefer !== null) {
            array_unshift($keys, $prefer);
        }
        foreach ($keys as $k) {
            if (!isset($data[$k]) || !is_array($data[$k])) {
                continue;
            }
            if (array_is_list($data[$k])) {
                if (self::listOfRows($data[$k])) {
                    return $data[$k];
                }
                continue;
            }
            if (($flat = self::groups($data[$k])) !== null) {
                return $flat;
            }
        }
        if (!$inner && is_array($data['data'] ?? null) && !array_is_list($data['data'])) {
            return self::rawList($data['data'], $prefer, true);
        }

        return self::groups($data);
    }

    /** An object whose every value is a list of rows -> the rows of all of them, one list. Anything else - null. */
    protected static function groups(array $obj): ?array
    {
        if ($obj === [] || array_is_list($obj)) {
            return null;
        }
        $out = [];
        foreach ($obj as $list) {
            if (!is_array($list) || !array_is_list($list) || !self::listOfRows($list)) {
                return null;
            }
            foreach ($list as $row) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /** A list whose members are all objects (an empty list counts). */
    protected static function listOfRows(array $list): bool
    {
        foreach ($list as $x) {
            if (!is_array($x) || ($x !== [] && array_is_list($x))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Why a member of a list is not a usable piece; '' - it is one. The one place that decides it: piece() asks
     * here, and so does the first look at the real answers of the Bridge (php artisan interline probe).
     */
    public static function whyNot($x): string
    {
        if (!is_array($x) || ($x !== [] && array_is_list($x))) {
            return 'not an object';
        }
        if (!self::isId(self::str($x['id'] ?? ($x['shipment_id'] ?? null)))) {
            return 'no usable id';
        }
        $gw = strtoupper(self::str($x['gateway'] ?? ($x['departure'] ?? null)));
        $dest = strtoupper(self::str($x['dest'] ?? ($x['arrival'] ?? null)));
        if (!self::isIcao($gw)) {
            return 'no usable gateway';
        }
        if (!self::isIcao($dest)) {
            return 'no usable destination';
        }

        return $gw === $dest ? 'the gateway is the destination' : '';
    }

    /** One piece: only the fields the site uses, checked and cleaned. Null - not a usable piece. */
    public static function piece($x): ?array
    {
        if (self::whyNot($x) !== '') {
            return null;
        }
        $id = self::str($x['id'] ?? ($x['shipment_id'] ?? null));
        $gw = strtoupper(self::str($x['gateway'] ?? ($x['departure'] ?? null)));
        $dest = strtoupper(self::str($x['dest'] ?? ($x['arrival'] ?? null)));

        $shc = [];
        foreach (is_array($x['shc'] ?? null) ? array_slice($x['shc'], 0, 8) : [] as $c) {
            $c = is_string($c) ? strtoupper(trim($c)) : '';
            if (preg_match('/^[A-Z]{3}\z/', $c) && !in_array($c, $shc, true) && count($shc) < 4) {
                $shc[] = $c;
            }
        }

        /* weight: "lb", or "weight" with "weight_unit" (the delivered feed says it this way) */
        $lb = null;
        if (is_numeric($x['lb'] ?? null)) {
            $lb = (float) $x['lb'];
        } elseif (is_numeric($x['weight'] ?? null)) {
            $unit = strtolower(self::str($x['weight_unit'] ?? 'lb'));
            $lb = $unit === 'kg' ? (float) $x['weight'] / self::LB_KG : (float) $x['weight'];
        }
        $lb = $lb === null ? 0 : (int) round(max(0.0, min(2000000.0, $lb)));
        $pcs = is_numeric($x['pcs'] ?? null) ? max(1, min(100000, (int) $x['pcs'])) : 1;

        $status = self::STATUS[self::word($x['status'] ?? null)] ?? '';
        if ($status === '' && ($x['delivered'] ?? null) === true) {
            $status = 'delivered';
        }

        $from = strtoupper(self::str($x['from_va'] ?? null));
        $carrier = strtoupper(self::str($x['carrier_va'] ?? ($x['claimed_by'] ?? ($x['carrier'] ?? null))));
        $ref = self::str($x['ref'] ?? null);

        return [
            'id'        => $id,
            'ref'       => self::isRef($ref) ? $ref : '',
            'from'      => self::isMember($from) ? $from : '',
            'carrier'   => self::isMember($carrier) ? $carrier : '',
            'gw'        => $gw,
            'dest'      => $dest,
            'dest_name' => self::text($x['dest_name'] ?? '', 60),
            'what'      => self::text($x['description'] ?? '', 120),
            'note'      => self::text($x['note'] ?? '', 160),
            'shipper'   => self::text($x['shipper'] ?? '', 80),
            'consignee' => self::text($x['consignee'] ?? '', 80),
            'shc'       => $shc,
            'lb'        => $lb,
            'kg'        => (int) round($lb * self::LB_KG),
            'pcs'       => $pcs,
            'status'    => $status,
            'handed'    => self::ts($x['handed_at'] ?? null),
            'claimed'   => self::ts($x['claimed_at'] ?? null),
            'delivered' => self::ts($x['delivered_at'] ?? null),
            'due'       => self::ts($x['due'] ?? null),
            /* 1.0.3: who took it and on which flight, as a person typed it on the Bridge (the delivered feed says
               "pilot_id" and "flight"), and how the delivery came about (flight_report, api, manual, unknown) */
            'pilot'     => self::label($x['pilot_id'] ?? ($x['pilot'] ?? null)),
            'flight'    => self::label($x['flight'] ?? null),
            'confirmed' => in_array($cb = strtolower(self::str($x['confirmed_by'] ?? null)), self::CONFIRMED_BY, true) ? $cb : '',
        ];
    }

    /** One shipment asked by its id (GET /shipments/{id}): the piece itself or the piece under "shipment". */
    public static function one(?array $data): ?array
    {
        $raw = self::rawOne($data);

        return $raw === null ? null : self::piece($raw);
    }

    /** The object of such an answer that is the piece, as the Bridge gave it; null - there is none. */
    public static function rawOne(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }
        foreach (['shipment', 'piece', 'data'] as $k) {
            if (isset($data[$k]) && is_array($data[$k]) && self::whyNot($data[$k]) === '') {
                return $data[$k];
            }
        }

        return self::whyNot($data) === '' ? $data : null;
    }

    /**
     * The Bridge's word for the state of a piece as one plain lower-case word ("In transit", "in-transit" and
     * "in_transit" are the same word). '(none)' - no word given; '(odd)' - not a plain word, and never shown.
     */
    public static function word($v): string
    {
        if ($v === null || $v === '') {
            return '(none)';
        }
        $s = (string) preg_replace('/[\s\-]+/', '_', strtolower(self::str($v)));

        return preg_match('/^[a-z][a-z0-9_]{0,23}\z/', $s) ? $s : '(odd)';
    }

    /**
     * What the site could make of a list of pieces - numbers, and the Bridge's own words for the state of a
     * piece; nothing else of the answer. For the first look at the real answers (php artisan interline probe).
     * Null - the answer holds no list.
     *
     *   members  how many the list holds          pieces  how many of them the site can use
     *   why      [reason => how many] for the others
     *   status   [word => [how many, does the site know the word]]
     *   weight   [given, read]                    times   [field => [given, read]]
     *   first    the id of the first usable piece, or null
     */
    public static function census(?array $data, ?string $prefer = null): ?array
    {
        $raw = self::rawList($data, $prefer);
        if ($raw === null) {
            return null;
        }
        $out = ['members' => count($raw), 'pieces' => 0, 'why' => [], 'status' => [], 'weight' => [0, 0], 'times' => [], 'first' => null];
        foreach (array_slice($raw, 0, self::MAX_ITEMS) as $x) {
            if (($why = self::whyNot($x)) !== '') {
                $out['why'][$why] = ($out['why'][$why] ?? 0) + 1;
                continue;
            }
            $p = self::piece($x);
            $out['pieces']++;
            $out['first'] ??= $p['id'];
            $word = self::word($x['status'] ?? null);
            $out['status'][$word] ??= [0, true];
            $out['status'][$word][0]++;
            $out['status'][$word][1] = $out['status'][$word][1] && $p['status'] !== '';
            if (array_key_exists('lb', $x) || array_key_exists('weight', $x)) {
                $out['weight'][0]++;
                $out['weight'][1] += $p['lb'] > 0 ? 1 : 0;
            }
            foreach (['handed_at' => 'handed', 'claimed_at' => 'claimed', 'delivered_at' => 'delivered', 'due' => 'due'] as $field => $k) {
                if (($x[$field] ?? null) !== null && $x[$field] !== '') {
                    $out['times'][$field] ??= [0, 0];
                    $out['times'][$field][0]++;
                    $out['times'][$field][1] += $p[$k] !== null ? 1 : 0;
                }
            }
        }
        ksort($out['why']);
        ksort($out['status']);

        return $out;
    }

    /** The member code a key belongs to (GET /me), or '' when the answer does not say it. */
    public static function memberCode(?array $data): string
    {
        if ($data === null) {
            return '';
        }
        $tries = [$data['code'] ?? null];
        foreach (['member', 'airline', 'va', 'me'] as $k) {
            if (is_array($data[$k] ?? null)) {
                $tries[] = $data[$k]['code'] ?? null;
            } elseif ($k !== 'me') {
                $tries[] = $data[$k] ?? null;
            }
        }
        foreach ($tries as $t) {
            $c = strtoupper(self::str($t));
            if (self::isMember($c)) {
                return $c;
            }
        }

        return '';
    }

    /** The name the member of a key goes by on the Bridge (GET /me), or '' when the answer does not say it. */
    public static function memberName(?array $data): string
    {
        if ($data === null) {
            return '';
        }
        foreach (['member', 'airline', 'va', 'me'] as $k) {
            if (is_array($data[$k] ?? null) && ($n = self::text($data[$k]['name'] ?? '', 60)) !== '') {
                return $n;
            }
        }

        return self::text($data['name'] ?? '', 60);
    }

    /**
     * A network as the Bridge holds it: [gateway => [airports]], or null when unreadable.
     * An empty list is kept as it is: on the Bridge it means "anywhere we can route".
     * Two shapes (seen on the real Bridge, 13.12.2026): GET /network wraps it - {"network": {"gateways": {...}}};
     * the open crew page gives {"gateways": {...}} at the top.
     */
    public static function network(?array $data): ?array
    {
        $g = is_array($data['gateways'] ?? null) ? $data['gateways'] : null;
        if ($g === null && is_array($data['network'] ?? null) && is_array($data['network']['gateways'] ?? null)) {
            $g = $data['network']['gateways'];
        }
        if ($g === null) {
            return null;
        }
        $out = [];
        foreach (array_slice($g, 0, 60, true) as $gw => $list) {
            $gw = strtoupper(self::str($gw));
            if (!self::isIcao($gw) || !is_array($list)) {
                continue;
            }
            $out[$gw] = [];
            foreach (array_slice($list, 0, 200) as $a) {
                $a = strtoupper(self::str($a));
                if (self::isIcao($a) && $a !== $gw && !in_array($a, $out[$gw], true)) {
                    $out[$gw][] = $a;
                }
            }
        }

        return $out;
    }

    /**
     * The give-back time of a member as its open crew page names it ("giveback_hours" - a whole number on the real
     * Bridge, 13.12.2026): after so many hours the Bridge takes a claimed piece back when it was not delivered. The
     * member sets it on its Connection page ("Give back if not delivered in": Never, 24, 48, 72 hours, 5 or 7 days).
     * Returns the hours, 1 to GIVEBACK_MAX; 0 - the page says 0: no time is named; null - the page does not say it,
     * or says something that is not a number of hours. A number out of range is not cut down to fit: a time made up
     * here would be told to a pilot as a promise.
     */
    public static function giveback(?array $data): ?int
    {
        $v = $data['giveback_hours'] ?? null;
        if (is_string($v) && preg_match('/^\d{1,5}\z/', trim($v))) {
            $v = (int) trim($v);
        } elseif (is_float($v) && $v === floor($v) && abs($v) <= self::GIVEBACK_MAX) {
            $v = (int) $v;
        }

        return is_int($v) && $v >= 0 && $v <= self::GIVEBACK_MAX ? $v : null;
    }

    /**
     * When the Bridge gives back the pieces a member holds, as its open crew page names it: the list "taken", each
     * piece with its "id" and its "due" (seen on the real Bridge 11.12.2026: two pieces claimed at 05:02 with a
     * give-back time of 120 hours - "due" 16.12 05:02). Returns [shipment id => unix time] of what can be read;
     * a page without the list, or a piece without a time, gives nothing. The pilot id the list also carries is not
     * read.
     */
    public static function dues(?array $data): array
    {
        $out = [];
        foreach (is_array($data['taken'] ?? null) ? array_slice($data['taken'], 0, self::MAX_ITEMS) : [] as $x) {
            $id = is_array($x) ? self::str($x['id'] ?? null) : '';
            $due = is_array($x) ? self::ts($x['due'] ?? null) : null;
            if ($due !== null && self::isId($id)) {
                $out[$id] = $due;
            }
        }

        return $out;
    }

    /**
     * The names and types of an answer, without its values - for the first look at the real answers of the
     * Bridge (php artisan interline probe). Lists show their first member and their length.
     */
    public static function shape($v, int $depth = 0)
    {
        if (is_array($v)) {
            if ($depth >= 4) {
                return array_is_list($v) ? 'list('.count($v).')' : 'object';
            }
            if (array_is_list($v)) {
                return ['list('.count($v).')' => $v ? self::shape($v[0], $depth + 1) : null];
            }
            $out = [];
            foreach (array_slice($v, 0, 40, true) as $k => $x) {
                $name = is_string($k) && preg_match('/^[A-Za-z0-9_\-]{1,40}\z/', $k) ? $k : '(key)';
                $out[$name] = self::shape($x, $depth + 1);
            }

            return $out;
        }

        return match (true) {
            is_string($v) => 'string',
            is_int($v) => 'int',
            is_float($v) => 'float',
            is_bool($v) => 'bool',
            $v === null => 'null',
            default => 'other',
        };
    }

    /**
     * Does a text mark what it stands on as a test: it begins with the word TEST, in capitals ("TEST lot",
     * "TEST - do not claim", "TEST7"). Capitals on purpose: "Test kits" and "Testing equipment" are freight.
     */
    public static function saysTest(string $s): bool
    {
        return preg_match('/^\s*TEST(?![A-Za-z])/', $s) === 1;
    }

    /**
     * Is a piece (as piece() gives it) left on the Bridge for trying the calls and not as freight: its description,
     * its reference or its note begins with the word TEST. The keeper of the Bridge, 13.12.2026: the calls are
     * tried on the live Bridge with TEST lots. The freight of the site never takes one - no pilot gets a "TEST" lot.
     */
    public static function isTest(array $p): bool
    {
        return self::saysTest((string) ($p['what'] ?? '')) || self::saysTest((string) ($p['ref'] ?? '')) || self::saysTest((string) ($p['note'] ?? ''));
    }

    public static function isIcao(string $s): bool
    {
        return preg_match('/^[A-Z0-9]{3,4}\z/', $s) === 1;
    }

    /** A shipment id of the Bridge: letters, digits, ". - _", up to 80 - safe inside an address. */
    public static function isId(string $s): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-]{0,79}\z/', $s) === 1;
    }

    /** A reference as the Bridge takes it: 1-40 letters, digits, ". - _". */
    public static function isRef(string $s): bool
    {
        return preg_match('/^[A-Za-z0-9._\-]{1,40}\z/', $s) === 1;
    }

    public static function isMember(string $s): bool
    {
        return preg_match('/^[A-Z0-9]{2,6}\z/', $s) === 1;
    }

    /** Somebody else's value as a short string: a number or a string - yes, a list or an object - empty. */
    public static function str($v): string
    {
        return is_string($v) || is_int($v) || is_float($v) ? trim((string) $v) : '';
    }

    /** Somebody else's text: real UTF-8 only, no control or invisible characters, one line, no longer than $max. */
    public static function text($v, int $max): string
    {
        if (!is_string($v) || $v === '' || !mb_check_encoding($v, 'UTF-8')) {
            return '';
        }
        $s = mb_strcut($v, 0, 2000, 'UTF-8');
        $s = trim((string) preg_replace('/[\p{C}\p{Z}]+/u', ' ', $s));

        return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max - 1))."\u{2026}" : $s;
    }

    /** A pilot ID or a flight as a person typed it on the Bridge: a number or one short line of text; empty - none. */
    public static function label($v): string
    {
        return self::text(is_int($v) ? (string) $v : $v, 40);
    }

    /** A time of the Bridge (ISO 8601; no zone means UTC) -> unix seconds or null. Words like "now" are not read. */
    public static function ts($v): ?int
    {
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d{1,9})?)?(Z|[+-]\d{2}:?\d{2})?\z/', $v)) {
            return null;
        }
        try {
            $t = Carbon::parse($v, 'UTC')->getTimestamp();
        } catch (\Throwable $e) {
            return null;
        }

        return $t >= 946684800 && $t <= 4102444800 ? $t : null;
    }

    public static function iso(?int $ts): ?string
    {
        return $ts ? gmdate('Y-m-d\TH:i:s\Z', $ts) : null;
    }
}
