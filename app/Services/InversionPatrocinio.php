<?php

namespace App\Services;

use App\Models\User;

class InversionPatrocinio
{
    public function puedeVer(?User $usuario): bool
    {
        return $usuario && $usuario->tienePermiso('PATROCINIOS.VER_INVERSION') && ($usuario->currentAccessToken()?->can('PATROCINIOS.VER_INVERSION') ?? false);
    }

    public function ocultarBitacora(object $registro): object
    {
        $oculto = false;
        $registro = clone $registro;
        $registro->cambios = $this->filtrar($registro->cambios, $oculto);
        if ($oculto || preg_match('/inversi[oó]n|\bfee\b|\bimporte\b|\bmonto\b/iu', $registro->descripcion ?? '')) {
            $registro->descripcion = 'Se registró una actividad. Los importes se ocultan por permisos.';
        }

        return $registro;
    }

    private function filtrar(mixed $valor, bool &$oculto): mixed
    {
        if (! is_array($valor)) {
            return $valor;
        }
        if (isset($valor['campo'])) {
            $campo = mb_strtolower((string) $valor['campo']);
            if (preg_match('/(^|[.\[\]_])inversion($|[.\[\]_])|fee_monto_respaldo|fee_anterior/u', $campo)) {
                $valor['anterior'] = null;
                $valor['nuevo'] = null;
                $oculto = true;
            } elseif ($campo === 'fee') {
                foreach (['anterior', 'nuevo'] as $key) {
                    if (isset($valor[$key]) && is_numeric($valor[$key])) {
                        $valor[$key] = null;
                        $oculto = true;
                    }
                }
            }
        }
        foreach ($valor as $key => $item) {
            if (in_array((string) $key, ['inversion', 'fee_monto_respaldo', 'fee_anterior'], true) || ($key === 'fee' && is_numeric($item))) {
                $valor[$key] = null;
                $oculto = true;
            } else {
                $valor[$key] = $this->filtrar($item, $oculto);
            }
        }

        return $valor;
    }
}
