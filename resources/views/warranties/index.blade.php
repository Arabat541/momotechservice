@extends('layouts.dashboard')
@section('page-title', 'Garanties')

@section('content')
<div class="space-y-6">
    <div class="flex items-center justify-between">
        <h1 class="text-2xl font-bold text-gray-900">Garanties pièces détachées</h1>
        <div class="flex items-center gap-2">
            <a href="{{ route('garanties.export.pdf') }}"
               class="bg-red-600 hover:bg-red-700 text-white px-4 py-2 rounded-lg text-sm font-medium flex items-center gap-2">
                <i class="fas fa-file-pdf"></i> Exporter PDF
            </a>
            @if(session('user_role') === 'caissiere' && $regle['duree'] > 0)
            <a href="{{ route('article') }}" title="Choisissez la vente, puis cliquez sur le bouclier"
                class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-lg text-sm font-medium flex items-center gap-2">
                <i class="fas fa-plus"></i> Nouvelle garantie
            </a>
            @endif
        </div>
    </div>

    {{-- Filtres statut --}}
    <div class="flex gap-2 flex-wrap">
        @foreach(['', 'active', 'expiree', 'utilisee'] as $s)
        <a href="{{ route('warranties.index', array_merge(request()->except('vente', 'page'), ['statut' => $s])) }}"
            class="px-4 py-2 rounded-lg text-sm font-medium border transition-colors
            {{ request('statut', '') === $s ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-600 border-gray-300 hover:bg-gray-50' }}">
            {{ [''=>'Toutes','active'=>'Actives','expiree'=>'Expirées','utilisee'=>'Utilisées'][$s] }}
        </a>
        @endforeach
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden">
        <table class="w-full">
            <thead class="bg-gray-50 border-b border-gray-200">
                <tr>
                    <th class="text-left px-6 py-3 text-xs font-semibold text-gray-500 uppercase">Désignation</th>
                    <th class="text-left px-6 py-3 text-xs font-semibold text-gray-500 uppercase">Client</th>
                    <th class="text-left px-6 py-3 text-xs font-semibold text-gray-500 uppercase">Statut</th>
                    <th class="text-left px-6 py-3 text-xs font-semibold text-gray-500 uppercase">Début</th>
                    <th class="text-left px-6 py-3 text-xs font-semibold text-gray-500 uppercase">Expiration</th>
                    <th class="text-right px-6 py-3 text-xs font-semibold text-gray-500 uppercase">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($warranties as $warranty)
                <tr class="hover:bg-gray-50 transition-colors">
                    <td class="px-6 py-4 font-medium text-gray-900 text-sm">{{ $warranty->designation }}</td>
                    <td class="px-6 py-4 text-sm text-gray-600">{{ optional($warranty->client)->nom ?? '—' }}</td>
                    <td class="px-6 py-4">
                        @if($warranty->isActive())
                            <span class="px-2 py-1 text-xs font-medium rounded-full bg-green-100 text-green-700">Active</span>
                        @elseif($warranty->statut === 'utilisee')
                            <span class="px-2 py-1 text-xs font-medium rounded-full bg-gray-100 text-gray-600">Utilisée</span>
                        @else
                            <span class="px-2 py-1 text-xs font-medium rounded-full bg-red-100 text-red-600">Expirée</span>
                        @endif
                    </td>
                    <td class="px-6 py-4 text-sm text-gray-600">{{ \Carbon\Carbon::parse($warranty->date_debut)->format('d/m/Y') }}</td>
                    <td class="px-6 py-4 text-sm {{ $warranty->statut_actuel === 'expiree' ? 'text-red-600 font-medium' : 'text-gray-600' }}">
                        {{ \Carbon\Carbon::parse($warranty->date_expiration)->format('d/m/Y') }}
                        @if($warranty->isActive())
                        <span class="text-xs text-gray-400 ml-1">({{ $warranty->joursRestants() ? "encore {$warranty->joursRestants()} j" : 'dernier jour' }})</span>
                        @endif
                    </td>
                    <td class="px-6 py-4 text-right">
                        <div class="flex items-center justify-end gap-2">
                            <a href="{{ route('warranties.show', $warranty->id) }}" class="text-blue-600 hover:text-blue-800 text-sm"><i class="fas fa-eye"></i></a>
                            <a href="{{ route('warranties.print', $warranty->id) }}" class="text-gray-400 hover:text-gray-700 text-sm" title="Imprimer certificat"><i class="fas fa-print"></i></a>
                        </div>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="6" class="px-6 py-12 text-center text-gray-400">
                        <i class="fas fa-shield-alt text-3xl mb-3 block"></i>
                        Aucune garantie enregistrée.
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
        @if(method_exists($warranties, 'hasPages') && $warranties->hasPages())
        <div class="px-6 py-4 border-t border-gray-100">{{ $warranties->withQueryString()->links() }}</div>
        @endif
    </div>

    @if(session('user_role') === 'patron')
    <div class="bg-blue-50 border border-blue-200 rounded-lg p-4 text-sm text-blue-800">
        <i class="fas fa-info-circle mr-2"></i>
        Vous fixez la durée et les conditions dans <a href="{{ route('parametres') }}" class="font-medium hover:underline">Paramètres</a>. La caissière les applique à chaque vente.
    </div>
    @elseif($regle['duree'] === 0)
    <div class="bg-yellow-50 border border-yellow-200 rounded-lg p-4 text-sm text-yellow-800">
        <i class="fas fa-info-circle mr-2"></i>
        Le patron n'a pas prévu de garantie pour les pièces vendues.
    </div>
    @else
    <div class="bg-blue-50 border border-blue-200 rounded-lg p-4 text-sm text-blue-800">
        <i class="fas fa-info-circle mr-2"></i>
        Pour créer une garantie, ouvrez la liste des ventes et cliquez sur le bouclier <i class="fas fa-shield-alt"></i> de la pièce vendue.
    </div>
    @endif

    {{-- Nouvelle garantie, pour la vente choisie --}}
    @if($vente)
    <div x-data="{ open: true }">
        <div x-show="open" x-transition.opacity class="fixed inset-0 bg-black/50 flex items-center justify-center z-50 p-4">
            <div @click.outside="open = false" class="bg-white rounded-xl shadow-2xl w-full max-w-lg p-6">
                <div class="flex items-center justify-between mb-5">
                    <h2 class="text-lg font-bold text-gray-900">Nouvelle garantie</h2>
                    <button @click="open = false" class="text-gray-400 hover:text-gray-600"><i class="fas fa-times"></i></button>
                </div>
                <form method="POST" action="{{ route('warranties.store') }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="sale_id" value="{{ $vente->id }}">
                    <div class="bg-gray-50 rounded-lg px-4 py-3 text-sm text-gray-700">
                        <div class="font-semibold text-gray-900">{{ $vente->nom }}</div>
                        <div>Vente {{ $vente->numeroVente }} du {{ $vente->date?->format('d/m/Y') }}</div>
                    </div>
                    <div class="text-sm text-gray-700">
                        <div>Durée : <strong>{{ $regle['duree'] }} jours</strong>, du {{ $debut->format('d/m/Y') }} au {{ $fin->format('d/m/Y') }}</div>
                        @if($regle['conditions'])
                        <div class="mt-1">Conditions : {{ $regle['conditions'] }}</div>
                        @endif
                        <p class="text-xs text-gray-400 mt-2">La durée et les conditions sont fixées par le patron.</p>
                    </div>
                    <div class="flex gap-3 pt-2">
                        <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-5 py-2 rounded-lg text-sm font-medium">
                            <i class="fas fa-check mr-2"></i> Créer la garantie
                        </button>
                        <button type="button" @click="open = false" class="text-gray-600 px-5 py-2 rounded-lg border border-gray-300 text-sm">Annuler</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif
</div>
@endsection
