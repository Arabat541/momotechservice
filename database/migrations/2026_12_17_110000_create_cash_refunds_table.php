<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Espèces sorties de la caisse pour rembourser un client (vente à crédit annulée).
    public function up(): void
    {
        Schema::create('cash_refunds', function (Blueprint $table) {
            $table->string('id', 30)->primary();
            $table->string('cash_session_id', 30);
            $table->double('montant');
            $table->string('motif');
            $table->string('created_by', 30);
            $table->timestamps();

            $table->foreign('cash_session_id')->references('id')->on('cash_sessions')->onDelete('cascade');
            $table->foreign('created_by')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_refunds');
    }
};
