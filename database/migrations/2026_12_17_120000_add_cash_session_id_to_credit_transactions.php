<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Caisse dans laquelle un remboursement de dette a été encaissé.
    public function up(): void
    {
        Schema::table('credit_transactions', function (Blueprint $table) {
            $table->string('cash_session_id', 30)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('credit_transactions', function (Blueprint $table) {
            $table->dropIndex(['cash_session_id']);
            $table->dropColumn('cash_session_id');
        });
    }
};
