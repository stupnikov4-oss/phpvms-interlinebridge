<?php

namespace Modules\InterlineBridge\Http\Controllers\Admin;

use App\Contracts\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Modules\InterlineBridge\Services\BridgeAnswer;
use Modules\InterlineBridge\Services\BridgeApi;
use Modules\InterlineBridge\Services\BridgeParse;
use Modules\InterlineBridge\Services\Freight;
use Modules\InterlineBridge\Services\Lifecycle;
use Modules\InterlineBridge\Services\Network;
use Modules\InterlineBridge\Services\Pages;
use Modules\InterlineBridge\Services\Settings;
use Modules\InterlineBridge\Support\Meta;

/**
 * THE INTERLINE BRIDGE FOR THE ADMINISTRATOR.
 *
 *   GET  /admin/interlinebridge             where things stand: the switches, the key (stored or not - never the
 *                                           key), whose key it is, the last request, our network, the lots;
 *   POST /admin/interlinebridge/settings    the switches and the choices (Settings::save);
 *   POST /admin/interlinebridge/key         store the API key (Settings::saveKey) - it is never shown again. With
 *                                           "connect" ticked: the connection is switched on, the Bridge is asked
 *                                           whose key it is and our network is read - all in one go;
 *   POST /admin/interlinebridge/key/remove  remove the key;
 *   POST /admin/interlinebridge/check       ask the Bridge whose key this is (GET /me - a reading);
 *   POST /admin/interlinebridge/networks    read our network now (open pages of the Bridge, no key);
 *   POST /admin/interlinebridge/sync        one run now - what the hourly cron of phpVMS does;
 *   GET  /admin/interlinebridge/remove      what "remove all data" would do;
 *   POST /admin/interlinebridge/remove      do it (the confirmation has to be typed).
 *
 * THE KEY NEVER LEAVES THIS REQUEST. It is taken from the form, handed to Settings::saveKey and dropped. It is not
 * put into the session, a flash message, the log or an exception; a refused key is described without a single
 * character of it (Settings::looks).
 *
 * Routes: Http/Routes/admin.php (web, auth, role:admin). Every action is a POST with the CSRF token: a GET link
 * would be opened by a browser's preloader, and a switch would flip by itself. An action that asks the Bridge may be
 * pressed a few times a minute (PRESSES); one press too many is answered in words on the page, and nothing is asked.
 */
class BridgeController extends Controller
{
    /** Seconds a page may spend reading our network, and on one run. */
    protected const NETWORKS_BUDGET = 16;

    protected const SYNC_BUDGET = 25;

    /** What has to be typed to remove all data. */
    public const CONFIRM = 'REMOVE INTERLINE BRIDGE';

    public const FLASH = 'interlinebridge.flash';

    /** How many times a minute one administrator may press an action that asks the Bridge. */
    protected const PRESSES = ['key' => 10, 'check' => 6, 'networks' => 6, 'sync' => 6, 'remove' => 6];

    protected const SLOW_DOWN = 'That was pressed too often. Wait a minute and press it again - nothing was done this time.';

    public function index(Pages $pages)
    {
        return view(Meta::VIEWS.'::admin.index', [
            'd'       => $pages->admin(),
            'message' => session(self::FLASH),
        ]);
    }

