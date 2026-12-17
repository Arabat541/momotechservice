<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Sale;
use App\Models\Settings;
use App\Models\Shop;
use App\Models\Stock;
use App\Models\User;
use App\Models\Warranty;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class Phase5FinalTest extends TestCase
{

    private User $patron;
    private User $caissiere;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->patron = User::create([
            'id' => Str::random(25), 'email' => 'patron@phase5.test',
            'password' => Hash::make('password123'), 'nom' => 'Patron', 'prenom' => 'P', 'role' => 'patron',
        ]);
        $this->caissiere = User::create([
            'id' => Str::random(25), 'email' => 'caiss@phase5.test',
            'password' => Hash::make('password123'), 'nom' => 'Caissiere', 'prenom' => 'C', 'role' => 'caissiere',
        ]);
        $this->shop = Shop::create([
            'id' => Str::random(25), 'nom' => 'Boutique P5', 'createdBy' => $this->patron->id,
        ]);
        $this->caissiere->shops()->attach($this->shop->id);
    }

    private function loginAs(User $user): void
    {
        $this->withSession([
            'user_id'         => $user->id,
            'user_role'       => $user->role,
            'user_email'      => $user->email,
            'user_nom'        => $user->nom,
            'user_prenom'     => $user->prenom,
            'current_shop_id' => $this->shop->id,
        ]);
    }

    // ── Dashboard revendeur ──────────────────────────────────────────────────

    public function test_dashboard_revendeur_accessible(): void
    {
        $revendeur = Client::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Revendeur Test', 'telephone' => '0700001111',
            'type' => 'revendeur', 'credit_limite' => 100000,
        ]);

        $this->loginAs($this->caissiere);
        $response = $this->get("/dashboard/clients/{$revendeur->id}/dashboard");
        $response->assertOk();
    }

    public function test_dashboard_particulier_redirige_vers_show(): void
    {
        $particulier = Client::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Client Normal', 'telephone' => '0700001112', 'type' => 'particulier',
        ]);

        $this->loginAs($this->caissiere);
        $response = $this->get("/dashboard/clients/{$particulier->id}/dashboard");
        $response->assertRedirect(route('clients.show', $particulier->id));
    }

    // ── Garanties ────────────────────────────────────────────────────────────

    public function test_creation_garantie_piece_detachee(): void
    {
        $revendeur = Client::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Revendeur G', 'telephone' => '0700001113',
            'type' => 'revendeur', 'credit_limite' => 50000,
        ]);

        $stock = Stock::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Écran iPhone 13', 'categorie' => 'piece_detachee',
            'quantite' => 10, 'prixAchat' => 5000, 'prixVente' => 8000,
        ]);

        $sale = Sale::create([
            'id' => Str::random(25), 'nom' => 'Écran iPhone 13', 'quantite' => 2,
            'client' => 'Revendeur G', 'prixVente' => 8000, 'total' => 16000,
            'stockId' => $stock->id, 'shopId' => $this->shop->id,
            'client_id' => $revendeur->id, 'mode_paiement' => 'comptant',
            'montant_paye' => 16000, 'reste_credit' => 0, 'statut' => 'soldee',
        ]);

        $this->loginAs($this->caissiere);
        $response = $this->post('/dashboard/garanties', [
            'sale_id'     => $sale->id,
            'duree_jours' => 90,
            'conditions'  => 'Garantie pièce uniquement, hors casse.',
        ]);

        $response->assertRedirect();
        $warranty = Warranty::withoutGlobalScopes()->where('sale_id', $sale->id)->first();
        $this->assertNotNull($warranty);
        $this->assertEquals(90, $warranty->duree_jours);
        $this->assertEquals('active', $warranty->statut);
        $this->assertTrue($warranty->isActive());
    }

    public function test_garantie_accessoire_refusee(): void
    {
        $stock = Stock::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Coque iPhone', 'categorie' => 'accessoire',
            'quantite' => 5, 'prixAchat' => 500, 'prixVente' => 1000,
        ]);

        $sale = Sale::create([
            'id' => Str::random(25), 'nom' => 'Coque iPhone', 'quantite' => 1,
            'client' => 'Client', 'prixVente' => 1000, 'total' => 1000,
            'stockId' => $stock->id, 'shopId' => $this->shop->id,
            'mode_paiement' => 'comptant', 'montant_paye' => 1000, 'reste_credit' => 0, 'statut' => 'soldee',
        ]);

        $this->loginAs($this->caissiere);
        $response = $this->post('/dashboard/garanties', [
            'sale_id'     => $sale->id,
            'duree_jours' => 30,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertEquals(0, Warranty::withoutGlobalScopes()->count());
    }

    public function test_utilisation_garantie(): void
    {
        $stock = Stock::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Batterie', 'categorie' => 'piece_detachee',
            'quantite' => 5, 'prixAchat' => 2000, 'prixVente' => 3500,
        ]);

        $sale = Sale::create([
            'id' => Str::random(25), 'nom' => 'Batterie', 'quantite' => 1,
            'client' => 'Client', 'prixVente' => 3500, 'total' => 3500,
            'stockId' => $stock->id, 'shopId' => $this->shop->id,
            'mode_paiement' => 'comptant', 'montant_paye' => 3500, 'reste_credit' => 0, 'statut' => 'soldee',
        ]);

        $warranty = Warranty::create([
            'id' => Str::random(25), 'sale_id' => $sale->id,
            'shopId' => $this->shop->id, 'designation' => 'Batterie',
            'duree_jours' => 30, 'date_debut' => now()->toDateString(),
            'date_expiration' => now()->addDays(30)->toDateString(),
            'statut' => 'active', 'created_by' => $this->caissiere->id,
        ]);

        $this->loginAs($this->caissiere);
        $this->post("/dashboard/garanties/{$warranty->id}/utiliser", [
            'notes' => 'Remplacement défaut fabrication.',
        ]);

        $warranty->refresh();
        $this->assertEquals('utilisee', $warranty->statut);
    }

    /** Le statut suit la date d'expiration ; le dernier jour est encore couvert. */
    public function test_une_garantie_expiree_est_affichee_et_filtree_comme_expiree(): void
    {
        $this->app->bind('dompdf.wrapper', fn() => new class {
            private string $html = '';
            public function loadView($vue, $donnees = []) { $this->html = view($vue, $donnees)->render(); return $this; }
            public function setPaper(...$x) { return $this; }
            public function download(...$x) { return response($this->html); }
        });
        $stock = Stock::create([
            'shopId' => $this->shop->id, 'nom' => 'Pièce', 'categorie' => 'piece_detachee',
            'quantite' => 5, 'prixAchat' => 2000, 'prixVente' => 3500,
        ]);
        $sale = Sale::create([
            'nom' => 'Pièce', 'quantite' => 1, 'client' => 'Client', 'prixVente' => 3500, 'total' => 3500,
            'stockId' => $stock->id, 'shopId' => $this->shop->id, 'mode_paiement' => 'comptant', 'montant_paye' => 3500,
        ]);
        $attendus  = ['Hier' => 'Expirée', 'Aujourdhui' => 'Active', 'Demain' => 'Active', 'Servie' => 'Utilisée', 'Classée' => 'Expirée'];
        $garanties = [];
        foreach (['Hier' => [-1, 'active'], 'Aujourdhui' => [0, 'active'], 'Demain' => [1, 'active'], 'Servie' => [-1, 'utilisee'], 'Classée' => [-1, 'expiree']] as $nom => [$jours, $statut]) {
            $garanties[$nom] = Warranty::create([
                'sale_id' => $sale->id, 'shopId' => $this->shop->id, 'designation' => $nom, 'duree_jours' => 30,
                'date_debut' => now()->addDays($jours - 30), 'date_expiration' => now()->addDays($jours),
                'statut' => $statut, 'created_by' => $this->caissiere->id,
            ]);
        }
        $this->loginAs($this->caissiere);
        // Statut affiché sur la ligne de chaque garantie.
        $lignes = function (string $page, array $filtre = []) use ($attendus) {
            $html = $this->get(route($page, $filtre))->assertOk()->getContent();
            preg_match_all('#<tr.*?</tr>#s', $html, $tr);
            $trouves = [];
            foreach ($tr[0] as $ligne) {
                foreach (array_keys($attendus) as $nom) {
                    if (preg_match("#>$nom</td>#", $ligne) && preg_match('#(Active|Utilisée|Expirée)</span>#', $ligne, $m)) {
                        $trouves[$nom] = $m[1];
                    }
                }
            }

            return $trouves;
        };

        foreach (['warranties.index', 'garanties.export.pdf'] as $page) {
            $this->assertEquals($attendus, $lignes($page), $page);
            foreach (['active' => 'Active', 'expiree' => 'Expirée', 'utilisee' => 'Utilisée'] as $filtre => $statut) {
                $this->assertEquals(array_filter($attendus, fn($s) => $s === $statut), $lignes($page, ['statut' => $filtre]), "$page $filtre");
            }
        }
        $this->get(route('warranties.index'))->assertSee('(dernier jour)')->assertSee('(encore 1 j)');

        $utiliser = fn($nom) => $this->post(route('warranties.utiliser', $garanties[$nom]->id), ['notes' => 'Défaut']);
        $utiliser('Hier')->assertSessionHas('error');
        $utiliser('Aujourdhui')->assertSessionHas('success');
    }

    private function vendre(string $nom, string $categorie): Sale
    {
        $stock = Stock::create([
            'shopId' => $this->shop->id, 'nom' => $nom, 'categorie' => $categorie,
            'quantite' => 5, 'prixAchat' => 2000, 'prixVente' => 3500,
        ]);

        return Sale::create([
            'nom' => $nom, 'quantite' => 1, 'client' => 'Client', 'prixVente' => 3500, 'total' => 3500, 'date' => now(),
            'numeroVente' => "V-$nom", 'stockId' => $stock->id, 'shopId' => $this->shop->id,
            'mode_paiement' => 'comptant', 'montant_paye' => 3500,
        ]);
    }

    public function test_on_cree_une_garantie_depuis_la_liste_des_ventes(): void
    {
        $piece = $this->vendre('Batterie', 'piece_detachee');
        $coque = $this->vendre('Coque', 'accessoire');
        $lien  = fn(Sale $vente) => route('warranties.index', ['vente' => $vente->id]);

        $this->loginAs($this->patron);
        $this->get(route('article'))->assertOk()->assertDontSee($lien($piece));

        $this->loginAs($this->caissiere);
        $this->get(route('article'))->assertOk()->assertSee($lien($piece))->assertDontSee($lien($coque));

        $this->get($lien($piece))->assertOk()->assertSee('V-Batterie')
            ->assertSee('name="sale_id" value="' . $piece->id . '"', false);
        // Sans vente choisie, ou avec un accessoire, il n'y a pas de formulaire à remplir.
        $this->get(route('warranties.index'))->assertOk()->assertDontSee('name="sale_id"', false);
        $this->get($lien($coque))->assertOk()->assertDontSee('name="sale_id"', false);

        $creer = fn() => $this->post(route('warranties.store'), ['sale_id' => $piece->id]);
        $creer()->assertSessionHas('success');
        $garantie = Warranty::withoutGlobalScopes()->where('sale_id', $piece->id)->sole();
        $this->get(route('article'))->assertSee(route('warranties.show', $garantie->id))->assertDontSee($lien($piece));

        // Un double-clic ne crée pas une deuxième garantie.
        $creer()->assertSessionHas('error');
        $this->assertSame(1, Warranty::withoutGlobalScopes()->count());
    }

    /** Le patron enregistre la règle des pièces vendues dans Paramètres. */
    private function reglerGarantie(int $duree, string $depart, string $conditions = ''): void
    {
        $this->loginAs($this->patron);
        $this->post(route('parametres.update'), [
            'duree_garantie' => 7, 'message_garantie' => 'Réparations',
            'duree_garantie_piece' => $duree, 'depart_garantie_piece' => $depart, 'conditions_garantie_piece' => $conditions,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->loginAs($this->caissiere);
    }

    public function test_le_patron_fixe_la_garantie_et_la_caissiere_ne_peut_rien_changer(): void
    {
        $creer = function (Sale $vente) {
            // La caissière trafique le formulaire : c'est ignoré.
            $this->post(route('warranties.store'), ['sale_id' => $vente->id, 'duree_jours' => 3650, 'conditions' => 'Tout est couvert'])
                ->assertSessionHas('success');

            return Warranty::withoutGlobalScopes()->where('sale_id', $vente->id)->sole();
        };
        $ilYaDixJours = function (string $nom) {
            $vente = $this->vendre($nom, 'piece_detachee');
            $vente->update(['date' => now()->subDays(10)]);

            return $vente;
        };

        // Sans réglage : 90 jours à partir de la vente.
        $this->loginAs($this->caissiere);
        $garantie = $creer($ilYaDixJours('A'));
        $this->assertSame(90, $garantie->duree_jours);
        $this->assertNull($garantie->conditions);
        $this->assertSame(now()->subDays(10)->toDateString(), $garantie->date_debut->toDateString());
        $this->assertSame(now()->addDays(80)->toDateString(), $garantie->date_expiration->toDateString());

        $this->reglerGarantie(30, 'vente', 'Hors casse');
        // Enregistrer ensuite les infos de l'entreprise n'efface pas la règle.
        $this->loginAs($this->patron);
        $this->post(route('parametres.update'), ['nomEntreprise' => 'Momo', 'duree_garantie' => 7, 'message_garantie' => 'Réparations']);
        $this->get(route('parametres'))->assertOk()->assertSee('name="duree_garantie_piece" value="30"', false)->assertSee('Hors casse');

        $this->loginAs($this->caissiere);
        $vente = $ilYaDixJours('B');
        $this->get(route('warranties.index', ['vente' => $vente->id]))->assertOk()
            ->assertSee('30 jours')->assertSee('Hors casse')->assertSee(now()->addDays(20)->format('d/m/Y'))
            ->assertDontSee('name="duree_jours"', false);
        $garantie = $creer($vente);
        $this->assertSame([30, 'Hors casse'], [$garantie->duree_jours, $garantie->conditions]);
        $this->assertSame(now()->addDays(20)->toDateString(), $garantie->date_expiration->toDateString());

        $this->reglerGarantie(30, 'creation');
        $garantie = $creer($ilYaDixJours('C'));
        $this->assertSame(now()->toDateString(), $garantie->date_debut->toDateString());
        $this->assertSame(now()->addDays(30)->toDateString(), $garantie->date_expiration->toDateString());

        // Une garantie utilisée ou finie ne peut pas être recréée : ce serait prolonger la règle du patron.
        $garantie->update(['statut' => 'utilisee']);
        $this->post(route('warranties.store'), ['sale_id' => $garantie->sale_id])->assertSessionHas('error');
        $this->assertSame(3, Warranty::withoutGlobalScopes()->count());
    }

    public function test_pas_de_garantie_si_le_patron_met_zero_ou_si_le_delai_est_passe(): void
    {
        $vente = $this->vendre('Batterie', 'piece_detachee');
        $vente->update(['date' => now()->subDays(31)]);

        foreach ([[0, 'creation'], [30, 'vente']] as [$duree, $depart]) {
            $this->reglerGarantie($duree, $depart);
            $lien = route('warranties.index', ['vente' => $vente->id]);
            $this->get(route('article'))->assertOk()->assertDontSee($lien);
            $this->get($lien)->assertOk()->assertDontSee('name="sale_id"', false);
            $this->post(route('warranties.store'), ['sale_id' => $vente->id])->assertSessionHas('error');
        }
        $this->assertSame(0, Warranty::withoutGlobalScopes()->count());

        // Dernier jour : encore possible.
        $vente->update(['date' => now()->subDays(30)]);
        $this->post(route('warranties.store'), ['sale_id' => $vente->id])->assertSessionHas('success');
    }

    public function test_la_fiche_montre_la_note_d_utilisation(): void
    {
        $vente = $this->vendre('Batterie', 'piece_detachee');
        $this->loginAs($this->caissiere);
        $this->post(route('warranties.store'), ['sale_id' => $vente->id, 'duree_jours' => 90]);
        $garantie = Warranty::withoutGlobalScopes()->sole();

        $this->post(route('warranties.utiliser', $garantie->id), ['notes' => 'Batterie gonflée au bout de deux semaines']);

        $this->get(route('warranties.show', $garantie->id))->assertOk()->assertSee('Batterie gonflée au bout de deux semaines');
    }

    // ── Config SMS ───────────────────────────────────────────────────────────

    public function test_patron_peut_configurer_sms(): void
    {
        $this->loginAs($this->patron);
        $response = $this->post('/dashboard/parametres/sms', [
            'sms_enabled'  => '1',
            'sms_provider' => 'twilio',
            'sms_api_key'  => 'token_test_123',
            'sms_sender'   => '+22500000000',
            'twilio_sid'   => 'AC_test_sid',
        ]);

        $response->assertRedirect();
        $settings = Settings::withoutGlobalScopes()->where('shopId', $this->shop->id)->first();
        $this->assertNotNull($settings);
        $this->assertEquals('twilio', $settings->sms_config['provider']);
        $this->assertTrue($settings->sms_config['enabled']);
    }
}
