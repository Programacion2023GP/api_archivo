<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransferItem extends Model
{
    protected $table = 'transfer_items';

    protected $fillable = [
        'transfer_id',
        'procedure_id',
        'battery',
        'shelf',
        'level',
        'concentration_box',
        'observations',
    ];
}
