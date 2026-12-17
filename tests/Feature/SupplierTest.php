<?php

namespace Tests\Feature;

use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceLine;
use App\Models\Reapprovisionnement;
use App\Models\Shop;
use App\Models\Stock;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupplierTest extends TestCase
{

    private User $patron;
    private User $caissiere;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->patron = User::create([
            'id' => Str::random(25), 'email' => 'patron@supplier.test',
            'password' => Hash::make('password123'), 'nom' => 'Patron', 'prenom' => 'Test', 'role' => 'patron',
        ]);
        $this->caissiere = User::create([
            'id' => Str::random(25), 'email' => 'caissiere@supplier.test',
            'password' => Hash::make('password123'), 'nom' => 'Caissiere', 'prenom' => 'Test', 'role' => 'caissiere',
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

    // ── Fournisseurs ─────────────────────────────────────────────────────────

    public function test_patron_peut_creer_fournisseur(): void
    {
        $this->loginAs($this->patron);

        $response = $this->post('/dashboard/fournisseurs', [
            'nom'                   => 'TechParts SARL',
            'contact_nom'           => 'Amadou Diallo',
            'telephone'             => '0700000099',
            'email'                 => 'contact@techparts.com',
            'delai_livraison_jours' => 7,
            'conditions_paiement'   => 'Net 30 jours',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('suppliers', [
            'nom'    => 'TechParts SARL',
            'shopId' => $this->shop->id,
        ]);
    }

    public function test_caissiere_ne_peut_pas_creer_fournisseur(): void
    {
        $this->loginAs($this->caissiere);

        $response = $this->post('/dashboard/fournisseurs', [
            'nom' => 'Fournisseur Interdit',
        ]);

        $response->assertStatus(403);
        $this->assertDatabaseMissing('suppliers', ['nom' => 'Fournisseur Interdit']);
    }

    public function test_suppression_fournisseur_avec_reappros_bloquee(): void
    {
        $this->loginAs($this->patron);

        $supplier = Supplier::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id, 'nom' => 'Fournisseur Lié',
        ]);

        $stock = Stock::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id, 'nom' => 'Article',
            'categorie' => 'accessoire', 'quantite' => 10, 'prixAchat' => 1000, 'prixVente' => 1500,
        ]);

        Reapprovisionnement::create([
            'id' => Str::random(25), 'stockId' => $stock->id, 'shopId' => $this->shop->id,
            'quantite' => 10, 'prixAchatUnitaire' => 1000, 'ancienPrixAchat' => 900,
            'nouveauPrixAchat' => 1000, 'ancienneQuantite' => 0, 'nouvelleQuantite' => 10,
            'supplier_id' => $supplier->id,
        ]);

        $response = $this->delete("/dashboard/fournisseurs/{$supplier->id}");

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id]);
    }

    public function test_le_bouton_supprime_un_fournisseur_jamais_utilise(): void
    {
        $supplier = Supplier::create(['shopId' => $this->shop->id, 'nom' => "L'Atelier"]);
        $autre    = Supplier::create(['shopId' => $this->shop->id, 'nom' => 'Autre']);
        $this->loginAs($this->patron);

        // On envoie le formulaire tel qu'il est écrit dans la fiche, avec sa confirmation.
        $html = $this->get(route('suppliers.show', $supplier->id))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<form method="POST" action="([^"]+)"[^>]*onsubmit="return confirm\([^"]+"[^>]*>\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="_method" value="DELETE">#', $html, $form));

        $this->post($form[1], ['_method' => 'DELETE'])->assertRedirect(route('suppliers.index'))->assertSessionHas('success');
        $this->assertNull(Supplier::find($supplier->id));
        $this->assertNotNull(Supplier::find($autre->id));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['facture(s)'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['bon(s) de commande'])]
    public function test_un_fournisseur_avec_un_historique_n_est_pas_supprime(string $historique): void
    {
        $supplier = Supplier::create(['shopId' => $this->shop->id, 'nom' => 'Fournisseur Lié']);
        $commun   = ['numero' => 'T-1', 'shopId' => $this->shop->id, 'supplier_id' => $supplier->id, 'montant_total' => 5000, 'created_by' => $this->patron->id];
        $historique === 'facture(s)'
            ? PurchaseInvoice::create($commun + ['montant_paye' => 5000, 'reste_a_payer' => 0, 'statut' => 'soldee', 'date_facture' => '2026-12-01'])
            : \App\Models\PurchaseOrder::create($commun + ['statut' => 'annule', 'date_commande' => '2026-12-01']);
        $this->loginAs($this->patron);

        $this->from(route('suppliers.show', $supplier->id))->followingRedirects()->delete(route('suppliers.destroy', $supplier->id))
            ->assertOk()->assertSee('Impossible de supprimer')->assertSee("1 $historique")->assertSee('Fournisseur actif');

        $this->assertNotNull(Supplier::find($supplier->id));
    }

    public function test_la_caissiere_ne_peut_pas_supprimer_un_fournisseur(): void
    {
        $supplier = Supplier::create(['shopId' => $this->shop->id, 'nom' => 'Fournisseur']);
        $this->loginAs($this->caissiere);

        $this->delete(route('suppliers.destroy', $supplier->id))->assertForbidden();

        $this->assertNotNull(Supplier::find($supplier->id));
    }

    // ── Factures fournisseurs ────────────────────────────────────────────────

    public function test_creation_facture_fournisseur(): void
    {
        $this->loginAs($this->patron);

        $supplier = Supplier::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id, 'nom' => 'Fournisseur A',
        ]);

        $stock = Stock::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id, 'nom' => 'Écran iPhone',
            'categorie' => 'piece_detachee', 'quantite' => 5, 'prixAchat' => 4000, 'prixVente' => 7000,
        ]);

        $response = $this->post('/dashboard/factures-fournisseurs', [
            'supplier_id'  => $supplier->id,
            'date_facture' => now()->toDateString(),
            'date_echeance'=> now()->addDays(30)->toDateString(),
            'lignes' => [
                [
                    'stock_id'      => $stock->id,
                    'designation'   => 'Écran iPhone 12',
                    'quantite'      => 10,
                    'prix_unitaire' => 4000,
                ],
            ],
        ]);

        $response->assertRedirect();
        $invoice = PurchaseInvoice::withoutGlobalScopes()
            ->where('supplier_id', $supplier->id)->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(40000, $invoice->montant_total);
        $this->assertEquals('en_attente', $invoice->statut);
        $this->assertDatabaseHas('purchase_invoice_lines', [
            'purchase_invoice_id' => $invoice->id,
            'quantite'            => 10,
            'total'               => 40000,
        ]);
    }

    public function test_paiement_partiel_facture_fournisseur(): void
    {
        $this->loginAs($this->patron);

        $supplier = Supplier::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id, 'nom' => 'Fournisseur B',
        ]);

        $invoice = PurchaseInvoice::create([
            'id' => Str::random(25), 'numero' => 'FA-TEST-0001',
            'shopId' => $this->shop->id, 'supplier_id' => $supplier->id,
            'montant_total' => 50000, 'montant_paye' => 0, 'reste_a_payer' => 50000,
            'statut' => 'en_attente', 'date_facture' => now()->toDateString(),
            'created_by' => $this->patron->id,
        ]);

        $response = $this->post("/dashboard/factures-fournisseurs/{$invoice->id}/paiement", [
            'lignes' => [['moyen' => 'especes', 'montant' => 20000]],
        ]);

        $response->assertRedirect();
        $invoice->refresh();
        $this->assertEquals(20000, $invoice->montant_paye);
        $this->assertEquals(30000, $invoice->reste_a_payer);
        $this->assertEquals('partiellement_payee', $invoice->statut);
    }

    public function test_paiement_total_solde_facture(): void
    {
        $this->loginAs($this->patron);

        $supplier = Supplier::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id, 'nom' => 'Fournisseur C',
        ]);

        $invoice = PurchaseInvoice::create([
            'id' => Str::random(25), 'numero' => 'FA-TEST-0002',
            'shopId' => $this->shop->id, 'supplier_id' => $supplier->id,
            'montant_total' => 10000, 'montant_paye' => 0, 'reste_a_payer' => 10000,
            'statut' => 'en_attente', 'date_facture' => now()->toDateString(),
            'created_by' => $this->patron->id,
        ]);

        $this->post("/dashboard/factures-fournisseurs/{$invoice->id}/paiement", [
            'lignes' => [['moyen' => 'especes', 'montant' => 10000]],
        ]);

        $invoice->refresh();
        $this->assertEquals('soldee', $invoice->statut);
        $this->assertEquals(0, $invoice->reste_a_payer);
    }

    // ── Alertes stock ────────────────────────────────────────────────────────

    public function test_stock_en_alerte_detecte(): void
    {
        $stock = Stock::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Batterie Samsung', 'categorie' => 'piece_detachee',
            'quantite' => 2, 'seuil_alerte' => 5,
            'prixAchat' => 2000, 'prixVente' => 3500,
        ]);

        $this->assertTrue($stock->isEnAlerte());
    }

    public function test_stock_au_dessus_seuil_pas_alerte(): void
    {
        $stock = Stock::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Écran Samsung', 'categorie' => 'piece_detachee',
            'quantite' => 10, 'seuil_alerte' => 5,
            'prixAchat' => 3000, 'prixVente' => 5000,
        ]);

        $this->assertFalse($stock->isEnAlerte());
    }

    public function test_stock_sans_seuil_jamais_alerte(): void
    {
        $stock = Stock::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => 'Chargeur', 'categorie' => 'accessoire',
            'quantite' => 0, 'seuil_alerte' => 0,
            'prixAchat' => 500, 'prixVente' => 1000,
        ]);

        $this->assertFalse($stock->isEnAlerte());
    }

    public function test_le_formulaire_de_facture_est_accepte_par_le_serveur(): void
    {
        $supplier = Supplier::create(['shopId' => $this->shop->id, 'nom' => 'Fournisseur Facture']);
        $stock    = Stock::create([
            'shopId' => $this->shop->id, 'nom' => 'Batterie', 'categorie' => 'piece_detachee',
            'quantite' => 1, 'prixAchat' => 1500, 'prixVente' => 3000,
        ]);
        $this->loginAs($this->patron);
        $html = $this->get(route('purchase-invoices.create'))->assertOk()->getContent();

        // Les lignes partent sous le nom exact écrit dans la page.
        preg_match_all('/:name="\'(\w+)\[\'\+idx\+\'\]\[(\w+)\]\'"/', $html, $champs, PREG_SET_ORDER);
        $this->assertCount(4, $champs);
        $valeurs = [
            ['stock_id' => $stock->id, 'designation' => 'Batterie', 'quantite' => 3, 'prix_unitaire' => 1500],
            ['stock_id' => '', 'designation' => 'Coque offerte', 'quantite' => 2, 'prix_unitaire' => 0],
        ];
        $envoi = ['supplier_id' => $supplier->id, 'date_facture' => '2026-12-01'];
        foreach ($valeurs as $i => $ligne) {
            foreach ($champs as [, $tableau, $champ]) {
                $envoi[$tableau][$i][$champ] = $ligne[$champ];
            }
        }

        $this->post(route('purchase-invoices.store'), $envoi)
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $facture = PurchaseInvoice::where('supplier_id', $supplier->id)->firstOrFail();
        $this->assertEquals(4500, $facture->reste_a_payer);
        $this->assertSame($stock->id, $facture->lines->firstWhere('designation', 'Batterie')?->stock_id);
        $this->assertSame(2, $facture->lines->firstWhere('designation', 'Coque offerte')?->quantite);
    }

    public function test_creer_une_facture_sans_boutique_choisie_previent_avant_la_saisie(): void
    {
        $this->loginAs($this->patron);
        $this->withSession(['current_shop_id' => null]);

        $this->get(route('purchase-invoices.create'))
            ->assertRedirect(route('purchase-invoices.index'))->assertSessionHas('error');
    }

    private function articleAReapprovisionner(): Stock
    {
        return Stock::create([
            'shopId' => $this->shop->id, 'nom' => 'Batterie', 'categorie' => 'piece_detachee',
            'quantite' => 0, 'prixAchat' => 0, 'prixVente' => 3000,
        ]);
    }

    public function test_un_reapprovisionnement_est_relie_au_fournisseur_choisi(): void
    {
        $supplier = Supplier::create(['shopId' => $this->shop->id, 'nom' => "L'Atelier"]);
        Supplier::create(['shopId' => $this->shop->id, 'nom' => 'Ancien Grossiste', 'actif' => false]);
        $stock = $this->articleAReapprovisionner();
        $this->loginAs($this->patron);

        $this->get(route('stocks.index'))->assertOk()->assertSee('name="supplier_id"', false)
            ->assertSee($supplier->id, false)->assertDontSee('Ancien Grossiste');

        $this->post(route('stocks.reappro', $stock->id), ['quantite' => 10, 'prixAchatUnitaire' => 1750, 'supplier_id' => $supplier->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        // Le nom reste écrit dans l'historique de l'article.
        $reappro = Reapprovisionnement::where('stockId', $stock->id)->sole();
        $this->assertSame([$supplier->id, "L'Atelier"], [$reappro->supplier_id, $reappro->fournisseur]);

        // La liste le compte ; la fiche et son PDF montrent l'article, le prix payé et la vraie date.
        $this->assertSame(1, $this->get(route('suppliers.index'))->viewData('suppliers')->firstWhere('id', $supplier->id)->reappros_count);
        $reappro->update(['date' => '2026-10-03 09:00:00']);
        $this->get(route('suppliers.show', $supplier->id))->assertOk()->assertSeeInOrder(['Batterie', '10', '1 750 F', '03/10/2026']);
        $fiche = $supplier->fresh(['reappros.stock', 'purchaseInvoices']);
        $html  = view('exports.fournisseur-fiche-pdf', ['supplier' => $fiche, 'companyInfo' => ['nom' => '', 'adresse' => '', 'telephone' => ''], 'logoBase64' => null])->render();
        $this->assertMatchesRegularExpression('#Batterie</td>\s*<td class="right">10</td>\s*<td class="right">1 750</td>\s*<td>03/10/2026</td>#', $html);
    }

    public function test_un_reapprovisionnement_accepte_encore_un_nom_libre(): void
    {
        $stock = $this->articleAReapprovisionner();
        $this->loginAs($this->patron);

        $this->post(route('stocks.reappro', $stock->id), ['quantite' => 1, 'prixAchatUnitaire' => 500, 'supplier_id' => '', 'fournisseur' => 'Vendeur du marché'])
            ->assertSessionHasNoErrors();

        $reappro = Reapprovisionnement::where('stockId', $stock->id)->sole();
        $this->assertSame([null, 'Vendeur du marché'], [$reappro->supplier_id, $reappro->fournisseur]);
    }

    public function test_un_reapprovisionnement_refuse_le_fournisseur_d_une_autre_boutique(): void
    {
        $ailleurs = Shop::create(['nom' => 'Ailleurs', 'createdBy' => $this->patron->id]);
        $etranger = Supplier::create(['shopId' => $ailleurs->id, 'nom' => 'Étranger']);
        $stock    = $this->articleAReapprovisionner();
        $this->loginAs($this->patron);

        $this->post(route('stocks.reappro', $stock->id), ['quantite' => 5, 'prixAchatUnitaire' => 500, 'supplier_id' => $etranger->id])
            ->assertSessionHasErrors('supplier_id');

        $this->assertSame(0, $stock->fresh()->quantite);
    }

    public function test_un_reapprovisionnement_garde_la_vente_faite_au_meme_moment(): void
    {
        $stock = Stock::create([
            'shopId' => $this->shop->id, 'nom' => 'Batterie', 'categorie' => 'piece_detachee',
            'quantite' => 10, 'prixAchat' => 1000, 'prixVente' => 3000,
        ]);

        // Le réapprovisionnement a lu l'article (10 en stock), puis une vente en retire 2.
        $lu = Stock::findOrFail($stock->id);
        $stock->decrement('quantite', 2);
        app(\App\Services\StockService::class)->reapprovisionner($lu, 8, 2000, $this->shop->id, null, null);

        $stock->refresh();
        $this->assertSame(16, $stock->quantite);       // 10 - 2 + 8
        $this->assertEquals(1500, $stock->prixAchat);  // moyenne de 8 à 1000 et 8 à 2000
        $this->assertDatabaseHas('Reapprovisionnement', [
            'stockId' => $stock->id, 'ancienneQuantite' => 8, 'nouvelleQuantite' => 16,
        ]);
    }
}
