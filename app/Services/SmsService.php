<?php

namespace App\Services;

use App\Models\Settings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SmsService
{
    public function envoyerNotificationReparation(string $telephone, string $numeroReparation, string $shopId): bool
    {
        $message = "Bonjour, votre réparation N° {$numeroReparation} est terminée. Vous pouvez venir récupérer votre appareil. Merci.";

        return $this->envoyer($telephone, $message, $shopId);
    }

    public function envoyerPretPourRetrait(string $telephone, string $numeroReparation, string $shopId): bool
    {
        $message = "Bonjour, votre appareil (réparation N° {$numeroReparation}) est prêt. Vous pouvez venir le récupérer. Merci.";

        return $this->envoyer($telephone, $message, $shopId);
    }

    public function envoyerRelance(string $telephone, string $numeroReparation, int $relanceCount, string $shopId): bool
    {
        $jours = $relanceCount === 0 ? 7 : 14;
        $message = "Rappel : votre réparation N° {$numeroReparation} est terminée depuis {$jours} jours. Merci de venir récupérer votre appareil dès que possible.";

        return $this->envoyer($telephone, $message, $shopId);
    }

    private function envoyer(string $telephone, string $message, string $shopId): bool
    {
        $config = $this->config($shopId);

        if (!$config || !($config['enabled'] ?? false)) {
            return false;
        }

        $telephone = self::formatInternational($telephone);

        return match ($config['provider'] ?? '') {
            'twilio'   => $this->envoyerTwilio($config, $telephone, $message),
            'orange'   => $this->envoyerOrange($config, $telephone, $message),
            default    => false,
        };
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

    private function envoyerTwilio(array $config, string $telephone, string $message): bool
    {
        try {
            $sid   = $config['twilio_sid'] ?? '';
            $token = $config['api_key'] ?? '';
            $from  = $config['sender'] ?? '';

            $response = Http::withBasicAuth($sid, $token)
                ->asForm()
                ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", [
                    'From' => $from,
                    'To'   => $telephone,
                    'Body' => $message,
                ]);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::error('SMS Twilio échoué : ' . $e->getMessage());
            return false;
        }
    }

    private function envoyerOrange(array $config, string $telephone, string $message): bool
    {
        try {
            $response = Http::withToken($config['api_key'] ?? '')
                ->post('https://api.orange.com/smsmessaging/v1/outbound/tel:' . ($config['sender'] ?? '') . '/requests', [
                    'outboundSMSMessageRequest' => [
                        'address'            => "tel:{$telephone}",
                        'senderAddress'      => 'tel:' . ($config['sender'] ?? ''),
                        'outboundSMSTextMessage' => ['message' => $message],
                    ],
                ]);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::error('SMS Orange échoué : ' . $e->getMessage());
            return false;
        }
    }

    private function config(string $shopId): ?array
    {
        $settings = Settings::withoutGlobalScopes()->where('shopId', $shopId)->first();
        return $settings?->sms_config;
    }
}
