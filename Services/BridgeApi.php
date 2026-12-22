<?php

namespace Modules\InterlineBridge\Services;

use GuzzleHttp\Psr7\DroppingStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Modules\InterlineBridge\Support\Endpoint;
use Modules\InterlineBridge\Support\Meta;

/**
 * THE INTERLINE BRIDGE API - THE ONLY DOOR FROM THE SITE TO THE BRIDGE THAT CARRIES THE KEY.
 *
 * The guide: https://bridge.pac-va.com/api-guide.html. Requests are described there; the answers are read by
 * BridgeParse - tolerantly and strictly at once.
 *
 * WHAT THIS CLASS GUARANTEES, whatever its caller does:
 *  - nothing is sent when the connection is switched off, there is no key or this is a copy of the site
 *    (Settings). A new Claim needs the switch "claim". Giving back or delivering a piece we already hold needs
 *    only the connection: switching a function off stops new commitments - the ones already made are still
 *    honoured;
 *  - nothing is WRITTEN to the Bridge until the Bridge itself has said whose key this is (GET /me names a
 *    member). The site acts on the Bridge under that name, and tells its own freight from the partners' by it;
 *  - a page of the site never waits for the Bridge: the callers run after the answer of the site and from the
 *    cron of phpVMS. Here: 3 s to connect, 8 s for an answer, no redirects, an answer of at most 2 MB - the
 *    transfer itself is stopped at that size, a longer answer is never read into memory;
 *  - the key travels in the Authorization header only, and only to the address written in Support\Endpoint. It
 *    is not logged, not put into an error text, not kept in this object;
 *  - every request leaves one line in storage/logs/interlinebridge.log: time, method, address, status, time
 *    taken. No request bodies (they carry pilot ids), no answer bodies.
 *
 * Never throws: the caller always gets a BridgeAnswer.
 */
class BridgeApi
{
    public const LOG_MAX = 1048576;

    /** Whose key it is, as the Bridge said, is asked again when the answer is older than this (a day). */
    public const ME_TTL = 86400;

    /** Requests made by this object (for tests and for the report of a run). */
    public int $calls = 0;

    /** Seconds this object waits for an answer; a run made right after a page asks for less (patience()). */
    protected ?int $wait = null;

    public function __construct(protected Settings $settings)
    {
    }

    /**
     * How long to wait for an answer, in seconds - never more than the time of Endpoint. Returns the value in
     * force, so that the caller can put it back.
     */
    public function patience(?int $seconds = null): int
    {
        $now = $this->wait ?? Endpoint::TIMEOUT;
        if ($seconds !== null) {
            $this->wait = max(1, min(Endpoint::TIMEOUT, $seconds));
        }

        return $now;
    }

    /** Can the site talk to the Bridge at all right now. */
    public function ready(): bool
    {
        return $this->settings->key() !== null;
    }

    /**
     * Our code on the Bridge, as the Bridge named it for the key in use: a code, '' (it answered and named none)
     * or null (not asked yet). Read from the disk - the Bridge is not asked here.
     */
    public function member(): ?string
    {
        return $this->settings->member();
    }

    /** Is it time to ask the Bridge again whose key this is (once a day; at once when it has never been asked). */
    public function meDue(): bool
    {
        $me = $this->settings->identity();

        return $me === null || time() - (int) $me['at'] >= self::ME_TTL;
    }

    /* ---------------------------------------------------------------- reading */

    public function me(): BridgeAnswer
    {
        $a = $this->request('GET', '/me');
        if ($a->ok()) {
            $this->settings->remember(BridgeParse::memberCode($a->data), BridgeParse::memberName($a->data));
            /* the Bridge knows the key: from now on it belongs to this site */
            $this->settings->bind();
        } elseif ($a->kind === BridgeAnswer::AUTH) {
            $this->settings->remember(null);
        }

        return $a;
    }

    /** Freight waiting at one gateway, or at all of them. */
    public function waiting(?string $gateway = null): BridgeAnswer
    {
        if ($gateway !== null && !BridgeParse::isIcao($gateway)) {
            return BridgeAnswer::off('not a gateway');
        }

        return $this->request('GET', '/shipments/waiting', null, $gateway !== null ? ['gateway' => $gateway] : []);
    }

    /** Pieces we have claimed and not delivered. */
    public function carrying(): BridgeAnswer
    {
        return $this->request('GET', '/shipments/carrying');
    }

    /**
     * The delivered feed: the pieces our airline carried and delivered, oldest first, from $since on (included) -
     * whoever pressed Delivered: the site, a pilot on the Bridge's page, the Bridge on a flight report.
     * {deliveries, next_since, more}; $limit - up to 500 (the Bridge gives 200 unless asked).
     */
    public function delivered(?int $since = null, int $limit = 200): BridgeAnswer
    {
        $q = ['limit' => max(1, min(500, $limit))];
        if ($since !== null) {
            $q['since'] = BridgeParse::iso($since);
        }

        return $this->request('GET', '/shipments/delivered', null, $q);
    }

