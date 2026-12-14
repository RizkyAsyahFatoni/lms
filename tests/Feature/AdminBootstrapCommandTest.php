<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\TesterAccess;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminBootstrapCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Simulasikan kondisi awal VPS: 5 persona + 1 akun penguji lama, 0 Administrator reguler aktif.
        User::whereIn('role', ['admin', 'super_admin', 'bkpsdm'])
            ->whereNull('tester_kind')
            ->delete();
        User::where('tester_kind', 'persona')->delete();
        User::where('email', 'lms@berau.com')->delete();

        $access = app(TesterAccess::class);
        foreach (['admin', 'peserta', 'trainer', 'admin_opd', 'pimpinan'] as $key) {
            $access->ensurePersona($key);
        }

        $legacyTester = new User;
        $legacyTester->forceFill([
            'name' => 'Penguji Lama Berau',
            'email' => 'lms@berau.com',
            'password' => Hash::make('SandiLama-123456'),
            'role' => 'admin',
            'is_active' => true,
            'tester_kind' => 'tester',
        ])->save();
    }

    public function test_bootstrap_creates_first_regular_admin_on_vps_like_initial_state(): void
    {
        $secret = 'Admin-Berau-Aman-2026!';
        $personaCountBefore = User::where('tester_kind', 'persona')->count();
        $legacySnapshot = User::where('email', 'lms@berau.com')->firstOrFail()->getAttributes();

        $this->artisan('lms:admin-bootstrap')
            ->expectsQuestion('Nama lengkap Administrator', 'Administrator BKPSDM Pertama')
            ->expectsQuestion('Email Administrator', 'Admin.Utama@BerauKab.go.id')
            ->expectsQuestion('Kata sandi Administrator (minimal 12 karakter)', $secret)
            ->expectsQuestion('Konfirmasi kata sandi Administrator', $secret)
            ->assertExitCode(0)
            ->doesntExpectOutputToContain($secret);

        $admin = User::where('email', 'admin.utama@beraukab.go.id')->firstOrFail();
        $this->assertSame('admin', $admin->role);
        $this->assertTrue((bool) $admin->is_active);
        $this->assertNull($admin->tester_kind);
        $this->assertTrue(Hash::check($secret, $admin->password));

        // Akun penguji lama dan semua persona dipertahankan utuh.
        $this->assertSame($personaCountBefore, User::where('tester_kind', 'persona')->count());
        $this->assertSame($legacySnapshot, User::where('email', 'lms@berau.com')->firstOrFail()->getAttributes());

        // Sandi tidak pernah dicatat pada audit log.
        $audit = ActivityLog::where('action', 'admin_bootstrap')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString($secret, json_encode($audit->toArray()));

        // Bisa login melalui formulir /login dan langsung menuju dashboard admin.
        $this->post('/login', [
            'email' => 'admin.utama@beraukab.go.id',
            'password' => $secret,
        ])->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($admin);
    }

    public function test_bootstrap_stops_when_an_active_regular_admin_already_exists(): void
    {
        $secret = 'Admin-Berau-Pertama-2026!';
        $this->artisan('lms:admin-bootstrap')
            ->expectsQuestion('Nama lengkap Administrator', 'Admin Pertama')
            ->expectsQuestion('Email Administrator', 'admin1@beraukab.go.id')
            ->expectsQuestion('Kata sandi Administrator (minimal 12 karakter)', $secret)
            ->expectsQuestion('Konfirmasi kata sandi Administrator', $secret)
            ->assertExitCode(0);

        $countAfterFirst = User::count();
        $snapshot = User::orderBy('id')->get()->map(fn (User $u) => $u->getAttributes())->all();

        // Pemanggilan ulang langsung berhenti sebelum prompt dan tidak mengubah akun apa pun.
        $this->artisan('lms:admin-bootstrap')
            ->expectsOutputToContain('sudah ada Administrator reguler aktif')
            ->assertExitCode(1);

        $this->assertSame($countAfterFirst, User::count());
        $this->assertSame($snapshot, User::orderBy('id')->get()->map(fn (User $u) => $u->getAttributes())->all());
    }

    public function test_bootstrap_stops_for_all_active_regular_admin_role_aliases(): void
    {
        foreach (['admin', 'super_admin', 'bkpsdm'] as $alias) {
            User::whereIn('role', ['admin', 'super_admin', 'bkpsdm'])
                ->whereNull('tester_kind')
                ->delete();

            $existing = new User;
            $existing->forceFill([
                'name' => 'Existing '.$alias,
                'email' => "existing-{$alias}@beraukab.go.id",
                'password' => Hash::make('Admin-Berau-Aman-2026!'),
                'role' => $alias,
                'is_active' => true,
                'tester_kind' => null,
            ])->save();

            $snapshot = User::orderBy('id')->get()->map(fn (User $u) => $u->getAttributes())->all();

            $this->artisan('lms:admin-bootstrap')
                ->expectsOutputToContain('sudah ada Administrator reguler aktif')
                ->assertExitCode(1);

            $this->assertSame($snapshot, User::orderBy('id')->get()->map(fn (User $u) => $u->getAttributes())->all(), "alias {$alias} harus menghentikan bootstrap");
        }

        // Akun admin nonaktif bukan Administrator reguler aktif: bootstrap tetap boleh berjalan.
        User::whereIn('role', ['admin', 'super_admin', 'bkpsdm'])->whereNull('tester_kind')->delete();
        $inactive = new User;
        $inactive->forceFill([
            'name' => 'Inactive Admin',
            'email' => 'inactive-admin@beraukab.go.id',
            'password' => Hash::make('Admin-Berau-Aman-2026!'),
            'role' => 'bkpsdm',
            'is_active' => false,
            'tester_kind' => null,
        ])->save();

        $this->artisan('lms:admin-bootstrap')
            ->expectsQuestion('Nama lengkap Administrator', 'Admin Pengganti')
            ->expectsQuestion('Email Administrator', 'admin-pengganti@beraukab.go.id')
            ->expectsQuestion('Kata sandi Administrator (minimal 12 karakter)', 'Admin-Berau-Aman-2026!')
            ->expectsQuestion('Konfirmasi kata sandi Administrator', 'Admin-Berau-Aman-2026!')
            ->assertExitCode(0);
    }

    public function test_bootstrap_refuses_case_insensitive_email_conflict_including_legacy_tester_and_personas(): void
    {
        foreach (['LMS@BERAU.COM', 'Persona-Admin@Tester.Invalid'] as $conflictEmail) {
            $before = User::orderBy('id')->get()->map(fn (User $u) => $u->getAttributes())->all();

            $this->artisan('lms:admin-bootstrap')
                ->expectsQuestion('Nama lengkap Administrator', 'Admin Bentrok')
                ->expectsQuestion('Email Administrator', $conflictEmail)
                ->expectsQuestion('Kata sandi Administrator (minimal 12 karakter)', 'Admin-Berau-Aman-2026!')
                ->expectsQuestion('Konfirmasi kata sandi Administrator', 'Admin-Berau-Aman-2026!')
                ->assertExitCode(1)
                ->doesntExpectOutputToContain('Admin-Berau-Aman-2026!');

            $this->assertSame($before, User::orderBy('id')->get()->map(fn (User $u) => $u->getAttributes())->all());
        }
    }

    public function test_bootstrap_rejects_invalid_email_or_short_or_mismatched_password_without_printing_secret(): void
    {
        $before = User::orderBy('id')->get()->map(fn (User $u) => $u->getAttributes())->all();

        $this->artisan('lms:admin-bootstrap')
            ->expectsQuestion('Nama lengkap Administrator', 'Admin Sandi Pendek')
            ->expectsQuestion('Email Administrator', 'admin-baru@beraukab.go.id')
            ->expectsQuestion('Kata sandi Administrator (minimal 12 karakter)', 'Pendek123')
            ->expectsQuestion('Konfirmasi kata sandi Administrator', 'Pendek123')
            ->assertExitCode(1)
            ->doesntExpectOutputToContain('Pendek123');

        $this->artisan('lms:admin-bootstrap')
            ->expectsQuestion('Nama lengkap Administrator', 'Admin Beda Sandi')
            ->expectsQuestion('Email Administrator', 'admin-baru@beraukab.go.id')
            ->expectsQuestion('Kata sandi Administrator (minimal 12 karakter)', 'Rahasia-Panjang-123')
            ->expectsQuestion('Konfirmasi kata sandi Administrator', 'Rahasia-Berbeda-456')
            ->assertExitCode(1)
            ->doesntExpectOutputToContain('Rahasia-Panjang-123')
            ->doesntExpectOutputToContain('Rahasia-Berbeda-456');

        $this->artisan('lms:admin-bootstrap')
            ->expectsQuestion('Nama lengkap Administrator', 'Admin Email Salah')
            ->expectsQuestion('Email Administrator', 'bukan-email')
            ->expectsQuestion('Kata sandi Administrator (minimal 12 karakter)', 'Rahasia-Panjang-123')
            ->expectsQuestion('Konfirmasi kata sandi Administrator', 'Rahasia-Panjang-123')
            ->assertExitCode(1);

        $this->assertSame($before, User::orderBy('id')->get()->map(fn (User $u) => $u->getAttributes())->all());
    }
}
