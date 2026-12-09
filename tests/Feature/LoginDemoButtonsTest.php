<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Tombol quick login demo, label sandi, dan JavaScript-nya hanya boleh dirender
 * pada lingkungan local/testing. Di production, HTML tidak boleh memuat kredensial demo.
 *
 * Kredensial demo tidak ditulis ulang di sini: nilainya diambil dari HTML lingkungan
 * local, lalu dipastikan tidak muncul di HTML production.
 */
class LoginDemoButtonsTest extends TestCase
{
    private function loginHtml(string $env): string
    {
        $this->app['env'] = $env;
        $response = $this->get('/login');
        $response->assertOk();

        return $response->getContent();
    }

    /** @return array{emails: string[], passwords: string[]} */
    private function demoCredentialsFromLocal(): array
    {
        $html = $this->loginHtml('local');
        preg_match_all('/<input type="hidden" name="email" value="([^"]+)"/', $html, $e);
        preg_match_all('/<input type="hidden" name="password" value="([^"]+)"/', $html, $p);

        return ['emails' => array_unique($e[1]), 'passwords' => array_unique($p[1])];
    }

    public function test_local_and_testing_keep_both_demo_button_groups_and_script(): void
    {
        foreach (['local', 'testing'] as $env) {
            $html = $this->loginHtml($env);

            $this->assertStringContainsString('Akses Cepat Mode Demo', $html, "kartu demo hilang di {$env}");
            $this->assertStringContainsString('Sandi Bawaan', $html, "label sandi hilang di {$env}");
            $this->assertStringContainsString('function quickSubmit', $html, "fungsi quickSubmit hilang di {$env}");
            $this->assertSame(4, preg_match_all('/onclick="quickSubmit\(/', $html), "4 tombol pil di {$env}");
            $this->assertSame(4, preg_match_all('/<input type="hidden" name="password" value="/', $html), "4 kartu demo di {$env}");
            $this->assertStringContainsString('name="email"', $html, "login manual hilang di {$env}");
        }
    }

    public function test_production_html_has_no_demo_buttons_labels_script_or_credentials(): void
    {
        $demo = $this->demoCredentialsFromLocal();
        $this->assertCount(4, $demo['emails'], 'prasyarat: 4 email demo terbaca dari HTML local');
        $this->assertNotEmpty($demo['passwords'], 'prasyarat: sandi demo terbaca dari HTML local');

        $html = $this->loginHtml('production');

        foreach (['quickSubmit', 'Akses Cepat Mode Demo', 'Sandi Bawaan', 'FITUR DEMO', 'Isi otomatis cepat', 'Masuk Admin OPD', 'DEMO INSTANT LOGIN', 'Quick Autofill'] as $marker) {
            $this->assertStringNotContainsString($marker, $html, "penanda demo '{$marker}' bocor ke production");
        }
        $this->assertDoesNotMatchRegularExpression('/<input[^>]+type="hidden"[^>]+name="password"/i', $html);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]+name="password"[^>]+type="hidden"/i', $html);

        foreach ($demo['emails'] as $email) {
            $this->assertStringNotContainsStringIgnoringCase($email, $html, 'email demo bocor ke production');
        }
        foreach ($demo['passwords'] as $password) {
            $this->assertStringNotContainsString('value="'.$password.'"', $html, 'sandi demo bocor ke production (atribut value)');
            $this->assertStringNotContainsString('>'.$password.'<', $html, 'sandi demo bocor ke production (label)');
            $this->assertStringNotContainsString("'".$password."'", $html, 'sandi demo bocor ke production (JavaScript)');
        }
    }

    public function test_production_keeps_manual_login_and_double_submit_guard(): void
    {
        $html = $this->loginHtml('production');

        $this->assertStringContainsString('action="'.route('login').'"', $html);
        $this->assertMatchesRegularExpression('/<input[^>]+type="email"[^>]+name="email"/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]+type="password"[^>]+name="password"/', $html);
        $this->assertStringContainsString('Masuk ke Akun Umum', $html);
        $this->assertStringContainsString('isSubmitting', $html, 'proteksi double-submit tetap ada');
    }

    public function test_production_login_script_has_no_credential_literals(): void
    {
        $html = $this->loginHtml('production');
        preg_match_all('#<script\b[^>]*>(.*?)</script>#s', $html, $m);
        $js = implode("\n", $m[1]);

        $this->assertStringNotContainsString('quickSubmit', $js);
        $this->assertDoesNotMatchRegularExpression('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $js, 'JavaScript halaman login tidak boleh memuat email');
        $this->assertDoesNotMatchRegularExpression('/\.value\s*=\s*[\'"][^\'"]+[\'"]/', $js, 'JavaScript tidak boleh mengisi nilai kredensial literal');
    }
}
