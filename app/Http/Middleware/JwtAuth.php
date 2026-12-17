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
            if ($user) {
                $this->setUserOnRequest($request, $user);
                return $next($request);
            }
        }

        return $this->unauthorized($request);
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
