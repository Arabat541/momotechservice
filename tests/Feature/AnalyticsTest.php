<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Models\Shop;
use App\Models\Stock;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    private User $patron;
    private Shop $shop;
    private Shop $autre;

    protected function setUp(): void
    {
        parent::setUp();
        // Un 31 : reculer d'un mois depuis ce jour-là ne doit pas sauter un mois court.
        $this->travelTo('2026-05-31 12:00:00');

        $this->patron = User::create([
            'email' => 'patron@analytique.test', 'password' => Hash::make('password'),
            'nom' => 'Patron', 'prenom' => 'Test', 'role' => 'patron',
        ]);
        $this->shop  = Shop::create(['nom' => 'Boutique A', 'createdBy' => $this->patron->id]);
        $this->autre = Shop::create(['nom' => 'Boutique B', 'createdBy' => $this->patron->id]);
    }

    private function vendre(Shop $shop, string $date, float $total, string $nom = 'Coque', int $quantite = 1): void
    {
        $stock = Stock::create([
            'shopId' => $shop->id, 'nom' => $nom, 'categorie' => 'accessoire',
            'quantite' => 10, 'prixAchat' => 0, 'prixVente' => $total / $quantite,
        ]);
        Sale::create([
            'shopId' => $shop->id, 'stockId' => $stock->id, 'nom' => $nom, 'client' => 'Client', 'quantite' => $quantite,
            'prixVente' => $total / $quantite, 'total' => $total, 'montant_paye' => $total,
            'statut' => 'soldee', 'date' => $date,
        ]);
    }

    private function page(?Shop $shop, string $periode = 'mois'): TestResponse
    {
        return $this->withSession([
            'user_id' => $this->patron->id, 'user_role' => 'patron', 'user_email' => $this->patron->email,
            'user_nom' => 'Patron', 'user_prenom' => 'Test', 'current_shop_id' => $shop?->id,
        ])->get(route('analytics.index', ['periode' => $periode]))->assertOk();
    }

    public function test_les_chiffres_suivent_la_boutique_choisie(): void
    {
        $this->vendre($this->shop, '2026-05-10', 1000);
        $this->vendre($this->autre, '2026-05-10', 500);

        $this->assertEquals(1000, $this->page($this->shop)->viewData('caVentes'));
        $this->assertEquals(500, $this->page($this->autre)->viewData('caVentes'));
        $this->assertEquals(1500, $this->page(null)->viewData('caVentes'), 'Toutes les boutiques');
    }

    public function test_ce_mois_ci_ne_compte_que_le_mois_en_cours(): void
    {
        $this->vendre($this->shop, '2026-04-30', 1000);
        $this->vendre($this->shop, '2026-05-01', 200);
        $this->vendre($this->shop, '2026-05-31', 30);

        $this->assertEquals(230, $this->page($this->shop)->viewData('caVentes'));
        $this->assertEquals(1230, $this->page($this->shop, 'trimestre')->viewData('caVentes'));
    }

    public function test_le_graphique_montre_douze_mois_differents_meme_un_31(): void
    {
        $this->vendre($this->shop, '2026-04-15', 1000);

        $mois = collect($this->page($this->shop)->viewData('caParMois'))->pluck('total', 'mois');

        $this->assertSame([
            '2025-06', '2025-07', '2025-08', '2025-09', '2025-10', '2025-11',
            '2025-12', '2026-01', '2026-02', '2026-03', '2026-04', '2026-05',
        ], $mois->keys()->all());
        $this->assertEquals(1000, $mois['2026-04']);
    }

    public function test_la_barre_des_articles_suit_la_quantite_vendue(): void
    {
        $this->vendre($this->shop, '2026-05-10', 1000, 'Coque', 10);
        $this->vendre($this->shop, '2026-05-10', 50000, 'Téléphone', 1);

        $this->page($this->shop)
            ->assertSee('width: 100%', false)
            ->assertSee('width: 10%', false)
            ->assertDontSee('width: 5000%', false);
    }
}
