<?php

namespace App\Http\Controllers;

use App\Services\AnonymisationService;
use Illuminate\Http\Request;

class DataPrivacyController extends Controller
{
    /** Droit à l'effacement : réservé au patron, dans la boutique choisie ou dans toutes. */
    public function anonymize(Request $request, AnonymisationService $service)
    {
        $validated = $request->validate([
            'telephone' => ['required', 'string', 'max:30', 'regex:/^[\d\+\-\s\(\)]{7,30}$/'],
        ], ['telephone.*' => 'Ce numéro de téléphone n\'est pas valide.']);

        try {
            $total = $service->anonymiser($validated['telephone'], $request->attributes->get('shopId'));
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Données du client effacées ({$total} dossier(s) modifié(s)).");
    }
}
