<?php

namespace App\Models\Integrations\Vetmanager;

use Illuminate\Database\Eloquent\Model;

class DailyInvoiceDeal extends Model
{
    protected $table = 'vetmanager_daily_invoice_deals';

    protected $fillable = ['setting_id', 'account_id', 'client_id', 'invoice_date'];

    protected $casts = [
        'invoice_ids' => 'array',
        'creating_lead' => 'boolean',
    ];
}
