<?php

namespace App\Http\Controllers;

use App\Http\Middleware\JwtAuth;
use App\Models\Shop;
use App\Traits\PdfHelperTrait;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    use PdfHelperTrait;

    public function editPassword()
    {
        return view('dashboard.mot-de-passe');
    }

    public function updatePassword(Request $request)
    {
        $user = $request->attributes->get('user');

        $request->validate([
            'current_password' => ['required', 'string', function ($champ, $valeur, $refuser) use ($user) {
                if (!Hash::check($valeur, $user->password)) {
                    $refuser('Le mot de passe actuel est incorrect.');
                }
            }],
            'password' => 'required|string|min:8|max:255|confirmed|different:current_password',
        ], ['password.different' => 'Le nouveau mot de passe doit être différent de l\'ancien.']);

        $user->update(['password' => Hash::make($request->password)]);

        // JwtAuth ferme les autres sessions ; celle-ci reste ouverte, sous un nouvel identifiant.
        session()->regenerate(true);
        session([JwtAuth::cleEmpreinte($user) => JwtAuth::empreinte($user)]);

        return redirect()->route('mot-de-passe')->with('success', 'Mot de passe modifié. Vos autres appareils sont déconnectés.');
    }

    public function resetPassword(Request $request, string $id)
    {
        $request->validate(['password' => 'required|min:8|max:255']);

        $target = User::findOrFail($id);
        if ($target->role === 'patron') {
            return back()->with('error', 'Impossible de réinitialiser le mot de passe d\'un patron.');
        }

        $target->update(['password' => bcrypt($request->password)]);

        return back()->with('success', "Mot de passe de {$target->email} réinitialisé.");
    }

    public function destroy(Request $request, string $id)
    {
        $authUser = $request->attributes->get('user');
        if ($authUser->id === $id) {
            return back()->with('error', 'Vous ne pouvez pas supprimer votre propre compte.');
        }

        $user = User::findOrFail($id);
        if ($user->role === 'patron') {
            return back()->with('error', 'Impossible de supprimer un patron.');
        }

        $user->shops()->detach();

        try {
            $user->delete();
        } catch (\Illuminate\Database\QueryException $e) {
            return back()->with('error', 'Impossible de supprimer cet utilisateur : il est lié à des réparations ou d\'autres données.');
        }

        return back()->with('success', 'Utilisateur supprimé.');
    }

    public function exportPdf(Request $request)
    {
        $shopIds = Shop::pluck('id')->toArray();
        $users   = User::with('shops')
            ->whereHas('shops', fn($q) => $q->whereIn('shops.id', $shopIds))
            ->orWhere('role', 'patron')
            ->orderBy('nom')
            ->get();

        $companyInfo = $this->getCompanyInfo(null);
        $logoBase64  = $this->getLogoBase64();

        return Pdf::loadView('exports.utilisateurs-pdf', compact('users', 'companyInfo', 'logoBase64'))
            ->setPaper('a4', 'portrait')
            ->download('utilisateurs-' . now()->format('Y-m-d') . '.pdf');
    }

}
