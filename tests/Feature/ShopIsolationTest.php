<?php

namespace Tests\Feature;

use App\Models\CashSession;
use App\Models\Client;
use App\Models\CreditTransaction;
use App\Models\DeviceModel;
use App\Models\InventorySession;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\PendingSale;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\Repair;
use App\Models\RepairPhoto;
use App\Models\Sale;
use App\Models\SAV;
use App\Models\Shop;
use App\Models\Stock;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warranty;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Deux boutiques : la caissière de l'une ne doit ni voir ni modifier les données de l'autre.
 * Les pages sont lues dans la liste des routes : une nouvelle page est donc vérifiée d'office.
 */
class ShopIsolationTest extends TestCase
{
    private const SECRET  = 'VOISINSECRET';
    private const MONTANT = 7654321;

    private User $patron;
    private Shop $ici;
    private Shop $voisine;
    private User $caissiere;
    private User $caissiereVoisine;
    /** Données de la boutique voisine, par nom. */
    private array $v;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        // Le filtre par boutique est coupé en console, donc pendant les tests : on l'active ici.
        (function () { $this->isRunningInConsole = false; })->call($this->app);
        // Un PDF est illisible pour un test : on renvoie la page qui sert à le fabriquer.
        $this->app->bind('dompdf.wrapper', fn() => new class {
            private string $html = '';
            public function loadView($vue, $donnees = []) { $this->html = view($vue, $donnees)->render(); return $this; }
            public function setPaper(...$x) { return $this; }
            public function download(...$x) { return response($this->html); }
            public function stream(...$x) { return response($this->html); }
        });

