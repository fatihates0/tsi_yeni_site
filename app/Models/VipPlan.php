<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VipPlan extends Model
{
    protected $guarded = [];

    protected $casts = [
        'features' => 'array',
        'is_popular' => 'boolean',
        'monthly_price' => 'integer',
        'yearly_price' => 'integer',
        'sort_order' => 'integer',
    ];
}
