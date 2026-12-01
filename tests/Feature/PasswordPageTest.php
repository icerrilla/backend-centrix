<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\EstablecerPassword;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordPageTest extends TestCase
{
    public function test_email_link_opens_page_and_password_can_only_be_set_once(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['centrix.https_obligatorio' => false, 'centrix.password_url' => 'http://localhost/establecer-password']);
        Artisan::call('migrate', ['--force' => true]);
        $this->seed(DatabaseSeeder::class);
        $user = User::factory()->create([
            'rol_id' => DB::table('roles')->where('codigo', 'ADMIN')->value('id'),
            'requiere_establecer_password' => true,
        ]);
        $token = Password::createToken($user);
        $mail = (new EstablecerPassword($token))->toMail($user);
        $this->assertStringStartsWith('http://localhost/establecer-password?', $mail->actionUrl);
        $page = $this->get($mail->actionUrl)->assertOk()
            ->assertSee('Establece tu contraseña')->assertSee('\\/api\\/reset-password', false)
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->assertStringContainsString("frame-ancestors 'none'", $page->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString($token, $page->getContent());
        $this->assertTrue(Password::tokenExists($user, $token));
        $password = 'Mi-Nueva-Password123!';
        $body = ['email' => $user->email, 'token' => $token, 'password' => $password, 'password_confirmation' => $password];
        $this->postJson('/api/reset-password', $body)->assertOk();
        $this->assertTrue(Hash::check($password, $user->fresh()->password));
        $this->assertFalse($user->fresh()->requiere_establecer_password);
        $this->postJson('/api/reset-password', $body)->assertUnprocessable();
        $this->assertStringNotContainsString($token, json_encode(DB::table('bitacora')->get()));
        $this->assertStringNotContainsString($password, json_encode(DB::table('bitacora')->get()));
    }

    public function test_page_without_link_explains_how_to_access_it(): void
    {
        $this->get('/establecer-password')->assertOk()
            ->assertSee('abre el enlace completo que recibiste por correo')
            ->assertSee('id="password-form" hidden', false);
    }
}
