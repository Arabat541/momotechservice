<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\CashSession;
use App\Models\Repair;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\Stock;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class BusinessLogicTest extends TestCase
{

    private User $patron;
    private User $caissiere;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->patron = User::create([
            'id' => Str::random(25), 'email' => 'patron@test.com',
            'password' => Hash::make('password123'), 'nom' => 'Patron', 'prenom' => 'Test', 'role' => 'patron',
        ]);
        $this->caissiere = User::create([
            'id' => Str::random(25), 'email' => 'caissiere@test.com',
            'password' => Hash::make('password123'), 'nom' => 'Caissiere', 'prenom' => 'Test', 'role' => 'caissiere',
        ]);

        $this->shop = Shop::create([
            'id' => Str::random(25), 'nom' => 'Boutique Test', 'createdBy' => $this->patron->id,
        ]);

        $this->caissiere->shops()->attach($this->shop->id);
    }

    private function loginAs(User $user, Shop $shop): void
    {
        $this->withSession([
            'user_id'          => $user->id,
            'user_role'        => $user->role,
            'user_email'       => $user->email,
            'user_nom'         => $user->nom,
            'user_prenom'      => $user->prenom,
            'current_shop_id'  => $shop->id,
        ]);
    }

    // ── Caisse ──────────────────────────────────────────────────────────────

    public function test_caissiere_peut_ouvrir_caisse(): void
    {
        $this->loginAs($this->caissiere, $this->shop);

        $response = $this->post('/dashboard/caisse/ouvrir', ['montant_ouverture' => 50000]);

        $response->assertRedirect();
        $this->assertDatabaseHas('cash_sessions', [
            'shopId' => $this->shop->id,
            'userId' => $this->caissiere->id,
            'statut' => 'ouverte',
        ]);
    }

    public function test_double_ouverture_caisse_refusee(): void
    {
        $this->loginAs($this->caissiere, $this->shop);

        $this->post('/dashboard/caisse/ouvrir', ['montant_ouverture' => 50000]);
        $response = $this->post('/dashboard/caisse/ouvrir', ['montant_ouverture' => 50000]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertEquals(1, CashSession::withoutGlobalScopes()->where('shopId', $this->shop->id)->count());
    }

    public function test_patron_ne_peut_pas_ouvrir_caisse(): void
    {
        // L'ouverture de caisse est réservée à la caissière (role:caissiere)
        $this->loginAs($this->patron, $this->shop);

        $response = $this->post('/dashboard/caisse/ouvrir', ['montant_ouverture' => 50000]);

        $response->assertStatus(403);
    }

    // ── Clients ─────────────────────────────────────────────────────────────

    public function test_creation_client(): void
    {
        $this->loginAs($this->caissiere, $this->shop);

        $response = $this->post('/dashboard/clients', [
            'nom'       => 'Moussa Diallo',
            'telephone' => '0700000001',
            'type'      => 'particulier',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('clients', ['telephone' => '0700000001', 'shopId' => $this->shop->id]);
    }

    public function test_creation_client_revendeur_avec_credit_limite(): void
    {
        $this->loginAs($this->patron, $this->shop);

        $response = $this->post('/dashboard/clients', [
            'nom'           => 'Tech Express',
            'telephone'     => '0700000002',
            'type'          => 'revendeur',
            'nom_boutique'  => 'Tech Express SARL',
            'credit_limite' => 500000,
            'shop_id'       => $this->shop->id, // patron doit préciser la boutique cible
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('clients', ['telephone' => '0700000002', 'type' => 'revendeur']);
    }

    /** Tant que la caisse est ouverte, le montant attendu n'est pas calculé : un tiret, pas « 0 F ». */
    public function test_une_caisse_ouverte_n_affiche_pas_zero_comme_montant_attendu(): void
    {
        $caisse = CashSession::create([
            'shopId' => $this->shop->id, 'userId' => $this->caissiere->id,
            'date' => now()->toDateString(), 'montant_ouverture' => 0, 'statut' => 'ouverte',
        ]);
        $this->loginAs($this->caissiere, $this->shop);
        $page = fn() => preg_replace('/\s+/', ' ', strip_tags($this->get(route('caisse.show', $caisse->id))->getContent()));

        $this->assertStringContainsString('Attendu fermeture —', $page());

        // Une fois la caisse fermée, un vrai zéro s'affiche.
        $this->post(route('caisse.fermer', $caisse->id), ['montant_fermeture_reel' => 0])->assertSessionHas('success');
        $this->assertStringContainsString('Attendu fermeture 0 F', $page());
    }

    // ── Acompte d'une réparation ────────────────────────────────────

    public function test_l_acompte_d_une_reparation_entre_dans_la_caisse_ouverte(): void
    {
        $caisse = CashSession::create([
            'shopId' => $this->shop->id, 'userId' => $this->caissiere->id,
            'date' => now()->toDateString(), 'montant_ouverture' => 0, 'statut' => 'ouverte',
        ]);

        $this->loginAs($this->caissiere, $this->shop);

        $response = $this->post('/dashboard/reparations', [
            'type_reparation'        => 'place',
            'client_nom'             => 'Alice Martin',
            'client_telephone'       => '0612345678',
            'appareil_marque_modele' => 'Samsung Galaxy S21',
            'numeroReparation'       => 'REP-FACT-001',
            'montant_paye'           => 5000,
        ]);

        $response->assertRedirect();
        $repair = Repair::withoutGlobalScopes()->where('numeroReparation', 'REP-FACT-001')->first();
        $this->assertEquals(5000, $repair->montant_paye);
        $this->assertDatabaseHas('repair_payments', ['repair_id' => $repair->id, 'montant' => 5000, 'cash_session_id' => $caisse->id]);
    }

    public function test_creation_reparation_sans_caisse_bloquee(): void
    {
        // Règle métier : caisse obligatoire pour créer une réparation
        $this->loginAs($this->caissiere, $this->shop);

        $response = $this->post('/dashboard/reparations', [
            'type_reparation'        => 'place',
            'client_nom'             => 'Bob Dupont',
            'client_telephone'       => '0699999999',
            'appareil_marque_modele' => 'iPhone 12',
            'numeroReparation'       => 'REP-NOFACT-001',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertDatabaseMissing('repairs', ['numeroReparation' => 'REP-NOFACT-001']);
    }

    // ── Diagnostic (caissière) ──────────────────────────────────────────────

    public function test_caissiere_peut_mettre_a_jour_diagnostic(): void
    {
        $repair = Repair::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'numeroReparation' => 'REP-DIAG-001', 'type_reparation' => 'place',
            'client_nom' => 'Test', 'client_telephone' => '0600000000',
            'appareil_marque_modele' => 'Test', 'pannes_services' => [],
            'pieces_rechange_utilisees' => [], 'total_reparation' => 0,
            'montant_paye' => 0, 'reste_a_payer' => 0,
            'statut_reparation' => 'En cours', 'etat_paiement' => 'Non soldé',
            'userId' => $this->caissiere->id,
        ]);

        $this->loginAs($this->caissiere, $this->shop);

        $response = $this->put("/dashboard/reparations/{$repair->id}/diagnostic", [
            'statut_reparation' => 'Terminé',
            'notes_technicien'  => 'Écran fissuré remplacé, batterie changée.',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('repairs', [
            'id'                => $repair->id,
            'statut_reparation' => 'Terminé',
        ]);
    }

    // ── Vente à crédit ───────────────────────────────────────────────────────

    public function test_vente_credit_revendeur_piece_detachee(): void
    {
        CashSession::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id, 'userId' => $this->caissiere->id,
            'date' => now()->toDateString(), 'montant_ouverture' => 0, 'statut' => 'ouverte',
        ]);

        $revendeur = Client::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Revendeur Test', 'telephone' => '0700000010',
            'type' => 'revendeur', 'credit_limite' => 100000, 'solde_credit' => 0,
        ]);

        $stock = Stock::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Écran iPhone 12', 'categorie' => 'piece_detachee',
            'quantite' => 10, 'prixAchat' => 5000, 'prixVente' => 8000,
            'prix_revendeur' => 7000, // prixGros exige qty >= 10 ; prix_revendeur s'applique à toute quantité
        ]);

        $this->loginAs($this->caissiere, $this->shop);

        $response = $this->post('/dashboard/article/vendre', [
            'article_id'    => $stock->id,
            'quantite'      => 2,
            'client_id'     => $revendeur->id,
            'mode_paiement' => 'credit',
            'montant_paye'  => 0,
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $revendeur->refresh();
        $this->assertEquals(14000, $revendeur->solde_credit); // 2 × 7000 (prix gros)
        $this->assertEquals(8, Stock::withoutGlobalScopes()->find($stock->id)->quantite);
        $this->assertDatabaseHas('credit_transactions', ['client_id' => $revendeur->id, 'type' => 'dette']);
    }

    public function test_vente_credit_particulier_refusee(): void
    {
        $particulier = Client::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Client Normal', 'telephone' => '0700000011',
            'type' => 'particulier', 'credit_limite' => 0,
        ]);

        $stock = Stock::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Écran Samsung', 'categorie' => 'piece_detachee',
            'quantite' => 5, 'prixAchat' => 3000, 'prixVente' => 5000,
        ]);

        $this->loginAs($this->caissiere, $this->shop);

        $response = $this->post('/dashboard/article/vendre', [
            'article_id'    => $stock->id,
            'quantite'      => 1,
            'client_id'     => $particulier->id,
            'mode_paiement' => 'credit',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertDatabaseMissing('Sale', ['stockId' => $stock->id]);
    }

    public function test_vente_credit_depasse_limite_refusee(): void
    {
        $revendeur = Client::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Revendeur Limite', 'telephone' => '0700000012',
            'type' => 'revendeur', 'credit_limite' => 1000, 'solde_credit' => 0,
        ]);

        $stock = Stock::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Pièce chère', 'categorie' => 'piece_detachee',
            'quantite' => 5, 'prixAchat' => 1000, 'prixVente' => 2000,
        ]);

        $this->loginAs($this->caissiere, $this->shop);

        $response = $this->post('/dashboard/article/vendre', [
            'article_id'    => $stock->id,
            'quantite'      => 1,
            'client_id'     => $revendeur->id,
            'mode_paiement' => 'credit',
            'montant_paye'  => 0,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
    }

    // ── Remboursement crédit ─────────────────────────────────────────────────

    public function test_remboursement_credit_met_a_jour_solde(): void
    {
        $revendeur = Client::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Revendeur Rembourse', 'telephone' => '0700000013',
            'type' => 'revendeur', 'credit_limite' => 50000, 'solde_credit' => 20000,
        ]);
        CashSession::create([
            'shopId' => $this->shop->id, 'userId' => $this->caissiere->id,
            'date' => now()->toDateString(), 'montant_ouverture' => 0, 'statut' => 'ouverte',
        ]);

        $this->loginAs($this->caissiere, $this->shop);

        // L'endpoint attend lignes[].moyen + lignes[].montant (paiement multi-lignes)
        $response = $this->post("/dashboard/clients/{$revendeur->id}/remboursement", [
            'lignes' => [
                ['moyen' => 'especes', 'montant' => 5000],
            ],
            'notes' => 'Paiement partiel',
        ]);

        $response->assertRedirect();
        $revendeur->refresh();
        $this->assertEquals(15000, $revendeur->solde_credit);
        $this->assertDatabaseHas('credit_transactions', [
            'client_id' => $revendeur->id, 'type' => 'remboursement', 'montant' => 5000,
        ]);
    }

    public function test_modifier_un_article_garde_les_ventes_faites_entre_temps(): void
    {
        $stock = Stock::create([
            'shopId' => $this->shop->id, 'nom' => 'Batterie', 'categorie' => 'piece_detachee',
            'quantite' => 10, 'prixAchat' => 1000, 'prixVente' => 3000,
        ]);
        $this->loginAs($this->patron, $this->shop);
        $modifier = fn(int $affichee, int $quantite, int $prix) => $this->put(route('stocks.update', $stock->id), [
            'nom' => 'Batterie', 'prixAchat' => 1000, 'prixVente' => $prix,
            'prix_revendeur' => '', 'prix_demi_gros' => '', 'prixGros' => '',
            'quantite' => $quantite, 'quantite_affichee' => $affichee, 'prix_achat_affiche' => 1000,
        ]);

        // Formulaire ouvert avec 10 en stock, puis 2 vendus.
        $stock->decrement('quantite', 2);

        // Seul le prix a été changé : la vente reste comptée.
        $modifier(10, 10, 3500)->assertSessionHas('success');
        $this->assertSame(8, $stock->refresh()->quantite);
        $this->assertEquals(3500, $stock->prixVente);

        // Quantité corrigée à partir d'un chiffre dépassé : refusé, rien n'est enregistré.
        $modifier(10, 12, 4000)->assertSessionHas('error');
        $this->assertSame(8, $stock->refresh()->quantite);
        $this->assertEquals(3500, $stock->prixVente);

        // Quantité corrigée à partir du bon chiffre : acceptée.
        $modifier(8, 12, 4000)->assertSessionHas('success');
        $this->assertSame(12, $stock->refresh()->quantite);

        // Le formulaire envoie bien la quantité affichée à l'ouverture.
        $this->get(route('stocks.index'))->assertOk()->assertSee('name="quantite_affichee"', false);
    }

    public function test_modifier_un_article_garde_le_prix_d_achat_d_une_livraison_arrivee_entre_temps(): void
    {
        $stock = Stock::create([
            'shopId' => $this->shop->id, 'nom' => 'Batterie', 'categorie' => 'piece_detachee',
            'quantite' => 10, 'prixAchat' => 1000, 'prixVente' => 3000,
        ]);
        $this->loginAs($this->patron, $this->shop);
        $modifier = fn(float $affiche, float $prixAchat, int $prixVente) => $this->put(route('stocks.update', $stock->id), [
            'nom' => 'Batterie', 'quantite' => 10, 'quantite_affichee' => 10,
            'prixAchat' => $prixAchat, 'prix_achat_affiche' => $affiche, 'prixVente' => $prixVente,
            'prix_revendeur' => '', 'prix_demi_gros' => '', 'prixGros' => '',
        ]);

        // Formulaire ouvert à 1 000 F, puis une livraison de 10 pièces à 2 000 F.
        app(\App\Services\StockService::class)->reapprovisionner($stock, 10, 2000, $this->shop->id, null, null);

        // Seul le prix de vente a été changé : le nouveau prix moyen reste, et le bénéfice en tient compte.
        $modifier(1000, 1000, 3500)->assertSessionHas('success');
        $stock->refresh();
        $this->assertEquals([20, 1500, 3500, 2000], [$stock->quantite, $stock->prixAchat, $stock->prixVente, $stock->beneficeNetAttendu]);

        // Prix d'achat corrigé à partir d'un chiffre dépassé : refusé, rien n'est enregistré.
        $modifier(1000, 1200, 4000)->assertSessionHas('error', fn($message) => str_contains($message, "prix d'achat") && str_contains($message, '1 500 F'));
        $stock->refresh();
        $this->assertEquals([1500, 3500], [$stock->prixAchat, $stock->prixVente]);

        // Corrigé à partir du bon chiffre : accepté.
        $modifier(1500, 1200, 4000)->assertSessionHas('success');
        $stock->refresh();
        $this->assertEquals([1200, 2800], [$stock->prixAchat, $stock->beneficeNetAttendu]);

        // Le formulaire envoie bien le prix d'achat affiché à l'ouverture.
        $this->get(route('stocks.index'))->assertOk()->assertSee('name="prix_achat_affiche"', false);
    }
}
