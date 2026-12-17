<?php

namespace App\Models;

class RepairPayment extends BaseModel
{
    /** Moyens de paiement qui n'entrent pas dans la caisse. */
    public const HORS_CAISSE = ['cheque', 'virement'];

    public const MOYENS = [
        'especes'      => 'Espèces',
        'orange_money' => 'Orange Money',
        'moov_money'   => 'Moov Money',
        'wave'         => 'Wave',
        'mtn_money'    => 'MTN Money',
        'cheque'       => 'Chèque',
        'virement'     => 'Virement',
    ];

    protected $table = 'repair_payments';

    protected $fillable = [
        'id', 'repair_id', 'montant', 'moyen', 'notes', 'created_by', 'cash_session_id',
    ];

    protected $casts = [
        'montant' => 'float',
    ];

    public function repair()
    {
        return $this->belongsTo(Repair::class, 'repair_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
