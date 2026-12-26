<?php

namespace App\Models\Integrations\Distribution;

use App\Models\User;
use App\Services\Distribution\Strategies\PercentageStrategy;
use App\Services\Distribution\Strategies\RandomStrategy;
use App\Services\Distribution\Strategies\RotationStrategy;
use App\Services\Distribution\Strategies\ScheduleStrategy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Transaction extends Model
{
    use HasFactory;

    protected $table = 'distribution_transactions';

    // Existing records have no recorded outcome; only new deliveries start pending.
    protected $attributes = ['outcome' => DistributionOutcome::Pending->value];

    protected $fillable = [
        'body',
        'event_key',
        'status',
        'outcome',
        'lead_id',
        'contact_id',
        'type',
        'distribution_setting_id',
        'user_id',
        'staff_id',
        'staff_name',
        'staff_amocrm_id',
        'schedule',
        'template',
        'queue_uuid',
    ];

    public function markUnassigned(DistributionOutcome $reason): void
    {
        $this->update(['outcome' => $reason->value]);
    }

    public function recordDispatchFailure(): void
    {
        $this->newQuery()->whereKey($this->getKey())
            ->where('status', false)
            ->where('outcome', DistributionOutcome::Pending->value)
            ->update(['outcome' => DistributionOutcome::DispatchFailed->value]);
    }

    public function matchStrategy()
    {
        return match ($this->type) {
            Setting::STRATEGY_SCHEDULE => new ScheduleStrategy(),
            Setting::STRATEGY_ROTATION => new RotationStrategy(),
            Setting::STRATEGY_RANDOM => new RandomStrategy(),
            Setting::STRATEGY_PERCENTAGE => new PercentageStrategy(),
        };
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
