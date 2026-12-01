<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Services\AlcanceOperacion;
use App\Support\CatalogoPermisos;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $attributes = ['activo' => true, 'bloqueado' => false, 'intentos_fallidos' => 0, 'requiere_establecer_password' => false];

    public function rol(): BelongsTo
    {
        return $this->belongsTo(Rol::class, 'rol_id');
    }

    public function ambitosAsignados(): BelongsToMany
    {
        return $this->belongsToMany(Embotellador::class, 'usuario_embotellador', 'usuario_id', 'embotellador_id');
    }

    public function ambitoIdsVisibles(): array
    {
        return array_values(array_unique([
            Embotellador::nacional()->id, ...$this->ambitosAsignados()->pluck('embotelladores.id')->all(),
        ]));
    }

    public function estado(): string
    {
        return match (true) {
            ! $this->activo => 'INACTIVO', $this->bloqueado => 'BLOQUEADO',
            $this->requiere_establecer_password => 'PENDIENTE', default => 'ACTIVO',
        };
    }

    public function datosAuditoria(): array
    {
        return $this->only(['name', 'apellido_paterno', 'apellido_materno', 'usuario', 'email', 'rol_id', 'activo', 'bloqueado', 'intentos_fallidos', 'ultimo_acceso_at'])
            + ['estado' => $this->estado(), 'ambito_ids' => $this->ambitoIdsVisibles(), 'permisos_extra' => $this->permisosExtra(), 'alcance_operacion' => $this->alcance_operacion];
    }

    public function permisosExtra(): array
    {
        return DB::table('usuario_permiso_extra')->where('user_id', $this->id)->whereIn('codigo', AlcanceOperacion::EXTRAS)->pluck('codigo')->all();
    }

    public function permisosExtraEfectivos(): array
    {
        return $this->rol?->activo ? Permiso::disponibles()->whereIn('codigo', $this->permisosExtra())->pluck('codigo')->all() : [];
    }

    public function tienePermisoRol(string $codigo): bool
    {
        return $this->rol?->activo && in_array($codigo, CatalogoPermisos::codigos(), true) && ($this->rol->esAdmin() || $this->rol->permisos()->disponibles()->where('permisos.codigo', $codigo)->exists());
    }

    public function tienePermiso(string $codigo): bool
    {
        if (! $this->rol?->activo || ! in_array($codigo, CatalogoPermisos::codigos(), true)) {
            return false;
        }

        return $this->rol->esAdmin() || in_array($codigo, $this->permisosExtraEfectivos(), true) || $this->rol->permisos()->disponibles()->where('permisos.codigo', $codigo)->exists();
    }

    public function datosPublicos(bool $incluirPermisos = false): array
    {
        $datos = [
            'id' => $this->id, 'nombre' => $this->name,
            'apellido_paterno' => $this->apellido_paterno, 'apellido_materno' => $this->apellido_materno,
            'usuario' => $this->usuario, 'email' => $this->email,
            'activo' => $this->activo, 'bloqueado' => $this->bloqueado,
            'estado' => $this->estado(), 'ultimo_acceso_at' => $this->ultimo_acceso_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'ambitos' => Embotellador::whereIn('id', $this->ambitoIdsVisibles())->orderByDesc('es_nacional')->orderBy('nombre')->get(['id', 'nombre'])->toArray(),
            'permisos_extra' => $this->permisosExtra(),
            'alcance_operacion' => $this->alcance_operacion,
            'rol' => $this->rol?->only(['id', 'codigo', 'nombre']),
        ];

        if ($incluirPermisos && ! $this->rol?->esAdmin()) {
            $datos['permisos'] = CatalogoPermisos::agrupar(array_unique([...($this->rol?->codigosPermisosEfectivos() ?? []), ...$this->permisosExtraEfectivos()]));
        }

        return $datos;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'intentos_fallidos',
        'requiere_establecer_password',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'alcance_operacion' => 'array',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'activo' => 'boolean',
            'requiere_establecer_password' => 'boolean',
            'bloqueado' => 'boolean',
            'intentos_fallidos' => 'integer',
            'bloqueado_at' => 'datetime',
            'ultimo_acceso_at' => 'datetime',
        ];
    }
}