    /** The switches and the choices. A checkbox that is not ticked arrives as "0" - it is switched off. */
    public function save(Request $request, Settings $settings)
    {
        try {
            $before = $settings->all();
            $in = [];
            foreach (Settings::SWITCHES as $k) {
                $in[$k] = $request->boolean($k);
            }
            /* what the pages show: a form that does not send the box (a page opened before the update) changes nothing */
            foreach (Settings::SHOWS as $k) {
                if ($request->has($k)) {
                    $in[$k] = $request->boolean($k);
                }
            }
            foreach (Settings::LIMITS as $k => [$def, $min, $max]) {
                $v = $request->input($k);
                if (is_string($v) && preg_match('/^\d{1,6}\z/', trim($v))) {
                    $in[$k] = (int) trim($v);
                }
            }
            if ($request->has('airlines_sent')) {
                /* the list of ticked airlines; none ticked - every airline carries partner freight */
                $in['airlines'] = array_values(array_filter((array) $request->input('airlines', []), 'is_string'));
            }
            $flights = $request->input('flights');
            if (is_string($flights) && in_array($flights, Settings::FLIGHTS, true)) {
                $in['flights'] = $flights;
            }
            $pilotInterface = $request->input('pilot_interface');
            if (is_string($pilotInterface) && in_array($pilotInterface, Settings::PILOT_INTERFACES, true)) {
                $in['pilot_interface'] = $pilotInterface;
            }
            $settings->save($in);
            $settings->forget();
            $after = $settings->all();

            $said = [];
            $names = ['enabled' => 'the connection', 'claim' => 'taking partner freight'];
            /* what is in force is compared, not what is ticked: "claim" ticked long ago comes into force the
               moment the connection is switched on - and that is the thing the administrator has to be told */
            foreach ($names as $k => $name) {
                $was = (bool) ($before[$k] ?? false);
                $now = (bool) ($after[$k] ?? false);
                if ($in[$k] && !$now) {
                    $said[] = $name.': saved as on, but it has no effect yet ('.(!empty($after['copy']) ? 'this is a copy of the site the key was stored on' : 'the connection is off').')';
                } elseif ($now !== $was) {
                    $said[] = $name.': '.($now ? 'ON' : 'off');
                }
            }
            foreach (['names' => 'pilot names in the freight lists'] as $k => $name) {
                if ((bool) ($after[$k] ?? false) !== (bool) ($before[$k] ?? false)) {
                    $said[] = $name.': '.(!empty($after[$k]) ? 'ON' : 'off');
                }
            }
            if ($before['pilot_interface'] !== $after['pilot_interface']) {
                $said[] = 'pilot interface: '.$after['pilot_interface'];
            }
            $note = '';
            if ($after['enabled'] && !$settings->hasKey()) {
                $note = ' No API key is stored yet: nothing is sent until there is one.';
            }
            $this->note('settings saved'.($said ? ': '.implode('; ', $said) : ''));
            /* 1.0.4: a switch that has just come into force does not wait for the next hour: the bookings made before are
               looked at right after this answer. It counts as a press of "Run now" */
            if ((($after['enabled'] && !$before['enabled']) || ($after['claim'] && !$before['claim'])) && $settings->hasKey() && !$this->tooOften('sync')) {
                app(Freight::class)->soon();
            }

            return $this->back('ok', ($said ? 'Saved - '.implode('; ', $said).'.' : 'Saved.').$note);
        } catch (\Throwable $e) {
            $this->note('settings NOT saved: '.class_basename($e), 'error');

            return $this->back('bad', 'The settings could not be saved (the folder storage/app cannot be written). Nothing was changed.');
        }
    }

    /** Store the API key. Whatever happens, not one character of it is repeated. */
    public function key(Request $request, Settings $settings, BridgeApi $api, Network $net)
    {
        if ($this->tooOften('key')) {
            return $this->back('bad', self::SLOW_DOWN);
        }
        $key = $request->input('bridge_key');
        $key = is_string($key) ? trim($key) : '';
        if ($key === '') {
            return $this->back('bad', 'Nothing was pasted - nothing changed. To remove the stored key use "Remove the key".');
        }
        try {
            $settings->saveKey($key);
        } catch (\InvalidArgumentException $e) {
            $looks = Settings::looks($key);
            unset($key);

            return $this->back('bad', 'This does not look like an Interline Bridge API key - nothing changed. What was pasted: '.$looks.'.');
        } catch (\Throwable $e) {
            unset($key);
            $this->note('key NOT stored: '.class_basename($e), 'error');

            return $this->back('bad', 'The key could not be stored (the folder storage/app cannot be written). Nothing was changed.');
        }
        unset($key);
        $settings->forget();
        $this->note('key stored');
        $said = 'The key is stored for this site. It is not shown again.';
        if (!$request->boolean('connect')) {
            return $this->back('ok', $said.($settings->on('enabled') ? ' Press "Check the key" to ask the Bridge whose key it is.' : ' Switch the connection on to use it.'));
        }
        try {
            if (!$settings->on('enabled')) {
                $settings->save(['enabled' => true]);
                $settings->forget();
                $this->note('the connection switched on with the key');
            }
        } catch (\Throwable $e) {
            return $this->back('bad', $said.' The connection could not be switched on (the folder storage/app cannot be written).');
        }
        [$ok, $who] = $this->ask($api);
        if (!$ok) {
            return $this->back('bad', $said.' The connection is on. '.$who);
        }
        $net = $this->readNetwork($net)[1];
        /* 1.0.4: the first whole run follows this answer - the page of the pilots shows what waits at our gateways at once.
           Freight is taken only if "take partner freight" is on, as in every run */
        app(Freight::class)->soon();

        return $this->back('ok', $said.' The connection is on. '.$who.' '.$net);
    }

