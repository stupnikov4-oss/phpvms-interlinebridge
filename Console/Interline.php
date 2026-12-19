<?php

namespace Modules\InterlineBridge\Console;

use Illuminate\Console\Command;
use Modules\InterlineBridge\Services\BridgeApi;
use Modules\InterlineBridge\Services\BridgeParse;
use Modules\InterlineBridge\Services\Freight;
use Modules\InterlineBridge\Services\Network;
use Modules\InterlineBridge\Services\Settings;
use Modules\InterlineBridge\Support\Endpoint;
use Modules\InterlineBridge\Support\Meta;

/**
 * interline - the Interline Bridge from the command line. Everything here can also be done on the administrator's
 * page; the command is for a server without a browser at hand, and for looking into a problem.
 *
 *     php artisan interline             status: the switches, the key (yes / no), our network, the lots by state
 *     php artisan interline probe       a look at the answers of the Bridge: reading only
 *     php artisan interline sync        one run now (what the hourly cron of phpVMS does)
 *     php artisan interline networks    read our network and our give-back time from the Bridge now
 *     php artisan interline key         store the API key: it is asked for and typed (or pasted) unseen
 *     php artisan interline forget-key  remove the stored key
 *     php artisan interline on claim    switch on (or `off`): enabled, claim
 *     php artisan interline log         the last requests to the Bridge and the last lines the engine left in
 *                                       the site log - and nothing else of either log
 *
 * PROBE asks every reading of the API once and prints the NAMES AND TYPES of what comes back - no descriptions,
 * no ids, no pilot ids - and what the site could make of it: how many pieces of each list it can use and why not
 * the others, which words the Bridge uses for the state of a piece and whether the site knows them, how many
 * weights and times it could read, and whether our network on the Bridge is the one the site goes by. The only
 * values it prints are those state words and the airports of our own network. Its last line is the verdict:
 * "every answer is readable", or how many answers need a look. Probe never writes to the Bridge and changes
 * nothing on the site. Its output can be sent to whoever helps with the module as it is.
 *
 * The key is never printed. Output is ASCII.
 */
class Interline extends Command
{
    protected $signature = 'interline {action=status : status, probe, sync, networks, key, forget-key, on, off or log}
                            {what? : for on / off - the switch: enabled or claim}
                            {--budget=40 : seconds a sync may take}';

    protected $description = 'Interline Bridge: status, a read-only probe of the API, one sync run, our network, the key, the switches, the log';

    public function handle(Settings $settings, BridgeApi $api, Freight $freight, Network $net): int
    {
        switch ((string) $this->argument('action')) {
            case 'status':
                return $this->status($freight);
            case 'probe':
                return $this->probe($settings, $api, $net);
            case 'sync':
                $r = $freight->run(max(5, min(300, (int) $this->option('budget'))));
                $this->out('sync: '.json_encode($r));

                return $r['ran'] ? 0 : 1;
            case 'networks':
                return $this->networks($settings, $api, $freight, $net);
            case 'key':
                return $this->key($settings, $api);
            case 'forget-key':
                $settings->saveKey('');
                $this->out('key: removed');

                return 0;
            case 'on':
            case 'off':
                return $this->flip($settings, $freight, (string) $this->argument('action') === 'on', (string) $this->argument('what'));
            case 'log':
                return $this->showLog();
        }
        $this->out('unknown action; use: status, probe, sync, networks, key, forget-key, on <switch>, off <switch>, log');

        return 2;
    }

