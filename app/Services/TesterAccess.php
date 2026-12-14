<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Layanan UAT "Uji sebagai" berbasis impersonasi Administrator reguler.
 *
 * Aturan keamanan (ditegakkan di server pada setiap request):
 *  - Sakelar dikendalikan oleh TESTER_ROLE_SWITCH (default aktif di local/testing, mati di production);
 *  - Hanya Administrator reguler aktif (User::isRegularAdmin(): admin/super_admin/bkpsdm, is_active=true,
 *    tester_kind=null) yang boleh memulai, berpindah peran, atau kembali;
 *  - Akun penguji lama (tester_kind='tester'), persona, Admin OPD, peserta, dan pengunjung anonim ditolak (403);
 *  - Target selalu dipilih dari key peran pada config('tester.personas') -> akun sintetis persona-*@tester.invalid;
 *  - ID Administrator asal disimpan di sesi server dan dipertahankan saat berpindah antarperan;
 *  - ID sesi diregenerasi pada setiap perpindahan dan pengembalian identitas;
 *  - Setiap request selama impersonasi divalidasi ulang oleh ValidateTesterSession.
 */
class TesterAccess
{
    public const SESSION_ORIGIN = 'tester.origin_id';

    public const SESSION_PERSONA = 'tester.persona';

    public function enabled(): bool
    {
        $v = config('tester.enabled');

        if ($v === null || $v === '') {
            return app()->environment('local', 'testing');
        }

        return filter_var($v, FILTER_VALIDATE_BOOLEAN);
    }

    /** @return array<string, array<string, mixed>> */
    public function personas(): array
    {
        return config('tester.personas', []);
    }

    public function isEligibleOriginAdmin(?User $user): bool
    {
        return $user !== null && $user->isRegularAdmin();
    }

    public function isImpersonating(Request $request): bool
    {
        return $request->hasSession()
            && ($request->session()->has(self::SESSION_ORIGIN) || $request->session()->has(self::SESSION_PERSONA));
    }

    /**
     * Mengembalikan Administrator asal yang sah untuk memulai atau melanjutkan perpindahan peran.
     */
    public function originAdmin(Request $request): ?User
    {
        if (! $this->enabled() || ! $request->hasSession()) {
            return null;
        }

        $session = $request->session();
        if ($session->has(self::SESSION_ORIGIN)) {
            $origin = User::find($session->get(self::SESSION_ORIGIN));
            if (! $this->isEligibleOriginAdmin($origin)) {
                return null;
            }

            $current = Auth::user();
            if ($current !== null && $current->id === $origin->id && ! $session->has(self::SESSION_PERSONA)) {
                return $origin;
            }

            return $this->personaSessionValid($request, $current) ? $origin : null;
        }

        $current = Auth::user();

        return $this->isEligibleOriginAdmin($current) ? $current : null;
    }

    /** Masuk atau berpindah ke peran uji sintetis; mengembalikan akun persona efektif. */
    public function switchTo(Request $request, string $key): User
    {
        abort_unless($this->enabled(), 404, 'Fitur Uji sebagai tidak aktif.');

        $origin = $this->originAdmin($request);
        abort_if($origin === null, 403, 'Hanya Administrator reguler aktif yang dapat menggunakan fitur Uji sebagai.');
        abort_unless(isset($this->personas()[$key]), 404, 'Peran uji tidak dikenal.');

        try {
            $persona = $this->ensurePersona($key);
        } catch (TesterPersonaInvalid $e) {
            // Persona sudah ada tetapi nonaktif / perannya tidak sesuai definisi: tolak tanpa mengubah akun
            // maupun identitas sesi asal (pemeriksaan terjadi sebelum Auth/sesi disentuh).
            abort(409, 'Akun peran uji tidak sesuai definisi (nonaktif atau perannya berbeda). Hubungi administrator.');
        } catch (TesterIdentityConflict $e) {
            abort(409, 'Konflik identitas akun uji: email peran sudah dipakai akun lain. Hubungi administrator.');
        }

        $session = $request->session();
        $previousPersona = $session->get(self::SESSION_PERSONA);

        $action = $previousPersona === null ? 'tester_role_start' : 'tester_role_switch';
        $description = $previousPersona === null
            ? "Administrator {$origin->name} memulai sesi Uji sebagai '{$key}'"
            : "Administrator {$origin->name} berpindah peran uji dari '{$previousPersona}' ke '{$key}'";

        // Audit wajib berhasil sebelum identitas Auth atau penanda sesi diubah.
        try {
            ActivityLog::record($action, $description, $origin->id, [
                'origin_admin_id' => $origin->id,
                'origin_admin_name' => $origin->name,
                'persona_key' => $key,
                'persona_user_id' => $persona->id,
                'persona_role' => $persona->role,
                'persona_name' => $persona->name,
                'previous_persona' => $previousPersona,
            ]);
        } catch (\Throwable $e) {
            $this->logAuditFailure($action, $origin->id, $key, $persona->role, $e);
            abort(500, 'Perpindahan peran uji dibatalkan karena pencatatan audit gagal.');
        }

        $session->put(self::SESSION_ORIGIN, $origin->id);
        Auth::login($persona);
        $session->regenerate();
        $session->put(self::SESSION_PERSONA, $key);

        return $persona;
    }

