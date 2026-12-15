<?php

namespace Tests\Feature;

use App\Models\GoogleSetting;
use App\Models\SsoSetting;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Halaman login terpadu di seluruh lingkungan:
 * - Tidak ada kartu demo publik, "Isi otomatis cepat", login anonim, atau simulasi SSO/Google.
 * - Tidak ada kredensial demo di HTML/JavaScript.
 * - HTML identik untuk pengunjung anonim di lokal dan konfigurasi setara VPS.
 * - Formulir login email/sandi mengirim permintaan, menampilkan pesan gagal, dan pulih saat rate-limit.
 */
class LoginDemoButtonsTest extends TestCase
{
    private function localMode(): void
    {
        $this->app['env'] = 'local';
        config(['app.debug' => true, 'tester.enabled' => null]);
    }

    private function vpsUatMode(): void
    {
        $this->app['env'] = 'production';
        config(['app.debug' => false, 'tester.enabled' => true]);
    }

    private function vpsDisabledMode(): void
    {
        $this->app['env'] = 'production';
        config(['app.debug' => false, 'tester.enabled' => null]);
    }

    private function loginHtml(): string
    {
        $response = $this->get('/login');
        $response->assertOk();

        return $response->getContent();
    }

    private function normalize(string $html): string
    {
        $html = preg_replace('/name="_token" value="[^"]*"/', 'name="_token" value="X"', $html);
        $html = preg_replace('/name="csrf-token" content="[^"]*"/', 'name="csrf-token" content="X"', $html);
        $html = preg_replace('/nonce="[^"]*"/', 'nonce="X"', $html);

        return trim(preg_replace('/\s+/', ' ', $html));
    }

    public function test_no_demo_cards_quick_fill_or_credentials_in_html_or_javascript_in_any_mode(): void
    {
        $existing = new User;
        $existing->forceFill([
            'name' => 'Akun Uji Login',
            'email' => 'akun-uji-login@staging.invalid',
            'password' => Hash::make('Akun-Uji-2026-ok'),
            'role' => 'asn_learner',
            'is_active' => true,
        ])->save();

        $emails = User::pluck('email')->map(fn ($e) => strtolower($e))->filter()->all();
        $this->assertNotEmpty($emails);

        foreach (['localMode', 'vpsUatMode', 'vpsDisabledMode'] as $mode) {
            $this->{$mode}();
            $html = $this->loginHtml();

            foreach ([
                'data-quick-access',
                'Isi otomatis cepat',
                'Akses Cepat Mode Demo',
                'FITUR DEMO',
                'klik untuk mengisi',
                'klik untuk langsung masuk',
                'Simulasi Masuk SSO',
                '/tester/switch',
                '/auth/sso/mock-login',
                '/auth/google/mock-login',
                'quickSubmit',
                'Sandi Bawaan',
            ] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $html, "{$mode}: teks/penanda terlarang '{$forbidden}'");
            }

            $this->assertDoesNotMatchRegularExpression('/<input[^>]+type="hidden"[^>]+name="password"/i', $html);
            $this->assertStringNotContainsString('value="password"', $html);

            $lower = strtolower($html);
            foreach ($emails as $email) {
                $this->assertStringNotContainsString($email, $lower, "{$mode}: email akun bocor");
            }

            preg_match_all('#<script\b[^>]*>(.*?)</script>#s', $html, $m);
            $js = implode("\n", $m[1]);
            $this->assertDoesNotMatchRegularExpression('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $js);
            $this->assertDoesNotMatchRegularExpression('/\.value\s*=\s*[\'"][^\'"]+[\'"]/', $js);
        }
    }

    public function test_legacy_mock_login_endpoints_are_closed_across_all_environments(): void
    {
        $legacyTester = new User;
        $legacyTester->forceFill([
            'name' => 'Penguji Lama',
            'email' => 'legacy-login@berau.invalid',
            'password' => Hash::make('Sandi-Panjang-2026'),
            'role' => 'admin',
            'is_active' => true,
            'tester_kind' => 'tester',
        ])->save();

        foreach (['localMode', 'vpsUatMode', 'vpsDisabledMode'] as $mode) {
            $this->{$mode}();
            $this->post('/auth/sso/mock-login')->assertNotFound();
            $this->post('/auth/google/mock-login')->assertNotFound();
            $this->actingAs($legacyTester)->post('/auth/sso/mock-login')->assertNotFound();
            $this->actingAs($legacyTester)->post('/auth/google/mock-login')->assertNotFound();
        }
    }

    public function test_login_view_is_identical_for_anonymous_visitors_in_local_and_vps_modes(): void
    {
        $this->localMode();
        $local = $this->normalize($this->loginHtml());

        $this->vpsUatMode();
        $vpsUat = $this->normalize($this->loginHtml());

        $this->vpsDisabledMode();
        $vpsOff = $this->normalize($this->loginHtml());

        $this->assertSame($local, $vpsUat);
        $this->assertSame($local, $vpsOff);
    }

