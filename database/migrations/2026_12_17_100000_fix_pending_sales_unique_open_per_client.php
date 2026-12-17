<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // La règle voulue est « une seule vente OUVERTE par client et par boutique ».
    // L'ancien index incluait le statut : il limitait aussi à une seule vente
    // validée et une seule annulée. La colonne calculée vaut NULL dès que la vente
    // n'est plus en attente, et un index unique accepte plusieurs NULL.
    public function up(): void
    {
        Schema::table('pending_sales', function (Blueprint $table) {
            $table->string('open_client_id', 25)
                ->storedAs("CASE WHEN statut = 'en_attente' THEN client_id END");
            $table->unique(['shopId', 'open_client_id'], 'unique_open_sale_per_client');
            $table->dropUnique('unique_open_per_client');
        });
    }

    // Échoue si un client a déjà plusieurs ventes validées ou annulées :
    // l'ancien index ne peut alors pas être recréé sans perdre de données.
    public function down(): void
    {
        Schema::table('pending_sales', function (Blueprint $table) {
            $table->unique(['shopId', 'client_id', 'statut'], 'unique_open_per_client');
            $table->dropUnique('unique_open_sale_per_client');
            $table->dropColumn('open_client_id');
        });
    }
};
