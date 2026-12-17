<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Article créé en stock quand l'appareil d'une réparation abandonnée est mis en vente. */
    public function up(): void
    {
        Schema::table('repairs', function (Blueprint $table) {
            $table->string('article_vente_id', 30)->nullable()->after('mis_en_vente');
            $table->foreign('article_vente_id')->references('id')->on('stocks')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('repairs', function (Blueprint $table) {
            $table->dropForeign(['article_vente_id']);
            $table->dropColumn('article_vente_id');
        });
    }
};
