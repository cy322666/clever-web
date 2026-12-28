<?php

namespace App\Models\Payments;

use App\Jobs\Payments\ProcessSync;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Sync extends Model
{
    protected $table = 'payment_syncs';

    protected $guarded = ['id'];

    protected $casts = ['payload' => 'array', 'available_at' => 'datetime'];

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public static function enqueue(int $connection, string $kind, array $payload, ?Deal $deal = null, ?string $key = null): self
    {
        $row = self::firstOrCreate([
            'connection_id' => $connection, 'key' => $key ?? (string) Str::uuid(),
        ], [
            'kind' => $kind, 'payload' => $payload, 'deal_id' => $deal?->id, 'available_at' => now(),
        ]);
        if ($row->wasRecentlyCreated) {
            ProcessSync::dispatch($row->id)->afterCommit();
        }

        return $row;
    }

    public function checkpoint(array $values): void
    {
        $this->update(['payload' => array_replace($this->payload, $values)]);
    }
}
