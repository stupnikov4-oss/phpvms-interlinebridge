<?php

namespace Modules\InterlineBridge\Listeners;

use Illuminate\Support\Facades\Log;
use Modules\InterlineBridge\Services\Freight;
use Modules\InterlineBridge\Support\Meta;

/**
 * WHEN TO LOOK. A booking made or removed, a report accepted, rejected, cancelled or deleted: each asks Freight
 * for a run right after the answer of the site - for that pilot only. That is all a listener does here: the run
 * itself reads the bookings, the reports and the lots as they are (Freight), so an event that never came is made
 * good by the cron of phpVMS.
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

    /** A report was accepted, rejected or cancelled: the event of phpVMS carries the report. */
    public function report($event): void
    {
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
