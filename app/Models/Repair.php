<?php

namespace App\Models;

use App\Models\Scopes\ShopScope;
use Illuminate\Database\Eloquent\Casts\Attribute;

class Repair extends BaseModel
{
    protected static function booted(): void
    {
        static::addGlobalScope(new ShopScope());
    }

    protected $table = 'repairs';
    public $timestamps = false;

    protected $fillable = [
        'id', 'shopId', 'numeroReparation', 'type_reparation',
        'client_nom', 'client_telephone', 'appareil_marque_modele',
        'pannes_services', 'pieces_rechange_utilisees',
        'total_reparation', 'montant_paye', 'reste_a_payer',
        'statut_reparation', 'date_creation', 'date_mise_en_reparation',
        'date_rendez_vous', 'date_retrait', 'etat_paiement', 'userId',
        'client_id', 'cash_session_id', 'notes_technicien', 'assigned_to',
        'date_terminee', 'date_pret_retrait', 'date_irreparable',
        'relance_count', 'derniere_relance',
        'mis_en_vente', 'article_vente_id', 'date_limite_recuperation',
        'mode_paiement',
    ];

    protected $casts = [
        'pannes_services'          => 'array',
        'pieces_rechange_utilisees'=> 'array',
        'total_reparation'         => 'float',
        'montant_paye'             => 'float',
        'reste_a_payer'            => 'float',
        'date_creation'            => 'datetime',
        'date_mise_en_reparation'  => 'datetime',
        'date_rendez_vous'         => 'datetime',
        'date_retrait'             => 'datetime',
        'date_terminee'             => 'datetime',
        'date_pret_retrait'         => 'datetime',
        'date_irreparable'          => 'datetime',
        'derniere_relance'          => 'datetime',
        'date_limite_recuperation'  => 'date',
        'mis_en_vente'              => 'boolean',
    ];

    protected function clientNom(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => $this->decryptAndClean($value),
        );
    }

    protected function clientTelephone(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => $this->decryptAndClean($value),
        );
    }

    private function decryptAndClean(mixed $raw): string
    {
        if (is_null($raw)) return '';
        // Tenter le déchiffrement (encryptString = sans sérialisation, utilisé par le cast 'encrypted')
        try {
            $value = \Illuminate\Support\Facades\Crypt::decryptString($raw);
        } catch (\Throwable $e) {
            $value = (string) $raw;
        }
        // Nettoyer l'ancien format sérialisé PHP (s:N:"valeur";)
        if (is_string($value) && str_starts_with($value, 's:')) {
            $unserialized = @unserialize($value, ['allowed_classes' => false]);
            if ($unserialized !== false) return (string) $unserialized;
        }
        return (string) $value;
    }

    public function shop()
    {
        return $this->belongsTo(Shop::class, 'shopId');
    }

    public function savs()
    {
        return $this->hasMany(SAV::class, 'repairId');
    }

    public function client()
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function cashSession()
    {
        return $this->belongsTo(CashSession::class, 'cash_session_id');
    }

    public function invoice()
    {
        return $this->hasOne(Invoice::class, 'repair_id');
    }

    public function assignedTo()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function photos()
    {
        return $this->hasMany(RepairPhoto::class, 'repair_id');
    }

    public function repairPayments()
    {
        return $this->hasMany(RepairPayment::class, 'repair_id');
    }
}
