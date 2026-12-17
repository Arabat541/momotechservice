<?php

namespace App\Services;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use Illuminate\Support\Facades\DB;

class PurchaseOrderService
{
    public function __construct(private StockService $stockService) {}

    public function creer(array $validated, ?string $shopId, string $createdBy): PurchaseOrder
    {
        if (!$shopId) {
            throw new \RuntimeException('Aucune boutique sélectionnée.');
        }
        return DB::transaction(function () use ($validated, $shopId, $createdBy) {
            $lines = $this->buildLines($validated['lignes'] ?? []);
            $total = array_sum(array_column($lines, 'total_estime'));

            $order = PurchaseOrder::create([
                'numero'                 => $this->genererNumero(),
                'shopId'                 => $shopId,
                'supplier_id'            => $validated['supplier_id'],
                'statut'                 => 'brouillon',
                'date_commande'          => $validated['date_commande'],
                'date_livraison_prevue'  => $validated['date_livraison_prevue'] ?? null,
                'montant_total'          => $total,
                'notes'                  => $validated['notes'] ?? null,
                'created_by'             => $createdBy,
            ]);

            foreach ($lines as $line) {
                PurchaseOrderLine::create(array_merge($line, ['purchase_order_id' => $order->id]));
            }

            return $order->load('lines');
        });
    }

    public function envoyer(PurchaseOrder $order): PurchaseOrder
    {
        if (!$order->isEditable()) {
            throw new \RuntimeException('Seul un bon de commande en brouillon peut être envoyé.');
        }
        $order->update(['statut' => 'envoye']);
        return $order;
    }

    /**
     * @param array $receptions  Quantités reçues maintenant, par ligne.
     * @param array $dejaRecues  Quantités déjà reçues affichées à l'écran, par ligne. Si elles ont changé,
     *                           la réception est refusée : c'est un double-clic ou une page périmée.
     * @param array $prix        Prix d'achat réels, par ligne. À défaut : PurchaseOrderLine::prixPropose().
     */
    public function recevoirPartiel(PurchaseOrder $order, array $receptions, array $dejaRecues = [], array $prix = []): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $receptions, $dejaRecues, $prix) {
            $order = PurchaseOrder::withoutGlobalScopes()->lockForUpdate()->findOrFail($order->id);

            if (in_array($order->statut, ['recu', 'annule'])) {
                throw new \RuntimeException('Ce bon de commande est déjà clôturé.');
            }

            foreach ($receptions as $lineId => $qteRecue) {
                $line = $order->lines()->find($lineId);
                if (!$line) continue;

                if (isset($dejaRecues[$lineId]) && (int) $dejaRecues[$lineId] !== $line->quantite_recue) {
                    throw new \RuntimeException('Une réception vient déjà d\'être enregistrée. Vérifiez les quantités avant de recommencer.');
                }

                $qte = max(0, intval($qteRecue));
                $line->update(['quantite_recue' => $line->quantite_recue + $qte]);

                // Même chemin qu'un réapprovisionnement : stock, prix d'achat moyen et historique.
                if ($line->stock && $qte > 0) {
                    $this->stockService->reapprovisionner(
                        $line->stock,
                        $qte,
                        (float) ($prix[$lineId] ?? $line->prixPropose()),
                        $order->shopId,
                        $order->supplier?->nom,
                        "Bon de commande {$order->numero}",
                        $order->supplier_id,
                    );
                }
            }

            $order->load('lines');
            $toutRecu = $order->lines->every(fn($l) => $l->resteARecevoir() === 0);
            $unRecu   = $order->lines->some(fn($l) => $l->quantite_recue > 0);

            $order->update([
                'statut'               => $toutRecu ? 'recu' : ($unRecu ? 'partiellement_recu' : $order->statut),
                'date_livraison_reelle'=> $toutRecu ? now()->toDateString() : null,
            ]);

            return $order->fresh();
        });
    }

    public function annuler(PurchaseOrder $order): PurchaseOrder
    {
        if (in_array($order->statut, ['recu', 'annule'])) {
            throw new \RuntimeException('Ce bon de commande ne peut pas être annulé.');
        }
        $order->update(['statut' => 'annule']);
        return $order;
    }

    private function buildLines(array $lignes): array
    {
        $result = [];
        foreach ($lignes as $ligne) {
            $qte  = intval($ligne['quantite_commandee'] ?? 0);
            $prix = floatval($ligne['prix_unitaire_estime'] ?? 0);
            if ($qte <= 0) continue;

            $result[] = [
                'stock_id'              => $ligne['stock_id'] ?? null,
                'designation'           => $ligne['designation'] ?? '',
                'quantite_commandee'    => $qte,
                'quantite_recue'        => 0,
                'prix_unitaire_estime'  => $prix,
                'total_estime'          => $qte * $prix,
            ];
        }
        return $result;
    }

    private function genererNumero(): string
    {
        $annee = now()->format('Y');
        $mois  = now()->format('m');

        // Une seule suite pour toutes les boutiques : le numéro est unique en base
        // et ne contient pas d'identifiant boutique.
        $lastNum = PurchaseOrder::withoutGlobalScopes()
            ->whereYear('created_at', $annee)
            ->whereMonth('created_at', $mois)
            ->lockForUpdate()
            ->selectRaw("MAX(CAST(SUBSTRING_INDEX(numero, '-', -1) AS UNSIGNED)) as last_num")
            ->value('last_num');

        $count = ($lastNum ?? 0) + 1;

        return sprintf('BC-%s%s-%04d', $annee, $mois, $count);
    }
}
