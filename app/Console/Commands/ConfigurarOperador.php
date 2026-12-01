<?php

namespace App\Console\Commands;

use App\Models\Permiso;
use App\Models\Rol;
use App\Support\CatalogoPermisos;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ConfigurarOperador extends Command
{
    protected $signature = 'centrix:configurar-operador {rol_id=5} {--ver : Muestra el ajuste sin guardarlo}';

    protected $description = 'Asigna al rol Operador todos los permisos de operación y retira accesos administrativos';

    public function handle(): int
    {
        $id = filter_var($this->argument('rol_id'), FILTER_VALIDATE_INT);
        if (! $id || $id < 1) {
            $this->error('Indica un ID de rol válido. No se guardó nada.');

            return self::FAILURE;
        }
        $modulos = ['PATROCINIOS', 'EVENTOS', 'HITOS', 'BENEFICIOS', 'DOCUMENTOS', 'CATALOGO_EMBOTELLADORES', 'CATALOGO_MARCAS', 'CATALOGO_PILARES', 'CATALOGO_CATEGORIAS', 'CATALOGO_TIPOS_BENEFICIO'];
        $esperados = array_values(array_filter(CatalogoPermisos::codigos(), fn ($c) => in_array(explode('.', $c)[0], $modulos, true)));
        if (! in_array('PATROCINIOS.ELIMINAR', $esperados, true)) {
            $this->error('Actualiza CatalogoPermisos.php a semana 3.2: falta PATROCINIOS.ELIMINAR. No se guardó nada.');

            return self::FAILURE;
        }

        return DB::transaction(function () use ($id, $esperados, $modulos) {
            $rol = Rol::whereKey($id)->lockForUpdate()->first();
            if (! $rol || $rol->esAdmin() || (mb_strtoupper(trim($rol->codigo)) !== 'OPERADOR' && mb_strtoupper(trim($rol->nombre)) !== 'OPERADOR')) {
                $this->error('El rol '.$id.' no corresponde a Operador o está protegido. No se guardó nada.');

                return self::FAILURE;
            }
            $permisos = Permiso::disponibles()->whereIn('permisos.codigo', $esperados)->lockForUpdate()->get();
            $faltantes = array_diff($esperados, $permisos->pluck('codigo')->all());
            if ($faltantes) {
                $this->error('Faltan permisos activos: '.implode(', ', $faltantes).'. Ejecuta AccessCatalogSeeder y vuelve a intentar. No se guardó nada.');

                return self::FAILURE;
            }
            $this->line('Rol: '.$rol->id.' — '.$rol->nombre.' ('.$rol->codigo.').');
            $this->line('Permisos: '.$permisos->count().' en '.implode(', ', $modulos).'.');
            $this->line('Sin permisos: USUARIOS, ROLES, PERMISOS, BITACORA y CONFIGURACION.');
            if ($this->option('ver')) {
                $this->info('Vista previa: no se guardó ningún cambio.');

                return self::SUCCESS;
            }
            $antes = $rol->permisos()->orderBy('codigo')->pluck('codigo')->all();
            $rol->permisos()->sync($permisos->modelKeys());
            $nuevos = $rol->permisos()->orderBy('codigo')->pluck('codigo')->all();
            DB::table('bitacora')->insert([
                'usuario_id' => null, 'usuario_nombre' => 'Administración por terminal', 'usuario_login' => 'terminal',
                'modulo' => 'ROLES', 'accion' => 'ASIGNAR_PERMISOS', 'resultado' => 'EXITOSO',
                'descripcion' => 'Se configuró el rol '.$rol->nombre.' desde la terminal con todos los permisos de operación y sin acceso a usuarios, roles, permisos, bitácora ni configuración.',
                'created_at' => now(), 'registro_tipo' => 'ROL', 'registro_id' => $rol->id,
                'cambios' => json_encode($antes === $nuevos ? [] : [['campo' => 'permisos', 'anterior' => $antes, 'nuevo' => $nuevos]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'ip' => null,
            ]);
            $this->info('Permisos del rol '.$rol->id.' actualizados correctamente. Cambio registrado en bitácora.');
            if (! $rol->activo) {
                $this->warn('El rol continúa inactivo; este comando no cambia su estado.');
            }

            return self::SUCCESS;
        });
    }
}
