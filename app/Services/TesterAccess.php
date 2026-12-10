<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Ganti peran satu klik untuk penguji.
 *
 * Aturan keamanan (semua ditegakkan di server, bukan di HTML/JavaScript):
 *  - fitur mati secara default di luar local/testing; di staging harus dinyalakan eksplisit
 *    (TESTER_ROLE_SWITCH=true);
 *  - di luar local/testing hanya penguji yang SUDAH LOGIN dan berstatus tester_kind='tester'
 *    (aktif) yang boleh berpindah peran; pengunjung anonim ditolak (403);
 *  - izin penguji diperiksa ulang pada SETIAP perpindahan peran dan kembali, memakai
 *    id penguji asal yang tersimpan di sesi server (tidak dapat dipalsukan klien);
 *  - peran tujuan hanya akun sintetis tester_kind='persona' (tanpa password yang diketahui),
 *    terpisah dari profil pemilik konten hasil impor;
 *  - tidak ada password demo yang dikirim ke klien.
 */
class TesterAccess
{
    public const SESSION_ORIGIN = 'tester.origin_id';

    public const SESSION_ANONYMOUS = 'tester.anonymous';

    public const SESSION_PERSONA = 'tester.persona';

    public function enabled(): bool
    {
        $v = config('tester.enabled');

        return $v === null ? app()->environment('local', 'testing') : (bool) $v;
    }

    /**
     * Akses cepat anonim: MUTLAK hanya local/testing.
     *
     * Di luar local/testing selalu false, apa pun nilai TESTER_ALLOW_ANONYMOUS atau TESTER_ROLE_SWITCH.
     * Konfigurasi hanya dapat mematikannya di local/testing (false), tidak dapat menyalakannya di tempat lain.
     */
    public function anonymousAllowed(): bool
    {
        if (! app()->environment('local', 'testing') || ! $this->enabled()) {
            return false;
        }

        return config('tester.anonymous') !== false;
    }

    public function mockSsoEnabled(): bool
    {
        if (! $this->enabled()) {
            return false;
        }
        $v = config('tester.mock_sso');

        return $v === null ? app()->environment('local', 'testing') : (bool) $v;
    }

    /** @return array<string, array<string, mixed>> */
    public function personas(): array
    {
        return config('tester.personas', []);
    }

    public function isValidTester(?User $user): bool
    {
        return $user !== null && $user->tester_kind === 'tester' && (bool) $user->is_active;
    }

    /** Penguji asal: login langsung sebagai penguji, atau asal tersimpan di sesi saat memakai peran. */
    public function originTester(Request $request): ?User
    {
        $originId = $request->session()->get(self::SESSION_ORIGIN);
        $candidate = $originId ? User::find($originId) : Auth::user();

        return $this->isValidTester($candidate) ? $candidate : null;
    }

    /**
     * Siapa yang berhak berpindah peran pada request ini?
     *
     * @return array{type:string,user?:User}|null
     */
    public function authorizeSwitch(Request $request): ?array
    {
        if (! $this->enabled()) {
            return null;
        }
        if ($tester = $this->originTester($request)) {
            return ['type' => 'tester', 'user' => $tester];
        }
        if ($this->anonymousAllowed()) {
            return ['type' => 'anonymous'];
        }

        return null;
    }

    public function mockSsoAllowed(Request $request): bool
    {
        return $this->mockSsoEnabled() && $this->authorizeSwitch($request) !== null;
    }

    /** Masuk sebagai peran sintetis. Mengembalikan akun peran. */
    public function switchTo(Request $request, string $key): User
    {
        $auth = $this->authorizeSwitch($request);
        abort_if($auth === null, 403, 'Ganti peran hanya untuk penguji yang sudah login dan berizin.');
        abort_unless(isset($this->personas()[$key]), 404, 'Peran uji tidak dikenal.');

        try {
            $persona = $this->ensurePersona($key);
        } catch (TesterPersonaInvalid $e) {
            // Persona sudah ada tetapi nonaktif / perannya tidak sesuai definisi: tolak tanpa mengubah akun
            // maupun identitas sesi penguji (pemeriksaan terjadi sebelum Auth/sesi disentuh).
            abort(409, 'Akun peran uji tidak sesuai definisi (nonaktif atau perannya berbeda). Hubungi administrator.');
        } catch (TesterIdentityConflict $e) {
            // Email persona dimiliki akun non-persona: tolak tanpa mengubah akun apa pun.
            abort(409, 'Konflik identitas akun uji: email peran sudah dipakai akun lain. Hubungi administrator.');
        }
        $session = $request->session();

        if ($auth['type'] === 'tester') {
            $session->put(self::SESSION_ORIGIN, $auth['user']->id);
            $session->forget(self::SESSION_ANONYMOUS);
        } else {
            $session->put(self::SESSION_ANONYMOUS, true);
        }

        Auth::login($persona);
        $session->regenerate();
        $session->put(self::SESSION_PERSONA, $key);

        ActivityLog::record(
            'tester_role_switch',
            "Penguji berpindah ke peran uji '{$key}'",
            $auth['type'] === 'tester' ? $auth['user']->id : $persona->id,
            ['persona' => $key, 'origin' => $auth['type']]
        );

        return $persona;
    }

    /** Kembali ke identitas penguji (atau keluar bila mode anonim lokal). */
    public function returnToOrigin(Request $request): ?User
    {
        $session = $request->session();
        $originId = $session->get(self::SESSION_ORIGIN);
        $tester = $originId ? User::find($originId) : null;

        if ($this->enabled() && $this->isValidTester($tester)) {
            Auth::login($tester);
            $session->forget([self::SESSION_ORIGIN, self::SESSION_ANONYMOUS, self::SESSION_PERSONA]);
            $session->regenerate();
            ActivityLog::record('tester_role_return', 'Penguji kembali ke identitas penguji', $tester->id);

            return $tester;
        }

        Auth::logout();
        $session->invalidate();
        $session->regenerateToken();

        return null;
    }

