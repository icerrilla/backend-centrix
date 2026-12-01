<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patrocinios', function (Blueprint $t) {
            $t->decimal('fee', 18, 2)->nullable();
            $t->json('passion_points')->nullable();
        });
        Schema::table('users', fn (Blueprint $t) => $t->json('alcance_operacion')->nullable());
        Schema::create('patrocinio_marca_acompanante', function (Blueprint $t) {
            $t->foreignId('patrocinio_id')->constrained('patrocinios')->cascadeOnDelete();
            $t->foreignId('marca_id')->constrained('marcas')->restrictOnDelete();
            $t->primary(['patrocinio_id', 'marca_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patrocinio_marca_acompanante');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('alcance_operacion'));
        Schema::table('patrocinios', fn (Blueprint $t) => $t->dropColumn(['fee', 'passion_points']));
    }
};
