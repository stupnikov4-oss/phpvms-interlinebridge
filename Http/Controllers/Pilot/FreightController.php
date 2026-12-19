<?php

namespace Modules\InterlineBridge\Http\Controllers\Pilot;

use App\Contracts\Controller;
use Illuminate\Support\Facades\Auth;
use Modules\InterlineBridge\Services\Pages;
use Modules\InterlineBridge\Support\Meta;

/**
 * GET /interlinebridge - partner freight for the pilots: what waits at our gateways and which flights carry it,
 * what this pilot carries now and by when it has to be flown, what he delivered lately. Reads only (Pages::board);
 * the Bridge is not asked here.
 */
class FreightController extends Controller
{
    public function index(Pages $pages)
    {
        return view(Meta::VIEWS.'::pilot.index', ['d' => $pages->board(Auth::user())]);
    }
}
