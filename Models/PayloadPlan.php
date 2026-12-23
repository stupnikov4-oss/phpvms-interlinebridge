<?php

namespace Modules\InterlineBridge\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\InterlineBridge\Support\Meta;

class PayloadPlan extends Model
{
    public const PREPARING = 'preparing';

    public const SUBMITTED = 'submitted';

    public const CONFIRMED = 'confirmed';

    public const DECLINED = 'declined';

    public const REPLANNING = 'replanning';

    protected $table = Meta::PAYLOAD_PLANS;

    protected $primaryKey = 'bid_id';

    public $incrementing = false;

    protected $guarded = [];

    protected $casts = ['load' => 'array'];

    public function includes(Lot $lot): bool
    {
        return $this->state === self::CONFIRMED && in_array($lot->id, $this->load['lots'] ?? [], true);
    }
}
