<?php

namespace App\Http\Controllers;

use App\Jobs\EnvoyerSmsJob;
use App\Models\Client;
use App\Models\Repair;
use App\Models\RepairPayment;
use App\Models\Settings;
use App\Models\Stock;
use App\Services\CashSessionService;
use App\Services\InvoiceService;
use App\Services\NotificationService;
use App\Services\RepairService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Traits\PdfHelperTrait;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class RepairController extends Controller
{
    use PdfHelperTrait;

    public function __construct(
        private RepairService $repairService,
        private InvoiceService $invoiceService,
        private CashSessionService $cashSessionService,
        private NotificationService $notificationService,
    ) {}

    public function index(Request $request)
    {
        $shopId  = $request->attributes->get('shopId');
        $search  = $request->input('search', '');
        $statut  = $request->input('statut', '');
        $type    = $request->input('type', '');

        $query = Repair::query()
            ->when($shopId, fn($q) => $q->where('shopId', $shopId));

        if ($statut) {
            $query->where('statut_reparation', $statut);
        }
        if ($type) {
            $query->where('type_reparation', $type);
        }
        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('numeroReparation', 'like', "%{$search}%")
                  ->orWhere('appareil_marque_modele', 'like', "%{$search}%")
                  ->orWhereHas('client', fn($cq) => $cq
                      ->where('nom', 'like', "%{$search}%")
                      ->orWhere('telephone', 'like', "%{$search}%")
                  );
            });
        }

        $repairs = $query->orderBy('date_creation', 'desc')->paginate(20)->withQueryString();

        $allStatuts  = array_keys(RepairService::STATUTS);
        $repairSvc   = $this->repairService;

        return view('dashboard.reparations-liste', compact('repairs', 'search', 'statut', 'type', 'allStatuts', 'repairSvc'));
    }

    public function createPlace(Request $request)
    {
        $shopId = $request->attributes->get('shopId');
        $stocks = Stock::when($shopId, fn($q) => $q->where('shopId', $shopId))->where('quantite', '>', 0)->get();
        $numero = 'REP-' . strtoupper(Str::random(8));
        $settings = Settings::where('shopId', $shopId)->first();

        return view('dashboard.reparations-place', compact('stocks', 'numero', 'settings'));
    }

    public function createRdv(Request $request)
    {
        $shopId = $request->attributes->get('shopId');
        $stocks = Stock::when($shopId, fn($q) => $q->where('shopId', $shopId))->where('quantite', '>', 0)->get();
        $numero = 'REP-' . strtoupper(Str::random(8));
        $settings = Settings::where('shopId', $shopId)->first();

        return view('dashboard.reparations-rdv', compact('stocks', 'numero', 'settings'));
    }

    public function store(Request $request)
    {
        if (!$request->attributes->get('shopId')) {
            return back()->with('error', 'Aucune boutique sélectionnée.');
        }

        $validated = $request->validate([
            'type_reparation'        => 'required|in:place,rdv',
            'client_nom'             => 'required|string|max:150',
            'client_telephone'       => ['required', 'string', 'max:30', 'regex:/^[\d\+\-\s\(\)]{7,30}$/'],
            'appareil_marque_modele' => 'required|string|max:200',
            'panne_description'      => 'nullable|array|max:20',
            'panne_description.*'    => 'nullable|string|max:255',
            'panne_montant'          => 'nullable|array|max:20',
            'panne_montant.*'        => 'nullable|numeric|min:0|max:99999999',
            'piece_stock_id'         => 'nullable|array|max:20',
            'piece_stock_id.*'       => 'nullable|exists:stocks,id',
            'piece_quantite'         => 'nullable|array|max:20',
            'piece_quantite.*'       => 'nullable|integer|min:1|max:9999',
            'montant_paye'           => 'nullable|numeric|min:0|max:99999999',
            'mode_paiement'          => 'nullable|in:especes,orange_money,moov_money,wave,mtn_money,cheque,virement',
            'statut_reparation'      => 'nullable|in:En attente,En attente de paiement,En cours,En attente de pièces,Terminé,Prêt pour retrait,Irréparable,Livré',
            'date_rendez_vous'       => 'nullable|date',
            'numeroReparation'       => 'nullable|string|max:30',
            'lignes'                 => 'nullable|array|max:10',
            'lignes.*.moyen'         => 'nullable|in:especes,orange_money,moov_money,wave,mtn_money,cheque,virement',
            'lignes.*.montant'       => 'nullable|numeric|min:0.01|max:99999999',
        ]);

        $shopId  = $request->attributes->get('shopId');
        $user    = $request->attributes->get('user');
        $session = $this->cashSessionService->sessionOuverte($shopId);

        if (!$session) {
            return back()->with('error', 'La caisse doit être ouverte avant d\'enregistrer une réparation.');
        }

        // Calculer montant_paye depuis lignes[] si présent
        $lignesValides = collect($validated['lignes'] ?? [])
            ->filter(fn($l) => !empty($l['moyen']) && floatval($l['montant'] ?? 0) > 0);

        if ($lignesValides->isNotEmpty()) {
            $validated['montant_paye']  = $lignesValides->sum(fn($l) => floatval($l['montant']));
            $validated['mode_paiement'] = $lignesValides->count() === 1 ? $lignesValides->first()['moyen'] : null;
        }

        // Retrouver ou créer le client
        $client = Client::withoutGlobalScopes()
            ->where('shopId', $shopId)
            ->where('telephone', $validated['client_telephone'])
            ->first();

        if (!$client) {
            $client = Client::create([
                'shopId'    => $shopId,
                'nom'       => $validated['client_nom'],
                'telephone' => $validated['client_telephone'],
                'type'      => 'particulier',
            ]);
        }

        $validated['client_id']       = $client->id;
        $validated['cash_session_id'] = $session?->id;

        // Réparation + facture + RepairPayments dans une transaction globale pour garantir
        // qu'une facture avec montant_paye > 0 ne peut pas exister sans sa trace en caisse.
        // NB : l'acompte peut dépasser le total (total = 0 à la création tant que le
        // diagnostic n'a pas chiffré la panne) — il est alors enregistré comme avance.
        DB::transaction(function () use ($validated, $shopId, $user, $session, $lignesValides, &$repair) {
            $repair  = $this->repairService->create($validated, $shopId, $user->id);
            $acompte = floatval($validated['montant_paye'] ?? 0);

            if ($session) {
                $this->invoiceService->creerDepuisReparation(
                    $repair,
                    $acompte,
                    $session->id,
                    $user->id
                );
            }

            if ($lignesValides->isNotEmpty()) {
                foreach ($lignesValides as $ligne) {
                    RepairPayment::create([
                        'repair_id'       => $repair->id,
                        'montant'         => floatval($ligne['montant']),
                        'moyen'           => $ligne['moyen'],
                        'created_by'      => $user->id,
                        'cash_session_id' => $session?->id,
                    ]);
                }
            } elseif ($acompte > 0 && $session) {
                RepairPayment::create([
                    'repair_id'       => $repair->id,
                    'montant'         => $acompte,
                    'moyen'           => $validated['mode_paiement'] ?? null,
                    'created_by'      => $user->id,
                    'cash_session_id' => $session->id,
                ]);
            }
        });

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json(['success' => true, 'id' => $repair->id, 'numero' => $repair->numeroReparation]);
        }

        $route = $validated['type_reparation'] === 'rdv' ? 'reparations.rdv' : 'reparations.place';
        return redirect()->route($route)->with('success', "Réparation {$repair->numeroReparation} enregistrée.");
    }

    // Mise à jour du diagnostic : pannes, pièces, statut technique, notes réparateur
    public function updateDiagnostic(Request $request, string $id)
    {
        $shopId = $request->attributes->get('shopId');
        $repair = Repair::when($shopId, fn($q) => $q->where('shopId', $shopId))->findOrFail($id);

        $validated = $request->validate([
            'statut_reparation'        => 'sometimes|in:En cours,En attente de pièces,Terminé,Prêt pour retrait,Irréparable',
            'panne_description'        => 'nullable|array|max:20',
            'panne_description.*'      => 'nullable|string|max:255',
            'panne_montant'            => 'nullable|array|max:20',
            'panne_montant.*'          => 'nullable|numeric|min:0|max:99999999',
            'piece_stock_id'           => 'nullable|array|max:20',
            'piece_stock_id.*'         => 'nullable|string|max:30', // existence vérifiée par buildPieces()
            'piece_quantite'           => 'nullable|array|max:20',
            'piece_quantite.*'         => 'nullable|integer|min:1|max:9999',
            'notes_technicien'         => 'nullable|string|max:1000',
        ]);

        $ancienStatut = $repair->statut_reparation;
        $role         = $request->attributes->get('userRole', session('user_role', 'caissiere'));

        // Vérification de la transition avant d'ouvrir la transaction
        if (isset($validated['statut_reparation'])
            && $validated['statut_reparation'] !== $repair->statut_reparation
        ) {
            $allowed = $this->repairService->allowedTransitions($repair->statut_reparation, $role);
            if (!in_array($validated['statut_reparation'], $allowed)) {
                return back()->with('error', "Transition vers « {$validated['statut_reparation']} » non autorisée depuis « {$repair->statut_reparation} ».");
            }
        }

        // Le formulaire diagnostic soumet toujours les sélecteurs de pièces : ce marqueur
        // distingue une édition pannes/pièces (même vidée) d'une soumission sans ces champs.
        $editPannes = $request->has('panne_description') || $request->has('piece_stock_id');

        // Toutes les écritures stock + réparation + facture dans une seule transaction atomique
        $nouveauStatut = DB::transaction(function () use ($repair, $validated, $shopId, $ancienStatut, $editPannes) {
            $data = [];

            if (isset($validated['statut_reparation'])) {
                $data['statut_reparation'] = $validated['statut_reparation'];
            }

            if (isset($validated['notes_technicien'])) {
                $data['notes_technicien'] = $validated['notes_technicien'];
            }

            if ($editPannes) {
                $pannes = $this->repairService->buildPannes(
                    $validated['panne_description'] ?? [],
                    $validated['panne_montant'] ?? []
                );
                // Restore previous stock quantities before reprocessing so we don't double-decrement.
                $this->repairService->restorePiecesStock(
                    $repair->pieces_rechange_utilisees ?? [],
                    $shopId
                );
                $pieces = $this->repairService->buildPieces(
                    $validated['piece_stock_id'] ?? [],
                    $validated['piece_quantite'] ?? [],
                    $shopId,
                    $repair->pieces_rechange_utilisees ?? []
                );
                $totals = $this->repairService->computeTotals($pannes, $pieces, $repair->montant_paye);

                $data['pannes_services']           = $pannes;
                $data['pieces_rechange_utilisees'] = $pieces;
                $data['total_reparation']          = $totals['total'];
                $data['reste_a_payer']             = $totals['reste'];
                $data['etat_paiement']             = $totals['etat_paiement'];

                // Mettre à jour la facture liée
                if ($repair->invoice) {
                    $nouveauReste = max(0, $totals['total'] - $repair->invoice->montant_paye);
                    $repair->invoice->update([
                        'montant_final' => $totals['total'],
                        'reste_a_payer' => $nouveauReste,
                        'statut'        => $nouveauReste <= 0
                            ? 'soldee'
                            : ($repair->invoice->montant_paye > 0 ? 'partielle' : 'en_attente'),
                    ]);
                }
            }

            // Dates automatiques selon le nouveau statut
            if (isset($data['statut_reparation']) && $data['statut_reparation'] !== $ancienStatut) {
                $data = array_merge($data, $this->repairService->autoDateFields($data['statut_reparation']));
            }

            $repair->update($data);

            return $data['statut_reparation'] ?? null;
        });

        // SMS + notifications internes — en dehors de la transaction (effets de bord)
        if ($nouveauStatut && $nouveauStatut !== $ancienStatut) {
            $this->prevenirChangementStatut($repair);
        }

        return back()->with('success', 'Diagnostic mis à jour.');
    }

    /** À appeler après l'enregistrement d'un nouveau statut : SMS au client et notification interne. */
    private function prevenirChangementStatut(Repair $repair): void
    {
        $statut = $repair->statut_reparation;

        if (in_array($statut, Repair::A_RECUPERER)) {
            $repair->update(['relance_count' => 0, 'derniere_relance' => null]);
        }

        $sms       = ['Terminé' => 'notification', 'Prêt pour retrait' => 'retrait'][$statut] ?? null;
        $telephone = $repair->client?->telephone ?? $repair->client_telephone;
        if ($sms && $telephone && !$repair->mis_en_vente) {
            EnvoyerSmsJob::dispatch($sms, $telephone, $repair->numeroReparation, $repair->shopId);
        }

        $this->repairService->onStatutChange($repair, $statut, $this->notificationService);
    }

    public function show(Request $request, string $id)
    {
        $shopId = $request->attributes->get('shopId');
        $repair = Repair::when($shopId, fn($q) => $q->where('shopId', $shopId))
            ->with('photos')
            ->findOrFail($id);
        $piecesPosees = is_array($repair->pieces_rechange_utilisees) ? $repair->pieces_rechange_utilisees : [];
        $stocks = Stock::withoutGlobalScopes()
            ->when($repair->shopId, fn($q) => $q->where('shopId', $repair->shopId))
            // Les pièces déjà posées restent proposées même à zéro, sinon le formulaire les retirerait.
            ->where(fn($q) => $q->where('quantite', '>', 0)
                ->orWhereIn('id', array_column($piecesPosees, 'stockId')))
            ->orderBy('nom')
            ->get();

        $userRole    = $request->attributes->get('userRole');
        $allStatuts  = array_keys(RepairService::STATUTS);
        $repairSvc   = $this->repairService;
        $diagStatuts = ['En cours', 'En attente de pièces', 'Terminé', 'Prêt pour retrait', 'Irréparable'];

        return view('dashboard.reparation-detail', compact(
            'repair', 'stocks', 'piecesPosees', 'allStatuts', 'diagStatuts', 'repairSvc', 'userRole'
        ));
    }

    public function update(Request $request, string $id)
    {
        $shopId = $request->attributes->get('shopId');
        $repair = Repair::when($shopId, fn($q) => $q->where('shopId', $shopId))->findOrFail($id);

        $validated = $request->validate([
            'client_nom'           => 'sometimes|string|max:150',
            'client_telephone'     => ['sometimes', 'string', 'max:30', 'regex:/^[\d\+\-\s\(\)]{7,30}$/'],
            'appareil_marque_modele' => 'sometimes|string|max:200',
            'statut_reparation'    => 'sometimes|in:En attente,En attente de paiement,En cours,En attente de pièces,Terminé,Prêt pour retrait,Irréparable,Livré,Annulé',
            'montant_paye'         => 'sometimes|numeric|min:0|max:99999999',
            'mode_paiement'        => 'nullable|in:especes,orange_money,moov_money,wave,mtn_money,cheque,virement',
            'date_rendez_vous'     => 'nullable|date',
            'date_retrait'         => 'nullable|date',
        ]);

        $data = array_intersect_key($validated, array_flip([
            'client_nom', 'client_telephone', 'appareil_marque_modele',
            'statut_reparation', 'montant_paye', 'mode_paiement', 'date_rendez_vous', 'date_retrait',
        ]));

        // Rôle utilisé pour valider toutes les transitions de statut (y compris « Récupéré »)
        $role = $request->attributes->get('userRole', session('user_role', 'caissiere'));

        if (isset($data['statut_reparation']) && $data['statut_reparation'] !== $repair->statut_reparation) {
            $allowed = $this->repairService->allowedTransitions($repair->statut_reparation, $role);
            if (!in_array($data['statut_reparation'], $allowed)) {
                return back()->with('error', "Transition vers « {$data['statut_reparation']} » non autorisée depuis « {$repair->statut_reparation} ».");
            }
        }

        // montant_paye ne peut pas être modifié directement — utiliser l'endpoint /paiement
        unset($data['montant_paye']);

        if ($request->has('mark_retrieved')) {
            $allowed = $this->repairService->allowedTransitions($repair->statut_reparation, $role);
            if (!in_array('Livré', $allowed)) {
                return back()->with('error', "Transition vers « Livré » non autorisée depuis « {$repair->statut_reparation} ».");
            }
            $data['date_retrait']      = now();
            $data['statut_reparation'] = 'Livré';
        }
        if ($request->has('unmark_retrieved')) {
            $data['date_retrait'] = null;
        }

        // Dates auto pour les transitions de statut
        if (isset($data['statut_reparation']) && $data['statut_reparation'] !== $repair->statut_reparation) {
            $data = array_merge($data, $this->repairService->autoDateFields($data['statut_reparation']));
        }

        $message = 'Réparation mise à jour.';

        if (($data['statut_reparation'] ?? null) === 'Annulé' && $repair->statut_reparation !== 'Annulé') {
            try {
                $rendu = $this->repairService->annuler(
                    $repair,
                    $request->attributes->get('user')->id,
                    $this->cashSessionService->sessionOuverte($repair->shopId),
                );
            } catch (\DomainException $e) {
                return back()->with('error', $e->getMessage());
            }

            $message = 'Réparation annulée, pièces remises en stock.';
            if ($rendu['caisse'] > 0) {
                $message .= ' À rendre au client : ' . number_format($rendu['caisse'], 0, ',', ' ') . ' F.';
            }
            if ($rendu['hors_caisse'] > 0) {
                $message .= ' À rendre hors caisse : ' . number_format($rendu['hors_caisse'], 0, ',', ' ') . ' F par chèque ou virement.';
            }
            $repair->refresh();
        }

        if (($data['statut_reparation'] ?? null) === 'Livré' && $repair->statut_reparation !== 'Livré') {
            try {
                if (!$this->repairService->livrer($repair, $data)) {
                    $message .= ' Cet appareil avait été mis en vente. Vérifiez qu\'il n\'est plus dans le stock.';
                }
            } catch (\DomainException $e) {
                return back()->with('error', $e->getMessage());
            }

            return back()->with('success', $message);
        }

        $ancienStatut = $repair->statut_reparation;
        $repair->update($data);

        if ($repair->statut_reparation !== $ancienStatut) {
            $this->prevenirChangementStatut($repair);
        }

        return back()->with('success', $message);
    }

    public function destroy(Request $request, string $id)
    {
        $shopId = $request->attributes->get('shopId');
        $repair = Repair::when($shopId, fn($q) => $q->where('shopId', $shopId))->findOrFail($id);

        try {
            $this->repairService->supprimer($repair);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('reparations.liste')->with('success', 'Réparation supprimée.');
    }

    public function printReceipt(Request $request, string $id)
    {
        $shopId = $request->attributes->get('shopId');
        $repair = Repair::with('repairPayments')
            ->when($shopId, fn($q) => $q->where('shopId', $shopId))
            ->findOrFail($id);
        $settings = Settings::where('shopId', $repair->shopId)->first();

        // Recalculer les montants depuis les paiements pour s'assurer de la fraîcheur
        $montantPaye = $repair->repairPayments->sum('montant') ?: $repair->montant_paye;
        $resteAPayer = max(0, $repair->total_reparation - $montantPaye);

        $trackUrl = route('track') . '?numero=' . urlencode($repair->numeroReparation);
        $qrCode   = QrCode::format('svg')->size(120)->errorCorrection('M')->generate($trackUrl);

        return view('dashboard.receipt', compact('repair', 'settings', 'qrCode', 'montantPaye', 'resteAPayer'));
    }

    public function enregistrerPaiement(Request $request, string $id)
    {
        $shopId  = $request->attributes->get('shopId');
        $repair  = Repair::when($shopId, fn($q) => $q->where('shopId', $shopId))->findOrFail($id);
        $user    = $request->attributes->get('user');

        $validated = $request->validate([
            'lignes'           => 'required|array|min:1|max:10',
            'lignes.*.montant' => 'required|numeric|min:0.01|max:99999999',
            'lignes.*.moyen'   => 'required|in:especes,orange_money,moov_money,wave,mtn_money,cheque,virement',
            'lignes.*.notes'   => 'nullable|string|max:200',
        ]);

        $totalLignes = collect($validated['lignes'])->sum(fn($l) => floatval($l['montant']));
        $session     = $this->cashSessionService->sessionOuverte($shopId);

        if (!$session) {
            return back()->with('error', 'La caisse doit être ouverte avant d\'enregistrer un paiement.');
        }

        try {
            DB::transaction(function () use ($repair, $validated, $totalLignes, $user, $session) {
                // Re-lire avec verrou pour éviter le surpaiement concurrent
                $repair = Repair::lockForUpdate()->findOrFail($repair->id);

                if ($totalLignes > $repair->reste_a_payer + 0.01) {
                    throw new \RuntimeException('Le total saisi (' . number_format($totalLignes, 0, ',', ' ') . ' cfa) dépasse le reste à payer (' . number_format($repair->reste_a_payer, 0, ',', ' ') . ' cfa).');
                }

                foreach ($validated['lignes'] as $ligne) {
                    RepairPayment::create([
                        'repair_id'       => $repair->id,
                        'montant'         => floatval($ligne['montant']),
                        'moyen'           => $ligne['moyen'],
                        'notes'           => $ligne['notes'] ?? null,
                        'created_by'      => $user->id,
                        'cash_session_id' => $session->id,
                    ]);
                }

                $nouveauMontantPaye = $repair->repairPayments()->sum('montant');
                $nouveauReste       = max(0.0, $repair->total_reparation - $nouveauMontantPaye);

                $repair->montant_paye  = $nouveauMontantPaye;
                $repair->reste_a_payer = $nouveauReste;

                if ($nouveauReste <= 0) {
                    $repair->etat_paiement = 'Soldé';
                    $repair->reste_a_payer = 0;
                }

                $repair->save();

                $invoice = \App\Models\Invoice::withoutGlobalScopes()
                    ->where('repair_id', $repair->id)
                    ->first();

                if ($invoice) {
                    $invoice->update([
                        'montant_paye'  => $repair->montant_paye,
                        'reste_a_payer' => $repair->reste_a_payer,
                        'statut'        => $repair->reste_a_payer <= 0
                            ? 'soldee'
                            : ($repair->montant_paye > 0 ? 'partielle' : 'en_attente'),
                    ]);
                }
            });
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $montantFormate = number_format($totalLignes, 0, ',', ' ');
        return back()->with('success', "Paiement de {$montantFormate} cfa enregistré.");
    }

    public function exportPdf(Request $request)
    {
        $shopId  = $request->attributes->get('shopId');
        $repairs = Repair::when($shopId, fn($q) => $q->where('shopId', $shopId))
            ->orderBy('date_creation', 'desc')
            ->get();

        $companyInfo = $this->getCompanyInfo($shopId);
        $logoBase64  = $this->getLogoBase64();

        return Pdf::loadView('exports.reparations-pdf', compact('repairs', 'companyInfo', 'logoBase64'))
            ->setPaper('a4', 'landscape')
            ->download('reparations-' . now()->format('Y-m-d') . '.pdf');
    }

}
