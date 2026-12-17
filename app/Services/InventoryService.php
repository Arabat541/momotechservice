<?php

namespace App\Services;

use App\Models\InventoryLine;
use App\Models\InventorySession;
use App\Models\Stock;
use Illuminate\Support\Facades\DB;

class InventoryService
{
    public function ouvrir(?string $shopId, string $userId, ?string $notes = null): InventorySession
    {
        if (!$shopId) {
            throw new \RuntimeException('Aucune boutique sélectionnée.');
        }

        $enCours = InventorySession::withoutGlobalScopes()
            ->where('shopId', $shopId)
            ->where('statut', 'en_cours')
            ->exists();

        if ($enCours) {
            throw new \RuntimeException('Un inventaire est déjà en cours pour cette boutique.');
        }

        return DB::transaction(function () use ($shopId, $userId, $notes) {
            $session = InventorySession::create([
                'shopId'     => $shopId,
                'created_by' => $userId,
                'statut'     => 'en_cours',
                'notes'      => $notes,
            ]);

            // Snapshot des quantités théoriques au moment de l'ouverture
            Stock::withoutGlobalScopes()
                ->where('shopId', $shopId)
                ->each(function (Stock $stock) use ($session) {
                    InventoryLine::create([
                        'inventory_session_id' => $session->id,
                        'stock_id'             => $stock->id,
                        'quantite_theorique'   => $stock->quantite,
                    ]);
                });

            return $session;
        });
    }

    public function saisirLigne(InventoryLine $line, int $quantiteComptee, ?string $notes = null): InventoryLine
    {
        return DB::transaction(function () use ($line, $quantiteComptee, $notes) {
            // L'écart se mesure sur le stock au moment du comptage : une vente faite
            // depuis l'ouverture n'est pas une perte.
            $theorique = Stock::withoutGlobalScopes()->lockForUpdate()->find($line->stock_id)?->quantite
                ?? $line->quantite_theorique;

            $line->update([
                'quantite_theorique' => $theorique,
                'quantite_comptee'   => $quantiteComptee,
                'ecart'              => $quantiteComptee - $theorique,
                'notes'              => $notes,
            ]);
            return $line;
        });
    }

    public function cloturer(InventorySession $session, string $userId, bool $appliquerAjustements = true): InventorySession
    {
        return DB::transaction(function () use ($session, $userId, $appliquerAjustements) {
            // Relire sous verrou : un double clic appliquerait les écarts deux fois.
            $session = InventorySession::withoutGlobalScopes()->lockForUpdate()->findOrFail($session->id);
            if (!$session->isEnCours()) {
                throw new \RuntimeException('Cet inventaire est déjà terminé.');
            }

            if ($appliquerAjustements) {
                $session->lines()
                    ->whereNotNull('quantite_comptee')
                    ->where('ecart', '!=', 0)
                    ->each(function (InventoryLine $line) {
                        // Appliquer l'écart, et non la quantité comptée, garde les ventes
                        // et les réceptions faites depuis le comptage.
                        $stock = Stock::withoutGlobalScopes()->lockForUpdate()->find($line->stock_id);
                        $stock?->update(['quantite' => max(0, $stock->quantite + $line->ecart)]);
                    });
            }

            $session->update([
                'statut'    => 'termine',
                'closed_by' => $userId,
                'closed_at' => now(),
            ]);

            return $session->fresh();
        });
    }
}
