<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

/**
 * Halaman login: satu view + komponen yang sama untuk lokal dan staging.
 * Tidak ada kredensial (password/email demo) di HTML/JavaScript pada mode apa pun.
 */
class LoginDemoButtonsTest extends TestCase
{
    /** Mode lokal: otomatis aktif, anonim boleh. */
    private function localMode(): void
    {
        $this->app['env'] = 'local';
        config(['app.debug' => true, 'tester.enabled' => null, 'tester.anonymous' => null, 'tester.mock_sso' => null]);
    }

    /** Staging: APP_ENV=production, APP_DEBUG=false, fitur dinyalakan eksplisit, anonim terkunci. */
    private function stagingMode(): void
    {
        $this->app['env'] = 'production';
        config(['app.debug' => false, 'tester.enabled' => true, 'tester.anonymous' => false, 'tester.mock_sso' => true]);
    }

    /** Production nyata: variabel tester tidak diisi. */
    private function productionMode(): void
    {
        $this->app['env'] = 'production';
        config(['app.debug' => false, 'tester.enabled' => null, 'tester.anonymous' => null, 'tester.mock_sso' => null]);
    }

    private function loginHtml(): string
    {
        $response = $this->get('/login');
        $response->assertOk();

        return $response->getContent();
    }

    /** Samakan hal yang memang berbeda per-request/per-status agar struktur dapat dibandingkan. */
    private function normalize(string $html): string
    {
        $html = preg_replace('/name="_token" value="[^"]*"/', 'name="_token" value="X"', $html);
        $html = preg_replace('/name="csrf-token" content="[^"]*"/', 'name="csrf-token" content="X"', $html);
        $html = preg_replace('/nonce="[^"]*"/', 'nonce="X"', $html);
        $html = preg_replace('/\sdisabled(="[^"]*")?(?=[\s>])/', '', $html);
        $html = str_replace(['cursor-not-allowed opacity-60', 'cursor-pointer'], 'CURSOR', $html);
        // Petunjuk status (title/aria-label) menjelaskan terkunci/aktif; tidak memengaruhi tampilan.
        $html = preg_replace('/\s(title|aria-label)="[^"]*"/', '', $html);

        return trim(preg_replace('/\s+/', ' ', $html));
    }

