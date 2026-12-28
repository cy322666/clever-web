<?php

namespace App\Models\Payments;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Deal extends Model
{
    protected $table = 'payment_deals';

    protected $guarded = ['id'];

    public function plans(): HasMany
    {
        return $this->hasMany(Plan::class)->orderBy('due_date')->orderBy('id');
    }
}
