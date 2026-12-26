<?php

namespace Modules\InterlineBridge\Services;

use Modules\InterlineBridge\Support\Meta;

/**
 * INTERLINE BRIDGE: THE SWITCHES, THE CHOICES OF THE ADMINISTRATOR AND THE KEY.
 *
 * Everything the site may do on the Bridge is switched here, and everything is OFF until an administrator turns
 * it on:
 *
 *   enabled   the connection to the Bridge - the master switch of everything that talks to it. Off - not one
 *             request leaves the site, whatever "claim" says;
 *   claim     partner freight is taken (Claim) at the booking. Off - nothing new is taken; what pilots already
 *             carry is still delivered or given back while the connection is on.
 * Reading (who we are, our network, what waits at our gateways, what we carry) needs only "enabled".
 *
 * The choices:
 *   airlines  the ICAO codes of the airlines of the site whose flights carry partner freight; none - every airline;
 *   flights   "cargo" - cargo flights only (the flight types of phpVMS: F, H, A, M, Q, R, L); "all" - every flight
 *             whose aircraft has a cargo hold (a cargo fare, or the cargo capacity of the subfleet);
 *   share     percent of the cargo capacity of the aircraft partner freight may take on one flight.
 *
 * What the pages show (it talks to nobody, so it holds with the connection off and on a copy of the site too):
 *   pilot_interface  full (the existing pages and blocks), summary (confirmed reserved weight and fly-by time), or
 *                    background (no pilot freight interface). This setting never changes freight processing.
 *   names     the page of the pilots names the pilot beside the freight the airline carries and has delivered -
 *             his pilot ID and his name the way phpVMS shows it to other pilots. Off - the flight is named,
 *             never a pilot.
 *
 * THE FILES, ALL OUTSIDE THE WEB FOLDER (storage/app/interlinebridge):
 *   settings.json  the switches and the choices. No secret in it - it may be read and copied;
 *   api.key        the API key, one line. Written by the administrator's page or by the command
 *                  `php artisan interline key`; this class never prints it, never logs it and never puts it into
 *                  an exception. The line may also be put there by hand: a byte order mark, two bytes a letter,
 *                  spaces and line ends around the key are read past;
 *   key.json       the address of the site the key was stored on (a mark of the key, never the key);
 *   me.json        whose key it is, as the Bridge said (GET /me): the code and the name of our airline there.
 *
 * A COPY OF THE SITE NEVER TALKS TO THE BRIDGE. A key is stored for the site it was pasted on (the address of
 * the site, APP_URL). Somebody copies the whole site to another address to try things out - files, database and
 * all: there the connection reads "off" and the key reads "none", so a booking removed on the copy can never give
 * back the freight a pilot of the real site carries. The real site moved to a new address - the administrator
 * pastes the key again, there.
 *
 * No file, a broken file, an unknown value - the answer is always the safe one: off.
 */
class Settings
{
    public const FILE = 'settings.json';

    public const KEY_FILE = 'api.key';

    public const BOUND_FILE = 'key.json';

    public const ME_FILE = 'me.json';

    /** When the hourly cron of phpVMS last reached the module: {hourly: unix time}. */
    public const CLOCK_FILE = 'clock.json';

    /**
     * A key of the Bridge: "ib_" and 8 to 200 visible characters - no spaces, no line ends, nothing outside ASCII.
     * The guide of the Bridge shows the beginning of a key and says nothing about the rest, so the rest is not
     * narrowed down here: whatever it is made of, it travels in one header line and is safe there without spaces
     * and control characters. Anything else is not a key.
     */
    public const KEY_PATTERN = '/^ib_[\x21-\x7E]{8,200}\z/';

    /** A key file is one short line; saved two bytes a letter it is twice as long. */
    public const KEY_FILE_MAX = 1000;

    public const SWITCHES = ['enabled', 'claim'];

    /** What the pages show, as the administrator chose: off until he turns it on. */
    public const SHOWS = ['names'];

    public const FLIGHTS = ['cargo', 'all'];

    public const PILOT_FULL = 'full';

    public const PILOT_SUMMARY = 'summary';

    public const PILOT_BACKGROUND = 'background';

    public const PILOT_INTERFACES = [self::PILOT_FULL, self::PILOT_SUMMARY, self::PILOT_BACKGROUND];

    /** Numbers an administrator may change, with [default, min, max]. */
    public const LIMITS = [
        'share' => [75, 10, 100],   // percent of the aircraft's cargo capacity partner freight may take on one flight (1.0.3: 75, was 50)
    ];

