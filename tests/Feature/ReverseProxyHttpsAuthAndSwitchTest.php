<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ReverseProxyHttpsAuthAndSwitchTest extends TestCase
{
    private const PASSWORD = 'Admin-Berau-Proxy-2026!';

    private function proxyServerVars(string $host = 'lms.example.invalid'): array
    {
        return [
            'HTTP_HOST' => $host,
            'SERVER_NAME' => $host,
            'SERVER_PORT' => 80,
            'HTTPS' => 'off',
            'REMOTE_ADDR' => '172.18.0.2',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.10',
            'HTTP_X_FORWARDED_HOST' => $host,
            'HTTP_X_FORWARDED_PORT' => '443',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ];
    }

    private function createRegularUser(string $role): User
    {
        $u = new User;
        $u->forceFill([
            'name' => 'Pengguna ' . ucfirst($role),
            'email' => "proxy-{$role}-" . bin2hex(random_bytes(3)) . '@beraukab.go.id',
            'password' => Hash::make(self::PASSWORD),
            'role' => $role,
            'is_active' => true,
            'tester_kind' => null,
        ])->save();

        return $u;
    }

    private function extractCsrfTokenForAction(string $html, string $actionFragment): string
    {
        $pattern = '/<form[^>]*action="([^"]*' . preg_quote($actionFragment, '/') . '[^"]*)"[^>]*>.*?name="_token"\s+value="([^"]+)"/s';
        $this->assertMatchesRegularExpression($pattern, $html, "Form dengan action '{$actionFragment}' dan token CSRF tidak ditemukan.");
        preg_match($pattern, $html, $m);

        return $m[2];
    }

    public function test_admin_login_behind_https_reverse_proxy_redirects_to_https_admin_and_switches_without_419(): void
    {
        $this->app['env'] = 'production';
        config(['app.debug' => false, 'tester.enabled' => true]);

        $admin = $this->createRegularUser('admin');
        $proxy = $this->proxyServerVars('lms.example.invalid');

        // 1. Buka /login di belakang Traefik HTTPS -> form action wajib HTTPS (bukan HTTP).
        $loginPage = $this->call('GET', '/login', [], [], [], $proxy);
        $loginPage->assertOk();
        $loginHtml = $loginPage->getContent();
        $this->assertStringContainsString('action="https://lms.example.invalid/login"', $loginHtml);
        $this->assertStringNotContainsString('action="http://lms.example.invalid/login"', $loginHtml);
        $loginToken = $this->extractCsrfTokenForAction($loginHtml, '/login');

        // Simulasikan url.intended basi (/profile dengan skema http) yang tersisa di sesi sebelum login admin.
        $this->withSession(['url.intended' => 'http://lms.example.invalid/profile']);

        // 2. Submit login sekali -> 302 langsung ke https://lms.example.invalid/admin (bukan http://, bukan /profile).
        $loginResp = $this->call('POST', '/login', [
            '_token' => $loginToken,
            'email' => $admin->email,
            'password' => self::PASSWORD,
        ], [], [], $proxy);

        $loginResp->assertStatus(302);
        $this->assertSame('https://lms.example.invalid/admin', $loginResp->headers->get('Location'));
        $this->assertAuthenticatedAs($admin);

        // 3. Buka dashboard admin -> Cache-Control no-store aktif, dropdown header tampil dengan action HTTPS.
        $adminPage = $this->call('GET', '/admin', [], [], [], $proxy);
        $adminPage->assertOk();
        $this->assertStringContainsString('no-store', (string) $adminPage->headers->get('Cache-Control'));
        $adminHtml = $adminPage->getContent();
        $this->assertStringContainsString('data-uat-role-dropdown', $adminHtml);
        $this->assertStringContainsString('action="https://lms.example.invalid/tester/switch/peserta"', $adminHtml);
        $this->assertStringNotContainsString('action="http://lms.example.invalid/tester/switch/peserta"', $adminHtml);

        // 4. Klik Peserta ASN memakai token CSRF nyata dari halaman /admin -> tidak 419, redirect HTTPS ke /dashboard.
        $switchToken = $this->extractCsrfTokenForAction($adminHtml, '/tester/switch/peserta');
        $switchResp = $this->call('POST', '/tester/switch/peserta', [
            '_token' => $switchToken,
        ], [], [], $proxy);

        $switchResp->assertStatus(302);
        $this->assertSame('https://lms.example.invalid/dashboard', $switchResp->headers->get('Location'));
        $this->assertSame('asn_learner', auth()->user()->role);

        // 5. Saat menjadi Peserta ASN, akses /admin ditolak 403.
        $this->call('GET', '/admin', [], [], [], $proxy)->assertForbidden();

        // 6. Halaman dashboard peserta menampilkan bar impersonasi tanpa kode internal + tombol Kembali HTTPS.
        $dashPage = $this->call('GET', '/dashboard', [], [], [], $proxy);
        $dashPage->assertOk();
        $dashHtml = $dashPage->getContent();
        $this->assertStringContainsString('Sedang menguji sebagai: Peserta ASN', $dashHtml);
        $this->assertStringContainsString('action="https://lms.example.invalid/tester/return"', $dashHtml);
        $this->assertStringNotContainsString('role: <code', $dashHtml);

        // 7. Klik "Kembali ke Administrator" dengan token CSRF nyata -> tidak 419, kembali ke https://.../admin.
        $returnToken = $this->extractCsrfTokenForAction($dashHtml, '/tester/return');
        $returnResp = $this->call('POST', '/tester/return', [
            '_token' => $returnToken,
        ], [], [], $proxy);

        $returnResp->assertStatus(302);
        $this->assertSame('https://lms.example.invalid/admin', $returnResp->headers->get('Location'));
        $this->assertAuthenticatedAs($admin);
    }

    public function test_non_admin_login_behind_https_proxy_preserves_intended_destination_over_https(): void
    {
        $learner = $this->createRegularUser('asn_learner');
        $proxy = $this->proxyServerVars('lms.example.invalid');

        $loginPage = $this->call('GET', '/login', [], [], [], $proxy);
        $loginPage->assertOk();
        $token = $this->extractCsrfTokenForAction($loginPage->getContent(), '/login');

        $this->withSession(['url.intended' => 'http://lms.example.invalid/profile']);

        $resp = $this->call('POST', '/login', [
            '_token' => $token,
            'email' => $learner->email,
            'password' => self::PASSWORD,
        ], [], [], $proxy);

        $resp->assertStatus(302);
        $this->assertSame('https://lms.example.invalid/profile', $resp->headers->get('Location'));
    }

    public function test_admin_deep_link_under_admin_is_preserved_over_https(): void
    {
        $admin = $this->createRegularUser('admin');
        $proxy = $this->proxyServerVars('lms.example.invalid');

        $loginPage = $this->call('GET', '/login', [], [], [], $proxy);
        $token = $this->extractCsrfTokenForAction($loginPage->getContent(), '/login');

        $this->withSession(['url.intended' => 'http://lms.example.invalid/admin/courses']);

        $resp = $this->call('POST', '/login', [
            '_token' => $token,
            'email' => $admin->email,
            'password' => self::PASSWORD,
        ], [], [], $proxy);

        $resp->assertStatus(302);
        $this->assertSame('https://lms.example.invalid/admin/courses', $resp->headers->get('Location'));
    }

    public function test_localhost_without_proxy_headers_remains_http(): void
    {
        $admin = $this->createRegularUser('admin');

        $loginPage = $this->get('http://127.0.0.1:8000/login');
        $loginPage->assertOk();
        $this->assertStringContainsString('action="http://127.0.0.1:8000/login"', $loginPage->getContent());
        $token = $this->extractCsrfTokenForAction($loginPage->getContent(), '/login');

        $resp = $this->post('http://127.0.0.1:8000/login', [
            '_token' => $token,
            'email' => $admin->email,
            'password' => self::PASSWORD,
        ]);

        $resp->assertStatus(302);
        $this->assertSame('http://127.0.0.1:8000/admin', $resp->headers->get('Location'));
    }
}
