<?php

namespace Modules\InterlineBridge\Listeners;

use App\Events\PirepPrefiled;
use Illuminate\Support\Facades\Log;
use Modules\InterlineBridge\Services\Freight;
use Modules\InterlineBridge\Services\PayloadPlanning;
use Modules\InterlineBridge\Services\Settings;
use Modules\InterlineBridge\Support\Meta;

/**
 * WHEN TO LOOK. A booking made, removed or given another aircraft, a SimBrief plan made for a flight, a flight opened
 * in ACARS, a report accepted, rejected, cancelled or deleted: each asks Freight for a run right after the answer of
 * the site - for that pilot only. That is all a listener does here: the run itself reads the bookings, the plans, the
 * reports and the lots as they are (Freight), so an event that never came is made good by the cron of phpVMS.
 *
 * Every method swallows everything: these are listeners of the core's own flows - a booking and the acceptance
 * of a report must work whatever happens to this module.
 */
class BookingListener
{
    /** A booking was made or removed: the model of the booking is handed over by Eloquent. */
    public function booking($bid): void
    {
        $this->ask(is_object($bid) ? ($bid->user_id ?? 0) : 0);
    }

    /** A booking was changed: another aircraft is another cargo hold (1.0.4); any other change is nothing to look at. */
    public function changed($bid): void
    {
        if (is_object($bid) && method_exists($bid, 'wasChanged') && $bid->wasChanged('aircraft_id')) {
            $this->ask($bid->user_id ?? 0);
        }
    }

    /**
     * A SimBrief plan was made for a flight, or made again (1.0.4). Its aircraft may have a bigger hold than the one
     * the booking was counted with, and the pilot may be gone before the hourly run: so the freight is looked at now.
     * A plan without a flight, or one that belongs to a report already, says nothing about a booking.
     */
    public function plan($plan): void
    {
        if (is_object($plan) && (string) ($plan->flight_id ?? '') !== '' && (string) ($plan->pirep_id ?? '') === '') {
            if (app(Settings::class)->payloadPolicy() !== Settings::LEGACY || $plan->wasChanged('ofp_xml')) {
                app(PayloadPlanning::class)->reconcile($plan);
            }
            $this->ask($plan->user_id ?? 0);
        }
    }

    public function planDeleted($plan): void
    {
        if (app(Settings::class)->payloadPolicy() !== Settings::LEGACY) {
            if (request()->routeIs('frontend.simbrief.generate_new')) {
                app(PayloadPlanning::class)->replanning($plan);
            }
            $this->ask($plan->user_id ?? 0);
        }
    }

    /** A flight was opened in ACARS (1.0.4), or a report was accepted, rejected or cancelled: the event carries the report. */
    public function report($event): void
    {
        if ($event instanceof PirepPrefiled && isset($event->pirep)) {
            app(PayloadPlanning::class)->noteUnplannedReport($event->pirep);
        }
        $this->ask(is_object($event) && isset($event->pirep) && is_object($event->pirep) ? ($event->pirep->user_id ?? 0) : 0);
    }

    /** A report was deleted: the model of the report is handed over by Eloquent. */
    public function reportDeleted($pirep): void
    {
        $this->ask(is_object($pirep) ? ($pirep->user_id ?? 0) : 0);
    }

    protected function ask($userId): void
    {
        try {
            $userId = (int) $userId;
            if ($userId > 0) {
                app(Freight::class)->later($userId);
            }
        } catch (\Throwable $e) {
            try {
                Log::error(Meta::LOG_MARK.'listener: '.mb_substr($e->getMessage(), 0, 160));
            } catch (\Throwable $x) {
                /* nothing more can be done */
            }
        }
    }
}
