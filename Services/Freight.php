<?php

namespace Modules\InterlineBridge\Services;

use App\Models\Enums\PirepState;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\InterlineBridge\Models\Lot;
use Modules\InterlineBridge\Models\PayloadPlan;
use Modules\InterlineBridge\Support\Diversion;
use Modules\InterlineBridge\Support\Meta;

/**
 * PARTNER FREIGHT - WHAT THE SITE DOES WITH THE BRIDGE BY ITSELF.
 *
 * The airline is a member of the Interline Bridge. Its partners leave freight at its gateways for the airports
 * it flies on to; the site carries that freight on the flights its pilots book.
 *
 * THE RULES:
 *  1. A booking of a flight out of one of our gateways to an airport we carry freight to claims the partner
 *     freight that waits there for that airport - as much as the aircraft has room for. The Bridge is told the
 *     pilot's id and the flight - no name.
 *     The aircraft may become known only later - a SimBrief plan, another aircraft in the booking, the flight opened
 *     in ACARS: then the freight is looked at again at once (1.0.4), until the aircraft leaves the gate.
 *  2. The booking is gone and no flight came of it (or its report was rejected, cancelled, deleted) - Release.
 *     phpVMS removes the booking when the report is FILED - that is a flight, not a refusal.
 *  3. An accepted report that lands at the destination of a piece - Delivered. A landing anywhere else (an
 *     alternate) leaves the piece on board: it flies on with the next report out of that airport.
 *  4. Afterwards the site reads what became of the pieces it holds: the Bridge takes a piece back when it was not
 *     delivered in the give-back time of the airline, and somebody may deliver it by hand on the Bridge's page.
 *  5. (1.0.3) Freight our airline took by hand on the Bridge's page - claimed there, or delivered there - is freight
 *     of our airline all the same: the site writes it down "by hand" (the list of what we carry, the delivered
 *     feed) so that the lists of the pilots show it. It never gives such a piece back and never delivers it: that
 *     stays with whoever took it on the Bridge.
 *
 * HOW IT IS BUILT: ONE RUN THAT LOOKS AT THE FACTS. Nothing here depends on catching an event. A run reads the
 * bookings, the reports and the lots as they are now and brings the lots (and through them the Bridge) in line.
 * Events only ask for a run soon (after the answer of the site); the hourly cron of phpVMS runs it anyway. A
 * missed event, a Bridge that is down, a run that died half-way - the next run picks everything up, and running
 * twice changes nothing.
 *
 * THE QUEUE IS THE LOTS. A lot whose `want` is set is a request the Bridge has not answered yet; it is repeated
 * (1, 2, 4 ... 60 minutes apart) until the Bridge says yes or no. There is no other queue to lose.
 *
 * The legacy policy allocates by booking. Payload policies allocate during SimBrief preparation and require a
 * confirmed load for delivery. Fares and finances stay as phpVMS made them.
 *
 * THE GIVE-BACK TIME. A piece we claimed and did not deliver is taken back by the Bridge after the hours set on
 * our Connection page there; the Bridge counts them from its own record of the claim. So the claim time the site
 * keeps is the Bridge's (the answer to the claim and the list of what we carry both name it), and the moment a
 * piece goes back is told to the pages (heldBy: `fly_by`): the time our crew page on the Bridge names for that
 * very piece when it has been read since the claim, otherwise the claim time and our give-back hours as last read
 * (the Bridge adds the two itself). Nothing is told when there is nothing to go by - a time made up would be a
 * promise to a pilot.
 *
 * Nothing here throws into a booking or into the acceptance of a report: run(), tick() and later() swallow
 * everything and leave a line in the log.
 */
class Freight
{
    public const BUSY = 'interlinebridge.busy';

    public const BUSY_TTL = 180;

    /** Set when a run made right after a page could not finish its work; the next tick of the cron takes it up. */
    public const AGAIN = 'interlinebridge.again';

    public const AGAIN_TTL = 7200;

    /** A request that has failed this many times is given up (about eight days of hourly repeats). */
    public const MAX_TRIES = 200;

    /** How many single shipments are asked about in one run when a list of the Bridge does not show them. */
    public const ASK_SINGLY = 5;

    /** Why a piece is ours no more, as followHeld() found it (`last_error` of a piece in state "lost"). */
    public const LOST_TIMER = 'the Bridge took it back (give-back time)';

    public const LOST_OTHER = 'another airline carries it now';

    public const LOST_GONE = 'the Bridge no longer knows this piece';

    /** A run made right after a page: seconds it may take, and seconds it waits for one answer of the Bridge. */
    public const AFTER_PAGE = 9;

    public const AFTER_PAGE_WAIT = 4;

    /**
     * A run made right after a page finds another run at work: seconds it waits for that run to finish. Without
     * the wait a booking made in the very second of the hourly run would get its freight only an hour later.
     */
    public const AFTER_PAGE_LOCK = 3;

    /** 1.0.4: a page of the administrator and the whole run right after it (soon) - seconds they may take together. */
    public const SOON = 25;

    /**
     * Seconds the clock of the Bridge may be ahead of ours for a time of its to be taken as it stands. A claim
     * time further ahead is not taken: it would promise a pilot more time than he has.
     */
    public const CLOCKS = 300;

    /** The flight types of phpVMS that carry freight: F, H, A, M, and cargo in the cabin Q, R, L. */
    public const CARGO_TYPES = ['F', 'H', 'A', 'M', 'Q', 'R', 'L'];

    /** No more pieces than this are read to put the freight the airline carries in order (airlineHeld). */
    public const HELD_READ = 500;

    /** What waits at our gateways, as the hourly run last read it - for the page of the pilots. */
    public const WAITING_FILE = 'waiting.json';

    /** 1.0.3: where the delivered feed was read up to (its next_since), in the folder of the module. */
    public const FEED_FILE = 'delivered.json';

    /** The first reading of the delivered feed goes this many days back; later readings go on from where it stopped. */
    public const FEED_DAYS = 30;

    /** Deliveries asked for in one request of the feed, and requests of the feed in one run at most. */
    public const FEED_LIMIT = 200;

    public const FEED_PAGES = 3;

    /** The waiting lists of no more gateways than this are read in one hour. */
    public const MAX_GATEWAYS = 12;

    /** No more waiting pieces than this are kept for one gateway. */
    public const MAX_WAITING = 200;

    protected float $deadline = 0.0;

    /** The piece truth() has just read (answer() takes the claim time from it), or null. */
    protected ?array $seen = null;

    protected array $report = [];

    /** Waiting lists read in this run: gateway => pieces or null (unreadable). */
    protected array $waiting = [];

    protected array $idents = [];

    /** Cargo capacity of subfleets worked out in this run: id => kilograms or null. */
    protected array $holds = [];

    /** Kilograms in one weight unit of the site, read once (forget() makes it read again). */
    protected ?float $unit = null;

    /** Our code on the Bridge for the length of one run. */
    protected string $me = '';

    /** When a run made right after a page last tried to read our network while there was none (see run). */
    public const NET_TRIED = 'interlinebridge.net.tried';

    public const NET_TRIED_TTL = 600;

    /** Pilots a run has been asked for in this request and has not been made yet. */
    protected static array $asked = [];

    /** 1.0.4: a whole run has been asked for in this request and has not been made yet (soon). */
    protected static bool $soon = false;

    public function __construct(
        protected Settings $settings,
        protected BridgeApi $api,
        protected Network $net
    ) {
    }

    /**
     * Ask for a run right after the answer of the site (a booking was made or removed, a report was accepted or
     * turned down). Costs the page nothing; does nothing when the connection is switched off.
     */
    public function later(?int $userId = null): void
    {
        try {
            $k = (string) ($userId ?? 0);
            if (isset(self::$asked[$k]) || !Lot::ready() || !$this->settings->on('enabled')) {
                return;
            }
            self::$asked[$k] = true;
            app()->terminating(function () use ($userId, $k) {
                unset(self::$asked[$k]);
                $this->run(self::AFTER_PAGE, $userId, false, self::AFTER_PAGE_WAIT);
            });
        } catch (\Throwable $e) {
            $this->log('error', 'later: '.mb_substr($e->getMessage(), 0, 200));
        }
    }

    /**
     * 1.0.4: ask for one whole run - what the hourly run does - right after the answer of the site. For the
     * administrator who has just made the connection or turned a switch on: what waits at our gateways is on the page
     * of the pilots at once, and the bookings made before are looked at now, not with the next hour. One run a request,
     * however often it is asked for; nothing without a key or with the connection switched off. Never throws.
     */
    public function soon(): void
    {
        try {
            if (self::$soon || !Lot::ready() || !$this->settings->on('enabled') || !$this->settings->hasKey()) {
                return;
            }
            self::$soon = true;
            app()->terminating(function () {
                self::$soon = false;
                $spent = microtime(true) - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
                $this->run((int) max(self::AFTER_PAGE, self::SOON - $spent));
            });
        } catch (\Throwable $e) {
            $this->log('error', 'soon: '.mb_substr($e->getMessage(), 0, 200));
        }
    }

    /**
     * The five-minute step of the cron: a run only when something is waiting to be done - a request the Bridge
     * has not answered whose turn has come, or a run after a page that could not finish. Otherwise nothing is
     * asked of anybody. Returns the report of the run, or null when there was nothing to do. Never throws.
     */
    public function tick(int $budget = 20): ?array
    {
        try {
            if (!Lot::ready() || !$this->settings->on('enabled')) {
                return null;
            }
            $now = Carbon::now('UTC');
            $due = Lot::whereNotNull('want')->where(function ($w) use ($now) {
                $w->whereNull('next_try_at')->orWhere('next_try_at', '<=', $now);
            })->exists();
            if (!$due && !Cache::has(self::AGAIN)) {
                return null;
            }
        } catch (\Throwable $e) {
            $this->log('error', 'tick: '.mb_substr($e->getMessage(), 0, 200));

            return null;
        }

        return $this->run($budget, null, false);
    }

    /** Confirm freight for one SimBrief generation within the browser's preparation window. */
    public function plan(PayloadPlan $plan): array
    {
        return $this->run(9, (int) $plan->user_id, false, 2, $plan);
    }

