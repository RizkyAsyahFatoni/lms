<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\AppSetting;
use App\Models\GoogleSetting;
use App\Models\SsoSetting;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SystemSettingsAuthorizationTest extends TestCase
{
    private array $users = [];
    private AppSetting $appSetting;
    private SsoSetting $ssoSetting;
    private GoogleSetting $googleSetting;
    private ApiKey $apiKey;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);

        $pass = Hash::make('AuthFix#2026!');
        $mk = fn (array $a) => User::create(array_merge([
            'password' => $pass,
            'is_active' => true,
            'tester_kind' => null,
            'email_verified_at' => now(),
        ], $a));

        $this->users = [
            'admin'       => $mk(['name' => 'Admin', 'email' => 'a@auth.test', 'role' => 'admin']),
            'super_admin' => $mk(['name' => 'Super', 'email' => 's@auth.test', 'role' => 'super_admin']),
            'bkpsdm'      => $mk(['name' => 'BKPSDM', 'email' => 'b@auth.test', 'role' => 'bkpsdm']),
            'admin_opd'   => $mk(['name' => 'OPD', 'email' => 'opd@auth.test', 'role' => 'admin_opd', 'opd_name' => 'Dinas Kesehatan']),
            'narasumber'  => $mk(['name' => 'Trainer', 'email' => 'tr@auth.test', 'role' => 'narasumber']),
            'instructor'  => $mk(['name' => 'Inst', 'email' => 'in@auth.test', 'role' => 'instructor']),
        ];

        $this->appSetting = AppSetting::create([
            'app_name' => 'SIKOMPETEN ASLI',
            'tagline' => 'Tagline Asli',
            'badge_text' => 'RESMI',
            'logo_path' => 'uploads/branding/original_logo.png',
            'square_logo_path' => 'uploads/branding/original_square.png',
            'favicon_path' => 'uploads/branding/original_fav.png',
            'footer_description' => 'Deskripsi Asli',
            'jp_default_target' => 20,
            'jp_year_start_month' => 1,
            'featured_grid_layout' => '2x4',
        ]);

        $this->ssoSetting = SsoSetting::create([
            'is_active' => false,
            'provider_name' => 'SSO Asli',
            'client_id' => 'asli-client',
            'authorization_url' => 'https://sso.asli.test/auth',
        ]);

        $this->googleSetting = GoogleSetting::create([
            'is_active' => false,
            'client_id' => 'google-asli',
            'client_secret' => 'secret-asli',
            'button_label' => 'Google',
            'auto_register' => false,
            'default_role' => 'student',
        ]);

        $this->apiKey = ApiKey::create([
            'name' => 'Key Asli',
            'token' => 'token_asli_2026',
            'is_active' => true,
        ]);
    }

    public function test_authorized_admin_aliases_can_access_and_update_system_settings(): void
    {
        foreach (['admin', 'super_admin', 'bkpsdm'] as $role) {
            $user = $this->users[$role];
            $this->actingAs($user)->get('/admin/settings')->assertOk();
            $this->actingAs($user)->get('/admin/sso')->assertOk();
            $this->actingAs($user)->get('/admin/api-integrations')->assertOk();
            $this->actingAs($user)->get('/admin/simpeg')->assertOk();
            $this->actingAs($user)->get('/admin/mail-settings')->assertOk();
            $this->actingAs($user)->get('/admin/roles')->assertOk();
            $this->actingAs($user)->get('/admin/permissions')->assertOk();
            $this->actingAs($user)->get('/admin/activity-logs')->assertOk();
        }

        $this->actingAs($this->users['admin'])
            ->post('/admin/settings/footer', [
                'footer_description' => 'Deskripsi Diperbarui Admin',
            ])
            ->assertRedirect(route('admin.settings.index', ['tab' => 'footer']));

        $this->assertSame('Deskripsi Diperbarui Admin', $this->appSetting->fresh()->footer_description);
    }

    public function test_operational_roles_are_blocked_from_system_settings_and_data_remains_intact(): void
    {
        $fakeImg = UploadedFile::fake()->createWithContent('rogue.png', "\x89PNG\r\n\x1a\n");

        foreach (['admin_opd', 'narasumber', 'instructor'] as $role) {
            $user = $this->users[$role];

            // All system configuration GET routes must return 403
            foreach ([
                '/admin/settings',
                '/admin/branding',
                '/admin/footer',
                '/admin/sso',
                '/admin/api-integrations',
                '/admin/simpeg',
                '/admin/mail-settings',
                '/admin/roles',
                '/admin/permissions',
                '/admin/activity-logs',
            ] as $getUrl) {
                $this->actingAs($user)->get($getUrl)->assertStatus(403, "{$role} seharusnya 403 di GET {$getUrl}");
            }

            // All save, upload, reset, toggle, and revoke mutations must return 403
            $this->actingAs($user)->post('/admin/settings/identity', ['app_name' => 'HACKED', 'logo' => $fakeImg])->assertStatus(403);
            $this->actingAs($user)->post('/admin/branding', ['app_name' => 'HACKED'])->assertStatus(403);
            $this->actingAs($user)->post('/admin/settings/footer', ['footer_description' => 'HACKED'])->assertStatus(403);
            $this->actingAs($user)->post('/admin/footer', ['footer_description' => 'HACKED'])->assertStatus(403);
            $this->actingAs($user)->post('/admin/settings/jp', ['jp_default_target' => 99, 'jp_year_start_month' => 4])->assertStatus(403);
            $this->actingAs($user)->post('/admin/settings/layout', ['featured_grid_layout' => '2x3'])->assertStatus(403);
            $this->actingAs($user)->post('/admin/settings/reset-logo')->assertStatus(403);
            $this->actingAs($user)->post('/admin/settings/reset-square-logo')->assertStatus(403);
            $this->actingAs($user)->post('/admin/settings/reset-favicon')->assertStatus(403);
            $this->actingAs($user)->post('/admin/branding/reset-logo')->assertStatus(403);
            $this->actingAs($user)->post('/admin/branding/reset-square-logo')->assertStatus(403);
            $this->actingAs($user)->post('/admin/branding/reset-favicon')->assertStatus(403);
            $this->actingAs($user)->post('/admin/sso', ['is_active' => 1, 'provider_name' => 'HACKED', 'client_id' => 'evil'])->assertStatus(403);
            $this->actingAs($user)->post('/admin/api-integrations', ['name' => 'Evil Key'])->assertStatus(403);
            $this->actingAs($user)->post('/admin/api-integrations/google', ['is_active' => 1, 'client_id' => 'evil'])->assertStatus(403);
            $this->actingAs($user)->post("/admin/api-integrations/{$this->apiKey->id}/toggle")->assertStatus(403);
            $this->actingAs($user)->delete("/admin/api-integrations/{$this->apiKey->id}")->assertStatus(403);
        }

        // Verify ZERO mutations occurred in database
        $app = $this->appSetting->fresh();
        $this->assertSame('SIKOMPETEN ASLI', $app->app_name);
        $this->assertSame('Deskripsi Asli', $app->footer_description);
        $this->assertSame('uploads/branding/original_logo.png', $app->logo_path);
        $this->assertSame('uploads/branding/original_square.png', $app->square_logo_path);
        $this->assertSame('uploads/branding/original_fav.png', $app->favicon_path);
        $this->assertSame(20, (int) $app->jp_default_target);
        $this->assertSame('2x4', $app->featured_grid_layout);

        $sso = $this->ssoSetting->fresh();
        $this->assertFalse($sso->is_active);
        $this->assertSame('asli-client', $sso->client_id);

        $google = $this->googleSetting->fresh();
        $this->assertFalse($google->is_active);
        $this->assertSame('google-asli', $google->client_id);

        $key = $this->apiKey->fresh();
        $this->assertNotNull($key);
        $this->assertTrue((bool) $key->is_active);
        $this->assertSame(1, ApiKey::count());
    }

    public function test_operational_roles_retain_legitimate_operational_access(): void
    {
        $this->actingAs($this->users['admin_opd'])->get('/dashboard/opd')->assertOk();
        $this->actingAs($this->users['admin_opd'])->get('/admin/opd-requests')->assertOk();

        foreach (['narasumber', 'instructor'] as $role) {
            $this->actingAs($this->users[$role])->get('/dashboard/narasumber')->assertOk();
            $this->actingAs($this->users[$role])->get('/admin/submissions')->assertOk();
            $this->actingAs($this->users[$role])->get('/admin/courses')->assertOk();
        }
    }
}