    public function test_no_credentials_in_html_or_javascript_in_any_mode(): void
    {
        $existing = new User;
        $existing->forceFill(['name' => 'Akun Uji Login', 'email' => 'akun-uji-login@staging.invalid', 'password' => 'Akun-Uji-2026-ok', 'role' => 'asn_learner', 'is_active' => true])->save();
        $emails = User::pluck('email')->map(fn ($e) => strtolower($e))->filter()->all();
        $this->assertNotEmpty($emails);

        foreach (['localMode', 'stagingMode', 'productionMode'] as $mode) {
            $this->{$mode}();
            $html = $this->loginHtml();

            foreach (['quickSubmit', 'Sandi Bawaan', 'FITUR DEMO PASSWORD'] as $marker) {
                $this->assertStringNotContainsString($marker, $html, "{$mode}: penanda '{$marker}'");
            }
            $this->assertDoesNotMatchRegularExpression('/<input[^>]+type="hidden"[^>]+name="password"/i', $html, "{$mode}: input password tersembunyi");
            $this->assertDoesNotMatchRegularExpression('/<input[^>]+name="password"[^>]+type="hidden"/i', $html, "{$mode}: input password tersembunyi");
            $this->assertStringNotContainsString('value="password"', $html);

            $lower = strtolower($html);
            foreach ($emails as $email) {
                $this->assertStringNotContainsString($email, $lower, "{$mode}: email akun bocor");
            }

            preg_match_all('#<script\b[^>]*>(.*?)</script>#s', $html, $m);
            $js = implode("\n", $m[1]);
            $this->assertDoesNotMatchRegularExpression('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $js, "{$mode}: JavaScript memuat email");
            $this->assertDoesNotMatchRegularExpression('/\.value\s*=\s*[\'"][^\'"]+[\'"]/', $js, "{$mode}: JavaScript mengisi nilai literal");
        }
    }

    public function test_production_without_flags_has_no_quick_access_or_mock_sso(): void
    {
        $this->productionMode();
        $html = $this->loginHtml();

        $this->assertStringNotContainsString('data-quick-access', $html);
        $this->assertStringNotContainsString('/tester/switch', $html);
        $this->assertStringNotContainsString('Simulasi Masuk SSO', $html);
        $this->assertStringContainsString('Masuk ke Akun Umum', $html);
    }

    public function test_local_has_both_groups_with_five_enabled_roles(): void
    {
        $this->localMode();
        $html = $this->loginHtml();

        $this->assertStringContainsString('data-quick-access="pills"', $html);
        $this->assertStringContainsString('data-quick-access="cards"', $html);
        // 5 peran x 2 kelompok
        $this->assertSame(10, substr_count($html, '/tester/switch/'));
        foreach (['admin', 'peserta', 'trainer', 'admin_opd', 'pimpinan'] as $role) {
            $this->assertSame(2, substr_count($html, "/tester/switch/{$role}\""), "peran {$role}");
        }
        $this->assertStringContainsString('Simulasi Masuk SSO', $html);
        // Tombol aktif (tidak ada atribut disabled pada tombol akses cepat)
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*\sdisabled/', $this->quickAccessSegment($html));
    }

    public function test_staging_renders_same_component_but_locked_for_anonymous(): void
    {
        $this->stagingMode();
        $html = $this->loginHtml();

        $this->assertStringContainsString('data-quick-access="pills"', $html);
        $this->assertStringContainsString('data-quick-access="cards"', $html);
        $this->assertSame(10, substr_count($html, '/tester/switch/'));
        $segment = $this->quickAccessSegment($html);
        $this->assertSame(10, preg_match_all('/<button[^>]*\sdisabled/', $segment), 'semua tombol terkunci untuk anonim');
    }

    public function test_login_view_is_structurally_identical_in_local_and_staging(): void
    {
        $this->localMode();
        $local = $this->normalize($this->loginHtml());
        $this->stagingMode();
        $staging = $this->normalize($this->loginHtml());

        if ($local !== $staging) {
            $i = 0;
            $max = min(strlen($local), strlen($staging));
            while ($i < $max && $local[$i] === $staging[$i]) {
                $i++;
            }
            $this->fail("Struktur login berbeda di posisi {$i}:\nLOCAL  : ".substr($local, max(0, $i - 80), 200)."\nSTAGING: ".substr($staging, max(0, $i - 80), 200));
        }
        $this->assertSame($local, $staging);
    }

    public function test_manual_login_and_double_submit_guard_exist_in_every_mode(): void
    {
        foreach (['localMode', 'stagingMode', 'productionMode'] as $mode) {
            $this->{$mode}();
            $html = $this->loginHtml();

            $this->assertStringContainsString('action="'.route('login').'"', $html);
            $this->assertMatchesRegularExpression('/<input[^>]+type="email"[^>]+name="email"/', $html);
            $this->assertMatchesRegularExpression('/<input[^>]+type="password"[^>]+name="password"/', $html);
            $this->assertStringContainsString('isSubmitting', $html);
        }
    }

    /** Label tombol SSO/Google yang tampil pada HTML login (teks di dalam <span> tautan tombol). */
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
        $this->assertNotSame('login.sso_button', $sso, 'berkas bahasa ada dan terbaca');
        $this->assertNotSame('login.google_button', $google);

        // Dua lingkungan dengan nilai button_label database yang sengaja berbeda.
        $environments = [
            'lokal' => ['mode' => 'localMode', 'sso' => 'LABEL-SSO-DB-LOKAL', 'google' => 'LABEL-GOOGLE-DB-LOKAL', 'name' => 'Instansi Lokal'],
            'vps' => ['mode' => 'stagingMode', 'sso' => 'LABEL-SSO-DB-VPS', 'google' => 'LABEL-GOOGLE-DB-VPS', 'name' => 'Instansi VPS'],
        ];

        $rendered = [];
        foreach ($environments as $label => $env) {
            \App\Models\SsoSetting::getSettings()->update(['button_label' => $env['sso']]);
            \App\Models\GoogleSetting::getSettings()->update(['button_label' => $env['google'], 'is_active' => true]);
            \App\Models\AppSetting::getSettings()->update(['app_name' => $env['name']]);

            $this->{$env['mode']}();
            $html = $this->loginHtml();

            $this->assertStringNotContainsString($env['sso'], $html, "{$label}: label SSO dari database tidak boleh dirender");
            $this->assertStringNotContainsString($env['google'], $html, "{$label}: label Google dari database tidak boleh dirender");
            $rendered[$label] = $this->renderedButtonLabels($html);
            $this->assertSame(e($sso), $rendered[$label]['sso'], "{$label}: label SSO standar");
            $this->assertSame(e($google), $rendered[$label]['google'], "{$label}: label Google standar");

            // Branding instansi tetap dari database masing-masing lingkungan.
            $this->assertStringContainsString(e($env['name']), $html, "{$label}: nama instansi dari database");
        }

        $this->assertSame($rendered['lokal'], $rendered['vps'], 'label yang dirender identik meski button_label database berbeda');
    }

    public function test_login_button_labels_do_not_depend_on_the_app_locale(): void
    {
        $this->localMode();
        \App\Models\GoogleSetting::getSettings()->update(['is_active' => true]);

        app()->setLocale('id');
        $id = $this->renderedButtonLabels($this->loginHtml());
        app()->setLocale('en');
        $en = $this->renderedButtonLabels($this->loginHtml());

        $this->assertNotNull($id['sso']);
        $this->assertSame($id, $en, 'APP_LOCALE yang berbeda antarlingkungan tidak mengubah label');
    }

    public function test_connection_flags_stay_in_the_database_per_environment(): void
    {
        $this->localMode();
        \App\Models\GoogleSetting::getSettings()->update(['is_active' => false]);
        $this->assertNull($this->renderedButtonLabels($this->loginHtml())['google'], 'Google nonaktif di database => tombol tidak tampil');

        \App\Models\GoogleSetting::getSettings()->update(['is_active' => true]);
        $this->assertNotNull($this->renderedButtonLabels($this->loginHtml())['google']);
    }

    private function quickAccessSegment(string $html): string
    {
        preg_match_all('#<div[^>]+data-quick-access="[^"]+".*?(?=</main>|$)#s', $html, $m);

        return implode("\n", $m[0]);
    }
}
