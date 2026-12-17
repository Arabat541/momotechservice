<?php

namespace Tests\Feature;

use App\Models\CashSession;
use App\Models\Client;
use App\Models\CreditTransaction;
use App\Models\PendingSale;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\Stock;
use App\Models\StockTransfer;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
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

    private function ouvrirCaisse(): void
    {
        CashSession::create([
            'shopId' => $this->shop->id, 'userId' => $this->caissiere->id,
            'date' => now()->toDateString(), 'montant_ouverture' => 0, 'statut' => 'ouverte',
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
        $avoir = CreditTransaction::where('client_id', $client->id)->sole();
        $this->assertSame('avoir', $avoir->type);
        $this->assertEquals(14000, $avoir->montant);
        $this->assertEquals(5000, $avoir->solde_apres);
        $this->assertSame($this->caissiere->id, $avoir->created_by);
    }

    public function test_annuler_une_vente_a_credit_impute_l_acompte_sur_les_autres_dettes(): void
    {
        $client = $this->creerRevendeur(solde: 20000);

        $this->vendreACreditPuisAnnuler($client, $this->creerStock(), acompte: 4000);

        // 20000 + 10000 (reste dû) − 10000 (avoir dette) − 4000 (avoir acompte)
        $this->assertEquals(16000, $client->fresh()->solde_credit);
        $this->assertEqualsCanonicalizing(
            [10000.0, 4000.0],
            CreditTransaction::where('client_id', $client->id)->where('type', 'avoir')->pluck('montant')->all()
        );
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
}