    public const MAX_AIRLINES = 50;

    protected ?array $memo = null;

    /** The values as the engine uses them. Never throws. */
    public function all(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }
        $out = ['copy' => $this->isCopy(), 'file' => false];
        foreach (self::SWITCHES as $k) {
            $out[$k] = false;
        }
        foreach (self::SHOWS as $k) {
            $out[$k] = false;
        }
        foreach (self::LIMITS as $k => [$def]) {
            $out[$k] = $def;
        }
        $out['airlines'] = [];
        $out['flights'] = 'cargo';
        $out['pilot_interface'] = self::PILOT_FULL;

        try {
            $j = $this->readJson(self::FILE);
            if (is_array($j)) {
                $out['file'] = true;
                foreach (self::SWITCHES as $k) {
                    $out[$k] = ($j[$k] ?? false) === true;
                }
                foreach (self::SHOWS as $k) {
                    $out[$k] = ($j[$k] ?? false) === true;
                }
                foreach (self::LIMITS as $k => [$def, $min, $max]) {
                    if (isset($j[$k]) && is_int($j[$k])) {
                        $out[$k] = max($min, min($max, $j[$k]));
                    }
                }
                $out['airlines'] = self::codes($j['airlines'] ?? null);
                $out['flights'] = in_array($j['flights'] ?? null, self::FLIGHTS, true) ? $j['flights'] : 'cargo';
                $out['pilot_interface'] = in_array($j['pilot_interface'] ?? null, self::PILOT_INTERFACES, true)
                    ? $j['pilot_interface'] : self::PILOT_FULL;
            }
        } catch (\Throwable $e) {
            /* a file that cannot be read is a file that says "off" */
            foreach (array_merge(self::SWITCHES, self::SHOWS) as $k) {
                $out[$k] = false;
            }
        }

        /* a copy of the site never talks to the Bridge, whatever the file says */
        if ($out['copy']) {
            $out['enabled'] = false;
        }
        /* partner freight means nothing without the connection */
        if (!$out['enabled']) {
            $out['claim'] = false;
        }