    public function shipment(string $id): BridgeAnswer
    {
        if (!BridgeParse::isId($id)) {
            return BridgeAnswer::off('not a shipment id');
        }

        return $this->request('GET', '/shipments/'.rawurlencode($id));
    }

    /** Our network as the API gives it (the engine itself reads the open page of our airline: Network). */
    public function network(): BridgeAnswer
    {
        return $this->request('GET', '/network');
    }

    /* ---------------------------------------------------------------- writing */

    /** "We'll take it." Pilot and flight are optional on the Bridge; we send the pilot's id and the flight, never a name. */
    public function claim(string $id, ?string $pilot = null, ?string $flight = null): BridgeAnswer
    {
        return $this->act('claim', $id, 'claim', $this->who($pilot, $flight));
    }

    /** Give a claimed piece back. */
    public function release(string $id): BridgeAnswer
    {
        return $this->act('enabled', $id, 'release', null);
    }

    /** Delivered (the Bridge claims it first if nobody had). */
    public function deliver(string $id, ?string $pilot = null, ?string $flight = null): BridgeAnswer
    {
        return $this->act('enabled', $id, 'deliver', $this->who($pilot, $flight));
    }

    /* ---------------------------------------------------------------- inside */

    protected function act(string $switch, string $id, string $verb, ?array $body): BridgeAnswer
    {
        if (!$this->settings->on($switch)) {
            return BridgeAnswer::off($switch === 'claim' ? 'carrying partner freight is switched off' : 'the connection to the Bridge is switched off');
        }
        if (!BridgeParse::isId($id)) {
            return BridgeAnswer::off('not a shipment id');
        }
        if (($no = $this->unconfirmed()) !== null) {
            return $no;
        }

        return $this->request('POST', '/shipments/'.rawurlencode($id).'/'.$verb, $body);
    }

    /**
     * Null when the Bridge has said whose key this is; otherwise the answer the caller gets instead of its request.
     * The Bridge is asked when it is not known yet. Its own word comes back when it refused the key (401: the run
     * of the caller stops there - nothing else would pass either) or did not answer (try later); anything else -
     * nothing was sent, and why.
     */
    protected function unconfirmed(): ?BridgeAnswer
    {
        $me = $this->member();
        if ($me === null) {
            $a = $this->me();
            if (!$a->ok()) {
                return $a->kind === BridgeAnswer::AUTH || $a->retry() ? $a : BridgeAnswer::off('the Bridge has not confirmed the key yet');
            }
            $me = $this->member();
        }

        return $me === null || $me === '' ? BridgeAnswer::off('the answer of the Bridge does not say whose key this is') : null;
    }

    /** {pilot, flight} for claim and deliver: ids only, short and plain. Null - no body. */
    protected function who(?string $pilot, ?string $flight): ?array
    {
        $out = [];
        $pilot = strtoupper(trim((string) $pilot));
        $flight = strtoupper(trim((string) $flight));
        if (preg_match('/^[A-Z0-9]{2,12}\z/', $pilot)) {
            $out['pilot'] = $pilot;
        }
        if (preg_match('/^[A-Z0-9]{2,12}\z/', $flight)) {
            $out['flight'] = $flight;
        }

        return $out ?: null;
    }

    /**
     * Where the body of an answer is written: a stream that takes no byte past $max - which makes the transfer
     * itself stop there. Without it the whole answer would be read into memory first and measured afterwards.
     */
    public static function sink(int $max): DroppingStream
    {
        return new DroppingStream(Utils::streamFor(fopen('php://temp', 'w+b')), $max + 1);
    }

    /**
     * Does an answer that came with the status of a yes say no all the same: "ok" (or "success") is false, or
     * there is an "error" and no "ok": true beside it. The guide of the Bridge promises a 4xx status with every
     * error; this is for the day it does not keep the promise - a Claim or a Delivered that was refused must
     * never be taken for done.
     */
    protected static function saysNo(array $j): bool
    {
        if (array_is_list($j)) {
            return false;
        }
        foreach (['ok', 'success'] as $k) {
            if (array_key_exists($k, $j)) {
                return in_array($j[$k], [false, 0, 'false', '0', 'no'], true);
            }
        }

        return is_string($j['error'] ?? null) && trim($j['error']) !== '';
    }

