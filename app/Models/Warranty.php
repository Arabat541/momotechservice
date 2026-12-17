<?php

namespace App\Models;

use App\Models\Scopes\ShopScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;

class Warranty extends BaseModel
{
    protected static function booted(): void
    {
        static::addGlobalScope(new ShopScope());
    }

    protected $table = 'warranties';

    protected $fillable = [
        'id', 'sale_id', 'client_id', 'shopId', 'designation',
        'duree_jours', 'date_debut', 'date_expiration',
        'conditions', 'statut', 'notes', 'created_by',
    ];

    protected $casts = [
        'duree_jours'     => 'integer',
        'date_debut'      => 'date',
        'date_expiration' => 'date',
    ];

    public function sale()
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function client()
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function shop()
    {
        return $this->belongsTo(Shop::class, 'shopId');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Statut à ce jour : en base, une garantie expirée reste « active ».
     * Le jour d'expiration est encore couvert. Même règle que scopeAuStatut().
     */
    protected function statutActuel(): Attribute
    {
        return Attribute::make(get: fn () => $this->statut === 'active' && $this->date_expiration->lt(today())
            ? 'expiree'
            : $this->statut);
    }

    public function scopeAuStatut(Builder $query, string $statut): void
    {
        match ($statut) {
            'active'  => $query->where('statut', 'active')->where('date_expiration', '>=', today()),
            'expiree' => $query->where(fn ($q) => $q->where('statut', 'expiree')
                ->orWhere(fn ($q) => $q->where('statut', 'active')->where('date_expiration', '<', today()))),
            default   => $query->where('statut', $statut),
        };
    }

    public function isActive(): bool
    {
        return $this->statut_actuel === 'active';
    }

    public function joursRestants(): int
    {
        return max(0, (int) today()->diffInDays($this->date_expiration));
    }
}