        return $this->memo = $out;
    }

    /** The switches as the file holds them - what the administrator ticked, whether or not it is in force. */
    public function saved(): array
    {
        $out = [];
        try {
            $j = $this->readJson(self::FILE) ?: [];
        } catch (\Throwable $e) {
            $j = [];
        }
        foreach (self::SWITCHES as $k) {
            $out[$k] = ($j[$k] ?? false) === true;
        }

        return $out;
    }

    public function on(string $switch): bool
    {
        return in_array($switch, self::SWITCHES, true) && ($this->all()[$switch] ?? false) === true;
    }

    /** Does a page show this (SHOWS). Whatever is not plainly switched on is off. */
    public function show(string $what): bool
    {
        return in_array($what, self::SHOWS, true) && ($this->all()[$what] ?? false) === true;
    }

    public function limit(string $name): int
    {
        return (int) ($this->all()[$name] ?? (self::LIMITS[$name][0] ?? 0));
    }

    /** ICAO codes of the airlines of the site that carry partner freight. Empty - every airline. */
    public function airlines(): array
    {
        return (array) $this->all()['airlines'];
    }

    /** "cargo" - cargo flights only; "all" - every flight whose aircraft has a cargo hold. */
    public function flights(): string
    {
        return (string) $this->all()['flights'];
    }

    /** Presentation only: existing installations start in Full visibility. */
    public function pilotInterface(): string
    {
        return (string) $this->all()['pilot_interface'];
    }

    /* ---------------------------------------------------------------- the site and its copies */

    /**
     * The address of this site as phpVMS knows it (APP_URL): host, port and folder, in small letters, without
     * "www." and without the scheme - "example.org/va". Empty - the site does not know its own address; then
     * nothing is concluded from it.
     */
    public function site(): string
    {
        try {
            $u = parse_url(trim((string) config('app.url')));
            if (!is_array($u) || !isset($u['host']) || $u['host'] === '') {
                return '';
            }
            $host = strtolower((string) $u['host']);
            $host = strncmp($host, 'www.', 4) === 0 ? substr($host, 4) : $host;
            $port = isset($u['port']) && !in_array((int) $u['port'], [80, 443], true) ? ':'.(int) $u['port'] : '';
            $path = strtolower(rtrim((string) ($u['path'] ?? ''), '/'));

            return substr((string) preg_replace('/[^a-z0-9.\-:\/_~]/', '?', $host.$port.$path), 0, 190);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** The address of the site the stored key was pasted on, or null - not known (the key was put into the file by hand). */
    public function boundTo(): ?string
    {
        try {
            $b = $this->readJson(self::BOUND_FILE);
            $mark = $this->mark();
            if (!is_array($b) || $mark === null || ($b['key'] ?? null) !== $mark || !is_string($b['site'] ?? null) || $b['site'] === '') {
                return null;
            }

            return substr((string) preg_replace('/[^a-z0-9.\-:\/_~?]/', '?', $b['site']), 0, 190);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Is this a copy of the site the key was stored on: the key in the file is tied to another address than the
     * one this site answers at. Cannot tell where we are - behave as a copy does.
     */
    public function isCopy(): bool
    {
        try {
            $bound = $this->boundTo();
            $site = $this->site();

            return $bound !== null && $site !== '' && $bound !== $site;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /** Tie the stored key to this site when it is tied to none (a key put into the file by hand, confirmed by the Bridge here). */
    public function bind(): void
    {
        try {
            if ($this->mark() !== null && $this->boundTo() === null && $this->site() !== '') {
                $this->writeJson(self::BOUND_FILE, ['key' => $this->mark(), 'site' => $this->site(), 'at' => gmdate('Y-m-d\TH:i:s\Z')]);
                $this->memo = null;
            }
        } catch (\Throwable $e) {
            /* not tied - nothing is lost: the key works here as before */
        }
    }

    /* ---------------------------------------------------------------- the key */

    /**
     * The API key, or null: no file, not a key, a copy of the site, the master switch off.
     * The ONLY place the key is handed out. The caller puts it into the request header and nowhere else.
     */
    public function key(): ?string
    {
        try {
            if ($this->isCopy() || !$this->on('enabled')) {
                return null;
            }

            return $this->validKey();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Is a key stored at all (for the administrator's page and the health check). Says nothing about the key. */
    public function hasKey(): bool
    {
        return $this->keyState() === 'stored';
    }

    /**
     * The key file for the administrator: 'stored', 'none' (no file, or a blank one) or 'not a key' (the file
     * holds something that is not a key - a key pasted with a word around it, two keys, another text).
     * Says nothing of what the file holds.
     */
    public function keyState(): string
    {
        try {
            $f = $this->path(self::KEY_FILE);
            clearstatcache(true, $f);   // the file may have been written a moment ago, by this very process
            if (!is_file($f) || filesize($f) === 0) {
                return 'none';
            }
            $k = $this->stored();
            if ($k === '') {
                return 'none';
            }

            return $k !== null && preg_match(self::KEY_PATTERN, $k) === 1 ? 'stored' : 'not a key';
        } catch (\Throwable $e) {
            return 'none';
        }
    }

    /**
     * A mark of the stored key - enough to tell one key from another, of no use to anybody who reads it.
     * Null - no key is stored. The switches play no part: the mark says which key the file holds.
     */
    public function mark(): ?string
    {
        try {
            $key = $this->validKey();
        } catch (\Throwable $e) {
            $key = null;
        }

        return $key === null ? null : substr(hash('sha256', 'interlinebridge|'.$key), 0, 16);
    }

    /**
     * What a refused key looks like, without a single character of it - for the administrator who has to find
     * out why the site did not take what was pasted.
     */
    public static function looks(string $typed): string
    {
        $typed = self::clean($typed);

        return strlen($typed).' characters; begins with "ib_": '.(strncmp($typed, 'ib_', 3) === 0 ? 'yes' : 'no')
            .'; spaces or signs that cannot be in a key: '.(preg_match('/[^\x21-\x7E]/', $typed) ? 'yes' : 'no');
    }

    /**
     * Store the key (the administrator pastes it into the page) or remove it (empty string). A stored key is tied
     * to this site. Returns true when a key is stored after the call. The key itself is never echoed back.
     */
    public function saveKey(string $key): bool
    {
        $key = self::clean($key);
        if ($key === '') {
            foreach ([self::KEY_FILE, self::BOUND_FILE, self::ME_FILE] as $name) {
                $f = $this->path($name);
                if (is_file($f) && !@unlink($f)) {
                    /* a file that cannot be removed is at least emptied: an empty key file is no key */
                    $this->write($f, '');
                }
            }
            $this->memo = null;

            return false;
        }
        if (!preg_match(self::KEY_PATTERN, $key)) {
            throw new \InvalidArgumentException('This does not look like an Interline Bridge API key.');
        }
        $this->write($this->path(self::KEY_FILE), $key."\n");
        $this->memo = null;
        /* whose key the old one was says nothing about this one; the new key belongs to the site it was pasted on */
        $me = $this->path(self::ME_FILE);
        if (is_file($me)) {
            @unlink($me);
        }
        $this->writeJson(self::BOUND_FILE, ['key' => $this->mark(), 'site' => $this->site(), 'at' => gmdate('Y-m-d\TH:i:s\Z')]);
        $this->memo = null;

        return true;
    }

    /* ---------------------------------------------------------------- whose key it is */

    /**
     * Our airline on the Bridge as its answer to GET /me named it for the key in the file:
     * ['code' => 'ABC' or '' (it answered, but named no code), 'name' => '...', 'at' => unix time].
     * Null - the Bridge has not been asked about this key yet (or said the key is not valid).
     */
    public function identity(): ?array
    {
        try {
            $j = $this->readJson(self::ME_FILE);
            $mark = $this->mark();
            if (!is_array($j) || $mark === null || ($j['key'] ?? null) !== $mark || !is_string($j['code'] ?? null)) {
                return null;
            }
            $code = strtoupper($j['code']);
            if ($code !== '' && !BridgeParse::isMember($code)) {
                return null;
            }

            return ['code' => $code, 'name' => BridgeParse::text((string) ($j['name'] ?? ''), 60), 'at' => is_int($j['at'] ?? null) ? $j['at'] : 0];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Our code on the Bridge: a code, '' (the Bridge answered and named none) or null (not asked yet). */
    public function member(): ?string
    {
        $me = $this->identity();

        return $me === null ? null : $me['code'];
    }

    /** Keep what the Bridge said about the key in the file; null - forget it (the Bridge refused the key). */
    public function remember(?string $code, string $name = ''): void
    {
        try {
            if ($code === null) {
                $f = $this->path(self::ME_FILE);
                if (is_file($f)) {
                    @unlink($f);
                }

                return;
            }
            $mark = $this->mark();
            if ($mark === null) {
                return;
            }
            $code = strtoupper(trim($code));
            $this->writeJson(self::ME_FILE, [
                'key' => $mark, 'code' => BridgeParse::isMember($code) ? $code : '', 'name' => BridgeParse::text($name, 60), 'at' => time(),
            ]);
        } catch (\Throwable $e) {
            /* not kept - the Bridge is simply asked again next time */
        }
    }

    /* ---------------------------------------------------------------- saving */

    /**
     * Save the switches and the choices (the administrator's page). Unknown names are dropped, values are checked;
     * what is not given stays as it was. Returns what was written. The key is not touched here.
     */
    public function save(array $in): array
    {
        $cur = $this->readJson(self::FILE) ?: [];
        $out = [];
        foreach (self::SWITCHES as $k) {
            $out[$k] = array_key_exists($k, $in) ? ($in[$k] === true || $in[$k] === 1 || $in[$k] === '1' || $in[$k] === 'on') : (($cur[$k] ?? false) === true);
        }
        foreach (self::SHOWS as $k) {
            $out[$k] = array_key_exists($k, $in) ? ($in[$k] === true || $in[$k] === 1 || $in[$k] === '1' || $in[$k] === 'on') : (($cur[$k] ?? false) === true);
        }
        foreach (self::LIMITS as $k => [$def, $min, $max]) {
            $v = array_key_exists($k, $in) ? $in[$k] : ($cur[$k] ?? $def);
            $out[$k] = is_numeric($v) ? max($min, min($max, (int) $v)) : $def;
        }
        $out['airlines'] = self::codes(array_key_exists('airlines', $in) ? $in['airlines'] : ($cur['airlines'] ?? []));
        $flights = array_key_exists('flights', $in) ? $in['flights'] : ($cur['flights'] ?? 'cargo');
        $out['flights'] = in_array($flights, self::FLIGHTS, true) ? $flights : 'cargo';
        $previousInterface = in_array($cur['pilot_interface'] ?? null, self::PILOT_INTERFACES, true)
            ? $cur['pilot_interface'] : self::PILOT_FULL;
        $out['pilot_interface'] = in_array($in['pilot_interface'] ?? null, self::PILOT_INTERFACES, true)
            ? $in['pilot_interface'] : $previousInterface;
        $out['saved_at'] = gmdate('Y-m-d\TH:i:s\Z');
        /* the moment the connection was switched on (kept for as long as it stays on): the health check counts
           the hours without an hourly run from it */
        $out['on_since'] = !$out['enabled'] ? null
            : ((($cur['enabled'] ?? false) === true && is_int($cur['on_since'] ?? null) && $cur['on_since'] > 0) ? $cur['on_since'] : time());

        $this->writeJson(self::FILE, $out, true);
        $this->memo = null;

        return $out;
    }

    /** The moment the connection was switched on (unix time), or null: off, or never said. */
    public function onSince(): ?int
    {
        try {
            $j = $this->readJson(self::FILE);
            $t = is_array($j) && ($j['enabled'] ?? false) === true ? ($j['on_since'] ?? null) : null;

            return is_int($t) && $t > 0 ? $t : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** The hourly cron of phpVMS has reached the module just now. Never throws: the cron goes on whatever happens. */
    public function tock(): void
    {
        try {
            $this->writeJson(self::CLOCK_FILE, ['hourly' => time()]);
        } catch (\Throwable $e) {
            /* a folder that cannot be written: the health check will say the cron does not run - and name the folder */
        }
    }

    /** When the hourly cron of phpVMS last reached the module (unix time), or null: never. */
    public function clock(): ?int
    {
        try {
            $j = $this->readJson(self::CLOCK_FILE);
            $t = is_array($j) ? ($j['hourly'] ?? null) : null;

            return is_int($t) && $t > 0 && $t <= time() + 300 ? $t : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function forget(): void
    {
        $this->memo = null;
    }

    /** The folder of the module in storage/app. */
    public function dir(): string
    {
        return storage_path('app/'.Meta::STORAGE_DIR);
    }

    public function path(string $name): string
    {
        return $this->dir().'/'.$name;
    }

    /* ---------------------------------------------------------------- inside */

    /** A list of airline codes as somebody gave it (a list, or one line with commas and spaces) -> checked codes. */
    public static function codes($list): array
    {
        if (is_string($list)) {
            $list = preg_split('/[\s,;]+/', $list) ?: [];
        }
        $out = [];
        foreach (is_array($list) ? $list : [] as $a) {
            $a = is_string($a) ? strtoupper(trim($a)) : '';
            if (preg_match('/^[A-Z0-9]{2,4}\z/', $a) && !in_array($a, $out, true)) {
                $out[] = $a;
            }
        }

        return array_slice($out, 0, self::MAX_AIRLINES);
    }

    /** The key in the file when it is a key; null otherwise. Never handed out of this class. */
    protected function validKey(): ?string
    {
        $k = $this->stored();

        return $k !== null && preg_match(self::KEY_PATTERN, $k) === 1 ? $k : null;
    }

    /**
     * What the key file holds, cleaned of what an editor leaves around the one line. Null - no file, or a file
     * too long to be a key file. Says nothing about whether it is a key.
     */
    protected function stored(): ?string
    {
        $f = $this->path(self::KEY_FILE);
        clearstatcache(true, $f);
        if (!is_file($f) || filesize($f) > self::KEY_FILE_MAX) {
            return null;
        }

        return self::clean((string) file_get_contents($f));
    }

    /**
     * One line as a person or an editor gives it -> the line itself: without the byte order mark ("UTF-8 with
     * BOM"), read down from two bytes a letter ("Unicode"), without spaces and line ends around it. Nothing
     * inside the line is changed.
     */
    protected static function clean(string $raw): string
    {
        if (strncmp($raw, "\xFF\xFE", 2) === 0 || strncmp($raw, "\xFE\xFF", 2) === 0) {
            $raw = str_replace("\0", '', substr($raw, 2));
        } elseif (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
        }

        return trim($raw);
    }

    protected function readJson(string $name): ?array
    {
        $f = $this->path($name);
        clearstatcache(true, $f);
        if (!is_file($f) || filesize($f) > 20000) {
            return null;
        }
        $j = json_decode((string) file_get_contents($f), true);

        return is_array($j) ? $j : null;
    }

    protected function writeJson(string $name, array $data, bool $pretty = false): void
    {
        $this->write($this->path($name), json_encode($data, ($pretty ? JSON_PRETTY_PRINT : 0) | JSON_UNESCAPED_SLASHES)."\n");
    }

    /** Write through a temporary file, so that a reader never sees half a file. The folder is made when it is not there. */
    protected function write(string $file, string $body): void
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $tmp = $file.'.tmp'.bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $body, LOCK_EX) === false) {
            throw new \RuntimeException('The settings file cannot be written.');
        }
        if (!@rename($tmp, $file)) {
            /* Windows: rename over an open file may fail - write in place then */
            $ok = @file_put_contents($file, $body, LOCK_EX) !== false;
            @unlink($tmp);
            if (!$ok) {
                throw new \RuntimeException('The settings file cannot be written.');
            }
        }
    }
}
