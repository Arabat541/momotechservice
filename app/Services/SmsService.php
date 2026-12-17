<?php

namespace App\Services;

use App\Models\Settings;
use App\Models\Shop;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Envoi des SMS par l'API Orange : https://developer.orange.com/apis/sms-ci */
class SmsService
{
    private const API = 'https://api.orange.com';

    /** Numéro d'expéditeur imposé par Orange pour la Côte d'Ivoire. */
    private const EXPEDITEUR = '+2250000';

    // Textes : pas de « ê », « ° » ni « « » ». Ces caractères abaissent la limite d'un SMS
    // de 160 à 70 caractères, et Orange compterait deux SMS au lieu d'un.

    public function envoyerNotificationReparation(string $telephone, string $numeroReparation, string $shopId): bool
    {
        return $this->envoyer($telephone, "votre réparation {$numeroReparation} est terminée. Vous pouvez venir récupérer votre appareil. Merci.", $shopId);
    }

    public function envoyerPretPourRetrait(string $telephone, string $numeroReparation, string $shopId): bool
    {
        return $this->envoyer($telephone, "votre appareil (réparation {$numeroReparation}) vous attend. Vous pouvez venir le récupérer. Merci.", $shopId);
    }

    public function envoyerRelance(string $telephone, string $numeroReparation, int $relanceCount, string $shopId): bool
    {
        $jours = $relanceCount === 0 ? 7 : 14;

        return $this->envoyer($telephone, "votre réparation {$numeroReparation} est terminée depuis {$jours} jours. Merci de venir récupérer votre appareil.", $shopId);
    }

    private function envoyer(string $telephone, string $message, string $shopId): bool
    {
        $reglages = $this->reglages($shopId);

        if (!$reglages?->smsActifs()) {
            return false;
        }

        try {
            $this->envoyerOrange($reglages, $telephone, $message);

            return true;
        } catch (\Throwable $e) {
            Log::error('SMS Orange échoué : ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Envoie un SMS de test, même si les SMS ne sont pas encore activés.
     *
     * @return array{bool, string} réussite, explication pour le patron
     */
    public function tester(string $telephone, string $shopId): array
    {
        $reglages = $this->reglages($shopId);

        if (empty($reglages?->sms_config['client_id'])) {
            return [false, 'Enregistrez d\'abord vos identifiants Orange.'];
        }

        try {
            $this->jeton($reglages->sms_config);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            return [false, 'Orange ne répond pas. Réessayez dans quelques minutes.'];
        } catch (\Throwable $e) {
            Log::error('Jeton SMS Orange refusé : ' . $e->getMessage());

            return [false, 'Orange refuse vos identifiants. Vérifiez le Client ID et le Client Secret.'];
        }

        try {
            $this->envoyerOrange($reglages, $telephone, 'ceci est un SMS de test.');
        } catch (\Throwable $e) {
            Log::error('SMS de test Orange échoué : ' . $e->getMessage());

            return [false, ($this->solde($reglages->sms_config)['restants'] ?? null) === 0
                ? 'SMS non envoyé : votre forfait SMS Orange est vide ou expiré. Achetez-en un sur le site d\'Orange.'
                : 'SMS non envoyé : Orange l\'a refusé. Vérifiez le numéro, et le nom d\'expéditeur : Orange doit l\'avoir approuvé.'];
        }

        $solde = $this->solde($reglages->sms_config);

        return [true, 'SMS de test remis à Orange. Vérifiez qu\'il arrive sur le téléphone.'
            . ($solde ? " Il vous reste {$solde['restants']} SMS" . ($solde['expiration'] ? ", valables jusqu'au {$solde['expiration']}." : '.') : '')];
    }

    private function envoyerOrange(Settings $reglages, string $telephone, string $message): void
    {
        $config = $reglages->sms_config;
        $nom    = ($reglages->companyInfo['nom'] ?? '') ?: Shop::find($reglages->shopId)?->nom;
        $corps  = ['outboundSMSMessageRequest' => array_filter([
            'address'                => 'tel:' . self::formatInternational($telephone),
            'senderAddress'          => 'tel:' . self::EXPEDITEUR,
            'senderName'             => $config['sender_name'] ?? null,
            'outboundSMSTextMessage' => ['message' => Str::substr(Str::ascii((string) $nom), 0, 30) . ' : ' . $message],
        ])];
        $envoi  = fn (): Response => Http::withToken($this->jeton($config))->acceptJson()->timeout(15)
            ->post(self::API . '/smsmessaging/v1/outbound/' . rawurlencode('tel:' . self::EXPEDITEUR) . '/requests', $corps);

        $reponse = $envoi();

        if ($reponse->status() === 401) { // jeton annulé avant l'heure : on en demande un autre
            Cache::forget($this->cleJeton($config));
            $reponse = $envoi();
        }

        $reponse->throw();
    }

    /** Jeton d'accès Orange, valable une heure : on le garde au lieu d'en demander un par SMS. */
    private function jeton(array $config): string
    {
        $cle = $this->cleJeton($config);

        if ($jeton = Cache::get($cle)) {
            return $jeton;
        }

        $reponse = Http::withBasicAuth($config['client_id'], Crypt::decryptString($config['client_secret']))
            ->asForm()->acceptJson()->timeout(15)
            ->post(self::API . '/oauth/v3/token', ['grant_type' => 'client_credentials'])
            ->throw();

        Cache::put($cle, $reponse['access_token'], max(60, (int) $reponse['expires_in'] - 120));

        return $reponse['access_token'];
    }

    private function cleJeton(array $config): string
    {
        return 'sms_orange_jeton_' . sha1($config['client_id'] . $config['client_secret']);
    }

    /** @return array{restants: int, expiration: ?string}|null null si Orange ne donne pas la réponse */
    private function solde(array $config): ?array
    {
        try {
            $actifs = collect(Http::withToken($this->jeton($config))->acceptJson()->timeout(15)
                ->get(self::API . '/sms/admin/v1/contracts', ['country' => 'CIV'])->throw()->json())
                ->where('status', 'ACTIVE');
            $fin    = $actifs->max('expirationDate');

            return [
                'restants'   => (int) $actifs->sum('availableUnits'),
                'expiration' => $fin ? \Carbon\Carbon::parse($fin)->format('d/m/Y') : null,
            ];
        } catch (\Throwable $e) {
            Log::warning('Solde SMS Orange illisible : ' . $e->getMessage());

            return null;
        }
    }

    /** « 07 00 00 00 01 » devient « +2250700000001 ». Un numéro non reconnu part tel qu'il a été saisi. */
    public static function formatInternational(string $telephone): string
    {
        $numero = preg_replace('/^00/', '+', preg_replace('/[^\d+]/', '', $telephone));

        return match (1) {
            preg_match('/^\d{10}$/', $numero)    => "+225{$numero}",
            preg_match('/^225\d{10}$/', $numero) => "+{$numero}",
            default                              => $numero,
        };
    }

    private function reglages(string $shopId): ?Settings
    {
        return Settings::withoutGlobalScopes()->where('shopId', $shopId)->first();
    }
}
