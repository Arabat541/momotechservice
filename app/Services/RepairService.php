<?php

namespace App\Services;

use App\Models\CashSession;
use App\Models\Repair;
use App\Models\RepairPayment;
use App\Models\Stock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RepairService
{
    public function __construct(private NotificationService $notificationService) {}


    // ─────────────────────────────────────────────────────────────
    //  RÉFÉRENTIEL DES STATUTS
    //  Clé    = valeur stockée en base de données
    //  color  = famille Tailwind CSS (sans intensité)
    //  icon   = classe Font Awesome (fas fa-...)
    //  label  = libellé court pour badges
    // ─────────────────────────────────────────────────────────────
    public const STATUTS = [
        'En attente'             => ['color' => 'slate',   'icon' => 'clock',        'label' => 'En attente'],
        'En attente de paiement' => ['color' => 'amber',   'icon' => 'money-bill',   'label' => 'Att. paiement'],
        'En cours'               => ['color' => 'blue',    'icon' => 'wrench',       'label' => 'En cours'],
        'En attente de pièces'   => ['color' => 'orange',  'icon' => 'box-open',     'label' => 'Att. pièces'],
        'Terminé'                => ['color' => 'teal',    'icon' => 'check',        'label' => 'Terminé'],
        'Prêt pour retrait'      => ['color' => 'green',   'icon' => 'check-circle', 'label' => 'Prêt retrait'],
        'Irréparable'            => ['color' => 'red',     'icon' => 'times-circle', 'label' => 'Irréparable'],
        'Livré'                  => ['color' => 'emerald', 'icon' => 'handshake',    'label' => 'Livré'],
        'Annulé'                 => ['color' => 'gray',    'icon' => 'ban',          'label' => 'Annulé'],
    ];

    // ─────────────────────────────────────────────────────────────
    //  TRANSITIONS AUTORISÉES
    //  Structure : [ statutActuel => [ role => [statutsSuivants] ] ]
    //  États terminaux (Livré, Annulé) : tableau vide (pas de
    //  transition) sauf pour le patron qui peut forcer un reset.
    // ─────────────────────────────────────────────────────────────
    public const TRANSITIONS = [
        'En attente' => [
            'caissiere' => ['En attente de paiement', 'En cours', 'Annulé'],
            'patron'    => ['En attente de paiement', 'En cours', 'Irréparable', 'Annulé'],
        ],
        'En attente de paiement' => [
            'caissiere' => ['En cours', 'Annulé'],
            'patron'    => ['En cours', 'Annulé'],
        ],
        'En cours' => [
            'caissiere' => ['En attente de pièces', 'Terminé', 'Prêt pour retrait', 'Irréparable', 'Annulé'],
            'patron'    => ['En attente de pièces', 'Terminé', 'Prêt pour retrait', 'Irréparable', 'Annulé'],
        ],
        'En attente de pièces' => [
            'caissiere' => ['En cours', 'Annulé'],
            'patron'    => ['En cours', 'Annulé'],
        ],
        'Terminé' => [
            'caissiere' => ['Prêt pour retrait', 'Livré', 'Annulé'],
            'patron'    => ['Prêt pour retrait', 'Livré', 'Annulé'],
        ],
        'Prêt pour retrait' => [
            'caissiere' => ['Livré', 'En cours'],
            'patron'    => ['Livré', 'En cours', 'Annulé'],
        ],
        'Irréparable' => [
            'caissiere' => ['Annulé'],
            'patron'    => ['Annulé', 'En cours'],
        ],
        'Livré'  => ['caissiere' => [], 'patron' => []],
        'Annulé' => ['caissiere' => [], 'patron' => []],
    ];

    /**
     * Retourne les statuts vers lesquels une réparation peut évoluer
     * depuis $currentStatut pour un rôle donné.
     */
    public function allowedTransitions(string $currentStatut, string $role): array
    {
        $knownRole = in_array($role, ['patron', 'caissiere']) ? $role : 'caissiere';
        return self::TRANSITIONS[$currentStatut][$knownRole] ?? [];
    }

    /**
     * Retourne les classes Tailwind CSS pour le badge d'un statut.
     * Ex : 'bg-blue-100 text-blue-700 border-blue-200'
     */
    public function badgeClasses(string $statut): string
    {
        $map = [
            'En attente'             => 'bg-slate-100   text-slate-700   border-slate-200',
            'En attente de paiement' => 'bg-amber-100   text-amber-700   border-amber-200',
            'En cours'               => 'bg-blue-100    text-blue-700    border-blue-200',
            'En attente de pièces'   => 'bg-orange-100  text-orange-700  border-orange-200',
            'Terminé'                => 'bg-teal-100    text-teal-700    border-teal-200',
            'Prêt pour retrait'      => 'bg-green-100   text-green-700   border-green-200',
            'Irréparable'            => 'bg-red-100     text-red-700     border-red-200',
            'Livré'                  => 'bg-emerald-600 text-white       border-emerald-700',
            'Annulé'                 => 'bg-gray-100    text-gray-500    border-gray-200',
        ];

        return $map[$statut] ?? 'bg-gray-100 text-gray-500 border-gray-200';
    }

    /**
     * Retourne les champs de date à mettre à jour automatiquement lors
     * d'un changement de statut (ex : 'Terminé' → date_terminee = now()).
     */
    public function autoDateFields(string $newStatut): array
    {
        return match ($newStatut) {
            'Terminé'          => ['date_terminee'     => now()],
            'Prêt pour retrait'=> ['date_pret_retrait' => now()],
            'Irréparable'      => ['date_irreparable'  => now()],
            'Livré'            => ['date_retrait'      => now()],
            default            => [],
        };
    }

    public function buildPannes(array $descriptions, array $montants): array
    {
        $pannes = [];
        foreach ($descriptions as $i => $desc) {
            if ($desc) {
                $pannes[] = [
                    'description' => $desc,
                    'montant' => floatval($montants[$i] ?? 0),
                ];
            }
        }
        return $pannes;
    }

    /**
     * Sort les pièces du stock. À appeler dans une transaction : une erreur annule tout.
     *
     * @param array $anciennes Pièces déjà posées, gardées telles quelles si leur article a été supprimé du stock.
     * @throws ValidationException Si le stock ne suffit pas.
     */
    public function buildPieces(array $pieceIds, array $pieceQtes, ?string $shopId, array $anciennes = []): array
    {
        $anciennes = array_column($anciennes, null, 'stockId');
        $pieces = [];
        foreach ($pieceIds as $i => $stockId) {
            if (!$stockId) continue;

            $qte = intval($pieceQtes[$i] ?? 1);
            $stock = Stock::withoutGlobalScopes()->lockForUpdate()
                ->where('id', $stockId)
                ->when($shopId, fn($q) => $q->where('shopId', $shopId))
                ->first();

            $ancienne = $anciennes[$stockId] ?? null;
            if (!$stock && $ancienne && $qte <= $ancienne['quantiteUtilisee']) {
                $pieces[] = ['quantiteUtilisee' => $qte] + $ancienne;
                continue;
            }

            if (!$stock || $stock->quantite < $qte) {
                $nom   = $stock->nom ?? $ancienne['nom'] ?? 'pièce inconnue';
                $dispo = $stock->quantite ?? $ancienne['quantiteUtilisee'] ?? 0;
                throw ValidationException::withMessages([
                    'piece_stock_id' => "Stock insuffisant pour « {$nom} » : {$qte} demandé(s), {$dispo} disponible(s).",
                ]);
            }

            $stock->decrement('quantite', $qte);
            $pieces[] = [
                'stockId' => $stockId,
                'nom' => $stock->nom,
                'quantiteUtilisee' => $qte,
                'prixVente' => $stock->prixVente,
                'prixAchat' => $stock->prixAchat,
            ];
        }
        return $pieces;
    }

    // Restore stock quantities for pieces already used in a repair (call before re-processing pieces on update).
    public function restorePiecesStock(array $oldPieces, ?string $shopId): void
    {
        foreach ($oldPieces as $piece) {
            $stockId = $piece['stockId'] ?? null;
            $qte     = intval($piece['quantiteUtilisee'] ?? 0);
            if (!$stockId || $qte <= 0) continue;

            Stock::withoutGlobalScopes()
                ->where('id', $stockId)
                ->when($shopId, fn($q) => $q->where('shopId', $shopId))
                ->increment('quantite', $qte);
        }
    }

    public function computeTotals(array $pannes, array $pieces, float $montantPaye): array
    {
        $totalPannes = array_sum(array_column($pannes, 'montant'));
        $totalPieces = array_sum(array_map(
            fn($p) => ($p['prixVente'] ?? 0) * ($p['quantiteUtilisee'] ?? 0),
            $pieces
        ));
        $total = $totalPannes + $totalPieces;
        // reste plafonné à 0 (pas de dette négative) ; paye reflète le versement réel
        // pour rester cohérent avec sum(repairPayments).
        $reste = max(0.0, $total - $montantPaye);

        return [
            'total' => $total,
            'paye'  => $montantPaye,
            'reste' => $reste,
            'etat_paiement' => $reste <= 0 ? 'Soldé' : 'Non soldé',
        ];
    }

    public function create(array $validated, ?string $shopId, string $userId): Repair
    {
        if (!$shopId) {
            throw new \RuntimeException('Aucune boutique sélectionnée.');
        }
        return DB::transaction(function () use ($validated, $shopId, $userId) {
            $pannes = $this->buildPannes(
                $validated['panne_description'] ?? [],
                $validated['panne_montant'] ?? []
            );
            $pieces = $this->buildPieces(
                $validated['piece_stock_id'] ?? [],
                $validated['piece_quantite'] ?? [],
                $shopId
            );
            $totals = $this->computeTotals($pannes, $pieces, floatval($validated['montant_paye'] ?? 0));

            return Repair::create([
                'shopId'                   => $shopId,
                'numeroReparation'         => $validated['numeroReparation'] ?? 'REP-' . strtoupper(Str::random(8)),
                'type_reparation'          => $validated['type_reparation'],
                'client_nom'               => $validated['client_nom'],
                'client_telephone'         => $validated['client_telephone'],
                'appareil_marque_modele'   => $validated['appareil_marque_modele'],
                'pannes_services'          => $pannes,
                'pieces_rechange_utilisees'=> $pieces,
                'total_reparation'         => $totals['total'],
                'montant_paye'             => $totals['paye'],
                'reste_a_payer'            => $totals['reste'],
                'statut_reparation'        => $validated['statut_reparation'] ?? 'En cours',
                'date_creation'            => now(),
                'date_mise_en_reparation'  => now(),
                'date_rendez_vous'         => $validated['date_rendez_vous'] ?? null,
                'etat_paiement'            => $totals['etat_paiement'],
                'mode_paiement'            => $validated['mode_paiement'] ?? null,
                'userId'                   => $userId,
                'client_id'               => $validated['client_id'] ?? null,
                'cash_session_id'         => $validated['cash_session_id'] ?? null,
            ]);
        });
    }

    /**
     * Rend l'appareil au client. S'il était en vente, son article sort du stock.
     *
     * @return bool Faux si l'appareil était en vente sans article connu : le stock est à vérifier à la main.
     * @throws \DomainException Appareil déjà vendu ou transféré, ou réparation déjà livrée ou annulée.
     */
    public function livrer(Repair $repair, array $data): bool
    {
        return DB::transaction(function () use ($repair, $data) {
            // Relue avec verrou : un double-clic ne doit pas sortir l'article deux fois.
            $repair = Repair::withoutGlobalScopes()->lockForUpdate()->findOrFail($repair->id);

            if (in_array($repair->statut_reparation, ['Annulé', 'Livré'])) {
                throw new \DomainException("Cette réparation est déjà au statut « {$repair->statut_reparation} ».");
            }

            $article = $repair->article_vente_id
                ? Stock::withoutGlobalScopes()->lockForUpdate()->find($repair->article_vente_id)
                : null;

            if ($article && $article->quantite < 1) {
                throw new \DomainException("Livraison impossible : « {$article->nom} » n'est plus en stock. Il a été vendu ou transféré.");
            }

            $article?->decrement('quantite');
            $aVerifier = $repair->mis_en_vente && !$article;
            $repair->update(['mis_en_vente' => false, 'article_vente_id' => null] + $data);

            return !$aVerifier;
        });
    }

    /** Les pièces posées dans un appareil en vente ne doivent pas revenir en stock. */
    private function refuserSiEnVente(Repair $repair): void
    {
        if ($repair->mis_en_vente) {
            throw new \DomainException('Action impossible : cet appareil a été mis en vente.');
        }
    }

    /**
     * Annule la réparation : pièces remises en stock, argent encaissé rendu au client.
     *
     * Les paiements restent en base, car ils expliquent la caisse du jour où ils ont été reçus.
     *
     * @param CashSession|null $caisse Caisse ouverte d'où sort l'argent rendu.
     * @return array{caisse: float, hors_caisse: float} Sommes à rendre, de la caisse et par chèque ou virement.
     * @throws \DomainException Réparation déjà annulée ou livrée, appareil en vente, ou argent à rendre alors que la caisse est fermée.
     */
    public function annuler(Repair $repair, string $userId, ?CashSession $caisse): array
    {
        return DB::transaction(function () use ($repair, $userId, $caisse) {
            // Relue avec verrou : un double-clic ne doit pas tout rendre deux fois.
            $repair = Repair::withoutGlobalScopes()->lockForUpdate()->findOrFail($repair->id);

            if (in_array($repair->statut_reparation, ['Annulé', 'Livré'])) {
                throw new \DomainException("Cette réparation est déjà au statut « {$repair->statut_reparation} ».");
            }
            $this->refuserSiEnVente($repair);

            $horsCaisse = (float) $repair->repairPayments()->whereIn('moyen', RepairPayment::HORS_CAISSE)->sum('montant');
            $aRendre    = max(0.0, $repair->montant_paye - $horsCaisse);

            if ($aRendre > 0) {
                if (!$caisse) {
                    throw new \DomainException('La caisse doit être ouverte : ' . number_format($aRendre, 0, ',', ' ') . ' F sont à rendre au client.');
                }

                $caisse->refunds()->create([
                    'montant'    => $aRendre,
                    'motif'      => "Annulation réparation {$repair->numeroReparation}",
                    'created_by' => $userId,
                ]);
            }

            $this->restorePiecesStock($repair->pieces_rechange_utilisees ?? [], $repair->shopId);

            $repair->update([
                'statut_reparation'         => 'Annulé',
                'pieces_rechange_utilisees' => [],
                'montant_paye'              => 0,
                'reste_a_payer'             => 0,
                'etat_paiement'             => 'Non soldé',
            ]);
            $repair->invoice?->update(['statut' => 'annulee', 'reste_a_payer' => 0]);

            return ['caisse' => $aRendre, 'hors_caisse' => $horsCaisse];
        });
    }

    /**
     * @throws \DomainException Appareil en vente, ou argent encaissé : supprimer effacerait sa trace en caisse.
     */
    public function supprimer(Repair $repair): void
    {
        DB::transaction(function () use ($repair) {
            $repair = Repair::withoutGlobalScopes()->lockForUpdate()->findOrFail($repair->id);
            $this->refuserSiEnVente($repair);

            if ($repair->montant_paye > 0 || $repair->repairPayments()->exists()) {
                throw new \DomainException('Suppression impossible : de l\'argent a été encaissé sur cette réparation. Utilisez le statut « Annulé ».');
            }

            // Livrée : les pièces sont parties avec l'appareil du client.
            if ($repair->statut_reparation !== 'Livré') {
                $this->restorePiecesStock($repair->pieces_rechange_utilisees ?? [], $repair->shopId);
            }

            $repair->invoice?->update(['statut' => 'annulee', 'reste_a_payer' => 0]);
            $repair->delete();
        });
    }

    public function applyPayment(Repair $repair, float $montantPaye): array
    {
        $reste = $repair->total_reparation - $montantPaye;
        return [
            'montant_paye'  => $montantPaye,
            'reste_a_payer' => $reste,
            'etat_paiement' => $reste <= 0 ? 'Soldé' : 'Non soldé',
        ];
    }

    public function onStatutChange(Repair $repair, string $nouveauStatut, NotificationService $notif): void
    {
        if ($nouveauStatut === 'Prêt pour retrait') {
            $notif->notifierReparationPrete($repair);
        }
    }
}
