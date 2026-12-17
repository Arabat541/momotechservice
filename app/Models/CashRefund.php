<?php

namespace App\Models;

class CashRefund extends BaseModel
{
    protected $fillable = ['id', 'cash_session_id', 'montant', 'motif', 'created_by'];

    protected $casts = [
        'montant' => 'float',
    ];
}
