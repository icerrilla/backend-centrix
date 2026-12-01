<?php

namespace App\Http\Middleware;

use App\Models\Patrocinio;
use App\Services\AccesoNegocio;
use App\Services\AlcanceOperacion;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ValidarAlcanceOperacion
{
    public function handle(Request $r, Closure $next, string $codigo)
    {
        $a = app(AlcanceOperacion::class);
        if (! $a->soloExtra($r->user(), $codigo) || ! AlcanceOperacion::operativos([$codigo])) {
            return $next($r);
        }
        $nombre = $r->route()->getName();
        $id = $r->route('id');
        $patrocinio = null;
        if (str_starts_with($nombre, 'patrocinios.') && $id) {
            // Mantener 404 si el recurso está completamente fuera de visibilidad.
            Patrocinio::visiblesPara($r->user())->findOrFail($id);
            $patrocinio = (int) $id;
        } elseif ($id) {
            $tabla = match (true) {
                str_starts_with($nombre, 'eventos.') => 'eventos', str_starts_with($nombre, 'hitos.') => 'hitos',
                str_starts_with($nombre, 'aplicados.') => 'beneficios_aplicados', str_starts_with($nombre, 'beneficios.') => 'beneficios',
                str_starts_with($nombre, 'documentos.') => 'documentos', default => null,
            };
            if ($tabla) {
                $fila = DB::table($tabla)->where('id', $id)->firstOrFail();
                $patrocinio = $tabla === 'beneficios_aplicados' ? DB::table('beneficios')->where('id', $fila->beneficio_id)->value('patrocinio_id') : $fila->patrocinio_id;
                $modulo = explode('.', $codigo)[0];
                $acceso = app(AccesoNegocio::class);
                if ($tabla === 'beneficios_aplicados') {
                    $acceso->query($r, 'beneficios', 'BENEFICIOS')->where('id', $fila->beneficio_id)->firstOrFail();
                    $q = DB::table($tabla)->where('id', $id);
                    $acceso->eventoAsociadoVisible($q, $r);
                    $q->firstOrFail();
                } else {
                    $acceso->query($r, $tabla, $modulo)->where('id', $id)->firstOrFail();
                }
            }
        }
        if ($patrocinio) {
            $a->autorizar($r, $codigo, (int) $patrocinio);
        }
        // Validar también el destino al crear o trasladar un registro hijo.
        if (! str_starts_with($nombre, 'patrocinios.') && $r->filled('patrocinio_id')) {
            $r->validate(['patrocinio_id' => ['integer', 'exists:patrocinios,id']]);
            $a->autorizar($r, $codigo, (int) $r->input('patrocinio_id'));
        }

        return $next($r);
    }
}
