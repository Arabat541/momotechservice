<?php

namespace Tests\Feature;

use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthTest extends TestCase
{

    private function makeUser(array $attrs = []): User
    {
        return User::create(array_merge([
            'id' => \Illuminate\Support\Str::random(25),
            'email' => 'patron@test.com',
            'password' => Hash::make('password123'),
            'nom' => 'Dupont',
            'prenom' => 'Jean',
            'role' => 'patron',
        ], $attrs));
    }

    public function test_login_avec_bons_credentials(): void
    {
        $this->makeUser();

        $response = $this->post('/connexion', [
            'email' => 'patron@test.com',
            'password' => 'password123',
        ]);

        $response->assertRedirect();
        $this->assertNotNull(session('user_id'));
    }

    public function test_login_avec_mauvais_mot_de_passe(): void
    {
        $this->makeUser();

        $response = $this->post('/connexion', [
            'email' => 'patron@test.com',
            'password' => 'mauvaispassword',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertNull(session('user_id'));
    }

    public function test_login_email_inexistant(): void
    {
        $response = $this->post('/connexion', [
            'email' => 'inconnu@test.com',
            'password' => 'password123',
        ]);

        $response->assertSessionHasErrors('email');
    }

    public function test_login_password_trop_long_rejete(): void
    {
        $response = $this->post('/connexion', [
            'email' => 'patron@test.com',
            'password' => str_repeat('a', 300),
        ]);

        $response->assertSessionHasErrors('password');
    }

    public function test_logout_vide_la_session(): void
    {
        $this->makeUser();
        $this->post('/connexion', ['email' => 'patron@test.com', 'password' => 'password123']);

        $this->post('/deconnexion');

        $this->assertNull(session('user_id'));
    }

    public function test_throttle_login_bloque_apres_5_tentatives(): void
    {
        $this->makeUser();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/connexion', ['email' => 'patron@test.com', 'password' => 'faux']);
        }

        $response = $this->post('/connexion', ['email' => 'patron@test.com', 'password' => 'password123']);

        $response->assertStatus(429);
    }

    public function test_reset_password_email_inexistant(): void
    {
        $response = $this->post('/mot-de-passe-oublie', ['email' => 'inconnu@test.com']);

        // Le controller retourne back()->withErrors() — l'erreur est dans le bag global
        $response->assertRedirect();
        $this->assertNotEmpty($response->baseResponse->getSession()->get('errors'));
    }

    public function test_dashboard_redirige_si_non_authentifie(): void
    {
        $response = $this->get('/dashboard');

        $response->assertRedirect('/connexion');
    }

    // ── Changer son mot de passe ────────────────────────────────────────────

    private const CHANGEMENT = ['current_password' => 'password123', 'password' => 'nouveau-secret', 'password_confirmation' => 'nouveau-secret'];

    /** Crée un compte relié à une boutique, puis le connecte par le vrai formulaire. */
    private function connecter(string $role): User
    {
        $user = $this->makeUser(['role' => $role]);
        $user->shops()->attach(Shop::create(['nom' => 'Boutique', 'createdBy' => $user->id])->id);
        $this->post('/connexion', ['email' => $user->email, 'password' => 'password123']);

        return $user;
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['patron'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['caissiere'])]
    public function test_chacun_peut_changer_son_mot_de_passe(string $role): void
    {
        $user  = $this->connecter($role);
        $autre = $this->makeUser(['email' => 'autre@test.com']);

        // Le lien est dans le menu, et la page propose les trois champs.
        $this->get('/dashboard')->assertOk()->assertSee(route('mot-de-passe'), false);
        $this->get(route('mot-de-passe'))->assertOk()
            ->assertSee('name="current_password"', false)->assertSee('name="password"', false)->assertSee('name="password_confirmation"', false);

        $this->put(route('mot-de-passe.update'), self::CHANGEMENT)->assertSessionHasNoErrors()->assertRedirect(route('mot-de-passe'));

        $this->assertTrue(Hash::check('nouveau-secret', $user->fresh()->password));
        $this->assertTrue(Hash::check('password123', $autre->fresh()->password));
        $this->get(route('mot-de-passe'))->assertOk()->assertSee('Mot de passe modifié');

        // Seul le nouveau mot de passe ouvre la session suivante.
        $this->post('/deconnexion');
        $this->post('/connexion', ['email' => $user->email, 'password' => 'password123'])->assertSessionHasErrors('email');
        $this->post('/connexion', ['email' => $user->email, 'password' => 'nouveau-secret'])->assertRedirect(route('dashboard'));
        $this->get('/dashboard')->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\TestWith([['current_password' => 'mauvais-mdp'], 'current_password', 'Le mot de passe actuel est incorrect.'])]
    #[\PHPUnit\Framework\Attributes\TestWith([['current_password' => ''], 'current_password', 'Le champ « mot de passe actuel » est obligatoire.'])]
    #[\PHPUnit\Framework\Attributes\TestWith([['password_confirmation' => 'autre-chose'], 'password', 'La confirmation du champ « mot de passe » ne correspond pas.'])]
    #[\PHPUnit\Framework\Attributes\TestWith([['password' => 'court', 'password_confirmation' => 'court'], 'password', 'Le champ « mot de passe » doit contenir au moins 8 caractères.'])]
    #[\PHPUnit\Framework\Attributes\TestWith([['password' => 'password123', 'password_confirmation' => 'password123'], 'password', 'Le nouveau mot de passe doit être différent de l\'ancien.'])]
    public function test_un_changement_de_mot_de_passe_invalide_est_refuse(array $saisie, string $champ, string $message): void
    {
        $user = $this->connecter('caissiere');

        $this->put(route('mot-de-passe.update'), $saisie + self::CHANGEMENT)->assertSessionHasErrors([$champ => $message]);

        $this->assertTrue(Hash::check('password123', $user->fresh()->password));
    }

    public function test_changer_le_mot_de_passe_deconnecte_les_autres_appareils(): void
    {
        $user = $this->connecter('caissiere');
        $this->get('/dashboard')->assertOk();

        // Le mot de passe change ailleurs : autre appareil, patron, ou code reçu par e-mail.
        $user->fresh()->update(['password' => Hash::make('change-ailleurs')]);

        $this->get('/dashboard')->assertRedirect('/connexion');
        $this->assertNull(session('user_id'));
        $this->get('/connexion')->assertSee('Votre mot de passe a changé. Reconnectez-vous.');
    }

    public function test_on_ne_peut_pas_essayer_des_mots_de_passe_sans_fin(): void
    {
        $user = $this->connecter('caissiere');

        foreach (range(1, 5) as $i) {
            $this->put(route('mot-de-passe.update'), ['current_password' => "essai-$i"] + self::CHANGEMENT)->assertRedirect();
        }

        $this->put(route('mot-de-passe.update'), self::CHANGEMENT)->assertStatus(429);
        $this->assertTrue(Hash::check('password123', $user->fresh()->password));
    }

    public function test_l_ancienne_adresse_qui_ne_demandait_pas_le_mot_de_passe_actuel_est_fermee(): void
    {
        $user = $this->connecter('caissiere');

        $this->put('/dashboard/profil', ['password' => 'sans-controle'])->assertNotFound();

        $this->assertTrue(Hash::check('password123', $user->fresh()->password));
    }

    public function test_aucune_connexion_possible_en_dehors_du_site(): void
    {
        // Identifiant en chiffres : la table des jetons de l'ancienne API n'accepte que des nombres.
        $patron = $this->makeUser(['id' => '123456', 'two_factor_enabled' => true, 'google2fa_secret' => 'SECRET']);

        // L'ancienne API ne demandait pas le code de double authentification.
        $this->postJson('/api/login', ['email' => $patron->email, 'password' => 'password123'])->assertNotFound();

        // Un jeton créé avant la suppression de l'API n'ouvre plus rien.
        $id = DB::table('personal_access_tokens')->insertGetId([
            'tokenable_type' => User::class, 'tokenable_id' => $patron->id, 'name' => 'api',
            'token' => hash('sha256', 'ancien-jeton'), 'abilities' => '["*"]',
        ]);
        $this->withToken("$id|ancien-jeton")->get('/dashboard')->assertRedirect('/connexion');
    }
}
