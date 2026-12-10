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

    protected function setUp(): void
    {
        parent::setUp();
        // Tes tidak boleh bergantung pada akun peran yang mungkin sudah dibuat di database lokal/VPS
        // (mis. lewat akses cepat). Dihapus di dalam transaksi tes, sehingga dibatalkan saat tes selesai.
        User::where('tester_kind', 'persona')->delete();
    }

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

        // Izin dicabut di tengah sesi: request berikutnya (apa pun, termasuk perpindahan) mengakhiri sesi uji.
        $tester->forceFill(['tester_kind' => null])->save();
        $this->post(route('tester.switch', 'pimpinan'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->post(route('tester.return'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /** Penguji berizin membuka sesi sebagai Administrator, lalu halaman admin biasa terbuka. */
    private function becomeAdminPersona(User $tester): void
    {
        $this->actingAs($tester)->post(route('tester.switch', 'admin'))->assertRedirect(route('dashboard'));
        $this->assertSame('admin', auth()->user()->role);
        $this->get('/admin')->assertOk();
    }

    private function assertSessionEnded(): void
    {
        // Akses admin langsung hilang, sesi berakhir, dan tidak ada identitas yang tersisa.
        $this->get('/admin')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNull(session(TesterAccess::SESSION_PERSONA));
        $this->assertNull(session(TesterAccess::SESSION_ORIGIN));
        $this->get('/admin')->assertRedirect(route('login'));
    }

    public function test_persona_admin_loses_admin_pages_when_tester_permission_is_revoked(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();
        $this->becomeAdminPersona($tester);

        $tester->forceFill(['tester_kind' => null])->save();

        $this->assertSessionEnded();
    }

    public function test_persona_admin_loses_admin_pages_when_tester_account_is_deactivated(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();
        $this->becomeAdminPersona($tester);

        $tester->forceFill(['is_active' => false])->save();

        $this->assertSessionEnded();
    }

    public function test_persona_admin_loses_admin_pages_when_feature_is_switched_off(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();
        $this->becomeAdminPersona($tester);

        config(['tester.enabled' => false]);

        $this->assertSessionEnded();
    }

    public function test_persona_admin_loses_admin_pages_when_tester_account_is_deleted(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();
        $this->becomeAdminPersona($tester);

        $tester->delete();

        $this->assertSessionEnded();
    }

    public function test_persona_session_ended_for_json_requests_with_401(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();
        $this->becomeAdminPersona($tester);
        $tester->forceFill(['tester_kind' => null])->save();

        $this->getJson('/admin')->assertStatus(401);
        $this->assertGuest();
    }

    public function test_persona_session_is_rejected_when_persona_account_was_changed_outside_the_switch(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();

        // Persona peserta dinaikkan menjadi admin di luar jalur ganti peran: tidak boleh dipercaya.
        $this->actingAs($tester)->post(route('tester.switch', 'peserta'))->assertRedirect();
        auth()->user()->forceFill(['role' => 'admin'])->save();

        $this->assertSessionEnded();
    }

    public function test_persona_identity_without_valid_session_markers_is_rejected(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();
        $access = app(TesterAccess::class);
        $adminPersona = $access->ensurePersona('admin');
        $ordinary = $this->regularUser('admin');

        // Tanpa penanda sesi sama sekali.
        $this->actingAs($adminPersona)->get('/admin')->assertRedirect(route('login'));
        $this->assertGuest();

        // Asal dipalsukan: id akun biasa bukan penguji.
        $this->actingAs($adminPersona)
            ->withSession([TesterAccess::SESSION_PERSONA => 'admin', TesterAccess::SESSION_ORIGIN => $ordinary->id])
            ->get('/admin')->assertRedirect(route('login'));
        $this->assertGuest();

        // Penanda anonim dipalsukan di luar local/testing (sekalipun konfigurasi anonim keliru aktif).
        config(['tester.anonymous' => true]);
        $this->actingAs($adminPersona)
            ->withSession([TesterAccess::SESSION_PERSONA => 'admin', TesterAccess::SESSION_ANONYMOUS => true])
            ->get('/admin')->assertRedirect(route('login'));
        $this->assertGuest();

        // Penanda peran tidak cocok dengan akun yang dipakai.
        $this->actingAs($adminPersona)
            ->withSession([TesterAccess::SESSION_PERSONA => 'pimpinan', TesterAccess::SESSION_ORIGIN => $tester->id])
            ->get('/admin')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_valid_persona_session_keeps_working_on_every_request(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();
        $this->becomeAdminPersona($tester);

        // Beberapa request berturut-turut: sesi tetap sah selama penguji berizin.
        $this->get('/admin')->assertOk();
        $this->get('/admin')->assertOk();
        $this->assertSame('persona', auth()->user()->tester_kind);
    }

    public function test_anonymous_access_is_impossible_in_production_even_if_flag_is_wrongly_enabled(): void
    {
        // Konfigurasi keliru: anonim dinyalakan di production.
        $this->stagingMode(['tester.anonymous' => true]);
        $this->assertFalse(app(TesterAccess::class)->anonymousAllowed());

        foreach (array_keys(config('tester.personas')) as $role) {
            $this->post(route('tester.switch', $role))->assertForbidden();
            $this->assertGuest();
        }
        $this->post(route('auth.sso.mock'))->assertForbidden();
        $this->post(route('auth.google.mock'))->assertForbidden();
        $this->assertGuest();

        // Tombol tetap terkunci bagi pengunjung.
        $html = $this->get('/login')->assertOk()->getContent();
        $this->assertSame(10, preg_match_all('#<form[^>]+/tester/switch/[^>]*>(.*?)</form>#s', $html, $forms), '5 peran x 2 kelompok');
        foreach ($forms[1] as $form) {
            $this->assertMatchesRegularExpression('/<button[^>]*\sdisabled/', $form, 'tombol akses cepat terkunci bagi pengunjung');
        }

        // Penguji berizin tetap dapat memakai kelima peran pada konfigurasi yang sama.
        $tester = $this->makeTester();
        $this->actingAs($tester);
        foreach (array_keys(config('tester.personas')) as $role) {
            $this->post(route('tester.switch', $role))->assertRedirect(route('dashboard'));
            $this->assertSame('persona', auth()->user()->tester_kind);
        }
    }

    public function test_anonymous_flag_cannot_enable_anything_when_feature_is_otherwise_off_in_production(): void
    {
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->app['env'] = 'production';
        config(['app.debug' => false, 'tester.enabled' => null, 'tester.anonymous' => true, 'tester.mock_sso' => null]);

        $this->assertFalse(app(TesterAccess::class)->anonymousAllowed());
        $this->post(route('tester.switch', 'admin'))->assertNotFound();
        $this->assertGuest();
    }

    public function test_local_anonymous_access_can_only_be_turned_off_by_configuration(): void
    {
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->app['env'] = 'local';
        config(['tester.enabled' => null, 'tester.anonymous' => false]);

        $this->assertFalse(app(TesterAccess::class)->anonymousAllowed());
        $this->post(route('tester.switch', 'admin'))->assertForbidden();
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

    private function personaCount(): int
    {
        return User::where('tester_kind', 'persona')->count();
    }

    /** Akun biasa yang memegang email tertentu (mis. email persona), untuk menguji benturan identitas. */
    private function accountOwning(string $email, string $role = 'admin'): User
    {
        $user = new User;
        $user->forceFill([
            'name' => 'Pemilik Email '.$email, 'email' => $email, 'password' => 'Pemilik-Uji-2026-ok',
            'role' => $role, 'is_active' => true,
        ])->save();

        return $user;
    }

    public function test_provision_stops_without_any_change_when_a_persona_email_is_owned_by_a_regular_account(): void
    {
        $this->stagingMode(['tester.email' => 'penguji-bentrok@staging.invalid', 'tester.password' => 'Rahasia-Penguji-2026!']);
        // Benturan pada persona TERAKHIR: dulu empat akun peran sempat dibuat sebelum gagal.
        $owner = $this->accountOwning('persona-pimpinan@tester.invalid', 'admin');
        $before = User::count();
        $snapshot = $owner->fresh()->getAttributes();

        $this->assertSame(1, Artisan::call('lms:tester-provision'));
        $out = Artisan::output();

        $this->assertStringContainsString('persona-pimpinan@tester.invalid', $out);
        $this->assertStringContainsString('DIHENTIKAN', $out);
        $this->assertStringNotContainsString('Rahasia-Penguji-2026!', $out);
        $this->assertSame($before, User::count(), 'tidak ada akun dibuat');
        $this->assertSame(0, $this->personaCount(), 'tidak ada perubahan parsial (akun peran lain tidak dibuat)');
        $this->assertDatabaseMissing('users', ['email' => 'penguji-bentrok@staging.invalid']);
        $this->assertSame($snapshot, $owner->fresh()->getAttributes(), 'akun pemilik email tidak berubah sama sekali');
    }

    public function test_provision_detects_email_conflict_regardless_of_letter_case(): void
    {
        $this->stagingMode();
        $owner = $this->accountOwning('Persona-Admin@Tester.Invalid', 'admin');
        $snapshot = $owner->fresh()->getAttributes();

        $this->assertSame(1, Artisan::call('lms:tester-provision', ['--personas-only' => true]));
        $this->assertSame(0, $this->personaCount());
        $this->assertSame($snapshot, $owner->fresh()->getAttributes());
    }

    public function test_provision_stops_without_partial_changes_when_tester_email_is_owned_by_a_regular_account(): void
    {
        $owner = $this->accountOwning('dipakai-orang-lain@staging.invalid', 'admin');
        $this->stagingMode(['tester.email' => $owner->email, 'tester.password' => 'Rahasia-Penguji-2026!']);
        $snapshot = $owner->fresh()->getAttributes();
        $before = User::count();

        $this->assertSame(1, Artisan::call('lms:tester-provision'));

        $this->assertSame(0, $this->personaCount(), 'akun peran tidak dibuat sebagian sebelum gagal');
        $this->assertSame($before, User::count());
        $this->assertSame($snapshot, $owner->fresh()->getAttributes());
        $this->assertNull($owner->fresh()->tester_kind);
    }

    public function test_provision_rejects_tester_email_equal_to_a_persona_email_without_changes(): void
    {
        $this->stagingMode(['tester.email' => 'persona-admin@tester.invalid', 'tester.password' => 'Rahasia-Penguji-2026!']);
        $before = User::count();

        $this->assertSame(1, Artisan::call('lms:tester-provision'));

        $this->assertSame($before, User::count());
        $this->assertSame(0, $this->personaCount());
    }

    public function test_provision_validates_credentials_before_writing_anything(): void
    {
        $before = User::count();
        $this->stagingMode(['tester.email' => 'penguji-lemah2@staging.invalid', 'tester.password' => 'pendek']);

        $this->assertSame(1, Artisan::call('lms:tester-provision'));

        $this->assertSame($before, User::count(), 'masukan tidak valid tidak boleh meninggalkan akun peran sebagian');
        $this->assertSame(0, $this->personaCount());
    }

    public function test_role_switch_refuses_when_persona_email_is_owned_by_a_regular_account_and_changes_nothing(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();
        $owner = $this->accountOwning('persona-trainer@tester.invalid', 'instructor');
        $snapshot = $owner->fresh()->getAttributes();

        $this->actingAs($tester)->post(route('tester.switch', 'trainer'))->assertStatus(409);

        $this->assertAuthenticatedAs($tester, null);
        $this->assertSame($snapshot, $owner->fresh()->getAttributes(), 'akun pemilik email tidak diubah menjadi persona');
        $this->assertNull($owner->fresh()->tester_kind);

        // Peran lain yang tidak bentrok tetap dapat dipakai.
        $this->post(route('tester.switch', 'pimpinan'))->assertRedirect(route('dashboard'));
        $this->assertSame('pimpinan', auth()->user()->role);
    }

    /** Seluruh isi tabel users (semua kolom) untuk membuktikan tidak ada perubahan. */
    private function usersSnapshot(): array
    {
        return User::orderBy('id')->get()->map(fn (User $u) => $u->getAttributes())->all();
    }

    /** @return array{0: array, 1: mixed, 2: mixed} snapshot users, asal sesi, persona sesi */
    private function stateBeforeSwitchAttempt(): array
    {
        return [$this->usersSnapshot(), session(TesterAccess::SESSION_ORIGIN), session(TesterAccess::SESSION_PERSONA)];
    }

    public function test_switch_refuses_an_existing_inactive_persona_and_changes_nothing(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();
        $persona = app(TesterAccess::class)->ensurePersona('trainer');
        $persona->forceFill(['is_active' => false])->save();
        $usersBefore = $this->usersSnapshot();

        $this->actingAs($tester)->post(route('tester.switch', 'trainer'))->assertStatus(409);

        $this->assertAuthenticatedAs($tester, null);
        $this->assertNull(session(TesterAccess::SESSION_ORIGIN));
        $this->assertNull(session(TesterAccess::SESSION_PERSONA));
        $this->assertSame($usersBefore, $this->usersSnapshot(), 'persona nonaktif tidak diaktifkan ulang dan tidak ada akun yang berubah');
        $this->assertFalse((bool) $persona->fresh()->is_active);
    }

    public function test_switch_refuses_an_existing_persona_whose_role_differs_from_the_definition(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();
        $persona = app(TesterAccess::class)->ensurePersona('trainer');
        $persona->forceFill(['role' => 'admin'])->save();
        $usersBefore = $this->usersSnapshot();

        $this->actingAs($tester)->post(route('tester.switch', 'trainer'))->assertStatus(409);

        $this->assertAuthenticatedAs($tester, null);
        $this->assertNull(session(TesterAccess::SESSION_PERSONA));
        $this->assertSame($usersBefore, $this->usersSnapshot(), 'peran persona tidak dikembalikan otomatis dan tidak ada akun yang berubah');
        $this->assertSame('admin', $persona->fresh()->role);
    }

    public function test_rejected_switch_keeps_the_current_persona_session_identity(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();
        $this->actingAs($tester)->post(route('tester.switch', 'admin'))->assertRedirect(route('dashboard'));
        $current = auth()->user();

        $broken = app(TesterAccess::class)->ensurePersona('pimpinan');
        $broken->forceFill(['is_active' => false])->save();
        [$usersBefore, $originBefore, $personaBefore] = $this->stateBeforeSwitchAttempt();

        $this->post(route('tester.switch', 'pimpinan'))->assertStatus(409);

        $this->assertAuthenticatedAs($current, null);
        $this->assertSame($originBefore, session(TesterAccess::SESSION_ORIGIN));
        $this->assertSame($tester->id, session(TesterAccess::SESSION_ORIGIN), 'identitas penguji asal tetap');
        $this->assertSame($personaBefore, session(TesterAccess::SESSION_PERSONA));
        $this->assertSame('admin', session(TesterAccess::SESSION_PERSONA));
        $this->assertSame($usersBefore, $this->usersSnapshot());
        // Sesi Administrator yang sah tetap berfungsi dan peran lain yang sehat tetap dapat dipilih.
        $this->get('/admin')->assertOk();
        $this->post(route('tester.switch', 'peserta'))->assertRedirect(route('dashboard'));
    }

    public function test_valid_existing_persona_is_used_as_is_without_being_rewritten(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();
        $persona = app(TesterAccess::class)->ensurePersona('trainer');
        // Status trainer tidak dipaksa kembali ke 'approved': akun yang sudah ada dipertahankan apa adanya.
        $persona->forceFill(['trainer_status' => 'pending', 'name' => 'Nama Diubah Operator'])->save();
        $before = $persona->fresh()->getAttributes();

        $this->actingAs($tester)->post(route('tester.switch', 'trainer'))->assertRedirect(route('dashboard'));

        $this->assertSame($persona->id, auth()->id());
        $this->assertSame($before, $persona->fresh()->getAttributes());
        $this->assertSame('pending', $persona->fresh()->trainer_status);
        $this->assertSame('Nama Diubah Operator', $persona->fresh()->name);
    }

    public function test_missing_persona_is_still_created_on_first_switch(): void
    {
        $this->stagingMode();
        $tester = $this->makeTester();
        $this->assertDatabaseMissing('users', ['email' => 'persona-trainer@tester.invalid']);

        $this->actingAs($tester)->post(route('tester.switch', 'trainer'))->assertRedirect(route('dashboard'));

        $created = User::where('email', 'persona-trainer@tester.invalid')->firstOrFail();
        $this->assertSame('persona', $created->tester_kind);
        $this->assertSame('narasumber', $created->role);
        $this->assertSame('approved', $created->trainer_status);
        $this->assertTrue((bool) $created->is_active);
        $this->assertSame($created->id, auth()->id());
    }

    public function test_provision_stops_without_changes_when_an_existing_persona_is_inactive_or_has_a_different_role(): void
    {
        $this->stagingMode();
        $this->assertSame(0, Artisan::call('lms:tester-provision', ['--personas-only' => true]));

        foreach ([['is_active' => false], ['role' => 'admin']] as $drift) {
            $persona = User::where('email', 'persona-trainer@tester.invalid')->firstOrFail();
            $persona->forceFill($drift)->save();
            $before = $this->usersSnapshot();

            $this->assertSame(1, Artisan::call('lms:tester-provision', ['--personas-only' => true]));
            $this->assertStringContainsString('persona-trainer@tester.invalid', Artisan::output());
            $this->assertSame($before, $this->usersSnapshot(), 'provisioning tidak memperbaiki/menimpa persona secara diam-diam');

            // pulihkan untuk iterasi berikutnya
            $persona->forceFill(['is_active' => true, 'role' => 'narasumber'])->save();
        }
    }

    public function test_provision_with_only_one_of_email_or_password_fails_before_any_write(): void
    {
        foreach ([
            'hanya email' => ['tester.email' => 'penguji-setengah@staging.invalid', 'tester.password' => ''],
            'hanya email (null)' => ['tester.email' => 'penguji-setengah@staging.invalid', 'tester.password' => null],
            'hanya password' => ['tester.email' => '', 'tester.password' => 'Rahasia-Penguji-2026!'],
            'hanya password (null)' => ['tester.email' => null, 'tester.password' => 'Rahasia-Penguji-2026!'],
        ] as $label => $input) {
            $this->stagingMode($input);
            $before = $this->usersSnapshot();
            $count = User::count();

            $this->assertSame(1, Artisan::call('lms:tester-provision'), $label);
            $out = Artisan::output();

            $this->assertStringNotContainsString('Rahasia-Penguji-2026!', $out, $label);
            $this->assertSame($count, User::count(), "{$label}: jumlah akun sama");
            $this->assertSame($before, $this->usersSnapshot(), "{$label}: isi akun sama");
            $this->assertSame(0, $this->personaCount(), "{$label}: akun peran tidak dibuat sebagian");
        }
    }

    public function test_partial_input_does_not_touch_existing_accounts_either(): void
    {
        $this->stagingMode();
        $this->assertSame(0, Artisan::call('lms:tester-provision', ['--personas-only' => true]));
        $this->assertSame(5, $this->personaCount());
        $before = $this->usersSnapshot();

        foreach ([['tester.email' => 'x@staging.invalid', 'tester.password' => ''], ['tester.email' => '', 'tester.password' => 'Rahasia-Penguji-2026!']] as $input) {
            config($input);
            $this->assertSame(1, Artisan::call('lms:tester-provision'));
            $this->assertSame($before, $this->usersSnapshot());
        }
    }

    public function test_personas_only_option_ignores_the_tester_variables_even_when_partial(): void
    {
        foreach ([['tester.email' => 'penguji-setengah@staging.invalid', 'tester.password' => ''], ['tester.email' => '', 'tester.password' => 'Rahasia-Penguji-2026!']] as $input) {
            $this->stagingMode($input);

            $this->assertSame(0, Artisan::call('lms:tester-provision', ['--personas-only' => true]));
            $this->assertSame(5, $this->personaCount());
            $this->assertDatabaseMissing('users', ['email' => 'penguji-setengah@staging.invalid']);
            $this->assertStringNotContainsString('Rahasia-Penguji-2026!', Artisan::output());
        }
    }

    public function test_provision_with_both_variables_empty_still_creates_personas_only(): void
    {
        $this->stagingMode(['tester.email' => '', 'tester.password' => '']);
        $testers = User::where('tester_kind', 'tester')->count();

        $this->assertSame(0, Artisan::call('lms:tester-provision'));

        $this->assertSame(5, $this->personaCount());
        $this->assertSame($testers, User::where('tester_kind', 'tester')->count(), 'akun penguji tidak dibuat');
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
