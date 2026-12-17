<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<style>
* { margin:0; padding:0; box-sizing:border-box; }
body { font-family: DejaVu Sans, sans-serif; font-size:10px; color:#1e293b; padding:24px; }
table { width:100%; border-collapse:collapse; font-size:9px; }
.ventes { table-layout:fixed; }
thead th { background:#f1f5f9; padding:6px 8px; text-align:left; font-size:8px; text-transform:uppercase; color:#64748b; font-weight:700; border-bottom:1px solid #cbd5e1; }
thead th.right { text-align:right; }
tbody tr:nth-child(even) { background:#f8fafc; }
tbody td { padding:5px 8px; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
tbody td.right { text-align:right; }
tfoot td { padding:6px 8px; font-weight:700; border-top:2px solid #cbd5e1; background:#f1f5f9; }
tfoot td.right { text-align:right; }
.footer { margin-top:20px; border-top:1px solid #e2e8f0; padding-top:8px; font-size:8px; color:#9ca3af; text-align:center; }
.badge { display:inline-block; padding:2px 5px; border-radius:3px; font-size:7px; font-weight:700; }
.badge-green { background:#dcfce7; color:#15803d; }
.badge-orange { background:#ffedd5; color:#c2410c; }
</style>
</head>
<body>

@php $reportTitle = 'VENTES D\'ARTICLES'; @endphp
@include('reports._pdf_header')

{{-- Un tableau par page : un seul grand tableau prend deux fois plus de temps et de mémoire. --}}
@foreach($ventes->chunk(20) as $page)
<table class="ventes" style="{{ $loop->last ? '' : 'page-break-after:always;' }}">
    <thead>
        <tr>
            <th style="width:9%;">Date</th>
            <th style="width:25%;">Article</th>
            <th style="width:19%;">Client</th>
            <th class="right" style="width:6%;">Qté</th>
            <th class="right" style="width:11%;">Prix unit. (F)</th>
            <th class="right" style="width:11%;">Total (F)</th>
            <th style="width:10%;">Mode paiement</th>
            <th style="width:9%;">Statut</th>
        </tr>
    </thead>
    <tbody>
        @foreach($page as $v)
        <tr>
            <td>{{ \Carbon\Carbon::parse($v->date)->format('d/m/Y') }}</td>
            <td style="font-weight:700;">{{ $v->nom }}</td>
            <td>{{ $v->client ?: '—' }}</td>
            <td class="right">{{ $v->quantite }}</td>
            <td class="right">{{ number_format($v->prixVente, 0, ',', ' ') }}</td>
            <td class="right" style="font-weight:700;">{{ number_format($v->total, 0, ',', ' ') }}</td>
            <td>{{ $v->mode_paiement === 'credit' ? 'Crédit' : 'Comptant' }}</td>
            <td>
                @if($v->statut === 'soldee')
                <span class="badge badge-green">Soldée</span>
                @else
                <span class="badge badge-orange">Crédit</span>
                @endif
            </td>
        </tr>
        @endforeach
    </tbody>
</table>
@endforeach

@if($ventes->isEmpty())
<p style="text-align:center; color:#94a3b8; padding:12px;">Aucune vente sur cette période.</p>
@endif

<table>
    <tfoot>
        <tr>
            <td>TOTAL CA ({{ $ventes->count() }} vente(s))</td>
            <td class="right" style="color:#16a34a;">{{ number_format($ventes->sum('total'), 0, ',', ' ') }} F</td>
        </tr>
    </tfoot>
</table>

<div class="footer">Généré le {{ now()->format('d/m/Y à H:i') }} — {{ $companyInfo['nom'] ?? 'MOMO TECH SERVICE' }}</div>
</body>
</html>
