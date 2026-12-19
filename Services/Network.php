<?php

namespace Modules\InterlineBridge\Services;

use Illuminate\Support\Facades\Http;
use Modules\InterlineBridge\Support\Endpoint;
use Modules\InterlineBridge\Support\Meta;

/**
 * OUR NETWORK ON THE BRIDGE: FROM WHICH GATEWAYS WE CARRY PARTNER FREIGHT, AND WHERE TO.
 *
 * OUR NETWORK IS KEPT IN ONE PLACE. It is written on the Connection page of the Bridge: that is what the partners
 * see and what freight is left by. The site reads it there and takes freight by it - a copy kept by hand on the
 * site would go stale, and the partners would be promised airports the site never takes a piece for.
 *
 * It is read from the open pages of the Bridge - the same answers its public crew pages read: /api/public/board
 * gives the names of the members, /api/public/crew/<code> gives the gateways of one member and the airports it
 * flies on to. No key is needed and none is sent; whose page is ours the site knows from the key (GET /me).
 * Both pages are read once a day by the hourly run (and by "php artisan interline networks"); in the hours between
 * the hourly run reads our own page alone (refreshOurs - one open request). Kept in
 * storage/app/interlinebridge/network.json.
 *
 * EVERY HOUR (1.0.1). The network is changed on the Connection page at any moment - a gateway added, an airport
 * taken off - and the partners leave freight by it from that minute. Read once a day, the site went by yesterday's
 * network until somebody pressed "Read the network now"; so our own page is read every hour, before the hourly run
 * looks at the bookings.
 *
 * THE GIVE-BACK TIME. The same crew page names "giveback_hours" - after so many hours the Bridge takes a piece
 * the member claimed back when it was not delivered - and, for the pieces the member holds, the moment each one
 * goes back ("taken": id, "due"). A pilot is told a time by these, so both are kept with the reading, and both
 * are as fresh as the network: read every hour.
 */
class Network
{
    public const FILE = 'network.json';

    /** A reading older than this is made again. */
    public const REFRESH = 86400;

    /** A reading older than this is not used: the network may have been changed long ago. */
    public const MAX_AGE = 1209600;

    /**
     * Our own crew page is read again when its last reading is older than this (the hourly run asks; fifty
     * minutes, so that a run a little early is not sent away till the next hour).
     */
    public const REFRESH_OURS = 3000;

    /** No more times of pieces than this are kept from our crew page. */
    public const MAX_DUES = 400;

    public const MAX_MEMBERS = 60;

    protected ?array $memo = null;

    public function __construct(protected Settings $settings)
    {
    }

    /**
     * Our gateways: [gateway => [airports we carry freight to from there]] - the network the site takes freight
     * by, as the last reading of the Bridge gave it. Empty - there is no reading to go by (nothing read yet, the
     * reading is older than MAX_AGE, it was made for another key), or the Bridge holds no gateway of ours.
     * A gateway the Bridge holds with an empty list ("anywhere we can route") stays a gateway with no airport:
     * the site takes nothing there until the airports are named - "anywhere" names no flight a pilot could book.
     */
    public function ours(): array
    {
        $o = $this->mine();

        return $o === null ? [] : $o['gateways'];
    }

    /** Is there a reading of our network to go by. */
    public function known(): bool
    {
        return $this->mine() !== null;
    }

    /** The airports we carry freight to from this gateway (empty - not our gateway). */
    public function from(string $gateway): array
    {
        return $this->ours()[strtoupper($gateway)] ?? [];
    }

    /** The name a member goes by on the Bridge, or its code. */
    public function memberName(string $code): string
    {
        $code = strtoupper($code);
        $n = (string) ($this->snapshot()['names'][$code] ?? '');

        return $n !== '' ? $n : $code;
    }

    /**
     * Our give-back time on the Bridge, in hours, as our crew page named it at the last reading: after so many
     * hours the Bridge takes back a piece we claimed and did not deliver. Null - not known (there is no reading to
     * go by, the page did not say); 0 - the page said 0: the Bridge names no time for us.
     */
    public function giveback(): ?int
    {
        $o = $this->mine();

        return $o !== null && is_int($o['giveback']) ? $o['giveback'] : null;
    }

    /** When our own crew page was last read - unix time; 0 - there is no reading to go by. */
    public function oursAt(): int
    {
        $o = $this->mine();

        return $o === null ? 0 : (int) $o['at'];
    }

    /**
     * When the Bridge gives back a piece we hold, as our crew page named it at its last reading - unix time; null -
     * the page did not name this piece (or there is no reading to go by).
     */
    public function dueOf(string $shipmentId): ?int
    {
        $o = $this->mine();
        $t = $o === null ? null : ($o['due'][$shipmentId] ?? null);

        return is_int($t) ? $t : null;
    }

    /** When the names of the members and our network were last read together - unix time; 0 - never. */
    public function at(): int
    {
        return (int) ($this->snapshot()['at'] ?? 0);
    }

    /** The names of the members as last read: [code => name]. */
    public function names(): array
    {
        return (array) ($this->snapshot()['names'] ?? []);
    }

