<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\GoogleSetting;
use App\Models\SsoSetting;
use App\Models\User;
use App\Services\JpService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SingletonSettingsConsistencyTest extends TestCase
{
    public function test_empty_settings_tables_initialize_a_single_row_across_repeated_calls(): void
    {
        AppSetting::query()->delete();
        GoogleSetting::query()->delete();
        SsoSetting::query()->delete();

        $a1 = AppSetting::getSettings();
        $a2 = AppSetting::getSettings();
        $g1 = GoogleSetting::getSettings();
        $g2 = GoogleSetting::getSettings();
        $s1 = SsoSetting::getSettings();
        $s2 = SsoSetting::getSettings();

        $this->assertSame(1, AppSetting::count());
        $this->assertSame(1, GoogleSetting::count());
        $this->assertSame(1, SsoSetting::count());
        $this->assertSame($a1->id, $a2->id);
        $this->assertSame($g1->id, $g2->id);
        $this->assertSame($s1->id, $s2->id);
    }

    public function test_legacy_installations_with_id_other_than_1_are_preserved_and_selected_consistently(): void
    {
        AppSetting::query()->delete();
        GoogleSetting::query()->delete();
        SsoSetting::query()->delete();

        $now = now();
        DB::table('app_settings')->insert([
            'id' => 42,
            'app_name' => 'SIKOMPETEN Legacy 42',
            'tagline' => 'Tagline Legacy',
            'badge_text' => 'OFFICIAL',
            'primary_color' => '#0f766e',
            'jp_year_start_month' => 1,
            'jp_default_target' => 24,
            'featured_grid_layout' => '2x4',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('google_settings')->insert([
            'id' => 77,
            'is_active' => true,
            'client_id' => 'legacy-google-client-77',
            'client_secret' => 'RAHASIA-GOOGLE-LEGACY-77',
            'button_label' => 'Legacy Google',
            'auto_register' => true,
            'default_role' => 'student',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('sso_settings')->insert([
            'id' => 88,
            'is_active' => true,
            'provider_name' => 'SSO Legacy 88',
            'client_id' => 'legacy-sso-client-88',
            'client_secret' => 'RAHASIA-SSO-LEGACY-88',
            'authorization_url' => 'https://sso.legacy.invalid/auth',
            'token_url' => 'https://sso.legacy.invalid/token',
            'userinfo_url' => 'https://sso.legacy.invalid/userinfo',
            'scopes' => 'openid profile',
            'button_label' => 'Legacy SSO',
            'auto_register' => true,
            'default_role' => 'student',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Model singletons memilih baris legacy ID!=1 dan tidak membuat baris id=1 maupun menimpa konfigurasi/rahasia.
        $app = AppSetting::getSettings();
        $google = GoogleSetting::getSettings();
        $sso = SsoSetting::getSettings();

        $this->assertSame(42, $app->id);
        $this->assertSame('SIKOMPETEN Legacy 42', $app->app_name);
        $this->assertSame(1, AppSetting::count());

        $this->assertSame(77, $google->id);
        $this->assertSame('RAHASIA-GOOGLE-LEGACY-77', $google->client_secret);
        $this->assertSame(1, GoogleSetting::count());

        $this->assertSame(88, $sso->id);
        $this->assertSame('RAHASIA-SSO-LEGACY-88', $sso->client_secret);
        $this->assertSame(1, SsoSetting::count());

        $this->assertSame(24, JpService::getDefaultTargetJp());

        // Login, panel admin, dan JP report semuanya konsisten memilih baris legacy tersebut tanpa bocor rahasia.
        $loginHtml = $this->get('/login')->assertOk()->getContent();
        $this->assertStringContainsString('SIKOMPETEN Legacy 42', $loginHtml);
        $this->assertStringContainsString('/auth/google/redirect', $loginHtml);
        $this->assertStringNotContainsString('RAHASIA-GOOGLE-LEGACY-77', $loginHtml);
        $this->assertStringNotContainsString('RAHASIA-SSO-LEGACY-88', $loginHtml);

        $admin = new User;
        $admin->forceFill([
            'name' => 'Admin Pengaturan',
            'email' => 'admin-settings-42@beraukab.go.id',
            'password' => Hash::make('Admin-Settings-2026!'),
            'role' => 'admin',
            'is_active' => true,
        ])->save();

        $settingsHtml = $this->actingAs($admin)->get('/admin/settings')->assertOk()->getContent();
        $this->assertStringContainsString('SIKOMPETEN Legacy 42', $settingsHtml);
        $this->actingAs($admin)->get('/admin/jp')->assertOk()->assertSee('SIKOMPETEN Legacy 42');
        $this->actingAs($admin)->get('/admin/sso')->assertOk()->assertSee('SSO Legacy 88');
        $this->actingAs($admin)->get('/admin/api-integrations')->assertOk()->assertSee('legacy-google-client-77');

        // Importer juga membaca baris legacy ID!=1 secara konsisten (mendeteksi konflik tanpa membuat baris id=1 kedua).
        $bundleDir = sys_get_temp_dir().'/lms_singleton_bundle_'.bin2hex(random_bytes(4));
        mkdir($bundleDir.'/assets', 0777, true);
        try {
            $data = [
                'schema_version' => 1,
                'authors' => [],
                'tables' => [
                    'app_settings' => [[
                        '_id' => 1,
                        'app_name' => 'Nama Dari Bundle',
                        'tagline' => 'Tagline Bundle',
                        'badge_text' => 'OFFICIAL',
                        'logo_path' => null,
                        'favicon_path' => null,
                        'primary_color' => '#0f766e',
                        'footer_description' => null,
                        'footer_address' => null,
                        'contact_email' => null,
                        'contact_phone' => null,
                        'footer_copyright' => null,
                        'social_facebook' => null,
                        'social_instagram' => null,
                        'social_youtube' => null,
                        'social_tiktok' => null,
                        'social_twitter' => null,
                        'social_linkedin' => null,
                        'jp_year_start_month' => 1,
                        'jp_default_target' => 20,
                        'featured_grid_layout' => '2x4',
                    ]],
                ],
            ];
            $raw = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            file_put_contents($bundleDir.'/data.json', $raw);
            file_put_contents($bundleDir.'/manifest.json', json_encode([
                'schema_version' => 1,
                'data_sha256' => hash('sha256', $raw),
                'assets' => [],
            ], JSON_THROW_ON_ERROR));

            // Tanpa --replace-app-settings: konflik terdeteksi (kode keluar 2) dan baris id=42 tidak ditimpa ataupun diduplikasi.
            $this->artisan('lms:content-import', ['bundle' => $bundleDir])->assertExitCode(2);
            $this->assertSame(1, AppSetting::count());
            $this->assertSame(42, AppSetting::getSettings()->id);
            $this->assertSame('SIKOMPETEN Legacy 42', AppSetting::getSettings()->app_name);

            // Dengan --replace-app-settings: baris id=42 diperbarui di tempat, tetap 1 baris (tidak membuat id=1).
            $this->artisan('lms:content-import', ['bundle' => $bundleDir, '--replace-app-settings' => true])->assertExitCode(0);
            $this->assertSame(1, AppSetting::count());
            $this->assertSame(42, AppSetting::getSettings()->id);
            $this->assertSame('Nama Dari Bundle', AppSetting::getSettings()->app_name);
        } finally {
            @unlink($bundleDir.'/data.json');
            @unlink($bundleDir.'/manifest.json');
            @rmdir($bundleDir.'/assets');
            @rmdir($bundleDir);
        }
    }

    private function makeAppSettingsBundle(string $appName): string
    {
        $bundleDir = sys_get_temp_dir().'/lms_singleton_bundle_'.bin2hex(random_bytes(4));
        mkdir($bundleDir.'/assets', 0777, true);
        $row = array_fill_keys([
            'logo_path', 'favicon_path', 'footer_description', 'footer_address', 'contact_email', 'contact_phone',
            'footer_copyright', 'social_facebook', 'social_instagram', 'social_youtube', 'social_tiktok',
            'social_twitter', 'social_linkedin',
        ], null);
        $row += [
            '_id' => 1,
            'app_name' => $appName,
            'tagline' => 'Tagline Bundle',
            'badge_text' => 'OFFICIAL',
            'primary_color' => '#0f766e',
            'jp_year_start_month' => 1,
            'jp_default_target' => 20,
            'featured_grid_layout' => '2x4',
        ];
        $raw = json_encode(['schema_version' => 1, 'authors' => [], 'tables' => ['app_settings' => [$row]]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        file_put_contents($bundleDir.'/data.json', $raw);
        file_put_contents($bundleDir.'/manifest.json', json_encode([
            'schema_version' => 1,
            'data_sha256' => hash('sha256', $raw),
            'assets' => [],
        ], JSON_THROW_ON_ERROR));

        return $bundleDir;
    }

    private function removeBundle(string $bundleDir): void
    {
        @unlink($bundleDir.'/data.json');
        @unlink($bundleDir.'/manifest.json');
        @rmdir($bundleDir.'/assets');
        @rmdir($bundleDir);
    }

    public function test_importer_on_empty_table_keeps_dry_run_and_simulate_write_free_and_real_import_creates_one_row(): void
    {
        AppSetting::query()->delete();
        $bundleDir = $this->makeAppSettingsBundle('Branding Bundle Kosong');
        try {
            $this->artisan('lms:content-import', ['bundle' => $bundleDir, '--dry-run' => true])->assertExitCode(0);
            $this->assertSame(0, AppSetting::count());

            $this->artisan('lms:content-import', ['bundle' => $bundleDir, '--dry-run' => true, '--simulate' => true])->assertExitCode(0);
            $this->assertSame(0, AppSetting::count());

            $this->artisan('lms:content-import', ['bundle' => $bundleDir])->assertExitCode(0);
            $this->assertSame(1, AppSetting::count());
            $this->assertSame('Branding Bundle Kosong', AppSetting::getSettings()->app_name);

            // Impor ulang identik: tetap satu baris, tidak ada perubahan.
            $this->artisan('lms:content-import', ['bundle' => $bundleDir])->assertExitCode(0);
            $this->assertSame(1, AppSetting::count());
        } finally {
            $this->removeBundle($bundleDir);
        }
    }

    public function test_model_singleton_inside_outer_transaction_creates_one_row_and_rolls_back_cleanly(): void
    {
        AppSetting::query()->delete();

        DB::beginTransaction();
        $inner = AppSetting::getSettings();
        $again = AppSetting::getSettings();
        $this->assertSame($inner->id, $again->id);
        $this->assertSame(1, AppSetting::count());
        DB::rollBack();

        $this->assertSame(0, AppSetting::count());
        $this->assertSame(1, AppSetting::getSettings()->newQuery()->count());
    }
}
