<?php

namespace App\Models;

use App\Models\Scopes\ShopScope;

class CashSession extends BaseModel
{
    protected static function booted(): void
    {
        static::addGlobalScope(new ShopScope());
    }

    protected $table = 'cash_sessions';

    protected $fillable = [
        'id', 'shopId', 'userId', 'date',
        'opened_at', 'closed_at',
        'montant_ouverture', 'montant_fermeture_attendu', 'montant_fermeture_reel', 'ecart', 'statut',
    ];

    protected $casts = [
        'date'                      => 'date',
        'opened_at'                 => 'datetime',
        'closed_at'                 => 'datetime',
        'montant_ouverture'         => 'float',
        'montant_fermeture_attendu' => 'float',
        'montant_fermeture_reel'    => 'float',
        'ecart'                     => 'float',
    ];

    public function shop()
    {
        return $this->belongsTo(Shop::class, 'shopId');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'userId');
    }

    public function sales()
    {
        return $this->hasMany(Sale::class, 'cash_session_id');
    }

    public function repairPayments()
    {
        return $this->hasMany(RepairPayment::class, 'cash_session_id');
    }

    public function refunds()
    {
        return $this->hasMany(CashRefund::class, 'cash_session_id');
    }

    public function remboursementsDette()
    {
        return $this->hasMany(CreditTransaction::class, 'cash_session_id')->where('type', 'remboursement');
    }

    public function isOuverte(): bool
    {
        return $this->statut === 'ouverte';
    }
}