    /** The stored reading, or an empty one when it is missing, broken or too old. Never touches the network. */
    public function snapshot(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }
        $blank = ['at' => 0, 'names' => [], 'ours' => null];
        try {
            $f = $this->settings->path(self::FILE);
            clearstatcache(true, $f);
            if (!is_file($f) || filesize($f) > 2 * Endpoint::OPEN_MAX_BODY) {
                return $this->memo = $blank;
            }
            $j = json_decode((string) file_get_contents($f), true);
            if (!is_array($j) || !is_int($j['at'] ?? null) || !is_array($j['names'] ?? null)) {
                return $this->memo = $blank;
            }
            $age = time() - $j['at'];
            if ($age > self::MAX_AGE || $age < -3600) {
                return $this->memo = $blank;
            }

            return $this->memo = ['at' => $j['at'], 'names' => $this->cleanNames($j['names']), 'ours' => $this->cleanOurs($j['ours'] ?? null, $j['at'])];
        } catch (\Throwable $e) {
            return $this->memo = $blank;
        }
    }

    /** Is it time to read everything again - the names of the members and our page: nothing read yet, the reading is a day old, or it holds no network for the key in use. */
    public function due(): bool
    {
        $at = $this->at();

        return !$at || time() - $at >= self::REFRESH || $this->mine() === null;
    }

    /**
     * Is it time to read our own crew page again. Asked by every hourly run (and by a run after a page that has
     * just had a claim confirmed); with no reading to add to, the answer is no - that reading comes first (due).
     */
    public function oursDue(): bool
    {
        $o = $this->mine();

        return $o !== null && time() - (int) $o['at'] >= self::REFRESH_OURS;
    }

    /**
     * Read the names of the members and our own network from the open pages of the Bridge and store them.
     * Returns the number of members named, or null when nothing was stored: the connection is off or this is a
     * copy of the site, the Bridge has not said yet whose key this is, it did not answer in time, or its answer is
     * not our crew page (the old reading stays).
     * $deadline (microtime) - the hourly run gives the end of its own time: a Bridge that answers slowly must not
     * hold the hour. Out of time - null, the next run reads it.
     */
    public function refresh(?float $deadline = null): ?int
    {
        if (!$this->settings->on('enabled')) {
            return null;
        }
        try {
            $me = (string) $this->settings->member();
            if (!BridgeParse::isMember($me)) {
                return null;
            }
            if ($deadline !== null && microtime(true) + Endpoint::OPEN_TIMEOUT > $deadline) {
                return null;
            }
            $board = $this->fetch(Endpoint::OPEN.'/board');
            $list = is_array($board['members'] ?? null) ? $board['members'] : null;
            if ($list === null) {
                return null;
            }
            $names = [];
            foreach (array_slice($list, 0, self::MAX_MEMBERS) as $m) {
                $code = strtoupper(BridgeParse::str(is_array($m) ? ($m['code'] ?? null) : null));
                if (BridgeParse::isMember($code) && !isset($names[$code])) {
                    $names[$code] = BridgeParse::text(is_array($m) ? ($m['name'] ?? '') : '', 60);
                }
            }
            if ($deadline !== null && microtime(true) + Endpoint::OPEN_TIMEOUT > $deadline) {
                return null;
            }
            $ours = $this->readOurs($me);
            if ($ours === null) {
                /* our own page did not answer: the reading is not trusted, the old one stays */
                return null;
            }
            $at = time();
            $ours['at'] = $at;
            $this->store(['at' => $at, 'names' => $this->cleanNames($names), 'ours' => $ours]);

            return count($names);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Read our own crew page alone and put what it says - our gateways, our give-back time, the moment the Bridge
     * gives back each piece we hold - into the stored reading; the names of the members stay as they are. One
     * open request, no key. True - read and stored. Null - nothing changed: the connection is off or this is a
     * copy of the site, there is no reading to add to, the Bridge did not answer in time, or the answer is not
     * our crew page (another member's, or one without the network).
     */
    public function refreshOurs(?float $deadline = null): ?bool
    {
        if (!$this->settings->on('enabled')) {
            return null;
        }
        try {
            $this->memo = null;   // the file as it stands now: another run may have read everything meanwhile
            $snap = $this->snapshot();
            $me = (string) $this->settings->member();
            if ((int) $snap['at'] <= 0 || $this->mine() === null || !BridgeParse::isMember($me)) {
                return null;
            }
            if ($deadline !== null && microtime(true) + Endpoint::OPEN_TIMEOUT > $deadline) {
                return null;
            }
            $ours = $this->readOurs($me);
            if ($ours === null) {
                return null;
            }
            $ours['at'] = time();
            $this->store(['at' => (int) $snap['at'], 'names' => $snap['names'], 'ours' => $ours]);

            return true;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function forget(): void
    {
        $this->memo = null;
    }

    /**
     * One open page of the Bridge as it answers now, or null - for the first look at the real answers
     * (php artisan interline probe). No key is sent; nothing is stored. Nothing is read when the connection is off.
     */
    public function openPage(string $path): ?array
    {
        if (!$this->settings->on('enabled') || !preg_match('~^/api/public/[A-Za-z0-9/_\-]{1,60}\z~', $path)) {
            return null;
        }
        try {
            return $this->fetch($path);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /* ---------------------------------------------------------------- inside */

    /** Our part of the stored reading when it was made for the member the key in use belongs to; null otherwise. */
    protected function mine(): ?array
    {
        $snap = $this->snapshot();
        $o = $snap['ours'] ?? null;
        $me = (string) $this->settings->member();

        return (int) ($snap['at'] ?? 0) > 0 && is_array($o) && $me !== '' && $o['code'] === $me ? $o : null;
    }

    /**
     * Our crew page as it answers now: ['code', 'gateways', 'giveback', 'due'] - or null when it did not answer,
     * carries no network, or is the page of another member.
     */
    protected function readOurs(string $me): ?array
    {
        $crew = $this->fetch(Endpoint::OPEN.'/crew/'.rawurlencode($me));
        $gateways = BridgeParse::network($crew);
        $code = strtoupper(BridgeParse::str(is_array($crew) && is_array($crew['member'] ?? null) ? ($crew['member']['code'] ?? null) : null));
        if ($crew === null || $gateways === null || $code !== $me) {
            return null;
        }

        return ['code' => $me, 'gateways' => $gateways, 'giveback' => BridgeParse::giveback($crew), 'due' => $this->cleanDues(BridgeParse::dues($crew))];
    }

    /** Write the reading: a whole file or none (written beside and moved into place). */
    protected function store(array $snap): void
    {
        $f = $this->settings->path(self::FILE);
        if (!is_dir(dirname($f))) {
            @mkdir(dirname($f), 0775, true);
        }
        $tmp = $f.'.tmp'.bin2hex(random_bytes(4));
        $body = json_encode($snap, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        if (@file_put_contents($tmp, $body, LOCK_EX) === false) {
            throw new \RuntimeException('The reading of the network cannot be written.');
        }
        if (!@rename($tmp, $f)) {
            file_put_contents($f, $body, LOCK_EX);
            @unlink($tmp);
        }
        $this->memo = null;
    }

    /** Names as stored: codes and names checked once more (the file could have been edited). */
    protected function cleanNames($names): array
    {
        $out = [];
        foreach (is_array($names) ? array_slice($names, 0, self::MAX_MEMBERS, true) : [] as $code => $name) {
            $code = strtoupper(trim((string) $code));
            if (BridgeParse::isMember($code)) {
                $out[$code] = BridgeParse::text(is_string($name) ? $name : '', 60);
            }
        }
        ksort($out);

        return $out;
    }

    /** Our network as stored, checked once more: the code, the airports, the give-back time, the times of the pieces. */
    protected function cleanOurs($o, int $at): ?array
    {
        $code = is_array($o) ? strtoupper(trim((string) ($o['code'] ?? ''))) : '';
        if (!is_array($o) || !BridgeParse::isMember($code) || !is_array($o['gateways'] ?? null)) {
            return null;
        }
        /* our own page may have been read alone since (refreshOurs): never before the reading of everything, never
           ahead of the clock by more than that reading may be */
        $oursAt = is_int($o['at'] ?? null) && $o['at'] >= $at && $o['at'] <= time() + 3600 ? $o['at'] : $at;

        return [
            'code'     => $code,
            'gateways' => BridgeParse::network(['gateways' => $o['gateways']]) ?? [],
            'giveback' => BridgeParse::giveback(['giveback_hours' => $o['giveback'] ?? null]),
            'at'       => $oursAt,
            'due'      => $this->cleanDues($o['due'] ?? null),
        ];
    }

    /** The times of our pieces as stored: ids and times checked once more (the file could have been edited). */
    protected function cleanDues($dues): array
    {
        $out = [];
        foreach (is_array($dues) ? array_slice($dues, 0, self::MAX_DUES, true) : [] as $id => $t) {
            $id = (string) $id;
            if (BridgeParse::isId($id) && is_int($t) && $t >= 946684800 && $t <= 4102444800) {
                $out[$id] = $t;
            }
        }

        return $out;
    }

    /**
     * One open answer of the Bridge: an array or null. 200 only, no redirects, no key. Not longer than the limit:
     * the transfer is stopped at that size (BridgeApi::sink), which ends here as an exception the callers catch.
     */
    protected function fetch(string $path): ?array
    {
        $sink = BridgeApi::sink(Endpoint::OPEN_MAX_BODY);
        $r = Http::connectTimeout(Endpoint::CONNECT)->timeout(Endpoint::OPEN_TIMEOUT)->withoutRedirecting()->acceptJson()
            ->withHeaders(['User-Agent' => Endpoint::userAgent()])->withOptions(['sink' => $sink])->get(Endpoint::BASE.$path);
        if ($r->status() !== 200 || $sink->getSize() > Endpoint::OPEN_MAX_BODY) {
            return null;
        }
        $body = (string) $r->body();
        if ($body === '') {
            return null;
        }
        $j = json_decode($body, true);

        return is_array($j) ? $j : null;
    }
}