    public function test_login_form_controls_mobile_tabs_and_readable_errors(): void
    {
        SsoSetting::getSettings()->update([
            'is_active' => true,
            'client_id' => 'sso-client-test',
            'authorization_url' => 'https://sso.example.invalid/authorize',
        ]);

        $html = $this->loginHtml();

        $this->assertStringContainsString('action="'.route('login').'"', $html);
        $this->assertStringContainsString('data-login-form', $html);
        $this->assertStringContainsString('Lupa sandi?', $html);
        $this->assertStringContainsString(route('register'), $html);
        $this->assertStringContainsString('pageshow', $html);
        $this->assertStringContainsString('checkValidity', $html);

        // Saat SSO aktif, hanya ada satu scope x-data mobileTab sehingga tab mobile benar-benar mengontrol panel form.
        $this->assertSame(1, substr_count($html, 'mobileTab:'));

        // Kegagalan login menampilkan pesan yang dapat dibaca dan membiarkan form siap dipakai ulang.
        $admin = new User;
        $admin->forceFill([
            'name' => 'Admin Login Test',
            'email' => 'admin-form@beraukab.go.id',
            'password' => Hash::make('Sandi-Admin-123456'),
            'role' => 'admin',
            'is_active' => true,
        ])->save();

        $failed = $this->followingRedirects()->post('/login', [
            'email' => $admin->email,
            'password' => 'Sandi-Salah-Banget',
        ]);
        $failed->assertOk();
        $failed->assertSee('Email atau kata sandi yang Anda masukkan tidak sesuai.', false);
        $failed->assertSee("mobileTab: 'general'", false);
    }