    /** Kembali ke dashboard Administrator asal; mengembalikan null jika sesi asal tidak lagi sah. */
    public function returnToOrigin(Request $request): ?User
    {
        abort_unless($this->enabled(), 404, 'Fitur Uji sebagai tidak aktif.');

        $session = $request->session();
        $originId = $session->get(self::SESSION_ORIGIN);
        $personaKey = $session->get(self::SESSION_PERSONA);
        $current = Auth::user();

        if (! $originId || $current === null || $current->tester_kind !== 'persona') {
            $session->forget([self::SESSION_ORIGIN, self::SESSION_PERSONA]);
            abort(403, 'Akses ditolak: tidak ada sesi Uji sebagai yang aktif.');
        }

        $origin = User::find($originId);
        if (! $this->isEligibleOriginAdmin($origin) || ! $this->personaSessionValid($request, $current)) {
            $this->endTesterSession($request, 'invalid_origin_or_persona');

            return null;
        }

        Auth::login($origin);
        $session->forget([self::SESSION_ORIGIN, self::SESSION_PERSONA]);
        $session->regenerate();

        $this->recordAuditBestEffort(
            'tester_role_return',
            "Administrator {$origin->name} kembali dari sesi Uji sebagai '{$personaKey}'",
            $origin->id,
            [
                'origin_admin_id' => $origin->id,
                'origin_admin_name' => $origin->name,
                'persona_key' => $personaKey,
                'persona_user_id' => $current?->id,
                'persona_role' => $current?->role,
                'persona_name' => $current?->name,
            ],
            $personaKey,
            $current?->role
        );

        return $origin;
    }

    /**
     * Apakah sesi yang memakai identitas persona masih sah pada request ini?
     *
     * Diperiksa pada SETIAP request oleh ValidateTesterSession:
     * fitur harus aktif, Administrator asal masih berhak + aktif + reguler,
     * serta akun persona aktif dan perannya tetap sesuai definisi.
     */
    public function personaSessionValid(Request $request, ?User $user): bool
    {
        if (! $request->hasSession() || ! $this->enabled()) {
            return false;
        }

        $session = $request->session();
        $key = $session->get(self::SESSION_PERSONA);
        $originId = $session->get(self::SESSION_ORIGIN);

        if ($user === null || $user->tester_kind !== 'persona' || ! (bool) $user->is_active) {
            return false;
        }
        if (! $key || ! isset($this->personas()[$key])) {
            return false;
        }
        if (strtolower((string) $user->email) !== strtolower($this->personaEmail($key)) || $user->role !== $this->personas()[$key]['role']) {
            return false;
        }
        if (! $originId) {
            return false;
        }

        return $this->isEligibleOriginAdmin(User::find($originId));
    }

    /** Akhiri sesi uji dengan aman, catat audit akhir sesi, dan bersihkan penanda sesi. */
    public function endTesterSession(Request $request, string $reason = 'session_invalidated'): void
    {
        $session = $request->hasSession() ? $request->session() : null;
        $originId = $session?->get(self::SESSION_ORIGIN);
        $personaKey = $session?->get(self::SESSION_PERSONA);
        $current = Auth::user();
        $origin = $originId ? User::find($originId) : null;

        $auditUserId = $origin?->id ?? ($current && User::whereKey($current->id)->exists() ? $current->id : null);
        try {
            $this->recordAuditBestEffort(
                'tester_role_end',
                "Sesi Uji sebagai berakhir ({$reason})",
                $auditUserId,
                [
                    'origin_admin_id' => $originId,
                    'origin_admin_name' => $origin?->name,
                    'persona_key' => $personaKey,
                    'persona_user_id' => $current?->id,
                    'persona_role' => $current?->role,
                    'persona_name' => $current?->name,
                    'reason' => $reason,
                ],
                $personaKey,
                $current?->role,
                $reason,
                $originId
            );
        } finally {
            Auth::logout();
            if ($session) {
                $session->forget([self::SESSION_ORIGIN, self::SESSION_PERSONA]);
                $session->invalidate();
                $session->regenerateToken();
            }
        }
    }

    /** Data panel "Uji sebagai" pada dashboard Administrator reguler (saat belum impersonasi). */
    public function adminPanel(Request $request): ?array
    {
        if (! $this->enabled() || ! $request->hasSession()) {
            return null;
        }
        if ($request->session()->has(self::SESSION_PERSONA)) {
            return null;
        }
        if (! $this->isEligibleOriginAdmin(Auth::user())) {
            return null;
        }

        return [
            'personas' => $this->personas(),
        ];
    }