        $this->patron           = $this->creerUtilisateur('patron');
        $this->ici              = Shop::create(['nom' => 'Boutique ici', 'createdBy' => $this->patron->id]);
        $this->voisine          = Shop::create(['nom' => self::SECRET, 'createdBy' => $this->patron->id]);
        $this->caissiere        = $this->creerUtilisateur('caissiere', $this->ici);
        $this->caissiereVoisine = $this->creerUtilisateur('caissiere', $this->voisine);
        $this->ouvrirCaisse($this->ici, $this->caissiere);
        $this->v = $this->remplirBoutiqueVoisine();
    }

    private function creerUtilisateur(string $role, ?Shop $shop = null): User
    {
        $user = User::create([
            'email' => uniqid($role) . '@isolation.test', 'password' => Hash::make('password'),
            'nom' => 'Nom', 'prenom' => 'Prenom', 'role' => $role,
        ]);
        if ($shop) {
            $user->shops()->attach($shop->id);
        }

        return $user;
    }

    private function ouvrirCaisse(Shop $shop, User $user, float $montant = 0): CashSession
    {
        return CashSession::create([
            'shopId' => $shop->id, 'userId' => $user->id, 'date' => now()->toDateString(),
            'montant_ouverture' => $montant, 'statut' => 'ouverte',
        ]);
    }

    private function creerStock(Shop $shop, string $nom, float $prix): Stock
    {
        return Stock::create([
            'shopId' => $shop->id, 'nom' => $nom, 'categorie' => 'piece_detachee',
            'quantite' => 10, 'prixAchat' => $prix, 'prixVente' => $prix,
        ]);
    }

    private function creerVente(Stock $stock, array $attributs = []): Sale
    {
        return Sale::create($attributs + [
            'shopId' => $stock->shopId, 'stockId' => $stock->id, 'nom' => $stock->nom, 'client' => $stock->nom,
            'quantite' => 1, 'prixVente' => $stock->prixVente, 'total' => $stock->prixVente,
            'montant_paye' => $stock->prixVente, 'statut' => 'soldee', 'date' => now(),
        ]);
    }

    private function remplirBoutiqueVoisine(): array
    {
        [$shop, $s, $m, $qui] = [$this->voisine->id, self::SECRET, self::MONTANT, $this->caissiereVoisine->id];

        $stock  = $this->creerStock($this->voisine, $s, $m);
        $client = Client::create([
            'shopId' => $shop, 'nom' => $s, 'telephone' => '0799999999', 'type' => 'revendeur',
            'nom_boutique' => $s, 'credit_limite' => $m * 10, 'solde_credit' => $m,
        ]);
        $caisse = $this->ouvrirCaisse($this->voisine, $this->caissiereVoisine, $m);
        $repair = Repair::create([
            'shopId' => $shop, 'numeroReparation' => "REP-$s", 'type_reparation' => 'place', 'client_id' => $client->id,
            'client_nom' => $s, 'client_telephone' => '0799999999', 'appareil_marque_modele' => $s,
            'pannes_services' => [['description' => $s, 'montant' => 0]],
            'pieces_rechange_utilisees' => [[
                'stockId' => $stock->id, 'nom' => $s, 'quantiteUtilisee' => 1, 'prixVente' => $m, 'prixAchat' => $m,
            ]],
            'total_reparation' => $m, 'montant_paye' => 0, 'reste_a_payer' => $m, 'etat_paiement' => 'Non soldé',
            'statut_reparation' => 'Terminé', 'date_creation' => now()->subDays(60), 'date_terminee' => now()->subDays(60),
            'date_mise_en_reparation' => now()->subDays(60), 'userId' => $qui, 'cash_session_id' => $caisse->id,
        ]);
        // Réparation du jour, soldée : sans elle, la marge et le rapport des réparations seraient vides.
        $repair->replicate()->fill([
            'numeroReparation' => "REP2-$s", 'date_creation' => now(), 'montant_paye' => $m, 'reste_a_payer' => 0,
            'etat_paiement' => 'Soldé',
        ])->save();
        $vente = $this->creerVente($stock, ['client_id' => $client->id, 'cash_session_id' => $caisse->id]);
        CreditTransaction::create([
            'client_id' => $client->id, 'shopId' => $shop, 'montant' => $m, 'type' => 'dette',
            'solde_apres' => $m, 'notes' => $s, 'created_by' => $qui,
        ]);
        $attente = PendingSale::create([
            'shopId' => $shop, 'client_id' => $client->id, 'created_by' => $qui,
            'mode_paiement' => 'comptant', 'statut' => 'en_attente', 'notes' => $s,
        ]);
        $ligne = $attente->lines()->create([
            'stock_id' => $stock->id, 'stock_nom' => $s, 'quantite' => 1, 'prix_unitaire' => $m,
        ]);
        $transfert = StockTransfer::create([
            'id' => uniqid('tr'), 'numero' => "TR-$s", 'statut' => 'en_attente_envoi', 'shop_from_id' => $shop, 'created_by' => $this->patron->id, 'notes' => $s,
            'shop_to_id' => Shop::create(['nom' => 'Boutique tierce', 'createdBy' => $this->patron->id])->id,
        ]);
        $transfert->lines()->create(['stock_id' => $stock->id, 'quantite' => 1]);
        $fournisseur = Supplier::create(['shopId' => $shop, 'nom' => $s, 'telephone' => '0799999999']);
        $achat = ['shopId' => $shop, 'supplier_id' => $fournisseur->id, 'montant_total' => $m, 'notes' => $s, 'created_by' => $this->patron->id];
        $inventaire = InventorySession::create(['shopId' => $shop, 'created_by' => $this->patron->id, 'statut' => 'en_cours', 'notes' => $s]);
        $inventaire->lines()->create(['stock_id' => $stock->id, 'quantite_theorique' => 10, 'quantite_comptee' => 9, 'ecart' => -1]);
        Storage::disk('local')->put('repairs/photo.jpg', $s);

        return [
            'stock' => $stock, 'client' => $client, 'caisse' => $caisse, 'reparation' => $repair, 'vente' => $vente,
            'attente' => $attente, 'ligne' => $ligne, 'transfert' => $transfert,
            'fournisseur' => $fournisseur, 'inventaire' => $inventaire,
            'achat'    => PurchaseInvoice::create($achat + ['numero' => "FF-$s", 'reste_a_payer' => $m, 'date_facture' => now()]),
            'commande' => PurchaseOrder::create($achat + ['numero' => "BC-$s", 'date_commande' => now()]),
            'facture' => Invoice::create([
                'numero_facture' => "FAC-$s", 'shopId' => $shop, 'repair_id' => $repair->id, 'client_id' => $client->id,
                'cash_session_id' => $caisse->id, 'montant_estime' => $m, 'montant_final' => $m,
                'reste_a_payer' => $m, 'created_by' => $qui,
            ]),
            'sav' => SAV::create([
                'shopId' => $shop, 'numeroSAV' => "SAV-$s", 'client_nom' => $s, 'client_telephone' => '0799999999',
                'appareil_marque_modele' => $s, 'description_probleme' => $s, 'statut' => 'En attente',
                'decision' => '', 'notes' => '', 'date_creation' => now(), 'userId' => $qui,
            ]),
            'garantie' => Warranty::create([
                'sale_id' => $vente->id, 'client_id' => $client->id, 'shopId' => $shop, 'designation' => $s,
                'duree_jours' => 30, 'date_debut' => now(), 'date_expiration' => now()->addDays(30), 'created_by' => $qui,
            ]),
            'notification' => Notification::create([
                'type' => 'stock_alerte', 'titre' => $s, 'message' => $s, 'shop_id' => $shop, 'role_cible' => 'caissiere',
            ]),
            'photo'  => RepairPhoto::create(['repair_id' => $repair->id, 'chemin' => 'photo.jpg', 'legende' => $s, 'type' => 'avant']),
            'modele' => DeviceModel::create(['shopId' => $shop, 'marque' => $s, 'modele' => $s, 'type' => 'smartphone']),
        ];
    }

    private function connecter(User $user, Shop $shop): void
    {
        $this->withSession([
            'user_id' => $user->id, 'user_role' => $user->role, 'user_email' => $user->email,
            'user_nom' => $user->nom, 'user_prenom' => $user->prenom, 'current_shop_id' => $shop->id,
        ]);
    }

    /** Toutes les pages (ou actions) du tableau de bord ouvertes à ce rôle ; pour le patron, celles réservées au patron. */
    private function routes(string $role, bool $lecture, bool $avecIdentifiant): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(function ($r) use ($role, $lecture, $avecIdentifiant) {
                $caissiere = collect($r->gatherMiddleware())
                    ->filter(fn($m) => is_string($m) && str_starts_with($m, 'role:'))
                    ->every(fn($m) => str_contains($m, 'caissiere'));

                return str_starts_with($r->uri(), 'dashboard')
                    && in_array('GET', $r->methods()) === $lecture
                    && (bool) $r->parameterNames() === $avecIdentifiant
                    && $caissiere === ($role === 'caissiere');
            })
            ->all();
    }

    /** Adresse de la page pour les données de la boutique voisine. */
    private function adresse($route): string
    {
        $parNom = [
            'article' => 'vente', 'sale' => 'vente', 'clients' => 'client', 'credits' => 'client', 'caisse' => 'caisse',
            'invoices' => 'facture', 'warranties' => 'garantie', 'notifications' => 'notification', 'sav' => 'sav',
            'transfers' => 'transfert', 'pending-sales' => 'attente', 'reparations' => 'reparation',
            'repairs' => 'reparation', 'repair-photos' => 'reparation', 'qr' => 'reparation', 'relances' => 'reparation',
            'stocks' => 'stock', 'suppliers' => 'fournisseur', 'fournisseurs' => 'fournisseur', 'inventory' => 'inventaire',
            'purchase-invoices' => 'achat', 'purchase-orders' => 'commande',
        ];
        $parParametre = ['photoId' => 'photo', 'lineId' => 'ligne', 'modelId' => 'modele', 'repairId' => 'reparation'];
        $parametres   = [];
        foreach ($route->parameterNames() as $p) {
            $quoi = $parParametre[$p] ?? $parNom[strtok($route->getName(), '.')] ?? null;
            $this->assertNotNull($quoi, "Nouvelle page « {$route->getName()} » : ajouter ici la donnée voisine à essayer.");
            $parametres[$p] = $this->v[$quoi]->id;
        }

        // Ces deux pages ne montrent rien sans mot recherché.
        $parametres += match ($route->getName()) {
            'search.global'     => ['q' => self::SECRET],
            'sav.lookup-repair' => ['numero' => 'REP-' . self::SECRET],
            default             => [],
        };

        return route($route->getName(), $parametres);
    }

    private function montreLeVoisin($reponse): bool
    {
        $contenu = $reponse->baseResponse->getContent();
        if ($reponse->baseResponse instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) {
            $contenu = file_get_contents($reponse->baseResponse->getFile()->getPathname());
        }
        $contenu .= session('error') . session('success');

        return (bool) preg_match('/' . self::SECRET . '|0799999999|7.?654.?321/u', $contenu);
    }

    public function test_aucune_liste_ne_montre_les_donnees_de_l_autre_boutique(): void
    {
        $visibles = [];
        foreach ($this->routes('caissiere', lecture: true, avecIdentifiant: false) as $route) {
            $this->connecter($this->caissiereVoisine, $this->voisine);
            if ($this->montreLeVoisin($this->get($this->adresse($route)))) {
                $visibles[] = $route->getName();
            }
            $this->connecter($this->caissiere, $this->ici);
            $reponse = $this->get($this->adresse($route));
            $this->assertLessThan(400, $reponse->getStatusCode(), $route->getName());
            $this->assertFalse($this->montreLeVoisin($reponse), "{$route->getName()} montre l'autre boutique.");
        }

        // Le test ne vaut que si ces pages montrent bien les données à leur propre caissière.
        $this->assertSame([], array_diff([
            'dashboard', 'reparations.liste', 'reparations.export.pdf', 'reparations.place', 'reparations.rdv',
            'article', 'article.export.pdf', 'pending-sales.index', 'clients.index', 'clients.export.pdf',
            'caisse.index', 'credit.index', 'credits.revendeurs', 'search.global', 'notifications.index',
            'warranties.index', 'garanties.export.pdf', 'sav.index', 'sav.export.pdf', 'sav.lookup-repair',
            'abandons.index', 'abandons.export.pdf', 'relances.index', 'relances.export.pdf', 'transfers.index',
        ], $visibles), 'Pages qui ne montrent même pas leurs propres données.');
    }

    public function test_aucune_fiche_de_l_autre_boutique_ne_s_ouvre(): void
    {
        foreach ($this->routes('caissiere', lecture: true, avecIdentifiant: true) as $route) {
            $nom = $route->getName();
            $this->connecter($this->caissiereVoisine, $this->voisine);
            $attendu = str_starts_with($nom, 'invoices.') ? 302 : 200; // module factures désactivé
            $this->assertSame($attendu, $this->get($this->adresse($route))->getStatusCode(), "$nom pour sa propre boutique");

            $this->connecter($this->caissiere, $this->ici);
            $reponse = $this->get($this->adresse($route));
            $this->assertContains($reponse->getStatusCode(), $attendu === 302 ? [302] : [403, 404], $nom);
            $this->assertFalse($this->montreLeVoisin($reponse), "$nom montre l'autre boutique.");
        }
    }

    /** Le patron voit tout, mais seulement une boutique à la fois quand il en a choisi une. */
    public function test_le_patron_ne_voit_que_la_boutique_choisie(): void
    {
        $this->voisine->update(['nom' => 'Boutique voisine']); // son nom reste dans le choix des boutiques
        $listes = $fiches = [];
        foreach ($this->routes('patron', lecture: true, avecIdentifiant: false) as $route) {
            $listes[$route->getName()] = $this->adresse($route);
        }
        foreach ($this->routes('patron', lecture: true, avecIdentifiant: true) as $route) {
            if (!str_starts_with($route->getName(), 'export.')) {
                $fiches[$route->getName()] = $this->adresse($route);
            }
        }
        foreach (['credits', 'factures-fournisseurs', 'inventaires', 'transferts'] as $module) {
            $listes["export.module $module"] = route('export.module', $module);
            $listes["export.pdf $module"]    = route('export.pdf', $module);
        }

        $visibles = [];
        foreach ($listes + $fiches as $nom => $adresse) {
            $this->connecter($this->patron, $this->voisine);
            $reponse = $this->get($adresse);
            $this->assertSame(200, $reponse->getStatusCode(), "$nom pour sa propre boutique");
            if ($this->montreLeVoisin($reponse)) {
                $visibles[] = $nom;
            }
            $this->connecter($this->patron, $this->ici);
            $reponse = $this->get($adresse);
            $this->assertContains($reponse->getStatusCode(), isset($fiches[$nom]) ? [403, 404] : [200], $nom);
            // L'analytique additionne toutes les boutiques ; un transfert part de la boutique que l'on veut.
            if (in_array($nom, ['analytics.index', 'transfers.create'])) {
                continue;
            }
            $this->assertFalse($this->montreLeVoisin($reponse), "$nom montre l'autre boutique.");
        }
        // Ces pages n'affichent aucun texte ni montant de la boutique : tout le reste doit en montrer.
        $this->assertSame([], array_diff(array_keys($listes + $fiches), $visibles, [
            'parametres', 'users.export.pdf', 'suppliers.create', 'inventory.index', 'two-factor.show',
        ]), 'Pages qui ne montrent même pas leurs propres données.');
    }

    public function test_un_achat_refuse_le_fournisseur_et_l_article_d_une_autre_boutique(): void
    {
        $stock       = $this->creerStock($this->ici, 'Écran', 5000);
        $fournisseur = Supplier::create(['shopId' => $this->ici->id, 'nom' => 'Fournisseur']);
        $this->connecter($this->patron, $this->ici);

        foreach (['purchase-invoices', 'purchase-orders'] as $page) {
            $envoyer = fn($idFournisseur, $idStock) => $this->post(route("$page.store"), [
                'supplier_id' => $idFournisseur, 'date_facture' => '2026-12-17', 'date_commande' => '2026-12-17',
                'lignes' => [['designation' => 'Écran', 'quantite' => 1, 'prix_unitaire' => 100, 'quantite_commandee' => 1, 'stock_id' => $idStock]],
            ]);
            $envoyer($this->v['fournisseur']->id, $stock->id)->assertSessionHasErrors('supplier_id');
            $envoyer($fournisseur->id, $this->v['stock']->id)->assertSessionHasErrors('lignes.0.stock_id');
            $envoyer($fournisseur->id, $stock->id)->assertSessionHasNoErrors();
        }
        $this->assertSame(1, PurchaseInvoice::where('shopId', $this->ici->id)->count());
        $this->assertSame(1, PurchaseOrder::where('shopId', $this->ici->id)->count());
    }

    /** Contenu des tables, limité à la boutique voisine quand la table connaît la boutique. */
    private function etatVoisin(): array
    {
        $etat = [];
        foreach ([
            'clients', 'credit_transactions', 'repairs', 'repair_payments', 'repair_photos', 'stocks', 'Sale', 'savs',
            'warranties', 'notifications', 'stock_transfers', 'pending_sales', 'pending_sale_lines', 'invoices',
            'cash_sessions', 'cash_refunds',
        ] as $table) {
            $etat[$table] = DB::table($table)
                ->when(Schema::hasColumn($table, 'shopId'), fn($q) => $q->where('shopId', $this->voisine->id))
                ->orderBy('id')->get()->map(fn($l) => (array) $l)->all();
        }

        return $etat;
    }

    public function test_aucune_action_ne_touche_l_autre_boutique(): void
    {
        $avant = $this->etatVoisin();
        $this->connecter($this->caissiere, $this->ici);
        $donnees = [
            'lignes' => [['moyen' => 'especes', 'montant' => 100]], 'montant' => 100, 'acompte' => 0,
            'montant_fermeture_reel' => 0, 'notes' => 'essai', 'statut' => 'Résolu', 'stock_id' => $this->v['stock']->id,
            'quantite' => 1, 'prixVente' => 1, 'mode_paiement' => 'comptant', 'montant_paye' => 1, 'date' => '2026-12-17',
            'nom' => 'Essai', 'telephone' => '0700000000', 'statut_reparation' => 'En cours',
        ];

        foreach ($this->routes('caissiere', lecture: false, avecIdentifiant: true) as $route) {
            $reponse = $this->call($route->methods()[0], $this->adresse($route), $donnees);
            $this->assertContains($reponse->getStatusCode(), [403, 404], $route->getName());
            $this->assertEquals($avant, $this->etatVoisin(), "{$route->getName()} a modifié l'autre boutique.");
        }
    }

    public function test_les_formulaires_refusent_les_donnees_de_l_autre_boutique(): void
    {
        $avant  = $this->etatVoisin();
        $stock  = $this->creerStock($this->ici, 'Écran', 5000);
        $vente  = $this->creerVente($stock);
        $client = Client::create(['shopId' => $this->ici->id, 'nom' => 'Client', 'telephone' => '0700000001', 'type' => 'revendeur']);
        $sale   = PendingSale::create([
            'shopId' => $this->ici->id, 'client_id' => $client->id, 'created_by' => $this->caissiere->id,
            'mode_paiement' => 'comptant', 'statut' => 'en_attente',
        ]);
        $reparation = [
            'type_reparation' => 'place', 'client_nom' => 'Client', 'client_telephone' => '0700000001',
            'appareil_marque_modele' => 'Samsung', 'piece_stock_id' => [$this->v['stock']->id], 'piece_quantite' => [1],
        ];
        $this->connecter($this->caissiere, $this->ici);

        foreach ([
            'vendre un article voisin' => ['post', route('article.vendre'), ['article_id' => $this->v['stock']->id, 'quantite' => 1]],
            'vendre à un client voisin' => ['post', route('article.vendre'), [
                'article_id' => $stock->id, 'quantite' => 1, 'mode_paiement' => 'credit', 'client_id' => $this->v['client']->id,
            ]],
            'passer une vente au compte d\'un client voisin' => ['put', route('article.update', $vente->id), [
                'quantite' => 1, 'prixVente' => 5000, 'mode_paiement' => 'credit', 'montant_paye' => 0,
                'date' => '2026-12-17', 'client_id' => $this->v['client']->id,
            ]],
            'vente en attente pour un client voisin' => ['post', route('pending-sales.store'), [
                'client_id' => $this->v['client']->id, 'mode_paiement' => 'comptant',
            ]],
            'article voisin dans une vente en attente' => ['post', route('pending-sales.add-line', $sale->id), [
                'stock_id' => $this->v['stock']->id, 'quantite' => 1,
            ]],
            'pièce voisine dans une réparation' => ['post', route('reparations.store'), $reparation],
            'garantie sur une vente voisine' => ['post', route('warranties.store'), [
                'sale_id' => $this->v['vente']->id, 'duree_jours' => 30,
            ]],
            'étiquettes des réparations voisines' => ['post', route('qr.batch'), ['ids' => [$this->v['reparation']->id]]],
            'SAV sur une réparation voisine' => ['post', route('sav.store'), [
                'client_nom' => 'Client', 'client_telephone' => '0700000001', 'appareil_marque_modele' => 'Samsung',
                'description_probleme' => 'Panne', 'numeroReparationOrigine' => 'REP-' . self::SECRET,
            ]],
            'tout marquer comme lu' => ['post', route('notifications.read-all'), []],
        ] as $essai => [$methode, $adresse, $donnees]) {
            $reponse = $this->$methode($adresse, $donnees);
            $this->assertLessThan(500, $reponse->getStatusCode(), $essai);
            $this->assertFalse($this->montreLeVoisin($reponse), "$essai : montre l'autre boutique.");
            $this->assertEquals($avant, $this->etatVoisin(), "$essai : a modifié l'autre boutique.");
        }

        $this->assertSame('comptant', $vente->fresh()->mode_paiement);
        $this->assertDatabaseMissing('savs', ['shopId' => $this->ici->id, 'client_nom' => self::SECRET]);
    }
}
