<?php

namespace App\Http\Controllers;

use App\Models\PurchaseOrder;
use App\Models\Settings;
use App\Models\Stock;
use App\Models\Supplier;
use App\Services\PurchaseOrderService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PurchaseOrderController extends Controller
{
    public function __construct(private PurchaseOrderService $service) {}

    public function index(Request $request)
    {
        $statut  = $request->query('statut');
        $retard  = $request->boolean('retard');
        $query   = PurchaseOrder::with('supplier')->orderByDesc('date_commande');

        if ($statut) {
            $query->where('statut', $statut);
        }

        if ($retard) {
            $query->whereNotNull('date_livraison_prevue')
                  ->where('date_livraison_prevue', '<', now())
                  ->whereNotIn('statut', ['recu', 'annule']);
        }

        $orders    = $query->paginate(20);
        $enAlerte  = Stock::where('seuil_alerte', '>', 0)
            ->whereColumn('quantite', '<=', 'seuil_alerte')
            ->count();

        return view('purchase-orders.index', compact('orders', 'enAlerte'));
    }

    public function create(Request $request)
    {
        if (!$request->attributes->get('shopId')) {
            return redirect()->route('purchase-orders.index')
                ->with('error', 'Choisissez d\'abord une boutique pour créer un bon de commande.');
        }

        $suppliers = Supplier::where('actif', true)->orderBy('nom')->get();
        // Articles en alerte d'abord, puis par nom.
        $stocks    = Stock::orderBy('nom')->get()->sortByDesc(fn($stock) => $stock->isEnAlerte());

        return view('purchase-orders.create', compact('suppliers', 'stocks'));
    }

    public function store(Request $request)
    {
        $shopId = $request->attributes->get('shopId');
        $user   = $request->attributes->get('user');

        $validated = $request->validate([
            'supplier_id'                   => ['required', 'string', Rule::exists('suppliers', 'id')->where('shopId', $shopId)],
            'date_commande'                 => ['required', 'date'],
            'date_livraison_prevue'         => ['nullable', 'date', 'after_or_equal:date_commande'],
            'notes'                         => ['nullable', 'string', 'max:1000'],
            'lignes'                        => ['required', 'array', 'min:1'],
            'lignes.*.designation'          => ['required', 'string', 'max:255'],
            'lignes.*.quantite_commandee'   => ['required', 'integer', 'min:1'],
            'lignes.*.prix_unitaire_estime' => ['nullable', 'numeric', 'min:0'],
            'lignes.*.stock_id'             => ['nullable', Rule::exists('stocks', 'id')->where('shopId', $shopId)],
        ]);

        try {
            $order = $this->service->creer($validated, $shopId, $user->id);
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('purchase-orders.show', $order->id)
            ->with('success', "Bon de commande {$order->numero} créé.");
    }

    public function show(string $id)
    {
        $order = PurchaseOrder::with(['supplier', 'lines.stock', 'createdBy'])->findOrFail($id);
        return view('purchase-orders.show', compact('order'));
    }

    public function envoyer(string $id)
    {
        $order = PurchaseOrder::findOrFail($id);

        try {
            $this->service->envoyer($order);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Bon de commande marqué comme envoyé.');
    }

    public function reception(Request $request, string $id)
    {
        $order = PurchaseOrder::findOrFail($id);

        $validated = $request->validate([
            'receptions'   => ['required', 'array'],
            'receptions.*' => ['nullable', 'integer', 'min:0'],
            'deja_recues'   => ['nullable', 'array'],
            'deja_recues.*' => ['nullable', 'integer', 'min:0'],
            'prix'          => ['nullable', 'array'],
            'prix.*'        => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);

        try {
            $order = $this->service->recevoirPartiel($order, $validated['receptions'], $validated['deja_recues'] ?? [], $validated['prix'] ?? []);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $msg = $order->statut === 'recu'
            ? 'Commande entièrement reçue.'
            : 'Réception partielle enregistrée.';

        return back()->with('success', $msg);
    }

    public function annuler(string $id)
    {
        $order = PurchaseOrder::findOrFail($id);

        try {
            $this->service->annuler($order);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Bon de commande annulé.');
    }

    public function print(string $id)
    {
        $order = PurchaseOrder::with(['supplier', 'lines.stock', 'createdBy'])->findOrFail($id);
        return view('purchase-orders.print', compact('order'));
    }

    public function exportPdf(Request $request)
    {
        $shopId = $request->attributes->get('shopId');
        $orders = PurchaseOrder::with(['supplier', 'lines'])
            ->when($shopId, fn($q) => $q->where('shopId', $shopId))
            ->orderByDesc('date_commande')
            ->get();

        $settings    = $shopId ? Settings::withoutGlobalScopes()->where('shopId', $shopId)->first() : null;
        $companyInfo = array_merge(['nom' => 'MOMO TECH SERVICE', 'adresse' => '', 'telephone' => ''], $settings?->companyInfo ?? []);
        $logoBase64  = null;
        foreach (['logo-receipt.png', 'logo-app.png'] as $file) {
            $path = public_path('images/' . $file);
            if (file_exists($path)) { $logoBase64 = base64_encode(file_get_contents($path)); break; }
        }

        return Pdf::loadView('exports.bons-commande-pdf', compact('orders', 'companyInfo', 'logoBase64'))
            ->setPaper('a4', 'portrait')
            ->download('bons-commande-' . now()->format('Y-m-d') . '.pdf');
    }
}
