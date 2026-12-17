<?php

namespace Tests\Feature;

use App\Models\InventoryLine;
use App\Models\InventorySession;
use App\Models\Shop;
use App\Models\Stock;
use App\Models\Supplier;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class InventoryTest extends TestCase
{

    private User $patron;
    private User $caissiere;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->patron = User::create([
            'id' => Str::random(25), 'email' => 'patron@inv.test',
            'password' => Hash::make('password123'), 'nom' => 'Patron', 'prenom' => 'Test', 'role' => 'patron',
        ]);
        $this->caissiere = User::create([
            'id' => Str::random(25), 'email' => 'caissiere@inv.test',
            'password' => Hash::make('password123'), 'nom' => 'Caissiere', 'prenom' => 'Test', 'role' => 'caissiere',
        ]);
        $this->shop = Shop::create([
            'id' => Str::random(25), 'nom' => 'Boutique Inv', 'createdBy' => $this->patron->id,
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

    private function createStock(string $nom, int $quantite, int $seuil = 0): Stock
    {
        return Stock::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id,
            'nom' => $nom, 'categorie' => 'accessoire',
            'quantite' => $quantite, 'seuil_alerte' => $seuil,
            'prixAchat' => 1000, 'prixVente' => 1500,
        ]);
    }

    // ── Inventaires ──────────────────────────────────────────────────────────

    public function test_ouverture_inventaire_cree_snapshot_stock(): void
    {
        $stock1 = $this->createStock('Article A', 10);
        $stock2 = $this->createStock('Article B', 5);

        $this->loginAs($this->patron);
        $response = $this->post('/dashboard/inventaires/ouvrir', ['shop_id' => $this->shop->id]);

        $response->assertRedirect();
        $session = InventorySession::withoutGlobalScopes()->where('shopId', $this->shop->id)->first();
        $this->assertNotNull($session);
        $this->assertEquals('en_cours', $session->statut);
        $this->assertDatabaseHas('inventory_lines', ['stock_id' => $stock1->id, 'quantite_theorique' => 10]);
        $this->assertDatabaseHas('inventory_lines', ['stock_id' => $stock2->id, 'quantite_theorique' => 5]);
    }

    public function test_double_inventaire_impossible(): void
    {
        $this->loginAs($this->patron);
        $this->post('/dashboard/inventaires/ouvrir', ['shop_id' => $this->shop->id]);
        $response = $this->post('/dashboard/inventaires/ouvrir', []);

        $response->assertSessionHas('error');
        $this->assertEquals(1, InventorySession::withoutGlobalScopes()->where('shopId', $this->shop->id)->count());
    }

    public function test_saisie_ligne_calcule_ecart(): void
    {
        $stock = $this->createStock('Article C', 10);
        $this->loginAs($this->patron);
        $this->post('/dashboard/inventaires/ouvrir', ['shop_id' => $this->shop->id]);

        $session = InventorySession::withoutGlobalScopes()->where('shopId', $this->shop->id)->first();
        $line    = InventoryLine::where('stock_id', $stock->id)->first();

        $response = $this->post("/dashboard/inventaires/{$session->id}/lignes/{$line->id}", [
            'quantite_comptee' => 8,
        ]);

        $response->assertRedirect();
        $line->refresh();
        $this->assertEquals(8, $line->quantite_comptee);
        $this->assertEquals(-2, $line->ecart);
    }

    public function test_cloture_ajuste_les_stocks(): void
    {
        $stock = $this->createStock('Article D', 10);
        $this->loginAs($this->patron);
        $this->post('/dashboard/inventaires/ouvrir', ['shop_id' => $this->shop->id]);

        $session = InventorySession::withoutGlobalScopes()->where('shopId', $this->shop->id)->first();
        $line    = InventoryLine::where('stock_id', $stock->id)->first();

        // Saisir 7 au lieu de 10
        $this->post("/dashboard/inventaires/{$session->id}/lignes/{$line->id}", ['quantite_comptee' => 7]);
        $this->post("/dashboard/inventaires/{$session->id}/cloturer", ['appliquer_ajustements' => '1']);

        $stock->refresh();
        $this->assertEquals(7, $stock->quantite);
        $this->assertEquals('termine', InventorySession::withoutGlobalScopes()->find($session->id)->statut);
    }

    public function test_cloture_sans_ajustement_preserve_stocks(): void
    {
        $stock = $this->createStock('Article E', 10);
        $this->loginAs($this->patron);
        $this->post('/dashboard/inventaires/ouvrir', ['shop_id' => $this->shop->id]);

        $session = InventorySession::withoutGlobalScopes()->where('shopId', $this->shop->id)->first();
        $line    = InventoryLine::where('stock_id', $stock->id)->first();

        $this->post("/dashboard/inventaires/{$session->id}/lignes/{$line->id}", ['quantite_comptee' => 3]);
        $this->post("/dashboard/inventaires/{$session->id}/cloturer", ['appliquer_ajustements' => '0']);

        $stock->refresh();
        $this->assertEquals(10, $stock->quantite); // inchangé
    }

    public function test_la_case_de_cloture_decide_si_le_stock_est_ajuste(): void
    {
        $stock = $this->createStock('Article F', 10);
        $this->loginAs($this->patron);

        // Décochée : le stock ne bouge pas. Laissée cochée : il prend la quantité comptée.
        foreach ([[true, 10, 'sans modifier'], [false, 7, 'ont été ajustés']] as [$decocher, $attendu, $message]) {
            $this->post('/dashboard/inventaires/ouvrir');
            $session = InventorySession::where('shopId', $this->shop->id)->where('statut', 'en_cours')->firstOrFail();
            $this->post(route('inventory.saisir', [$session->id, $session->lines->first()->id]), ['quantite_comptee' => 7]);

            $url = route('inventory.cloturer', $session->id);
            $this->post($url, $this->champsFormulaire(route('inventory.show', $session->id), $url, $decocher));

            $this->assertSame('termine', $session->fresh()->statut);
            $this->assertSame($attendu, $stock->fresh()->quantite);
            $this->assertStringContainsString($message, session('success'));
        }
    }

    public function test_la_cloture_garde_les_ventes_faites_pendant_l_inventaire(): void
    {
        $apres   = $this->createStock('Vendu après comptage', 10);
        $avant   = $this->createStock('Vendu avant comptage', 10);
        $perdu   = $this->createStock('Compté à zéro puis vendu', 3);
        $session = $this->ouvrirInventaire();

        $avant->decrement('quantite');          // vendu avant d'être compté
        $this->compter($session, $apres, 7);    // il en manque 3
        $this->compter($session, $avant, 9);    // tout est là
        $this->compter($session, $perdu, 0);
        $apres->decrement('quantite');          // vendus après le comptage
        $perdu->decrement('quantite');
        $this->post(route('inventory.cloturer', $session->id), ['appliquer_ajustements' => '1'])
            ->assertSessionHas('success');

        $this->assertSame(6, $apres->fresh()->quantite);
        $this->assertSame(9, $avant->fresh()->quantite);
        $this->assertSame(0, $session->lines()->where('stock_id', $avant->id)->first()->ecart);
        $this->assertSame(0, $perdu->fresh()->quantite); // jamais négatif
    }

    public function test_un_double_clic_n_applique_l_ecart_d_inventaire_qu_une_fois(): void
    {
        $stock   = $this->createStock('Article G', 10);
        $session = $this->ouvrirInventaire();
        $this->compter($session, $stock, 7);

        // Deux demandes ont lu l'inventaire avant que l'une des deux ne le ferme.
        $second  = InventorySession::findOrFail($session->id);
        $service = app(\App\Services\InventoryService::class);
        $service->cloturer($session, $this->patron->id);
        try {
            $service->cloturer($second, $this->patron->id);
            $this->fail('La seconde clôture doit être refusée.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Cet inventaire est déjà terminé.', $e->getMessage());
        }

        $this->assertSame(7, $stock->fresh()->quantite);
    }

    private function ouvrirInventaire(): InventorySession
    {
        $this->loginAs($this->patron);
        $this->post('/dashboard/inventaires/ouvrir');

        return InventorySession::where('shopId', $this->shop->id)->where('statut', 'en_cours')->firstOrFail();
    }

    private function compter(InventorySession $session, Stock $stock, int $quantite): void
    {
        $line = $session->lines()->where('stock_id', $stock->id)->firstOrFail();
        $this->post(route('inventory.saisir', [$session->id, $line->id]), ['quantite_comptee' => $quantite])
            ->assertSessionHas('success');
    }

    // ── Bons de commande ─────────────────────────────────────────────────────

    public function test_creation_bon_commande(): void
    {
        $supplier = Supplier::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id, 'nom' => 'Fournisseur BC',
        ]);
        $stock = $this->createStock('Pièce X', 2, 5);

        $this->loginAs($this->patron);
        $response = $this->post('/dashboard/bons-commande', [
            'shop_id'              => $this->shop->id,
            'supplier_id'          => $supplier->id,
            'date_commande'        => now()->toDateString(),
            'date_livraison_prevue'=> now()->addDays(7)->toDateString(),
            'lignes' => [[
                'stock_id'              => $stock->id,
                'designation'           => 'Pièce X',
                'quantite_commandee'    => 20,
                'prix_unitaire_estime'  => 500,
            ]],
        ]);

        $response->assertRedirect();
        $order = PurchaseOrder::withoutGlobalScopes()->where('supplier_id', $supplier->id)->first();
        $this->assertNotNull($order);
        $this->assertEquals('brouillon', $order->statut);
        $this->assertEquals(10000, $order->montant_total);
    }

    public function test_reception_partielle_incremente_stock(): void
    {
        $supplier = Supplier::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id, 'nom' => 'Fourn Reception',
        ]);
        $stock = $this->createStock('Pièce Y', 5);

        $this->loginAs($this->patron);
        $this->post('/dashboard/bons-commande', [
            'shop_id'       => $this->shop->id,
            'supplier_id'   => $supplier->id,
            'date_commande' => now()->toDateString(),
            'lignes' => [[
                'stock_id'            => $stock->id,
                'designation'         => 'Pièce Y',
                'quantite_commandee'  => 10,
                'prix_unitaire_estime'=> 0,
            ]],
        ]);

        $order = PurchaseOrder::withoutGlobalScopes()->where('supplier_id', $supplier->id)->first();
        $line  = $order->lines->first();

        // Marquer comme envoyé puis recevoir 6
        $this->post("/dashboard/bons-commande/{$order->id}/envoyer");
        $this->post("/dashboard/bons-commande/{$order->id}/reception", [
            'receptions' => [$line->id => 6],
        ]);

        $stock->refresh();
        $order->refresh();
        $this->assertEquals(11, $stock->quantite); // 5 + 6
        $this->assertEquals('partiellement_recu', $order->statut);
    }

    public function test_reception_totale_cloture_commande(): void
    {
        $supplier = Supplier::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id, 'nom' => 'Fourn Total',
        ]);
        $stock = $this->createStock('Pièce Z', 0);

        $this->loginAs($this->patron);
        $this->post('/dashboard/bons-commande', [
            'shop_id'       => $this->shop->id,
            'supplier_id'   => $supplier->id,
            'date_commande' => now()->toDateString(),
            'lignes' => [[
                'stock_id'            => $stock->id,
                'designation'         => 'Pièce Z',
                'quantite_commandee'  => 5,
                'prix_unitaire_estime'=> 0,
            ]],
        ]);

        $order = PurchaseOrder::withoutGlobalScopes()->where('supplier_id', $supplier->id)->first();
        $line  = $order->lines->first();

        $this->post("/dashboard/bons-commande/{$order->id}/envoyer");
        $this->post("/dashboard/bons-commande/{$order->id}/reception", [
            'receptions' => [$line->id => 5],
        ]);

        $order->refresh();
        $this->assertEquals('recu', $order->statut);
    }

    public function test_un_double_clic_n_enregistre_la_reception_qu_une_fois(): void
    {
        $supplier = Supplier::create(['shopId' => $this->shop->id, 'nom' => 'Fourn Double']);
        $stock    = $this->createStock('Pièce D', 0);
        $order    = PurchaseOrder::create([
            'numero' => 'BC-TEST-1', 'shopId' => $this->shop->id, 'supplier_id' => $supplier->id, 'statut' => 'envoye',
            'date_commande' => now(), 'montant_total' => 0, 'created_by' => $this->patron->id,
        ]);
        $line = $order->lines()->create([
            'stock_id' => $stock->id, 'designation' => 'Pièce D', 'quantite_commandee' => 10,
            'quantite_recue' => 0, 'prix_unitaire_estime' => 0, 'total_estime' => 0,
        ]);
        $this->loginAs($this->patron);

        // Les champs viennent de la page affichée, avec 4 unités reçues sur 10.
        $formulaire = $this->champsReception($order);
        $this->assertSame('10', $formulaire['receptions'][$line->id]);
        $formulaire['receptions'][$line->id] = 4;
        $url = route('purchase-orders.reception', $order->id);
        $this->post($url, $formulaire)->assertSessionHas('success');
        $this->post($url, $formulaire)->assertSessionHas('error');
        $this->assertSame(4, $stock->fresh()->quantite);

        // Page rechargée : les 6 restantes passent.
        $formulaire = $this->champsReception($order);
        $this->assertSame('6', $formulaire['receptions'][$line->id]);
        $this->post($url, $formulaire)->assertSessionHas('success');
        $this->assertSame(10, $stock->fresh()->quantite);
        $this->assertSame('recu', $order->fresh()->statut);
    }

    private function champsReception(PurchaseOrder $order): array
    {
        return $this->champsFormulaire(
            route('purchase-orders.show', $order->id),
            route('purchase-orders.reception', $order->id),
        );
    }

    /** Ce que le navigateur enverrait : une case décochée n'est pas envoyée. */
    private function champsFormulaire(string $page, string $action, bool $toutDecocher = false): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $this->get($page)->assertOk()->getContent());
        $paires = [];
        foreach ((new \DOMXPath($dom))->query("//form[@action='{$action}']//input[@name]") as $input) {
            if ($input->getAttribute('type') === 'checkbox' && ($toutDecocher || !$input->hasAttribute('checked'))) {
                continue;
            }
            $paires[] = urlencode($input->getAttribute('name')) . '=' . urlencode($input->getAttribute('value'));
        }
        parse_str(implode('&', $paires), $champs);

        return $champs;
    }
}
