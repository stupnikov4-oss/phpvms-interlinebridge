<?php

namespace Modules\InterlineBridge\Http\Controllers\Pilot;

use App\Contracts\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\InterlineBridge\Services\Pages;
use Modules\InterlineBridge\Services\Settings;
use Modules\InterlineBridge\Support\Meta;

/**
 * Partner freight for the pilots: what waits at our gateways and which flights carry it, what this pilot carries
 * now and by when it has to be flown, what the airline carries and has delivered. Reads only (Pages::board); the
 * Bridge is not asked here.
 *
 *   GET /interlinebridge                       every gateway, each with the airports freight waits for
 *   GET /interlinebridge/gateway/PANC          one gateway
 *   GET /interlinebridge/gateway/PANC?all=1    one gateway with every airport we fly freight to from there
 */
class FreightController extends Controller
{
    public function index(Pages $pages, Settings $settings)
    {
        $this->checkBoard($settings);

        return view(Meta::VIEWS.'::pilot.index', ['d' => $pages->board(Auth::user())]);
    }

    /**
     * The page of one gateway. A code that is not a gateway of ours (it left our network, the address was typed
     * wrong) gets the page of all gateways, which says so - a link kept from last month still leads somewhere.
     */
    public function gateway(Request $request, Pages $pages, Settings $settings, string $gw)
    {
        $this->checkBoard($settings);

        return view(Meta::VIEWS.'::pilot.index', ['d' => $pages->board(Auth::user(), ['gateway' => $gw, 'all' => $request->boolean('all')])]);
    }

    /** Administrators retain access from the admin page even when the pilot board is hidden. */
    private function checkBoard(Settings $settings): void
    {
        abort_unless($settings->pilotInterface() === Settings::PILOT_FULL || Auth::user()?->hasRole('admin'), 404);
    }
}