    /**
     * Store the API key. It is asked for here and never given on the command line: a command line stays in the
     * history of the shell and in the list of processes. Nothing of the key is printed, right or wrong.
     */
    protected function key(Settings $settings, BridgeApi $api): int
    {
        try {
            $key = trim((string) $this->secret('Paste the Interline Bridge API key and press Enter (it is not shown)'));
        } catch (\Throwable $e) {
            $key = '';
        }
        if ($key === '') {
            $this->out('key: nothing was entered - nothing changed');

            return 1;
        }
        try {
            $settings->saveKey($key);
        } catch (\Throwable $e) {
            $this->out('key: this does not look like an Interline Bridge API key - nothing changed');
            $this->out('  what was entered: '.Settings::looks($key));
            unset($key);

            return 1;
        }
        unset($key);
        $settings->forget();
        $this->out('key: stored for this site ('.($settings->site() !== '' ? $settings->site() : 'its address is not set in APP_URL').')');
        $this->out($settings->on('enabled') ? '  next: php artisan interline networks' : '  next: php artisan interline on enabled, then php artisan interline networks');

        return 0;
    }

    /** Read our network now; the Bridge is first asked whose key this is when it has not said so yet. */
    protected function networks(Settings $settings, BridgeApi $api, Freight $freight, Network $net): int
    {
        if ($api->ready() && ($api->member() === null || $api->member() === '')) {
            $a = $api->me();
            $this->out('GET /me -> '.$a->status.' '.$a->kind.($a->ok() ? '' : ' | '.$this->ascii($a->error)));
        }
        $n = $net->refresh();
        if ($n === null) {
            $this->out('networks: not read (the connection is off, no key is stored, the Bridge has not said whose key it is, or it did not answer)');

            return 1;
        }
        $this->out('networks: read; '.$n.' members are named on the Bridge');
        $st = $freight->status();
        $this->ourNetwork($st);
        $this->ourGiveback($st);

        return 0;
    }

    /** Switch one of the switches on or off and show where everything stands. */
    protected function flip(Settings $settings, Freight $freight, bool $on, string $what): int
    {
        if (!in_array($what, Settings::SWITCHES, true)) {
            $this->out('use: php artisan interline on|off '.implode('|', Settings::SWITCHES));

            return 2;
        }
        $settings->save([$what => $on]);
        $this->out($what.': '.($on ? 'on' : 'off'));
        if ($settings->isCopy()) {
            $this->out('  note: this is a copy of the site the key was stored on - the connection stays off here whatever the file says');
        } elseif ($on && $what === 'claim' && !$settings->on('enabled')) {
            $this->out('  note: it takes effect once the connection is on (php artisan interline on enabled)');
        } elseif ($on && $what === 'enabled' && !$settings->hasKey()) {
            $this->out('  note: no key is stored yet (php artisan interline key) - nothing is sent until there is one');
        }

        return $this->status($freight);
    }

    protected function status(Freight $freight): int
    {
        $s = $freight->status();
        $yn = fn ($v) => $v ? 'yes' : 'no';
        $this->out(Meta::TITLE.' '.Meta::VERSION);
        $key = ['stored' => 'yes', 'not a key' => 'NO - the key file holds something that is not a key (store it again: php artisan interline key)'][$s['key_state'] ?? ''] ?? 'no';
        $this->out('  table of lots: '.$yn($s['table']).'   key stored: '.$key);
        if ($s['copy']) {
            $this->out('  A COPY OF THE SITE: the key was stored on '.$s['bound_to'].', this site answers at '.$s['site'].' - the Bridge is never contacted from here');
        }
        $this->out('  connection: '.$yn($s['enabled']).'   partner freight: '.$yn($s['claim']));
        $this->out('  carried by: '.($s['airlines'] ? 'the airlines '.implode(' ', $s['airlines']) : 'every airline of the site')
            .'; '.($s['flights'] === 'all' ? 'every flight whose aircraft has a cargo hold' : 'cargo flights only')
            .'; up to '.$s['share'].'% of the cargo capacity of the aircraft');
        $this->out('  the key belongs to: '.($s['member'] === null ? 'not asked yet' : ($s['member'] === '' ? 'not said by the Bridge' : $s['member'].($s['member_name'] !== '' ? ' ('.$s['member_name'].')' : ''))));
        $this->out('  our network read: '.($s['networks_at'] ?: 'never'));
        $this->ourNetwork($s);
        $this->ourGiveback($s);
        $this->out('  what waits at our gateways was last read: '.($s['waiting_at'] ?: 'never'));
        $this->out('  the hourly cron of phpVMS last reached the module: '.(($s['cron_at'] ?? null) ?: 'never'));
        $this->out('  last request to the Bridge: '.($s['last_request'] ?? 'none yet'));
        $lots = $s['lots'];
        ksort($lots);
        $this->out('  lots: '.($lots ? implode(', ', array_map(fn ($k, $v) => $k.' '.$v, array_keys($lots), $lots)) : 'none'));
        $this->out('  waiting to be told to the Bridge: '.$s['pending'].'   of them failing 3 times or more: '.$s['failing']);

        return 0;
    }

