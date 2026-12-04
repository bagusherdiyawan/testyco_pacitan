<?php

namespace App\Modules\RetailFrozen\Infrastructure;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class RetailCustomer extends Model
{
    use HasUlids;

    protected $table = 'retail_customers';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'credit_days' => 'integer',
            'version' => 'integer',
        ];
    }
}
