<?php

namespace App\Models\Payments;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    protected $table = 'payment_plans';

    protected $guarded = ['id'];

    protected $casts = ['cancelled' => 'boolean', 'overdue' => 'boolean'];

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function operations(): HasMany
    {
        return $this->hasMany(Operation::class);
    }

    public function paid(): int
    {
        return $this->operations->where('planned', false)->where('removed', false)->sum('amount');
    }

    public function importedId(): string
    {
        return 'clever:'.$this->uuid;
    }
}
