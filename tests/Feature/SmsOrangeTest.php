<?php

namespace Tests\Feature;

use App\Models\Settings;
use App\Models\Shop;
use App\Models\User;
use App\Services\SmsService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Réglages et envoi des SMS par Orange. Orange est remplacé par un faux : rien ne part vraiment. */
class SmsOrangeTest extends TestCase
{
    private const SAISIE = ['sms_enabled' => '1', 'sms_client_id' => 'mon-id', 'sms_client_secret' => 'mon-secret', 'sms_sender_name' => ''];

    private User $patron;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->patron = $this->creerUtilisateur('patron');
        $this->shop   = Shop::create(['nom' => 'Hôtel du Téléphone', 'createdBy' => $this->patron->id]);
        $this->connecter($this->patron, $this->shop->id);
        Http::preventStrayRequests();
    }

    private function creerUtilisateur(string $role): User
    {
        return User::create(['email' => "$role@sms.test", 'password' => Hash::make('password'), 'nom' => 'Test', 'prenom' => 'Sms', 'role' => $role]);
    }

    private function connecter(User $user, ?string $shopId): void
    {
        $this->withSession(['user_id' => $user->id, 'user_role' => $user->role, 'current_shop_id' => $shopId]);
    }

    private function enregistrer(array $saisie = [])
    {
        return $this->post(route('parametres.sms'), $saisie + self::SAISIE);
    }

    private function reglages(): ?array
    {
        return Settings::where('shopId', $this->shop->id)->first()?->sms_config;
    }

    private function fauxOrange(array $reponses = []): void
    {
        Http::fake($reponses + [
            'api.orange.com/oauth/v3/token'    => Http::response(['token_type' => 'Bearer', 'access_token' => 'jeton-1', 'expires_in' => '3600']),
            'api.orange.com/smsmessaging/*'    => Http::response(['outboundSMSMessageRequest' => []], 201),
            'api.orange.com/sms/admin/*'       => Http::response([
                ['status' => 'EXPIRED', 'availableUnits' => 50, 'expirationDate' => '2026-01-01T00:00:00Z'],
                ['status' => 'ACTIVE', 'availableUnits' => 119, 'expirationDate' => '2027-01-16T10:00:00Z'],
            ]),
        ]);
    }

    /** Requêtes envoyées à Orange dont l'adresse contient ce texte. */
    private function requetes(string $adresse)
    {
        return Http::recorded(fn($requete) => str_contains($requete->url(), $adresse))->map(fn($r) => $r[0])->values();
    }

    private function envoyer(): bool
    {
        return app(SmsService::class)->envoyerPretPourRetrait('07 00 00 00 01', 'REP-ABCD1234', $this->shop->id);
    }

    // ── Réglages ────────────────────────────────────────────────────────────

    public function test_le_patron_enregistre_ses_identifiants_et_le_secret_reste_cache(): void
    {
        $this->get(route('parametres'))->assertOk()->assertSee('name="sms_client_id"', false)
            ->assertSee('name="sms_client_secret"', false)->assertSee('name="sms_enabled"', false);

        $this->enregistrer(['sms_sender_name' => 'MOMO TECH'])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertTrue($this->reglages()['enabled']);
        $this->assertSame('MOMO TECH', $this->reglages()['sender_name']);
        $this->assertStringNotContainsString('mon-secret', json_encode($this->reglages()));
        $this->assertSame('mon-secret', Crypt::decryptString($this->reglages()['client_secret']));
        $this->assertSame([$this->shop->id], Settings::boutiquesAvecSms());
        $this->get(route('parametres'))->assertOk()->assertSee('mon-id')->assertDontSee('mon-secret')->assertDontSee($this->reglages()['client_secret']);

        // Case du secret laissée vide : l'ancien est gardé. Case « activer » décochée : plus rien ne part.
        $this->enregistrer(['sms_client_secret' => '', 'sms_enabled' => null])->assertSessionHasNoErrors();
        $this->assertSame('mon-secret', Crypt::decryptString($this->reglages()['client_secret']));
        $this->assertSame([], Settings::boutiquesAvecSms());
        $this->assertFalse($this->envoyer());
    }

    public function test_des_reglages_incomplets_sont_refuses(): void
    {
        $this->enregistrer(['sms_client_id' => ''])->assertSessionHasErrors('sms_client_id');
        $this->enregistrer(['sms_client_secret' => ''])->assertSessionHasErrors('sms_client_secret');
        $this->enregistrer(['sms_sender_name' => 'MOMO TECH SERVICE'])->assertSessionHasErrors('sms_sender_name');
        $this->enregistrer(['sms_sender_name' => 'Télé'])->assertSessionHasErrors('sms_sender_name');
        $this->assertNull($this->reglages());
        $this->assertArrayNotHasKey('sms_client_secret', session()->getOldInput());

        // Vue « toutes les boutiques » : il faut d'abord en choisir une.
        $this->connecter($this->patron, null);
        $this->get(route('parametres'))->assertOk()->assertDontSee('name="sms_client_id"', false);
        $this->enregistrer()->assertSessionHas('error');
        $this->post(route('parametres.sms.test'), ['sms_test_telephone' => '0700000001'])->assertSessionHas('error');
        $this->assertNull($this->reglages());
    }

    public function test_la_caissiere_ne_touche_pas_aux_reglages(): void
    {
        $caissiere = $this->creerUtilisateur('caissiere');
        $caissiere->shops()->attach($this->shop->id);
        $this->connecter($caissiere, $this->shop->id);

        $this->enregistrer()->assertForbidden();
        $this->post(route('parametres.sms.test'), ['sms_test_telephone' => '0700000001'])->assertForbidden();
        $this->assertNull($this->reglages());
    }

    // ── Envoi ───────────────────────────────────────────────────────────────

    public function test_le_sms_part_au_format_demande_par_orange(): void
    {
        $this->fauxOrange();
        $this->enregistrer(['sms_sender_name' => 'MOMO TECH']);

        $this->assertTrue($this->envoyer());
        $this->assertTrue($this->envoyer());

        // Un seul jeton pour plusieurs SMS : il est valable une heure.
        $jetons = $this->requetes('/oauth/v3/token');
        $this->assertCount(1, $jetons);
        $this->assertSame('Basic ' . base64_encode('mon-id:mon-secret'), $jetons[0]->header('Authorization')[0]);
        $this->assertSame('client_credentials', $jetons[0]['grant_type']);

        $sms = $this->requetes('/smsmessaging/');
        $this->assertCount(2, $sms);
        $this->assertSame('https://api.orange.com/smsmessaging/v1/outbound/tel%3A%2B2250000/requests', $sms[0]->url());
        $this->assertSame('Bearer jeton-1', $sms[0]->header('Authorization')[0]);
        $corps = $sms[0]['outboundSMSMessageRequest'];
        $this->assertSame(['tel:+2250700000001', 'tel:+2250000', 'MOMO TECH'], [$corps['address'], $corps['senderAddress'], $corps['senderName']]);
        $this->assertStringContainsString('REP-ABCD1234', $corps['outboundSMSTextMessage']['message']);
    }

    public function test_un_jeton_expire_est_remplace_et_le_sms_part_quand_meme(): void
    {
        $this->fauxOrange([
            'api.orange.com/oauth/v3/token' => Http::sequence()
                ->push(['access_token' => 'jeton-1', 'expires_in' => '3600'])->push(['access_token' => 'jeton-2', 'expires_in' => '3600']),
            'api.orange.com/smsmessaging/*' => Http::sequence()->push(['code' => 42, 'message' => 'Expired credentials'], 401)->push([], 201),
        ]);
        $this->enregistrer();

        $this->assertTrue($this->envoyer());

        $this->assertSame(['Bearer jeton-1', 'Bearer jeton-2'], $this->requetes('/smsmessaging/')->map(fn($r) => $r->header('Authorization')[0])->all());
        // Sans nom d'expéditeur, Orange met celui de l'abonnement.
        $this->assertArrayNotHasKey('senderName', $this->requetes('/smsmessaging/')[0]['outboundSMSMessageRequest']);
    }

    /** Un caractère comme « ê » ou « ° » ferait passer la limite de 160 à 70 caractères : le SMS coûterait double. */
    public function test_chaque_message_tient_dans_un_seul_sms_et_dit_qui_ecrit(): void
    {
        $this->fauxOrange();
        $this->enregistrer();
        $service = app(SmsService::class);
        $service->envoyerNotificationReparation('0700000001', 'REP-ABCD1234', $this->shop->id);
        $service->envoyerPretPourRetrait('0700000001', 'REP-ABCD1234', $this->shop->id);
        $service->envoyerRelance('0700000001', 'REP-ABCD1234', 0, $this->shop->id);
        $service->envoyerRelance('0700000001', 'REP-ABCD1234', 1, $this->shop->id);
        Settings::where('shopId', $this->shop->id)->first()->update(['companyInfo' => ['nom' => 'MOMO TECH SERVICE']]);
        $service->envoyerRelance('0700000001', 'REP-ABCD1234', 1, $this->shop->id);

        $messages = $this->requetes('/smsmessaging/')->map(fn($r) => $r['outboundSMSMessageRequest']['outboundSMSTextMessage']['message']);
        $this->assertCount(5, $messages);
        foreach ($messages as $message) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9 .,:()\-\'éèàù]{1,160}$/u', $message);
            $this->assertStringContainsString('REP-ABCD1234', $message);
        }
        $this->assertStringStartsWith('Hotel du Telephone : ', $messages[0]);
        $this->assertStringStartsWith('MOMO TECH SERVICE : ', $messages[4]);
    }

    // ── Bouton de test ──────────────────────────────────────────────────────

    private function tester()
    {
        return $this->post(route('parametres.sms.test'), ['sms_test_telephone' => '0700000001']);
    }

    public function test_le_bouton_de_test_marche_avant_l_activation_et_donne_le_solde(): void
    {
        $this->fauxOrange();
        $this->tester()->assertSessionHas('error'); // rien d'enregistré
        $this->enregistrer(['sms_enabled' => null]);
        $this->get(route('parametres'))->assertSee('name="sms_test_telephone"', false);

        $this->tester()->assertSessionHas('success', fn($m) => str_contains($m, '119') && str_contains($m, '16/01/2027'));

        $this->assertCount(1, $this->requetes('/smsmessaging/'));
    }

    public function test_le_bouton_de_test_explique_des_identifiants_refuses(): void
    {
        $this->fauxOrange(['api.orange.com/oauth/v3/token' => Http::response(['error' => 'invalid_client'], 401)]);
        $this->enregistrer();

        $this->tester()->assertSessionHas('error', fn($m) => str_contains($m, 'Client ID'));

        $this->assertCount(0, $this->requetes('/smsmessaging/'));
        $this->assertFalse($this->envoyer());
    }

    public function test_le_bouton_de_test_signale_un_forfait_vide(): void
    {
        $this->fauxOrange([
            'api.orange.com/smsmessaging/*' => Http::response(['requestError' => []], 403),
            'api.orange.com/sms/admin/*'    => Http::response([['status' => 'EXPIRED', 'availableUnits' => 50]]),
        ]);
        $this->enregistrer();

        $this->tester()->assertSessionHas('error', fn($m) => str_contains($m, 'forfait'));
    }
}