    /**
     * One run. $budget - seconds it may take (a request is started only while the time for its answer is left);
     * $onlyUser - look at the bookings of one pilot only (after a page); $follow - also read what became of the
     * pieces we hold, our network and what waits at our gateways (the hourly run); $wait - seconds to wait for
     * one answer of the Bridge in this run.
     * Returns the report of the run; never throws.
     */
    public function run(int $budget = 40, ?int $onlyUser = null, bool $follow = true, ?int $wait = null, ?PayloadPlan $plan = null): array
    {
        $this->report = [
            'ran' => false, 'why' => '', 'picked' => 0, 'claimed' => 0, 'released' => 0, 'delivered' => 0, 'lost' => 0, 'moved' => 0,
            'recovered' => 0, 'by_hand' => 0, 'left' => 0, 'waits' => 0, 'stopped' => '', 'calls' => 0,
        ];
        try {
            if (!Lot::ready()) {
                $this->report['why'] = 'no table';

                return $this->report;
            }
            if (!$this->lock($onlyUser !== null ? self::AFTER_PAGE_LOCK : 0)) {
                $this->report['why'] = 'another run is at work';
                if ($onlyUser !== null) {
                    $this->leftover(true, false);   // the run at work may have read the bookings before this one was made
                }

                return $this->report;
            }
        } catch (\Throwable $e) {
            $this->report['why'] = 'cannot start';
            $this->log('error', 'run: '.mb_substr($e->getMessage(), 0, 200));

            return $this->report;
        }

        $calls0 = $this->api->calls;
        $patience = $this->api->patience($wait);
        try {
            $this->deadline = microtime(true) + max(2, $budget);
            $this->waiting = [];
            $this->forget();
            $this->me = '';
            $this->report['ran'] = true;

            /* what the reports say - the database only */
            $this->settlePieces();
            $staleClaims = $plan && Lot::managed()->where('payload_bid_id', $plan->bid_id)
                ->where('state', Lot::WAITING)->where('want', Lot::CLAIMED)
                ->update(['want' => Lot::RELEASED, 'tries' => 0, 'next_try_at' => null]) > 0;
            if ($staleClaims) {
                // An earlier generation may have reached the Bridge before losing its claim response.
                $this->report['why'] = 'an earlier generation has unconfirmed claims to return';
            }
            if ($follow && Schema::hasTable(Meta::PAYLOAD_PLANS)) {
                PayloadPlan::where('updated_at', '<', Carbon::now()->subDays(7))->whereNotExists(function ($query) {
                    $query->from(Meta::TABLE)->whereColumn(Meta::TABLE.'.payload_bid_id', Meta::PAYLOAD_PLANS.'.bid_id')->whereIn('state', Lot::HELD);
                })->delete();
            }

            if ($this->api->ready()) {
                $this->who($follow);
                if ($this->report['stopped'] === '' && $this->me !== '') {
                    /* our network. The hourly run reads it before it looks at the bookings: everything - the names of
                       the members too - once a day, and our own page alone in the hours between (1.0.1: the network
                       and the give-back time are changed on the Connection page at any moment, and the site follows
                       within the hour). A run after a page reads it only while there is none to go by at all (the
                       first booking after the key was stored), and that not more often than once in ten minutes: a
                       Bridge that shows no page of ours is not asked at every click */
                    if ($this->net->due() && ($follow || (!$this->net->known() && $this->mayTryNet())) && $this->time()) {
                        if ($this->net->refresh($this->deadline) === null) {
                            $this->log('warning', 'our network could not be read from the Bridge; the stored one stays');
                        }
                    } elseif ($follow && $this->net->oursDue() && $this->time()) {
                        $this->net->refreshOurs($this->deadline);
                    }
                    if (!$staleClaims && $this->settings->on('claim') && ($plan || $this->settings->payloadPolicy() === Settings::LEGACY)) {
                        $this->pick($onlyUser, $plan);
                    }
                    $this->send($plan);
                    if ($follow && $this->report['stopped'] === '') {
                        $this->follow();
                    } elseif (!$follow && !$plan) {
                        $this->afterClaim();
                    }
                } elseif ($this->report['stopped'] === '') {
                    $this->report['why'] = 'the Bridge has not said whose key this is';
                }
            } else {
                $this->report['why'] = $this->settings->isCopy() ? 'this is a copy of the site' : 'the connection to the Bridge is switched off';
            }
        } catch (\Throwable $e) {
            $this->report['why'] = 'failed';
            $this->log('error', 'run: '.mb_substr($e->getMessage(), 0, 300).' at '.basename($e->getFile()).':'.$e->getLine());
        } finally {
            $this->api->patience($patience);
            try {
                Cache::forget(self::BUSY);
            } catch (\Throwable $e) {
                /* the lock runs out by itself */
            }
        }
        $this->report['calls'] = $this->api->calls - $calls0;
        /* a run that could not finish - the Bridge was silent, the time ran out, the run broke - is taken up by the
           next tick of the cron; a run that got through everything clears the mark */
        $this->leftover($this->report['why'] === 'failed' || in_array($this->report['stopped'], ['silent', 'time'], true), $onlyUser === null);
        $this->note();

        return $this->report;
    }

    /**
     * Set or clear the mark "a run has work left" (tick). Only a run that looked at the bookings of every pilot
     * and got through everything clears it: a run for one pilot says nothing about the others.
     */
    protected function leftover(bool $left, bool $everybody): void
    {
        try {
            if ($left) {
                Cache::put(self::AGAIN, 1, self::AGAIN_TTL);
            } elseif ($everybody && $this->report['ran'] && $this->report['why'] === '' && $this->report['stopped'] === '') {
                Cache::forget(self::AGAIN);
            }
        } catch (\Throwable $e) {
            /* no cache - the hourly run does the work anyway */
        }
    }