    protected function probe(Settings $settings, BridgeApi $api, Network $net): int
    {
        if ($settings->isCopy()) {
            $this->out('probe: this is a copy of the site the key was stored on - it never talks to the Bridge');

            return 1;
        }
        if (!$api->ready()) {
            $this->out('probe: the connection is switched off or no key is stored');

            return 1;
        }
        $this->out('probe: reading only; names and types of the answers, no descriptions, no ids');
        $bad = 0;
        $notes = 0;
        $ask = null;
        $me = '';

        $a = $api->me();
        $this->out('');
        $this->out('GET /me -> '.$a->status.' '.$a->kind.' '.$a->ms.'ms'.($a->ok() ? '' : ' | '.$this->ascii($a->error)));
        if (!$a->ok()) {
            $this->out($a->kind === 'auth' ? '  the Bridge does not accept the key - stopped' : '  the Bridge did not say whose key this is - stopped');

            return 1;
        }
        $this->out('  shape: '.$this->ascii((string) json_encode(BridgeParse::shape($a->data))));
        $me = BridgeParse::memberCode($a->data);
        $this->out('  member code read: '.($me !== '' ? $me : 'NONE - nothing will be written until the site can read it'));
        $bad += $me !== '' ? 0 : 1;

        $calls = [['GET /network', fn () => $api->network(), null]];
        /* the waiting lists are asked the way the site asks them: one gateway of ours at a time - those that name
           an airport (the site takes nothing at a gateway without one) */
        $gateways = array_keys(array_filter($net->ours()));
        foreach ($gateways as $gw) {
            $calls[] = ['GET /shipments/waiting?gateway='.$gw, fn () => $api->waiting($gw), 'waiting'];
        }
        $calls[] = ['GET /shipments/carrying', fn () => $api->carrying(), 'carrying'];
        if (!$gateways) {
            $this->out('');
            $this->out('the site holds no gateway of ours with an airport named (php artisan interline networks reads them) - no waiting list is asked');
            $notes++;
        }
        foreach ($calls as [$name, $call, $list]) {
            $a = $call();
            $this->out('');
            $this->out($name.' -> '.$a->status.' '.$a->kind.' '.$a->ms.'ms'.($a->ok() ? '' : ' | '.$this->ascii($a->error)));
            if (!$a->ok()) {
                $bad++;
                if ($a->kind === 'auth') {
                    $this->out('  the Bridge does not accept the key - stopped');

                    return 1;
                }
                continue;
            }
            $this->out('  shape: '.$this->ascii((string) json_encode(BridgeParse::shape($a->data))));
            if ($name === 'GET /network') {
                $notes += $this->probeNetwork(BridgeParse::network($a->data), $net->ours(), $net->known());
            } else {
                $c = BridgeParse::census($a->data, $list);
                if ($c === null) {
                    $this->out('  pieces read: NO LIST FOUND - the site cannot read this answer');
                    $bad++;

                    continue;
                }
                [$b, $n] = $this->probeList($c);
                $bad += $b;
                $notes += $n;
                $ask ??= $c['first'];
            }
        }

        /* one piece asked by its id: the reading the site falls back on when a list does not tell enough */
        $this->out('');
        if ($ask === null) {
            $this->out('GET /shipments/{id} -> not asked: the lists above hold no piece to ask about');
        } else {
            $a = $api->shipment((string) $ask);
            $this->out('GET /shipments/{id} (one piece of the lists above) -> '.$a->status.' '.$a->kind.' '.$a->ms.'ms'.($a->ok() ? '' : ' | '.$this->ascii($a->error)));
            if (!$a->ok()) {
                $bad++;
            } else {
                $this->out('  shape: '.$this->ascii((string) json_encode(BridgeParse::shape($a->data))));
                $raw = BridgeParse::rawOne($a->data);
                $p = $raw === null ? null : BridgeParse::piece($raw);
                if ($p === null) {
                    $this->out('  piece read: NO - the site cannot read this answer');
                    $bad++;
                } else {
                    $word = ['(none)' => '(no word given)', '(odd)' => '(not a plain word)'][BridgeParse::word($raw['status'] ?? null)] ?? BridgeParse::word($raw['status'] ?? null);
                    $this->out('  piece read: yes; state word: '.$word.($p['status'] !== '' ? '' : ' (NOT KNOWN TO THE SITE)  <- the site could not tell what became of a piece'));
                    $bad += $p['status'] !== '' ? 0 : 1;
                }
            }
        }

        /* the open pages our network is read from (no key is sent) */
        $pages = [Endpoint::OPEN.'/board' => 'members'];
        if ($me !== '') {
            $pages[Endpoint::OPEN.'/crew/'.$me] = 'gateways';
        }
        foreach ($pages as $path => $key) {
            $this->out('');
            $j = $net->openPage($path);
            $this->out('GET '.$path.' (open page) -> '.($j === null ? 'no answer' : 'read'));
            if ($j !== null) {
                $this->out('  shape: '.$this->ascii((string) json_encode(BridgeParse::shape($j))));
                $has = is_array($j[$key] ?? null);
                $this->out('  "'.$key.'" present: '.($has ? 'yes ('.count($j[$key]).')' : 'NO'));
                $bad += $has ? 0 : 1;
                if ($key === 'gateways') {
                    $h = BridgeParse::giveback($j);
                    $this->out('  give-back time read: '.($h === null ? 'NO' : ($h === 0 ? 'none named (0)' : $h.' h')));
                    $notes += $h === null ? 1 : 0;
                }
            } else {
                $bad++;
            }
        }
        $this->out('');
        if ($bad > 0) {
            $this->out('probe: '.$bad.' answer(s) need a look before anything is switched on');
        } else {
            $this->out('probe: every answer is readable'.($notes > 0 ? '; '.$notes.' note(s) above are worth a look, nothing depends on them' : ''));
        }

        return $bad === 0 ? 0 : 1;
    }

