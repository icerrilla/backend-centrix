<?php

namespace App\Services;

use App\Exceptions\ValidacionNegocio;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AlcanceOperacion
{
    public const EXTRAS = [
        'DOCUMENTOS.DESCARGAR', 'CATALOGO_MARCAS.CREAR', 'PATROCINIOS.VER_INVERSION',
        'PATROCINIOS.CREAR', 'PATROCINIOS.EDITAR', 'PATROCINIOS.PUBLICAR', 'PATROCINIOS.ARCHIVAR',
        'BENEFICIOS.CREAR', 'BENEFICIOS.EDITAR', 'BENEFICIOS.ACTIVAR', 'BENEFICIOS.REGISTRAR',
        'EVENTOS.CREAR', 'EVENTOS.EDITAR', 'EVENTOS.CANCELAR',
        'HITOS.CREAR', 'HITOS.EDITAR', 'HITOS.RETIRAR',
        'DOCUMENTOS.SUBIR', 'DOCUMENTOS.EDITAR', 'DOCUMENTOS.RETIRAR',
    ];

    public static function operativos(array $extras): array
    {
        return array_values(array_diff(array_intersect($extras, self::EXTRAS), ['DOCUMENTOS.DESCARGAR', 'CATALOGO_MARCAS.CREAR', 'PATROCINIOS.VER_INVERSION']));
    }

    public static function resolver(array $datos, ?User $actual): ?array
    {
        $extras = $datos['permisos_extra'] ?? $actual?->permisosExtra() ?? [];
        $alcance = array_key_exists('alcance_operacion', $datos) ? $datos['alcance_operacion'] : $actual?->alcance_operacion;
        if (! self::operativos($extras)) {
            if (isset($datos['alcance_operacion'])) {
                throw ValidacionNegocio::campo('alcance_operacion', 'No se admite alcance sin permisos extra de operación.');
            }

            return null;
        }
        if (! is_array($alcance) || ! in_array($alcance['tipo'] ?? '', ['TODOS', 'PILARES', 'PATROCINIOS'], true)) {
            throw ValidacionNegocio::campo('alcance_operacion', 'Selecciona un alcance de operación válido para los permisos extra.');
        }
        foreach (['pilar_ids' => 'pilares', 'patrocinio_ids' => 'patrocinios'] as $campo => $tabla) {
            $ids = $alcance[$campo] ?? [];
            if (! is_array($ids) || ! array_is_list($ids) || count($ids) !== count(array_unique($ids, SORT_REGULAR))) {
                throw ValidacionNegocio::campo('alcance_operacion', 'Los IDs del alcance deben ser listas sin duplicados.');
            }
            foreach ($ids as $id) {
                if (filter_var($id, FILTER_VALIDATE_INT) === false || $id < 1) {
                    throw ValidacionNegocio::campo('alcance_operacion', 'Los IDs del alcance deben ser enteros positivos.');
                }
            }
            if (DB::table($tabla)->whereIn('id', $ids)->count() !== count($ids)) {
                throw ValidacionNegocio::campo('alcance_operacion', 'Los registros seleccionados en el alcance deben existir.');
            }
            $alcance[$campo] = array_map('intval', $ids);
        }
        if ($alcance['tipo'] === 'PILARES' && ! $alcance['pilar_ids']) {
            throw ValidacionNegocio::campo('alcance_operacion', 'Selecciona al menos un pilar.');
        }
        if ($alcance['tipo'] === 'PATROCINIOS' && ! $alcance['patrocinio_ids']) {
            throw ValidacionNegocio::campo('alcance_operacion', 'Selecciona al menos un patrocinio.');
        }
        if ($alcance['tipo'] === 'PATROCINIOS' && in_array('PATROCINIOS.CREAR', $extras, true)) {
            throw ValidacionNegocio::campo('alcance_operacion', 'Crear patrocinios requiere alcance TODOS o PILARES.');
        }

        return ['tipo' => $alcance['tipo'], 'pilar_ids' => $alcance['tipo'] === 'PILARES' ? $alcance['pilar_ids'] : [], 'patrocinio_ids' => $alcance['tipo'] === 'PATROCINIOS' ? $alcance['patrocinio_ids'] : []];
    }

    public function consulta(User $u)
    {
        $q = DB::table('patrocinios')->select('id');
        $extras = array_filter(self::operativos($u->permisosExtraEfectivos()), fn ($c) => $u->currentAccessToken()?->can($c) ?? false);
        $alcance = $u->alcance_operacion;
        if (! $extras || ! $alcance) {
            return $q->whereRaw('1 = 0');
        }
        $q->whereIn('ambito_id', $u->ambitoIdsVisibles());

        return match ($alcance['tipo']) {
            'TODOS' => $q,
            'PILARES' => $q->whereIn('pilar_id', $alcance['pilar_ids']),
            'PATROCINIOS' => $q->whereIn('id', $alcance['patrocinio_ids']),
            default => $q->whereRaw('1 = 0'),
        };
    }

    public function abarca(User $u, int $id): bool
    {
        return $this->consulta($u)->where('id', $id)->exists();
    }

    public function soloExtra(User $u, string $codigo): bool
    {
        return ! $u->tienePermisoRol($codigo) && in_array($codigo, $u->permisosExtraEfectivos(), true) && ($u->currentAccessToken()?->can($codigo) ?? false);
    }

    public function autorizar(Request $r, string $codigo, int $patrocinio): void
    {
        if ($this->soloExtra($r->user(), $codigo)) {
            abort_unless($this->abarca($r->user(), $patrocinio), 403, 'La operación está fuera de tu alcance.');
        }
    }

    public function destinoPatrocinio(Request $r, string $codigo, array $datos): void
    {
        if (! $this->soloExtra($r->user(), $codigo)) {
            return;
        }
        if (! in_array((int) $datos['ambito_id'], $r->user()->ambitoIdsVisibles(), true)) {
            throw ValidacionNegocio::campo('ambito_id', 'El embotellador está fuera de tus ámbitos.');
        }
        $a = $r->user()->alcance_operacion;
        if ($a['tipo'] === 'PILARES' && ! in_array((int) $datos['pilar_id'], $a['pilar_ids'], true)) {
            throw ValidacionNegocio::campo('pilar_id', 'El pilar está fuera de tu alcance.');
        }
    }
}
