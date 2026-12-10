<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TesterAccess;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Ganti peran penguji: otorisasi server, identitas penguji dipertahankan, lima peran,
 * penolakan anonim, dan tidak ada kredensial di HTML/JavaScript.
 */
class TesterRoleSwitchTest extends TestCase
{
    private const TESTER_PASSWORD = 'Penguji-Uji-2026-xyz';

    /** Staging: APP_ENV=production, APP_DEBUG=false. Mode "production" membuat CSRF aktif; dimatikan kecuali $csrf=true. */
    private function stagingMode(array $extra = [], bool $csrf = false): void
    {
        if (! $csrf) {
            $this->withoutMiddleware(ValidateCsrfToken::class);
        }
        $this->app['env'] = 'production';
        config(array_merge([
            'app.debug' => false,
            'tester.enabled' => true,
            'tester.anonymous' => false,
            'tester.mock_sso' => true,
        ], $extra));
    }

    /** Akun biasa (bukan penguji) yang dibuat sendiri oleh tes, sehingga tes tidak bergantung pada isi database. */
    private function regularUser(string $role = 'admin'): User
    {
        $user = new User;
        $user->forceFill([
            'name' => 'Pengguna Biasa Uji '.$role,
            'email' => 'biasa-'.$role.'-'.bin2hex(random_bytes(3)).'@staging.invalid',
            'password' => 'Biasa-Uji-2026-ok',
            'role' => $role,
            'is_active' => true,
        ])->save();

        return $user;
    }

    private function makeTester(string $suffix = 'a'): User
    {
        return app(TesterAccess::class)->provisionTester("penguji-{$suffix}@staging.invalid", self::TESTER_PASSWORD, 'Penguji Uji')['user'];
    }

    public function test_csrf_is_enforced_in_staging_before_any_role_logic(): void
    {
        $this->stagingMode([], true);
        $this->post(route('tester.switch', 'admin'))->assertStatus(419);
        $this->assertGuest();
    }

