<?php

namespace App\Services;

use App\Models\CashSession;
use App\Models\Client;
use App\Models\Sale;
use App\Models\Stock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Services\PricingService;

class SaleService
{
    public function __construct(
        private CreditService $creditService,
        private NotificationService $notificationService,
    ) {}

    public function vendre(
        Stock $stock,
        int $quantite,
        string $shopId,
        string $createdBy,
        ?Client $client = null,
        ?string $cashSessionId = null,
        string $modePaiement = 'comptant',
        ?float $montantPaye = null,
        ?string $clientNom = null,
        float $remise = 0.0,
    ): Sale {
        if ($modePaiement === 'credit') {
            if (!$client || !$client->isRevendeur()) {
                throw new \RuntimeException('Le paiement à crédit est réservé aux revendeurs.');
            }
        }

        return DB::transaction(function () use ($stock, $quantite, $shopId, $createdBy, $client, $cashSessionId, $modePaiement, $montantPaye, $clientNom, $remise) {
            // Verrouillage de la ligne pour prévenir les ventes concurrentes sur le même stock
            $stock = Stock::withoutGlobalScopes()->lockForUpdate()->findOrFail($stock->id);

            if ($stock->quantite < $quantite) {
                throw new \RuntimeException("Stock insuffisant. Disponible : {$stock->quantite}");
            }

            $prixUnitaire = PricingService::resolvePrix($stock, $quantite, $client);

            $sousTotal    = $prixUnitaire * $quantite;
            $remise       = max(0.0, min($remise, $sousTotal - 0.01)); // jamais >= sousTotal
            $total        = $sousTotal - $remise;
            $montantPaye  = $montantPaye ?? ($modePaiement === 'comptant' ? $total : 0);
            $resteCredit  = max(0, $total - $montantPaye);

            $stock->decrement('quantite', $quantite);

            $sale = Sale::create([
                'numeroVente'     => 'VTE-' . strtoupper(Str::random(8)),
                'nom'             => $stock->nom,
                'quantite'        => $quantite,
                'client'          => $client?->nom ?? $clientNom ?? 'Anonyme',
                'prixVente'       => $prixUnitaire,
                'remise'          => $remise,
                'total'           => $total,
                'stockId'         => $stock->id,
                'shopId'          => $shopId,
                'date'            => now(),
                'client_id'       => $client?->id,
                'cash_session_id' => $cashSessionId,
                'mode_paiement'   => $modePaiement,
                'montant_paye'    => $montantPaye,
                'reste_credit'    => $resteCredit,
                'statut'          => $resteCredit > 0 ? 'credit' : 'soldee',
            ]);

            if ($modePaiement === 'credit' && $resteCredit > 0) {
                $this->creditService->enregistrerDette($sale, $client, $resteCredit, $createdBy);
            }

            // Vérifie l'alerte stock après décrément (déclencheur principal)
            $this->notificationService->notifierStockAlerte($stock->fresh());

            return $sale;
        });
    }

    /**
     * Annule la vente et retourne la somme à rendre au client.
     *
     * Tout ce que le client a déjà versé (paiement comptant, acompte, remboursement de cette
     * dette) lui est rendu. L'avoir n'efface donc que la dette restante, jamais d'autres dettes.
     *
     * @param CashSession|null $caisse Caisse ouverte d'où sort l'argent rendu.
     * @throws \DomainException Vente déjà annulée, ou argent à rendre alors que la caisse est fermée.
     */
    public function annuler(Sale $vente, string $userId, ?CashSession $caisse = null): float
    {
        return DB::transaction(function () use ($vente, $userId, $caisse) {
            // Relue avec verrou : un double-clic ne doit pas tout rendre deux fois.
            $vente = Sale::withoutGlobalScopes()->lockForUpdate()->find($vente->id)
                ?? throw new \DomainException('Cette vente est déjà annulée.');

            $stock = Stock::withoutGlobalScopes()->find($vente->stockId);
            if ($stock) {
                $stock->increment('quantite', $vente->quantite);
            }

            $aRendre = (float) $vente->montant_paye;

            if ($vente->statut === 'credit' && $vente->client_id && $vente->reste_credit > 0) {
                $client = Client::withoutGlobalScopes()->lockForUpdate()->find($vente->client_id);
                if ($client) {
                    $avoir    = min($vente->reste_credit, $client->solde_credit);
                    $aRendre += $vente->reste_credit - $avoir;

                    if ($avoir > 0) {
                        $notes = "Avoir — annulation vente {$vente->numeroVente}";
                        if ($aRendre > 0) {
                            $notes .= ' — ' . number_format($aRendre, 0, ',', ' ') . ' F à rendre en espèces';
                        }
                        $this->creditService->enregistrerAvoir($client, $avoir, $userId, $notes);
                    }
                }
            }

            if ($aRendre > 0) {
                if (!$caisse) {
                    throw new \DomainException('La caisse doit être ouverte : ' . number_format($aRendre, 0, ',', ' ') . ' F sont à rendre au client.');
                }

                // Paiement reçu dans cette même caisse : supprimer la vente suffit à le décompter.
                $sortie = $aRendre - ($vente->cash_session_id === $caisse->id ? $vente->montant_paye : 0);
                if ($sortie > 0) {
                    $caisse->refunds()->create([
                        'montant'    => $sortie,
                        'motif'      => "Annulation vente {$vente->numeroVente} — {$vente->nom}",
                        'created_by' => $userId,
                    ]);
                }
            }

            // Les lignes de dette restent dans le relevé : l'avoir les compense.
            $vente->delete();

            return $aRendre;
        });
    }
}
