@extends('layouts.dashboard')
@section('page-title', 'Mot de passe')

@section('content')
<div class="max-w-xl mx-auto space-y-6">
    <form method="POST" action="{{ route('mot-de-passe.update') }}" class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 space-y-4">
        @csrf
        @method('PUT')
        <h1 class="text-lg font-semibold text-gray-900">Changer mon mot de passe</h1>

        @foreach([
            ['current_password', 'Mot de passe actuel', 'current-password', null],
            ['password', 'Nouveau mot de passe (8 caractères minimum)', 'new-password', 8],
            ['password_confirmation', 'Répéter le nouveau mot de passe', 'new-password', 8],
        ] as [$champ, $libelle, $autocomplete, $minimum])
        <div>
            <label for="{{ $champ }}" class="block text-sm font-medium text-gray-700 mb-1">{{ $libelle }}</label>
            <input type="password" id="{{ $champ }}" name="{{ $champ }}" required autocomplete="{{ $autocomplete }}"
                   @if($minimum) minlength="{{ $minimum }}" @endif maxlength="255"
                   class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-blue-500">
        </div>
        @endforeach

        <p class="text-sm text-gray-500">Vos autres appareils connectés devront se reconnecter avec le nouveau mot de passe.</p>

        <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-5 py-2 rounded-lg text-sm font-medium">
            <i class="fas fa-key mr-2"></i>Changer le mot de passe
        </button>
    </form>
</div>
@endsection