    public function test_anonymous_visitor_is_denied_for_every_role_in_staging(): void
    {
        $this->stagingMode();

        foreach (array_keys(config('tester.personas')) as $role) {
            $this->post(route('tester.switch', $role))->assertForbidden();
            $this->assertGuest();
        }
        $this->post(route('tester.return'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_denied_tester_requests_do_not_consume_the_login_throttle(): void
    {
        // Penghitung throttle numerik (mis. throttle:5,1 pada /login) dibagi per IP; ganti peran memakai pembatas bernama sendiri.
        $this->stagingMode();
        for ($i = 0; $i < 8; $i++) {
            $this->post(route('tester.switch', 'admin'))->assertForbidden();
        }

        $user = $this->regularUser('asn_learner');
        $this->post('/login', ['email' => $user->email, 'password' => 'Biasa-Uji-2026-ok'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_feature_is_invisible_404_when_disabled_default_production(): void
    {
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->app['env'] = 'production';
        config(['app.debug' => false, 'tester.enabled' => null, 'tester.anonymous' => null, 'tester.mock_sso' => null]);

        $this->post(route('tester.switch', 'admin'))->assertNotFound();
        $this->post(route('auth.sso.mock'))->assertNotFound();
        $this->post(route('auth.google.mock'))->assertNotFound();

        $html = $this->get('/login')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-quick-access', $html);
        $this->assertStringNotContainsString('/tester/switch', $html);
        $this->assertStringNotContainsString('Simulasi Masuk SSO', $html);
    }

    public function test_authenticated_non_tester_cannot_switch_roles(): void
    {
        $this->stagingMode();
        $admin = $this->regularUser('admin');

        $this->actingAs($admin)->post(route('tester.switch', 'admin'))->assertForbidden();
        // Id asal yang dipalsukan di sesi tidak membuat akun biasa menjadi penguji.
        $this->actingAs($admin)->withSession([TesterAccess::SESSION_ORIGIN => $admin->id])
            ->post(route('tester.switch', 'pimpinan'))->assertForbidden();
        $this->assertAuthenticatedAs($admin);
    }

    public function test_tester_can_switch_to_all_five_roles_and_return(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();
        $expected = ['admin' => 'admin', 'peserta' => 'asn_learner', 'trainer' => 'narasumber', 'admin_opd' => 'admin_opd', 'pimpinan' => 'pimpinan'];
        $this->assertCount(5, config('tester.personas'));

        $this->actingAs($tester);
        foreach ($expected as $key => $role) {
            $this->post(route('tester.switch', $key))->assertRedirect(route('dashboard'));

            $user = auth()->user();
            $this->assertSame($role, $user->role, "peran {$key}");
            $this->assertSame('persona', $user->tester_kind);
            $this->assertTrue((bool) $user->is_active);
            $this->assertNotSame($tester->id, $user->id);
            // Identitas penguji asal tetap tersimpan di sesi server.
            $this->assertSame($tester->id, session(TesterAccess::SESSION_ORIGIN));
            $this->assertSame($key, session(TesterAccess::SESSION_PERSONA));

            // Dashboard peran dapat dirender (ikuti redirect).
            $this->followingRedirects()->get('/dashboard')->assertOk();
        }

        $this->post(route('tester.return'))->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($tester);
        $this->assertNull(session(TesterAccess::SESSION_ORIGIN));
        $this->assertNull(session(TesterAccess::SESSION_PERSONA));
    }

    public function test_switch_rechecks_permission_every_time(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();

        $this->actingAs($tester)->post(route('tester.switch', 'admin'))->assertRedirect();
        $this->assertSame('admin', auth()->user()->role);

        // Izin dicabut di tengah sesi: perpindahan berikutnya ditolak dan kembali mengakhiri sesi.
        $tester->forceFill(['tester_kind' => null])->save();
        $this->post(route('tester.switch', 'pimpinan'))->assertForbidden();
        $this->assertSame('admin', auth()->user()->role, 'peran tidak berubah setelah penolakan');

        $this->post(route('tester.return'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_deactivated_tester_is_rejected(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();
        $tester->forceFill(['is_active' => false])->save();

        // Akun nonaktif dikeluarkan oleh middleware CheckActive sebelum sampai ke pengendali.
        $this->actingAs($tester)->post(route('tester.switch', 'admin'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_unknown_role_is_404_and_get_is_not_allowed(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();

        $this->actingAs($tester)->post(route('tester.switch', 'superuser'))->assertNotFound();
        $this->actingAs($tester)->get('/tester/switch/admin')->assertStatus(405);
    }

    public function test_persona_accounts_cannot_login_with_a_password(): void
    {
        $this->stagingMode();
        $persona = app(TesterAccess::class)->ensurePersona('admin');
        $persona->forceFill(['password' => 'Password-Persona-Uji-1'])->save();

        $this->post('/login', ['email' => $persona->email, 'password' => 'Password-Persona-Uji-1'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_normal_production_login_still_works_with_debug_off(): void
    {
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->app['env'] = 'production';
        config(['app.debug' => false, 'tester.enabled' => null]);
        $user = new User;
        $user->forceFill([
            'name' => 'Pengguna Uji Login', 'email' => 'login-uji@staging.invalid', 'password' => 'Login-Normal-2026-ok',
            'role' => 'asn_learner', 'is_active' => true,
        ])->save();

        $this->post('/login', ['email' => 'login-uji@staging.invalid', 'password' => 'Login-Normal-2026-ok'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_mock_sso_is_protected_and_ignores_request_identity(): void
    {
        // Staging tanpa izin penguji
        $this->stagingMode();
        $this->post(route('auth.sso.mock'), ['email' => 'siapa-saja@example.test'])->assertForbidden();
        $this->post(route('auth.google.mock'))->assertForbidden();
        $this->assertGuest();

        // Staging dengan flag simulasi dimatikan
        config(['tester.mock_sso' => false]);
        $tester = $this->makeTester();
        $this->actingAs($tester)->post(route('auth.sso.mock'))->assertNotFound();

        // Penguji berizin: tetap hanya akun peran sintetis, identitas dari request diabaikan
        config(['tester.mock_sso' => true]);
        $admin = $this->regularUser('admin');
        $this->actingAs($tester)->post(route('auth.sso.mock'), ['email' => $admin->email, 'nip' => '000'])->assertRedirect();
        $this->assertSame('persona', auth()->user()->tester_kind);
        $this->assertNotSame($admin->id, auth()->id());
        $this->assertNotNull(auth()->user()->sso_provider);
    }

    public function test_local_mode_allows_anonymous_quick_access_and_logout_on_return(): void
    {
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->app['env'] = 'local';
        config(['tester.enabled' => null, 'tester.anonymous' => null]);

        $this->post(route('tester.switch', 'pimpinan'))->assertRedirect(route('dashboard'));
        $this->assertSame('pimpinan', auth()->user()->role);
        $this->assertTrue((bool) session(TesterAccess::SESSION_ANONYMOUS));

        $this->post(route('tester.return'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_widget_only_for_testers_and_contains_no_credentials(): void
    {
        $this->stagingMode();
        $this->assertStringNotContainsString('data-tester-switcher', $this->get('/')->getContent());

        $tester = $this->makeTester();
        $this->actingAs($tester)->post(route('tester.switch', 'peserta'));
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('data-tester-switcher', $html);
        $this->assertSame(5, substr_count($html, '/tester/switch/'));
        $this->assertStringContainsString(route('tester.return'), $html);
        $this->assertStringNotContainsString(self::TESTER_PASSWORD, $html);
        $this->assertStringNotContainsString($tester->email, $html);
        $this->assertDoesNotMatchRegularExpression('/type="hidden"[^>]+name="password"/i', $html);
    }

    public function test_provision_command_is_idempotent_and_never_prints_the_password(): void
    {
        $this->stagingMode(['tester.email' => 'penguji-cmd@staging.invalid', 'tester.password' => 'Rahasia-Penguji-2026!', 'tester.name' => 'Penguji Cmd']);

        $this->assertSame(0, Artisan::call('lms:tester-provision'));
        $first = Artisan::output();
        $this->assertSame(0, Artisan::call('lms:tester-provision'));
        $second = Artisan::output();

        $this->assertStringNotContainsString('Rahasia-Penguji-2026!', $first.$second);
        $this->assertSame(1, User::where('email', 'penguji-cmd@staging.invalid')->where('tester_kind', 'tester')->count());
        $this->assertSame(5, User::where('tester_kind', 'persona')->where('email', 'like', 'persona-%@tester.invalid')->count());

        // Email milik akun biasa tidak boleh "diambil alih" menjadi penguji.
        $admin = $this->regularUser('admin');
        config(['tester.email' => $admin->email]);
        $this->assertSame(1, Artisan::call('lms:tester-provision'));
        $this->assertNull($admin->fresh()->tester_kind);

        // Password lemah ditolak.
        config(['tester.email' => 'penguji-lemah@staging.invalid', 'tester.password' => 'pendek']);
        $this->assertSame(1, Artisan::call('lms:tester-provision'));
        $this->assertDatabaseMissing('users', ['email' => 'penguji-lemah@staging.invalid']);
    }
}