    public function test_brute_force_and_throttle_lockout_render_login_view_cleanly_instead_of_crashing(): void
    {
        $email = 'lockout-check@beraukab.go.id';
        for ($i = 0; $i < 5; $i++) {
            $this->from('/login')->post('/login', ['email' => $email, 'password' => 'Salah-Semua-123'])->assertRedirect('/login');
        }

        // Pada percobaan ke-6 dalam 1 menit, throttle:5,1 merender halaman login 429 dengan pesan terbaca.
        $throttled = $this->from('/login')->post('/login', ['email' => $email, 'password' => 'Salah-Semua-123']);
        $throttled->assertStatus(429);
        $throttled->assertSee('Terlalu banyak percobaan masuk.', false);
        $throttled->assertSee('Masuk ke Akun Umum', false);

        // Bila rate-limiter rute direset sementara counter akun brute.force masih aktif (5 kali),
        // BruteForceProtectionMiddleware harus merender ViewErrorBag yang valid (bukan fatal Collection::getBag).
        $locked = $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class)
            ->from('/login')
            ->post('/login', ['email' => $email, 'password' => 'Salah-Semua-123']);
        $locked->assertStatus(429);
        $locked->assertSee('Akun ini sementara dikunci', false);
        $locked->assertSee('Masuk ke Akun Umum', false);
    }

    private function renderedButtonLabels(string $html): array
    {
        preg_match('#/auth/sso/redirect"[^>]*>.*?<span>(.*?)</span>#s', $html, $sso);
        preg_match('#/auth/google/redirect"[^>]*>.*?<span>(.*?)</span>#s', $html, $google);

        return ['sso' => $sso[1] ?? null, 'google' => $google[1] ?? null];
    }

    public function test_login_button_labels_come_from_tracked_lang_files_not_the_database(): void
    {
        $sso = trans('login.sso_button', [], 'id');
        $google = trans('login.google_button', [], 'id');

        $environments = [
            'lokal' => ['mode' => 'localMode', 'sso' => 'LABEL-SSO-DB-LOKAL', 'google' => 'LABEL-GOOGLE-DB-LOKAL', 'name' => 'Instansi Lokal'],
            'vps' => ['mode' => 'vpsUatMode', 'sso' => 'LABEL-SSO-DB-VPS', 'google' => 'LABEL-GOOGLE-DB-VPS', 'name' => 'Instansi VPS'],
        ];

        $rendered = [];
        foreach ($environments as $label => $env) {
            SsoSetting::getSettings()->update([
                'is_active' => true,
                'client_id' => 'sso-client-'.$label,
                'authorization_url' => 'https://sso.example.invalid/authorize',
                'button_label' => $env['sso'],
            ]);
            GoogleSetting::getSettings()->update(['button_label' => $env['google'], 'is_active' => true]);
            \App\Models\AppSetting::getSettings()->update(['app_name' => $env['name']]);

            $this->{$env['mode']}();
            $html = $this->loginHtml();

            $this->assertStringNotContainsString($env['sso'], $html);
            $this->assertStringNotContainsString($env['google'], $html);
            $rendered[$label] = $this->renderedButtonLabels($html);
            $this->assertSame(e($sso), $rendered[$label]['sso']);
            $this->assertSame(e($google), $rendered[$label]['google']);
            $this->assertStringContainsString(e($env['name']), $html);
        }

        $this->assertSame($rendered['lokal'], $rendered['vps']);
    }

    public function test_connection_flags_stay_in_the_database_per_environment(): void
    {
        GoogleSetting::getSettings()->update(['is_active' => false]);
        $this->assertStringNotContainsString('/auth/google/redirect', $this->loginHtml());

        GoogleSetting::getSettings()->update(['is_active' => true]);
        $this->assertStringContainsString('/auth/google/redirect', $this->loginHtml());
    }

    public function test_login_adapts_to_all_four_sso_and_google_combinations_and_shares_square_logo(): void
    {
        $squareAsset = 'images/branding/sikompeten-berau-square.webp';

        // 1. SSO nonaktif + Google nonaktif
        SsoSetting::getSettings()->update(['is_active' => false, 'client_id' => '', 'authorization_url' => '']);
        GoogleSetting::getSettings()->update(['is_active' => false]);
        $html = $this->loginHtml();
        $this->assertStringContainsString($squareAsset, $html);
        $this->assertStringContainsString('Masuk untuk mengakses pelatihan dan sertifikat Anda.', $html);
        $this->assertStringContainsString('max-w-[480px]', $html);
        $this->assertStringContainsString('Alamat Email', $html);
        $this->assertStringNotContainsString('Jalur Umum &amp; Mandiri', $html);
        $this->assertStringNotContainsString('Jalur Umum & Mandiri', $html);
        $this->assertStringNotContainsString('Login Peserta Umum', $html);
        $this->assertStringNotContainsString('Untuk masyarakat umum', $html);
        $this->assertStringNotContainsString('atau masuk dengan email', $html);
        $this->assertStringNotContainsString('SSO Ready', $html);
        $this->assertStringNotContainsString('/auth/sso/redirect', $html);
        $this->assertStringNotContainsString('mobileTab:', $html);
        $this->assertStringNotContainsString('/auth/google/redirect', $html);
        $this->assertStringNotContainsString('role="alert"', $html);

        // Akses langsung ke /auth/sso/redirect tetap ditolak backend saat nonaktif.
        $this->get('/auth/sso/redirect')->assertRedirect(route('login'))->assertSessionHas('error');

        // 2. SSO nonaktif + Google aktif
        GoogleSetting::getSettings()->update(['is_active' => true]);
        $html = $this->loginHtml();
        $this->assertStringContainsString('max-w-[480px]', $html);
        $this->assertStringNotContainsString('Login Peserta Umum', $html);
        $this->assertStringNotContainsString('SSO Ready', $html);
        $this->assertStringNotContainsString('/auth/sso/redirect', $html);
        $this->assertStringContainsString('/auth/google/redirect', $html);
        $this->assertStringContainsString('atau masuk dengan email', $html);

        // 2b. SSO is_active=true tetapi konfigurasi belum lengkap -> tetap diperlakukan nonaktif di layar & backend.
        SsoSetting::getSettings()->update(['is_active' => true, 'client_id' => '', 'authorization_url' => '']);
        $html = $this->loginHtml();
        $this->assertStringContainsString('max-w-[480px]', $html);
        $this->assertStringNotContainsString('/auth/sso/redirect', $html);
        $this->get('/auth/sso/redirect')->assertRedirect(route('login'))->assertSessionHas('error');

        // 3. SSO aktif & terkonfigurasi + Google nonaktif
        SsoSetting::getSettings()->update([
            'is_active' => true,
            'client_id' => 'sso-berau-client',
            'authorization_url' => 'https://sso.beraukab.go.id/oauth/authorize',
        ]);
        GoogleSetting::getSettings()->update(['is_active' => false]);
        $html = $this->loginHtml();
        $this->assertStringContainsString('max-w-5xl', $html);
        $this->assertStringContainsString('SSO Ready', $html);
        $this->assertStringContainsString('/auth/sso/redirect', $html);
        $this->assertStringContainsString('mobileTab:', $html);
        $this->assertStringContainsString('Pilih jalur autentikasi sesuai profil kepesertaan Anda', $html);
        $this->assertStringNotContainsString('/auth/google/redirect', $html);

        // 4. SSO aktif & terkonfigurasi + Google aktif
        GoogleSetting::getSettings()->update(['is_active' => true]);
        $html = $this->loginHtml();
        $this->assertStringContainsString('/auth/sso/redirect', $html);
        $this->assertStringContainsString('/auth/google/redirect', $html);

        // Footer publik memakai file persegi yang sama dengan /login.
        $homeHtml = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString($squareAsset, $homeHtml);
    }
}
