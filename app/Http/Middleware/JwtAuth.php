<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;

class JwtAuth
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->session()->has('user_id')) {
            $user = User::find($request->session()->get('user_id'));
            if ($user && $this->motDePasseInchange($request, $user)) {
                $this->setUserOnRequest($request, $user);
                return $next($request);
            }
        }

        return $this->unauthorized($request);
    }

    /** Un mot de passe changé ferme les sessions ouvertes avant, sur tous les appareils. */
    private function motDePasseInchange(Request $request, User $user): bool
    {
        $session = $request->session();
        $cle     = self::cleEmpreinte($user);

        if (!$session->has($cle)) {
            $session->put($cle, self::empreinte($user));
        } elseif (!hash_equals($session->get($cle), self::empreinte($user))) {
            $session->flush();
            $session->flash('error', 'Votre mot de passe a changé. Reconnectez-vous.');

            return false;
        }

        return true;
    }

    public static function cleEmpreinte(User $user): string
    {
        return 'empreinte_mdp_' . $user->id;
    }

    /** Le mot de passe chiffré n'est jamais copié tel quel dans la session. */
    public static function empreinte(User $user): string
    {
        return hash('sha256', $user->password);
    }

    private function setUserOnRequest(Request $request, User $user): void
    {
        $request->attributes->set('user', $user);
        $request->attributes->set('userId', $user->id);
        $request->attributes->set('userRole', $user->role);
    }

    private function unauthorized(Request $request)
    {
        if ($request->expectsJson()) {
            return response()->json(['error' => 'Non authentifié'], 401);
        }
        return redirect()->route('login');
    }
}
