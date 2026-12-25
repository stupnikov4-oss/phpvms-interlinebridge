<?php

namespace Modules\InterlineBridge\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\InterlineBridge\Models\Lot;
use Modules\InterlineBridge\Support\Meta;

/**
 * WHAT THE PAGES SHOW.
 *
 * The engine (Freight) keeps the facts: the partner freight a pilot carries, the switches, the network. This class
 * turns them into rows and words for the pages - the page of the pilots, the blocks a theme puts on its flight
 * page and on the list of bookings, the administrator's page. It reads only: nothing here writes to the database,
 * to a file or to the Interline Bridge, and nothing here ever asks the Bridge anything.
 *
 * A PAGE NEVER FALLS BECAUSE OF THIS. Every public method swallows whatever goes wrong and answers "nothing to
 * show".
 *
 * NO PILOT IS NAMED, with one exception the administrator has to switch on himself (Settings: "names"): then the
 * page of the pilots - a page only signed-in pilots of the airline open - names the pilot beside the freight the
 * airline carries and has delivered, by his pilot ID and his name the way phpVMS shows it to other pilots. Every
 * other row everywhere carries freight, airports, flights and airlines - never a pilot's name or id.
 */
class Pages
{
    /**
     * Special handling codes in plain words (IATA codes as an airline's cargo desk lists them; GEN is what the
     * members of the Bridge mark plain freight with). An unknown code is shown as it is, without a title.
     */
    public const SHC = [
        'GEN' => 'General cargo',
        'PER' => 'Perishable',
        'PES' => 'Fish and seafood',
        'PEP' => 'Fruit and vegetables',
        'PEF' => 'Flowers',
        'COL' => 'Keep cool, +2 to +8 C',
        'FRO' => 'Keep frozen',
        'PIL' => 'Pharmaceuticals',
        'VAL' => 'Valuable cargo',
        'VUN' => 'Vulnerable cargo',
        'AVI' => 'Live animals',
        'EAT' => 'Foodstuffs',
        'ELI' => 'Lithium-ion batteries',
        'BIG' => 'Oversized',
        'HEA' => 'Heavy: 150 kg or more a piece',
        'AOG' => 'Aircraft on ground: urgent parts',
        'DGR' => 'Dangerous goods',
        'ICE' => 'Dry ice',
    ];

    /** No more flights than this are named for one pair of airports on the page of the pilots. */
    public const MAX_FLIGHTS = 8;

    /** No more pieces than this are listed among the freight the airline carries now. */
    public const MAX_CLAIMED = 50;

    /** No more pieces than this are listed among the freight the airline has delivered. */
    public const MAX_DELIVERED = 20;

    /** Pieces named on the flight page as "waiting here, but more than this flight takes" (1.0.3). */
    public const MAX_TOO_BIG = 3;

    /** Kilograms in a pound - the same as the reading of the Bridge (BridgeParse::LB_KG). */
    public const LB_KG = BridgeParse::LB_KG;

    /** The deliveries of so many days are summed apart from all of them. */
    public const RECENT_DAYS = 30;

    /**
     * Kept for the length of one page (one PHP process on the site), whoever asks: a page includes its small
     * views many times over, and each of them makes this object anew.
     * City names of airports asked for so far - one query a page, not one a line.
     */
    protected static array $cities = [];

    /** The partner pieces of the pilot of this page, read once however many bookings the page lists. */
    protected static ?array $heldMemo = null;

    protected static ?int $heldFor = null;

    /** The partner pieces the standing bookings of the pilot of this page no longer carry, read once a page. */
    protected static ?array $lostMemo = null;

    protected static ?int $lostFor = null;

    /** Confirmed freight summaries by pilot and flight, cached only on this request's Pages instance. */
    protected array $pilotSummary = [];

    /** Seconds without an hourly run after which the health check says the cron of phpVMS does not seem to run. */
    public const CRON_LATE = 10800;

    public function __construct(
        protected Freight $freight,
        protected Network $net,
        protected Settings $settings
    ) {
    }

    /** Forget what was read for a page (a process that makes many pages: the tests, a long command). */
    public static function forget(): void
    {
        self::$cities = [];
        self::$heldMemo = null;
        self::$heldFor = null;
        self::$lostMemo = null;
        self::$lostFor = null;
    }

    /* ================================================================== the flight page and the bookings */

