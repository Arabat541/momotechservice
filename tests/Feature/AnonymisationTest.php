<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\CreditTransaction;
use App\Models\Notification;
use App\Models\PendingSale;
use App\Models\Repair;
use App\Models\RepairPayment;
use App\Models\RepairPhoto;
use App\Models\Revendeur;
use App\Models\Sale;
use App\Models\SAV;
use App\Models\Shop;
use App\Models\Stock;
use App\Models\User;
use App\Models\Warranty;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Effacement des données personnelles d'un client, à sa demande. */
class AnonymisationTest extends TestCase
{
    private const NOM       = 'Koffi Zadi';
    private const TELEPHONE = '0700112233';

    private User $patron;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        // Le filtre par boutique est coupé en console, donc pendant les tests : on l'active ici.
        (function () { $this->isRunningInConsole = false; })->call($this->app);
        $this->patron = User::create([
            'email' => 'patron@anonyme.test', 'password' => Hash::make('password'),
            'nom' => 'Patron', 'prenom' => 'Test', 'role' => 'patron',
        ]);
        $this->shop = Shop::create(['nom' => 'Boutique', 'createdBy' => $this->patron->id]);
    }

    private function anonymiser(string $telephone = self::TELEPHONE, ?Shop $shop = null)
    {
        return $this->withSession([
            'user_id' => $this->patron->id, 'user_role' => 'patron', 'current_shop_id' => $shop?->id,
        ])->from('/dashboard/clients')->post(route('rgpd.anonymize'), ['telephone' => $telephone]);
    }

    private function creerReparation(array $attributs = []): Repair
    {
        return Repair::create($attributs + [
            'shopId' => $this->shop->id, 'numeroReparation' => uniqid('REP-'), 'type_reparation' => 'place',
            'client_nom' => self::NOM, 'client_telephone' => self::TELEPHONE, 'appareil_marque_modele' => 'Samsung A50',
            'pannes_services' => [], 'pieces_rechange_utilisees' => [], 'total_reparation' => 5000, 'montant_paye' => 5000,
            'reste_a_payer' => 0, 'etat_paiement' => 'Soldé', 'statut_reparation' => 'Livré',
            'date_creation' => now(), 'date_retrait' => now(), 'userId' => $this->patron->id,
        ]);
    }

    private function creerClient(array $attributs = []): Client
    {
        return Client::create($attributs + [
            'shopId' => $this->shop->id, 'nom' => self::NOM, 'telephone' => self::TELEPHONE, 'type' => 'revendeur',
            'nom_boutique' => 'Zadi Phone', 'credit_limite' => 100000, 'solde_credit' => 0,
        ]);
    }

    private function creerSav(array $attributs = []): SAV
    {
        return SAV::create($attributs + [
            'shopId' => $this->shop->id, 'numeroSAV' => uniqid('SAV-'), 'client_nom' => self::NOM,
            'client_telephone' => self::TELEPHONE, 'appareil_marque_modele' => 'Samsung A50',
            'description_probleme' => 'Rappeler Koffi Zadi', 'statut' => 'Résolu', 'decision' => 'Échange',
            'notes' => 'Tel 0700112233', 'date_creation' => now(), 'userId' => $this->patron->id,
        ]);
    }

    /** Un client avec un enregistrement dans chaque table qui peut garder son nom ou son numéro. */
    private function creerClientComplet(): Client
    {
        $qui    = $this->patron->id;
        $client = $this->creerClient();
        $stock  = Stock::create([
            'shopId' => $this->shop->id, 'nom' => 'Coque', 'categorie' => 'accessoire',
            'quantite' => 5, 'prixAchat' => 500, 'prixVente' => 1000,
        ]);
        $vente = Sale::create([
            'shopId' => $this->shop->id, 'stockId' => $stock->id, 'nom' => 'Coque', 'client' => self::NOM, 'client_id' => $client->id,
            'quantite' => 1, 'prixVente' => 1000, 'total' => 1000, 'montant_paye' => 1000, 'statut' => 'soldee', 'date' => now(),
        ]);
        $repair = $this->creerReparation(['client_id' => $client->id, 'notes_technicien' => 'Code donné par koffi zadi']);
        // Autre numéro, mais relié à la même fiche client.
        $this->creerReparation(['client_id' => $client->id, 'client_telephone' => '0500000000']);
        RepairPayment::create([
            'repair_id' => $repair->id, 'montant' => 5000, 'moyen' => 'especes', 'notes' => 'Payé par Koffi Zadi', 'created_by' => $qui,
        ]);
        RepairPhoto::create(['repair_id' => $repair->id, 'chemin' => 'photo.jpg', 'legende' => 'Tel de Koffi Zadi', 'type' => 'avant']);
        $this->creerSav(['repairId' => $repair->id]);
        Revendeur::create(['client_id' => $client->id, 'notes_internes' => 'Habite Cocody']);
        CreditTransaction::create([
            'client_id' => $client->id, 'shopId' => $this->shop->id, 'montant' => 1000, 'type' => 'dette',
            'solde_apres' => 1000, 'notes' => 'Koffi Zadi — avoir vente', 'created_by' => $qui,
        ]);
        PendingSale::create([
            'shopId' => $this->shop->id, 'client_id' => $client->id, 'created_by' => $qui,
            'mode_paiement' => 'comptant', 'statut' => 'annule', 'notes' => 'Koffi Zadi passe demain',
        ]);
        Warranty::create([
            'sale_id' => $vente->id, 'client_id' => $client->id, 'shopId' => $this->shop->id, 'designation' => 'Coque',
            'duree_jours' => 30, 'date_debut' => now(), 'date_expiration' => now()->addDays(30),
            'notes' => 'Appeler 0700112233', 'created_by' => $qui,
        ]);
        foreach (['Repair' => $repair->id, 'Client' => $client->id] as $type => $id) {
            Notification::create([
                'type' => 'reparation_prete', 'titre' => 'Réparation prête : ' . self::NOM, 'message' => 'Prêt',
                'shop_id' => $this->shop->id, 'role_cible' => 'all', 'entity_type' => $type, 'entity_id' => $id,
            ]);
        }

        return $client;
    }

    /** Tables où le nom ou le numéro du client apparaît encore : toute la base est relue. */
    private function tablesQuiGardentUneTrace(): array
    {
        $traces = [];
        foreach (array_map(fn($t) => head((array) $t), DB::select('SHOW TABLES')) as $table) {
            $contenu = json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE);
            if (preg_match('/Koffi|Zadi|0700112233|07 00 11 22 33|0500000000|Cocody/i', $contenu)) {
                $traces[] = $table;
            }
        }

        return $traces;
    }

    public function test_aucune_trace_du_client_ne_reste_dans_la_base(): void
    {
        $client = $this->creerClientComplet();
        $this->assertGreaterThanOrEqual(10, count($this->tablesQuiGardentUneTrace()));

        $this->anonymiser(shop: $this->shop)->assertSessionHas('success');

        $this->assertSame([], $this->tablesQuiGardentUneTrace());
        // La comptabilité et le texte utile restent.
        $this->assertEquals(1000, Sale::where('client_id', $client->id)->sum('total'));
        $this->assertEquals(10000, Repair::where('client_id', $client->id)->sum('total_reparation'));
        $this->assertStringContainsString('avoir vente', CreditTransaction::where('client_id', $client->id)->value('notes'));
    }

    public function test_le_numero_est_reconnu_meme_ecrit_autrement(): void
    {
        $repair = $this->creerReparation(['client_telephone' => '07 00 11 22 33']);

        $this->anonymiser('+225 0700112233', $this->shop)->assertSessionHas('success');

        $this->assertSame('CLIENT ANONYMISÉ', $repair->fresh()->client_nom);
    }

    public function test_sans_boutique_choisie_toutes_les_boutiques_sont_traitees(): void
    {
        $autre = Shop::create(['nom' => 'Autre', 'createdBy' => $this->patron->id]);
        $this->creerClient();
        $this->creerClient(['shopId' => $autre->id]);

        $this->anonymiser()->assertSessionHas('success');

        $this->assertSame([], $this->tablesQuiGardentUneTrace());
    }

    public function test_les_autres_clients_et_les_autres_boutiques_ne_changent_pas(): void
    {
        $autre  = Shop::create(['nom' => 'Autre', 'createdBy' => $this->patron->id]);
        $ailleurs = $this->creerClient(['shopId' => $autre->id]);
        $voisin   = $this->creerClient(['nom' => 'Awa', 'telephone' => '0700112234']);
        $repair   = $this->creerReparation(['client_nom' => 'Awa', 'client_telephone' => '0700112234']);
        $this->creerClient();

        $this->anonymiser(shop: $this->shop)->assertSessionHas('success');

        $this->assertSame(self::NOM, $ailleurs->fresh()->nom);
        $this->assertSame('Awa', $voisin->fresh()->nom);
        $this->assertSame('Awa', $repair->fresh()->client_nom);
    }

    public function test_un_numero_inconnu_le_dit_au_lieu_d_annoncer_un_succes(): void
    {
        $this->anonymiser('0799999999', $this->shop)->assertSessionHas('error')->assertSessionMissing('success');
        $this->anonymiser('abc', $this->shop)->assertSessionHasErrors(['telephone' => 'Ce numéro de téléphone n\'est pas valide.']);
        $this->anonymiser('- - - - -', $this->shop)->assertSessionHas('error')->assertSessionMissing('success');
    }

    public function test_refuse_tant_que_le_client_doit_de_l_argent_ou_a_un_appareil_en_boutique(): void
    {
        $cas = [
            'dette'             => fn() => $this->creerClient(['solde_credit' => 2000]),
            'appareil en cours' => fn() => $this->creerReparation(['statut_reparation' => 'En cours', 'date_retrait' => null]),
            'livrée non payée'  => fn() => $this->creerReparation(['reste_a_payer' => 1000]),
            'SAV ouvert'        => fn() => $this->creerSav(['statut' => 'En cours']),
        ];
        foreach ($cas as $nom => $creer) {
            $bloquant = $creer();
            $livree   = $this->creerReparation();

            $this->anonymiser(shop: $this->shop)->assertSessionHas('error')->assertSessionMissing('success');

            $this->assertSame(self::NOM, $livree->fresh()->client_nom, "$nom : effacement partiel.");
            $bloquant->delete();
        }

        // Un appareil abandonné puis vendu ne sera jamais livré : il ne bloque pas.
        $this->creerReparation(['statut_reparation' => 'Terminé', 'date_retrait' => null, 'reste_a_payer' => 5000, 'mis_en_vente' => true]);
        $this->anonymiser(shop: $this->shop)->assertSessionHas('success');
    }

    public function test_seul_le_patron_voit_le_bouton_et_il_demande_confirmation(): void
    {
        $this->creerClient();
        $adresse = 'action="' . route('rgpd.anonymize') . '"';

        $this->withSession(['user_id' => $this->patron->id, 'user_role' => 'patron', 'current_shop_id' => $this->shop->id]);
        $html = $this->get(route('clients.index'))->assertOk()->assertSee($adresse, false)->getContent();
        $formulaire = substr($html, strpos($html, $adresse));
        $formulaire = substr($formulaire, 0, strpos($formulaire, '</form>'));
        $this->assertStringContainsString('confirm(', $formulaire);
        $this->assertStringContainsString('name="telephone"', $formulaire);
        $this->assertStringContainsString('dans cette boutique', $formulaire);

        $this->withSession(['current_shop_id' => null])->get(route('clients.index'))->assertSee('dans toutes les boutiques');

        $caissiere = User::create([
            'email' => 'caissiere@anonyme.test', 'password' => Hash::make('password'),
            'nom' => 'Caisse', 'prenom' => 'Test', 'role' => 'caissiere',
        ]);
        $caissiere->shops()->attach($this->shop->id);
        $this->withSession(['user_id' => $caissiere->id, 'user_role' => 'caissiere', 'current_shop_id' => $this->shop->id]);
        $this->get(route('clients.index'))->assertOk()->assertDontSee($adresse, false);
        $this->post(route('rgpd.anonymize'), ['telephone' => self::TELEPHONE])->assertForbidden();
        $this->assertSame(1, Client::where('nom', self::NOM)->count());
    }
}
