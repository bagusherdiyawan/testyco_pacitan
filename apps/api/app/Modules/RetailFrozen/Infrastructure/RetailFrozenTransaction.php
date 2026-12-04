<?php

namespace App\Modules\RetailFrozen\Infrastructure;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class RetailFrozenTransaction extends Model
{
    use HasUlids;

    protected $table = 'retail_frozen_transactions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'lines' => 'array',
            'reconciliations' => 'array',
            'payments' => 'array',
            'total_sent_value' => 'integer',
            'total_sold_value' => 'integer',
            'total_paid_amount' => 'integer',
            'outstanding_amount' => 'integer',
            'version' => 'integer',
            'sent_on' => 'date:Y-m-d',
            'due_on' => 'date:Y-m-d',
        ];
    }
}
