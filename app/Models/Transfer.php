<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Transfer extends Model
{
    protected $table = 'transfers';

    protected $fillable = [
        'departament_id',
        'batch_date',
        'transfer_number',
        'delivery_date',
        'weight_kg',
        'linear_meters',
        'created_by',
        'finalized_at',
        'concentrated_by',
        'concentrated_at',
    ];

    protected $casts = [
        'batch_date' => 'date:Y-m-d',
        'delivery_date' => 'date:Y-m-d',
        'weight_kg' => 'float',
        'linear_meters' => 'float',
    ];
}
