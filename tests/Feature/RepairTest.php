<?php

namespace Tests\Feature;

use App\Models\CashSession;
use App\Models\Repair;
use App\Models\RepairPayment;
use App\Models\Shop;
use App\Models\Stock;
use App\Models\User;
use App\Services\CashSessionService;
use App\Services\RepairService;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RepairTest extends TestCase
{

    private User $patron;
    private User $caissiere;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->patron = User::create([
            'id' => \Illuminate\Support\Str::random(25),
            'email' => 'patron@test.com',
            'password' => Hash::make('password123'),
            'nom' => 'Dupont',
            'prenom' => 'Jean',
            'role' => 'patron',
        ]);

        $this->caissiere = User::create([
            'id' => \Illuminate\Support\Str::random(25),
            'email' => 'caissiere@repairtest.com',
            'password' => Hash::make('password123'),
            'nom' => 'Caissiere',
            'prenom' => 'Test',
            'role' => 'caissiere',
        ]);

        $this->shop = Shop::create([
            'id' => \Illuminate\Support\Str::random(25),
            'nom' => 'Boutique Test',
            'createdBy' => $this->patron->id,
        ]);

        $this->caissiere->shops()->attach($this->shop->id);
    }

    private function loginAs(User $user, Shop $shop): void
    {
        $this->withSession([
            'user_id' => $user->id,
            'user_role' => $user->role,
            'user_email' => $user->email,
            'user_nom' => $user->nom,
            'user_prenom' => $user->prenom,
            'current_shop_id' => $shop->id,
        ]);
    }

    public function test_creation_reparation_valide(): void
    {
        CashSession::create([
            'id' => Str::random(25), 'shopId' => $this->shop->id, 'userId' => $this->caissiere->id,
            'date' => now()->toDateString(), 'montant_ouverture' => 0, 'statut' => 'ouverte',
        ]);

        $this->loginAs($this->caissiere, $this->shop);

        $response = $this->post('/dashboard/reparations', [
            'type_reparation' => 'place',
            'client_nom' => 'Alice Martin',
            'client_telephone' => '0612345678',
            'appareil_marque_modele' => 'Samsung Galaxy S21',
            'numeroReparation' => 'REP-TEST0001',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('repairs', [
            'numeroReparation' => 'REP-TEST0001',
            'shopId' => $this->shop->id,
        ]);
    }

    public function test_creation_reparation_montant_negatif_rejete(): void
    {
        $this->loginAs($this->caissiere, $this->shop);

        $response = $this->post('/dashboard/reparations', [
            'type_reparation' => 'place',
            'client_nom' => 'Alice Martin',
            'client_telephone' => '0612345678',
            'appareil_marque_modele' => 'Samsung Galaxy S21',
            'montant_paye' => -100,
        ]);

        $response->assertSessionHasErrors('montant_paye');
    }

    public function test_creation_reparation_telephone_invalide_rejete(): void
    {
        $this->loginAs($this->caissiere, $this->shop);

        $response = $this->post('/dashboard/reparations', [
            'type_reparation' => 'place',
            'client_nom' => 'Alice Martin',
            'client_telephone' => '<script>alert(1)</script>',
            'appareil_marque_modele' => 'Samsung Galaxy S21',
        ]);

        $response->assertSessionHasErrors('client_telephone');
    }

    public function test_isolation_entre_shops(): void
    {
        $autreShop = Shop::create([
            'id' => \Illuminate\Support\Str::random(25),
            'nom' => 'Autre Boutique',
            'createdBy' => $this->patron->id,
        ]);

        // Créer une réparation dans autreShop
        Repair::create([
            'id' => \Illuminate\Support\Str::random(25),
            'shopId' => $autreShop->id,
            'numeroReparation' => 'REP-AUTRE-001',
            'type_reparation' => 'place',
            'client_nom' => 'Bob',
            'client_telephone' => '0600000001',
            'appareil_marque_modele' => 'iPhone 12',
            'pannes_services' => [],
            'pieces_rechange_utilisees' => [],
            'total_reparation' => 0,
            'montant_paye' => 0,
            'reste_a_payer' => 0,
            'statut_reparation' => 'En cours',
            'etat_paiement' => 'Non soldé',
            'userId' => $this->patron->id,
        ]);

        // Connecté sur $this->shop — la réparation de autreShop ne doit pas être visible
        $this->loginAs($this->caissiere, $this->shop);

        $response = $this->get('/dashboard/liste-reparations');
        $response->assertOk();
        $response->assertDontSee('REP-AUTRE-001');
    }

    public function test_acces_reparation_autre_shop_refuse(): void
    {
        $autreShop = Shop::create([
            'id' => \Illuminate\Support\Str::random(25),
            'nom' => 'Autre Boutique',
            'createdBy' => $this->patron->id,
        ]);

        $repair = Repair::create([
            'id' => 'repair-autre-shop-id-123456',
            'shopId' => $autreShop->id,
            'numeroReparation' => 'REP-AUTRE-002',
            'type_reparation' => 'place',
            'client_nom' => 'Bob',
            'client_telephone' => '0600000002',
            'appareil_marque_modele' => 'iPhone 13',
            'pannes_services' => [],
            'pieces_rechange_utilisees' => [],
            'total_reparation' => 0,
            'montant_paye' => 0,
            'reste_a_payer' => 0,
            'statut_reparation' => 'En cours',
            'etat_paiement' => 'Non soldé',
            'userId' => $this->patron->id,
        ]);

        $this->loginAs($this->caissiere, $this->shop);

        // Tentative d'accès direct à la réparation d'un autre shop
        $response = $this->get('/dashboard/reparations/' . $repair->id);
        $response->assertStatus(404);
    }

    public function test_non_authentifie_redirige(): void
    {
        $response = $this->post('/dashboard/reparations', [
            'type_reparation' => 'place',
            'client_nom' => 'Test',
            'client_telephone' => '0600000000',
            'appareil_marque_modele' => 'Test Device',
        ]);

        $response->assertRedirect('/connexion');
    }

    /** Le détail d'une caisse montre l'argent reçu ce jour-là, pas tout ce que la réparation a rapporté depuis. */
    public function test_le_detail_de_la_caisse_montre_les_paiements_recus_dans_cette_caisse(): void
    {
        $this->app->bind('dompdf.wrapper', fn() => new class {
            private string $html = '';
            public function loadView($vue, $donnees = []) { $this->html = view($vue, $donnees)->render(); return $this; }
            public function setPaper(...$x) { return $this; }
            public function download(...$x) { return response($this->html); }
        });
        $hier   = $this->ouvrirCaisse(ilYaJours: 1);
        $repair = $this->creerReparation($this->creerStock(), [['moyen' => 'especes', 'montant' => 4000]]);
        app(CashSessionService::class)->fermer($hier, 14000);
        $caisse = $this->ouvrirCaisse();
        $this->post(route('repairs.paiement', $repair->id), ['lignes' => [
            ['moyen' => 'orange_money', 'montant' => 1500], ['moyen' => 'cheque', 'montant' => 6000],
        ]])->assertSessionHas('success');

        foreach (['caisse.show', 'caisse.detail.pdf'] as $page) {
            $texte = fn($session) => preg_replace('/\s+/', ' ', strip_tags(
                $this->get(route($page, $session->id))->assertOk()->assertSee($repair->numeroReparation)->getContent()
            ));
            $this->assertMatchesRegularExpression('/Paiements de réparations \(1\).*Espèces.* 4 000/', $texte($hier), $page);
            $this->assertDoesNotMatchRegularExpression('/11 500|Orange Money/', $texte($hier), $page);
            $this->assertMatchesRegularExpression('/Paiements de réparations \(2\).* 7 500/', $texte($caisse), $page);
            $this->assertStringContainsString('dont 6 000 F par chèque ou virement, hors caisse', $texte($caisse), $page);
        }
    }

    // ── Formulaire d'enregistrement, sur place et sur rendez-vous ───────────

    public static function typesDeReparation(): array
    {
        return [
            'sur place' => ['place', 'Nouvelle Réparation sur Place', ['En cours', 'Terminé'], false],
            'sur RDV'   => ['rdv', 'Nouvelle Réparation sur RDV', ['En attente', 'En cours', 'Terminé'], true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('typesDeReparation')]
    public function test_le_formulaire_propose_et_enregistre_le_bon_type(string $type, string $titre, array $statuts, bool $avecDate): void
    {
        $this->ouvrirCaisse();
        $this->loginAs($this->caissiere, $this->shop);
        $html = $this->get(route("reparations.$type"))->assertOk()->assertSee("<h1 class=\"text-xl font-semibold text-gray-800\">$titre</h1>", false)->getContent();
        preg_match('#<form [^>]*id="repairForm">.*?</form>#s', $html, $form);
        preg_match_all('#<(?:input|select)[^>]* name="([^":]+)"#', $form[0], $champs);
        preg_match('#<select name="statut_reparation".*?</select>#s', $form[0], $liste);
        preg_match_all('#<option value="([^"]+)"#', $liste[0], $options);

        $this->assertSame($statuts, $options[1]);
        $this->assertSame($avecDate, in_array('date_rendez_vous', $champs[1]));
        $this->assertSame($avecDate, str_contains($html, 'id="prevRdvDate"'));
        foreach (['type_reparation', 'numeroReparation', 'client_nom', 'client_telephone', 'appareil_marque_modele', 'panne_description[]', 'panne_montant[]'] as $champ) {
            $this->assertContains($champ, $champs[1]);
        }

        // Envoi tel que le fait la page : valeurs déjà remplies + saisie de la caissière.
        preg_match_all('#<input type="(?:hidden|text|date)" name="(type_reparation|numeroReparation|date_rendez_vous)"\s+value="([^"]*)"#', $form[0], $remplis);
        $this->postJson(route('reparations.store'), array_combine($remplis[1], $remplis[2]) + [
            'client_nom' => 'Awa', 'client_telephone' => '0700000001', 'appareil_marque_modele' => 'Samsung A50',
            'statut_reparation' => $statuts[0], 'panne_description' => ['Écran'], 'panne_montant' => [5000],
        ])->assertOk()->assertJson(['success' => true]);

        $repair = Repair::where('shopId', $this->shop->id)->sole();
        $this->assertSame([$type, $statuts[0]], [$repair->type_reparation, $repair->statut_reparation]);
        $this->assertSame($avecDate ? now()->addDay()->toDateString() : null, $repair->date_rendez_vous?->toDateString());
        $this->assertEquals(5000, $repair->total_reparation);
    }

    /** La page envoie le formulaire en arrière-plan et affiche « message » : il doit arriver, et en français. */
    public function test_la_page_recoit_la_vraie_raison_d_un_refus(): void
    {
        $this->loginAs($this->caissiere, $this->shop);
        $saisie = ['type_reparation' => 'place', 'client_nom' => 'Awa', 'client_telephone' => '0700000001', 'appareil_marque_modele' => 'Samsung A50'];

        $this->postJson(route('reparations.store'), $saisie)->assertStatus(422)
            ->assertJson(['message' => 'La caisse doit être ouverte avant d\'enregistrer une réparation.']);

        $this->ouvrirCaisse();
        $this->assertSame(
            'Le champ « nom du client » est obligatoire. (et 1 autre erreur)',
            $this->postJson(route('reparations.store'), ['client_nom' => '', 'client_telephone' => ''] + $saisie)->assertStatus(422)->json('message'),
        );
        $this->assertStringEndsWith('(et 2 autres erreurs)', $this->postJson(route('reparations.store'), ['type_reparation' => 'place'])->json('message'));
        $this->assertSame(0, Repair::where('shopId', $this->shop->id)->count());
    }

    // ── Annulation et suppression ───────────────────────────────────────────

    private function ouvrirCaisse(int $ilYaJours = 0): CashSession
    {
        return CashSession::create([
            'shopId' => $this->shop->id, 'userId' => $this->caissiere->id,
            'date' => now()->subDays($ilYaJours)->toDateString(), 'montant_ouverture' => 10000, 'statut' => 'ouverte',
        ]);
    }

    private function creerStock(): Stock
    {
        return Stock::create([
            'shopId' => $this->shop->id, 'nom' => 'Écran', 'categorie' => 'piece_detachee',
            'quantite' => 5, 'prixAchat' => 5000, 'prixVente' => 7000,
        ]);
    }

    /** Réparation à 14 000 F (2 écrans), enregistrée par le formulaire comme le fait la caissière. */
    private function creerReparation(Stock $stock, array $lignes = []): Repair
    {
        $this->loginAs($this->caissiere, $this->shop);
        $this->post(route('reparations.store'), [
            'type_reparation' => 'place', 'client_nom' => 'Client', 'client_telephone' => '0700000001',
            'appareil_marque_modele' => 'Samsung A50', 'piece_stock_id' => [$stock->id], 'piece_quantite' => [2],
            'lignes' => $lignes,
        ])->assertSessionHas('success');
        $this->assertSame(3, $stock->fresh()->quantite);

        return Repair::where('shopId', $this->shop->id)->firstOrFail();
    }

    private function annuler(Repair $repair)
    {
        return $this->put(route('reparations.update', $repair->id), ['statut_reparation' => 'Annulé']);
    }

    public function test_annuler_une_reparation_remet_les_pieces_et_rend_l_acompte(): void
    {
        $hier   = $this->ouvrirCaisse(ilYaJours: 1);
        $stock  = $this->creerStock();
        $repair = $this->creerReparation($stock, [['moyen' => 'especes', 'montant' => 4000]]);
        app(CashSessionService::class)->fermer($hier, 14000);

        // Caisse fermée : rien ne change.
        $this->annuler($repair)->assertSessionHas('error');
        $this->assertSame('En cours', $repair->fresh()->statut_reparation);
        $this->assertSame(3, $stock->fresh()->quantite);

        $caisse = $this->ouvrirCaisse();
        $this->annuler($repair)->assertSessionHas('success');

        $this->assertStringContainsString('À rendre au client : 4 000 F', session('success'));
        $this->assertSame(5, $stock->fresh()->quantite);
        $repair->refresh();
        $this->assertSame('Annulé', $repair->statut_reparation);
        $this->assertEquals(0, $repair->montant_paye);
        $this->assertEquals(0, $repair->reste_a_payer);
        $this->assertEquals(0, app(CashSessionService::class)->fermer($caisse, 6000)->ecart);
        $this->assertEquals(14000, $hier->fresh()->montant_fermeture_attendu);
    }

    public function test_annuler_une_reparation_payee_dans_la_meme_caisse_l_equilibre(): void
    {
        $caisse = $this->ouvrirCaisse();
        $repair = $this->creerReparation($this->creerStock(), [['moyen' => 'especes', 'montant' => 4000]]);

        $this->annuler($repair)->assertSessionHas('success');

        $this->assertEquals(0, app(CashSessionService::class)->fermer($caisse, 10000)->ecart);
    }

    public function test_annuler_une_reparation_payee_par_cheque_ne_sort_rien_de_la_caisse(): void
    {
        $caisse = $this->ouvrirCaisse();
        $repair = $this->creerReparation($this->creerStock(), [
            ['moyen' => 'cheque', 'montant' => 3000], ['moyen' => 'especes', 'montant' => 1000],
        ]);

        $this->annuler($repair)->assertSessionHas('success');

        $this->assertStringContainsString('À rendre au client : 1 000 F', session('success'));
        $this->assertStringContainsString('3 000 F par chèque ou virement', session('success'));
        $this->assertEquals(1000, $caisse->refunds()->sum('montant'));
        $this->assertEquals(0, app(CashSessionService::class)->fermer($caisse, 10000)->ecart);
    }

    public function test_annuler_une_reparation_sans_paiement_marche_caisse_fermee(): void
    {
        $caisse = $this->ouvrirCaisse();
        $stock  = $this->creerStock();
        $repair = $this->creerReparation($stock);
        app(CashSessionService::class)->fermer($caisse, 10000);

        $this->annuler($repair)->assertSessionHas('success');

        $this->assertSame('Annulé', $repair->fresh()->statut_reparation);
        $this->assertSame(5, $stock->fresh()->quantite);
    }

    public function test_une_double_annulation_ne_compte_qu_une_fois(): void
    {
        $caisse = $this->ouvrirCaisse();
        $stock  = $this->creerStock();
        $repair = $this->creerReparation($stock, [['moyen' => 'especes', 'montant' => 4000]]);
        $copie  = Repair::findOrFail($repair->id); // double-clic : chaque requête a lu « En cours »

        app(RepairService::class)->annuler($repair, $this->caissiere->id, $caisse);
        try {
            app(RepairService::class)->annuler($copie, $this->caissiere->id, $caisse);
            $this->fail('La deuxième annulation doit être refusée.');
        } catch (\DomainException) {
        }

        $this->assertSame(5, $stock->fresh()->quantite);
        $this->assertEquals(4000, $caisse->refunds()->sum('montant'));
    }

    public function test_une_reparation_ne_peut_pas_etre_creee_deja_annulee(): void
    {
        $this->ouvrirCaisse();
        $this->loginAs($this->caissiere, $this->shop);

        $this->post(route('reparations.store'), [
            'type_reparation' => 'place', 'client_nom' => 'Client', 'client_telephone' => '0700000001',
            'appareil_marque_modele' => 'Samsung A50', 'statut_reparation' => 'Annulé',
        ])->assertSessionHasErrors('statut_reparation');
    }

    public function test_supprimer_une_reparation_payee_est_refuse(): void
    {
        $caisse = $this->ouvrirCaisse();
        $stock  = $this->creerStock();
        $repair = $this->creerReparation($stock, [['moyen' => 'especes', 'montant' => 4000]]);

        $this->delete(route('reparations.destroy', $repair->id))->assertSessionHas('error');
        $this->assertNotNull($repair->fresh());

        // Même une fois annulée : ses paiements expliquent la caisse.
        $this->annuler($repair)->assertSessionHas('success');
        $this->delete(route('reparations.destroy', $repair->id))->assertSessionHas('error');

        $this->assertEquals(4000, RepairPayment::where('repair_id', $repair->id)->sum('montant'));
        $this->assertEquals(0, app(CashSessionService::class)->fermer($caisse, 10000)->ecart);
    }

    public function test_supprimer_une_reparation_sans_paiement_remet_les_pieces_en_stock(): void
    {
        $this->ouvrirCaisse();
        $stock  = $this->creerStock();
        $repair = $this->creerReparation($stock);

        $this->delete(route('reparations.destroy', $repair->id))->assertSessionHas('success');

        $this->assertNull(Repair::find($repair->id));
        $this->assertSame(5, $stock->fresh()->quantite);
    }

    public function test_supprimer_une_reparation_livree_ne_remet_pas_les_pieces_en_stock(): void
    {
        $this->ouvrirCaisse();
        $stock  = $this->creerStock();
        $repair = $this->creerReparation($stock);
        $repair->update(['statut_reparation' => 'Livré']);

        $this->delete(route('reparations.destroy', $repair->id))->assertSessionHas('success');

        $this->assertSame(3, $stock->fresh()->quantite);
    }

    // ── Pièces de rechange ──────────────────────────────────────────────────

    /** Ouvre la fiche et renvoie le formulaire de diagnostic tel quel, comme le ferait le navigateur. */
    private function renvoyerDiagnostic(Repair $repair, array $modifs = [])
    {
        $html = $this->get(route('reparations.show', $repair->id))->assertOk()->getContent();
        $dom  = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath  = new \DOMXPath($dom);
        $champs = ['piece_stock_id' => [], 'piece_quantite' => []];
        foreach ($xpath->query('//select[starts-with(@name, "piece_stock_id")]') as $i => $select) {
            $champs['piece_stock_id'][$i] = $xpath->query('.//option[@selected]', $select)->item(0)?->getAttribute('value') ?? '';
        }
        foreach ($xpath->query('//input[starts-with(@name, "piece_quantite")]') as $i => $input) {
            $champs['piece_quantite'][$i] = $input->getAttribute('value');
        }

        return $this->put(route('reparations.diagnostic', $repair->id), array_replace_recursive($champs, $modifs));
    }

    public function test_enregistrer_le_diagnostic_garde_la_derniere_piece_en_stock(): void
    {
        $this->ouvrirCaisse();
        $stock  = $this->creerStock();
        $repair = $this->creerReparation($stock);
        $stock->update(['quantite' => 0]);

        $this->renvoyerDiagnostic($repair, ['statut_reparation' => 'Terminé'])->assertSessionHas('success');

        $repair->refresh();
        $this->assertSame('Terminé', $repair->statut_reparation);
        $this->assertEquals(14000, $repair->total_reparation);
        $this->assertSame(2, $repair->pieces_rechange_utilisees[0]['quantiteUtilisee']);
        $this->assertSame(0, $stock->fresh()->quantite);
    }

    public function test_enregistrer_le_diagnostic_garde_une_piece_dont_l_article_est_supprime(): void
    {
        $this->ouvrirCaisse();
        $stock  = $this->creerStock();
        $repair = $this->creerReparation($stock);
        $stock->delete();

        $this->renvoyerDiagnostic($repair)->assertSessionHas('success');
        $this->assertEquals(14000, $repair->fresh()->total_reparation);

        // Impossible d'en ajouter : l'article n'existe plus.
        $this->renvoyerDiagnostic($repair, ['piece_quantite' => [3]])->assertSessionHasErrors('piece_stock_id');
        $this->assertEquals(14000, $repair->fresh()->total_reparation);
    }

    public function test_enregistrer_le_diagnostic_garde_plus_de_cinq_pieces(): void
    {
        $this->ouvrirCaisse();
        $this->loginAs($this->caissiere, $this->shop);
        $ids = collect(range(1, 7))->map(fn () => $this->creerStock()->id)->all();
        $this->post(route('reparations.store'), [
            'type_reparation' => 'place', 'client_nom' => 'Client', 'client_telephone' => '0700000001',
            'appareil_marque_modele' => 'Samsung A50', 'piece_stock_id' => $ids, 'piece_quantite' => array_fill(0, 7, 1),
        ])->assertSessionHas('success');
        $repair = Repair::where('shopId', $this->shop->id)->firstOrFail();

        $this->renvoyerDiagnostic($repair)->assertSessionHas('success');

        $this->assertCount(7, $repair->fresh()->pieces_rechange_utilisees);
        $this->assertEquals(49000, $repair->fresh()->total_reparation);
    }

    public function test_diagnostic_refuse_si_le_stock_ne_suffit_pas(): void
    {
        $this->ouvrirCaisse();
        $stock  = $this->creerStock();
        $repair = $this->creerReparation($stock);

        // 3 en stock + 2 déjà réservés : 6 est trop, 5 passe.
        $this->renvoyerDiagnostic($repair, ['piece_quantite' => [6], 'statut_reparation' => 'Terminé'])
            ->assertSessionHasErrors(['piece_stock_id' => 'Stock insuffisant pour « Écran » : 6 demandé(s), 5 disponible(s).']);
        $this->assertSame('En cours', $repair->fresh()->statut_reparation);
        $this->assertEquals(14000, $repair->fresh()->total_reparation);
        $this->assertSame(3, $stock->fresh()->quantite);

        $this->renvoyerDiagnostic($repair, ['piece_quantite' => [5]])->assertSessionHas('success');
        $this->assertSame(0, $stock->fresh()->quantite);
    }

    public function test_creation_refusee_avec_un_message_si_le_stock_ne_suffit_pas(): void
    {
        $this->ouvrirCaisse();
        $stock = $this->creerStock();
        $this->loginAs($this->caissiere, $this->shop);

        // Le formulaire envoie la demande en JavaScript et affiche « message ».
        $this->postJson(route('reparations.store'), [
            'type_reparation' => 'place', 'client_nom' => 'Client', 'client_telephone' => '0700000001',
            'appareil_marque_modele' => 'Samsung A50', 'piece_stock_id' => [$stock->id], 'piece_quantite' => [6],
            'lignes' => [['moyen' => 'especes', 'montant' => 4000]],
        ])->assertStatus(422)->assertJson(['message' => 'Stock insuffisant pour « Écran » : 6 demandé(s), 5 disponible(s).']);

        $this->assertSame(0, Repair::where('shopId', $this->shop->id)->count());
        $this->assertSame(5, $stock->fresh()->quantite);
    }

    // ── Paiement et caisse ──────────────────────────────────────────────────

    private function payer(Repair $repair, int $montant, string $moyen = 'especes')
    {
        return $this->post(route('repairs.paiement', $repair->id), [
            'lignes' => [['moyen' => $moyen, 'montant' => $montant]],
        ]);
    }

    public function test_payer_une_reparation_caisse_fermee_est_refuse(): void
    {
        $hier   = $this->ouvrirCaisse(ilYaJours: 1);
        $repair = $this->creerReparation($this->creerStock());
        app(CashSessionService::class)->fermer($hier, 10000);

        foreach (['especes', 'cheque'] as $moyen) {
            $this->payer($repair, 5000, $moyen)->assertSessionHas('error');
        }
        $this->assertStringContainsString('caisse', session('error'));
        $this->assertSame(0, RepairPayment::where('repair_id', $repair->id)->count());
        $this->assertEquals(14000, $repair->fresh()->reste_a_payer);

        $caisse = $this->ouvrirCaisse();
        $this->payer($repair, 5000)->assertSessionHas('success');
        $this->assertEquals(9000, $repair->fresh()->reste_a_payer);
        $this->assertEquals(0, app(CashSessionService::class)->fermer($caisse, 15000)->ecart);
    }

    private function creerAppareilAbandonne(): Repair
    {
        $this->ouvrirCaisse();
        $repair = $this->creerReparation($this->creerStock());
        $repair->update(['statut_reparation' => 'Terminé', 'date_terminee' => now()->subDays(60)]);
        $this->loginAs($this->patron, $this->shop);

        return $repair;
    }

    private function mettreEnVente(Repair $repair, string $categorie = 'telephone')
    {
        return $this->post(route('abandons.mettre-en-vente', $repair->id), [
            'nom_article' => 'Samsung A50 abandonné', 'prix_vente' => 30000, 'categorie' => $categorie,
        ]);
    }

    public function test_un_appareil_abandonne_n_est_mis_en_vente_qu_une_fois(): void
    {
        $repair   = $this->creerAppareilAbandonne();
        $requetes = [];
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$requetes) { $requetes[] = $q->sql; });

        $this->mettreEnVente($repair)->assertSessionHas('success');
        $this->mettreEnVente($repair)->assertSessionHas('error');

        $this->assertSame(1, Stock::where('nom', 'Samsung A50 abandonné')->count());
        $this->assertTrue($repair->fresh()->mis_en_vente);
        // Deux clics au même instant : le second doit attendre la fin du premier.
        $this->assertNotEmpty(preg_grep('/from `repairs`.*for update/', $requetes), 'La réparation est lue sans verrou.');
    }

    public function test_chaque_categorie_proposee_pour_la_mise_en_vente_est_acceptee(): void
    {
        $repair = $this->creerAppareilAbandonne();
        $html   = $this->get(route('abandons.index'))->assertOk()->getContent();
        preg_match('/<select name="categorie".*?<\/select>/s', $html, $liste);
        preg_match_all('/<option value="([^"]+)"/', $liste[0], $categories);
        $this->assertNotEmpty($categories[1]);

        foreach ($categories[1] as $categorie) {
            Repair::whereKey($repair->id)->update(['mis_en_vente' => false]);
            $this->mettreEnVente($repair, $categorie)->assertSessionHas('success');
            $this->assertDatabaseHas('stocks', ['nom' => 'Samsung A50 abandonné', 'categorie' => $categorie]);
        }
    }

    public function test_un_appareil_mis_en_vente_ne_recoit_plus_de_relance(): void
    {
        $this->activerSms();
        \Illuminate\Support\Facades\Queue::fake();
        $repair = $this->creerAppareilAbandonne();
        $this->get(route('relances.index'))->assertOk()->assertSee($repair->numeroReparation);

        $this->mettreEnVente($repair)->assertSessionHas('success');

        $this->get(route('relances.index'))->assertOk()->assertDontSee($repair->numeroReparation);
        $this->loginAs($this->caissiere, $this->shop);
        $this->post(route('relances.relancer', $repair->id))->assertSessionHas('error');
        $this->artisan('app:envoyer-relances')->assertSuccessful();
        \Illuminate\Support\Facades\Queue::assertNothingPushed();

        // Sans mise en vente, la relance du matin part bien.
        Repair::whereKey($repair->id)->update(['mis_en_vente' => false]);
        $this->artisan('app:envoyer-relances')->assertSuccessful();
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\EnvoyerSmsJob::class, 1);
    }

    private function mettreEnVenteEtTrouverArticle(Repair $repair): Stock
    {
        $this->mettreEnVente($repair)->assertSessionHas('success');
        $this->loginAs($this->caissiere, $this->shop);

        return Stock::where('nom', 'Samsung A50 abandonné')->firstOrFail();
    }

    private function livrer(Repair $repair)
    {
        return $this->put(route('reparations.update', $repair->id), ['mark_retrieved' => 1]);
    }

    public function test_rendre_un_appareil_en_vente_le_retire_du_stock(): void
    {
        $repair  = $this->creerAppareilAbandonne();
        $article = $this->mettreEnVenteEtTrouverArticle($repair);

        $this->livrer($repair)->assertSessionHas('success');

        $repair->refresh();
        $this->assertSame(0, $article->fresh()->quantite);
        $this->assertSame('Livré', $repair->statut_reparation);
        $this->assertNotNull($repair->date_retrait);
        $this->assertFalse($repair->mis_en_vente);
    }

    public function test_choisir_le_statut_livre_retire_aussi_l_article_du_stock(): void
    {
        $repair  = $this->creerAppareilAbandonne();
        $article = $this->mettreEnVenteEtTrouverArticle($repair);

        $this->put(route('reparations.update', $repair->id), ['statut_reparation' => 'Livré'])->assertSessionHas('success');

        $this->assertSame(0, $article->fresh()->quantite);
        $this->assertSame('Livré', $repair->fresh()->statut_reparation);
    }

    public function test_un_appareil_deja_vendu_ne_peut_pas_etre_livre_sauf_si_la_vente_est_annulee(): void
    {
        $repair  = $this->creerAppareilAbandonne();
        $article = $this->mettreEnVenteEtTrouverArticle($repair);
        $this->post(route('article.vendre'), [
            'article_id' => $article->id, 'quantite' => 1, 'mode_paiement' => 'comptant',
            'lignes' => [['moyen' => 'especes', 'montant' => 30000]],
        ])->assertSessionHas('success');
        $this->assertSame(0, $article->fresh()->quantite);

        $this->livrer($repair)->assertSessionHas('error');
        $this->assertSame('Terminé', $repair->fresh()->statut_reparation);
        $this->assertNull($repair->fresh()->date_retrait);

        $vente = \App\Models\Sale::where('stockId', $article->id)->firstOrFail();
        $this->delete(route('article.annuler', $vente->id))->assertSessionHas('success');
        $this->livrer($repair)->assertSessionHas('success');
        $this->assertSame('Livré', $repair->fresh()->statut_reparation);
        $this->assertSame(0, $article->fresh()->quantite);
    }

    public function test_sans_article_lie_la_livraison_demande_de_verifier_le_stock(): void
    {
        $repair  = $this->creerAppareilAbandonne();
        $article = $this->mettreEnVenteEtTrouverArticle($repair);
        $article->delete();

        $this->livrer($repair)->assertSessionHas('success', fn($m) => str_contains($m, 'Vérifiez'));
        $this->assertSame('Livré', $repair->fresh()->statut_reparation);
    }

    public function test_un_appareil_en_vente_ne_peut_etre_ni_annule_ni_supprime(): void
    {
        $repair  = $this->creerAppareilAbandonne();
        $article = $this->mettreEnVenteEtTrouverArticle($repair);

        $this->annuler($repair)->assertSessionHas('error');
        $this->delete(route('reparations.destroy', $repair->id))->assertSessionHas('error');

        $this->assertSame('Terminé', $repair->fresh()?->statut_reparation);
        $this->assertSame(3, Stock::where('nom', 'Écran')->firstOrFail()->quantite);
        $this->assertSame(1, $article->fresh()->quantite);
    }

    public function test_double_clic_sur_livrer_ne_sort_l_appareil_du_stock_qu_une_fois(): void
    {
        $repair  = $this->creerAppareilAbandonne();
        $article = $this->mettreEnVenteEtTrouverArticle($repair);
        $article->update(['quantite' => 2]); // un deuxième appareil identique ajouté par le patron
        $enRetard = $repair->fresh();

        $this->livrer($repair)->assertSessionHas('success');
        try {
            app(\App\Services\RepairService::class)->livrer($enRetard, ['statut_reparation' => 'Livré']);
            $this->fail('La deuxième livraison devait être refusée.');
        } catch (\DomainException) {
        }

        $this->assertSame(1, $article->fresh()->quantite);
    }

    // ── SMS au client ───────────────────────────────────────────────────────

    /** Active les SMS de la boutique et remplace l'opérateur par un faux : rien ne part vraiment. */
    private function activerSms(?\Carbon\Carbon $activeLe = null): void
    {
        config(['queue.default' => 'sync']);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake([
            'api.orange.com/oauth/*'        => \Illuminate\Support\Facades\Http::response(['access_token' => 'jeton', 'expires_in' => '3600']),
            'api.orange.com/smsmessaging/*' => \Illuminate\Support\Facades\Http::response([], 201),
        ]);
        \App\Models\Settings::updateOrCreate(['shopId' => $this->shop->id], [
            'companyInfo' => [], 'warranty' => [],
            'sms_config' => ['enabled' => true, 'client_id' => 'id', 'client_secret' => \Illuminate\Support\Facades\Crypt::encryptString('secret'), 'active_le' => $activeLe?->toDateTimeString()],
        ]);
    }

    /** Les SMS remis à Orange (les demandes de jeton ne comptent pas). */
    private function smsRemis()
    {
        return \Illuminate\Support\Facades\Http::recorded(fn($r) => str_contains($r->url(), '/smsmessaging/'))
            ->map(fn($r) => $r[0]['outboundSMSMessageRequest'])->values();
    }

    /** Textes des SMS envoyés au client. */
    private function smsEnvoyes(): array
    {
        return $this->smsRemis()
            ->each(fn($sms) => $this->assertSame('tel:+2250700000001', $sms['address']))
            ->map(fn($sms) => $sms['outboundSMSTextMessage']['message'])->all();
    }

    public static function formulairesDeStatut(): array
    {
        return ['liste et fiche' => ['reparations.update'], 'diagnostic' => ['reparations.diagnostic']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('formulairesDeStatut')]
    public function test_le_client_recoit_un_sms_quand_l_appareil_est_pret_pour_retrait(string $formulaire): void
    {
        $this->activerSms();
        $this->ouvrirCaisse();
        $repair  = $this->creerReparation($this->creerStock());
        $adresse = route($formulaire, $repair->id);

        $this->put($adresse, ['statut_reparation' => 'Prêt pour retrait'])->assertSessionHas('success');

        $sms = $this->smsEnvoyes();
        $this->assertCount(1, $sms);
        $this->assertStringContainsString($repair->numeroReparation, $sms[0]);
        $this->assertStringContainsString('vous attend', $sms[0]);
        $this->assertDatabaseHas('notifications', ['type' => 'reparation_prete', 'entity_id' => $repair->id]);

        // Enregistrer à nouveau la fiche, sans changer le statut, ne renvoie rien.
        $this->put($adresse, ['statut_reparation' => 'Prêt pour retrait'])->assertSessionHas('success');
        $this->assertCount(1, $this->smsEnvoyes());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('formulairesDeStatut')]
    public function test_le_client_recoit_un_sms_quand_la_reparation_est_terminee(string $formulaire): void
    {
        $this->activerSms();
        $this->ouvrirCaisse();
        $repair = $this->creerReparation($this->creerStock());

        $this->put(route($formulaire, $repair->id), ['statut_reparation' => 'Terminé'])->assertSessionHas('success');

        $sms = $this->smsEnvoyes();
        $this->assertCount(1, $sms);
        $this->assertStringContainsString('est terminée', $sms[0]);
    }

    public function test_pas_de_sms_de_retrait_pour_un_appareil_mis_en_vente(): void
    {
        $this->activerSms();
        $repair = $this->creerAppareilAbandonne();
        $this->mettreEnVenteEtTrouverArticle($repair);

        $this->put(route('reparations.update', $repair->id), ['statut_reparation' => 'Prêt pour retrait'])->assertSessionHas('success');

        $this->assertSame([], $this->smsEnvoyes());
    }

    // ── Appareils « Prêt pour retrait » non récupérés ───────────────────────

    /** Passée directement de « En cours » à « Prêt pour retrait » il y a quelques jours. */
    private function creerAppareilPret(int $ilYaJours): Repair
    {
        $this->ouvrirCaisse();
        $repair = $this->creerReparation($this->creerStock());
        $repair->update([
            'date_creation' => now()->subDays(100), 'statut_reparation' => 'Prêt pour retrait',
            'date_pret_retrait' => now()->subDays($ilYaJours),
        ]);

        return $repair;
    }

    public function test_un_appareil_pret_non_recupere_est_relance_et_liste(): void
    {
        $this->activerSms();
        $repair = $this->creerAppareilPret(ilYaJours: 40);
        // Un PDF est illisible pour un test : on renvoie la page qui sert à le fabriquer.
        $this->app->bind('dompdf.wrapper', fn() => new class {
            private string $html = '';
            public function loadView($vue, $donnees = []) { $this->html = view($vue, $donnees)->render(); return $this; }
            public function setPaper(...$x) { return $this; }
            public function download(...$x) { return response($this->html); }
        });

        foreach (['relances.index', 'relances.export.pdf', 'abandons.index', 'abandons.export.pdf'] as $page) {
            $html = $this->get(route($page))->assertOk()->assertSee($repair->numeroReparation)
                ->assertSee($repair->date_pret_retrait->format('d/m/Y'))->getContent();
            $this->assertMatchesRegularExpression('/>\s*40( j)?\s*</', $html, "$page : jours d'attente faux.");
        }

        $this->artisan('app:envoyer-relances')->assertSuccessful();
        $this->post(route('relances.relancer', $repair->id))->assertSessionHas('success');
        $this->assertCount(2, $this->smsEnvoyes());
        $this->assertSame(2, $repair->fresh()->relance_count);

        $this->loginAs($this->patron, $this->shop);
        $this->mettreEnVente($repair)->assertSessionHas('success');
    }

    public function test_sans_sms_actifs_aucune_relance_n_est_annoncee_ni_comptee(): void
    {
        $repair = $this->creerAppareilPret(ilYaJours: 40);

        // Aucun réglage, réglages désactivés, puis « activés » sans identifiants.
        foreach ([null, ['enabled' => false, 'client_id' => 'id'], ['enabled' => true]] as $reglage) {
            \App\Models\Settings::updateOrCreate(['shopId' => $this->shop->id], ['companyInfo' => [], 'warranty' => [], 'sms_config' => $reglage]);

            $this->get(route('relances.index'))->assertOk()->assertSee($repair->numeroReparation)
                ->assertSee('Prévenez vos clients')->assertDontSee(route('relances.relancer', $repair->id))
                ->assertDontSee('envoyées chaque matin');
            $this->post(route('relances.relancer', $repair->id))->assertSessionHas('error')->assertSessionMissing('success');
            $this->artisan('app:envoyer-relances')->assertSuccessful();

            $this->assertSame(0, $repair->fresh()->relance_count);
            $this->assertNull($repair->fresh()->derniere_relance);
        }

        // Une fois les SMS activés, l'appareil n'a pas perdu ses relances.
        $this->activerSms();
        $this->get(route('relances.index'))->assertSee(route('relances.relancer', $repair->id))->assertDontSee('Prévenez vos clients');
        $this->artisan('app:envoyer-relances')->assertSuccessful();
        $this->assertCount(1, $this->smsEnvoyes());
        $this->assertSame(1, $repair->fresh()->relance_count);
    }

    public function test_le_bouton_whatsapp_ouvre_le_message_deja_ecrit(): void
    {
        $repair = $this->creerAppareilPret(ilYaJours: 40);
        $pages  = [route('relances.index'), route('reparations.show', $repair->id)];
        $lien   = function (string $page): ?string {
            preg_match('#https://wa\.me/[^"]+#', $this->get($page)->assertOk()->getContent(), $m);

            return $m ? rawurldecode(html_entity_decode($m[0])) : null;
        };

        foreach ($pages as $page) {
            $this->assertSame(
                "https://wa.me/2250700000001?text=Bonjour, votre appareil Samsung A50 (réparation N° {$repair->numeroReparation}) est prêt. "
                . 'Vous pouvez venir le récupérer. Merci. — Boutique Test',
                $lien($page),
            );
        }

        // Numéro que WhatsApp ne reconnaîtrait pas, appareil mis en vente ou déjà rendu : pas de bouton.
        $repair->client->update(['telephone' => '07000001']);
        $this->assertSame([null, null], array_map($lien, $pages));
        $repair->client->update(['telephone' => '0700000001']);
        $repair->update(['mis_en_vente' => true]);
        $this->assertNull($lien($pages[1]));
        $repair->update(['mis_en_vente' => false, 'statut_reparation' => 'Livré', 'date_retrait' => now()]);
        $this->assertNull($lien($pages[1]));
    }

    public function test_le_numero_est_envoye_au_format_international(): void
    {
        $this->activerSms();
        $attendus = [
            '0700000001' => '+2250700000001', '07 00-00.00 01' => '+2250700000001', '2250700000001' => '+2250700000001',
            '+225 07 00 00 00 01' => '+2250700000001', '002250700000001' => '+2250700000001',
            '+33612345678' => '+33612345678', '0033612345678' => '+33612345678',
            '07000001' => '07000001', // ancien numéro à 8 chiffres : on ne devine pas
        ];
        foreach (array_keys($attendus) as $numero) {
            app(\App\Services\SmsService::class)->envoyerPretPourRetrait((string) $numero, 'REP-1', $this->shop->id);
        }

        $this->assertSame(array_map(fn($n) => "tel:$n", array_values($attendus)), $this->smsRemis()->pluck('address')->all());
    }

    public function test_activer_les_sms_n_envoie_pas_de_relance_pour_les_anciens_appareils(): void
    {
        $this->activerSms(now());
        $ancien = $this->creerAppareilPret(ilYaJours: 40);

        $this->artisan('app:envoyer-relances')->assertSuccessful();
        $this->assertSame([], $this->smsEnvoyes());
        $this->assertSame(0, $ancien->fresh()->relance_count);

        // Un appareil prêt après l'activation est relancé au bout de 7 jours.
        $ancien->update(['date_pret_retrait' => now()->addDay()]);
        $this->travel(9)->days();
        $this->artisan('app:envoyer-relances')->assertSuccessful();
        $this->assertCount(1, $this->smsEnvoyes());
    }

    public function test_les_relances_comptent_a_partir_du_jour_ou_l_appareil_est_pret(): void
    {
        $this->activerSms();
        $repair = $this->creerAppareilPret(ilYaJours: 3);
        $repair->update(['date_terminee' => now()->subDays(60)]);

        $this->artisan('app:envoyer-relances')->assertSuccessful();
        $this->assertSame([], $this->smsEnvoyes());

        $this->travel(5)->days();
        $this->artisan('app:envoyer-relances')->assertSuccessful();
        $this->assertCount(1, $this->smsEnvoyes());
    }

    public function test_repasser_a_pret_pour_retrait_remet_les_relances_a_zero(): void
    {
        $this->ouvrirCaisse();
        $repair = $this->creerReparation($this->creerStock());
        $repair->update(['relance_count' => 2, 'derniere_relance' => now()->subDay()]);

        $this->put(route('reparations.update', $repair->id), ['statut_reparation' => 'Prêt pour retrait'])->assertSessionHas('success');

        $this->assertSame(0, $repair->fresh()->relance_count);
        $this->assertNull($repair->fresh()->derniere_relance);
    }

    public function test_pas_de_relance_automatique_sans_date_connue(): void
    {
        $this->activerSms();
        $repair = $this->creerAppareilPret(ilYaJours: 40);
        $repair->update(['date_pret_retrait' => null]);

        $this->artisan('app:envoyer-relances')->assertSuccessful();

        $this->assertSame([], $this->smsEnvoyes());
        $this->get(route('abandons.index'))->assertOk()->assertSee($repair->numeroReparation);
    }
}