    /**
     * Partner freight and a flight, for the pilot who looks at it.
     * Null - there is nothing to say on this page. Otherwise:
     * [
     *   'pieces' => [piece...],  what this pilot carries on this flight (claimed, or being claimed)
     *   'sum'    => ['n' => 2, 'pcs' => 5, 'kg' => 179, 'lb' => 395],
     *   'auto'   => true,        the site takes partner freight at the booking (the switch "claim")
     *   'served' => true,        a flight out of one of our gateways to an airport we carry freight to, of an
     *                            airline and a kind the administrator chose
     *   'booked' => true,        this pilot has booked the flight
     *   'gw' => 'PANC', 'gw_city' => 'Anchorage', 'arr' => 'EBLG', 'arr_city' => 'Liege',
     *   'lost'   => [gone...],   freight this booking was to carry and carries no more
     *   'again'  => true,        booking the flight again would claim some of it once more (the Bridge took it
     *                            back by its clock and the site takes partner freight)
     *   'fly_by' => 1797400920,  the first moment the Bridge takes a piece of this flight back unless it is
     *                            delivered (unix time, UTC); null - there is no moment to tell
     *   'fly_by_each' => false,  the pieces go back at different minutes - each one is named with its own
     *   'hours'  => 168,         our give-back time (1 ... 8760 hours); null - not known
     * ]
     * A piece: what, note, kg, lb, pcs, shc [[code, title]], from (name), to, to_city, stays (the piece is not at
     * the departure airport of this flight's arrival yet - it flies beyond), confirmed, fly_by (its own moment, or null).
     * A gone piece: what, kg, lb, pcs, shc, from, to, to_city, gw, gw_city, why (timer, other, gone, refused),
     * had (the Bridge had confirmed it), word, text (lostWord).
     */
    public function forFlight($user, $flight): ?array
    {
        try {
            if (!$user || !$flight || !Lot::ready()) {
                return null;
            }
            $fid = (string) $flight->id;
            $gw = strtoupper((string) $flight->dpt_airport_id);
            $arr = strtoupper((string) $flight->arr_airport_id);
            $pieces = [];
            foreach ($this->held((int) $user->id) as $p) {
                if ((string) $p['flight_id'] === $fid) {
                    $pieces[] = $p;
                }
            }
            $lost = [];
            foreach ($this->lost((int) $user->id) as $p) {
                if ((string) $p['flight_id'] === $fid) {
                    $lost[] = $p;
                }
            }
            $auto = $this->settings->on('claim');
            /* 1.0.4: a booking the site keeps for its own freight rules is not spoken for here */
            $served = $auto && $this->served($flight, $gw, $arr) && !$this->freight->left((int) $user->id, $fid, $gw, $arr);
            if (!$pieces && !$served && !$lost) {
                return null;
            }
            $icaos = [$gw, $arr];
            foreach ($pieces as $p) {
                $icaos[] = strtoupper((string) $p['dest']);
            }
            foreach ($lost as $p) {
                $icaos[] = strtoupper((string) $p['dest']);
                $icaos[] = strtoupper((string) $p['gateway']);
            }
            $this->learn($icaos);
            $sum = ['n' => 0, 'pcs' => 0, 'kg' => 0, 'lb' => 0];
            $rows = [];
            foreach ($pieces as $p) {
                $sum['n']++;
                $sum['pcs'] += (int) $p['pcs'];
                $sum['kg'] += (int) $p['kg'];
                $sum['lb'] += (int) $p['lb'];
                $rows[] = $this->piece($p) + ['stays' => strtoupper((string) $p['dest']) !== $arr];
            }
            /* the first moment a piece goes back to the Bridge; each piece is named with its own only when the
               minutes differ (pieces claimed at different times) */
            $times = array_values(array_filter(array_column($rows, 'fly_by'), 'is_int'));
            $flyBy = $times ? min($times) : null;
            $each = count(array_unique(array_map(fn ($t) => intdiv($t, 60), $times))) > 1;
            $gone = [];
            $again = false;
            foreach ($lost as $p) {
                $again = $again || ((string) $p['why'] === 'timer' && $auto);
                $gone[] = $this->gone($p);
            }
            $booked = false;
            try {
                $booked = DB::table('bids')->where('user_id', (int) $user->id)->where('flight_id', $fid)->exists();
            } catch (\Throwable $e) {
                $booked = $pieces || $gone;
            }
            /* 1.0.3: freight that waits here for this destination but is more than this flight takes - and why */
            $room = null;
            $big = [];
            if ($served) {
                $room = $this->freight->roomFor((int) $user->id, $flight);
                $room['room_lb'] = (int) round($room['room_kg'] / self::LB_KG);
                $room['cap_lb'] = $room['cap_kg'] === null ? null : (int) round($room['cap_kg'] / self::LB_KG);
                if ($room['cap_kg'] !== null) {
                    $w = $this->freight->waitingNow();
                    foreach ((array) ($w['gateways'][$gw]['pieces'] ?? []) as $p) {
                        if (strtoupper((string) $p['dest']) !== $arr || (int) $p['kg'] <= $room['room_kg']) {
                            continue;
                        }
                        $big[] = [
                            'what' => $this->what($p['what']), 'kg' => (int) $p['kg'], 'lb' => (int) $p['lb'], 'pcs' => max(1, (int) $p['pcs']),
                            'from' => $p['from'] !== '' ? $this->net->memberName((string) $p['from']) : '',
                        ];
                        if (count($big) >= self::MAX_TOO_BIG) {
                            break;
                        }
                    }
                }
            }

            return [
                'pieces' => $rows, 'sum' => $sum, 'auto' => $auto, 'served' => $served, 'booked' => $booked,
                'gw' => $gw, 'gw_city' => $this->city($gw), 'arr' => $arr, 'arr_city' => $this->city($arr),
                'lost' => $gone, 'again' => $again,
                'fly_by' => $flyBy, 'fly_by_each' => $each, 'hours' => $this->hours(),
                'room' => $room, 'too_big' => $big,
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The list of bookings: partner freight on a booked flight in one line - ['n', 'pcs', 'kg', 'lb', 'confirmed',
     * 'lost', 'fly_by'] or null. lost - shipments this booking no longer carries; the flight page says why.
     * fly_by - the first moment one of them goes back to the Bridge unless delivered, or null.
     * The pilot's pieces are read once a page, whatever the number of bookings.
     */
    public function onBid($user, $flight): ?array
    {
        try {
            if (!$user || !$flight) {
                return null;
            }
            $sum = ['n' => 0, 'pcs' => 0, 'kg' => 0, 'lb' => 0, 'confirmed' => true, 'lost' => 0, 'fly_by' => null];
            foreach ($this->held((int) $user->id) as $p) {
                if ((string) $p['flight_id'] !== (string) $flight->id) {
                    continue;
                }
                $sum['n']++;
                $sum['pcs'] += (int) $p['pcs'];
                $sum['kg'] += (int) $p['kg'];
                $sum['lb'] += (int) $p['lb'];
                $sum['confirmed'] = $sum['confirmed'] && $p['confirmed'];
                $t = self::moment($p['fly_by'] ?? null);
                if ($t !== null && ($sum['fly_by'] === null || $t < $sum['fly_by'])) {
                    $sum['fly_by'] = $t;
                }
            }
            foreach ($this->lost((int) $user->id) as $p) {
                if ((string) $p['flight_id'] === (string) $flight->id) {
                    $sum['lost']++;
                }
            }

            return $sum['n'] > 0 || $sum['lost'] > 0 ? $sum : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Confirmed reserved weight and earliest known fly-by time, without a pending release or delivery. */
    public function summaryForFlight($user, $flight): ?array
    {
        try {
            $uid = (int) ($user->id ?? 0);
            $fid = (string) ($flight->id ?? '');
            if ($uid <= 0 || $fid === '' || !Lot::ready()) {
                return null;
            }
            if (!array_key_exists($uid, $this->pilotSummary)) {
                $summaries = [];
                $lots = Lot::managed()->where('user_id', $uid)->where('state', Lot::CLAIMED)->whereNull('want')
                    ->whereNotNull('flight_id')->select('flight_id', 'lb', 'kg', 'shipment_id', 'state', 'want', 'claimed_at');
                foreach ($lots->cursor() as $lot) {
                    $flightId = (string) $lot->flight_id;
                    $sum = $summaries[$flightId] ?? ['lb' => 0, 'kg' => 0, 'fly_by' => null, 'deadline_missing' => false];
                    $sum['lb'] += (int) $lot->lb;
                    $sum['kg'] += (int) $lot->kg;
                    $at = self::moment($this->freight->deadline($lot)['at']);
                    if ($at === null) {
                        $sum['deadline_missing'] = true;
                    } elseif ($sum['fly_by'] === null || $at < $sum['fly_by']) {
                        $sum['fly_by'] = $at;
                    }
                    $summaries[$flightId] = $sum;
                }
                $this->pilotSummary[$uid] = $summaries;
            }
            $summary = $this->pilotSummary[$uid][$fid] ?? null;

            return $summary && ($summary['lb'] > 0 || $summary['kg'] > 0) ? $summary : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Does the site take partner freight by itself at a booking. */
    public function auto(): bool
    {
        try {
            return $this->settings->on('claim');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /* ================================================================== the page of the pilots */

    /**
     * Everything the page of the pilots shows, read once.
     *
     * $opt['gateway'] - the page of ONE gateway (its address ends with the code of the gateway); without it the
     * page lists every gateway. $opt['all'] - on the page of one gateway: every airport we fly freight to from
     * there, not only those something waits for.
     * [
     *   'on' => true,           the connection to the Bridge is on
     *   'auto' => true,         a booking takes the freight by itself
     *   'rules' => false,       1.0.4: the site has freight rules of its own (a listener of Freight::ASKS) - with "claim" off
     *                           the page does not say for them that no freight is taken
     *   'member' => ['code' => 'ABC', 'name' => '...'],   our airline on the Bridge ('' - not known)
     *   'hours' => 168, 'hours_words' => '7 days',        our give-back time, or null and ''
     *   'gateway' => 'PANC',    the gateway this page is of; null - the page of all of them
     *   'unknown' => '',        a gateway the address asked for that is not ours (the page then lists them all)
     *   'all' => false,         the page of one gateway lists every airport, not only those freight waits for
     *   'network' => 3,         the gateways of our network, whether or not a flight leaves them
     *   'gateways_n' => 2,      of them those a pilot can fly freight out of (the lines of the page of all gateways)
     *   'gateways' => [[        a gateway a pilot can fly freight out of (the gateway of the page - whatever it is)
     *       'gw' => 'PANC', 'gw_city' => 'Anchorage', 'as_of' => unix time or null (never read),
     *       'here' => true,     the pilot stands at this airport now
     *       'open' => true,     listed open: the page is of this gateway, it is the only one, or the pilot stands there
     *       'sum' => ['n', 'pcs', 'kg', 'lb'],    everything that waits there for the airports a pilot can fly to
     *       'lanes_n' => 3,     the airports a flight of ours goes to from there
     *       'lanes_waiting' => 2,                 of them those freight waits for
     *       'lanes' => [[       the airports freight waits for; with 'all' - every one of lanes_n
     *           'to' => 'PAOM', 'to_city' => 'Nome',
     *           'pieces' => [[what, kg, lb, pcs, shc, from, since (unix time the piece was left, or null)]],
     *           'sum' => ['n', 'pcs', 'kg', 'lb'],
     *           'flights' => [['id', 'ident', 'booked' (by this pilot), 'hold_kg' (null - no cargo hold written down)]],
     *           'more_flights' => 0,
     *       ]],
     *   ]],
     *   'mine' => [piece...],   what this pilot carries now: + at, at_city, gw, flight (ident), flight_id, due (see due())
     *   'lost' => [gone...],    what his standing bookings carry no more
     *   'lately' => [[what, kg, lb, pcs, shc, from, gw, to, to_city, at (unix time)]],   his last deliveries
     *   'names' => false,       the administrator lets the two lists below name the pilot
     *   'claimed' => [[         what the whole airline carries now; the piece the Bridge takes back first comes first
     *       what, kg, lb, pcs, shc, from, gw, gw_city, at, at_city, to, to_city, confirmed, arrived (it stands at
     *       its destination, the Bridge is being told), leaving (its booking is gone, it is being given back),
     *       flight (ident), flight_id, due, mine (this pilot's own),
     *       pilot (null, or with 'names': ['ident' => 'ABC0007', 'name' => 'Jane D'])]],
     *   'claimed_sum' => ['n', 'pcs', 'kg', 'lb'],   of everything the airline carries now
     *   'claimed_more' => 0,    pieces carried now that are not among the rows
     *   'delivered' => [[what, kg, lb, pcs, shc, from, gw, to, to_city, at, flight (ident), flight_id, mine, pilot]],
     *                           the last deliveries of the whole airline, newest first
     *   'delivered_sum' => ['all' => ['n', 'pcs', 'kg', 'lb'], 'recent' => the same of the last 'days' days, 'days' => 30],
     * ]
     * A lane is a pair "gateway > airport" of our network a flight of ours can be booked for; one without such a
     * flight is the administrator's business (his health check names it) and is not listed here. $user null - a
     * visitor: no 'mine', 'lost', 'lately', no 'booked', and nobody is named whatever the administrator chose.
     */
    public function board($user = null, array $opt = []): array
    {
        $zero = ['n' => 0, 'pcs' => 0, 'kg' => 0, 'lb' => 0];
        $out = [
            'on' => false, 'auto' => false, 'rules' => false, 'member' => ['code' => '', 'name' => ''], 'hours' => null, 'hours_words' => '',
            'gateway' => null, 'unknown' => '', 'all' => false, 'network' => 0, 'gateways_n' => 0,
            'gateways' => [], 'mine' => [], 'lost' => [], 'lately' => [],
            'names' => false, 'claimed' => [], 'claimed_sum' => $zero, 'claimed_more' => 0,
            'delivered' => [], 'delivered_sum' => ['all' => $zero, 'recent' => $zero, 'days' => self::RECENT_DAYS],
        ];
        try {
            $out['on'] = $this->settings->on('enabled');
            $out['auto'] = $this->settings->on('claim');
            $out['rules'] = Event::hasListeners(Freight::ASKS);
            $me = $this->settings->identity();
            if ($me !== null) {
                $out['member'] = ['code' => $me['code'], 'name' => $me['name'] !== '' ? $me['name'] : $this->net->memberName($me['code'])];
            }
            $h = $this->hours();
            $out['hours'] = $h;
            $out['hours_words'] = $h !== null ? self::hoursWord($h) : '';
            if (!Lot::ready()) {
                return $out;
            }
            $uid = $user ? (int) $user->id : 0;
            $net = $this->net->ours();
            ksort($net);
            $out['network'] = count($net);
            $ask = self::gatewayCode($opt['gateway'] ?? null);
            if ($ask !== '' && isset($net[$ask])) {
                $out['gateway'] = $ask;
            } else {
                $out['unknown'] = $ask;
            }
            $one = $out['gateway'];
            $out['all'] = $one !== null && !empty($opt['all']);
            $here = $user ? self::gatewayCode($user->curr_airport_id ?? null) : '';
            $waiting = $this->freight->waitingNow();
            $icaos = array_keys($net);
            foreach ($net as $list) {
                $icaos = array_merge($icaos, (array) $list);
            }
            $this->learn($icaos);
            $flights = $this->flightsOf($net, $uid);
            foreach ($net as $gw => $list) {
                $gw = (string) $gw;
                $list = array_values((array) $list);
                sort($list);
                $g = $waiting['gateways'][$gw] ?? null;
                $row = ['gw' => $gw, 'gw_city' => $this->city($gw), 'as_of' => $g ? (int) $g['at'] : null, 'here' => $here !== '' && $here === $gw, 'open' => false,
                    'sum' => $zero, 'lanes_n' => 0, 'lanes_waiting' => 0, 'lanes' => []];
                $listed = $one === null || $one === $gw;
                foreach ($list as $a) {
                    $a = (string) $a;
                    $can = $flights[$gw.' > '.$a] ?? [];
                    if (!$can) {
                        continue;   // no flight to book: nothing a pilot can do about this airport
                    }
                    $lane = ['to' => $a, 'to_city' => $this->city($a), 'pieces' => [], 'sum' => $zero,
                        'flights' => array_slice($can, 0, self::MAX_FLIGHTS), 'more_flights' => max(0, count($can) - self::MAX_FLIGHTS)];
                    foreach ($g ? $g['pieces'] : [] as $p) {
                        if ($p['dest'] !== $a) {
                            continue;
                        }
                        $lane['sum']['n']++;
                        $lane['sum']['pcs'] += (int) $p['pcs'];
                        $lane['sum']['kg'] += (int) $p['kg'];
                        $lane['sum']['lb'] += (int) $p['lb'];
                        if ($lane['to_city'] === '' && $p['dest_name'] !== '') {
                            $lane['to_city'] = (string) $p['dest_name'];
                        }
                        if (!$listed) {
                            continue;
                        }
                        $lane['pieces'][] = [
                            'what' => $this->what($p['what']), 'kg' => (int) $p['kg'], 'lb' => (int) $p['lb'], 'pcs' => max(1, (int) $p['pcs']),
                            'shc' => $this->codes((array) $p['shc']),
                            'from' => $p['from'] !== '' ? $this->net->memberName((string) $p['from']) : '',
                            'since' => is_int($p['handed']) && $p['handed'] > 0 ? $p['handed'] : null,
                        ];
                    }
                    $row['lanes_n']++;
                    if ($lane['sum']['n'] > 0) {
                        $row['lanes_waiting']++;
                        foreach ($zero as $k => $none) {
                            $row['sum'][$k] += $lane['sum'][$k];
                        }
                    }
                    if ($listed && ($lane['sum']['n'] > 0 || $out['all'])) {
                        /* the holds are asked for only where the flights are named: a large network has hundreds of pairs */
                        foreach ($lane['flights'] as $i => $f) {
                            $lane['flights'][$i] = ['id' => $f['id'], 'ident' => $f['ident'], 'booked' => $f['booked'],
                                'hold_kg' => $this->freight->holdOf((string) $f['id'], (int) $f['airline_id'])];
                        }
                        $row['lanes'][] = $lane;
                    }
                }
                if ($row['lanes_n'] > 0) {
                    $out['gateways_n']++;
                }
                if ($listed && ($row['lanes_n'] > 0 || $one === $gw)) {
                    $out['gateways'][] = $row;
                }
            }
            foreach ($out['gateways'] as $i => $row) {
                $out['gateways'][$i]['open'] = $one !== null || $out['gateways_n'] === 1 || $row['here'];
            }
            if ($uid > 0) {
                $held = $this->held($uid);
                $lost = $this->lost($uid);
                $more = [];
                foreach ($held as $p) {
                    $more[] = strtoupper((string) $p['dest']);
                    $more[] = strtoupper((string) $p['at']);
                }
                foreach ($lost as $p) {
                    $more[] = strtoupper((string) $p['dest']);
                    $more[] = strtoupper((string) $p['gateway']);
                }
                $this->learn($more);
                $idents = $this->flightIdents(array_merge(array_column($held, 'flight_id'), array_column($lost, 'flight_id')));
                foreach ($held as $p) {
                    $at = strtoupper((string) $p['at']);
                    $out['mine'][] = $this->piece($p) + [
                        'at' => $at, 'at_city' => $this->city($at), 'gw' => strtoupper((string) $p['gateway']),
                        'flight_id' => (string) $p['flight_id'], 'flight' => $idents[(string) $p['flight_id']] ?? '',
                        'due' => self::due(self::moment($p['fly_by'] ?? null)),
                    ];
                }
                foreach ($lost as $p) {
                    $out['lost'][] = $this->gone($p) + ['flight_id' => (string) $p['flight_id'], 'flight' => $idents[(string) $p['flight_id']] ?? ''];
                }
                $lately = $this->freight->lately(10, $uid);
                $this->learn(array_merge(array_column($lately, 'dest'), array_column($lately, 'gateway')));
                foreach ($lately as $p) {
                    $dest = strtoupper((string) $p['dest']);
                    $out['lately'][] = [
                        'what' => $this->what($p['what']), 'kg' => (int) $p['kg'], 'lb' => (int) $p['lb'], 'pcs' => max(1, (int) $p['pcs']),
                        'shc' => $this->codes((array) $p['shc']), 'from' => $p['from'] !== '' ? $this->net->memberName((string) $p['from']) : '',
                        'gw' => strtoupper((string) $p['gateway']), 'to' => $dest,
                        'to_city' => $p['dest_name'] !== '' ? (string) $p['dest_name'] : $this->city($dest), 'at' => $p['delivered_at'],
                    ];
                }
            }
        } catch (\Throwable $e) {
            /* the page shows what it has */
        }
        try {
            if (Lot::ready()) {
                $out = $this->airline($out, $user ? (int) $user->id : 0);
            }
        } catch (\Throwable $e) {
            /* the page shows what it has: the lists of the airline are left out */
            $out['names'] = false;
            $out['claimed'] = [];
            $out['claimed_sum'] = $zero;
            $out['claimed_more'] = 0;
            $out['delivered'] = [];
            $out['delivered_sum'] = ['all' => $zero, 'recent' => $zero, 'days' => self::RECENT_DAYS];
        }

        return $out;
    }

    /**
     * A gateway as an address names it: the code of an airport as the Bridge writes it (three or four letters
     * and digits), in capitals. Anything else is no gateway: ''.
     */
    public static function gatewayCode($v): string
    {
        $v = is_string($v) ? strtoupper(trim($v)) : '';

        return BridgeParse::isIcao($v) ? $v : '';
    }

    /**
     * The two lists of the whole airline for the page of the pilots: what it carries now and what it delivered
     * last, with the sums. A pilot is named only for a signed-in viewer and only when the administrator switched
     * "names" on; the piece of the viewer himself is marked "mine" either way.
     */
    protected function airline(array $out, int $uid): array
    {
        $held = $this->freight->airlineHeld(self::MAX_CLAIMED);
        $done = $this->freight->airlineDelivered(self::MAX_DELIVERED);
        $out['names'] = $uid > 0 && $this->settings->show('names');
        $out['claimed_sum'] = $held['sum'];
        $out['claimed_more'] = (int) $held['more'];
        $out['delivered_sum'] = $this->freight->airlineTotals(self::RECENT_DAYS);
        $rows = array_merge($held['rows'], $done);
        if (!$rows) {
            return $out;
        }
        $icaos = [];
        foreach ($rows as $p) {
            $icaos[] = strtoupper((string) $p['dest']);
            $icaos[] = strtoupper((string) $p['gateway']);
            $icaos[] = strtoupper((string) ($p['at'] ?? ''));
        }
        $this->learn($icaos);
        $idents = $this->flightIdents(array_column($rows, 'flight_id'));
        /* a flight the site knows no more: the number of the report that brought the piece */
        $flown = $this->reportIdents(array_column(array_filter($done, fn ($p) => !isset($idents[(string) $p['flight_id']])), 'pirep_id'));
        $who = $out['names'] ? $this->pilots(array_column($rows, 'user_id')) : [];
        $taken = $this->taken(array_column(array_filter($rows, fn ($p) => !empty($p['hand'])), 'id'));
        foreach ($held['rows'] as $p) {
            $dest = strtoupper((string) $p['dest']);
            $gate = strtoupper((string) $p['gateway']);
            $at = strtoupper((string) $p['at']);
            $out['claimed'][] = [
                'what' => $this->what($p['what']), 'kg' => (int) $p['kg'], 'lb' => (int) $p['lb'], 'pcs' => max(1, (int) $p['pcs']),
                'shc' => $this->codes((array) $p['shc']), 'from' => $p['from'] !== '' ? $this->net->memberName((string) $p['from']) : '',
                'gw' => $gate, 'gw_city' => $this->city($gate), 'at' => $at, 'at_city' => $this->city($at),
                'to' => $dest, 'to_city' => $p['dest_name'] !== '' ? (string) $p['dest_name'] : $this->city($dest),
                'confirmed' => (bool) $p['confirmed'], 'arrived' => (bool) $p['arrived'], 'leaving' => (bool) $p['leaving'],
                'flight' => $idents[(string) $p['flight_id']] ?? (string) ($p['hand_flight'] ?? ''), 'flight_id' => (string) $p['flight_id'],
                'due' => self::due(self::moment($p['fly_by'] ?? null)),
                'mine' => $uid > 0 && (int) $p['user_id'] === $uid,
                'pilot' => $who[(int) $p['user_id']] ?? $this->handPilot($p, $out['names']),
                'hand' => (bool) ($p['hand'] ?? false), 'taken' => $taken[(string) $p['id']] ?? '',
            ];
        }
        foreach ($done as $p) {
            $dest = strtoupper((string) $p['dest']);
            $out['delivered'][] = [
                'what' => $this->what($p['what']), 'kg' => (int) $p['kg'], 'lb' => (int) $p['lb'], 'pcs' => max(1, (int) $p['pcs']),
                'shc' => $this->codes((array) $p['shc']), 'from' => $p['from'] !== '' ? $this->net->memberName((string) $p['from']) : '',
                'gw' => strtoupper((string) $p['gateway']), 'to' => $dest,
                'to_city' => $p['dest_name'] !== '' ? (string) $p['dest_name'] : $this->city($dest), 'at' => $p['delivered_at'],
                'flight' => $idents[(string) $p['flight_id']] ?? ($flown[(string) $p['pirep_id']] ?? (string) ($p['hand_flight'] ?? '')), 'flight_id' => (string) $p['flight_id'],
                'mine' => $uid > 0 && (int) $p['user_id'] === $uid,
                'pilot' => $who[(int) $p['user_id']] ?? $this->handPilot($p, $out['names']),
                'hand' => (bool) ($p['hand'] ?? false), 'taken' => $taken[(string) $p['id']] ?? '',
            ];
        }

        return $out;
    }

    /** The event that asks a site with freight rules of its own which pieces are its own programs' (1.0.4). */
    public const TAKEN = 'interlinebridge.taken';

    /**
     * 1.0.4: a piece the module did not take itself was taken on the Bridge - or by another program of this very site
     * (contracts, charters). A listener of "interlinebridge.taken" is given the IDs of such pieces in the lists and
     * answers with a few words for those it knows: ['PAC-123' => 'on a contract']. The lists then say these words
     * instead of "claimed on the Bridge". Asked once a page; a listener that fails changes nothing.
     */
    protected function taken(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), fn ($id) => $id !== '')));
        $out = [];
        try {
            foreach ($ids ? (array) Event::dispatch(self::TAKEN, [$ids]) : [] as $said) {
                foreach (is_array($said) ? $said : [] as $id => $words) {
                    $words = is_string($words) ? trim((string) preg_replace('/\s+/', ' ', strip_tags($words))) : '';
                    if ($words !== '' && in_array((string) $id, $ids, true)) {
                        $out[(string) $id] ??= mb_substr($words, 0, 40);
                    }
                }
            }
        } catch (\Throwable $e) {
            /* the lists say what they say without a listener */
        }

        return $out;
    }

    /**
     * The pilot of a piece taken by hand on the Bridge, as the lists name pilots: the pilot ID typed there, and only
     * when the administrator lets the lists name pilots (no name: the Bridge does not give one).
     */
    protected function handPilot(array $p, bool $names): ?array
    {
        $id = (string) ($p['hand_pilot'] ?? '');

        return $names && !empty($p['hand']) && $id !== '' ? ['ident' => $id, 'name' => ''] : null;
    }

    /* ================================================================== the administrator's page */

    /**
     * Everything the administrator's page shows, read once: the state of the engine, the choices with their
     * bounds, our network with the names of the airports and what can be flown, the airlines of the site, the
     * lots by state, the lines of the health check. Reads only.
     */
    public function admin(): array
    {
        $s = [];
        try {
            $s = $this->freight->status();
        } catch (\Throwable $e) {
            $s = [];
        }
        $out = [
            'status' => $s,
            'copy' => (bool) ($s['copy'] ?? $this->settings->isCopy()),
            'limits' => [], 'network' => [], 'net_known' => (bool) ($s['net_known'] ?? false),
            'unserved' => $s['unserved'] ?? null, 'no_hold' => $s['no_hold'] ?? null, 'lots' => [],
            'last' => $this->lastRequest($s['last_request'] ?? null),
            'airlines' => [], 'site_airlines' => [], 'flights' => (string) ($s['flights'] ?? 'cargo'),
            'saved' => [], 'show' => array_fill_keys(Settings::SHOWS, false), 'file' => (bool) ($s['file'] ?? false),
            'pilot_interface' => Settings::PILOT_FULL,
            'connection_url' => Meta::CONNECTION_URL, 'bridge_url' => Meta::BRIDGE_URL,
            'giveback' => $this->givebackFacts($s),
            'health' => $this->health(),
            'version' => Meta::VERSION,
        ];
        try {
            $all = $this->settings->all();
            foreach (Settings::LIMITS as $k => [$def, $min, $max]) {
                $out['limits'][$k] = ['value' => (int) ($all[$k] ?? $def), 'default' => $def, 'min' => $min, 'max' => $max];
            }
            $out['airlines'] = array_values((array) ($all['airlines'] ?? []));
            $out['saved'] = $this->settings->saved();
            $out['pilot_interface'] = $this->settings->pilotInterface();
            foreach (Settings::SHOWS as $k) {
                $out['show'][$k] = $this->settings->show($k);
            }
        } catch (\Throwable $e) {
            /* the page shows what it has */
        }
        try {
            foreach (DB::table('airlines')->orderBy('icao')->limit(200)->get(['icao', 'name', 'active']) as $a) {
                $icao = strtoupper(trim((string) $a->icao));
                if (preg_match('/^[A-Z0-9]{2,4}\z/', $icao)) {
                    $out['site_airlines'][] = ['icao' => $icao, 'name' => (string) $a->name, 'active' => (bool) $a->active, 'chosen' => in_array($icao, $out['airlines'], true)];
                }
            }
        } catch (\Throwable $e) {
            $out['site_airlines'] = [];
        }
        try {
            $net = is_array($s['net'] ?? null) ? $s['net'] : [];
            ksort($net);
            $icaos = array_keys($net);
            foreach ($net as $list) {
                $icaos = array_merge($icaos, (array) $list);
            }
            $this->learn($icaos);
            $bad = array_flip(is_array($out['unserved']) ? $out['unserved'] : []);
            $thin = array_flip(is_array($out['no_hold']) ? $out['no_hold'] : []);
            foreach ($net as $gw => $list) {
                $list = array_values((array) $list);
                sort($list);
                $row = ['gw' => (string) $gw, 'city' => $this->city((string) $gw), 'airports' => []];
                foreach ($list as $a) {
                    $row['airports'][] = ['icao' => (string) $a, 'city' => $this->city((string) $a), 'flight' => !isset($bad[$gw.' > '.$a]), 'hold' => !isset($thin[$gw.' > '.$a])];
                }
                $out['network'][] = $row;
            }
        } catch (\Throwable $e) {
            /* the page shows what it has */
        }
        foreach ((array) ($s['lots'] ?? []) as $state => $n) {
            $out['lots'][] = ['state' => (string) $state, 'n' => (int) $n, 'word' => self::lotWord((string) $state)];
        }

        return $out;
    }

    /**
     * What the health check says about the connection: a list of
     * ['level' => error|warn|ok|info, 'found', 'fix']. Empty - the module is not in use, nothing to say.
     */
    public function health(): array
    {
        try {
            if (!Lot::ready()) {
                return [['level' => 'error', 'found' => 'The table of the module is missing.', 'fix' => 'Admin - Modules: disable the module and enable it again']];
            }
            $s = $this->freight->status();
            $page = 'this page';
            if (!empty($s['copy'])) {
                return [['level' => 'info',
                    'found' => 'The stored key belongs to the site at '.$s['bound_to'].'; this site answers at '.$s['site'].'. The Bridge is never contacted from a copy of the site.',
                    'fix' => 'If this is the real site at a new address, paste the API key again']];
            }
            if (empty($s['enabled'])) {
                return [];
            }
            $out = [];
            $add = function (string $level, string $found, string $fix = '') use (&$out) {
                $out[] = ['level' => $level, 'found' => $found, 'fix' => $fix];
            };
            $key = (string) ($s['key_state'] ?? 'none');
            if ($key === 'not a key') {
                $add('error', 'The connection is on, but the key file holds something that is not a key. Nothing is sent to the Bridge.', 'Paste the API key again on '.$page);
            } elseif ($key !== 'stored') {
                $add('error', 'The connection is on, but no API key is stored. Nothing is sent to the Bridge.', 'Paste the API key on '.$page);
            } elseif (($s['member'] ?? null) === null) {
                $add('warn', 'The Bridge has not said yet whose key this is. The site takes nothing until it has.', 'Press "Check the key"');
            } elseif ($s['member'] === '') {
                $add('error', 'The Bridge answered, but did not say whose key this is. The site only reads; it takes nothing.', 'Make a new key on the Connection page of the Bridge and paste it');
            }
            $last = $this->lastRequest($s['last_request'] ?? null);
            if ($last && $last['bad']) {
                $add($last['kind'] === 'auth' ? 'error' : 'warn', 'The last request to the Bridge failed: '.$last['line'],
                    $last['kind'] === 'auth' ? 'The Bridge does not accept the key - make a new one on its Connection page and paste it'
                        : 'The site asks again by itself; if this stays for hours, look at the Bridge');
            }
            /* the clock of the module is the cron of phpVMS: without it bookings and accepted reports are still
               handled the moment they happen, but nothing is repeated and nothing is read by the hour */
            $cron = isset($s['cron_at']) && $s['cron_at'] ? (int) strtotime((string) $s['cron_at']) : 0;
            $since = isset($s['on_since']) && $s['on_since'] ? (int) strtotime((string) $s['on_since']) : 0;
            $ref = max($cron, $since);
            if ($key === 'stored' && $ref > 0 && time() - $ref > self::CRON_LATE) {
                $h = (int) floor((time() - ($cron > 0 ? $cron : $since)) / 3600);
                $add('warn', ($cron > 0 ? 'The hourly run of the module has not happened for '.$h.' hours' : 'No hourly run of the module has happened in the '.$h.' hours since the connection was switched on')
                    .': the cron of phpVMS does not seem to run on this site. Bookings and accepted reports are still handled the moment they happen, but a request the Bridge did not answer is not repeated, and what waits at our gateways is not read.',
                    'Set up the cron of phpVMS (Admin - Maintenance shows the line to add); "Run now" does one run by hand');
            }
            if ((int) ($s['failing'] ?? 0) > 0) {
                $n = (int) $s['failing'];
                $add('warn', $n.' '.($n === 1 ? 'request has' : 'requests have').' failed three times or more and '.($n === 1 ? 'is' : 'are').' still waiting to reach the Bridge.',
                    'They are repeated up to an hour apart; php artisan interline log shows the answers');
            }
            if ($key === 'stored' && !empty($s['member'])) {
                $at = isset($s['networks_at']) && $s['networks_at'] ? strtotime((string) $s['networks_at']) : 0;
                if (empty($s['net_known'])) {
                    $add('warn', 'Our network has not been read from the Bridge yet: the site takes no partner freight.', 'Press "Read the network now"');
                } elseif ($at && time() - $at > 2 * 86400) {
                    $add('warn', 'Our network was last read from the Bridge '.(int) floor((time() - $at) / 86400).' days ago; it is read every hour by the cron of phpVMS.',
                        'Check that the cron of phpVMS runs; press "Read the network now"');
                }
                $net = is_array($s['net'] ?? null) ? $s['net'] : [];
                $open = [];
                foreach ($net as $gw => $list) {
                    if (!$list) {
                        $open[] = (string) $gw;
                    }
                }
                if (!empty($s['net_known']) && !$net) {
                    $add('warn', 'The Bridge holds no gateway of ours: the site takes no partner freight.', 'Name the gateways on the Connection page of the Bridge');
                }
                if ($open) {
                    sort($open);
                    $add('warn', 'No airport is named for '.implode(', ', $open).': the site takes nothing there, while on the Bridge an empty list reads as "anywhere".',
                        'Name the airports on the Connection page of the Bridge, or remove the gateway');
                }
                $un = $s['unserved'] ?? null;
                if (is_array($un) && $un) {
                    $add('warn', 'No flight can be booked for '.implode(', ', array_slice($un, 0, 12)).(count($un) > 12 ? ' and '.(count($un) - 12).' more' : '')
                        .': freight left there for us would never be taken.', 'Add the flight, or take the airport off the Connection page of the Bridge');
                }
                $thin = $s['no_hold'] ?? null;
                if (is_array($thin) && $thin) {
                    $add('warn', 'No aircraft with a cargo hold flies '.implode(', ', array_slice($thin, 0, 12)).(count($thin) > 12 ? ' and '.(count($thin) - 12).' more' : '')
                        .': a booking there takes no freight.', 'Give the subfleets of these flights a cargo fare (Admin - Fleet), or a cargo capacity');
                }
            }
            if (!$out) {
                $out[] = ['level' => 'ok', 'found' => 'Connected'.(!empty($s['member']) ? ' as '.$s['member'] : '').': partner freight '.(!empty($s['claim']) ? 'on' : 'off').'.', 'fix' => ''];
            }

            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /* ================================================================== words */

    /**
     * Why a booking no longer carries a shipment, in the pilot's words: [word, text]. word - the short mark next
     * to the shipment; text - one sentence under it. The reasons are those of Freight::lostBy.
     */
    public static function lostWord(string $why): array
    {
        return match ($why) {
            'timer' => ['word' => 'Back on the Bridge', 'text' => 'The flight was not flown in time: the Bridge gave it back to its waiting list.'],
            'other' => ['word' => 'Another airline', 'text' => 'Another airline carries it now.'],
            'gone' => ['word' => 'Off the Bridge', 'text' => 'It is no longer on the Bridge.'],
            default => ['word' => 'Not claimed', 'text' => 'The Bridge did not give it to this flight: another airline was first, or it had left the Bridge.'],
        };
    }

    /**
     * A give-back moment in the words of the pages - ['at' => 'Wed 16 Dec, 05:02 UTC', 'left' => '4 days 18 h',
     * 'past' => false, 'iso' => '2026-12-16T05:02:13Z'], or null when there is no moment. The year is named when it
     * is not this year. The minute shown is the one the moment falls in (never later than the moment itself).
     * left - the time to it: days and hours (to the nearest hour) from a day on, hours and minutes (whole minutes)
     * under a day, '' once it has passed.
     */
    public static function due($t, ?int $now = null): ?array
    {
        if (!is_int($t) || $t <= 0) {
            return null;
        }
        $now = $now ?? time();
        $d = $t - $now;
        if ($d <= 0) {
            $left = '';
        } elseif ($d >= 86400) {
            /* a day or more: to the nearest hour - a booking just made with 7 days reads "7 days", not "6 days 23 h" */
            $hrs = (int) round($d / 3600);
            $days = intdiv($hrs, 24);
            $h = $hrs % 24;
            $left = $days.' '.($days === 1 ? 'day' : 'days').($h > 0 ? ' '.$h.' h' : '');
        } elseif ($d >= 3600) {
            $h = intdiv($d, 3600);
            $m = intdiv($d % 3600, 60);
            $left = $h.' h'.($m > 0 ? ' '.$m.' min' : '');
        } elseif ($d >= 60) {
            $left = intdiv($d, 60).' min';
        } else {
            $left = 'under a minute';
        }

        return ['at' => gmdate(gmdate('Y', $t) === gmdate('Y', $now) ? 'D j M, H:i' : 'D j M Y, H:i', $t).' UTC', 'left' => $left, 'past' => $d <= 0,
            'iso' => gmdate('Y-m-d\TH:i:s\Z', $t)];
    }

    /** A give-back time in words, as the Connection page of the Bridge offers it: 24, 48, 72 hours, 5 or 7 days. */
    public static function hoursWord(int $h): string
    {
        if ($h >= 96 && $h % 24 === 0) {
            return intdiv($h, 24).' days';
        }

        return $h === 1 ? '1 hour' : $h.' hours';
    }

    /** Our give-back time on the Bridge in hours (1 ... 8760) as last read. Null - not known, or the Bridge names none (0). */
    public function hours(): ?int
    {
        try {
            $h = $this->net->giveback();

            return is_int($h) && $h >= 1 && $h <= BridgeParse::GIVEBACK_MAX ? $h : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** A state of the lots in a few words, for the administrator's page. */
    public static function lotWord(string $state): string
    {
        $in = [
            'waiting' => 'Claim sent, not confirmed yet', 'claimed' => 'ours, with a pilot', 'delivered' => 'delivered by us',
            'released' => 'given back to the Bridge', 'lost' => 'no longer ours',
        ];

        return $in[$state] ?? $state;
    }

    /* ================================================================== inside */

    /** A moment the engine gave - unix time; null when it gave none. */
    protected static function moment($t): ?int
    {
        return is_int($t) && $t > 0 ? $t : null;
    }

    /** A piece a pilot carries, as the pages show it. */
    protected function piece(array $p): array
    {
        $dest = strtoupper((string) $p['dest']);

        return [
            'what' => $this->what($p['what']), 'note' => (string) ($p['note'] ?? ''), 'kg' => (int) $p['kg'], 'lb' => (int) $p['lb'], 'pcs' => max(1, (int) $p['pcs']),
            'shc' => $this->codes((array) $p['shc']),
            'from' => $p['from'] !== '' ? $this->net->memberName((string) $p['from']) : '',
            'to' => $dest, 'to_city' => $p['dest_name'] !== '' ? (string) $p['dest_name'] : $this->city($dest),
            'confirmed' => (bool) $p['confirmed'],
            'fly_by' => self::moment($p['fly_by'] ?? null),
        ];
    }

    /** A piece a booking carries no more, as the pages show it. */
    protected function gone(array $p): array
    {
        $dest = strtoupper((string) $p['dest']);
        $gate = strtoupper((string) $p['gateway']);
        $why = (string) $p['why'];

        return [
            'what' => $this->what($p['what']), 'kg' => (int) $p['kg'], 'lb' => (int) $p['lb'], 'pcs' => max(1, (int) $p['pcs']),
            'shc' => $this->codes((array) $p['shc']),
            'from' => $p['from'] !== '' ? $this->net->memberName((string) $p['from']) : '',
            'to' => $dest, 'to_city' => $p['dest_name'] !== '' ? (string) $p['dest_name'] : $this->city($dest),
            'gw' => $gate, 'gw_city' => $this->city($gate), 'why' => $why, 'had' => (bool) $p['had'],
        ] + self::lostWord($why);
    }

    /**
     * The give-back time for the administrator's page, from the state of the engine: ['hours' => 168 | 0 | null,
     * 'words' => '7 days', 'at' => when our crew page was read (ISO) or null, 'held' => confirmed pieces on our
     * hands, 'timed' => of them with a moment, 'next' => due() of the first to go back, or null].
     */
    protected function givebackFacts(array $s): array
    {
        $h = $s['giveback'] ?? null;
        $h = is_int($h) && $h >= 0 && $h <= BridgeParse::GIVEBACK_MAX ? $h : null;
        $next = is_string($s['next_due'] ?? null) && $s['next_due'] !== '' ? strtotime($s['next_due']) : false;

        return [
            'hours' => $h, 'words' => $h !== null && $h >= 1 ? self::hoursWord($h) : '',
            'at' => is_string($s['giveback_at'] ?? null) && $s['giveback_at'] !== '' ? $s['giveback_at'] : null,
            'held' => max(0, (int) ($s['held'] ?? 0)), 'timed' => max(0, (int) ($s['held_timed'] ?? 0)),
            'next' => $next !== false ? self::due($next) : null,
            'by_hand' => max(0, (int) ($s['held_by_hand'] ?? 0)),
        ];
    }

    /** The pieces a pilot carries, read once a page. */
    protected function held(int $userId): array
    {
        if (self::$heldMemo === null || self::$heldFor !== $userId) {
            self::$heldMemo = $this->freight->heldBy($userId);
            self::$heldFor = $userId;
        }

        return self::$heldMemo;
    }

    /** The pieces the standing bookings of a pilot no longer carry, read once a page. A reading that fails gives none. */
    protected function lost(int $userId): array
    {
        if (self::$lostMemo === null || self::$lostFor !== $userId) {
            try {
                self::$lostMemo = array_values((array) $this->freight->lostBy($userId));
            } catch (\Throwable $e) {
                self::$lostMemo = [];
            }
            self::$lostFor = $userId;
        }

        return self::$lostMemo;
    }

    /**
     * Would a booking of this flight take partner freight: a flight out of one of our gateways to an airport we
     * carry freight to from there, of an airline and of a kind the administrator chose. The same test the engine
     * makes at a booking (Freight::pick).
     */
    protected function served($flight, string $gw, string $arr): bool
    {
        if (!in_array($arr, $this->net->from($gw), true)) {
            return false;
        }
        $airlines = $this->settings->airlines();
        if ($airlines) {
            $icao = strtoupper((string) DB::table('airlines')->where('id', $flight->airline_id)->value('icao'));
            if ($icao === '' || !in_array($icao, $airlines, true)) {
                return false;
            }
        }

        return $this->freight->carries($flight->flight_type);
    }

    /**
     * The flights a pilot can book for every pair of our network: ['PANC > PAOM' => [['id', 'ident', 'booked',
     * 'hold_kg', 'airline_id'], ...]] - of the airlines and the kinds of flight the administrator chose, in the
     * order of their numbers. The holds are not asked for here (null): board() asks for those of the pairs it lists
     * and takes `airline_id` out again.
     */
    protected function flightsOf(array $net, int $userId): array
    {
        $out = [];
        if (!$net) {
            return $out;
        }
        $q = DB::table('flights as f')->join('airlines as a', 'a.id', '=', 'f.airline_id')
            ->whereNull('f.deleted_at')->where('f.active', 1)->where('f.visible', 1)->whereIn('f.dpt_airport_id', array_keys($net));
        if ($airlines = $this->settings->airlines()) {
            $q->whereIn('a.icao', $airlines);
        }
        $rows = $q->orderBy('a.icao')->orderBy('f.flight_number')->orderBy('f.id')->limit(5000)
            ->get(['f.id', 'f.airline_id', 'a.icao', 'f.flight_number', 'f.route_code', 'f.route_leg', 'f.dpt_airport_id as dpt', 'f.arr_airport_id as arr', 'f.flight_type']);
        $mine = [];
        if ($userId > 0) {
            foreach (DB::table('bids')->where('user_id', $userId)->pluck('flight_id') as $fid) {
                $mine[(string) $fid] = true;
            }
        }
        foreach ($rows as $r) {
            $gw = strtoupper((string) $r->dpt);
            $arr = strtoupper((string) $r->arr);
            if (!in_array($arr, $net[$gw] ?? [], true) || !$this->freight->carries($r->flight_type)) {
                continue;
            }
            $ident = strtoupper((string) $r->icao).$r->flight_number
                .((string) $r->route_code !== '' ? '/C.'.$r->route_code : '').((string) $r->route_leg !== '' ? '/L.'.$r->route_leg : '');
            $out[$gw.' > '.$arr][] = [
                'id' => (string) $r->id, 'ident' => $ident, 'booked' => isset($mine[(string) $r->id]),
                'hold_kg' => null, 'airline_id' => (int) $r->airline_id,
            ];
        }

        return $out;
    }

    /** [flight id => 'ABC123'] for the flights named, in one query. */
    protected function flightIdents(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), fn ($v) => $v !== '')));
        $out = [];
        if (!$ids) {
            return $out;
        }
        try {
            foreach (DB::table('flights as f')->join('airlines as a', 'a.id', '=', 'f.airline_id')->whereIn('f.id', $ids)->get(['f.id', 'a.icao', 'f.flight_number']) as $r) {
                $out[(string) $r->id] = strtoupper((string) $r->icao).$r->flight_number;
            }
        } catch (\Throwable $e) {
            /* the flights are shown without their numbers */
        }

        return $out;
    }

    /** [report id => 'ABC123'] - the flight numbers of the reports named, in one query. */
    protected function reportIdents(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), fn ($v) => $v !== '')));
        $out = [];
        if (!$ids) {
            return $out;
        }
        try {
            foreach (DB::table('pireps as p')->join('airlines as a', 'a.id', '=', 'p.airline_id')->whereIn('p.id', $ids)->get(['p.id', 'a.icao', 'p.flight_number']) as $r) {
                if ((string) $r->flight_number !== '') {
                    $out[(string) $r->id] = strtoupper((string) $r->icao).$r->flight_number;
                }
            }
        } catch (\Throwable $e) {
            /* the pieces are shown without a flight number */
        }

        return $out;
    }

    /**
     * [user id => ['ident' => 'ABC0007', 'name' => 'Jane D']] - the pilots the way phpVMS itself shows them to
     * other pilots: the pilot ID and the name with the family name cut to its first letter. Never an e-mail, never
     * the full name. A pilot who cannot be read is left out - his piece is listed without a name.
     */
    protected function pilots(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($v) => $v > 0)));
        $out = [];
        if (!$ids) {
            return $out;
        }
        try {
            foreach (User::with('airline')->whereIn('id', $ids)->get() as $u) {
                try {
                    $ident = trim((string) $u->ident);
                    $name = trim((string) $u->name_private);
                } catch (\Throwable $e) {
                    continue;
                }
                if ($ident !== '' || $name !== '') {
                    $out[(int) $u->id] = ['ident' => $ident, 'name' => $name];
                }
            }
        } catch (\Throwable $e) {
            $out = [];
        }

        return $out;
    }

    /** [[code, title]] of the handling codes of a lot. */
    protected function codes(array $shc): array
    {
        $out = [];
        foreach ($shc as $code) {
            $code = strtoupper(trim((string) $code));
            if (preg_match('/^[A-Z]{3}\z/', $code)) {
                $out[] = [$code, self::SHC[$code] ?? ''];
            }
        }

        return $out;
    }

    /** The name of a lot; a partner's piece may come without one. */
    protected function what($v): string
    {
        $v = trim((string) $v);

        return $v !== '' ? $v : 'Freight';
    }

    /** Read the city names of these airports in one query (those not read yet). */
    protected function learn(array $icaos): void
    {
        $ask = [];
        foreach ($icaos as $a) {
            $a = strtoupper(trim((string) $a));
            if ($a !== '' && !array_key_exists($a, self::$cities)) {
                $ask[$a] = true;
            }
        }
        if (!$ask) {
            return;
        }
        foreach (array_keys($ask) as $a) {
            self::$cities[$a] = '';
        }
        try {
            foreach (DB::table('airports')->whereIn('id', array_keys($ask))->get(['id', 'name', 'location']) as $r) {
                self::$cities[strtoupper((string) $r->id)] = self::cityOf((string) ($r->location ?? ''), (string) ($r->name ?? ''));
            }
        } catch (\Throwable $e) {
            /* codes are shown without names */
        }
    }

    /** The city of an airport, or '' when the site does not know the airport. */
    protected function city(string $icao): string
    {
        $icao = strtoupper($icao);
        if (!array_key_exists($icao, self::$cities)) {
            $this->learn([$icao]);
        }

        return self::$cities[$icao] ?? '';
    }

    /** The place, or the name; no ", country"; no "... Airport". */
    protected static function cityOf(string $location, string $name): string
    {
        $c = trim($location) !== '' ? trim($location) : trim($name);
        if ($c === '') {
            return '';
        }
        $c = (string) preg_replace('/\s+/', ' ', $c);
        if (str_contains($c, ',')) {
            $c = trim(explode(',', $c)[0]) ?: $c;
        }
        $c = trim((string) preg_replace('/\s+(International\s+)?Airport$/i', '', $c)) ?: $c;

        return mb_strlen($c) > 26 ? rtrim(mb_substr($c, 0, 25))."\u{2026}" : $c;
    }

    /**
     * The last request to the Bridge as the engine's log has it -> [line, at, kind, status, bad]. Null - none yet.
     * bad: no answer, a server error, a key that is not accepted. A 404 or a 409 is an answer, not a failure.
     */
    protected function lastRequest($line): ?array
    {
        if (!is_string($line) || $line === '') {
            return null;
        }
        if (!preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z) ([A-Z]{3,6}) (\S+) (\d{1,3}) ([a-z]+) (\d+)ms/', $line, $m)) {
            return ['line' => $line, 'at' => '', 'kind' => '', 'status' => 0, 'bad' => false];
        }

        return ['line' => $line, 'at' => $m[1], 'kind' => $m[5], 'status' => (int) $m[4], 'bad' => in_array($m[5], [BridgeAnswer::NET, BridgeAnswer::SERVER, BridgeAnswer::AUTH], true)];
    }
}
