<?php

namespace Modules\InterlineBridge\Providers;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Modules\InterlineBridge\Console\Interline;
use Modules\InterlineBridge\Listeners\BookingListener;
use Modules\InterlineBridge\Listeners\CronListener;
use Modules\InterlineBridge\Services\BridgeApi;
use Modules\InterlineBridge\Services\Freight;
use Modules\InterlineBridge\Services\Lifecycle;
use Modules\InterlineBridge\Services\Network;
use Modules\InterlineBridge\Services\Pages;
use Modules\InterlineBridge\Services\Settings;
use Modules\InterlineBridge\Support\Meta;

/**
 * Starts the module inside phpVMS.
 *
 * Rule of this file: the module must never be the reason a site does not open. Every start-up step runs on its
 * own; a step that fails is logged and skipped.
 *
 * The module stands alone: it needs phpVMS 7 and nothing else - no other module, and no file of phpVMS is changed.
 */
class InterlineBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        /* One object of each for the length of a request: the settings and the network are read from the disk
           once, and the counter of requests to the Bridge is one. "scoped" makes that true for a process that
           lives longer than one request as well (a queue worker): Laravel drops the objects between two jobs. */
        foreach ([Settings::class, BridgeApi::class, Network::class, Freight::class, Lifecycle::class, Pages::class] as $service) {
            method_exists($this->app, 'scoped') ? $this->app->scoped($service) : $this->app->singleton($service);
        }
    }

    public function boot(): void
    {
        foreach (['bootMigrations', 'bootViews', 'bootRoutes', 'bootLinks', 'bootEvents', 'bootClock'] as $step) {
            try {
                $this->{$step}();
            } catch (\Throwable $e) {
                try {
                    Log::error(Meta::LOG_MARK.'start-up step '.$step.' failed: '.mb_substr($e->getMessage(), 0, 200));
                } catch (\Throwable $ignored) {
                    // nothing more can be done here
                }
            }
        }
    }

    public function provides(): array
    {
        return [];
    }

    private function bootMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/migrations');
    }

    private function bootViews(): void
    {
        $this->loadViewsFrom(__DIR__.'/../Resources/views', Meta::VIEWS);

        /* The two blocks a theme may put on its own pages: a flight page -
           @includeIf('interlinebridge::blocks.flight', ['flight' => $flight]) - and a row of the list of flights
           or bookings - @includeIf('interlinebridge::blocks.bid', ['flight' => $flight]). It has to be @includeIf:
           while the module is switched off or deleted, phpVMS knows no views of it, and a plain @include would
           stop the page of the theme. The theme hands over the flight and nothing else; the block finds the
           pilot who is signed in and what he carries. A guest, a failure of any kind: the block is left out and
           the page of the theme opens as it would without it. */
        View::composer([Meta::VIEWS.'::blocks.flight', Meta::VIEWS.'::blocks.bid'], function ($view) {
            $data = $summary = null;
            try {
                $flight = $view->getData()['flight'] ?? null;
                if (Auth::check() && is_object($flight)) {
                    $mode = app(Settings::class)->pilotInterface();
                    if ($mode === Settings::PILOT_FULL) {
                        $pages = app(Pages::class);
                        $data = str_ends_with($view->name(), '.bid') ? $pages->onBid(Auth::user(), $flight) : $pages->forFlight(Auth::user(), $flight);
                    } elseif ($mode === Settings::PILOT_SUMMARY) {
                        $summary = app(Pages::class)->summaryForFlight(Auth::user(), $flight);
                    }
                }
            } catch (\Throwable $e) {
                $data = $summary = null;
            }
            $view->with(['ib' => $data, 'ibSummary' => $summary]);
        });
    }

    private function bootRoutes(): void
    {
        Route::group([
            'as'         => Meta::VIEWS.'.',
            'prefix'     => Meta::PILOT_PREFIX,
            'middleware' => ['web', 'auth'],
        ], function () {
            $this->loadRoutesFrom(__DIR__.'/../Http/Routes/pilot.php');
        });

        Route::group([
            'as'         => Meta::VIEWS.'.admin.',
            'prefix'     => Meta::ADMIN_PREFIX,
            'middleware' => ['web', 'auth', 'role:admin'],
        ], function () {
            $this->loadRoutesFrom(__DIR__.'/../Http/Routes/admin.php');
        });
    }

    /** The admin menu is always available; the pilot freight board menu is shown only in Full visibility. */
    private function bootLinks(): void
    {
        if (!class_exists('App\\Services\\ModuleService')) {
            return;
        }
        $menu = app('App\\Services\\ModuleService');
        $menu->addAdminLink(Meta::TITLE, '/'.Meta::ADMIN_PREFIX, 'pe-7s-link');
        $settings = $this->app->make(Settings::class);
        if ($settings->on('enabled') && $settings->pilotInterface() === Settings::PILOT_FULL) {
            $menu->addFrontendLink('Interline freight', '/'.Meta::PILOT_PREFIX, 'bi bi-box-seam', true);
        }
    }

    /**
     * A booking made, removed or given another aircraft, a plan made for a flight, a flight opened in ACARS, a report
     * accepted or turned down: a look at the freight of that pilot.
     */
    private function bootEvents(): void
    {
        if (class_exists('App\\Models\\Bid')) {
            Event::listen('eloquent.created: App\\Models\\Bid', [BookingListener::class, 'booking']);
            Event::listen('eloquent.deleted: App\\Models\\Bid', [BookingListener::class, 'booking']);
            Event::listen('eloquent.updated: App\\Models\\Bid', [BookingListener::class, 'changed']);
        }
        if (class_exists('App\\Models\\SimBrief')) {
            Event::listen('eloquent.created: App\\Models\\SimBrief', [BookingListener::class, 'plan']);
            Event::listen('eloquent.updated: App\\Models\\SimBrief', [BookingListener::class, 'plan']);
        }
        foreach (['App\\Events\\PirepPrefiled', 'App\\Events\\PirepAccepted', 'App\\Events\\PirepRejected', 'App\\Events\\PirepCancelled'] as $event) {
            if (class_exists($event)) {
                Event::listen($event, [BookingListener::class, 'report']);
            }
        }
        if (class_exists('App\\Models\\Pirep')) {
            Event::listen('eloquent.deleted: App\\Models\\Pirep', [BookingListener::class, 'reportDeleted']);
        }
    }

    /** The work done by the clock: the cron of phpVMS, and the command. */
    private function bootClock(): void
    {
        if (class_exists('App\\Events\\CronHourly')) {
            Event::listen('App\\Events\\CronHourly', [CronListener::class, 'hourly']);
        }
        foreach (['App\\Events\\CronFiveMinute', 'App\\Events\\CronFifteenMinute'] as $event) {
            if (class_exists($event)) {
                Event::listen($event, [CronListener::class, 'often']);
                break;
            }
        }
        if ($this->app->runningInConsole()) {
            $this->commands([Interline::class]);
        }
    }
}
