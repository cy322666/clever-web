<?php

namespace App\Models\Payments;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Operation extends Model
{
    protected $table = 'payment_operations';

    protected $guarded = ['id'];

    protected $casts = ['planned' => 'boolean', 'removed' => 'boolean'];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