    /** Remove the key. */
    public function forgetKey(Settings $settings, Freight $freight)
    {
        try {
            $held = 0;
            try {
                $held = (int) ($freight->status()['held'] ?? 0);
            } catch (\Throwable $e) {
                $held = 0;
            }
            $settings->saveKey('');
            $settings->forget();
            $this->note('key removed');

            return $this->back('ok', 'The key is removed. Nothing is sent to the Bridge until a key is stored again.'
                .($held > 0 ? ' '.$held.' partner '.($held === 1 ? 'piece is' : 'pieces are').' still with our pilots: without a key the site cannot deliver or give '.($held === 1 ? 'it' : 'them').' back - the Bridge takes '.($held === 1 ? 'it' : 'them').' back by its give-back time.' : ''));
        } catch (\Throwable $e) {
            return $this->back('bad', 'The key could not be removed (the folder storage/app cannot be written).');
        }
    }

    /** Ask the Bridge whose key is stored (GET /me). A reading. */
    public function check(Settings $settings, BridgeApi $api)
    {
        if (($no = $this->closed($settings, true)) !== null) {
            return $this->back('bad', $no.' Nothing was asked.');
        }
        if ($this->tooOften('check')) {
            return $this->back('bad', self::SLOW_DOWN);
        }
        [$ok, $who] = $this->ask($api);

        return $this->back($ok ? 'ok' : 'bad', $who);
    }

    /** Read our network now: open pages of the Bridge, no key is sent. */
    public function networks(Settings $settings, BridgeApi $api, Network $net)
    {
        if (($no = $this->closed($settings, true)) !== null) {
            return $this->back('bad', $no.' Nothing was read.');
        }
        if ($this->tooOften('networks')) {
            return $this->back('bad', self::SLOW_DOWN);
        }
        if ($api->member() === null || $api->member() === '') {
            [$ok, $who] = $this->ask($api);
            if (!$ok) {
                return $this->back('bad', $who.' Our network is read once the Bridge has said whose key this is.');
            }
        }
        [$ok, $text] = $this->readNetwork($net);
        if ($ok) {
            $this->note('our network read');
        }

        return $this->back($ok ? 'ok' : 'bad', $text);
    }

    /** One run now: what the hourly cron of phpVMS does. */
    public function sync(Settings $settings, Freight $freight)
    {
        if (($no = $this->closed($settings, true)) !== null) {
            return $this->back('bad', $no.' Nothing was done.');
        }
        if ($this->tooOften('sync')) {
            return $this->back('bad', self::SLOW_DOWN);
        }
        $r = $freight->run(self::SYNC_BUDGET);
        if (!$r['ran'] || $r['why'] !== '') {
            return $this->back('bad', 'The run did not go through: '.($r['why'] !== '' ? $r['why'] : 'it could not start').'.');
        }
        $parts = [];
        foreach (['picked' => 'taken for a booking', 'claimed' => 'confirmed by the Bridge', 'delivered' => 'delivered', 'released' => 'given back', 'lost' => 'no longer ours', 'moved' => 'flown on', 'recovered' => 'found again', 'by_hand' => 'taken on the Bridge itself', 'left' => 'bookings left to the site\'s own freight rules'] as $k => $word) {
            if ((int) $r[$k] > 0) {
                $parts[] = $word.' '.(int) $r[$k];
            }
        }
        $stopped = ['auth' => 'the Bridge does not accept the key', 'silent' => 'the Bridge did not answer', 'time' => 'the time ran out - the rest is done by the next run'][$r['stopped']] ?? '';
        $this->note('a run by hand: requests '.(int) $r['calls']);

        return $this->back($stopped === '' ? 'ok' : 'bad', 'Run made: '.($parts ? implode(', ', $parts) : 'nothing to do').'; requests to the Bridge: '.(int) $r['calls'].'.'
            .($stopped !== '' ? ' It stopped early: '.$stopped.'.' : ''));
    }

    /** What "remove all data" would do. */
    public function removal(Lifecycle $life)
    {
        return view(Meta::VIEWS.'::admin.remove', ['plan' => $life->removalPlan(), 'confirm' => self::CONFIRM, 'message' => session(self::FLASH), 'done' => null]);
    }

