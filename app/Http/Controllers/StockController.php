<?php

namespace App\Http\Controllers;

use App\Models\Reapprovisionnement;
use App\Models\Shop;
use App\Models\Stock;
use App\Models\StockTransferLine;
use App\Models\Supplier;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StockController extends Controller
{
    public function __construct(private StockService $stockService) {}

    public function index(Request $request)
    {
        $shopId  = $request->attributes->get('shopId');
        $filtre  = $shopId ?? $request->input('boutique'); // patron peut filtrer par boutique
        $query   = Stock::query();
        $shops   = $shopId ? null : Shop::orderBy('nom')->get(); // pour le sélecteur patron

        if ($filtre) {
            $query->where('shopId', $filtre);
        }

        if ($search = $request->input('search')) {
            $search  = substr($search, 0, 100);
            $escaped = str_replace(['%', '_', '\\'], ['\%', '\_', '\\\\'], $search);
            $query->where('nom', 'like', '%' . $escaped . '%');
        }

        if ($categorie = $request->input('categorie')) {
            $query->where('categorie', $categorie);
        }

        if ($request->input('alerte') === '1') {
            $query->whereNotNull('seuil_alerte')->whereColumn('quantite', '<=', 'seuil_alerte');
        }

        $stocks = $query->orderBy('nom')->paginate(20)->withQueryString();

        $statsRaw = Stock::query()
            ->when($filtre, fn($q) => $q->where('shopId', $filtre))
            ->selectRaw('
                COUNT(*) as articles,
                SUM(quantite * prixVente) as valeur,
                SUM((prixVente - prixAchat) * quantite) as benefice,
                SUM(seuil_alerte > 0 AND quantite <= seuil_alerte) as stock_faible,
                SUM(seuil_epuise > 0 AND quantite <= seuil_epuise) as stock_epuise
            ')
            ->first();

        $statsArticles    = $statsRaw->articles     ?? 0;
        $statsValeur      = $statsRaw->valeur        ?? 0;
        $statsBenefice    = $statsRaw->benefice      ?? 0;
        $statsStockFaible = $statsRaw->stock_faible  ?? 0;
        $statsStockEpuise = $statsRaw->stock_epuise  ?? 0;

        $suppliers = Supplier::where('actif', true)->orderBy('nom')->get(['id', 'nom', 'shopId']);

        return view('dashboard.stocks', compact(
            'stocks', 'statsArticles', 'statsValeur', 'statsStockFaible', 'statsStockEpuise', 'statsBenefice',
            'shops', 'shopId', 'filtre', 'suppliers'
        ));
    }

    public function store(Request $request)
    {
        $shopId = $request->attributes->get('shopId')
            ?? $request->input('shop_id'); // patron passe shop_id dans le formulaire

        if (!$shopId) {
            return back()->with('error', 'Veuillez sélectionner une boutique.');
        }

        $validated = $request->validate([
            'nom'            => 'required|string|max:255',
            'quantite'       => 'required|integer|min:0|max:9999999',
            'prixAchat'      => 'required|numeric|min:0|max:99999999',
            'prixVente'      => 'required|numeric|min:0|max:99999999',
            'prix_revendeur' => 'nullable|numeric|min:0|max:99999999',
            'prix_demi_gros' => 'nullable|numeric|min:0|max:99999999',
            'prixGros'       => 'nullable|numeric|min:0|max:99999999',
            'seuil_alerte'   => 'nullable|integer|min:0',
            'seuil_epuise'   => 'nullable|integer|min:0',
        ]);

        Stock::create([
            'shopId'             => $shopId,
            'nom'                => $validated['nom'],
            'quantite'           => $validated['quantite'],
            'prixAchat'          => $validated['prixAchat'],
            'prixVente'          => $validated['prixVente'],
            'prix_revendeur'     => $validated['prix_revendeur'] ?: null,
            'prix_demi_gros'     => $validated['prix_demi_gros'] ?: null,
            'prixGros'           => $validated['prixGros'] ?: null,
            'seuil_alerte'       => $validated['seuil_alerte'] ?? 0,
            'seuil_epuise'       => $validated['seuil_epuise'] ?? 0,
            'beneficeNetAttendu' => $validated['prixVente'] - $validated['prixAchat'],
        ]);

        return back()->with('success', 'Article ajouté au stock.');
    }

    public function update(Request $request, string $id)
    {
        $validated = $request->validate([
            'nom'            => 'required|string|max:255',
            'quantite'       => 'required|integer|min:0|max:9999999',
            'quantite_affichee' => 'required|integer', // quantité à l'ouverture du formulaire
            'prixAchat'      => 'required|numeric|min:0|max:99999999',
            'prix_achat_affiche' => 'required|numeric', // prix d'achat à l'ouverture du formulaire
            'prixVente'      => 'required|numeric|min:0|max:99999999',
            'prix_revendeur' => 'nullable|numeric|min:0|max:99999999',
            'prix_demi_gros' => 'nullable|numeric|min:0|max:99999999',
            'prixGros'       => 'nullable|numeric|min:0|max:99999999',
            'seuil_alerte'   => 'nullable|integer|min:0',
            'seuil_epuise'   => 'nullable|integer|min:0',
        ]);

        $quantiteModifiee = $validated['quantite'] != $validated['quantite_affichee'];
        $prixAchatModifie = $validated['prixAchat'] != $validated['prix_achat_affiche'];

        $erreur = DB::transaction(function () use ($id, $validated, $quantiteModifiee, $prixAchatModifie) {
            // Relire sous verrou : des ventes ou une livraison ont pu passer depuis l'ouverture du formulaire.
            $stock = Stock::lockForUpdate()->findOrFail($id);

            if ($quantiteModifiee && $stock->quantite != $validated['quantite_affichee']) {
                return "Rien n'a été enregistré : le stock de « {$stock->nom} » est passé de {$validated['quantite_affichee']} à {$stock->quantite} pendant la modification. Vérifiez la quantité puis recommencez.";
            }

            if ($prixAchatModifie && $stock->prixAchat != $validated['prix_achat_affiche']) {
                $prix = fn($montant) => number_format($montant, 0, ',', ' ') . ' F';

                return "Rien n'a été enregistré : le prix d'achat de « {$stock->nom} » est passé de {$prix($validated['prix_achat_affiche'])} à {$prix($stock->prixAchat)} pendant la modification. Vérifiez le prix puis recommencez.";
            }

            $prixAchat = $prixAchatModifie ? $validated['prixAchat'] : $stock->prixAchat;

            $stock->update([
                'nom'                => $validated['nom'],
                'quantite'           => $quantiteModifiee ? $validated['quantite'] : $stock->quantite,
                'prixAchat'          => $prixAchat,
                'prixVente'          => $validated['prixVente'],
                'prix_revendeur'     => $validated['prix_revendeur'] ?: null,
                'prix_demi_gros'     => $validated['prix_demi_gros'] ?: null,
                'prixGros'           => $validated['prixGros'] ?: null,
                'seuil_alerte'       => $validated['seuil_alerte'] ?? 0,
                'seuil_epuise'       => $validated['seuil_epuise'] ?? 0,
                'beneficeNetAttendu' => $validated['prixVente'] - $prixAchat,
            ]);

            return null;
        });

        if ($erreur) {
            return back()->with('error', $erreur);
        }

        return back()->with('success', 'Article mis à jour.');
    }

    public function destroy(Request $request, string $id)
    {
        $stock = Stock::findOrFail($id);

        // L'historique des transferts référence l'article : on le garde, donc pas de suppression.
        if (StockTransferLine::where('stock_id', $stock->id)->exists()) {
            return back()->with('error', "Impossible de supprimer « {$stock->nom} » : cet article figure dans l'historique des transferts entre boutiques.");
        }

        $stock->delete();
        return back()->with('success', 'Article supprimé.');
    }

    public function reapprovisionner(Request $request, string $id)
    {
        $stock     = Stock::findOrFail($id);
        $validated = $request->validate([
            'quantite'          => 'required|integer|min:1|max:9999999',
            'prixAchatUnitaire' => 'required|numeric|min:0|max:99999999',
            'supplier_id'       => ['nullable', 'string', Rule::exists('suppliers', 'id')->where('shopId', $stock->shopId)],
            'fournisseur'       => 'nullable|string|max:255',
            'note'              => 'nullable|string|max:500',
        ]);

        // Le nom est aussi copié : l'historique reste lisible si la fiche du fournisseur change.
        $supplier = Supplier::find($validated['supplier_id'] ?? null);

        $stock = $this->stockService->reapprovisionner(
            $stock,
            $validated['quantite'],
            $validated['prixAchatUnitaire'],
            $stock->shopId,
            $supplier?->nom ?? $validated['fournisseur'] ?? null,
            $validated['note'] ?? null,
            $supplier?->id,
        );

        $cmp = number_format($stock->prixAchat, 0, ',', ' ');
        return back()->with('success', "Réapprovisionnement effectué : +{$validated['quantite']} unités. Nouveau CMP : {$cmp} cfa.");
    }

    public function historiqueReappro(Request $request, string $id)
    {
        $stock     = Stock::findOrFail($id);
        $historique = Reapprovisionnement::where('stockId', $id)
            ->where('shopId', $stock->shopId)
            ->orderBy('date', 'desc')
            ->get();

        return response()->json(['stock' => $stock, 'historique' => $historique]);
    }
}
