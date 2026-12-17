<?php

namespace Tests\Feature;

use App\Models\PurchaseOrder;
use App\Models\Reapprovisionnement;
use App\Models\Shop;
use App\Models\Stock;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PurchaseOrderTest extends TestCase
{
    private User $patron;
    private Shop $shop;
    private Supplier $supplier;
    private Stock $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->patron = User::create([
            'email' => 'patron@bc.test', 'password' => Hash::make('password'),
            'nom' => 'Patron', 'prenom' => 'Test', 'role' => 'patron',
        ]);
        $this->shop     = Shop::create(['nom' => 'Boutique A', 'createdBy' => $this->patron->id]);
        $this->supplier = Supplier::create(['shopId' => $this->shop->id, 'nom' => 'Fournisseur BC']);
        $this->stock    = Stock::create([
            'shopId' => $this->shop->id, 'nom' => 'Batterie', 'categorie' => 'piece_detachee',
            'quantite' => 1, 'seuil_alerte' => 5, 'prixAchat' => 1500, 'prixVente' => 3000,
        ]);
        $this->choisirBoutique($this->shop->id);
    }

    private function choisirBoutique(?string $shopId): void
    {
        $this->withSession(['user_id' => $this->patron->id, 'user_role' => 'patron', 'current_shop_id' => $shopId]);
    }

    private function donnees(): array
    {
        return [
            'supplier_id' => $this->supplier->id, 'date_commande' => '2026-12-01',
            'lignes' => [[
                'stock_id' => $this->stock->id, 'designation' => 'Batterie',
                'quantite_commandee' => 12, 'prix_unitaire_estime' => 1500,
            ]],
        ];
    }

    private function creerBon(): PurchaseOrder
    {
        $this->post(route('purchase-orders.store'), $this->donnees())->assertSessionHas('success');

        return PurchaseOrder::where('supplier_id', $this->supplier->id)->latest('numero')->firstOrFail();
    }

    public function test_le_formulaire_de_creation_est_accepte_par_le_serveur(): void
    {
        $html = $this->get(route('purchase-orders.create'))->assertOk()->getContent();
        $html = substr($html, strpos($html, 'action="' . route('purchase-orders.store') . '"'));
        $html = substr($html, 0, strpos($html, '</form>'));

        // On n'envoie que les champs présents dans la page, sous leur nom exact.
        preg_match('/name="date_commande" value="([^"]+)"/', $html, $date);
        $this->assertSame(now()->toDateString(), $date[1] ?? null);
        preg_match_all('/:name="\'(\w+)\[\'\+idx\+\'\]\[(\w+)\]\'"/', $html, $champs, PREG_SET_ORDER);
        $valeurs = [
            'stock_id' => $this->stock->id, 'designation' => 'Batterie',
            'quantite' => 12, 'quantite_commandee' => 12, 'prix_unitaire' => 1500, 'prix_unitaire_estime' => 1500,
        ];
        $envoi = ['supplier_id' => $this->supplier->id, 'date_commande' => $date[1]];
        foreach ($champs as [, $tableau, $champ]) {
            $envoi[$tableau][0][$champ] = $valeurs[$champ];
        }

        $this->post(route('purchase-orders.store'), $envoi)->assertSessionHasNoErrors()->assertSessionHas('success');

        $bon = PurchaseOrder::where('supplier_id', $this->supplier->id)->firstOrFail();
        $this->assertEquals(18000, $bon->montant_total);
        $this->assertSame($this->stock->id, $bon->lines->first()->stock_id);
        $this->assertSame(12, $bon->lines->first()->quantite_commandee);
    }

    public function test_le_formulaire_propose_tous_les_articles_de_la_boutique(): void
    {
        $article = fn(string $nom, int $quantite, int $seuil) => Stock::create([
            'shopId' => $this->shop->id, 'nom' => $nom, 'categorie' => 'piece_detachee',
            'quantite' => $quantite, 'seuil_alerte' => $seuil, 'prixAchat' => 500, 'prixVente' => 900,
        ]);
        $article('Antenne sans seuil', 3, 0);
        $article('Écran bien fourni', 50, 5);

        // Seule la batterie (1 en stock, seuil 5) est en alerte : elle passe devant, les autres suivent.
        $this->get(route('purchase-orders.create'))->assertOk()
            ->assertSee('<strong>1 article(s)</strong>', false)
            ->assertSeeInOrder(['⚠ Batterie (stock: 1)', 'Antenne sans seuil (stock: 3)', 'Écran bien fourni (stock: 50)'])
            ->assertDontSee('⚠ Écran bien fourni');
    }

    public function test_creer_un_bon_sans_boutique_choisie_previent_avant_la_saisie(): void
    {
        $this->choisirBoutique(null);

        $this->get(route('purchase-orders.create'))
            ->assertRedirect(route('purchase-orders.index'))->assertSessionHas('error');
    }

    public function test_la_fiche_affiche_quantites_et_prix(): void
    {
        $bon = $this->creerBon();

        $this->get(route('purchase-orders.show', $bon->id))->assertOk()
            ->assertSeeInOrder(['Articles commandés', 'Batterie', '>12</td>', '1 500 F', '18 000 F'], false);
    }

    public function test_la_version_a_imprimer_affiche_quantites_et_prix(): void
    {
        $bon = $this->creerBon();

        $this->get(route('purchase-orders.print', $bon->id))->assertOk()
            ->assertSeeInOrder(['Désignation', 'Batterie', '>12</td>', '1 500 F', '18 000 F', 'TOTAL ESTIMÉ'], false);
    }

    public function test_deux_boutiques_peuvent_creer_un_bon_le_meme_mois(): void
    {
        $premier  = $this->creerBon();
        $boutique = Shop::create(['nom' => 'Boutique B', 'createdBy' => $this->patron->id]);
        $this->choisirBoutique($boutique->id);
        $this->supplier = Supplier::create(['shopId' => $boutique->id, 'nom' => 'Fournisseur BC']);
        $this->stock    = tap($this->stock->replicate()->fill(['shopId' => $boutique->id]))->save();

        $second = $this->creerBon();

        $this->assertSame($boutique->id, $second->shopId);
        $this->assertSame((int) substr($premier->numero, -4) + 1, (int) substr($second->numero, -4));
    }

    /** Bon déjà envoyé : 20 batteries au prix estimé donné, pour un article à 10 en stock et 1 000 F. */
    private function bonEnvoye(?int $prixEstime): PurchaseOrder
    {
        $this->stock->update(['quantite' => 10, 'prixAchat' => 1000]);
        $bon = $this->creerBon();
        $bon->lines->first()->update(['quantite_commandee' => 20, 'prix_unitaire_estime' => $prixEstime ?? 0]);
        $bon->update(['statut' => 'envoye']);

        return $bon->fresh('lines');
    }

    /** Le prix proposé par la page dans le formulaire de réception. */
    private function prixPropose(PurchaseOrder $bon): ?string
    {
        $html = $this->get(route('purchase-orders.show', $bon->id))->assertOk()->getContent();
        preg_match('/name="prix\[' . $bon->lines->first()->id . '\]"[^>]*value="([^"]*)"/', $html, $prix);

        return $prix[1] ?? null;
    }

    private function recevoir(PurchaseOrder $bon, int $quantite, array $prix = [])
    {
        return $this->post(route('purchase-orders.reception', $bon->id), ['receptions' => [$bon->lines->first()->id => $quantite]] + $prix);
    }

    public function test_une_reception_recalcule_le_prix_d_achat_moyen(): void
    {
        $bon  = $this->bonEnvoye(2000);
        $prix = $this->prixPropose($bon);
        $this->assertSame('2000', $prix);

        $this->recevoir($bon, 10, ['prix' => [$bon->lines->first()->id => $prix]])->assertSessionHas('success');
        $this->stock->refresh();
        $this->assertSame(20, $this->stock->quantite);
        $this->assertEquals(1500, $this->stock->prixAchat);          // 10 à 1000 et 10 à 2000

        // Le vrai prix a changé à la deuxième livraison.
        $this->recevoir($bon, 10, ['prix' => [$bon->lines->first()->id => 3000]])->assertSessionHas('success');
        $this->stock->refresh();
        $this->assertSame(30, $this->stock->quantite);
        $this->assertEquals(2000, $this->stock->prixAchat);          // 20 à 1500 et 10 à 3000
        $this->assertEquals(1000, $this->stock->beneficeNetAttendu); // vendu 3000

        // Les deux livraisons sont dans l'historique de l'article, reliées au fournisseur.
        $historique = Reapprovisionnement::where('stockId', $this->stock->id)->orderBy('nouvelleQuantite')->get();
        $this->assertEquals([2000, 3000], $historique->pluck('prixAchatUnitaire')->all());
        $this->assertSame([$this->supplier->id], $historique->pluck('supplier_id')->unique()->all());
        $this->assertStringContainsString($bon->numero, $historique->first()->note);
        $this->assertSame('recu', $bon->fresh()->statut);
    }

    public function test_sans_prix_estime_la_reception_garde_le_prix_d_achat_de_l_article(): void
    {
        $bon = $this->bonEnvoye(null);
        $this->assertSame('1000', $this->prixPropose($bon));

        $this->recevoir($bon, 10)->assertSessionHas('success');

        $this->assertEquals([20, 1000], [$this->stock->fresh()->quantite, $this->stock->fresh()->prixAchat]);
        $this->assertSame(1, Reapprovisionnement::where('stockId', $this->stock->id)->count());
    }

    public function test_un_prix_negatif_est_refuse_a_la_reception(): void
    {
        $bon = $this->bonEnvoye(2000);

        $this->recevoir($bon, 10, ['prix' => [$bon->lines->first()->id => -5]])
            ->assertSessionHasErrors(['prix.' . $bon->lines->first()->id => 'Le champ « prix d\'achat » doit être au moins égal à 0.']);

        $this->assertSame(10, $this->stock->fresh()->quantite);
    }

    public function test_l_export_pdf_de_la_liste_fonctionne(): void
    {
        $this->creerBon();

        $this->get(route('purchase-orders.export.pdf'))->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }
}