    /** Remove all data of the module and switch it off. */
    public function remove(Request $request, Lifecycle $life)
    {
        if (trim((string) $request->input('confirm')) !== self::CONFIRM) {
            return redirect('/'.Meta::ADMIN_PREFIX.'/remove')->with(self::FLASH, ['bad', 'Nothing was removed: type '.self::CONFIRM.' to confirm.']);
        }
        if ($this->tooOften('remove')) {
            return redirect('/'.Meta::ADMIN_PREFIX.'/remove')->with(self::FLASH, ['bad', self::SLOW_DOWN]);
        }
        try {
            $done = $life->removeAllData();
        } catch (\Throwable $e) {
            $this->note('the data was NOT removed: '.class_basename($e), 'error');

            return redirect('/'.Meta::ADMIN_PREFIX.'/remove')->with(self::FLASH, ['bad', 'The data could not be removed. Nothing more was changed; look at the log of the site.']);
        }
        $this->note('all data of the module removed; the module is switched off');

        return view(Meta::VIEWS.'::admin.remove', ['plan' => null, 'confirm' => self::CONFIRM, 'message' => null, 'done' => $done]);
    }

    /* ---------------------------------------------------------------- inside */

    /**
     * Pressed too often? Counts this press. The count is the module's own, one for each action and administrator;
     * a site whose cache does not work is not held up by it.
     */
    protected function tooOften(string $what): bool
    {
        try {
            $key = 'interlinebridge.press.'.$what.'.'.(int) auth()->id();
            if (RateLimiter::tooManyAttempts($key, self::PRESSES[$what] ?? 6)) {
                return true;
            }
            RateLimiter::hit($key, 60);
        } catch (\Throwable $e) {
            /* no cache - no count */
        }

        return false;
    }

    /** Why the Bridge cannot be asked from this page right now, or null. */
    protected function closed(Settings $settings, bool $needKey): ?string
    {
        if ($settings->isCopy()) {
            return 'This is a copy of the site the key was stored on: the Bridge is never contacted from here.';
        }
        if (!$settings->on('enabled')) {
            return 'The connection to the Bridge is off.';
        }
        if ($needKey && !$settings->hasKey()) {
            return 'No API key is stored.';
        }

        return null;
    }

    /** GET /me: [did the Bridge name our airline, what to tell the administrator]. */
    protected function ask(BridgeApi $api): array
    {
        try {
            $a = $api->me();
            $who = $api->member();
        } catch (\Throwable $e) {
            return [false, 'The Bridge could not be asked.'];
        }
        if ($a->ok()) {
            if ($who !== null && $who !== '') {
                $name = BridgeParse::memberName($a->data);
                $this->note('the Bridge confirmed the key');

                return [true, 'The Bridge confirms: the key belongs to '.$who.($name !== '' ? ' ('.$name.')' : '').'.'];
            }

            return [false, 'The Bridge answered, but did not say whose key this is. The site only reads; it takes nothing.'];
        }

        return [false, match ($a->kind) {
            BridgeAnswer::AUTH => 'The Bridge does not accept this key (answer '.$a->status.'). Make a new key on its Connection page and paste it here.',
            BridgeAnswer::NET => 'The Bridge did not answer in time. Try again in a minute.',
            BridgeAnswer::SERVER => 'The Bridge is unwell right now (answer '.$a->status.'). Try again later.',
            default => 'The Bridge did not confirm the key (answer '.$a->status.').',
        }];
    }

    /** Read our network: [was it read, what to tell the administrator]. */
    protected function readNetwork(Network $net): array
    {
        $n = null;
        try {
            $n = $net->refresh(microtime(true) + self::NETWORKS_BUDGET);
        } catch (\Throwable $e) {
            $n = null;
        }
        if ($n === null) {
            return [false, 'Our network was not read: the Bridge did not answer in time, or it shows no page of our airline yet. The last reading stays in use.'];
        }
        $ours = 0;
        $airports = 0;
        try {
            foreach ($net->ours() as $list) {
                $ours++;
                $airports += count((array) $list);
            }
        } catch (\Throwable $e) {
            /* the page shows the network itself */
        }

        return [true, 'Our network on the Bridge: '.$ours.' '.($ours === 1 ? 'gateway' : 'gateways').', '.$airports.' '.($airports === 1 ? 'airport' : 'airports').'.'];
    }

    protected function back(string $kind, string $text)
    {
        return redirect('/'.Meta::ADMIN_PREFIX)->with(self::FLASH, [$kind, $text]);
    }

    /** One line in the site log: who changed what on this page. Never the key, never a pilot. */
    protected function note(string $what, string $level = 'info'): void
    {
        try {
            Log::{$level}(Meta::LOG_MARK.'admin: '.$what.' (administrator #'.(int) auth()->id().')');
        } catch (\Throwable $e) {
            /* no log - the page works on */
        }
    }
}