    /**
     * What the site could make of one list of pieces. Returns [answers that need a look (0 or 1), notes].
     * A list of waiting or carried pieces says the state of a piece by being that list.
     */
    protected function probeList(array $c): array
    {
        $bad = false;
        $notes = 0;
        $this->out('  pieces read: '.$c['pieces'].' of '.$c['members'].($c['members'] > $c['pieces'] ? '  <- some pieces are not readable' : ''));
        $bad = $bad || $c['members'] > $c['pieces'];
        if ($c['why']) {
            $this->out('  not readable: '.implode(', ', array_map(fn ($why, $n) => $why.' '.$n, array_keys($c['why']), $c['why'])));
        }
        if ($c['status']) {
            $unknown = array_filter($c['status'], fn ($v) => !$v[1]);
            $name = fn ($w) => ['(none)' => '(no word given)', '(odd)' => '(not a plain word)'][$w] ?? $w;
            $this->out('  state words: '.implode(', ', array_map(fn ($w, $v) => $name($w).' '.$v[0].($v[1] || $w === '(none)' ? '' : ' (NOT KNOWN TO THE SITE)'), array_keys($c['status']), $c['status'])));
            if (array_diff(array_keys($unknown), ['(none)'])) {
                $this->out('  note: a word the site does not know; here it takes the list at its word');
                $notes++;
            }
        }
        if ($c['weight'][0] > 0) {
            $this->out('  weights read: '.$c['weight'][1].' of '.$c['weight'][0].($c['weight'][1] < $c['weight'][0] ? '  <- some weights are not readable' : ''));
            $bad = $bad || $c['weight'][1] < $c['weight'][0];
        } elseif ($c['pieces'] > 0) {
            $this->out('  weights read: none given  <- the site would take these pieces as weighing nothing');
            $bad = true;
        }
        if ($c['times']) {
            $late = array_filter($c['times'], fn ($v) => $v[1] < $v[0]);
            $this->out('  times read: '.implode(', ', array_map(fn ($f, $v) => $f.' '.$v[1].' of '.$v[0], array_keys($c['times']), $c['times'])));
            if ($late) {
                $this->out('  note: a time the site cannot read; it uses its own clock instead');
                $notes++;
            }
        }

        return [$bad ? 1 : 0, $notes];
    }

