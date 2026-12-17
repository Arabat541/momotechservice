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

    /** Identifiants des boutiques dont les SMS sont activés. */
    public static function boutiquesAvecSms(): array
    {
        return self::withoutGlobalScopes()->get()
            ->filter(fn (self $s) => $s->sms_config['enabled'] ?? false)
            ->pluck('shopId')->all();
    }

    public function shop()
    {
        return $this->belongsTo(Shop::class, 'shopId');
    }
}
