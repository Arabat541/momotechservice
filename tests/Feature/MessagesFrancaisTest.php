<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Les messages affichés aux utilisateurs sont des phrases en français. */
class MessagesFrancaisTest extends TestCase
{
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $caissiere = User::create([
            'email' => 'caissiere@francais.test', 'password' => Hash::make('password'),
            'nom' => 'Caisse', 'prenom' => 'Test', 'role' => 'caissiere',
        ]);
        $this->shop = Shop::create(['nom' => 'Boutique', 'createdBy' => $caissiere->id]);
        $caissiere->shops()->attach($this->shop->id);
        $this->withSession(['user_id' => $caissiere->id, 'user_role' => 'caissiere', 'current_shop_id' => $this->shop->id]);
    }

    public function test_un_formulaire_mal_rempli_affiche_des_phrases_claires(): void
    {
        $this->from(route('clients.create'))->followingRedirects()
            ->post(route('clients.store'), ['telephone' => 'abc', 'type' => 'autre', 'credit_limite' => -5])
            ->assertOk()
            ->assertSee('Le champ « nom » est obligatoire.')
            ->assertSee('Le format du champ « téléphone » est invalide.')
            ->assertSee('La valeur choisie pour « type » est invalide.')
            ->assertSee('Le champ « limite de crédit » doit être au moins égal à 0.')
            ->assertDontSee('validation.');
    }

    public function test_les_champs_en_tableau_ont_aussi_un_nom_lisible(): void
    {
        $this->post(route('article.vendre'), ['quantite' => 0, 'lignes_moyens' => [['moyen' => 'especes', 'montant' => 0]]])
            ->assertSessionHasErrors([
                'article_id' => 'Le champ « article » est obligatoire.',
                'quantite'   => 'Le champ « quantité » doit être au moins égal à 1.',
                'lignes_moyens.0.montant' => 'Le champ « montant » doit être au moins égal à 0.01.',
            ]);
    }

    public function test_la_pagination_est_en_francais(): void
    {
        foreach (range(1, 21) as $i) {
            Client::create(['shopId' => $this->shop->id, 'nom' => "Client $i", 'telephone' => "07000000$i", 'type' => 'particulier']);
        }

        $this->get(route('clients.index'))->assertOk()->assertSee('Suivant')->assertSee('Affichage de')
            ->assertDontSee('pagination.')->assertDontSee('Showing');
    }

    /** Une mise à jour de Laravel peut ajouter des règles : elles doivent être traduites aussi. */
    public function test_toutes_les_regles_de_laravel_sont_traduites(): void
    {
        $anglais  = Arr::except(Arr::dot(require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php')), ['custom.attribute-name.rule-name', 'attributes']);
        $francais = Arr::dot(require lang_path('fr/validation.php'));

        foreach ($anglais as $cle => $texte) {
            $this->assertArrayHasKey($cle, $francais);
            preg_match_all('/:\w+/', $francais[$cle], $jetons);
            foreach ($jetons[0] as $jeton) {
                $this->assertStringContainsString($jeton, $texte, "$cle : $jeton ne serait pas remplacé.");
            }
        }
    }
}
