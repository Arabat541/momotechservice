<?php

namespace App\Services;

use App\Models\Client;
use App\Models\CreditTransaction;
use App\Models\Notification;
use App\Models\PendingSale;
use App\Models\Repair;
use App\Models\RepairPayment;
use App\Models\RepairPhoto;
use App\Models\Revendeur;
use App\Models\Sale;
use App\Models\SAV;
use App\Models\Warranty;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AnonymisationService
{
    private const NOM       = 'CLIENT ANONYMISÉ';
    private const TELEPHONE = '00000000';

    /**
     * Efface le nom et le numéro d'un client partout, sans toucher aux montants.
     *
     * @param string|null $shopId Boutique concernée, ou toutes si null.
     * @return int Nombre de fiches client, réparations et SAV modifiés.
     * @throws \DomainException Numéro inconnu, dette en cours ou appareil encore en boutique.
     */
    public function anonymiser(string $telephone, ?string $shopId): int
    {
        $numero = $this->normaliser($telephone);
        if (strlen($numero) < 7) {
            throw new \DomainException('Ce numéro de téléphone est incomplet.');
        }

        return DB::transaction(function () use ($numero, $shopId) {
            // Comparaison en PHP : un même numéro est écrit de plusieurs façons, parfois chiffré en base.
            $memeNumero = fn($valeur) => $this->normaliser((string) $valeur) === $numero;
            $boutique   = fn($q) => $q->where('shopId', $shopId);

            $clients = Client::withoutGlobalScopes()->when($shopId, $boutique)->lockForUpdate()->get()
                ->filter(fn($c) => $memeNumero($c->telephone));
            $repairs = $this->garder(
                Repair::withoutGlobalScopes()->when($shopId, $boutique),
                fn($r) => $memeNumero($r->client_telephone) || $clients->contains('id', $r->client_id)
            );
            $savs = $this->garder(
                SAV::withoutGlobalScopes()->when($shopId, $boutique),
                fn($s) => $memeNumero($s->client_telephone) || $repairs->contains('id', $s->repairId)
            );

            $total = $clients->count() + $repairs->count() + $savs->count();
            if ($total === 0) {
                throw new \DomainException('Aucun client, réparation ou SAV trouvé avec ce numéro.');
            }
            $this->refuserSiDossierOuvert($clients, $repairs, $savs);

            $aEffacer = collect([$clients->pluck('nom'), $clients->pluck('nom_boutique'), $clients->pluck('telephone')])
                ->concat([$repairs->pluck('client_nom'), $repairs->pluck('client_telephone')])
                ->concat([$savs->pluck('client_nom'), $savs->pluck('client_telephone')])
                ->flatten()->filter()->unique();

            foreach ($clients as $client) {
                $client->update([
                    'nom'          => self::NOM,
                    'telephone'    => "ANONYME-{$client->id}", // le numéro est unique dans une boutique
                    'nom_boutique' => null,
                    'user_id'      => null,
                ]);
            }
            foreach ($repairs->concat($savs) as $dossier) {
                $dossier->update(['client_nom' => self::NOM, 'client_telephone' => self::TELEPHONE]);
            }

            $idsClients = $clients->pluck('id');
            $idsRepairs = $repairs->pluck('id');
            Sale::withoutGlobalScopes()->whereIn('client_id', $idsClients)->update(['client' => self::NOM]);
            Revendeur::whereIn('client_id', $idsClients)->update(['notes_internes' => null]);
            Notification::where(fn($q) => $q->where('entity_type', 'Client')->whereIn('entity_id', $idsClients))
                ->orWhere(fn($q) => $q->where('entity_type', 'Repair')->whereIn('entity_id', $idsRepairs))
                ->delete();

            $this->nettoyer($repairs, ['notes_technicien'], $aEffacer);
            $this->nettoyer($savs, ['description_probleme', 'decision', 'notes'], $aEffacer);
            $this->nettoyer(RepairPayment::whereIn('repair_id', $idsRepairs)->get(), ['notes'], $aEffacer);
            $this->nettoyer(RepairPhoto::whereIn('repair_id', $idsRepairs)->get(), ['legende'], $aEffacer);
            foreach ([CreditTransaction::class, PendingSale::class, Warranty::class] as $modele) {
                $this->nettoyer($modele::withoutGlobalScopes()->whereIn('client_id', $idsClients)->get(), ['notes'], $aEffacer);
            }

            return $total;
        });
    }

    /** Parcourt la table par paquets et ne garde en mémoire que les lignes voulues. */
    private function garder($requete, callable $test): Collection
    {
        return $requete->lazyById(500)->filter($test)->collect();
    }

    /** Chiffres seuls, sans l'indicatif de la Côte d'Ivoire. */
    private function normaliser(string $telephone): string
    {
        $chiffres = preg_replace('/\D/', '', $telephone);

        return strlen($chiffres) > 10 ? preg_replace('/^(00)?225/', '', $chiffres) : $chiffres;
    }

    /** Sans nom ni numéro, la boutique ne pourrait plus joindre ce client. */
    private function refuserSiDossierOuvert(Collection $clients, Collection $repairs, Collection $savs): void
    {
        $dette = $clients->sum('solde_credit');
        if ($dette > 0) {
            throw new \DomainException('Effacement impossible : ce client doit encore ' . number_format($dette, 0, ',', ' ') . ' F.');
        }

        // Un appareil mis en vente ne sera plus rendu : sa réparation ne compte pas.
        $ouverts = $repairs
            ->filter(fn($r) => $r->statut_reparation !== 'Annulé' && !$r->mis_en_vente
                && ($r->statut_reparation !== 'Livré' || $r->reste_a_payer > 0))
            ->pluck('numeroReparation')
            ->concat($savs->whereNotIn('statut', ['Résolu', 'Refusé'])->pluck('numeroSAV'));

        if ($ouverts->isNotEmpty()) {
            throw new \DomainException('Effacement impossible : dossiers non terminés ou non payés (' . $ouverts->take(5)->join(', ') . ').');
        }
    }

    /** Retire le nom et le numéro des textes libres, en gardant le reste. */
    private function nettoyer(Collection $lignes, array $champs, Collection $aEffacer): void
    {
        $motifs = $aEffacer->map(fn($mot) => '/(?<![\pL\d])' . preg_quote($mot, '/') . '(?![\pL\d])/iu')->all();

        foreach ($lignes as $ligne) {
            foreach ($champs as $champ) {
                if ($ligne->$champ) {
                    $ligne->$champ = preg_replace($motifs, '[effacé]', $ligne->$champ);
                }
            }
            $ligne->save();
        }
    }
}
