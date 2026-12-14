<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Services\TesterAccess;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Fitur UAT "Uji sebagai":
 * - Hanya Administrator reguler aktif (role admin/super_admin/bkpsdm, is_active=true, tester_kind=null)
 *   yang dapat memulai atau memakai sesi impersonasi.
 * - Mendukung seluruh 6 peran kanonik (termasuk Reviewer Talenta) melalui persona sintetis.
 * - Penolakan tegas terhadap pengunjung anonim, pengguna biasa, Admin OPD, akun penguji lama, dan persona tanpa asal.
 * - Validasi per-request, enforcement hak akses di server, audit log, dan tampilan lintas layout.
 */
class TesterRoleSwitchTest extends TestCase
{
    private const ADMIN_PASSWORD = 'Admin-Berau-Aman-2026!';

    /** Penanda rahasia sintetis yang disisipkan ke pesan exception audit; tidak boleh bocor ke log/respons. */
    private const SECRET_MARKER = 'RAHASIA-SINTETIS-9f4c2e-token=sk_live_uat_marker';

    private function assertNoSecretInLogs(array $recordedLogs): void
    {
        $this->assertNotEmpty($recordedLogs);
        foreach ($recordedLogs as $entry) {
            $encoded = json_encode([$entry->level, $entry->message, $entry->context], JSON_PARTIAL_OUTPUT_ON_ERROR);
            $this->assertStringNotContainsString(self::SECRET_MARKER, $encoded);
            $this->assertStringNotContainsString('RAHASIA-SINTETIS', $encoded);
            $this->assertStringNotContainsString(self::ADMIN_PASSWORD, $encoded);
            $this->assertArrayNotHasKey('error', $entry->context);
            $this->assertArrayNotHasKey('message', $entry->context);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        User::where('tester_kind', 'persona')->delete();
    }

    private function vpsUatMode(array $extra = [], bool $csrf = false): void
    {
        if (! $csrf) {
            $this->withoutMiddleware(ValidateCsrfToken::class);
        }
        $this->app['env'] = 'production';
        config(array_merge([
            'app.debug' => false,
            'tester.enabled' => true,
        ], $extra));
    }

    private function localUatMode(bool $csrf = false): void
    {
        if (! $csrf) {
            $this->withoutMiddleware(ValidateCsrfToken::class);
        }
        $this->app['env'] = 'local';
        config([
            'app.debug' => true,
            'tester.enabled' => null,
        ]);
    }

    private function regularUser(string $role = 'admin', ?string $testerKind = null, bool $active = true): User
    {
        $user = new User;
        $user->forceFill([
            'name' => 'Akun Uji '.$role,
            'email' => 'uji-'.$role.'-'.bin2hex(random_bytes(3)).'@beraukab.go.id',
            'password' => Hash::make(self::ADMIN_PASSWORD),
            'role' => $role,
            'is_active' => $active,
            'tester_kind' => $testerKind,
        ])->save();

        return $user;
    }

    public function test_csrf_is_enforced_before_any_role_switch(): void
    {
        $this->vpsUatMode([], true);
        $admin = $this->regularUser('admin');

        $this->actingAs($admin)->post(route('tester.switch', 'peserta'))->assertStatus(419);
        $this->assertAuthenticatedAs($admin);
    }

    public function test_feature_returns_404_and_hides_panel_when_disabled(): void
    {
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->app['env'] = 'production';
        config(['app.debug' => false, 'tester.enabled' => null]);

        $admin = $this->regularUser('admin');

        $this->post(route('tester.switch', 'peserta'))->assertNotFound();
        $this->actingAs($admin)->post(route('tester.switch', 'peserta'))->assertNotFound();
        $this->actingAs($admin)->post(route('tester.return'))->assertNotFound();

        $dashboardHtml = $this->actingAs($admin)->get('/admin')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-uat-role-dropdown', $dashboardHtml);
        $this->assertStringNotContainsString('data-uat-admin-panel', $dashboardHtml);
        $this->assertStringNotContainsString('/tester/switch', $dashboardHtml);
    }

    public function test_anonymous_and_unauthorized_accounts_are_denied_in_both_local_and_vps(): void
    {
        $legacyTester = $this->regularUser('admin', 'tester');
        $adminOpd = $this->regularUser('admin_opd');
        $learner = $this->regularUser('asn_learner');
        $trainer = $this->regularUser('narasumber');
        $pimpinan = $this->regularUser('pimpinan');
        $reviewer = $this->regularUser('reviewer_talent');

        foreach (['localUatMode', 'vpsUatMode'] as $mode) {
            auth()->logout();
            $this->flushSession();
            $this->{$mode}();

            // Pengunjung anonim ditolak di lokal maupun VPS.
            foreach (array_keys(config('tester.personas')) as $roleKey) {
                $this->post(route('tester.switch', $roleKey))->assertForbidden();
                $this->assertGuest();
            }
            $this->post(route('tester.return'))->assertForbidden();
            $this->assertGuest();

            // Akun penguji lama (tester_kind='tester'), Admin OPD, pengguna biasa, narasumber, pimpinan, reviewer ditolak.
            foreach ([$legacyTester, $adminOpd, $learner, $trainer, $pimpinan, $reviewer] as $actor) {
                $this->actingAs($actor)->post(route('tester.switch', 'peserta'))->assertForbidden();
                $this->actingAs($actor)->post(route('tester.return'))->assertForbidden();
                // Memalsukan session origin tidak memberikan hak impersonasi.
                $this->actingAs($actor)
                    ->withSession([TesterAccess::SESSION_ORIGIN => $actor->id])
                    ->post(route('tester.switch', 'admin'))
                    ->assertForbidden();
                $this->flushSession();
                $this->assertAuthenticatedAs($actor);
            }
        }
    }

    public function test_orphan_persona_without_valid_origin_session_is_rejected(): void
    {
        $this->vpsUatMode();
        $persona = app(TesterAccess::class)->ensurePersona('admin');
        $nonAdmin = $this->regularUser('admin_opd');
        $legacyTester = $this->regularUser('admin', 'tester');

        // Tanpa marker sesi asal: dihentikan oleh ValidateTesterSession.
        $this->actingAs($persona)->post(route('tester.switch', 'peserta'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->actingAs($persona)->post(route('tester.return'))->assertRedirect(route('login'));
        $this->assertGuest();

        // Origin menunjuk ke Admin OPD atau akun penguji lama: ditolak & sesi diakhiri.
        foreach ([$nonAdmin, $legacyTester] as $badOrigin) {
            $this->actingAs($persona)
                ->withSession([
                    TesterAccess::SESSION_PERSONA => 'admin',
                    TesterAccess::SESSION_ORIGIN => $badOrigin->id,
                ])
                ->get('/admin')
                ->assertRedirect(route('login'));
            $this->assertGuest();
        }
    }

    public function test_denied_switch_requests_do_not_consume_login_throttle(): void
    {
        $this->vpsUatMode();
        for ($i = 0; $i < 8; $i++) {
            $this->post(route('tester.switch', 'peserta'))->assertForbidden();
        }

        $admin = $this->regularUser('admin');
        $this->post('/login', ['email' => $admin->email, 'password' => self::ADMIN_PASSWORD])->assertRedirect();
        $this->assertAuthenticatedAs($admin);
    }

    public function test_regular_admin_can_impersonate_all_six_roles_switch_between_them_and_return_to_admin_dashboard(): void
    {
        $this->vpsUatMode();
        $admin = $this->regularUser('admin');

        $expected = [
            'admin' => ['role' => 'admin', 'dashboard' => '/admin', 'text' => 'Superadmin Management Portal'],
            'peserta' => ['role' => 'asn_learner', 'dashboard' => '/dashboard', 'text' => 'Kelas'],
            'trainer' => ['role' => 'narasumber', 'dashboard' => '/dashboard', 'text' => 'Ruang Kerja Pengajar'],
            'admin_opd' => ['role' => 'admin_opd', 'dashboard' => '/dashboard', 'text' => 'Pusat Kendali Pelatihan ASN'],
            'pimpinan' => ['role' => 'pimpinan', 'dashboard' => '/dashboard', 'text' => 'Dashboard Eksekutif'],
            'reviewer_talent' => ['role' => 'reviewer_talent', 'dashboard' => '/dashboard', 'text' => 'Evaluasi Rencana Pengembangan'],
        ];
        $this->assertCount(6, config('tester.personas'));

        $this->actingAs($admin);
        $adminHtml = $this->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('data-uat-role-dropdown', $adminHtml);
        $this->assertStringContainsString('Administrator', $adminHtml);
        $this->assertStringNotContainsString('data-uat-admin-panel', $adminHtml);
        $this->assertStringNotContainsString('sama hak dengan', $adminHtml);

        // Pastikan setiap pilihan peran di dropdown hanya menampilkan nama peran satu kali tanpa kode internal.
        if (preg_match('/data-uat-role-menu.*?<\/div>\s*<\/div>/s', $adminHtml, $menuMatch)) {
            $menuHtml = $menuMatch[0];
            foreach (['Administrator', 'Peserta ASN', 'Trainer', 'Admin OPD', 'Pimpinan', 'Reviewer Talenta'] as $label) {
                $this->assertSame(1, substr_count($menuHtml, $label), "Label '{$label}' harus tampil tepat satu kali di dropdown.");
            }
            foreach (['asn_learner', 'narasumber', 'reviewer_talent', 'admin_opd'] as $internalCode) {
                $this->assertStringNotContainsString('>' . $internalCode, $menuHtml);
            }
        } else {
            $this->fail('Menu dropdown peran header tidak ditemukan pada HTML dashboard admin.');
        }

        // Peran non-admin (Admin OPD) yang membuka halaman panel admin tidak boleh melihat dropdown impersonasi.
        $adminOpd = $this->regularUser('admin_opd');
        $opdAdminHtml = $this->actingAs($adminOpd)->get('/admin/courses')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-uat-role-dropdown', $opdAdminHtml);
        $this->actingAs($admin);

        $previousSessionId = session()->getId();

        foreach ($expected as $key => $meta) {
            $this->post(route('tester.switch', $key))->assertRedirect(route('dashboard'));

            $currentSessionId = session()->getId();
            $this->assertNotSame($previousSessionId, $currentSessionId, "ID sesi harus beregenerasi saat pindah ke {$key}");
            $previousSessionId = $currentSessionId;

            $effective = auth()->user();
            $this->assertSame($meta['role'], $effective->role);
            $this->assertSame('persona', $effective->tester_kind);
            $this->assertSame($admin->id, session(TesterAccess::SESSION_ORIGIN));
            $this->assertSame($key, session(TesterAccess::SESSION_PERSONA));

            $res = $this->followingRedirects()->get('/dashboard');
            $res->assertOk();
            $page = $res->getContent();
            $this->assertStringContainsString('data-tester-switcher', $page);
            $this->assertStringContainsString('Kembali ke Administrator', $page);
            $this->assertStringContainsString('memakai database lingkungan ini', $page);
        }

        // Kembali ke Administrator asal membawa ke dashboard Administrator asal (/admin).
        $this->post(route('tester.return'))->assertRedirect(route('admin.dashboard'));
        $this->assertNotSame($previousSessionId, session()->getId());
        $this->assertAuthenticatedAs($admin);
        $this->assertNull(session(TesterAccess::SESSION_ORIGIN));
        $this->assertNull(session(TesterAccess::SESSION_PERSONA));
        $this->get('/admin')->assertOk();
    }

    public function test_impersonation_bar_also_renders_inside_participant_classroom_player(): void
    {
        $this->vpsUatMode();
        $admin = $this->regularUser('admin');
        $course = Course::first();
        $lesson = $course ? Lesson::where('course_id', $course->id)->orderBy('order')->first() : null;

        if (! $course || ! $lesson) {
            $category = \App\Models\Category::firstOrCreate(
                ['slug' => 'uji-uat-kategori'],
                ['name' => 'Kategori Uji UAT']
            );
            $course = Course::create([
                'title' => 'Kursus Uji UAT Classroom',
                'slug' => 'kursus-uji-uat-classroom',
                'category_id' => $category->id,
                'instructor_id' => $admin->id,
                'created_by' => $admin->id,
                'is_published' => true,
            ]);
            $lesson = Lesson::create([
                'course_id' => $course->id,
                'title' => 'Materi Uji 1',
                'slug' => 'materi-uji-1',
                'section_title' => 'Bagian 1',
                'type' => 'text',
                'content' => '<p>Materi uji UAT</p>',
                'order' => 1,
                'duration_minutes' => 15,
            ]);
        }

        $this->actingAs($admin)->post(route('tester.switch', 'peserta'))->assertRedirect();
        $html = $this->get(route('classroom.show', [$course->slug, $lesson->slug]))->assertOk()->getContent();

        $this->assertStringContainsString('data-tester-switcher', $html);
        $this->assertStringContainsString('Sedang menguji sebagai: Peserta ASN', $html);
        $this->assertStringContainsString('Kembali ke Administrator', $html);
    }

    public function test_server_authorization_enforced_while_impersonating_peserta_until_returning(): void
    {
        $this->vpsUatMode();
        $admin = $this->regularUser('admin');
        $targetUser = $this->regularUser('asn_learner');

        $this->actingAs($admin)->post(route('tester.switch', 'peserta'))->assertRedirect();

        // Tindakan dan halaman admin harus ditolak (403) selama menjadi Peserta ASN.
        $this->get('/admin')->assertForbidden();
        $this->get('/admin/users')->assertForbidden();
        $this->post('/admin/settings/identity', ['app_name' => 'Ubah Ilegal'])->assertForbidden();
        $this->post("/admin/users/{$targetUser->id}/toggle-status")->assertForbidden();
        $this->get('/dashboard/eksekutif')->assertForbidden();
        $this->get('/dashboard/opd')->assertForbidden();
        $this->get('/dashboard/talenta')->assertForbidden();

        // Setelah kembali ke Administrator, hak akses admin pulih.
        $this->post(route('tester.return'))->assertRedirect(route('admin.dashboard'));
        $this->get('/admin')->assertOk();
        $this->get('/admin/users')->assertOk();
    }

    public function test_mid_session_permission_revocation_feature_off_or_persona_drift_terminates_session(): void
    {
        $scenarios = [
            'origin role diturunkan' => fn (User $origin) => $origin->forceFill(['role' => 'asn_learner'])->save(),
            'origin dinonaktifkan' => fn (User $origin) => $origin->forceFill(['is_active' => false])->save(),
            'origin ditandai tester' => fn (User $origin) => $origin->forceFill(['tester_kind' => 'tester'])->save(),
            'origin dihapus' => fn (User $origin) => $origin->delete(),
            'fitur dimatikan' => fn () => config(['tester.enabled' => false]),
            'persona dinonaktifkan' => fn () => auth()->user()->forceFill(['is_active' => false])->save(),
            'role persona diubah' => fn () => auth()->user()->forceFill(['role' => 'pimpinan'])->save(),
        ];

        foreach ($scenarios as $name => $sabotage) {
            $this->vpsUatMode();
            $admin = $this->regularUser('admin');
            $this->actingAs($admin)->post(route('tester.switch', 'admin'))->assertRedirect();
            $this->get('/admin')->assertOk();

            $sabotage($admin);

            $this->get('/admin')->assertRedirect(route('login'), $name);
            $this->assertGuest();
            $this->assertNull(session(TesterAccess::SESSION_ORIGIN));
            $this->assertNull(session(TesterAccess::SESSION_PERSONA));

            // Pulihkan status persona agar skenario berikutnya di dalam transaksi yang sama tidak terkena 409.
            User::where('tester_kind', 'persona')->where('email', 'persona-admin@tester.invalid')->update([
                'is_active' => true,
                'role' => 'admin',
            ]);
        }
    }

    public function test_logout_clears_all_impersonation_markers_and_records_audit_events(): void
    {
        $this->vpsUatMode();
        $admin = $this->regularUser('admin');

        $this->actingAs($admin)->post(route('tester.switch', 'peserta'))->assertRedirect();
        $this->post(route('tester.switch', 'pimpinan'))->assertRedirect();
        $this->post(route('tester.return'))->assertRedirect();

        // Mulai lagi lalu logout di tengah impersonasi.
        $this->post(route('tester.switch', 'reviewer_talent'))->assertRedirect();
        $this->post(route('logout'))->assertRedirect(route('home'));

        $this->assertGuest();
        $this->assertNull(session(TesterAccess::SESSION_ORIGIN));
        $this->assertNull(session(TesterAccess::SESSION_PERSONA));

        foreach (['tester_role_start', 'tester_role_switch', 'tester_role_return', 'tester_role_end'] as $action) {
            $log = ActivityLog::where('action', $action)->latest('id')->first();
            $this->assertNotNull($log, "Audit log {$action} harus tercatat");
            $this->assertSame($admin->id, $log->properties['origin_admin_id'] ?? null);
            $this->assertArrayHasKey('persona_role', $log->properties ?? []);
            $this->assertStringNotContainsString(self::ADMIN_PASSWORD, json_encode($log->toArray()));
        }
    }

    public function test_switch_refuses_invalid_or_conflicting_persona_before_touching_session(): void
    {
        $this->vpsUatMode();
        $admin = $this->regularUser('admin');

        // 1. Email persona dimiliki akun non-persona.
        $owner = $this->regularUser('instructor');
        $owner->forceFill(['email' => 'persona-trainer@tester.invalid'])->save();
        $snapshot = $owner->fresh()->getAttributes();

        $this->actingAs($admin)->post(route('tester.switch', 'trainer'))->assertStatus(409);
        $this->assertAuthenticatedAs($admin);
        $this->assertNull(session(TesterAccess::SESSION_ORIGIN));
        $this->assertSame($snapshot, $owner->fresh()->getAttributes());

        // 2. Persona nonaktif atau perannya berubah: ditolak 409 tanpa memperbaiki atau menimpa.
        $pimpinan = app(TesterAccess::class)->ensurePersona('pimpinan');
        $pimpinan->forceFill(['is_active' => false])->save();

        $this->actingAs($admin)->post(route('tester.switch', 'pimpinan'))->assertStatus(409);
        $this->assertAuthenticatedAs($admin);
        $this->assertFalse((bool) $pimpinan->fresh()->is_active);
    }

    public function test_unknown_role_is_404_and_get_is_not_allowed(): void
    {
        $this->vpsUatMode();
        $admin = $this->regularUser('admin');

        $this->actingAs($admin)->post(route('tester.switch', 'role_palsu'))->assertNotFound();
        $this->actingAs($admin)->get('/tester/switch/peserta')->assertStatus(405);
    }

    public function test_persona_accounts_cannot_login_with_a_password(): void
    {
        $this->vpsUatMode();
        $persona = app(TesterAccess::class)->ensurePersona('admin');
        $persona->forceFill(['password' => Hash::make('Password-Persona-Uji-1')])->save();

        $this->post('/login', ['email' => $persona->email, 'password' => 'Password-Persona-Uji-1'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_audit_failure_during_start_or_switch_rejects_switch_and_preserves_previous_session(): void
    {
        $this->vpsUatMode();
        $admin = $this->regularUser('admin');
        $this->actingAs($admin);

        $recordedLogs = [];
        \Illuminate\Support\Facades\Log::listen(function (\Illuminate\Log\Events\MessageLogged $event) use (&$recordedLogs) {
            $recordedLogs[] = $event;
        });

        // 1. Kegagalan audit saat memulai sesi Uji sebagai (tester_role_start) menolak perpindahan & mempertahankan admin.
        ActivityLog::creating(function () {
            throw new \RuntimeException('Simulasi gagal tulis audit log saat mulai '.self::SECRET_MARKER, 1205);
        });
        try {
            $startResp = $this->withSession(['uat_sentinel' => 'admin-stay'])
                ->post(route('tester.switch', 'peserta'))
                ->assertStatus(500);
            $this->assertStringNotContainsString(self::SECRET_MARKER, (string) $startResp->getContent());
        } finally {
            ActivityLog::flushEventListeners();
            ActivityLog::boot();
        }

        $this->assertAuthenticatedAs($admin);
        $this->assertSame('admin-stay', session('uat_sentinel'));
        $this->assertNull(session(TesterAccess::SESSION_ORIGIN));
        $this->assertNull(session(TesterAccess::SESSION_PERSONA));

        // 2. Mulai sesi peserta secara sah, lalu gagalkan audit saat berpindah ke pimpinan (tester_role_switch).
        $this->post(route('tester.switch', 'peserta'))->assertRedirect(route('dashboard'));
        $pesertaUser = auth()->user();

        // Uji juga langsung di level TesterAccess bahwa session()->getId() tidak ikut berubah saat ditolak.
        $directStore = new \Illuminate\Session\Store('uat-direct', new \Illuminate\Session\ArraySessionHandler(120));
        $directStore->start();
        $directReq = \Illuminate\Http\Request::create('/tester/switch/pimpinan', 'POST');
        $directReq->setLaravelSession($directStore);
        $directReq->session()->put(TesterAccess::SESSION_ORIGIN, $admin->id);
        $directReq->session()->put(TesterAccess::SESSION_PERSONA, 'peserta');
        $directSessionId = $directReq->session()->getId();

        ActivityLog::creating(function () {
            throw new \RuntimeException('Simulasi gagal tulis audit log saat pindah peran '.self::SECRET_MARKER);
        });
        try {
            $switchResp = $this->post(route('tester.switch', 'pimpinan'))->assertStatus(500);
            $this->assertStringNotContainsString(self::SECRET_MARKER, (string) $switchResp->getContent());

            try {
                app(TesterAccess::class)->switchTo($directReq, 'pimpinan');
                $this->fail('Seharusnya melempar HttpException 500 saat audit gagal');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(500, $e->getStatusCode());
            }
        } finally {
            ActivityLog::flushEventListeners();
            ActivityLog::boot();
        }

        $this->assertAuthenticatedAs($pesertaUser);
        $this->assertSame($directSessionId, $directReq->session()->getId());
        $this->assertSame($admin->id, session(TesterAccess::SESSION_ORIGIN));
        $this->assertSame('peserta', session(TesterAccess::SESSION_PERSONA));
        $this->assertSame($admin->id, $directReq->session()->get(TesterAccess::SESSION_ORIGIN));
        $this->assertSame('peserta', $directReq->session()->get(TesterAccess::SESSION_PERSONA));

        $uatErrorLogs = array_values(array_filter($recordedLogs, fn ($e) => str_contains($e->message, '[UAT] Gagal mencatat audit impersonasi')));
        $this->assertCount(3, $uatErrorLogs);
        $this->assertSame('tester_role_start', $uatErrorLogs[0]->context['action'] ?? null);
        $this->assertSame('tester_role_switch', $uatErrorLogs[1]->context['action'] ?? null);
        $this->assertSame('tester_role_switch', $uatErrorLogs[2]->context['action'] ?? null);

        // Konteks aman: aksi, ID asal, key peran, kelas exception, dan kode kesalahan bila ada.
        $this->assertSame($admin->id, $uatErrorLogs[0]->context['origin_admin_id'] ?? null);
        $this->assertSame('peserta', $uatErrorLogs[0]->context['persona_key'] ?? null);
        $this->assertSame(\RuntimeException::class, $uatErrorLogs[0]->context['exception'] ?? null);
        $this->assertSame('1205', $uatErrorLogs[0]->context['error_code'] ?? null);
        $this->assertSame('pimpinan', $uatErrorLogs[1]->context['persona_key'] ?? null);
        $this->assertArrayNotHasKey('error_code', $uatErrorLogs[1]->context);
        $this->assertNoSecretInLogs($recordedLogs);
    }

    public function test_audit_failure_during_logout_or_revocation_still_ends_session_and_logs_without_credentials(): void
    {
        $this->vpsUatMode();
        $admin = $this->regularUser('admin');
        $recordedLogs = [];
        \Illuminate\Support\Facades\Log::listen(function (\Illuminate\Log\Events\MessageLogged $event) use (&$recordedLogs) {
            $recordedLogs[] = $event;
        });

        // 1. Gagal audit saat logout di tengah impersonasi: sesi tetap berakhir & kegagalan operasional dicatat tanpa kredensial.
        $this->actingAs($admin)->post(route('tester.switch', 'peserta'))->assertRedirect();
        ActivityLog::creating(function () {
            throw new \RuntimeException('Simulasi gagal audit saat logout '.self::SECRET_MARKER);
        });
        try {
            $this->post(route('logout'))->assertRedirect(route('home'));
        } finally {
            ActivityLog::flushEventListeners();
            ActivityLog::boot();
        }

        $this->assertGuest();
        $this->assertNull(session(TesterAccess::SESSION_ORIGIN));
        $this->assertNull(session(TesterAccess::SESSION_PERSONA));

        // 2. Gagal audit saat pencabutan izin (ValidateTesterSession): sesi tetap berakhir & kegagalan dicatat tanpa kredensial.
        $this->actingAs($admin)->post(route('tester.switch', 'admin'))->assertRedirect();
        $admin->forceFill(['is_active' => false])->save();

        ActivityLog::creating(function () {
            throw new \RuntimeException('Simulasi gagal audit saat pencabutan izin '.self::SECRET_MARKER);
        });
        try {
            $this->get('/admin')->assertRedirect(route('login'));
        } finally {
            ActivityLog::flushEventListeners();
            ActivityLog::boot();
        }

        $this->assertGuest();
        $this->assertNull(session(TesterAccess::SESSION_ORIGIN));
        $this->assertNull(session(TesterAccess::SESSION_PERSONA));

        $uatErrorLogs = array_values(array_filter($recordedLogs, fn ($e) => str_contains($e->message, '[UAT] Gagal mencatat audit impersonasi')));
        $this->assertGreaterThanOrEqual(2, count($uatErrorLogs));
        foreach ($uatErrorLogs as $entry) {
            $encoded = json_encode([$entry->message, $entry->context]);
            $this->assertStringNotContainsString(self::ADMIN_PASSWORD, $encoded);
            $this->assertArrayNotHasKey('password', $entry->context);
            $this->assertArrayNotHasKey('token', $entry->context);
            $this->assertSame('tester_role_end', $entry->context['action'] ?? null);
            $this->assertSame(\RuntimeException::class, $entry->context['exception'] ?? null);
        }
        $this->assertNoSecretInLogs($recordedLogs);
    }
}