    /**
     * Apakah sesi yang memakai identitas persona masih sah pada request ini?
     *
     * Diperiksa pada SETIAP request (lihat middleware ValidateTesterSession), bukan hanya saat berpindah:
     * fitur harus aktif, akun persona aktif dan tidak diubah di luar jalur ini, peran sesuai definisi,
     * dan asal sesi tetap sah (penguji asal masih berizin + aktif; atau anonim hanya di local/testing).
     */
    public function personaSessionValid(Request $request, ?User $user): bool
    {
        $session = $request->session();
        $key = $session->get(self::SESSION_PERSONA);

        if (! $this->enabled() || $user === null || $user->tester_kind !== 'persona' || ! (bool) $user->is_active) {
            return false;
        }
        if (! $key || ! isset($this->personas()[$key])) {
            return false;
        }
        // Identitas yang dipakai harus tepat akun persona milik peran yang tercatat di sesi.
        if (strtolower((string) $user->email) !== strtolower($this->personaEmail($key)) || $user->role !== $this->personas()[$key]['role']) {
            return false;
        }

        $originId = $session->get(self::SESSION_ORIGIN);
        if ($originId) {
            return $this->isValidTester(User::find($originId));
        }

        return (bool) $session->get(self::SESSION_ANONYMOUS) && $this->anonymousAllowed();
    }

    /** Akhiri sesi uji: keluar dan buang seluruh penanda sesi uji. */
    public function endTesterSession(Request $request): void
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /** Data widget peran; null bila widget tidak perlu tampil. */
    public function widget(Request $request): ?array
    {
        if (! $this->enabled() || ! $request->hasSession()) {
            return null;
        }
        $persona = $request->session()->get(self::SESSION_PERSONA);
        $isTester = $this->isValidTester(Auth::user());
        if (! $persona && ! $isTester) {
            return null;
        }

        return [
            'current' => $persona,
            'is_tester' => $isTester,
            'can_return' => (bool) ($request->session()->get(self::SESSION_ORIGIN) || $request->session()->get(self::SESSION_ANONYMOUS)),
            'is_anonymous' => (bool) $request->session()->get(self::SESSION_ANONYMOUS),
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

        // Jangan pernah mengubah akun non-persona menjadi persona (peran/aktif/penanda).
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
            // Password acak ter-hash; tidak diketahui siapa pun dan tidak pernah dicetak.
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

    /** Cari akun menurut email tanpa membedakan huruf besar/kecil (MySQL ci, SQLite cs). */
    public function findByEmail(string $email): ?User
    {
        return User::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();
    }

    /**
     * Periksa benturan identitas untuk SELURUH akun yang diperlukan, tanpa menulis apa pun.
     *
     * - email tiap akun peran harus belum dipakai, atau dimiliki akun persona;
     * - email penguji (bila diberikan) harus belum dipakai, atau dimiliki akun penguji,
     *   dan tidak boleh sama dengan email akun peran.
     *
     * @return string[] daftar benturan (kosong = aman)
     */
    public function identityConflicts(?string $testerEmail = null): array
    {
        $conflicts = [];
        $personaEmails = [];

        foreach (array_keys($this->personas()) as $key) {
            $email = $this->personaEmail($key);
            $personaEmails[] = strtolower($email);
            $owner = $this->findByEmail($email);
            if ($owner !== null && $owner->tester_kind !== 'persona') {
                $conflicts[] = "Email akun peran '{$email}' sudah dimiliki akun non-persona (id {$owner->id}).";
            } elseif ($owner !== null && ($problem = $this->personaDefinitionProblem($owner, $this->personas()[$key]))) {
                // Persona yang sudah ada tidak diperbaiki otomatis; operator harus memperbaikinya secara sadar.
                $conflicts[] = "Akun peran '{$email}' (id {$owner->id}) {$problem}; perbaiki manual sebelum provisioning.";
            }
        }

        if ($testerEmail !== null && $testerEmail !== '') {
            if (in_array(strtolower(trim($testerEmail)), $personaEmails, true)) {
                $conflicts[] = 'TESTER_EMAIL sama dengan email salah satu akun peran.';
            } else {
                $owner = $this->findByEmail($testerEmail);
                if ($owner !== null && $owner->tester_kind !== 'tester') {
                    $conflicts[] = "TESTER_EMAIL sudah dimiliki akun non-penguji (id {$owner->id}).";
                }
            }
        }

        return $conflicts;
    }

    /** Provisi akun penguji dari variabel lingkungan. @return array{created:bool,user:User} */
    public function provisionTester(string $email, string $password, string $name): array
    {
        $user = $this->findByEmail($email);
        if ($user && $user->tester_kind !== 'tester') {
            throw new TesterIdentityConflict('Email TESTER_EMAIL sudah dipakai akun biasa; pilih email lain agar akun biasa tidak berubah menjadi penguji.');
        }

        $created = $user === null;
        $user ??= new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'role' => 'asn_learner',
            'is_active' => true,
            'tester_kind' => 'tester',
            'opd_name' => 'Tim Penguji (Sintetis)',
            'headline' => 'Akun penguji staging',
        ])->save();

        return ['created' => $created, 'user' => $user];
    }

    public function schemaReady(): bool
    {
        return Schema::hasColumn('users', 'tester_kind');
    }
}
