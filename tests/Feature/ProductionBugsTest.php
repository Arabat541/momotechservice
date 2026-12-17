<?php

namespace Tests\Feature;

use App\Models\CashSession;
use App\Models\Client;
use App\Models\CreditTransaction;
use App\Models\PendingSale;
use App\Models\Repair;
use App\Models\RepairPayment;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\Stock;
use App\Models\StockTransfer;
use App\Models\User;
use App\Services\CashSessionService;
use App\Services\CreditService;
use App\Services\SaleService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Régressions des erreurs 500 relevées dans les logs de production. */
class ProductionBugsTest extends TestCase
{
    private User $patron;
    private User $caissiere;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->patron = User::create([
            'id' => Str::random(25), 'email' => 'patron@prodbugs.test',
            'password' => Hash::make('password'), 'nom' => 'Patron', 'prenom' => 'P', 'role' => 'patron',
        ]);
        $this->caissiere = User::create([
            'id' => Str::random(25), 'email' => 'caissiere@prodbugs.test',
            'password' => Hash::make('password'), 'nom' => 'Caissiere', 'prenom' => 'C', 'role' => 'caissiere',
        ]);
        $this->shop = Shop::create([
            'id' => Str::random(25), 'nom' => 'Boutique Test', 'createdBy' => $this->patron->id,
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

    private function creerStock(array $attributs = []): Stock
    {
        return Stock::create($attributs + [
            'shopId' => $this->shop->id, 'nom' => 'Écran', 'categorie' => 'piece_detachee',
            'quantite' => 10, 'prixAchat' => 5000, 'prixVente' => 7000,
        ]);
    }

    private function creerRevendeur(float $solde = 0): Client
    {
        return Client::create([
            'shopId' => $this->shop->id, 'nom' => 'Revendeur', 'telephone' => '0700000099',
            'type' => 'revendeur', 'credit_limite' => 100000, 'solde_credit' => $solde,
        ]);
    }

    private function ouvrirCaisse(float $ouverture = 0, int $ilYaJours = 0): CashSession
    {
        return CashSession::create([
            'shopId' => $this->shop->id, 'userId' => $this->caissiere->id,
            'date' => now()->subDays($ilYaJours)->toDateString(), 'montant_ouverture' => $ouverture, 'statut' => 'ouverte',
        ]);
    }

    private function creerVenteEnAttente(Client $client, string $statut = 'en_attente'): PendingSale
    {
        return PendingSale::create([
            'shopId' => $this->shop->id, 'client_id' => $client->id, 'created_by' => $this->caissiere->id,
            'mode_paiement' => 'credit', 'statut' => $statut,
        ]);
    }

    // ── 1. Rapport de stock ─────────────────────────────────────────────────

    public function test_rapport_stock_affiche_l_etat_de_chaque_article(): void
    {
        $this->creerStock(['nom' => 'Article normal', 'quantite' => 10, 'seuil_alerte' => 5, 'seuil_epuise' => 2]);
        $this->creerStock(['nom' => 'Article faible', 'quantite' => 4, 'seuil_alerte' => 5, 'seuil_epuise' => 2]);
        $this->creerStock(['nom' => 'Article sous seuil épuisé', 'quantite' => 1, 'seuil_alerte' => 5, 'seuil_epuise' => 2]);
        $this->creerStock(['nom' => 'Article à zéro sans seuil', 'quantite' => 0]);
        $this->loginAs($this->patron);

        $response = $this->get(route('reports.stock'));

        $response->assertOk();
        // Ordre alphabétique du tableau : chaque nom est suivi de son état.
        $response->assertSeeInOrder([
            'Inventaire complet',
            'Article à zéro sans seuil', 'Épuisé</span>',
            'Article faible', 'Faible</span>',
            'Article normal', 'OK</span>',
            'Article sous seuil épuisé', 'Épuisé</span>',
        ], false);
        $this->assertSame(2, substr_count($response->getContent(), 'Épuisé</span>'));
    }

    // ── 2. Annulation d'une vente à crédit ──────────────────────────────────

    private function vendreACreditPuisAnnuler(Client $client, Stock $stock, float $acompte): void
    {
        $this->ouvrirCaisse();
        $this->loginAs($this->caissiere);
        $this->post(route('article.vendre'), [
            'article_id' => $stock->id, 'quantite' => 2, 'client_id' => $client->id,
            'mode_paiement' => 'credit', 'montant_paye' => $acompte,
        ])->assertSessionHas('success');
        $vente = Sale::where('stockId', $stock->id)->firstOrFail();

        $this->delete(route('article.annuler', $vente->id))
            ->assertRedirect()->assertSessionHas('success');

        $this->assertNull(Sale::find($vente->id));
        $this->assertSame(10, $stock->fresh()->quantite);
    }

    public function test_annuler_une_vente_a_credit_retablit_le_solde_et_trace_l_avoir(): void
    {
        $client = $this->creerRevendeur(solde: 5000);

        $this->vendreACreditPuisAnnuler($client, $this->creerStock(), acompte: 0);

        $this->assertEquals(5000, $client->fresh()->solde_credit);
        $avoir = CreditTransaction::where('client_id', $client->id)->where('type', 'avoir')->sole();
        $this->assertEquals(14000, $avoir->montant);
        $this->assertEquals(5000, $avoir->solde_apres);
        $this->assertSame($this->caissiere->id, $avoir->created_by);
    }

    /** Dettes moins remboursements et avoirs : doit suivre la variation du solde. */
    private function totalReleve(Client $client): float
    {
        return CreditTransaction::where('client_id', $client->id)->get()
            ->sum(fn ($tx) => $tx->type === 'dette' ? $tx->montant : -$tx->montant);
    }

    public function test_annuler_une_vente_a_credit_rend_l_acompte_en_especes(): void
    {
        $client = $this->creerRevendeur(solde: 20000);

        $this->vendreACreditPuisAnnuler($client, $this->creerStock(), acompte: 4000);

        // L'acompte est rendu en espèces : il ne réduit pas les autres dettes.
        $this->assertStringContainsString('4 000 F', session('success'));
        $this->assertEquals(20000, $client->fresh()->solde_credit);
        $avoir = CreditTransaction::where('client_id', $client->id)->where('type', 'avoir')->sole();
        $this->assertEquals(10000, $avoir->montant);
        $this->assertStringContainsString('4 000 F', $avoir->notes);
        $this->assertEquals(0, $this->totalReleve($client));
    }

    public function test_annuler_une_vente_a_credit_deja_remboursee_rend_la_somme_versee(): void
    {
        $client = $this->creerRevendeur();
        $stock  = $this->creerStock();
        $vente  = app(SaleService::class)->vendre(
            $stock, 2, $this->shop->id, $this->caissiere->id, $client, modePaiement: 'credit', montantPaye: 4000,
        );
        // 10000 dus, dont 7000 déjà remboursés : il reste 3000 à effacer.
        app(CreditService::class)->enregistrerRemboursement($client->fresh(), 7000, $this->caissiere->id);
        $this->ouvrirCaisse();
        $this->loginAs($this->caissiere);

        $this->delete(route('article.annuler', $vente->id))->assertSessionHas('success');

        $this->assertStringContainsString('11 000 F', session('success')); // 4000 + 7000
        $this->assertEquals(0, $client->fresh()->solde_credit);
        $this->assertEquals(3000, CreditTransaction::where('client_id', $client->id)->where('type', 'avoir')->sole()->montant);
        $this->assertEquals(0, $this->totalReleve($client));
    }

    public function test_un_avoir_n_est_pas_affiche_comme_un_remboursement(): void
    {
        $client = $this->creerRevendeur(solde: 5000);
        app(CreditService::class)->enregistrerAvoir($client, 5000, $this->caissiere->id);
        $this->loginAs($this->patron);

        foreach ([route('credit.index'), route('clients.show', $client->id)] as $url) {
            $this->get($url)->assertOk()->assertSeeText('Avoir')->assertDontSeeText('Remboursement');
        }
    }

    // ── 2 bis. Acomptes et caisse ───────────────────────────────────────────

    private function vendreAvecAcompte(CashSession $caisse, float $acompte = 4000): Sale
    {
        return app(SaleService::class)->vendre(
            $this->creerStock(), 2, $this->shop->id, $this->caissiere->id, $this->creerRevendeur(),
            $caisse->id, 'credit', $acompte,
        );
    }

    private function fermerCaisse(CashSession $caisse, float $compte): CashSession
    {
        return app(CashSessionService::class)->fermer($caisse, $compte);
    }

    public function test_la_caisse_compte_l_acompte_d_une_vente_a_credit(): void
    {
        $caisse = $this->ouvrirCaisse(1000);
        $this->vendreAvecAcompte($caisse);

        $this->assertEquals(0, $this->fermerCaisse($caisse, 5000)->ecart);
    }

    public function test_acompte_rendu_dans_une_autre_session_sort_de_la_caisse_du_jour(): void
    {
        $hier  = $this->ouvrirCaisse(1000, ilYaJours: 1);
        $vente = $this->vendreAvecAcompte($hier);
        $this->fermerCaisse($hier, 5000);
        $caisse = $this->ouvrirCaisse(10000);
        $this->loginAs($this->caissiere);

        $this->delete(route('article.annuler', $vente->id))->assertSessionHas('success');

        $rendu = $caisse->refunds()->sole();
        $this->assertEquals(4000, $rendu->montant);
        $this->assertSame($this->caissiere->id, $rendu->created_by);
        $this->assertStringContainsString($vente->numeroVente, $rendu->motif);
        $this->assertEquals(0, $this->fermerCaisse($caisse, 6000)->ecart);
        $this->assertEquals(5000, $hier->fresh()->montant_fermeture_attendu);

        $this->get(route('caisse.show', $caisse->id))->assertOk()->assertSee($vente->numeroVente);
        $this->get(route('caisse.z-report', $caisse->id))->assertOk()
            ->assertSeeInOrder(['Argent rendu', '4 000 F', 'Montant attendu en caisse', '6 000 F']);
        $this->get(route('caisse.z-report', $hier->id))->assertOk();
        $this->get(route('caisse.z-report.pdf', $caisse->id))->assertOk();
        $this->get(route('caisse.detail.pdf', $caisse->id))->assertOk();
    }

    public function test_acompte_rendu_dans_la_meme_session_ne_change_pas_la_caisse(): void
    {
        $caisse = $this->ouvrirCaisse(1000);
        $vente  = $this->vendreAvecAcompte($caisse);
        $this->loginAs($this->caissiere);

        $this->delete(route('article.annuler', $vente->id))->assertSessionHas('success');

        $this->assertSame(0, $caisse->refunds()->count());
        $this->assertEquals(0, $this->fermerCaisse($caisse, 1000)->ecart);
    }

    public function test_rendre_un_acompte_exige_une_caisse_ouverte(): void
    {
        $hier  = $this->ouvrirCaisse(1000, ilYaJours: 1);
        $vente = $this->vendreAvecAcompte($hier);
        $this->fermerCaisse($hier, 5000);
        $this->loginAs($this->caissiere);

        $this->delete(route('article.annuler', $vente->id))->assertRedirect()->assertSessionHas('error');

        $this->assertNotNull($vente->fresh());
        $this->assertSame(8, Stock::find($vente->stockId)->quantite);
        $this->assertEquals(10000, Client::find($vente->client_id)->solde_credit);
    }

    public function test_la_caisse_compte_le_remboursement_de_dette_d_un_revendeur(): void
    {
        $client = $this->creerRevendeur(solde: 20000);
        $caisse = $this->ouvrirCaisse(1000);
        $this->loginAs($this->caissiere);

        $this->post(route('clients.remboursement', $client->id), [
            'lignes' => [['moyen' => 'especes', 'montant' => 3000], ['moyen' => 'wave', 'montant' => 2000]],
        ])->assertSessionHas('success');

        $this->assertEquals(0, $this->fermerCaisse($caisse, 6000)->ecart);
        $this->get(route('caisse.z-report', $caisse->id))->assertOk()
            ->assertSeeInOrder(['Remboursements de dettes', '5 000 F', 'Total encaissé', '5 000 F', '6 000 F']);
        $this->get(route('caisse.z-report.pdf', $caisse->id))->assertOk();
    }

    public function test_rembourser_une_dette_caisse_fermee_est_refuse(): void
    {
        $client = $this->creerRevendeur(solde: 20000);
        $this->fermerCaisse($this->ouvrirCaisse(1000, ilYaJours: 1), 1000);
        $this->loginAs($this->caissiere);
        $rembourser = fn() => $this->post(route('clients.remboursement', $client->id), [
            'lignes' => [['moyen' => 'especes', 'montant' => 5000]],
        ]);

        $rembourser()->assertSessionHas('error');
        $this->assertStringContainsString('caisse', session('error'));
        $this->assertEquals(20000, $client->fresh()->solde_credit);
        $this->assertDatabaseMissing('credit_transactions', ['client_id' => $client->id]);

        $caisse = $this->ouvrirCaisse(1000);
        $rembourser()->assertSessionHas('success');
        $this->assertEquals(15000, $client->fresh()->solde_credit);
        $this->assertEquals(0, $this->fermerCaisse($caisse, 6000)->ecart);
    }

    public function test_dette_remboursee_puis_rendue_dans_la_meme_session_equilibre_la_caisse(): void
    {
        $caisse = $this->ouvrirCaisse(1000);
        $vente  = $this->vendreAvecAcompte($caisse);
        $this->loginAs($this->caissiere);
        $this->post(route('clients.remboursement', $vente->client_id), [
            'lignes' => [['moyen' => 'especes', 'montant' => 10000]],
        ])->assertSessionHas('success');

        $this->delete(route('article.annuler', $vente->id))->assertSessionHas('success');

        $this->assertEquals(0, $this->fermerCaisse($caisse, 1000)->ecart);
    }

    public function test_vente_au_comptant_annulee_un_autre_jour_sort_de_la_caisse_du_jour(): void
    {
        $hier  = $this->ouvrirCaisse(1000, ilYaJours: 1);
        $vente = app(SaleService::class)->vendre($this->creerStock(), 1, $this->shop->id, $this->caissiere->id, cashSessionId: $hier->id);
        $this->fermerCaisse($hier, 8000);
        $this->loginAs($this->caissiere);

        // Caisse fermée : rien ne change.
        $this->delete(route('article.annuler', $vente->id))->assertSessionHas('error');
        $this->assertNotNull($vente->fresh());

        $caisse = $this->ouvrirCaisse(10000);
        $this->delete(route('article.annuler', $vente->id))->assertSessionHas('success');

        $this->assertStringContainsString('À rendre au client : 7 000 F', session('success'));
        $this->assertEquals(0, $this->fermerCaisse($caisse, 3000)->ecart);
    }

    public function test_cheques_et_virements_des_reparations_restent_hors_caisse(): void
    {
        $caisse = $this->ouvrirCaisse(1000);
        $repair = Repair::create([
            'shopId' => $this->shop->id, 'numeroReparation' => 'REP-TEST-1', 'type_reparation' => 'place',
            'client_nom' => 'Client', 'client_telephone' => '0700000098', 'appareil_marque_modele' => 'Samsung A50',
            'pannes_services' => [], 'pieces_rechange_utilisees' => [], 'total_reparation' => 12500,
            'montant_paye' => 12500, 'reste_a_payer' => 0, 'statut_reparation' => 'En cours',
            'date_creation' => now(), 'userId' => $this->caissiere->id, 'etat_paiement' => 'Soldé',
        ]);
        // Un moyen non renseigné reste compté dans la caisse.
        foreach ([['especes', 3000], [null, 500], ['cheque', 7000], ['virement', 2000]] as [$moyen, $montant]) {
            RepairPayment::create([
                'repair_id' => $repair->id, 'montant' => $montant, 'moyen' => $moyen,
                'created_by' => $this->caissiere->id, 'cash_session_id' => $caisse->id,
            ]);
        }

        $this->assertEquals(0, $this->fermerCaisse($caisse, 4500)->ecart);
        $this->loginAs($this->caissiere);
        $this->get(route('caisse.z-report', $caisse->id))->assertOk()
            ->assertSeeInOrder(['Total encaissé', '12 500 F', 'Chèques et virements', '9 000 F', 'Montant attendu en caisse', '4 500 F']);
        $this->get(route('caisse.z-report.pdf', $caisse->id))->assertOk();
    }

    public function test_cheque_et_virement_refuses_pour_une_dette_ou_une_vente_en_attente(): void
    {
        $client = $this->creerRevendeur(solde: 5000);
        $stock  = $this->creerStock();
        $vente  = $this->creerVenteEnAttente($client);
        $vente->lines()->create(['stock_id' => $stock->id, 'stock_nom' => $stock->nom, 'quantite' => 1, 'prix_unitaire' => 7000]);
        $this->ouvrirCaisse();
        $this->loginAs($this->caissiere);

        foreach (['cheque', 'virement'] as $moyen) {
            $this->post(route('clients.remboursement', $client->id), [
                'lignes' => [['moyen' => $moyen, 'montant' => 1000]],
            ])->assertSessionHasErrors('lignes.0.moyen');
            $this->post(route('pending-sales.valider', $vente->id), [
                'lignes_moyens' => [['moyen' => $moyen, 'montant' => 7000]],
            ])->assertSessionHasErrors('lignes_moyens.0.moyen');
        }

        $this->assertEquals(5000, $client->fresh()->solde_credit);
        $this->assertSame('en_attente', $vente->fresh()->statut);
    }

    // ── 3. Suppression d'un article transféré ───────────────────────────────

    public function test_supprimer_un_article_transfere_est_refuse_et_garde_l_historique(): void
    {
        $stock       = $this->creerStock(['nom' => 'Écran transféré']);
        $destination = Shop::create(['nom' => 'Boutique Dest', 'createdBy' => $this->patron->id]);
        $transfert   = StockTransfer::create([
            'id' => Str::random(25), 'numero' => 'TRF-TEST-0001', 'shop_from_id' => $this->shop->id,
            'shop_to_id' => $destination->id, 'created_by' => $this->patron->id, 'statut' => 'completee',
        ]);
        $transfert->lines()->create(['stock_id' => $stock->id, 'quantite' => 3]);
        $this->loginAs($this->patron);

        $response = $this->delete(route('stocks.destroy', $stock->id));

        $response->assertRedirect();
        $this->assertStringContainsString('Écran transféré', session('error'));
        $this->assertStringContainsString('transfert', session('error'));
        $this->assertNotNull($stock->fresh());
        $this->assertSame(1, $transfert->lines()->count());
    }

    public function test_supprimer_un_article_jamais_transfere_reste_possible(): void
    {
        $stock = $this->creerStock();
        $this->loginAs($this->patron);

        $this->delete(route('stocks.destroy', $stock->id))->assertSessionHas('success');

        $this->assertNull($stock->fresh());
    }

    // ── 4. Ventes en attente ────────────────────────────────────────────────

    public function test_annuler_une_deuxieme_vente_en_attente_du_meme_client(): void
    {
        $client = $this->creerRevendeur();
        $this->creerVenteEnAttente($client, 'annulee');
        $vente = $this->creerVenteEnAttente($client);
        $this->loginAs($this->caissiere);

        $this->post(route('pending-sales.annuler', $vente->id))
            ->assertRedirect()->assertSessionHas('success');

        $this->assertSame('annulee', $vente->fresh()->statut);
    }

    public function test_valider_une_deuxieme_vente_en_attente_du_meme_client(): void
    {
        $client = $this->creerRevendeur();
        $stock  = $this->creerStock();
        $this->creerVenteEnAttente($client, 'validee');
        $vente = $this->creerVenteEnAttente($client);
        $vente->lines()->create([
            'stock_id' => $stock->id, 'stock_nom' => $stock->nom, 'quantite' => 2, 'prix_unitaire' => 7000,
        ]);
        $this->ouvrirCaisse();
        $this->loginAs($this->caissiere);

        $this->post(route('pending-sales.valider', $vente->id))
            ->assertRedirect()->assertSessionHas('success');

        $this->assertSame('validee', $vente->fresh()->statut);
        $this->assertSame(8, $stock->fresh()->quantite);
    }

    public function test_une_seule_vente_en_attente_ouverte_par_client(): void
    {
        $client = $this->creerRevendeur();
        $this->creerVenteEnAttente($client);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->creerVenteEnAttente($client);
    }

    // ── 5. Double-clic : chaque requête a lu l'ancien état ──────────────────

    public function test_un_double_clic_n_annule_la_vente_qu_une_fois(): void
    {
        $hier  = $this->ouvrirCaisse(ilYaJours: 1);
        $stock = $this->creerStock();
        $vente = app(SaleService::class)->vendre($stock, 2, $this->shop->id, $this->caissiere->id, cashSessionId: $hier->id);
        $this->fermerCaisse($hier, 14000);
        $caisse = $this->ouvrirCaisse(20000);
        $copie  = Sale::findOrFail($vente->id);

        app(SaleService::class)->annuler($vente, $this->caissiere->id, $caisse);
        try {
            app(SaleService::class)->annuler($copie, $this->caissiere->id, $caisse);
            $this->fail('La deuxième annulation doit être refusée.');
        } catch (\DomainException $e) {
            $this->assertSame('Cette vente est déjà annulée.', $e->getMessage());
        }

        $this->assertSame(10, $stock->fresh()->quantite);
        $this->assertEquals(14000, $caisse->refunds()->sum('montant'));
    }

    public function test_un_double_clic_ne_valide_la_vente_en_attente_qu_une_fois(): void
    {
        $stock = $this->creerStock();
        $vente = $this->creerVenteEnAttente($this->creerRevendeur());
        $vente->lines()->create(['stock_id' => $stock->id, 'stock_nom' => $stock->nom, 'quantite' => 2, 'prix_unitaire' => 7000]);
        $this->ouvrirCaisse();
        $this->loginAs($this->caissiere);
        // L'autre clic aboutit juste après la première lecture de celui-ci.
        $premiere = true;
        PendingSale::retrieved(function (PendingSale $lue) use (&$premiere) {
            if ($premiere) {
                $premiere = false;
                DB::table('pending_sales')->where('id', $lue->id)->update(['statut' => 'validee']);
            }
        });

        $this->post(route('pending-sales.valider', $vente->id))
            ->assertRedirect()->assertSessionHas('error', 'Cette vente en attente est déjà traitée.');

        $this->assertSame(10, $stock->fresh()->quantite);
        $this->assertSame(0, Sale::where('stockId', $stock->id)->count());
    }

    public function test_valider_une_vente_en_attente_sans_stock_affiche_la_raison(): void
    {
        $stock = $this->creerStock(['quantite' => 1]);
        $vente = $this->creerVenteEnAttente($this->creerRevendeur());
        $vente->lines()->create(['stock_id' => $stock->id, 'stock_nom' => $stock->nom, 'quantite' => 2, 'prix_unitaire' => 7000]);
        $this->ouvrirCaisse();
        $this->loginAs($this->caissiere);

        $this->post(route('pending-sales.valider', $vente->id))
            ->assertRedirect()->assertSessionHas('error', 'Stock insuffisant. Disponible : 1');

        $this->assertSame('en_attente', $vente->fresh()->statut);
    }

    // ── Accès entre boutiques ───────────────────────────────────────────────

    public function test_le_releve_pdf_d_un_client_est_reserve_a_sa_boutique(): void
    {
        // Le filtre par boutique est coupé en console, donc pendant les tests : on l'active ici.
        (function () { $this->isRunningInConsole = false; })->call($this->app);
        $autre    = Shop::create(['nom' => 'Autre boutique', 'createdBy' => $this->patron->id]);
        $ici      = $this->creerRevendeur(solde: 5000);
        $ailleurs = Client::create([
            'shopId' => $autre->id, 'nom' => 'Revendeur voisin', 'telephone' => '0700000077',
            'type' => 'revendeur', 'credit_limite' => 100000, 'solde_credit' => 8000,
        ]);

        $this->loginAs($this->caissiere);
        $this->get(route('credits.releve-pdf', $ici->id))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get(route('credits.releve-pdf', $ailleurs->id))->assertNotFound();

        // Le patron en « toutes boutiques » garde l'accès à tous les relevés.
        $this->loginAs($this->patron);
        $this->withSession(['current_shop_id' => null]);
        $this->get(route('credits.releve-pdf', $ailleurs->id))->assertOk();
    }

    // ── Page des ventes ─────────────────────────────────────────────────────

    public function test_la_page_des_ventes_ne_charge_pas_les_reparations(): void
    {
        $stock = $this->creerStock();
        Sale::create([
            'shopId' => $this->shop->id, 'stockId' => $stock->id, 'nom' => 'Écran', 'client' => 'Awa', 'quantite' => 1,
            'prixVente' => 7000, 'total' => 7000, 'montant_paye' => 7000, 'statut' => 'soldee', 'date' => now(),
        ]);
        $this->loginAs($this->caissiere);
        $requetes = [];
        DB::listen(function ($q) use (&$requetes) { $requetes[] = $q->sql; });

        $this->get(route('article'))->assertOk()->assertSee('Écran')->assertSee('Awa');

        $this->assertNotEmpty(preg_grep('/from `sale`/i', $requetes));
        $this->assertSame([], array_values(preg_grep('/from `repairs`/', $requetes)));
    }

    /** Enregistre des ventes à une date donnée, sans passer par le formulaire. */
    private function creerVentes(string $article, string $date, int $nombre = 1): void
    {
        $stock  = $this->creerStock();
        $lignes = array_map(fn() => [
            'id' => uniqid('v', true), 'shopId' => $this->shop->id, 'stockId' => $stock->id, 'nom' => $article, 'client' => 'Awa',
            'quantite' => 1, 'prixVente' => 1000, 'total' => 1000, 'montant_paye' => 1000, 'statut' => 'soldee', 'date' => $date,
        ], range(1, $nombre));
        Sale::insert($lignes);
    }

    private function exporterVentes(array $dates = [])
    {
        // Un PDF est illisible pour un test : on renvoie la page qui sert à le fabriquer.
        $this->app->bind('dompdf.wrapper', fn() => new class {
            private string $html = '';
            public function loadView($vue, $donnees = []) { $this->html = view($vue, $donnees)->render(); return $this; }
            public function setPaper(...$x) { return $this; }
            public function download(...$x) { return response($this->html); }
        });
        $this->loginAs($this->caissiere);

        return $this->get(route('article.export.pdf', $dates));
    }

    public function test_l_export_des_ventes_respecte_les_dates_choisies(): void
    {
        $this->creerVentes('Veille', '2026-03-09 23:59:59');
        $this->creerVentes('Premier jour', '2026-03-10 00:00:00');
        $this->creerVentes('Dernier jour', '2026-03-12 23:59:59');
        $this->creerVentes('Lendemain', '2026-03-13 00:00:00');

        $this->exporterVentes(['debut' => '2026-03-10', 'fin' => '2026-03-12'])->assertOk()
            ->assertSee('10/03/2026 → 12/03/2026')->assertSee('Premier jour')->assertSee('Dernier jour')
            ->assertDontSee('Veille')->assertDontSee('Lendemain')
            ->assertSee('2 vente(s)')->assertSee('2 000');
    }

    public function test_l_export_des_ventes_prend_le_mois_en_cours_par_defaut(): void
    {
        $this->travelTo('2026-05-20 12:00:00');
        $this->creerVentes('Mois passé', '2026-04-30 18:00:00');
        $this->creerVentes('Ce mois', '2026-05-01 08:00:00', 60); // plusieurs pages

        $this->exporterVentes()->assertOk()->assertSee('01/05/2026 → 20/05/2026')
            ->assertSee('60 vente(s)')->assertSee('60 000')->assertDontSee('Mois passé');
    }

    public function test_l_export_des_ventes_refuse_des_dates_impossibles_ou_trop_de_ventes(): void
    {
        $this->exporterVentes(['debut' => '2026-03-12', 'fin' => '2026-03-10'])
            ->assertRedirect(route('article'))->assertSessionHas('error');
        $this->exporterVentes(['debut' => 'hier'])->assertRedirect()->assertSessionHas('error');

        $this->creerVentes('Écran', '2026-03-10 10:00:00', 1001);
        $this->exporterVentes(['debut' => '2026-03-01', 'fin' => '2026-03-31'])
            ->assertRedirect(route('article'))->assertSessionHas('error', fn($m) => str_contains($m, '1 001'));
    }

    public function test_la_page_des_ventes_propose_le_choix_des_dates(): void
    {
        $this->travelTo('2026-05-20 12:00:00');
        $this->loginAs($this->caissiere);

        $html = $this->get(route('article'))->assertOk()->getContent();
        $formulaire = substr($html, strpos($html, 'action="' . route('article.export.pdf') . '"'));
        $formulaire = substr($formulaire, 0, strpos($formulaire, '</form>'));

        $this->assertMatchesRegularExpression('/type="date" name="debut" value="2026-05-01"/', $formulaire);
        $this->assertMatchesRegularExpression('/type="date" name="fin" value="2026-05-20"/', $formulaire);
    }
}
