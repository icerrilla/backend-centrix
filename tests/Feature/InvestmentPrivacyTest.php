<?php

namespace Tests\Feature;

use App\Models\Rol;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InvestmentPrivacyTest extends TestCase
{
    private array $admin;
    private User $client;
    private array $headers;
    private int $pilar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['centrix.https_obligatorio' => false]);
        Artisan::call('migrate', ['--force' => true]);
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        $admin = User::factory()->create(['rol_id' => Rol::where('codigo', 'ADMIN')->value('id')]);
        $this->admin = ['Authorization' => 'Bearer '.$admin->createToken('admin')->plainTextToken];
        $this->client = User::factory()->create(['usuario' => 'cliente.privado', 'rol_id' => Rol::where('codigo', 'CLIENTE')->value('id')]);
        $this->headers = ['Authorization' => 'Bearer '.$this->client->createToken('cliente')->plainTextToken];
        $this->pilar = DB::table('pilares')->insertGetId(['nombre' => 'Pilar']);
    }

    private function sponsor(?int $inversion = 120000): int
    {
        $id = $this->postJson('/api/patrocinios', ['nombre' => 'Patrocinio', 'pilar_id' => $this->pilar, 'inversion' => $inversion, 'fee' => ['Producto para asistentes']], $this->admin)->assertCreated()->json('dataResponse.id');
        DB::table('patrocinios')->where('id', $id)->update(['estado' => 'PUBLICADO']);
        return $id;
    }

    private function grant(string ...$codes): void
    {
        $this->client->rol->permisos()->syncWithoutDetaching(DB::table('permisos')->whereIn('codigo', $codes)->pluck('id'));
    }

    public function test_list_detail_sort_and_extra_permission_never_expand_visibility(): void
    {
        $high = $this->sponsor(900000); $low = $this->sponsor(10000);
        foreach (['', '?orden=inversion', '?orden=-inversion'] as $q) $this->getJson('/api/patrocinios'.$q, $this->headers)->assertOk()->assertJsonPath('dataResponse.patrocinios.0.id', $low)->assertJsonPath('dataResponse.patrocinios.0.inversion', null);
        $this->getJson('/api/patrocinios/'.$high, $this->headers)->assertJsonPath('dataResponse.inversion', null)->assertJsonPath('dataResponse.fee', ['Producto para asistentes']);
        $this->getJson('/api/patrocinios?orden=-inversion', $this->admin)->assertJsonPath('dataResponse.patrocinios.0.id', $high)->assertJsonPath('dataResponse.patrocinios.0.inversion', 900000);
        $this->putJson('/api/usuarios/'.$this->client->id, ['nombre' => 'Cliente', 'usuario' => $this->client->usuario, 'email' => $this->client->email, 'rol_id' => $this->client->rol_id, 'permisos_extra' => ['PATROCINIOS.VER_INVERSION']], $this->admin)->assertOk()->assertJsonPath('dataResponse.alcance_operacion', null);
        $this->getJson('/api/patrocinios/'.$high, $this->headers)->assertJsonPath('dataResponse.inversion', 900000);
        $this->getJson('/api/me', $this->headers)->assertJsonPath('dataResponse.usuario.permisos.14.permisos.ver_inversion', true);
        DB::table('patrocinios')->where('id', $high)->update(['estado' => 'BORRADOR']);
        $this->getJson('/api/patrocinios/'.$high, $this->headers)->assertNotFound();
        $limited = ['Authorization' => 'Bearer '.$this->client->createToken('sin-montos', ['PATROCINIOS.CONSULTAR'])->plainTextToken];
        $this->getJson('/api/patrocinios/'.$low, $limited)->assertJsonPath('dataResponse.inversion', null);
        $this->putJson('/api/usuarios/'.$this->client->id, ['nombre' => 'Cliente', 'usuario' => $this->client->usuario, 'email' => $this->client->email, 'rol_id' => $this->client->rol_id, 'permisos_extra' => []], $this->admin)->assertOk();
        $this->getJson('/api/patrocinios/'.$low, $this->headers)->assertJsonPath('dataResponse.inversion', null);
        $this->grant('PATROCINIOS.VER_INVERSION');
        $this->getJson('/api/patrocinios/'.$low, $this->headers)->assertJsonPath('dataResponse.inversion', 10000);
        $login = $this->postJson('/api/login', ['login' => $this->client->usuario, 'password' => 'password']);
        $login->assertOk()->assertJsonPath('dataResponse.usuario.permisos.14.permisos.ver_inversion', true);
    }

    public function test_edit_without_permission_preserves_investment_and_all_write_responses_are_masked(): void
    {
        $id = $this->sponsor();
        DB::table('patrocinios')->where('id', $id)->update(['estado' => 'BORRADOR']);
        $this->grant('PATROCINIOS.CONSULTAR', 'PATROCINIOS.EDITAR', 'PATROCINIOS.CREAR', 'PATROCINIOS.ARCHIVAR');
        $body = ['nombre' => 'Editado', 'pilar_id' => $this->pilar];
        foreach ([[], ['inversion' => null], ['inversion' => 0], ['inversion' => 12345], ['inversion' => 'ignorar']] as $change) {
            $this->putJson('/api/patrocinios/'.$id, $body + $change, $this->headers)->assertOk()->assertJsonPath('dataResponse.inversion', null);
            $this->assertEquals(120000, DB::table('patrocinios')->where('id', $id)->value('inversion'));
        }
        $this->postJson('/api/patrocinios', $body + ['inversion' => 4444], $this->headers)->assertCreated()->assertJsonPath('dataResponse.inversion', null);
        $this->assertNull(DB::table('patrocinios')->latest('id')->value('inversion'));
        $this->post('/api/patrocinios/'.$id.'/imagen', ['archivo' => UploadedFile::fake()->image('portada.png')], $this->headers)->assertOk()->assertJsonPath('dataResponse.inversion', null);
        DB::table('patrocinios')->where('id', $id)->update(['estado' => 'PUBLICADO']);
        $this->patchJson('/api/patrocinios/'.$id.'/estado', ['estado' => 'ARCHIVADO'], $this->headers)->assertOk()->assertJsonPath('dataResponse.inversion', null);
        $this->grant('PATROCINIOS.VER_INVERSION');
        $this->putJson('/api/patrocinios/'.$id, $body + ['inversion' => 150000], $this->headers)->assertOk()->assertJsonPath('dataResponse.inversion', 150000);
        $changes = json_decode(DB::table('bitacora')->latest('id')->value('cambios'), true);
        $this->assertSame(150000, collect($changes)->firstWhere('campo', 'inversion')['nuevo']);
    }

    public function test_fee_text_validation_preservation_and_clear(): void
    {
        $body = ['nombre' => 'Prueba', 'pilar_id' => $this->pilar];
        foreach ([250000, null, [''], [str_repeat('x', 121)], ['Producto', ' producto ']] as $fee) $this->postJson('/api/patrocinios', $body + ['fee' => $fee], $this->admin)->assertUnprocessable();
        $id = $this->postJson('/api/patrocinios', $body + ['fee' => [' Producto ', 'Servicio']], $this->admin)->assertCreated()->assertJsonPath('dataResponse.fee', ['Producto', 'Servicio'])->json('dataResponse.id');
        $this->putJson('/api/patrocinios/'.$id, $body, $this->admin)->assertJsonPath('dataResponse.fee', ['Producto', 'Servicio']);
        $this->putJson('/api/patrocinios/'.$id, $body + ['fee' => []], $this->admin)->assertJsonPath('dataResponse.fee', []);
    }

    public function test_audit_hides_current_historical_and_nested_amounts_without_changing_storage(): void
    {
        $this->grant('BITACORA.CONSULTAR');
        $changes = [['campo' => 'inversion', 'anterior' => 11111, 'nuevo' => 22222], ['campo' => 'fee', 'anterior' => '250000.00', 'nuevo' => ['Producto']], ['campo' => 'ficha', 'anterior' => ['inversion' => 33333], 'nuevo' => ['inversion' => 44444, 'fee_monto_respaldo' => 55555]]];
        $id = DB::table('bitacora')->insertGetId(['modulo' => 'PATROCINIOS', 'accion' => 'EDITAR', 'resultado' => 'EXITOSO', 'descripcion' => 'Se cambió la inversión de 11111 a 22222.', 'cambios' => json_encode($changes)]);
        $r = $this->getJson('/api/bitacora?modulo=PATROCINIOS', $this->headers)->assertOk();
        foreach (['11111', '22222', '250000', '33333', '44444', '55555'] as $amount) $this->assertStringNotContainsString($amount, $r->getContent());
        $this->assertSame($changes, json_decode(DB::table('bitacora')->where('id', $id)->value('cambios'), true));
        $this->grant('PATROCINIOS.VER_INVERSION');
        $this->getJson('/api/bitacora?modulo=PATROCINIOS', $this->headers)->assertOk()->assertJsonPath('dataResponse.registros.0.cambios.0.nuevo', 22222);
    }

    public function test_operator_gets_permission_initially_but_later_revocation_is_preserved(): void
    {
        $op = Rol::where('codigo', 'OPERADOR')->firstOrFail();
        $ver = DB::table('permisos')->where('codigo', 'PATROCINIOS.VER_INVERSION')->value('id');
        $this->assertTrue($op->permisos()->where('permisos.id', $ver)->exists());
        $this->assertFalse($this->client->rol->permisos()->where('permisos.id', $ver)->exists());
        $op->permisos()->detach($ver);
        $this->seed(DatabaseSeeder::class);
        $this->assertFalse($op->permisos()->where('permisos.id', $ver)->exists());
    }

    public function test_upgrade_grants_existing_operator_id_five_only_the_new_permission_and_audits_it(): void
    {
        $op = Rol::forceCreate(['id' => 5, 'codigo' => 'OPERADOR_LOCAL', 'nombre' => 'Operador']);
        $previo = DB::table('permisos')->where('codigo', 'EVENTOS.CREAR')->value('id');
        $op->permisos()->attach($previo);
        $ver = DB::table('permisos')->where('codigo', 'PATROCINIOS.VER_INVERSION')->value('id');
        DB::table('rol_permiso')->where('permiso_id', $ver)->delete();
        DB::table('permisos')->where('id', $ver)->delete();
        $this->seed(DatabaseSeeder::class);
        $this->assertSame(['EVENTOS.CREAR', 'PATROCINIOS.VER_INVERSION'], $op->codigosPermisosEfectivos());
        $this->assertDatabaseHas('bitacora', ['modulo' => 'ROLES', 'accion' => 'ASIGNAR_PERMISOS', 'registro_id' => 5]);
        $ver = DB::table('permisos')->where('codigo', 'PATROCINIOS.VER_INVERSION')->value('id');
        $op->permisos()->detach($ver);
        $this->seed(DatabaseSeeder::class);
        $this->assertSame(['EVENTOS.CREAR'], $op->codigosPermisosEfectivos());
    }
}