    /**
     * Our network as the Bridge holds it this minute (GET /network) against the network the site takes freight by
     * (its last reading of our open crew page). A difference means the Connection page was changed after that
     * reading (the site reads once a day). No freight is lost by it, but until the next reading the partners may
     * leave pieces the site does not take. Returns the number of notes (0 or 1).
     */
    protected function probeNetwork(?array $bridge, array $site, bool $known): int
    {
        if ($bridge === null) {
            $this->out('  gateways read: NONE');
            $this->out('  note: the site cannot read our network from this answer; it goes by its reading of the open crew page');

            return 1;
        }
        /* an empty list means "anywhere we can route" on the Bridge and "nowhere" for the site */
        $line = function (array $net, string $empty): string {
            ksort($net);

            return implode('; ', array_map(function ($gw, $list) use ($empty) {
                sort($list);

                return $gw.' > '.($list ? implode(' ', $list) : $empty);
            }, array_keys($net), $net)) ?: '(no gateway)';
        };
        $this->out('  gateways read: '.implode(', ', array_map(fn ($g, $l) => $g.'('.count($l).')', array_keys($bridge), $bridge)));
        if (!$known) {
            $this->out('  note: the site has not read our network yet - to read it now: php artisan interline networks');

            return 1;
        }
        $same = $line($bridge, '(anywhere)') === $line($site, '(nowhere)');
        $this->out('  the same as the network the site takes freight by (its last reading of the Bridge): '.($same ? 'yes' : 'NO'));
        if ($same) {
            return 0;
        }
        $this->out('    the Bridge: '.$line($bridge, '(anywhere)'));
        $this->out('    the site:   '.$line($site, '(nowhere)'));
        $this->out('  note: the site takes freight only for the airports of the network it goes by; it reads the Bridge once a day - to read it now: php artisan interline networks');

        return 1;
    }

    /** The network the site takes freight by and what is wrong with it - for the status and after a reading. $s - Freight::status(). */
    protected function ourNetwork(array $s): void
    {
        $net = is_array($s['net'] ?? null) ? $s['net'] : [];
        ksort($net);
        if (empty($s['net_known'])) {
            $this->out('  our network: not read from the Bridge yet - the site takes no freight');

            return;
        }
        $this->out('  our network (as the Bridge holds it): '.($net ? '' : 'no gateway - the site takes no freight'));
        $open = [];
        foreach ($net as $gw => $list) {
            sort($list);
            $this->out('    '.$gw.' > '.($list ? implode(' ', $list) : '(no airport named)'));
            if (!$list) {
                $open[] = $gw;
            }
        }
        if ($open) {
            $this->out('    <- '.implode(', ', $open).': no airport is named, so the site takes nothing there (on the Bridge an empty list reads as "anywhere")');
        }
        $un = $s['unserved'] ?? null;
        if (is_array($un) && $un) {
            $this->out('    <- no flight to book: '.implode(', ', $un).' - freight left for it would never be taken');
        } elseif ($un === null) {
            $this->out('    (our flights could not be checked against it)');
        }
        $thin = $s['no_hold'] ?? null;
        if (is_array($thin) && $thin) {
            $this->out('    <- no aircraft with a cargo hold: '.implode(', ', $thin).' - a booking there takes no freight');
        }
    }

