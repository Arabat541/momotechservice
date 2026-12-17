<?php

namespace App\Http\Controllers;

use App\Models\Settings;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

class SettingsController extends Controller
{
    public function index(Request $request)
    {
        $shopId = $request->attributes->get('shopId');
        $user = $request->attributes->get('user');

        if ($shopId) {
            $settings = Cache::remember("shop_{$shopId}_settings", 300, fn () =>
                Settings::firstOrCreate(
                    ['shopId' => $shopId],
                    [
                        'companyInfo' => ['nom' => '', 'adresse' => '', 'telephone' => '', 'slogan' => '', 'email' => '', 'whatsapp' => '', 'facebook' => '', 'instagram' => ''],
                        'warranty' => ['duree' => '7', 'conditions' => ''],
                    ]
                )
            );
        } else {
            $settings = new Settings(['companyInfo' => [], 'warranty' => [], 'sms_config' => []]);
        }

        $users = [];
        if ($user->role === 'patron') {
            $users = \App\Models\User::with('shops')->get();
        }

        $shops = $user->role === 'patron'
            ? \App\Models\Shop::with('users')->get()
            : $user->shops()->with('users')->get();

        return view('dashboard.parametres', compact('settings', 'users', 'user', 'shops'));
    }

    public function update(Request $request)
    {
        $shopId = $request->attributes->get('shopId');

        $settings = Settings::where('shopId', $shopId)->first();
        if (!$settings) {
            $settings = Settings::create([
                'shopId' => $shopId,
                'companyInfo' => [],
                'warranty' => [],
            ]);
        }

        $request->validate([
            'nomEntreprise'    => 'nullable|string|max:150',
            'adresse'          => 'nullable|string|max:255',
            'telephone'        => ['nullable', 'string', 'max:30', 'regex:/^[\d\+\-\s\(\)]{0,30}$/'],
            'slogan'           => 'nullable|string|max:255',
            'email'            => 'nullable|email|max:255',
            'whatsapp'         => ['nullable', 'string', 'max:30', 'regex:/^[\d\+\-\s\(\)]{0,30}$/'],
            'facebook'         => 'nullable|url|max:500',
            'instagram'        => 'nullable|url|max:500',
            'duree_garantie'   => 'nullable|integer|min:0|max:3650',
            'message_garantie' => 'nullable|string|max:1000',
            'duree_garantie_piece'      => 'sometimes|required|integer|min:0|max:3650',
            'depart_garantie_piece'     => 'required_with:duree_garantie_piece|in:vente,creation',
            'conditions_garantie_piece' => 'nullable|string|max:500',
        ]);

        $settings->update([
            'companyInfo' => [
                'nom'       => $request->input('nomEntreprise', ''),
                'adresse'   => $request->input('adresse', ''),
                'telephone' => $request->input('telephone', ''),
                'slogan'    => $request->input('slogan', ''),
                'email'     => $request->input('email', ''),
                'whatsapp'  => $request->input('whatsapp', ''),
                'facebook'  => $request->input('facebook', ''),
                'instagram' => $request->input('instagram', ''),
            ],
            'warranty' => array_merge($settings->warranty ?? [], [
                'duree' => $request->input('duree_garantie', '7'),
                'conditions' => $request->input('message_garantie', ''),
            ], $request->has('duree_garantie_piece') ? [
                'piece_duree'      => (int) $request->input('duree_garantie_piece'),
                'piece_depart'     => $request->input('depart_garantie_piece'),
                'piece_conditions' => $request->input('conditions_garantie_piece'),
            ] : []),
        ]);

        Cache::forget("shop_{$shopId}_settings");

        return back()->with('success', 'Paramètres enregistrés.');
    }

    public function updateSms(Request $request)
    {
        $shopId = $request->attributes->get('shopId');

        if (!$shopId) {
            return back()->with('error', 'Choisissez d\'abord une boutique pour régler les SMS.');
        }

        $ancien    = Settings::where('shopId', $shopId)->first()?->sms_config ?? [];
        $validated = $request->validate([
            'sms_enabled'       => ['nullable', 'boolean'],
            'sms_client_id'     => ['required', 'string', 'max:255'],
            'sms_client_secret' => [empty($ancien['client_secret']) ? 'required' : 'nullable', 'string', 'max:255'],
            'sms_sender_name'   => ['nullable', 'string', 'regex:/^[A-Za-z0-9 ]{1,11}$/'],
        ], ['sms_sender_name.regex' => 'Le nom d\'expéditeur doit faire 11 caractères au plus : lettres sans accent, chiffres et espaces.']);

        $actif = (bool) ($validated['sms_enabled'] ?? false);

        Settings::firstOrCreate(['shopId' => $shopId], ['companyInfo' => [], 'warranty' => []])->update([
            'sms_config' => [
                'enabled'       => $actif,
                'client_id'     => $validated['sms_client_id'],
                'client_secret' => isset($validated['sms_client_secret'])
                    ? Crypt::encryptString($validated['sms_client_secret'])
                    : $ancien['client_secret'],
                'sender_name'   => $validated['sms_sender_name'] ?? null,
                // Les appareils prêts avant cette date ne reçoivent pas de relance automatique.
                'active_le'     => $actif ? ($ancien['active_le'] ?? now()->toDateTimeString()) : null,
            ],
        ]);

        Cache::forget("shop_{$shopId}_settings");

        return back()->with('success', $actif ? 'SMS activés.' : 'Réglages SMS enregistrés. Les SMS sont désactivés.');
    }

    public function testerSms(Request $request, SmsService $smsService)
    {
        $shopId    = $request->attributes->get('shopId');
        $validated = $request->validate([
            'sms_test_telephone' => ['required', 'string', 'max:30', 'regex:/^[\d\+\-\s\(\)]{7,30}$/'],
        ]);

        if (!$shopId) {
            return back()->with('error', 'Choisissez d\'abord une boutique pour régler les SMS.');
        }

        [$reussi, $message] = $smsService->tester($validated['sms_test_telephone'], $shopId);

        return back()->with($reussi ? 'success' : 'error', $message);
    }
}
