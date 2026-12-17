<?php

namespace App\Services;

use App\Models\Sale;
use App\Models\Settings;
use App\Models\Warranty;
use Illuminate\Support\Facades\DB;

class WarrantyService
{
    /** Début et fin de la garantie d'une vente, selon la règle du patron (Settings::garantiePiece). */
    public function periode(Sale $sale, array $regle): array
    {
        $debut = $regle['depart'] === 'vente' ? $sale->date->copy()->startOfDay() : today();

        return [$debut, $debut->copy()->addDays($regle['duree'])];
    }

    /** Une garantie peut-elle encore être créée pour cette vente ? Sans regarder si elle en a déjà une. */
    public function estPossible(Sale $sale, array $regle): bool
    {
        return $regle['duree'] > 0 && $sale->stock?->isPieceDetachee() && $this->periode($sale, $regle)[1]->gte(today());
    }

    /** La durée et les conditions viennent toujours de la règle du patron. */
    public function creer(Sale $sale, string $createdBy): Warranty
    {
        if (!$sale->stock?->isPieceDetachee()) {
            throw new \RuntimeException('Les garanties s\'appliquent uniquement aux pièces détachées.');
        }

        $regle = Settings::garantiePiece($sale->shopId);
        if (!$this->estPossible($sale, $regle)) {
            throw new \RuntimeException($regle['duree'] > 0
                ? "Le délai de garantie de cette vente ({$regle['duree']} jours) est déjà passé."
                : 'Le patron n\'a pas prévu de garantie pour les pièces vendues.');
        }

        return DB::transaction(function () use ($sale, $regle, $createdBy) {
            // Verrou : un double-clic ne doit pas créer deux garanties.
            Sale::withoutGlobalScopes()->lockForUpdate()->findOrFail($sale->id);
            if (Warranty::withoutGlobalScopes()->where('sale_id', $sale->id)->exists()) {
                throw new \RuntimeException('Cette vente a déjà eu une garantie.');
            }

            [$debut, $expiration] = $this->periode($sale, $regle);

            return Warranty::create([
                'sale_id'          => $sale->id,
                'client_id'        => $sale->client_id,
                'shopId'           => $sale->shopId,
                'designation'      => $sale->nom,
                'duree_jours'      => $regle['duree'],
                'date_debut'       => $debut,
                'date_expiration'  => $expiration,
                'conditions'       => $regle['conditions'],
                'statut'           => 'active',
                'created_by'       => $createdBy,
            ]);
        });
    }

    public function utiliser(Warranty $warranty, string $notes): Warranty
    {
        if (!$warranty->isActive()) {
            throw new \RuntimeException('Cette garantie est expirée ou déjà utilisée.');
        }

        $warranty->update(['statut' => 'utilisee', 'notes' => $notes]);
        return $warranty->fresh();
    }
}
