<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Sin FK: el respaldo sobrevive aunque después se elimine el patrocinio.
        if (! Schema::hasTable('patrocinio_fee_respaldos')) {
            Schema::create('patrocinio_fee_respaldos', function (Blueprint $t) {
                $t->unsignedBigInteger('patrocinio_id')->primary();
                $t->string('patrocinio_nombre');
                $t->decimal('fee_anterior', 18, 2)->nullable();
                $t->timestamp('respaldado_at');
            });
        }
        // Pasos reanudables: MySQL confirma DDL de forma implícita. Aplicar en mantenimiento.
        if (! Schema::hasColumn('patrocinios', 'fee_monto_respaldo')) {
            DB::transaction(function () {
                DB::table('patrocinios')->orderBy('id')->lockForUpdate()->chunkById(200, function ($filas) {
                    foreach ($filas as $p) {
                        DB::table('patrocinio_fee_respaldos')->insertOrIgnore([
                            'patrocinio_id' => $p->id, 'patrocinio_nombre' => $p->nombre, 'fee_anterior' => $p->fee, 'respaldado_at' => now(),
                        ]);
                    }
                });
                if (DB::table('patrocinios')->whereNotIn('id', DB::table('patrocinio_fee_respaldos')->select('patrocinio_id'))->exists()) {
                    throw new RuntimeException('No se pudo completar el respaldo de fees. No se convirtió la columna.');
                }
            });
            Schema::table('patrocinios', fn (Blueprint $t) => $t->renameColumn('fee', 'fee_monto_respaldo'));
        }
        if (! Schema::hasColumn('patrocinios', 'fee')) {
            Schema::table('patrocinios', fn (Blueprint $t) => $t->json('fee')->nullable());
        }
        DB::table('patrocinios')->whereNull('fee')->update(['fee' => '[]']);
        if (DB::table('patrocinios')->exists()) {
            DB::table('bitacora')->insert([
                'usuario_id' => null, 'usuario_nombre' => 'Administración por terminal', 'usuario_login' => 'migracion',
                'modulo' => 'SISTEMA', 'accion' => 'MIGRAR', 'resultado' => 'EXITOSO',
                'descripcion' => 'Se respaldaron los fees monetarios anteriores y se habilitaron listas de productos y servicios sin modificar las inversiones.',
                'registro_tipo' => 'PATROCINIO', 'registro_id' => null, 'created_at' => now(), 'ip' => null,
                'cambios' => json_encode([['campo' => 'fees_convertidos', 'anterior' => null, 'nuevo' => DB::table('patrocinios')->count()]], JSON_THROW_ON_ERROR),
            ]);
        }
    }

    public function down(): void
    {
        // El respaldo durable se conserva. Los fees de texto no se convierten a dinero.
        Schema::table('patrocinios', fn (Blueprint $t) => $t->dropColumn('fee'));
        Schema::table('patrocinios', fn (Blueprint $t) => $t->renameColumn('fee_monto_respaldo', 'fee'));
    }
};
