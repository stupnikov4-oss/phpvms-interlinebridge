<?php

namespace Modules\InterlineBridge\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Modules\InterlineBridge\Support\Meta;

/**
 * One lot: a piece of partner freight the site took from the Interline Bridge for a booking.
 * The meaning of every column is written in the migration (2026_12_19_000001_create_ib_lots_table);
 * the rules live in Services\Freight.
 */
class Lot extends Model
{
    protected $table = Meta::TABLE;

    protected $guarded = ['id'];

    protected $casts = [
        'lb'           => 'integer',
        'kg'           => 'integer',
        'pcs'          => 'integer',
        'user_id'      => 'integer',
        'tries'        => 'integer',
        'next_try_at'  => 'datetime',
        'claimed_at'   => 'datetime',
        'moved_at'     => 'datetime',
        'delivered_at' => 'datetime',
        'seen_at'      => 'datetime',
    ];

    /* the states of a piece; the same words say what the site wants of the Bridge (the column "want") */
    public const WAITING = 'waiting';

    public const CLAIMED = 'claimed';

    public const DELIVERED = 'delivered';

    public const RELEASED = 'released';

    public const LOST = 'lost';

    /** A piece that is ours to carry right now (asked for or confirmed). */
    public const HELD = [self::WAITING, self::CLAIMED];

    /** Is the table there. Asked once a process; forget() makes it ask again (the tests, the removal of the data). */
    protected static ?bool $has = null;

    public static function ready(): bool
    {
        if (self::$has === null) {
            try {
                self::$has = Schema::hasTable(Meta::TABLE);
            } catch (\Throwable $e) {
                self::$has = false;
            }
        }

        return self::$has;
    }

    public static function forget(): void
    {
        self::$has = null;
    }

    /** Stops still ahead of the piece, the last one is its destination. */
    public function stops(): array
    {
        $list = array_values(array_filter(array_map('trim', explode(',', strtoupper((string) $this->route))), fn ($s) => $s !== ''));
        $dest = strtoupper((string) $this->dest);
        if (!$list || end($list) !== $dest) {
            $list[] = $dest;
        }

        return array_values(array_unique($list));
    }

    public function shcList(): array
    {
        return array_values(array_filter(explode(',', (string) $this->shc), fn ($s) => $s !== ''));
    }
}
