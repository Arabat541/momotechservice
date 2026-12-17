<?php

namespace App\Models;

class Settings extends BaseModel
{
    protected $table = 'settings';
    protected $fillable = ['id', 'shopId', 'companyInfo', 'warranty', 'sms_config'];

    protected $casts = [
        'companyInfo' => 'array',
        'warranty'    => 'array',
        'sms_config'  => 'array',
    ];

    /** SMS activés par le patron, avec ses identifiants Orange. */
    public function smsActifs(): bool
    {
        return ($this->sms_config['enabled'] ?? false) && !empty($this->sms_config['client_id']);
    }

    /** Identifiants des boutiques dont les SMS sont activés. */
    public static function boutiquesAvecSms(): array
    {
        return self::withoutGlobalScopes()->get()
            ->filter(fn (self $s) => $s->smsActifs())
            ->pluck('shopId')->all();
    }

    /**
     * Garantie des pièces vendues, fixée par le patron dans Paramètres.
     *
     * @return array{duree: int, depart: string, conditions: ?string} duree en jours, 0 = pas de garantie ; depart : vente ou creation
     */
    public static function garantiePiece(?string $shopId): array
    {
        $garantie = self::withoutGlobalScopes()->where('shopId', $shopId)->first()?->warranty ?? [];

        return [
            'duree'      => (int) ($garantie['piece_duree'] ?? 90),
            'depart'     => $garantie['piece_depart'] ?? 'vente',
            'conditions' => ($garantie['piece_conditions'] ?? '') ?: null,
        ];
    }

    public function shop()
    {
        return $this->belongsTo(Shop::class, 'shopId');
    }
}