    /**
     * Our give-back time on the Bridge and the pieces it runs for - for the status and after a reading. $s -
     * Freight::status(). The time is set on the Connection page of the Bridge; the site only reads it.
     */
    protected function ourGiveback(array $s): void
    {
        $h = $s['giveback'] ?? null;
        $at = $s['giveback_at'] ?? null;
        if (!is_int($h)) {
            $this->out('  our give-back time on the Bridge: not known'.($at ? ' (our crew page was last read '.$at.')' : ' - our crew page has not been read yet'));
        } elseif ($h === 0) {
            $this->out('  our give-back time on the Bridge: none named (0), read '.$at.' - a piece we claim is not taken back by the clock');
        } else {
            $this->out('  our give-back time on the Bridge: '.$h.' h, read '.$at.' - a piece claimed and not delivered goes back after it');
        }
        $held = (int) ($s['held'] ?? 0);
        if ($held > 0) {
            $timed = (int) ($s['held_timed'] ?? 0);
            $this->out('  partner pieces on our hands: '.$held.(($s['next_due'] ?? null)
                ? '; the first goes back to the Bridge at '.$s['next_due'].($timed < $held ? ' ('.$timed.' of them have a time)' : '')
                : '; there is no time to tell for them'));
        }
    }

    /**
     * What the engine has been doing: the last requests to the Bridge (the request log is the module's own file:
     * time, method, address, status, time taken - no bodies) and the last lines the engine itself left in the logs
     * of the site. Of those logs only the engine's lines are shown - whatever else is written there stays there.
     */
    protected function showLog(): int
    {
        $this->out('the last requests to the Bridge (storage/logs/'.Meta::LOG_FILE.'):');
        $req = $this->tail(storage_path('logs/'.Meta::LOG_FILE), 40, null);
        foreach ($req ?: ['(none yet)'] as $l) {
            $this->out('  '.$l);
        }
        $this->out('');
        $this->out('the last lines of the engine in the logs of the site:');
        $own = [];
        foreach (['laravel-*.log', 'cron-*.log', 'laravel.log'] as $mask) {
            $files = glob(storage_path('logs/'.$mask)) ?: [];
            sort($files);
            foreach (array_slice($files, -3) as $f) {
                $own = array_merge($own, $this->tail($f, 40, Meta::LOG_MARK));
            }
        }
        sort($own);
        foreach (array_slice($own, -40) ?: ['(none)'] as $l) {
            $this->out('  '.$l);
        }

        return 0;
    }

    /**
     * The last $n lines of a log (its last 512 KB are looked at), only those that carry $needle when one is given.
     * Whatever looks like a key or an e-mail address is not repeated; a line is cut at 300 characters.
     */
    protected function tail(string $file, int $n, ?string $needle): array
    {
        try {
            clearstatcache(true, $file);
            if (!is_file($file) || ($size = (int) filesize($file)) === 0) {
                return [];
            }
            $text = (string) file_get_contents($file, false, null, max(0, $size - 524288));
            $out = [];
            foreach (explode("\n", $text) as $line) {
                $line = rtrim($line);
                if ($line === '' || ($needle !== null && !str_contains($line, $needle))) {
                    continue;
                }
                $line = (string) preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '<email>', $line);
                $line = (string) preg_replace('/\bib_[\x21-\x7E]{8,}/', '<key>', $line);
                $out[] = substr($line, 0, 300);
            }

            return array_slice($out, -$n);
        } catch (\Throwable $e) {
            return [];
        }
    }

    protected function out(string $line): void
    {
        $this->line($this->ascii($line));
    }

    protected function ascii(string $s): string
    {
        return (string) preg_replace('/[^\x20-\x7E]/', '?', $s);
    }
}