    /** Data dropdown pemilih peran di header panel admin (hanya untuk Administrator berwenang). */
    public function headerMenu(Request $request): ?array
    {
        if (! $this->enabled() || ! $request->hasSession()) {
            return null;
        }

        $widget = $this->widget($request);
        if ($widget !== null) {
            return [
                'is_impersonating' => true,
                'active_label' => $widget['current_persona']['label'],
                'current' => $widget['current'],
                'personas' => $widget['personas'],
            ];
        }

        if (! $this->isEligibleOriginAdmin(Auth::user())) {
            return null;
        }

        return [
            'is_impersonating' => false,
            'active_label' => 'Administrator',
            'current' => null,
            'personas' => $this->personas(),
        ];
    }

    /** Data bar impersonasi selama sesi "Uji sebagai" aktif di semua layout persona. */
    public function widget(Request $request): ?array
    {
        if (! $this->enabled() || ! $request->hasSession()) {
            return null;
        }

        $key = $request->session()->get(self::SESSION_PERSONA);
        $current = Auth::user();
        if (! $key || ! $this->personaSessionValid($request, $current)) {
            return null;
        }

        $origin = User::find($request->session()->get(self::SESSION_ORIGIN));

        return [
            'current' => $key,
            'current_persona' => $this->personas()[$key],
            'effective_user' => $current,
            'origin' => $origin,
            'personas' => $this->personas(),
        ];
    }

    /**
     * Ambil akun persona; buat baru bila belum ada.
     *
     * Persona yang SUDAH ada tidak pernah diubah di sini: status dan perannya dipertahankan apa adanya.
     * Bila nonaktif atau perannya berbeda dari definisi, ditolak (TesterPersonaInvalid) tanpa menulis apa pun.
     */
    public function ensurePersona(string $key): User
    {
        $def = $this->personas()[$key];
        $email = $this->personaEmail($key);
        $user = $this->findByEmail($email);

        if ($user !== null && $user->tester_kind !== 'persona') {
            throw new TesterIdentityConflict("Email peran uji '{$email}' sudah dimiliki akun non-persona.");
        }

        if ($user !== null) {
            if ($problem = $this->personaDefinitionProblem($user, $def)) {
                throw new TesterPersonaInvalid("Akun peran uji '{$email}' {$problem}.");
            }

            return $user;
        }

        $attributes = [
            'name' => $def['name'],
            'role' => $def['role'],
            'is_active' => true,
            'tester_kind' => 'persona',
        ];
        if ($def['role'] === 'narasumber') {
            $attributes['trainer_status'] = 'approved';
        }

        $user = new User;
        $user->forceFill($attributes + [
            'email' => $email,
            'password' => Str::random(64),
            'opd_name' => 'Dinas Uji Coba (Sintetis)',
            'headline' => 'Akun peran sintetis untuk pengujian',
        ])->save();

        return $user;
    }

    /** Alasan persona tidak sesuai definisi (null = sesuai). */
    private function personaDefinitionProblem(User $persona, array $def): ?string
    {
        if (! (bool) $persona->is_active) {
            return 'nonaktif';
        }
        if ($persona->role !== $def['role']) {
            return "memiliki peran '{$persona->role}', seharusnya '{$def['role']}'";
        }

        return null;
    }

    public function personaEmail(string $key): string
    {
        return 'persona-'.str_replace('_', '-', $key).'@'.config('tester.persona_domain', 'tester.invalid');
    }

    /** Cari akun menurut email tanpa membedakan huruf besar/kecil. */
    public function findByEmail(string $email): ?User
    {
        return User::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();
    }

    public function schemaReady(): bool
    {
        return Schema::hasColumn('users', 'tester_kind');
    }

    private function recordAuditBestEffort(
        string $action,
        string $description,
        ?int $userId,
        array $properties,
        ?string $personaKey = null,
        ?string $personaRole = null,
        ?string $reason = null,
        mixed $originId = null
    ): void {
        try {
            ActivityLog::record($action, $description, $userId, $properties);
        } catch (\Throwable $e) {
            $this->logAuditFailure($action, $originId ?? $userId, $personaKey, $personaRole, $e, $reason);
        }
    }

    private function logAuditFailure(
        string $action,
        mixed $originAdminId,
        ?string $personaKey,
        ?string $personaRole,
        \Throwable $e,
        ?string $reason = null
    ): void {
        try {
            // Pesan exception mentah tidak dicatat: bisa memuat SQL, nilai binding, atau rahasia.
            Log::error('[UAT] Gagal mencatat audit impersonasi', array_filter([
                'action' => $action,
                'origin_admin_id' => $originAdminId,
                'persona_key' => $personaKey,
                'persona_role' => $personaRole,
                'reason' => $reason,
                'exception' => $e::class,
                'error_code' => $this->safeErrorCode($e),
            ], fn ($v) => $v !== null));
        } catch (\Throwable) {
        }
    }

    /** Kode kesalahan pendek yang aman dicatat (mis. SQLSTATE), tanpa isi pesan. */
    private function safeErrorCode(\Throwable $e): ?string
    {
        $code = $e->getCode();
        if (is_int($code)) {
            return $code !== 0 ? (string) $code : null;
        }

        return is_string($code) && preg_match('/^[0-9A-Z]{5}$/', $code) ? $code : null;
    }
}