    protected function mayTryNet(): bool
    {
        try {
            return Cache::add(self::NET_TRIED, 1, self::NET_TRIED_TTL);
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Who we are on the Bridge, for this run. The Bridge is asked when it has never said it for the key in use,
     * and once a day in the hourly run; otherwise the answer on the disk stands.
     */
    protected function who(bool $follow): void
    {
        $me = $this->api->member();
        if ($me === null || ($follow && $this->api->meDue())) {
            if (!$this->time()) {
                return;
            }
            $a = $this->api->me();
            if ($a->kind === BridgeAnswer::AUTH) {
                $this->report['stopped'] = 'auth';
            }
            $this->silent($a);
            $me = $this->api->member();
        }
        $this->me = (string) $me;
    }

    /**
     * A run made right after a page has just had a claim confirmed: the pilot's next page tells him the moment
     * the piece goes back, so our crew page on the Bridge is read now when its last reading is not of this hour -
     * the give-back time may have been changed there since, and the page names the moment for this very piece.
     * One open request, after everything else, and only when the run has the time for it.
     */
    protected function afterClaim(): void
    {
        if ($this->report['claimed'] > 0 && $this->report['stopped'] === '' && $this->net->oursDue() && $this->time()) {
            $this->net->refreshOurs($this->deadline);
        }
    }

    /** One run at a time. $wait - seconds to wait for a run that is at work now (0 - step aside at once). */
    protected function lock(int $wait): bool
    {
        $until = microtime(true) + $wait;
        while (!Cache::add(self::BUSY, 1, self::BUSY_TTL)) {
            if (microtime(true) >= $until) {
                return false;
            }
            usleep(200000);
        }

        return true;
    }

    /* =========================================================== 1. bookings -> pieces to claim */

    /** Bookings of flights out of our gateways take the partner freight waiting there for the airport of arrival. */
    protected function pick(?int $onlyUser, ?PayloadPlan $plan = null): void
    {
        $net = $this->net->ours();
        $gateways = array_keys($net);
        if (!$gateways) {
            return;
        }
        $q = DB::table('bids as b')->join('flights as f', 'f.id', '=', 'b.flight_id')->join('airlines as a', 'a.id', '=', 'f.airline_id')
            ->whereNull('f.deleted_at')->whereIn('f.dpt_airport_id', $gateways);
        if ($airlines = $this->settings->airlines()) {
            $q->whereIn('a.icao', $airlines);
        }
        if ($onlyUser !== null) {
            $q->where('b.user_id', $onlyUser);
        }
        if ($plan) {
            $q->where('b.id', $plan->bid_id);
        }
        $bookings = $q->orderBy('b.id')->limit(200)->get([
            'b.id as bid', 'b.user_id', 'b.flight_id', 'b.aircraft_id', 'b.created_at as booked', 'f.dpt_airport_id as dpt', 'f.arr_airport_id as arr',
            'f.flight_type', 'f.airline_id',
        ]);

        foreach ($bookings as $b) {
            if ($this->report['stopped'] !== '') {
                return;
            }
            if (!$this->carries($b->flight_type)) {
                continue;
            }
            $gw = strtoupper((string) $b->dpt);
            $arr = strtoupper((string) $b->arr);
            if (!in_array($arr, $net[$gw] ?? [], true)) {
                continue;   // not an airport we carry freight to from this gateway
            }
            $flown = $this->opened((int) $b->user_id, (string) $b->flight_id);
            if ($flown === false || ($plan && $flown !== null)) {
                continue;   // the flight has begun - what was not claimed by now does not fly on it
            }
            $b->flown = $flown;   // the aircraft it was opened with in ACARS, when it stands at the gate
            if ($this->left((int) $b->user_id, (string) $b->flight_id, $gw, $arr)) {
                $this->report['left']++;
                continue;   // the site carries freight on this booking by rules of its own
            }
            $remaining = $plan ? $this->adoptReservations($plan, $gw, $arr) : 0;
            if ($plan && $remaining <= 0) {
                continue;
            }
            $pieces = $this->waitingAt($gw);
            if (!$pieces) {
                continue;
            }
            foreach ($pieces as $p) {
                if ($p['gw'] !== $gw || $p['dest'] !== $arr) {
                    continue;
                }
                if ($p['from'] === $this->me || ($p['status'] !== '' && $p['status'] !== 'waiting')) {
                    continue;   // our own freight waits there for the partners, not for us
                }
                if (BridgeParse::isTest($p)) {
                    continue;   // left for trying the calls of the API - not freight
                }
                $old = Lot::where('shipment_id', $p['id'])->first();
                if ($old && !in_array($old->state, [Lot::RELEASED, Lot::LOST], true)) {
                    continue;   // already somebody's piece (or delivered)
                }
                if ($old && $old->state === Lot::LOST && (int) $old->user_id === (int) $b->user_id && (string) $old->flight_id === (string) $b->flight_id
                    && $old->updated_at && (!$b->booked || Carbon::parse($b->booked, 'UTC')->lte($old->updated_at))) {
                    /* this very booking has lost the piece already - the Bridge took it back after its give-back
                       time, or gave it to somebody else. A booking that only stands must not take it again and
                       again: the give-back time of the Bridge would mean nothing. A booking made after that may. */
                    continue;
                }
                $weight = $plan ? PayloadCapacity::weight($p['lb'], $p['kg'], $plan->load['factor']) : $p['kg'];
                if ($plan ? ($weight <= 0 || $weight > $remaining) : $weight > $this->room($b)) {
                    continue;   // no room for it on this flight - it waits for the next one
                }
                if ($this->left((int) $b->user_id, (string) $b->flight_id, $gw, $arr, $p)) {
                    continue;   // 1.0.4: the site keeps this piece for a program of its own
                }
                $row = [
                    'state' => Lot::WAITING, 'want' => Lot::CLAIMED,
                    'shipment_id' => $p['id'], 'from_va' => $p['from'] !== '' ? $p['from'] : null, 'carrier_va' => null,
                    'gateway' => $gw, 'dest' => $p['dest'], 'dest_name' => $p['dest_name'], 'what' => $p['what'], 'note' => $p['note'],
                    'shc' => implode(',', $p['shc']), 'lb' => $p['lb'], 'kg' => $p['kg'], 'pcs' => $p['pcs'],
                    'shipper' => $p['shipper'], 'consignee' => $p['consignee'],
                    'user_id' => (int) $b->user_id, 'flight_id' => (string) $b->flight_id, 'pirep_id' => null,
                    'at' => $gw, 'route' => $p['dest'],
                    'tries' => 0, 'next_try_at' => null, 'last_error' => null,
                    /* moved_at: since when the piece stands at `at` - reports filed after it may carry the piece */
                    'claimed_at' => null, 'moved_at' => Carbon::now('UTC'), 'delivered_at' => null, 'seen_at' => Carbon::now('UTC'),
                ];
                if (Lot::hasHand()) {
                    $row += ['by_hand' => false, 'hand_pilot' => null, 'hand_flight' => null];   // the site's own piece from now on
                }
                if ($plan || $old?->payload_bid_id !== null) {
                    $row['payload_bid_id'] = $plan?->bid_id;
                }
                if ($old) {
                    $old->fill($row)->save();
                } else {
                    Lot::create($row);
                }
                $this->report['picked']++;
                $remaining -= $weight;
            }
        }
    }

    private function adoptReservations(PayloadPlan $plan, string $gateway, string $destination): float
    {
        $remaining = $plan->load['limit'];
        $lots = Lot::managed()->where('user_id', $plan->user_id)->where('flight_id', $plan->flight_id)
            ->where('at', $gateway)->where('gateway', $gateway)->where('state', Lot::CLAIMED)->whereNull('want')
            ->where(fn ($query) => $query->whereNull('payload_bid_id')->orWhere('payload_bid_id', $plan->bid_id))
            ->orderBy('id')->get();
        foreach ($lots as $lot) {
            $lot->payload_bid_id = $plan->bid_id;
            $lot->save();
            $weight = PayloadCapacity::weight($lot->lb, $lot->kg, $plan->load['factor']);
            if ($lot->dest === $destination && $weight > 0 && $weight <= $remaining) {
                $remaining -= $weight;
            }
        }

        return $remaining;
    }

    /** The event a site with freight rules of its own listens to (1.0.4). */
    public const ASKS = 'interlinebridge.booking';

    /** A listener of ASKS failed: said in the log once in ten minutes, not at every booking and every page. */
    public const ASK_FAILED = 'interlinebridge.booking.failed';

    public const ASK_FAILED_TTL = 600;

    /**
     * 1.0.4: is this booking - or this piece on this booking - left to the site's own freight rules. A site that
     * carries freight by rules of its own (contracts, charters) keeps a booking for itself with a listener of the
     * event "interlinebridge.booking" that answers false. The listener is given an object: user_id, flight_id, dpt,
     * arr, and shipment and kg - null when the module asks about the booking as a whole, the ID of the shipment on the
     * Bridge and its weight when the module is about to take that very piece for the booking (or to take it up
     * again). Every listener is asked, and one "false" is enough. Nobody listens - everything is the module's, as
     * before 1.0.4. A listener that fails - the booking is left alone in this run: a claim made by two programs at
     * once is worse than a claim made an hour later.
     */
    public function left(int $userId, string $flightId, string $dpt, string $arr, ?array $piece = null): bool
    {
        try {
            $asked = (object) [
                'user_id' => $userId, 'flight_id' => $flightId, 'dpt' => strtoupper($dpt), 'arr' => strtoupper($arr),
                'shipment' => $piece === null ? null : (string) ($piece['id'] ?? ''), 'kg' => $piece === null ? null : (int) ($piece['kg'] ?? 0),
            ];
            $events = Event::getFacadeRoot();
            if (!is_object($events) || !method_exists($events, 'getListeners')) {
                return Event::until(self::ASKS, [$asked]) === false;   // not the dispatcher of Laravel: its own way of asking
            }
            foreach ($events->getListeners(self::ASKS) as $listener) {
                if ($listener(self::ASKS, [clone $asked]) === false) {
                    return true;
                }
            }

            return false;
        } catch (\Throwable $e) {
            $said = false;
            try {
                $said = !Cache::add(self::ASK_FAILED, 1, self::ASK_FAILED_TTL);
            } catch (\Throwable $x) {
                /* no cache - the log is told every time */
            }
            if (!$said) {
                $this->log('warning', 'a listener of '.self::ASKS.' failed, the bookings it was asked about are left alone: '.mb_substr($e->getMessage(), 0, 160));
            }

            return true;
        }
    }

    /** Does a flight of this type carry partner freight, by the choice of the administrator. */
    public function carries($flightType): bool
    {
        if ($this->settings->flights() === 'all') {
            return true;
        }

        return in_array(is_string($flightType) ? strtoupper(trim($flightType)) : '', self::CARGO_TYPES, true);
    }

    /** A flight opened in ACARS stands at the gate for no longer than this many seconds: within the ten minutes underWay() allows. */
    public const GATE = 480;

    /** The statuses of a report before the aircraft moves, as phpVMS names them: initiated, scheduled, boarding, ready to start. */
    public const AT_GATE = ['INI', 'SCH', 'BST', 'RDT'];

    /**
     * 1.0.4: is this booking being flown. Null - no report of it is under way; the aircraft of the report (0 - it names
     * none) - the flight has only just been opened in ACARS and stands at the gate: it is loaded now, and the aircraft
     * is known for certain, also when neither the booking nor a plan named one; false - it has begun. An ACARS that
     * never tells its status leaves the report "initiated" all the way: so the gate is a matter of minutes, too.
     */
    protected function opened(int $userId, string $flightId): int|false|null
    {
        $reports = DB::table('pireps')->where('user_id', $userId)->where('flight_id', $flightId)->whereNull('deleted_at')
            ->whereIn('state', [self::IN_PROGRESS, self::PAUSED])->orderByDesc('created_at')->limit(5)->get(['state', 'status', 'aircraft_id', 'created_at']);
        if ($reports->isEmpty()) {
            return null;
        }
        $since = Carbon::now('UTC')->subSeconds(self::GATE);
        foreach ($reports as $p) {
            if ((int) $p->state !== self::IN_PROGRESS || !in_array((string) $p->status, self::AT_GATE, true)
                || !$p->created_at || Carbon::parse($p->created_at, 'UTC')->lt($since)) {
                return false;
            }
        }

        return (int) $reports->first()->aircraft_id;
    }

    /**
     * Kilograms of partner freight this booking can still take: by the aircraft it was opened with in ACARS, else the
     * aircraft of the booking, else the aircraft of the SimBrief plan, else the smallest hold among those that may fly it.
     */
    protected function room(object $b): int
    {
        $held = (int) Lot::whereIn('state', Lot::HELD)->where('user_id', $b->user_id)->where('flight_id', $b->flight_id)->sum('kg');
        $cap = !empty($b->flown) ? $this->holdOf((string) $b->flight_id, (int) $b->airline_id, (int) $b->flown) : null;
        if ($cap === null) {
            $cap = $b->aircraft_id ? $this->holdOf((string) $b->flight_id, (int) $b->airline_id, (int) $b->aircraft_id) : $this->planHold((int) $b->user_id, (string) $b->flight_id, (int) $b->airline_id);
        }
        if (!$b->aircraft_id && $cap === null) {
            $cap = $this->holdOf((string) $b->flight_id, (int) $b->airline_id);
        }

        return $cap === null ? 0 : max(0, (int) floor($cap * $this->settings->limit('share') / 100) - $held);
    }

    /**
     * The cargo hold of the aircraft of the pilot's SimBrief plan for this flight, in kilograms - null when he has no
     * such plan or no hold is written down for that aircraft (then the smallest hold among the aircraft that may fly
     * the flight counts, as before 1.0.3).
     */
    protected function planHold(int $userId, string $flightId, int $airlineId): ?int
    {
        $plan = $this->planAircraft($userId, $flightId);

        return $plan ? $this->holdOf($flightId, $airlineId, $plan) : null;
    }

    /**
     * How much partner freight this pilot's flight can still take, and why - for the flight page (1.0.3):
     * ['room_kg', 'cap_kg' (null - no cargo hold written down), 'share' (%), 'held_kg' (already his on it),
     *  'by' => 'booking' (the aircraft chosen with the booking), 'plan' (the aircraft of his SimBrief plan) or
     *  'smallest' (no aircraft chosen: the smallest hold among the aircraft that may fly it)]. Never throws.
     */
    public function roomFor(int $userId, $flight): array
    {
        $out = ['room_kg' => 0, 'cap_kg' => null, 'share' => $this->settings->limit('share'), 'held_kg' => 0, 'by' => 'smallest'];
        try {
            $fid = (string) $flight->id;
            $aircraft = $userId > 0 ? DB::table('bids')->where('user_id', $userId)->where('flight_id', $fid)->value('aircraft_id') : null;
            if ($aircraft) {
                $out['by'] = 'booking';
                $out['cap_kg'] = $this->holdOf($fid, (int) $flight->airline_id, (int) $aircraft);
            } else {
                /* the aircraft of his SimBrief plan - when a hold is written down for it; else the smallest hold */
                $out['cap_kg'] = $userId > 0 ? $this->planHold($userId, $fid, (int) $flight->airline_id) : null;
                if ($out['cap_kg'] !== null) {
                    $out['by'] = 'plan';
                } else {
                    $out['cap_kg'] = $this->holdOf($fid, (int) $flight->airline_id);
                }
            }
            $out['held_kg'] = $userId > 0 && Lot::ready()
                ? (int) Lot::whereIn('state', Lot::HELD)->where('user_id', $userId)->where('flight_id', $fid)->sum('kg') : 0;
            $out['room_kg'] = $out['cap_kg'] === null ? 0 : max(0, (int) floor($out['cap_kg'] * $out['share'] / 100) - $out['held_kg']);
        } catch (\Throwable $e) {
            /* nothing to tell */
        }

        return $out;
    }

    /** Is there a table of SimBrief plans with the aircraft in it (phpVMS 7 keeps one). Asked once a process. */
    protected ?bool $plans = null;

    /** The aircraft of the pilot's SimBrief plan for this flight, if he has one that is not flown yet; null - none. */
    protected function planAircraft(int $userId, string $flightId): ?int
    {
        try {
            if ($this->plans === null) {
                $this->plans = \Illuminate\Support\Facades\Schema::hasTable('simbrief') && \Illuminate\Support\Facades\Schema::hasColumn('simbrief', 'aircraft_id')
                    && \Illuminate\Support\Facades\Schema::hasColumn('simbrief', 'flight_id') && \Illuminate\Support\Facades\Schema::hasColumn('simbrief', 'pirep_id');
            }
            if (!$this->plans || $userId <= 0 || $flightId === '') {
                return null;
            }
            $id = DB::table('simbrief')->where('user_id', $userId)->where('flight_id', $flightId)->whereNull('pirep_id')
                ->whereNotNull('aircraft_id')->orderByDesc('created_at')->value('aircraft_id');

            return $id ? (int) $id : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The cargo capacity a flight is counted with, in kilograms: of the aircraft chosen with the booking when one
     * is chosen; otherwise of the smallest hold among the subfleets the flight is flown with; a flight with no
     * list of subfleets - among the subfleets of its airline. Null - no aircraft with a cargo hold is found.
     */
    public function holdOf(string $flightId, int $airlineId, ?int $aircraftId = null): ?int
    {
        /* an aircraft or a subfleet the administrator has deleted (phpVMS keeps the row and marks it) counts for
           nothing, as it does for phpVMS itself */
        $subs = [];
        if ($aircraftId) {
            $sid = DB::table('aircraft as c')->join('subfleets as s', 's.id', '=', 'c.subfleet_id')->where('c.id', $aircraftId)
                ->whereNull('c.deleted_at')->whereNull('s.deleted_at')->value('s.id');
            $subs = $sid ? [(int) $sid] : [];
        }
        if (!$subs) {
            $subs = DB::table('flight_subfleet as fs')->join('subfleets as s', 's.id', '=', 'fs.subfleet_id')->where('fs.flight_id', $flightId)
                ->whereNull('s.deleted_at')->pluck('s.id')->map(fn ($v) => (int) $v)->all();
        }
        if (!$subs) {
            $subs = DB::table('subfleets')->where('airline_id', $airlineId)->whereNull('deleted_at')->orderBy('id')->limit(100)->pluck('id')->map(fn ($v) => (int) $v)->all();
        }
        $cap = null;
        foreach ($subs as $sid) {
            $kg = $this->subfleetKg($sid);
            if ($kg !== null && $kg > 0) {
                $cap = $cap === null ? $kg : min($cap, $kg);
            }
        }

        return $cap;
    }

    /**
     * The cargo capacity of a subfleet in kilograms, or null - none is written down. First the cargo capacity of
     * the subfleet itself; then its cargo fares - the largest of them, not their sum: two cargo fares on one
     * subfleet are two ways to sell the same hold. The capacity a subfleet gives a fare is a number or a percent
     * of the fare's own ("120%"), as phpVMS reads it. The numbers are in the weight unit of the site.
     */
    protected function subfleetKg(int $subfleetId): ?int
    {
        if (array_key_exists($subfleetId, $this->holds)) {
            return $this->holds[$subfleetId];
        }
        $best = 0.0;
        try {
            $own = DB::table('subfleets')->where('id', $subfleetId)->value('cargo_capacity');
            if (is_numeric($own) && (float) $own > 0) {
                $best = (float) $own;
            } else {
                $rows = DB::table('subfleet_fare as sf')->join('fares as f', 'f.id', '=', 'sf.fare_id')
                    ->where('sf.subfleet_id', $subfleetId)->where('f.type', 1)->whereNull('f.deleted_at')
                    ->get(['f.capacity as base', 'sf.capacity as own']);
                foreach ($rows as $r) {
                    $base = is_numeric($r->base) ? (float) $r->base : 0.0;
                    $own = is_string($r->own) || is_numeric($r->own) ? trim((string) $r->own) : '';
                    if ($own === '') {
                        $cap = $base;
                    } elseif (substr($own, -1) === '%') {
                        $pct = rtrim($own, '% ');
                        $cap = is_numeric($pct) ? floor($base * (float) $pct / 100) : 0.0;
                    } else {
                        $cap = is_numeric($own) ? floor((float) $own) : 0.0;
                    }
                    $best = max($best, $cap);
                }
            }
        } catch (\Throwable $e) {
            $best = 0.0;
        }
        $kg = $best > 0 ? (int) floor($best * $this->unitKg()) : null;

        return $this->holds[$subfleetId] = $kg;
    }

    /** Kilograms in one weight unit of the site (the setting "units.weight" of phpVMS: lbs or kg). */
    protected function unitKg(): float
    {
        if ($this->unit === null) {
            try {
                $word = strtolower(trim((string) DB::table('settings')->where('key', 'units.weight')->value('value')));
            } catch (\Throwable $e) {
                $word = '';
            }
            $this->unit = $word === 'kg' ? 1.0 : Meta::LB_KG;
        }

        return $this->unit;
    }

    /** Forget what was worked out about the aircraft of the site (a process that lives longer than one request). */
    public function forget(): void
    {
        $this->holds = [];
        $this->unit = null;
        $this->idents = [];
    }

    /** What waits at a gateway, oldest first; read once a run. Null - the Bridge could not be read. */
    protected function waitingAt(string $gw): ?array
    {
        if (array_key_exists($gw, $this->waiting)) {
            return $this->waiting[$gw];
        }
        if (!$this->time()) {
            return null;
        }
        $a = $this->api->waiting($gw);
        $this->report['waits']++;
        if ($a->kind === BridgeAnswer::AUTH) {
            $this->report['stopped'] = 'auth';
        }
        $this->silent($a);
        $list = $a->ok() ? BridgeParse::pieces($a->data, 'waiting') : null;
        if ($a->ok() && $list === null) {
            $this->log('warning', 'the waiting list of the Bridge is not a list of pieces - nothing is claimed (run: php artisan interline probe)');
        }
        if ($list !== null) {
            usort($list, fn ($x, $y) => [$x['handed'] ?? PHP_INT_MAX, $x['id']] <=> [$y['handed'] ?? PHP_INT_MAX, $y['id']]);
        }

        return $this->waiting[$gw] = $list;
    }

    /* =========================================================== 2. what the reports say (database only) */

    /* the states of a report, as phpVMS names them */
    public const IN_PROGRESS = PirepState::IN_PROGRESS;

    public const PENDING = PirepState::PENDING;

    public const ACCEPTED = PirepState::ACCEPTED;

    public const PAUSED = PirepState::PAUSED;

    /** The pieces we hold: moved by the accepted reports, delivered at their destination, given back when the booking is gone. */
    protected function settlePieces(): void
    {
        /* a piece taken by hand on the Bridge has no booking here: it is not this site's to give back or to deliver */
        foreach (Lot::managed()->whereIn('state', Lot::HELD)->orderBy('id')->limit(500)->get() as $lot) {
            if ($lot->want === Lot::DELIVERED || $lot->want === Lot::RELEASED) {
                continue;   // decided already, the Bridge has only to be told
            }
            if ($lot->payload_bid_id && $lot->at === $lot->gateway) {
                [$keep, $report] = $this->payloadJourney($lot);
                if (!$keep) {
                    // Even an unanswered claim might have reached the Bridge.
                    $lot->fill(['want' => Lot::RELEASED, 'tries' => 0, 'next_try_at' => null])->save();
                } elseif ($report !== null) {
                    $this->fly($lot, $report);
                }
                continue;
            }
            $this->fly($lot);
            if ($lot->want === Lot::DELIVERED) {
                continue;
            }
            if (strcasecmp((string) $lot->at, (string) $lot->gateway) === 0 && !$this->booked($lot)) {
                if ($lot->state === Lot::CLAIMED) {
                    $lot->want = Lot::RELEASED;
                    $lot->tries = 0;
                    $lot->next_try_at = null;
                } else {
                    /* the Bridge never confirmed the claim - there is nothing to give back */
                    $lot->state = Lot::RELEASED;
                    $lot->want = null;
                    $this->report['released']++;
                }
                $lot->save();
            }
        }
    }

    /** Whether to retain a policy reservation, and the accepted report allowed to fly its first leg. */
    private function payloadJourney(Lot $lot): array
    {
        $plan = PayloadPlan::find($lot->payload_bid_id);
        if (!$plan || $plan->state === PayloadPlan::DECLINED) {
            return [false, null];
        }

        $brief = DB::table('simbrief')->where('id', $plan->ofp_id)->where('user_id', $plan->user_id)
            ->where('aircraft_id', $plan->aircraft_id)->first(['pirep_id', 'flight_id']);
        $reports = DB::table('pireps')->where('user_id', $plan->user_id)
            ->where('created_at', '>=', $plan->created_at)
            ->where(function ($query) use ($plan, $brief) {
                $pirepId = $plan->pirep_id ?? $brief?->pirep_id;
                if ($pirepId) {
                    $query->where('id', $pirepId);
                } else {
                    $query->where('flight_id', $plan->flight_id);
                }
            })->where('state', '!=', PirepState::DRAFT)->orderBy('created_at')->orderBy('id');
        $report = $reports->first(['id', 'state', 'aircraft_id', 'dpt_airport_id', 'deleted_at']);
        if ($report || $plan->pirep_id || $brief?->pirep_id) {
            if (!$report || $report->deleted_at || !$plan->includes($lot) || $lot->state !== Lot::CLAIMED
                || (int) $report->aircraft_id !== (int) $plan->aircraft_id || $report->dpt_airport_id !== $lot->at
                || !in_array((int) $report->state, [self::IN_PROGRESS, self::PAUSED, self::PENDING, self::ACCEPTED], true)) {
                return [false, null];
            }
            if (!$brief?->pirep_id && !$plan->pirep_id
                && (!$brief || DB::table('simbrief')->where('user_id', $plan->user_id)->where('id', '!=', $plan->ofp_id)
                    ->where(fn ($query) => $query->where('flight_id', $plan->flight_id)->orWhere('pirep_id', $report->id))->exists())) {
                return [false, null];
            }
            if (!$plan->pirep_id) {
                $plan->update(['pirep_id' => $report->id]);
            }

            return [true, (int) $report->state === self::ACCEPTED ? (string) $report->id : null];
        }

        $bid = DB::table('bids')->where('id', $plan->bid_id)->where('user_id', $plan->user_id)
            ->where('flight_id', $plan->flight_id)->first(['aircraft_id']);
        if (!$bid || ($plan->state !== PayloadPlan::REPLANNING
            && !in_array((int) $bid->aircraft_id, [$plan->load['booked_aircraft'], (int) $plan->aircraft_id], true))) {
            return [false, null];
        }
        if ($plan->state === PayloadPlan::CONFIRMED) {
            return [$brief?->flight_id === $plan->flight_id && $plan->includes($lot), null];
        }
        $started = $plan->state === PayloadPlan::REPLANNING ? $plan->updated_at : $plan->created_at;
        if (!$started->gt(Carbon::now()->subMinutes(PayloadPlanning::PREPARATION_MINUTES))) {
            return [false, null];
        }

        return [$plan->state === PayloadPlan::PREPARING || in_array($lot->id, $plan->load['lots'], true), null];
    }

    /** Carry a piece with every accepted report that took it out of the airport where it stood. */
    protected function fly(Lot $lot, ?string $firstReport = null): void
    {
        for ($i = 0; $i < 8; $i++) {
            $since = $lot->moved_at ?? $lot->created_at;
            if (!$since || !$lot->user_id || !$lot->at) {
                return;
            }
            $stops = $lot->stops();
            $hit = null;
            $reports = DB::table('pireps')->where('user_id', $lot->user_id)->where('state', self::ACCEPTED)->whereNull('deleted_at')
                ->where('dpt_airport_id', $lot->at)->whereRaw('COALESCE(submitted_at, created_at) > ?', [$since->format('Y-m-d H:i:s')])
                ->when($i === 0 && $firstReport !== null, fn ($query) => $query->where('id', $firstReport))
                ->orderByRaw('COALESCE(submitted_at, created_at)')->limit(20)
                ->get(['id', 'flight_id', 'arr_airport_id', 'alt_airport_id', 'notes', DB::raw('COALESCE(submitted_at, created_at) as flown')]);
            foreach ($reports as $p) {
                $arr = strtoupper((string) $p->arr_airport_id);
                if ($arr === '' || strcasecmp($arr, (string) $lot->at) === 0) {
                    continue;
                }
                if (((string) $p->flight_id !== '' && (string) $p->flight_id === (string) $lot->flight_id) || in_array($arr, $stops, true)
                    || $this->divertedWith($p, $stops)) {
                    $hit = $p;
                    break;
                }
            }
            if (!$hit) {
                return;
            }
            $arr = strtoupper((string) $hit->arr_airport_id);
            $lot->at = $arr;
            $lot->pirep_id = (string) $hit->id;
            $lot->moved_at = Carbon::parse($hit->flown, 'UTC');
            if ($arr === strtoupper((string) $lot->dest)) {
                $lot->want = Lot::DELIVERED;
                $lot->tries = 0;
                $lot->next_try_at = null;
                $lot->save();

                return;
            }
            /* an alternate: the piece stays on board */
            $lot->save();
            $this->report['moved']++;
        }
    }

    /**
     * 1.0.4: is a report the flight of this piece that ended at an alternate. phpVMS, when it handles a diversion,
     * takes the flight off the report: such a report was not known for the flight of the piece, the piece stayed
     * written at its gateway and the claim was given back - while the freight was on board. A report carries the piece
     * to the alternate when the programs say it is a diversion (Support\Diversion) and it was going to an airport
     * the piece flies to.
     */
    protected function divertedWith(object $p, array $stops): bool
    {
        $field = null;
        try {
            $field = DB::table('pirep_field_values')->where('pirep_id', $p->id)->where('slug', Diversion::FIELD)->value('value');
        } catch (\Throwable $e) {
            /* the fields of the report cannot be read - the note of phpVMS still says what it says */
        }
        $planned = Diversion::planned($p, $field === null ? null : (string) $field);

        return $planned !== null && in_array($planned, $stops, true);
    }

    /** Is there still a booking or a flight under way for a piece that stands at its gateway. */
    protected function booked(Lot $lot): bool
    {
        if (!$lot->user_id) {
            return false;
        }
        if ($lot->flight_id && DB::table('bids')->where('user_id', $lot->user_id)->where('flight_id', $lot->flight_id)->exists()) {
            return true;
        }

        return $this->underWay($lot);
    }

    /** Is a report that may carry the piece on its way: in the air, paused, or waiting for the administrator. */
    protected function underWay(Lot $lot): bool
    {
        if (!$lot->user_id || !$lot->at) {
            return false;
        }
        $since = ($lot->moved_at ?: ($lot->created_at ?: Carbon::now('UTC')))->copy()->subMinutes(10);

        return DB::table('pireps')->where('user_id', $lot->user_id)->whereNull('deleted_at')
            ->whereIn('state', [self::IN_PROGRESS, self::PENDING, self::PAUSED])
            ->where('dpt_airport_id', $lot->at)->where('created_at', '>=', $since->format('Y-m-d H:i:s'))->exists();
    }

    /* =========================================================== 3. telling the Bridge */

    protected function send(?PayloadPlan $plan = null): void
    {
        $now = Carbon::now('UTC');
        /* first what frees freight for the partners, then what is flown, then what is asked for */
        $lots = Lot::whereNotNull('want')->where(function ($w) use ($now) {
            $w->whereNull('next_try_at')->orWhere('next_try_at', '<=', $now);
        });
        if ($plan) {
            $lots->where('payload_bid_id', $plan->bid_id);
        } elseif (Schema::hasColumn(Meta::TABLE, 'payload_bid_id')) {
            // Background retries must never quietly add a shipment after the form was sent to SimBrief.
            $lots->where(fn ($query) => $query->where('want', '!=', Lot::CLAIMED)->orWhereNull('payload_bid_id'));
        }
        $lots = $lots->orderByRaw("CASE want WHEN 'released' THEN 0 WHEN 'delivered' THEN 1 ELSE 2 END")
            ->orderBy('tries')->orderBy('id')->limit(300)->get();

        foreach ($lots as $lot) {
            if ($this->report['stopped'] !== '') {
                return;
            }
            if (!$this->time()) {
                return;
            }
            if (!$this->take($lot)) {
                continue;
            }
            $a = match ($lot->want) {
                Lot::RELEASED  => $this->api->release((string) $lot->shipment_id),
                Lot::DELIVERED => $this->api->deliver((string) $lot->shipment_id, $this->pilot($lot->user_id), $this->flight($lot)),
                Lot::CLAIMED   => $this->api->claim((string) $lot->shipment_id, $this->pilot($lot->user_id), $this->flight($lot)),
                default        => BridgeAnswer::off('unknown wish'),
            };
            $this->answer($lot, $a);
        }
    }

    /** Mark a lot as being asked about right now, so that no other run asks at the same moment. */
    protected function take(Lot $lot): bool
    {
        $now = Carbon::now('UTC');
        $until = $now->copy()->addSeconds(150);
        $mine = DB::table(Meta::TABLE)->where('id', $lot->id)->where('want', $lot->want)
            ->where(function ($w) use ($now) {
                $w->whereNull('next_try_at')->orWhere('next_try_at', '<=', $now);
            })->update(['next_try_at' => $until]) === 1;
        if ($mine) {
            /* the model has to know what the row holds now, or clearing the mark later would look like no change */
            $lot->next_try_at = $until;
            $lot->syncOriginalAttribute('next_try_at');
        }

        return $mine;
    }

    /** What the Bridge answered to a claim, a release or a delivery of one piece. */
    protected function answer(Lot $lot, BridgeAnswer $a): void
    {
        $now = Carbon::now('UTC');
        $want = $lot->want;
        $this->seen = null;
        $done = function (string $state, ?string $note = null) use ($lot, $now) {
            $lot->state = $state;
            $lot->want = null;
            $lot->tries = 0;
            $lot->next_try_at = null;
            $lot->last_error = $note;
            $lot->seen_at = $now;
            $lot->save();
        };

        if ($a->kind === BridgeAnswer::AUTH) {
            $this->report['stopped'] = 'auth';
            $this->retry($lot, 'the Bridge does not accept the key');

            return;
        }
        if ($a->kind === BridgeAnswer::OFF || $a->retry()) {
            $this->silent($a);
            $this->retry($lot, $a->error);

            return;
        }

        $refusal = $a->error !== '' ? $a->error : 'HTTP '.$a->status;
        /* 409 to a claim or a delivery: the piece is not in the state the request takes it to be in. A request
           that repeats one whose answer never arrived gets the same 409 - and then the piece IS claimed, or
           delivered, by us. So the Bridge is asked what the piece is before anything is concluded; if it cannot
           be asked now, the request waits for its next turn */
        $is = null;
        if ($a->kind === BridgeAnswer::HELD && in_array($want, [Lot::CLAIMED, Lot::DELIVERED], true)) {
            $is = $this->truth($lot);
            if ($is === null || ($is === 'claimed' && $want === Lot::DELIVERED)) {
                /* not known yet - or the piece is still ours and the Bridge would not take the delivery now */
                $this->retry($lot, $refusal);

                return;
            }
        }
        switch ($want) {
            case Lot::CLAIMED:
                if ($a->ok() || $is === 'claimed') {
                    /* the piece as the Bridge has it now: in its yes, or in what it said when asked after a 409 */
                    $lot->claimed_at = $this->since($a->ok() ? BridgeParse::one($a->data) : $this->seen, $now);
                    $lot->carrier_va = $this->me;
                    $done(Lot::CLAIMED);
                    $this->report['claimed']++;
                } else {
                    /* 409 somebody else holds it, 404 it is gone, anything else - the Bridge will not give it to us */
                    $done(Lot::LOST, $refusal);
                    $this->report['lost']++;
                }
                break;
            case Lot::DELIVERED:
                if ($a->ok() || $is === 'delivered') {
                    $lot->delivered_at = $now;
                    $lot->claimed_at = $lot->claimed_at ?: $now;
                    $lot->carrier_va = $this->me;
                    $done(Lot::DELIVERED);
                    $this->report['delivered']++;
                } else {
                    $done(Lot::LOST, $refusal);
                    $this->report['lost']++;
                }
                break;
            case Lot::RELEASED:
                /* given back; 404 / 409 mean it is not ours any more - the same for the site */
                $done(Lot::RELEASED, $a->ok() ? null : $refusal);
                $this->report['released']++;
                break;
        }
    }

    /** The Bridge did not answer (or the switch is off): the same request is repeated later; after MAX_TRIES it is given up. */
    protected function retry(Lot $lot, string $why): void
    {
        $lot->tries = (int) $lot->tries + 1;
        $lot->last_error = mb_substr($why, 0, 190);
        if ($lot->tries >= self::MAX_TRIES) {
            $give = [Lot::CLAIMED => Lot::LOST, Lot::DELIVERED => Lot::LOST, Lot::RELEASED => Lot::RELEASED];
            $lot->state = $give[$lot->want] ?? $lot->state;
            $lot->want = null;
            $lot->next_try_at = null;
            $lot->last_error = mb_substr('given up after '.self::MAX_TRIES.' tries: '.$why, 0, 190);
            $lot->save();

            return;
        }
        $lot->next_try_at = Carbon::now('UTC')->addSeconds((int) min(3600, 60 * (2 ** min(10, $lot->tries - 1))));
        $lot->save();
    }

    /**
     * What the Bridge says a piece is, asked by its id: 'claimed' - we hold it; 'delivered' - delivered, by us;
     * 'other' - anything else (it waits, somebody else has it, the Bridge knows no such piece). Null - the Bridge
     * could not be asked, or its answer could not be read: nothing is known and nothing is concluded.
     */
    protected function truth(Lot $lot): ?string
    {
        if (!$this->time()) {
            return null;
        }
        $one = $this->api->shipment((string) $lot->shipment_id);
        $this->silent($one);
        if ($one->kind === BridgeAnswer::AUTH) {
            $this->report['stopped'] = 'auth';
        }
        if ($one->kind === BridgeAnswer::GONE) {
            return 'other';
        }
        $this->seen = $one->ok() ? BridgeParse::one($one->data) : null;

        return self::standing($this->seen, $this->me);
    }

    /**
     * When our claim of a piece began - by the clock of the Bridge when it says so. The give-back time runs by
     * that clock and from the Bridge's own record of the claim: a claim whose answer got lost on the way began
     * when the Bridge took it, not when the site heard of it. $p - the piece as the Bridge gave it; $else - what
     * stands when the Bridge names no time of a claim of ours: the time the site has already, or now.
     * A time ahead of our clock by more than CLOCKS is not taken, nor one further back than the longest give-back
     * time: neither can be the claim that stands now.
     */
    protected function since(?array $p, Carbon $now, ?Carbon $else = null): Carbon
    {
        $t = is_array($p) && $this->me !== '' && ($p['carrier'] ?? '') === $this->me ? ($p['claimed'] ?? null) : null;
        if (is_int($t) && $t <= $now->getTimestamp() + self::CLOCKS && $t >= $now->getTimestamp() - BridgeParse::GIVEBACK_MAX * 3600) {
            return Carbon::createFromTimestampUTC($t);
        }

        return $else ? $else->copy() : $now->copy();
    }

    /**
     * What a piece (as BridgeParse::piece gives it) is to the member $me: 'claimed' - we hold it, 'delivered' -
     * delivered by us, 'other' - anything else. Null - there is no piece, or its state cannot be read.
     */
    public static function standing(?array $p, string $me): ?string
    {
        if ($p === null || $p['status'] === '') {
            return null;
        }

        return $me !== '' && $p['carrier'] === $me && in_array($p['status'], ['claimed', 'delivered'], true) ? $p['status'] : 'other';
    }

    /* =========================================================== 4. what became of them (the hourly run) */

    protected function follow(): void
    {
        if ($this->report['stopped'] === '') {
            $this->followHeld();
        }
        if ($this->report['stopped'] === '') {
            $this->followDelivered();
        }
        /* while partner freight is on our hands, the give-back time has to be the one the Bridge goes by now: when
           the reading at the start of this run did not come through, our page is asked for once more - after
           everything that looks after the freight itself, and only when the hour has time for it */
        if ($this->report['stopped'] === '' && $this->holds() && $this->net->oursDue() && $this->time()) {
            $this->net->refreshOurs($this->deadline);
        }
        /* last: what waits at our gateways, for the page of the pilots */
        if ($this->report['stopped'] === '') {
            $this->lookAround();
        }
    }

    /** Does the site hold a partner piece the Bridge has confirmed to it. */
    protected function holds(): bool
    {
        return Lot::where('state', Lot::CLAIMED)->exists();
    }

    /** The pieces we hold as the Bridge sees them: given back by its timer, delivered by hand, or held without our knowing. */
    protected function followHeld(): void
    {
        $ours = Lot::whereIn('state', [Lot::CLAIMED, Lot::LOST, Lot::RELEASED])
            ->where('updated_at', '>=', Carbon::now('UTC')->subDays(10))->orderByDesc('id')->limit(400)->get()->keyBy('shipment_id');
        /* 1.0.3: the list is read even when the site holds nothing - a pilot may have claimed freight by hand */
        $hand = Lot::hasHand();
        if (($ours->isEmpty() && !$hand) || !$this->time()) {
            return;
        }
        $a = $this->api->carrying();
        $this->silent($a);
        if ($a->kind === BridgeAnswer::AUTH) {
            $this->report['stopped'] = 'auth';

            return;
        }
        $list = $a->ok() ? BridgeParse::pieces($a->data, 'carrying') : null;
        if ($list === null) {
            return;   // cannot read - nothing is concluded from silence
        }
        $now = Carbon::now('UTC');
        $held = [];
        foreach ($list as $p) {
            $held[$p['id']] = true;
            $lot = $ours->get($p['id']);
            if (!$lot) {
                /* claimed by hand on the Bridge page: written down for the lists, never handled by the site */
                if ($hand) {
                    $this->byHand($p, $now, Lot::CLAIMED);
                }
                continue;
            }
            if ($lot->isByHand()) {
                if ($lot->state !== Lot::CLAIMED) {
                    $this->byHand($p, $now, Lot::CLAIMED);   // taken by hand once more
                } else {
                    $lot->seen_at = $now;
                    $lot->save();
                }
                continue;
            }
            if ($lot->state === Lot::CLAIMED) {
                $lot->claimed_at = $this->since($p, $now, $lot->claimed_at);
                $lot->seen_at = $now;
                $lot->save();
            } elseif ($lot->want === null && ($lot->state === Lot::LOST || $lot->claimed_at === null)) {
                if ($this->left((int) $lot->user_id, (string) $lot->flight_id, (string) $lot->gateway, (string) $lot->dest, $p)) {
                    /* 1.0.4: our airline holds it - through a program of the site itself, not through this lot.
                       Written down for the lists like any piece the module did not take, and never handled */
                    if ($hand) {
                        $this->byHand($p, $now, Lot::CLAIMED);
                    }
                    continue;
                }
                /* the Bridge holds it for us, the site thought it did not (an answer that got lost on the way).
                   A piece the site gave back after a confirmed claim is not taken up again: the list may lag. */
                $lot->state = Lot::CLAIMED;
                $lot->claimed_at = $this->since($p, $now, $lot->claimed_at);
                $lot->carrier_va = $this->me;
                $lot->seen_at = $now;
                $lot->last_error = null;
                $lot->save();
                $this->report['recovered']++;
            }
        }
        /* held by the site, not by the Bridge */
        $asked = 0;
        foreach ($ours as $id => $lot) {
            if ($lot->state !== Lot::CLAIMED || isset($held[$id])) {
                continue;
            }
            if ($lot->want !== null || $this->underWay($lot)) {
                /* Decided already - the Bridge has only to be told: a Delivered that waits for its turn is not
                   thrown away because the Bridge took the piece back meanwhile (the Bridge takes the delivery of
                   a piece that waits), and a Release needs no asking. And a piece whose flight is under way is on
                   board: the report says what became of it, not the clock of the Bridge */
                continue;
            }
            if ($lot->claimed_at && $lot->claimed_at->gt($now->copy()->subMinutes(15))) {
                continue;   // claimed a moment ago - the list may be a little behind
            }
            if ($asked >= self::ASK_SINGLY || !$this->time()) {
                break;
            }
            $asked++;
            $one = $this->api->shipment((string) $id);
            $p = $one->ok() ? BridgeParse::one($one->data) : null;
            if ($one->kind === BridgeAnswer::GONE) {
                $this->drop($lot, self::LOST_GONE, $now);
            } elseif ($p && $p['status'] === 'delivered' && ($p['carrier'] === '' || $p['carrier'] === $this->me)) {
                $lot->state = Lot::DELIVERED;
                $lot->want = null;
                $lot->delivered_at = $p['delivered'] ? Carbon::createFromTimestampUTC($p['delivered']) : $now;
                $lot->seen_at = $now;
                $lot->save();
                $this->report['delivered']++;
            } elseif ($p && ($p['status'] === 'waiting' || $p['status'] === 'delivered' || ($p['status'] === 'claimed' && $p['carrier'] !== '' && $p['carrier'] !== $this->me))) {
                $this->drop($lot, $p['status'] === 'waiting' ? self::LOST_TIMER : self::LOST_OTHER, $now);
            }
        }
    }

    /**
     * 1.0.3 - the delivered feed of the Bridge: the pieces our airline carried and delivered, whoever pressed
     * Delivered. A piece the site did not claim itself (taken by hand on the Bridge's page, or one the site had given
     * back and a pilot of ours took and delivered by hand) is written down as delivered "by hand", so that the list
     * of deliveries says what the Bridge says. The site's own pieces keep their own rules. Read from where the last
     * reading stopped (the first time FEED_DAYS back); no more than FEED_PAGES requests in one run.
     */
    protected function followDelivered(): void
    {
        if (!Lot::hasHand()) {
            return;
        }
        $since = $this->feedSince() ?? (time() - self::FEED_DAYS * 86400);
        $now = Carbon::now('UTC');
        for ($page = 0; $page < self::FEED_PAGES; $page++) {
            if ($this->report['stopped'] !== '' || !$this->time()) {
                return;
            }
            $a = $this->api->delivered($since, self::FEED_LIMIT);
            $this->silent($a);
            if ($a->kind === BridgeAnswer::AUTH) {
                $this->report['stopped'] = 'auth';

                return;
            }
            $list = $a->ok() ? BridgeParse::pieces($a->data, 'deliveries') : null;
            if ($list === null) {
                return;   // cannot read - the next hour asks again from the same moment
            }
            $last = $since;
            foreach ($list as $p) {
                if (is_int($p['delivered']) && $p['delivered'] > $last) {
                    $last = $p['delivered'];
                }
                if ($p['status'] !== 'delivered' || BridgeParse::isTest($p)) {
                    continue;   // a practice piece is no freight
                }
                $lot = Lot::where('shipment_id', $p['id'])->first();
                if ($lot && !$lot->isByHand() && !in_array($lot->state, [Lot::RELEASED, Lot::LOST], true)) {
                    continue;   // the site's own piece: it delivers it itself, or follows it (followHeld)
                }
                if ($lot && $lot->isByHand() && $lot->state === Lot::DELIVERED) {
                    $this->handNames($lot, $p);   // written down already (from the list of what we carry, or twice)
                    continue;
                }
                if ($p['confirmed'] === 'api') {
                    continue;   // delivered through the API - by a site, not by hand: this site keeps its own record of those
                }
                $this->byHand($p, $now, Lot::DELIVERED);
            }
            $next = is_array($a->data) ? BridgeParse::ts($a->data['next_since'] ?? null) : null;
            $since = $next !== null && $next >= $since ? $next : $last;
            $this->feedSave($since);
            if (!is_array($a->data) || ($a->data['more'] ?? false) !== true || !$list) {
                return;
            }
        }
    }

    /**
     * Write down a piece our airline took by hand on the Bridge: claimed (from the list of what we carry) or
     * delivered (from the delivered feed). No pilot and no booking of the site; the pilot ID and the flight as they
     * were typed on the Bridge, when the Bridge says them. A lot of the site for the same piece that is over
     * (given back, lost) becomes this lot; a lot the site still handles is never touched.
     */
    protected function byHand(array $p, Carbon $now, string $state): void
    {
        try {
            if (BridgeParse::isTest($p)) {
                return;
            }
            $lot = Lot::where('shipment_id', $p['id'])->first();
            if ($lot && !$lot->isByHand() && !in_array($lot->state, [Lot::RELEASED, Lot::LOST], true)) {
                return;
            }
            $done = $state === Lot::DELIVERED;
            $row = [
                'state' => $state, 'want' => null, 'by_hand' => true,
                'shipment_id' => $p['id'], 'from_va' => $p['from'] !== '' ? $p['from'] : ($lot->from_va ?? null), 'carrier_va' => $this->me !== '' ? $this->me : null,
                'gateway' => $p['gw'], 'dest' => $p['dest'],
                'dest_name' => $p['dest_name'] !== '' ? $p['dest_name'] : (string) ($lot->dest_name ?? ''),
                'what' => $p['what'] !== '' ? $p['what'] : (string) ($lot->what ?? ''), 'note' => $p['note'] !== '' ? $p['note'] : (string) ($lot->note ?? ''),
                'shc' => $p['shc'] ? implode(',', $p['shc']) : (string) ($lot->shc ?? ''),
                'lb' => $p['lb'], 'kg' => $p['kg'], 'pcs' => $p['pcs'],
                'shipper' => $p['shipper'] !== '' ? $p['shipper'] : (string) ($lot->shipper ?? ''), 'consignee' => $p['consignee'] !== '' ? $p['consignee'] : (string) ($lot->consignee ?? ''),
                'user_id' => null, 'flight_id' => null, 'pirep_id' => null,
                'at' => $done ? $p['dest'] : $p['gw'], 'route' => $p['dest'],
                'tries' => 0, 'next_try_at' => null, 'last_error' => null,
                'claimed_at' => $done ? (is_int($p['claimed']) ? Carbon::createFromTimestampUTC($p['claimed']) : null) : $this->since(array_replace($p, ['carrier' => $this->me]), $now),
                'moved_at' => $now,
                'delivered_at' => $done ? (is_int($p['delivered']) ? Carbon::createFromTimestampUTC($p['delivered']) : $now) : null,
                'seen_at' => $now,
                'hand_pilot' => $p['pilot'] !== '' ? $p['pilot'] : (($lot && $lot->isByHand()) ? $lot->hand_pilot : null),
                'hand_flight' => $p['flight'] !== '' ? $p['flight'] : (($lot && $lot->isByHand()) ? $lot->hand_flight : null),
            ];
            if ($lot) {
                $lot->fill($row)->save();
            } else {
                Lot::create($row);
            }
            $this->report['by_hand']++;
        } catch (\Throwable $e) {
            $this->log('warning', 'freight taken by hand on the Bridge could not be written down: '.mb_substr($e->getMessage(), 0, 160));
        }
    }

    /** The pilot ID and the flight typed on the Bridge, for a lot by hand that does not have them yet. */
    protected function handNames(Lot $lot, array $p): void
    {
        try {
            if ((string) $lot->hand_pilot === '' && $p['pilot'] !== '') {
                $lot->hand_pilot = $p['pilot'];
            }
            if ((string) $lot->hand_flight === '' && $p['flight'] !== '') {
                $lot->hand_flight = $p['flight'];
            }
            if ($lot->isDirty()) {
                $lot->save();
            }
        } catch (\Throwable $e) {
            /* the list shows the piece without them */
        }
    }

    /** Where the delivered feed was read up to; null - never read. */
    protected function feedSince(): ?int
    {
        try {
            $f = $this->settings->path(self::FEED_FILE);
            clearstatcache(true, $f);
            if (!is_file($f) || filesize($f) > 4096) {
                return null;
            }
            $j = json_decode((string) file_get_contents($f), true);
            $t = is_array($j) ? BridgeParse::ts($j['since'] ?? null) : null;

            return $t !== null && $t <= time() + self::CLOCKS ? $t : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function feedSave(int $since): void
    {
        try {
            $f = $this->settings->path(self::FEED_FILE);
            if (!is_dir(dirname($f))) {
                @mkdir(dirname($f), 0775, true);
            }
            $tmp = $f.'.tmp'.bin2hex(random_bytes(4));
            $body = json_encode(['since' => BridgeParse::iso($since), 'at' => time()])."\n";
            if (@file_put_contents($tmp, $body, LOCK_EX) !== false && !@rename($tmp, $f)) {
                @file_put_contents($f, $body, LOCK_EX);
                @unlink($tmp);
            }
        } catch (\Throwable $e) {
            /* the next reading starts from the same moment again - the feed is read by the id of a piece */
        }
    }

    protected function drop(Lot $lot, string $why, Carbon $now): void
    {
        $lot->state = Lot::LOST;
        $lot->want = null;
        $lot->next_try_at = null;
        $lot->last_error = $why;
        $lot->seen_at = $now;
        $lot->save();
        $this->report['lost']++;
    }

    /**
     * What waits at our gateways for the airports we carry freight to - read once an hour and kept for the page of
     * the pilots (waitingNow). A list this run has read already for a booking is not asked for twice. A gateway
     * whose list could not be read keeps what was read before, with its time.
     * No more than MAX_GATEWAYS lists are asked for in one hour. A network of more gateways is read in turn: the
     * lists read longest ago come first (one never read - first of all), the others keep what was read before, so
     * every gateway shows its freight with the time it was read at.
     */
    protected function lookAround(): void
    {
        $net = $this->net->ours();
        if (!$this->net->known()) {
            return;
        }
        $old = $this->waitingFile();
        $out = ['at' => time(), 'gateways' => []];
        $age = [];
        foreach ($net as $gw => $airports) {
            if ($airports) {
                $t = (int) ($old['gateways'][(string) $gw]['at'] ?? 0);
                $age[(string) $gw] = $t > time() ? 0 : $t;   // a time from the future is no reading at all
            }
        }
        asort($age);   // the sort of PHP keeps the order of equal times: the order of the network
        $turn = array_flip(array_slice(array_keys($age), 0, self::MAX_GATEWAYS));
        foreach ($net as $gw => $airports) {
            $gw = (string) $gw;
            if (!$airports) {
                continue;   // no airport is named for this gateway: nothing is taken there
            }
            /* its turn - or this run has its list already (a booking was looked at): then it costs no request */
            $read = isset($turn[$gw]) || array_key_exists($gw, $this->waiting);
            $list = $read && $this->report['stopped'] === '' ? $this->waitingAt($gw) : null;
            if ($list === null) {
                if (isset($old['gateways'][$gw])) {
                    $out['gateways'][$gw] = $old['gateways'][$gw];
                }
                continue;
            }
            $rows = [];
            foreach ($list as $p) {
                if ($p['gw'] !== $gw || !in_array($p['dest'], $airports, true) || $p['from'] === $this->me
                    || ($p['status'] !== '' && $p['status'] !== 'waiting') || BridgeParse::isTest($p)) {
                    continue;
                }
                $rows[] = [
                    'id' => $p['id'], 'from' => $p['from'], 'dest' => $p['dest'], 'dest_name' => $p['dest_name'], 'what' => $p['what'],
                    'shc' => $p['shc'], 'lb' => $p['lb'], 'kg' => $p['kg'], 'pcs' => $p['pcs'], 'handed' => $p['handed'],
                ];
                if (count($rows) >= self::MAX_WAITING) {
                    break;
                }
            }
            $out['gateways'][$gw] = ['at' => time(), 'pieces' => $rows];
        }
        try {
            $f = $this->settings->path(self::WAITING_FILE);
            if (!is_dir(dirname($f))) {
                @mkdir(dirname($f), 0775, true);
            }
            $tmp = $f.'.tmp'.bin2hex(random_bytes(4));
            $body = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
            if (@file_put_contents($tmp, $body, LOCK_EX) !== false && !@rename($tmp, $f)) {
                @file_put_contents($f, $body, LOCK_EX);
                @unlink($tmp);
            }
        } catch (\Throwable $e) {
            /* the page of the pilots shows what was read before */
        }
    }

    /** The file of lookAround() as it stands, checked; a blank one when it is missing or broken. */
    protected function waitingFile(): array
    {
        $blank = ['at' => 0, 'gateways' => []];
        try {
            $f = $this->settings->path(self::WAITING_FILE);
            clearstatcache(true, $f);
            if (!is_file($f) || filesize($f) > 4194304) {
                return $blank;
            }
            $j = json_decode((string) file_get_contents($f), true);
            if (!is_array($j) || !is_int($j['at'] ?? null) || !is_array($j['gateways'] ?? null)) {
                return $blank;
            }
            $out = ['at' => $j['at'], 'gateways' => []];
            foreach ($j['gateways'] as $gw => $g) {
                $gw = strtoupper((string) $gw);
                if (!BridgeParse::isIcao($gw) || !is_array($g) || !is_int($g['at'] ?? null) || !is_array($g['pieces'] ?? null)) {
                    continue;
                }
                $rows = [];
                foreach (array_slice($g['pieces'], 0, self::MAX_WAITING) as $p) {
                    /* the file could have been edited: every piece is read the way an answer of the Bridge is */
                    $x = is_array($p) ? BridgeParse::piece([
                        'id' => $p['id'] ?? null, 'from_va' => $p['from'] ?? null, 'gateway' => $gw, 'dest' => $p['dest'] ?? null,
                        'dest_name' => $p['dest_name'] ?? '', 'description' => $p['what'] ?? '', 'shc' => $p['shc'] ?? [],
                        'lb' => $p['lb'] ?? 0, 'pcs' => $p['pcs'] ?? 1,
                    ]) : null;
                    if ($x !== null) {
                        $rows[] = [
                            'id' => $x['id'], 'from' => $x['from'], 'dest' => $x['dest'], 'dest_name' => $x['dest_name'], 'what' => $x['what'],
                            'shc' => $x['shc'], 'lb' => $x['lb'], 'kg' => $x['kg'], 'pcs' => $x['pcs'],
                            'handed' => is_int($p['handed'] ?? null) ? $p['handed'] : null,
                        ];
                    }
                }
                $out['gateways'][$gw] = ['at' => $g['at'], 'pieces' => $rows];
            }

            return $out;
        } catch (\Throwable $e) {
            return $blank;
        }
    }

    /* =========================================================== what the pages show (read only) */

    /**
     * What waits at our gateways, as the hourly run last read it: ['at' => unix time, 'gateways' => [GW => ['at',
     * 'pieces' => [piece...]]]] - only freight for the airports of our network of NOW, and without the pieces the
     * site has taken since the reading. Read only; the Bridge is not asked.
     */
    public function waitingNow(): array
    {
        $w = $this->waitingFile();
        if (!Lot::ready()) {
            return ['at' => 0, 'gateways' => []];
        }
        $net = $this->net->ours();
        $ids = [];
        foreach ($w['gateways'] as $g) {
            foreach ($g['pieces'] as $p) {
                $ids[] = $p['id'];
            }
        }
        $taken = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (Lot::whereIn('shipment_id', $chunk)->whereIn('state', [Lot::WAITING, Lot::CLAIMED, Lot::DELIVERED])->pluck('shipment_id') as $id) {
                $taken[(string) $id] = true;
            }
        }
        $out = ['at' => $w['at'], 'gateways' => []];
        foreach ($w['gateways'] as $gw => $g) {
            if (!isset($net[$gw])) {
                continue;
            }
            $rows = array_values(array_filter($g['pieces'], fn ($p) => !isset($taken[$p['id']]) && in_array($p['dest'], $net[$gw], true)));
            $out['gateways'][$gw] = ['at' => $g['at'], 'pieces' => $rows];
        }
        ksort($out['gateways']);

        return $out;
    }

    /**
     * Partner pieces a pilot carries right now (claimed or being claimed), for his pages.
     * `claimed_at` - when the claim began by the Bridge's clock (unix time; null - not confirmed yet);
     * `fly_by` - the moment the Bridge takes the piece back if it is not delivered by then (unix time), or null when
     * there is no such moment to tell; `fly_by_from` - 'bridge' or 'hours' (see deadline()), or null.
     */
    public function heldBy(int $userId): array
    {
        if (!Lot::ready()) {
            return [];
        }

        return Lot::whereIn('state', Lot::HELD)->where('user_id', $userId)->orderBy('id')->get()
            ->map(function ($lot) {
                $d = $this->deadline($lot);

                return [
                    'what' => (string) $lot->what, 'note' => (string) $lot->note, 'kg' => (int) $lot->kg, 'lb' => (int) $lot->lb, 'pcs' => (int) $lot->pcs,
                    'shc' => $lot->shcList(), 'from' => (string) $lot->from_va, 'at' => (string) $lot->at, 'gateway' => (string) $lot->gateway,
                    'dest' => (string) $lot->dest, 'dest_name' => (string) $lot->dest_name,
                    'flight_id' => (string) $lot->flight_id, 'confirmed' => $lot->state === Lot::CLAIMED,
                    'claimed_at' => $lot->state === Lot::CLAIMED && $lot->claimed_at ? $lot->claimed_at->getTimestamp() : null,
                    'fly_by' => $d['at'], 'fly_by_from' => $d['from'],
                ];
            })->all();
    }

    /**
     * When the Bridge takes a piece we hold back if it is not delivered by then: ['at' => unix time or null,
     * 'from' => where the time comes from]. Read only.
     *   'bridge'  the time our crew page on the Bridge named for this very piece ("due"), read after the claim
     *             began - the Bridge's own word;
     *   'hours'   the claim time and our give-back hours as last read. The Bridge adds the two itself, so until the
     *             page has been read since the claim this is the same moment.
     * Null - there is no moment to tell: the claim is not confirmed, a Delivered or a Release of the piece is
     * already on its way to the Bridge, our give-back time is not known, or the Bridge names none (0).
     */
    public function deadline(Lot $lot): array
    {
        $none = ['at' => null, 'from' => null];
        try {
            if ($lot->state !== Lot::CLAIMED || $lot->want !== null || !$lot->claimed_at) {
                return $none;
            }
            $since = $lot->claimed_at->getTimestamp();
            $due = $this->net->dueOf((string) $lot->shipment_id);
            /* the page speaks of THIS claim only when it was read after the claim began, and names a moment a
               give-back time could give */
            if ($due !== null && $this->net->oursAt() >= $since && $due > $since && $due <= $since + BridgeParse::GIVEBACK_MAX * 3600) {
                return ['at' => $due, 'from' => 'bridge'];
            }
            $hours = $this->net->giveback();

            return $hours !== null && $hours >= 1 ? ['at' => $since + $hours * 3600, 'from' => 'hours'] : $none;
        } catch (\Throwable $e) {
            return $none;
        }
    }

    /**
     * The earliest moment the Bridge takes back one of the confirmed pieces of a pilot - of one booked flight when
     * $flightId is given - or null when there is none to tell. For the pages: "fly it by".
     */
    public function flyBy(int $userId, ?string $flightId = null): ?int
    {
        $first = null;
        foreach ($this->heldBy($userId) as $p) {
            if ($p['fly_by'] !== null && ($flightId === null || $p['flight_id'] === $flightId) && ($first === null || $p['fly_by'] < $first)) {
                $first = $p['fly_by'];
            }
        }

        return $first;
    }

    /**
     * Partner pieces a booking of this pilot was to carry and carries no more, while that booking still stands -
     * for his pages. Such a booking does not take the piece again by itself (pick): the flight has to be booked
     * anew. `why`: timer - the Bridge took the piece back after its give-back time; other - another airline
     * carries it now; gone - the Bridge knows the piece no more; refused - the Bridge did not give it to us.
     * `had` - the Bridge had confirmed the claim; `at` - when the site learned of the loss (unix time).
     */
    public function lostBy(int $userId): array
    {
        if (!Lot::ready()) {
            return [];
        }
        $booked = [];
        foreach (DB::table('bids')->where('user_id', $userId)->get(['flight_id', 'created_at']) as $b) {
            $booked[(string) $b->flight_id] = $b->created_at ? Carbon::parse($b->created_at, 'UTC') : null;
        }
        if (!$booked) {
            return [];
        }
        $why = [self::LOST_TIMER => 'timer', self::LOST_OTHER => 'other', self::LOST_GONE => 'gone'];
        $out = [];
        foreach (Lot::where('state', Lot::LOST)->where('user_id', $userId)
            ->whereIn('flight_id', array_map('strval', array_keys($booked)))->orderBy('id')->limit(50)->get() as $lot) {
            $since = $booked[(string) $lot->flight_id];
            if (!$lot->updated_at || ($since && $since->gt($lot->updated_at))) {
                continue;   // lost under an earlier booking of the same flight: this one may still take it (pick)
            }
            $out[] = [
                'what' => (string) $lot->what, 'kg' => (int) $lot->kg, 'lb' => (int) $lot->lb, 'pcs' => (int) $lot->pcs, 'shc' => $lot->shcList(),
                'from' => (string) $lot->from_va, 'gateway' => (string) $lot->gateway, 'dest' => (string) $lot->dest, 'dest_name' => (string) $lot->dest_name,
                'flight_id' => (string) $lot->flight_id, 'why' => $why[(string) $lot->last_error] ?? 'refused',
                'had' => $lot->claimed_at !== null, 'at' => $lot->updated_at->getTimestamp(),
            ];
        }

        return $out;
    }

    /**
     * The last pieces delivered, newest first - of one pilot when $userId is given, of all of them otherwise. For
     * the pages. No pilot is named in the rows: freight, airports and airlines only.
     */
    public function lately(int $limit = 20, ?int $userId = null): array
    {
        if (!Lot::ready()) {
            return [];
        }
        $q = Lot::where('state', Lot::DELIVERED);
        if ($userId !== null) {
            $q->where('user_id', $userId);
        }

        return $q->orderByDesc('delivered_at')->orderByDesc('id')->limit(max(1, min(100, $limit)))->get()
            ->map(fn ($lot) => [
                'what' => (string) $lot->what, 'kg' => (int) $lot->kg, 'lb' => (int) $lot->lb, 'pcs' => (int) $lot->pcs, 'shc' => $lot->shcList(),
                'from' => (string) $lot->from_va, 'gateway' => (string) $lot->gateway, 'dest' => (string) $lot->dest, 'dest_name' => (string) $lot->dest_name,
                'delivered_at' => $lot->delivered_at ? $lot->delivered_at->getTimestamp() : null,
            ])->all();
    }

    /**
     * Every partner piece the airline carries right now (claimed or being claimed), whoever the pilot - for the
     * page of the pilots: ['rows' => [...], 'sum' => ['n', 'pcs', 'kg', 'lb'] of all of them, 'more' => how many
     * of them are not among the rows]. The piece the Bridge takes back first comes first; the pieces without such
     * a moment follow, the oldest first. A row is what heldBy() gives, and with it `user_id` (whose piece it is:
     * the page decides whether a pilot is named), `arrived` (the piece stands at its destination already and the
     * Bridge is being told so) and `leaving` (the booking is gone and the piece is being given back to the Bridge).
     */
    public function airlineHeld(int $limit = 50): array
    {
        $out = ['rows' => [], 'sum' => ['n' => 0, 'pcs' => 0, 'kg' => 0, 'lb' => 0], 'more' => 0];
        if (!Lot::ready()) {
            return $out;
        }
        $s = DB::table(Meta::TABLE)->whereIn('state', Lot::HELD)
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(pcs), 0) as pcs, COALESCE(SUM(kg), 0) as kg, COALESCE(SUM(lb), 0) as lb')->first();
        foreach (array_keys($out['sum']) as $k) {
            $out['sum'][$k] = (int) ($s->$k ?? 0);
        }
        $rows = Lot::whereIn('state', Lot::HELD)->orderBy('id')->limit(self::HELD_READ)->get()
            ->map(function ($lot) {
                $d = $this->deadline($lot);

                return [
                    'id' => (string) $lot->shipment_id,
                    'what' => (string) $lot->what, 'note' => (string) $lot->note, 'kg' => (int) $lot->kg, 'lb' => (int) $lot->lb, 'pcs' => (int) $lot->pcs,
                    'shc' => $lot->shcList(), 'from' => (string) $lot->from_va, 'at' => (string) $lot->at, 'gateway' => (string) $lot->gateway,
                    'dest' => (string) $lot->dest, 'dest_name' => (string) $lot->dest_name,
                    'flight_id' => (string) $lot->flight_id, 'confirmed' => $lot->state === Lot::CLAIMED,
                    'claimed_at' => $lot->state === Lot::CLAIMED && $lot->claimed_at ? $lot->claimed_at->getTimestamp() : null,
                    'fly_by' => $d['at'], 'fly_by_from' => $d['from'],
                    'user_id' => (int) $lot->user_id,
                    'arrived' => $lot->want === Lot::DELIVERED && strcasecmp((string) $lot->at, (string) $lot->dest) === 0,
                    'leaving' => $lot->want === Lot::RELEASED,
                    /* 1.0.3: taken by hand on the Bridge - the pilot ID and the flight as typed there, if known */
                    'hand' => $lot->isByHand(), 'hand_pilot' => (string) ($lot->hand_pilot ?? ''), 'hand_flight' => (string) ($lot->hand_flight ?? ''),
                ];
            })->all();
        /* the sort of PHP keeps the order of equal rows: the oldest piece first among those with the same moment */
        usort($rows, fn ($a, $b) => [$a['fly_by'] === null ? 1 : 0, (int) $a['fly_by']] <=> [$b['fly_by'] === null ? 1 : 0, (int) $b['fly_by']]);
        $out['rows'] = array_slice($rows, 0, max(1, min(self::HELD_READ, $limit)));
        $out['more'] = max(0, $out['sum']['n'] - count($out['rows']));

        return $out;
    }

    /**
     * The last pieces the airline delivered, newest first, whoever the pilot - for the page of the pilots. A row
     * is what lately() gives, and with it `user_id`, `flight_id` (the booking the piece was claimed for) and
     * `pirep_id` (the report that brought it to its destination): the page decides whether a pilot is named.
     */
    public function airlineDelivered(int $limit = 20): array
    {
        if (!Lot::ready()) {
            return [];
        }

        return Lot::where('state', Lot::DELIVERED)->orderByDesc('delivered_at')->orderByDesc('id')->limit(max(1, min(100, $limit)))->get()
            ->map(fn ($lot) => [
                'id' => (string) $lot->shipment_id,
                'what' => (string) $lot->what, 'kg' => (int) $lot->kg, 'lb' => (int) $lot->lb, 'pcs' => (int) $lot->pcs, 'shc' => $lot->shcList(),
                'from' => (string) $lot->from_va, 'gateway' => (string) $lot->gateway, 'dest' => (string) $lot->dest, 'dest_name' => (string) $lot->dest_name,
                'delivered_at' => $lot->delivered_at ? $lot->delivered_at->getTimestamp() : null,
                'user_id' => (int) $lot->user_id, 'flight_id' => (string) $lot->flight_id, 'pirep_id' => (string) $lot->pirep_id,
                'hand' => $lot->isByHand(), 'hand_pilot' => (string) ($lot->hand_pilot ?? ''), 'hand_flight' => (string) ($lot->hand_flight ?? ''),
            ])->all();
    }

    /**
     * How much partner freight the airline has delivered: ['all' => ['n', 'pcs', 'kg', 'lb'], 'recent' => the same
     * of the last $days days, 'days' => $days]. Counted from the lots of the site - it begins with the day the
     * module was installed.
     */
    public function airlineTotals(int $days = 30): array
    {
        $zero = ['n' => 0, 'pcs' => 0, 'kg' => 0, 'lb' => 0];
        $days = max(1, min(366, $days));
        $out = ['all' => $zero, 'recent' => $zero, 'days' => $days];
        if (!Lot::ready()) {
            return $out;
        }
        $sum = 'COUNT(*) as n, COALESCE(SUM(pcs), 0) as pcs, COALESCE(SUM(kg), 0) as kg, COALESCE(SUM(lb), 0) as lb';
        $all = DB::table(Meta::TABLE)->where('state', Lot::DELIVERED)->selectRaw($sum)->first();
        $recent = DB::table(Meta::TABLE)->where('state', Lot::DELIVERED)
            ->where('delivered_at', '>=', Carbon::now('UTC')->subDays($days)->format('Y-m-d H:i:s'))->selectRaw($sum)->first();
        foreach (array_keys($zero) as $k) {
            $out['all'][$k] = (int) ($all->$k ?? 0);
            $out['recent'][$k] = (int) ($recent->$k ?? 0);
        }

        return $out;
    }

    /** For the administrator's page and the health check: the switches, the lots by state, what is waiting to be sent. */
    public function status(): array
    {
        $s = $this->settings->all();
        $me = $this->settings->identity();
        $out = [
            'copy' => $s['copy'], 'enabled' => $s['enabled'], 'claim' => $s['claim'], 'file' => $s['file'],
            'airlines' => $s['airlines'], 'flights' => $s['flights'], 'share' => $s['share'],
            'site' => $this->settings->site(), 'bound_to' => $this->settings->boundTo(),
            'has_key' => $this->settings->hasKey(), 'key_state' => $this->settings->keyState(),
            'member' => $me === null ? null : $me['code'], 'member_name' => $me === null ? '' : $me['name'],
            'member_at' => $me === null ? null : BridgeParse::iso((int) $me['at']),
            'table' => Lot::ready(),
            /* when our network was last read: our own page is read every hour, the names of the members once a day */
            'lots' => [], 'pending' => 0, 'failing' => 0, 'networks_at' => BridgeParse::iso($this->net->oursAt() ?: $this->net->at()),
            'last_request' => $this->api->lastRequest(),
            /* the network the site takes freight by, whether there is a reading to go by, and the pairs nobody can fly */
            'net' => $this->net->ours(), 'net_known' => $this->net->known(), 'unserved' => null, 'no_hold' => null,
            /* our give-back time on the Bridge (hours; null - not known, 0 - the Bridge names none), when our crew
               page was last read, the confirmed pieces on our hands and the first of them to go back */
            'giveback' => $this->net->giveback(), 'giveback_at' => BridgeParse::iso($this->net->oursAt()),
            'held' => 0, 'held_timed' => 0, 'next_due' => null, 'held_by_hand' => 0,
            'waiting_at' => BridgeParse::iso((int) $this->waitingFile()['at']),
            /* when the hourly cron of phpVMS last reached the module, and since when the connection is on */
            'cron_at' => BridgeParse::iso((int) $this->settings->clock()), 'on_since' => BridgeParse::iso((int) $this->settings->onSince()),
        ];
        $pairs = $this->pairs();
        if ($pairs !== null) {
            $out['unserved'] = array_keys(array_filter($pairs, fn ($p) => $p['flights'] === 0));
            $out['no_hold'] = array_keys(array_filter($pairs, fn ($p) => $p['flights'] > 0 && !$p['kg']));
        }
        if (!$out['table']) {
            return $out;
        }
        try {
            $first = null;
            /* the pieces the site handles; those taken by hand on the Bridge are counted apart (1.0.3) */
            $out['held_by_hand'] = Lot::hasHand() ? (int) Lot::where('by_hand', true)->where('state', Lot::CLAIMED)->count() : 0;
            foreach (Lot::managed()->where('state', Lot::CLAIMED)->orderBy('id')->limit(400)->get() as $lot) {
                $out['held']++;
                $at = $this->deadline($lot)['at'];
                if ($at !== null) {
                    $out['held_timed']++;
                    $first = $first === null ? $at : min($first, $at);
                }
            }
            $out['next_due'] = BridgeParse::iso($first);
        } catch (\Throwable $e) {
            /* the page shows what it has */
        }
        try {
            foreach (DB::table(Meta::TABLE)->selectRaw('state, COUNT(*) n')->groupBy('state')->get() as $r) {
                $out['lots'][$r->state] = (int) $r->n;
            }
            $out['pending'] = (int) DB::table(Meta::TABLE)->whereNotNull('want')->count();
            $out['failing'] = (int) DB::table(Meta::TABLE)->whereNotNull('want')->where('tries', '>=', 3)->count();
        } catch (\Throwable $e) {
            /* the page shows what it has */
        }

        return $out;
    }

    /**
     * Our network against our own flights: for every pair "gateway > airport" - how many flights a pilot can book
     * for it (of the airlines and the kinds of flight the administrator chose: the same flights a booking is read
     * by in pick), and the largest cargo capacity among them in kilograms (null - none of their aircraft has a
     * cargo hold written down).
     * A pair without a flight is a promise nobody can keep: the partners leave freight at the gateway for that
     * airport, no booking ever takes it, and after its days the Bridge drops it. A pair whose flights have no
     * cargo hold takes nothing either.
     * Returns ['EBLG > VHHH' => ['flights' => 2, 'kg' => 19000], ...] in order; null - it could not be told.
     */
    public function pairs(): ?array
    {
        try {
            $this->forget();
            $net = $this->net->ours();
            $out = [];
            foreach ($net as $gw => $list) {
                foreach ($list as $a) {
                    $out[$gw.' > '.$a] = ['flights' => 0, 'kg' => null];
                }
            }
            if (!$out) {
                return [];
            }
            $q = DB::table('flights as f')->join('airlines as a', 'a.id', '=', 'f.airline_id')
                ->whereNull('f.deleted_at')->where('f.active', 1)->where('f.visible', 1)->whereIn('f.dpt_airport_id', array_keys($net));
            if ($airlines = $this->settings->airlines()) {
                $q->whereIn('a.icao', $airlines);
            }
            foreach ($q->limit(5000)->get(['f.id', 'f.airline_id', 'f.dpt_airport_id as dpt', 'f.arr_airport_id as arr', 'f.flight_type']) as $r) {
                $k = strtoupper((string) $r->dpt).' > '.strtoupper((string) $r->arr);
                if (!isset($out[$k]) || !$this->carries($r->flight_type)) {
                    continue;
                }
                $out[$k]['flights']++;
                $kg = $this->holdOf((string) $r->id, (int) $r->airline_id);
                if ($kg !== null && ($out[$k]['kg'] === null || $kg > $out[$k]['kg'])) {
                    $out[$k]['kg'] = $kg;
                }
            }
            ksort($out);

            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Give back to the Bridge every piece the site holds - before the data of the module is removed. One try a
     * piece, no more than $budget seconds in all. Returns ['held' => n, 'released' => n]: how many pieces the
     * Bridge had confirmed to us, and how many of them it took back now. What could not be given back goes back
     * by the give-back time of the Bridge.
     */
    public function giveAllBack(int $budget = 20): array
    {
        $out = ['held' => 0, 'released' => 0];
        try {
            if (!Lot::ready()) {
                return $out;
            }
            $until = microtime(true) + max(2, $budget);
            /* a piece taken by hand on the Bridge is not given back: it stays with whoever took it */
            foreach (Lot::managed()->where('state', Lot::CLAIMED)->orderBy('id')->limit(400)->get() as $lot) {
                $out['held']++;
                if (!$this->api->ready() || microtime(true) + $this->api->patience() > $until) {
                    continue;
                }
                $a = $this->api->release((string) $lot->shipment_id);
                if ($a->ok() || $a->kind === BridgeAnswer::GONE || $a->kind === BridgeAnswer::HELD) {
                    $lot->state = Lot::RELEASED;
                    $lot->want = null;
                    $lot->save();
                    $out['released']++;
                } elseif ($a->kind === BridgeAnswer::AUTH || $a->kind === BridgeAnswer::NET) {
                    $until = 0.0;   // the Bridge refuses the key or does not answer: the others are not tried
                }
            }
        } catch (\Throwable $e) {
            $this->log('error', 'giving the freight back: '.mb_substr($e->getMessage(), 0, 200));
        }

        return $out;
    }

    /* =========================================================== small things */

    /**
     * The Bridge gave no answer at all (no connection, time ran out): the run stops here. A page must not sit
     * through one time-out after another, and the next run asks again anyway. An answer "try later" (5xx) of
     * one request does not stop the others.
     */
    protected function silent(BridgeAnswer $a): void
    {
        if ($a->kind === BridgeAnswer::NET && $this->report['stopped'] === '') {
            $this->report['stopped'] = 'silent';
        }
    }

    /** Is there time left in this run for one more request to the Bridge. */
    protected function time(): bool
    {
        if (microtime(true) + $this->api->patience() > $this->deadline) {
            if ($this->report['stopped'] === '') {
                $this->report['stopped'] = 'time';
            }

            return false;
        }

        return true;
    }

    /** The pilot's id as the Bridge gets it (VMS0007): letters and digits only, no name. */
    protected function pilot(?int $userId): ?string
    {
        if (!$userId) {
            return null;
        }
        $k = 'u'.$userId;
        if (!array_key_exists($k, $this->idents)) {
            $v = null;
            try {
                $u = User::with('airline')->find($userId);
                $v = $u ? strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $u->ident)) : null;
            } catch (\Throwable $e) {
                $v = null;
            }
            $this->idents[$k] = $v !== null && preg_match('/^[A-Z0-9]{2,12}\z/', $v) ? $v : null;
        }

        return $this->idents[$k];
    }

    /** The flight of a lot as the Bridge gets it: airline ICAO and number (VMS9074). */
    protected function flight(Lot $lot): ?string
    {
        $fid = (string) $lot->flight_id;
        if ($fid === '') {
            return null;
        }
        $k = 'f'.$fid;
        if (!array_key_exists($k, $this->idents)) {
            $v = null;
            try {
                $r = DB::table('flights as f')->join('airlines as a', 'a.id', '=', 'f.airline_id')->where('f.id', $fid)->first(['a.icao', 'f.flight_number']);
                $v = $r ? strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $r->icao.$r->flight_number)) : null;
            } catch (\Throwable $e) {
                $v = null;
            }
            $this->idents[$k] = $v !== null && preg_match('/^[A-Z0-9]{2,12}\z/', $v) ? $v : null;
        }

        return $this->idents[$k];
    }

    /** One line in the site log when a run did something or stopped. */
    protected function note(): void
    {
        $r = $this->report;
        $did = $r['picked'] + $r['claimed'] + $r['released'] + $r['delivered'] + $r['lost'] + $r['moved'] + $r['recovered'];
        if ($did > 0 || $r['stopped'] === 'auth') {
            $parts = [];
            foreach (['picked', 'claimed', 'released', 'delivered', 'lost', 'moved', 'recovered'] as $k) {
                if ($r[$k] > 0) {
                    $parts[] = $k.' '.$r[$k];
                }
            }
            $this->log($r['stopped'] === 'auth' ? 'error' : 'info', 'run: '.($parts ? implode(', ', $parts) : 'nothing')
                .($r['stopped'] !== '' ? '; stopped: '.(['auth' => 'the Bridge does not accept the key', 'silent' => 'the Bridge does not answer', 'time' => 'out of time'][$r['stopped']] ?? $r['stopped']) : '')
                .'; requests '.$r['calls']);
        }
    }

    protected function log(string $level, string $message): void
    {
        try {
            Log::{$level}(Meta::LOG_MARK.$message);
        } catch (\Throwable $e) {
            /* no log - the work goes on */
        }
    }
}
