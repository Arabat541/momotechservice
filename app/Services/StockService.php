<?php

namespace App\Services;

use App\Models\Reapprovisionnement;
use App\Models\Stock;
use Illuminate\Support\Facades\DB;

class StockService
{
    public function __construct(private NotificationService $notificationService) {}

    public function calculateCMP(int $ancienneQuantite, float $ancienPrix, int $nouvelleQte, float $nouveauPrix): float
    {
        $total = $ancienneQuantite + $nouvelleQte;
        if ($total === 0) {
            return $nouveauPrix;
        }
        return round(($ancienneQuantite * $ancienPrix + $nouvelleQte * $nouveauPrix) / $total, 2);
    }

    public function reapprovisionner(Stock $stock, int $qte, float $prixUnitaire, string $shopId, ?string $fournisseur, ?string $note, ?string $supplierId = null): Stock
    {
        $fresh = DB::transaction(function () use ($stock, $qte, $prixUnitaire, $shopId, $fournisseur, $note, $supplierId) {
            // Relire sous verrou : une vente a pu changer la quantité depuis la lecture de l'article.
            $stock = Stock::withoutGlobalScopes()->lockForUpdate()->findOrFail($stock->id);

            $ancienneQte   = $stock->quantite;
            $ancienPrix    = $stock->prixAchat;
            $nouvelleQte   = $ancienneQte + $qte;
            $nouveauPrix   = $this->calculateCMP($ancienneQte, $ancienPrix, $qte, $prixUnitaire);

            Reapprovisionnement::create([
                'stockId'          => $stock->id,
                'shopId'           => $shopId,
                'quantite'         => $qte,
                'prixAchatUnitaire'=> $prixUnitaire,
                'ancienPrixAchat'  => $ancienPrix,
                'nouveauPrixAchat' => $nouveauPrix,
                'ancienneQuantite' => $ancienneQte,
                'nouvelleQuantite' => $nouvelleQte,
                'fournisseur'      => $fournisseur,
                'supplier_id'      => $supplierId,
                'note'             => $note,
            ]);

            $stock->update([
                'quantite'           => $nouvelleQte,
                'prixAchat'          => $nouveauPrix,
                'beneficeNetAttendu' => $stock->prixVente - $nouveauPrix,
            ]);

            return $stock->fresh();
        });

        $this->notificationService->notifierStockAlerte($fresh);

        return $fresh;
    }
}
