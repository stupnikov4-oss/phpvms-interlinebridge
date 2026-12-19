<?php

namespace Modules\InterlineBridge\Listeners;

use Illuminate\Support\Facades\Log;
use Modules\InterlineBridge\Services\Freight;
use Modules\InterlineBridge\Services\Settings;
use Modules\InterlineBridge\Support\Meta;

/**
 * THE CLOCK: the cron of phpVMS.
 *
 *   every hour          one full run: our network is read (our own page; once a day the names of the members
 *                       too), bookings, reports and lots are brought in line with the Bridge, what became of the
 *                       pieces we hold is read, and what waits at our gateways;
 *   every five minutes  nothing at all - unless a request the Bridge has not answered is due again, or a run after
 *                       a page could not finish. Then one short run.
 * Switched off in the settings - nothing leaves the site.
 *
 * Whatever happens here stays here: the cron of phpVMS goes on with its own work.
 */
class CronListener
{
    public function hourly($event = null): void
    {
        /* the mark the health check reads: the cron of phpVMS does reach the module (written whatever the
           switches say - it leaves nothing but a time in the module's own folder) */
        try {
            app(Settings::class)->tock();
        } catch (\Throwable $e) {
            /* the run is tried all the same */
        }
        try {
            app(Freight::class)->run(40);
        } catch (\Throwable $e) {
            $this->failed('hourly', $e);
        }
    }

    public function often($event = null): void
    {
        try {
            app(Freight::class)->tick(20);
        } catch (\Throwable $e) {
            $this->failed('five-minute', $e);
        }
    }

    protected function failed(string $which, \Throwable $e): void
    {
        try {
            Log::error(Meta::LOG_MARK.'the '.$which.' run failed: '.mb_substr($e->getMessage(), 0, 200).' at '.basename($e->getFile()).':'.$e->getLine());
        } catch (\Throwable $x) {
            /* nothing more can be done */
        }
    }
}
