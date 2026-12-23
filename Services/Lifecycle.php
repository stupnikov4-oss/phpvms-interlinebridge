<?php

namespace Modules\InterlineBridge\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Modules\InterlineBridge\Models\Lot;
use Modules\InterlineBridge\Support\Meta;

/**
 * Removing the module's own data.
 *
 * phpVMS creates the table when the module is added or enabled (it runs the migrations), but it never removes
 * it: deleting a module in phpVMS only deletes its folder. "Remove all data" therefore lives here, and an
 * administrator runs it before deleting the module.
 *
 * FREIGHT FIRST. Pieces the site still holds for its pilots are given back to the Bridge before anything is
 * removed: the partners must not wait for the give-back time because a site left.
 */
class Lifecycle
{
    public function __construct(protected Settings $settings, protected Freight $freight)
    {
    }

    /** Tables of the module that exist right now. */
    public function presentTables(): array
    {
        return array_values(array_filter(Meta::TABLES, function ($t) {
            try {
                return Schema::hasTable($t);
            } catch (\Throwable $e) {
                return false;
            }
        }));
    }

    public function installed(): bool
    {
        return count($this->presentTables()) === count(Meta::TABLES);
    }

    /** What "remove all data" would do - shown to the administrator before he confirms. */
    public function removalPlan(): array
    {
        $rows = [];
        $held = 0;
        foreach ($this->presentTables() as $table) {
            $rows[$table] = (int) DB::table($table)->count();
        }
        $hand = 0;
        if (isset($rows[Meta::TABLE])) {
            /* the pieces the site gives back first; those taken by hand on the Bridge stay with whoever took them */
            $held = (int) Lot::managed()->where('state', Lot::CLAIMED)->count();
            $hand = Lot::hasHand() ? (int) Lot::where('by_hand', true)->where('state', Lot::CLAIMED)->count() : 0;
        }

        return [
            'tables'     => $rows,
            'held'       => $held,
            'by_hand'    => $hand,
            'migrations' => $this->migrationRows(),
            'folder'     => is_dir($this->settings->dir()),
            'has_key'    => $this->settings->keyState() !== 'none',
            'log'        => is_file(storage_path('logs/'.Meta::LOG_FILE)),
        ];
    }

    /**
     * Give the freight back, remove everything the module created - its table, its files in storage (the API key
     * among them), its request log, its migration records - then switch the module off.
     */
    public function removeAllData(): array
    {
        $done = ['held' => 0, 'released' => 0, 'tables' => [], 'migrations' => 0, 'folder' => false, 'log' => false, 'disabled' => false];

        $back = $this->freight->giveAllBack(20);
        $done['held'] = $back['held'];
        $done['released'] = $back['released'];

        foreach (array_reverse(Meta::TABLES) as $table) {
            if (Schema::hasTable($table)) {
                Schema::drop($table);
                $done['tables'][] = $table;
            }
        }
        Lot::forget();

        foreach ([Freight::BUSY, Freight::AGAIN, Freight::NET_TRIED, PayloadPlanning::NOTICE] as $key) {
            try {
                Cache::forget($key);
            } catch (\Throwable $e) {
                /* the marks run out by themselves */
            }
        }

        if (Schema::hasTable('migrations')) {
            $done['migrations'] = DB::table('migrations')->whereIn('migration', $this->migrationNames())->delete();
        }

        $dir = $this->settings->dir();
        if (is_dir($dir)) {
            $done['folder'] = File::deleteDirectory($dir);
        }
        $this->settings->forget();
        $log = storage_path('logs/'.Meta::LOG_FILE);
        if (is_file($log)) {
            $done['log'] = @unlink($log);
        }

        /* Switch the module off. While it stays on, phpVMS sees its migration as "not run yet", sends the
           administrator to its update page - and that page would create the empty table again. */
        $done['disabled'] = $this->disable();

        return $done;
    }

    /** Names of the module's own migration files (without ".php"). */
    public function migrationNames(): array
    {
        $names = [];
        foreach (glob(__DIR__.'/../Database/migrations/*.php') ?: [] as $file) {
            $names[] = basename($file, '.php');
        }
        sort($names);

        return $names;
    }

    protected function migrationRows(): int
    {
        try {
            return Schema::hasTable('migrations') ? (int) DB::table('migrations')->whereIn('migration', $this->migrationNames())->count() : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** Switch the module off in the list of modules of phpVMS. True - it is off now. */
    protected function disable(): bool
    {
        try {
            if (!Schema::hasTable('modules')) {
                return false;
            }
            $row = DB::table('modules')->where('name', Meta::NAME)->first();
            if (!$row) {
                return false;
            }
            if (class_exists('App\\Services\\ModuleService')) {
                app('App\\Services\\ModuleService')->updateModule($row->id, false);
            } else {
                DB::table('modules')->where('id', $row->id)->update(['enabled' => 0]);
            }

            return !DB::table('modules')->where('id', $row->id)->value('enabled');
        } catch (\Throwable $e) {
            return false;
        }
    }
}