    protected function request(string $method, string $path, ?array $json = null, array $query = []): BridgeAnswer
    {
        $key = $this->settings->key();
        if ($key === null) {
            return BridgeAnswer::off('the connection to the Bridge is switched off');
        }
        $t0 = microtime(true);
        $status = 0;
        $data = null;
        $error = '';
        $no = '';
        $sink = null;
        try {
            $this->calls++;
            $sink = self::sink(Endpoint::MAX_BODY);
            $req = Http::connectTimeout(min(Endpoint::CONNECT, $this->patience()))->timeout($this->patience())->withoutRedirecting()->acceptJson()
                ->withToken($key)->withHeaders(['User-Agent' => Endpoint::userAgent()])->withOptions(['sink' => $sink]);
            $url = Endpoint::BASE.Endpoint::PREFIX.$path;
            if ($method === 'GET') {
                $r = $req->get($url, $query);
            } elseif ($json !== null) {
                $r = $req->asJson()->post($url, $json);
            } else {
                $r = $req->send('POST', $url);
            }
            $status = (int) $r->status();
            $body = $sink->getSize() > Endpoint::MAX_BODY ? null : (string) $r->body();
            if ($body === null) {
                $status = 0;
                $error = 'the answer is too long';
            } elseif ($body !== '') {
                $j = json_decode($body, true);
                if (is_array($j)) {
                    $data = $j;
                    if ($status >= 400) {
                        $error = BridgeParse::text($j['error'] ?? '', 120);
                    } elseif ($status >= 200 && $status < 300 && self::saysNo($j)) {
                        $no = BridgeParse::text($j['error'] ?? '', 120);
                        $no = $no !== '' ? $no : 'the Bridge said no';
                    }
                } elseif ($status >= 200 && $status < 300 && $method === 'GET') {
                    /* a reading that is not JSON is not an answer of the API */
                    $status = 0;
                    $error = 'the answer is not JSON';
                }
            }
        } catch (\Throwable $e) {
            $status = 0;
            /* the class of the failure and the number of the cURL error (28 - no answer in time, 6 - the name of the
               Bridge is not found, 7 - no connection, 35 and 60 - the secure connection or its certificate), never
               the message itself: the message of an HTTP exception may quote the request */
            $error = 'no answer ('.class_basename($e).(preg_match('/cURL error (\d{1,3})\b/', $e->getMessage(), $m) ? ', cURL error '.$m[1] : '').')';
            try {
                if ($sink !== null && $sink->getSize() > Endpoint::MAX_BODY) {
                    $error = 'the answer is too long';   // the transfer was stopped at the limit
                }
            } catch (\Throwable $x) {
                /* the first reason stays */
            }
        }
        unset($key);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $kind = BridgeAnswer::kindOf($status);
        if ($kind === BridgeAnswer::OK && $no !== '') {
            /* the status of a yes around an answer that says no: it is a no */
            $kind = BridgeAnswer::REFUSED;
            $error = $no;
        }
        if ($kind === BridgeAnswer::AUTH) {
            $this->settings->remember(null);
        }
        $this->log($method, $path.($query ? '?'.http_build_query($query) : ''), $status, $kind, $ms, $error);

        return new BridgeAnswer($kind, $status, $data, $error !== '' ? $error : ($kind === BridgeAnswer::OK ? '' : 'HTTP '.$status), $ms);
    }

    /**
     * The last line of the request log - when the site last asked the Bridge for something and what came of it
     * (time, method, address, status, time taken). Null - nothing was asked yet. For the status only: the id of
     * a shipment in the address is not repeated there (the log itself keeps it).
     */
    public function lastRequest(): ?string
    {
        try {
            $f = storage_path('logs/'.Meta::LOG_FILE);
            clearstatcache(true, $f);
            if (!is_file($f) || ($size = (int) filesize($f)) === 0) {
                return null;
            }
            $tail = (string) file_get_contents($f, false, null, max(0, $size - 600));
            $lines = array_values(array_filter(array_map('trim', explode("\n", $tail)), fn ($l) => $l !== ''));
            $last = $lines ? (string) end($lines) : '';

            if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z [A-Z]{3,6} \//', $last)) {
                return null;
            }
            $last = (string) preg_replace('~ /shipments/(?!(?:waiting|carrying)(?:[ ?]|$))[^/ ?]+~', ' /shipments/{id}', $last, 1);

            return substr((string) preg_replace('/[^\x20-\x7E]/', '?', $last), 0, 200);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** One line a request. The file is the module's alone; when it grows over 1 MB its older half is dropped. */
    protected function log(string $method, string $path, int $status, string $kind, int $ms, string $error): void
    {
        try {
            $f = storage_path('logs/'.Meta::LOG_FILE);
            if (is_file($f) && filesize($f) > self::LOG_MAX) {
                $tail = (string) file_get_contents($f, false, null, (int) (self::LOG_MAX / 2));
                $cut = strpos($tail, "\n");
                file_put_contents($f, $cut === false ? '' : substr($tail, $cut + 1), LOCK_EX);
            }
            $line = gmdate('Y-m-d\TH:i:s\Z').' '.$method.' '.preg_replace('/[^\x20-\x7E]/', '?', $path).' '.$status.' '.$kind.' '.$ms.'ms'
                .($error !== '' ? ' | '.preg_replace('/[^\x20-\x7E]/', '?', $error) : '')."\n";
            file_put_contents($f, $line, FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            /* the log is not worth a failed request */
        }
    }
}
