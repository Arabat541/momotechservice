<?php

namespace App\Services;

use App\Models\Client;
use App\Models\CreditTransaction;
use Carbon\Carbon;

class RevendeurService
{
    public function getRelevéCompte(Client $client, string $debut, string $fin)
    {
        return CreditTransaction::where('client_id', $client->id)
            ->whereBetween('created_at', [
                Carbon::parse($debut)->startOfDay(),
                Carbon::parse($fin)->endOfDay(),
            ])
            ->orderBy('created_at')
            ->get();
    }
}
