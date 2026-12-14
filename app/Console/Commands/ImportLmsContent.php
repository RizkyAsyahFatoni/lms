<?php

namespace App\Console\Commands;

use App\Services\ContentMigration\ContentSpec;
use App\Support\DatabaseLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Impor bundle konten (lms:content-export) ke database Laravel tujuan.
 *
 * Prinsip keamanan:
 *  - hanya INSERT; baris tujuan yang sudah ada tidak pernah ditimpa/dihapus
 *    (satu-satunya pengecualian: app_settings bila --replace-app-settings diberikan)
 *  - konflik dilaporkan SEBELUM menulis apa pun; default: batal total
 *  - idempoten: impor kedua dengan bundle yang sama tidak mengubah apa pun
 *  - pemilik konten dibuat sebagai profil NONAKTIF dengan email sintetis unik dan
 *    password acak ter-hash yang tidak pernah dicetak
 */
class ImportLmsContent extends Command
{
    protected $signature = 'lms:content-import
        {bundle : Direktori bundle hasil lms:content-export}
        {--dry-run : Analisis saja; tidak menulis ke database maupun berkas}
        {--simulate : Bersama --dry-run: jalankan penulisan nyata di dalam transaksi yang di-rollback (menangkap error skema/strict MySQL; nomor auto-increment tetap terpakai)}
        {--on-conflict=abort : Tindakan bila ada konflik: abort (batal total) atau skip (lewati baris bentrok dan turunannya)}
        {--replace-app-settings : Izinkan baris app_settings tujuan diganti (opt-in)}
        {--assets-root= : Root aplikasi tujuan untuk salinan aset (default base_path())}
        {--allow-remote-db : Izinkan database tujuan non-lokal (default: hanya localhost/127.0.0.1/sqlite)}
        {--report= : Simpan laporan JSON ke path ini}';

    protected $description = 'Impor bundle konten LMS (idempoten, mendukung --dry-run) ke database tujuan';

    private array $data = [];

    private array $manifest = [];

    private string $bundle = '';

    /** @var array<string, array<int|string, array{state:string,id:?int}>> */
    private array $map = [];

    private array $stats = [];

    private array $conflicts = [];

    private array $warnings = [];

    private array $assetPlan = [];

    public function handle(): int
    {
        $this->bundle = rtrim(str_replace('\\', '/', $this->argument('bundle')), '/');
        $dry = (bool) $this->option('dry-run');
        $onConflict = $this->option('on-conflict');
        $assetsRoot = rtrim(str_replace('\\', '/', $this->option('assets-root') ?: base_path()), '/');

        if (! in_array($onConflict, ['abort', 'skip'], true)) {
            $this->error('--on-conflict harus abort atau skip.');

            return self::FAILURE;
        }
        if (! $this->guardTarget()) {
            return self::FAILURE;
        }

        try {
            $this->loadBundle();
            $this->assertDestinationSchema();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($dry ? '== DRY-RUN: tidak ada yang ditulis ==' : '== IMPOR ==');

        // Tahap 1: analisis read-only (selalu dijalankan, juga sebelum menulis)
        try {
            $this->runPass(false);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->planAssets($assetsRoot);
        $this->printReport('Rencana');

        $totalConflicts = count($this->conflicts) + count(array_filter($this->assetPlan, fn ($a) => $a['status'] === 'conflict'));
        $this->writeReport($dry ? 'dry-run' : 'plan', $totalConflicts);

        if ($totalConflicts > 0 && $onConflict === 'abort') {
            $this->error("Ditemukan {$totalConflicts} konflik. Impor DIBATALKAN, tidak ada data yang ditulis.");

            return 2;
        }
        if ($dry && $this->option('simulate')) {
            return $this->simulate();
        }
        if ($dry) {
            $this->info('Dry-run selesai. Tidak ada perubahan pada database maupun berkas.');

            return self::SUCCESS;
        }

        // Tahap 2: tulis (aset dulu - idempoten - lalu database dalam satu transaksi)
        try {
            $this->copyAssets($assetsRoot);
            $this->runPass(true);
        } catch (\Throwable $e) {
            $this->error('Impor gagal dan transaksi database di-rollback: '.Str::before($e->getMessage(), ' (Connection:'));

            return self::FAILURE;
        }

        $this->printReport('Hasil');
        $issues = $this->verify($assetsRoot);
        if ($issues) {
            $this->error('Verifikasi pasca-impor menemukan masalah:');
            foreach ($issues as $i) {
                $this->line(" - {$i}");
            }
            $this->writeReport('import', $totalConflicts, $issues);

            return self::FAILURE;
        }
        $this->info('Verifikasi pasca-impor: relasi utuh, aset sesuai checksum, profil pemilik nonaktif.');
        $this->writeReport('import', $totalConflicts, []);

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------
    // Pengaman & pemuatan
    // ------------------------------------------------------------------

    private function guardTarget(): bool
    {
        $cfg = DB::connection()->getConfig();
        $driver = $cfg['driver'] ?? '?';
        $host = $cfg['host'] ?? null;
        $isLocal = $driver === 'sqlite' || ContentSpec::isLocalHost($host);
        $label = $driver === 'sqlite'
            ? 'sqlite:'.basename((string) ($cfg['database'] ?? ''))
            : "{$driver}://{$host}:".($cfg['port'] ?? '').'/'.($cfg['database'] ?? '');
        $this->line("Target database: {$label}");

        if (! $isLocal && ! $this->option('allow-remote-db')) {
            $this->error('Database tujuan bukan lokal. Impor ditolak (gunakan --allow-remote-db hanya bila sudah disetujui).');

            return false;
        }

        return true;
    }

    private function loadBundle(): void
    {
        foreach (['data.json', 'manifest.json'] as $f) {
            if (! is_file("{$this->bundle}/{$f}")) {
                throw new RuntimeException("Bundle tidak lengkap: {$f} tidak ditemukan di {$this->bundle}");
            }
        }
        $raw = file_get_contents("{$this->bundle}/data.json");
        $this->manifest = json_decode(file_get_contents("{$this->bundle}/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
        if (hash('sha256', $raw) !== ($this->manifest['data_sha256'] ?? null)) {
            throw new RuntimeException('Checksum data.json tidak cocok dengan manifest (bundle rusak/diubah).');
        }
        $this->data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        foreach ($this->manifest['assets'] ?? [] as $a) {
            $f = "{$this->bundle}/assets/{$a['path']}";
            if (! is_file($f) || hash_file('sha256', $f) !== $a['sha256']) {
                throw new RuntimeException("Aset bundle hilang/rusak (checksum): {$a['path']}");
            }
        }
    }

    private function assertDestinationSchema(): void
    {
        foreach (array_merge(['users'], array_keys(ContentSpec::tables())) as $t) {
            if (! Schema::hasTable($t)) {
                throw new RuntimeException("Tabel tujuan belum ada: {$t} (jalankan migrasi lebih dulu).");
            }
        }
    }

    // ------------------------------------------------------------------
    // Satu lintasan: analisis (write=false) atau penulisan (write=true)
    // ------------------------------------------------------------------

    private function runPass(bool $write): void
    {
        $this->map = [];
        $this->stats = [];
        $this->conflicts = [];
        $this->warnings = [];

        $run = function () use ($write) {
            $this->processAuthors($write);
            foreach (ContentSpec::tables() as $table => $spec) {
                $this->processTable($table, $spec, $write);
            }
            // Konflik baru yang muncul saat penulisan (mis. baris tunggal dibuat proses lain setelah
            // tahap analisis) tetap tunduk pada --on-conflict=abort: batalkan seluruh transaksi.
            if ($write && $this->conflicts !== [] && $this->option('on-conflict') === 'abort') {
                throw new RuntimeException('Konflik baru terdeteksi saat penulisan ('.count($this->conflicts).'); transaksi dibatalkan tanpa perubahan.');
            }
        };

        $write ? DB::transaction($run) : $run();

        if ($write) {
            foreach ($this->stats as $t => &$s) {
                $s['dest_after'] = DB::table($t)->count();
            }
        }
    }

    private function authorEmail(int|string $srcId): string
    {
        return 'content-author-'.substr(hash('sha256', 'lms-content-author|'.$srcId), 0, 16)
            .'@'.ContentSpec::AUTHOR_EMAIL_DOMAIN;
    }

    private function processAuthors(bool $write): void
    {
        $s = ['source' => 0, 'create' => 0, 'unchanged' => 0, 'conflict' => 0, 'skipped' => 0, 'replace' => 0,
            'dest_before' => DB::table('users')->count(), 'dest_after' => null];
        $userCols = Schema::getColumnListing('users');

        foreach ($this->data['authors'] as $a) {
            $s['source']++;
            $email = $this->authorEmail($a['_id']);
            $existing = DB::table('users')->where('email', $email)->first();

            $same = DB::table('users')
                ->where('name', $a['name'])
                ->where('email', '<>', $email)
                ->where('email', 'not like', 'content-author-%@'.ContentSpec::AUTHOR_EMAIL_DOMAIN)
                ->count();
            if ($same > 0) {
                $this->warnings[] = "Pemilik konten #{$a['_id']}: {$same} akun tujuan lain memiliki nama tampilan yang sama (tidak diubah; profil sintetis tetap dibuat terpisah).";
            }

            if ($existing === null) {
                $s['create']++;
                if ($write) {
                    $row = array_intersect_key([
                        'name' => $a['name'],
                        'email' => $email,
                        'email_verified_at' => null,
                        // Password acak ter-hash; tidak pernah dicetak atau disimpan di tempat lain.
                        'password' => Hash::make(Str::random(64)),
                        'role' => $a['role'],
                        'is_active' => false,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ], array_flip($userCols));
                    $id = DB::table('users')->insertGetId($row);
                    $this->map['authors'][$a['_id']] = ['state' => 'real', 'id' => $id];
                } else {
                    $this->map['authors'][$a['_id']] = ['state' => 'new', 'id' => null];
                }

                continue;
            }

            if ($existing->name === $a['name'] && (int) $existing->is_active === 0 && $existing->role === $a['role']) {
                $s['unchanged']++;
                $this->map['authors'][$a['_id']] = ['state' => 'real', 'id' => (int) $existing->id];

                continue;
            }

            $s['conflict']++;
            $this->conflicts[] = ['table' => 'users (profil sintetis)', 'key' => "pemilik #{$a['_id']}", 'columns' => 'name/role/is_active berbeda'];
            $this->map['authors'][$a['_id']] = $this->onConflictMap((int) $existing->id);
        }

        $this->stats['users'] = $s;
    }

    /** Penulisan nyata di dalam transaksi yang selalu di-rollback; berkas tidak disalin. */
    private function simulate(): int
    {
        $this->info('Simulasi: penulisan nyata dalam transaksi yang akan di-rollback...');
        DB::beginTransaction();
        try {
            $this->runPass(true);
            $this->printReport('Simulasi (akan di-rollback)');
            $issues = $this->verify(null);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Simulasi gagal: '.Str::before($e->getMessage(), ' (Connection:'));

            return self::FAILURE;
        }
        DB::rollBack();

        if ($issues) {
            foreach ($issues as $i) {
                $this->error(" - {$i}");
            }

            return self::FAILURE;
        }
        $this->info('Simulasi berhasil dan di-rollback. Tidak ada data yang tersimpan; berkas tidak disalin.');

        return self::SUCCESS;
    }

    private function onConflictMap(?int $existingId): array
    {
        return $this->option('on-conflict') === 'skip'
            ? ['state' => 'skipped', 'id' => null]
            : ['state' => 'real', 'id' => $existingId];
    }

    private function resolveFk(string $parent, mixed $srcId): array
    {
        if ($srcId === null || $srcId === '') {
            return ['state' => 'null', 'id' => null];
        }
        $m = $this->map[$parent][$srcId] ?? null;
        if ($m === null) {
            throw new RuntimeException("Relasi putus pada bundle: {$parent} #{$srcId} tidak ada.");
        }

        return $m;
    }

    private function processTable(string $table, array $spec, bool $write): void
    {
        $destCols = Schema::getColumnListing($table);
        $cols = array_values(array_intersect($spec['columns'], $destCols));
        $optional = $spec['optional'] ?? [];
        $missingCols = array_diff($spec['columns'], $destCols);
        foreach ($missingCols as $m) {
            if (! in_array($m, $optional, true)) {
                $this->warnings[] = "Kolom tujuan {$table}.{$m} tidak ada (dilewati).";
            }
        }
        $volatile = $spec['volatile'] ?? [];
        $singleton = $spec['singleton'] ?? false;
        $meta = [];
        foreach (Schema::getColumns($table) as $m) {
            $meta[$m['name']] = $m;
        }
        $notes = [];
        $hasTs = [in_array('created_at', $destCols, true), in_array('updated_at', $destCols, true)];

        // Baris tunggal (app_settings): pakai kunci yang sama dengan AppSetting::getSettings() dan
        // tahan sampai transaksi terluar importer commit/rollback, lalu baca ulang setelah kunci diperoleh.
        if ($singleton && $write) {
            DatabaseLock::holdUntilOuterTransactionEnds(DB::connection(), DatabaseLock::singletonScope($table), 30);
        }

        $s = ['source' => 0, 'create' => 0, 'unchanged' => 0, 'conflict' => 0, 'skipped' => 0, 'replace' => 0,
            'dest_before' => DB::table($table)->count(), 'dest_after' => null];

        foreach ($this->data['tables'][$table] ?? [] as $row) {
            $s['source']++;
            $srcId = $row['_id'];
            $desired = [];
            $pending = false;
            $skip = false;
            $incompatible = [];

            // Rentang jam ('08:30 - 15:30 WITA') dipecah menjadi jam mulai + jam selesai.
            // Nilai ambigu dilaporkan sebagai konflik; tidak pernah dipotong diam-diam.
            if (isset($spec['time_range'])) {
                $tr = $spec['time_range'];
                $p = ContentSpec::parseTimeRange($row[$tr['start']] ?? null, $row[$tr['end']] ?? null);
                foreach ($p['errors'] as $er) {
                    $incompatible[] = "{$tr['start']}: {$er}";
                }
                foreach ($p['notes'] as $n) {
                    $notes[$n] = ($notes[$n] ?? 0) + 1;
                }
                if ($p['errors'] === []) {
                    $row[$tr['start']] = $p['start'];
                    $row[$tr['end']] = $p['end'];
                } else {
                    // Sudah dilaporkan sebagai konflik; cegah pesan ganda dari pemeriksaan panjang kolom.
                    $row[$tr['start']] = null;
                    $row[$tr['end']] = null;
                }
            }

            // Kolom tujuan belum ada tetapi bundle membawa nilainya: jangan hilangkan diam-diam.
            foreach ($missingCols as $mc) {
                if (($row[$mc] ?? null) !== null && $row[$mc] !== '') {
                    throw new RuntimeException("Kolom tujuan {$table}.{$mc} belum ada, padahal bundle memiliki nilainya. Jalankan migrasi terbaru di tujuan lebih dulu.");
                }
            }

            foreach ($cols as $c) {
                $v = $row[$c] ?? null;
                if (isset($spec['fk'][$c])) {
                    $r = $this->resolveFk($spec['fk'][$c], $v);
                    if ($r['state'] === 'skipped') {
                        $skip = true;
                    } elseif ($r['state'] === 'new') {
                        $pending = true;
                    }
                    $v = $r['id'];
                }
                if (array_key_exists($c, $spec['force'] ?? [])) {
                    $v = $spec['force'][$c];
                }
                if (is_string($v) && isset($meta[$c])) {
                    $type = strtolower($meta[$c]['type']);
                    if ($type === 'date' && preg_match('/^(\d{4}-\d{2}-\d{2})[ T]\d{2}:\d{2}:\d{2}/', $v, $dm)) {
                        $v = $dm[1];
                    }
                    if (preg_match('/^(?:var)?char\((\d+)\)/', $type, $lm) && mb_strlen($v) > (int) $lm[1]) {
                        $incompatible[] = "{$c} tidak muat di kolom tujuan (".mb_strlen($v)." > {$lm[1]} karakter)";
                    }
                }
                $desired[$c] = $v;
            }

            if ($skip) {
                $s['skipped']++;
                $this->map[$table][$srcId] = ['state' => 'skipped', 'id' => null];

                continue;
            }

            if ($incompatible) {
                $s['conflict']++;
                $this->conflicts[] = ['table' => $table, 'key' => $this->keyLabel($spec, $row), 'columns' => '', 'detail' => implode('; ', $incompatible)];
                $this->map[$table][$srcId] = $this->option('on-conflict') === 'skip'
                    ? ['state' => 'skipped', 'id' => null]
                    : ['state' => 'new', 'id' => null];

                continue;
            }

            $existing = null;
            if (! $pending) {
                $q = DB::table($table);
                if ($singleton) {
                    $q->orderBy('id');
                    // Current read (FOR UPDATE) saat penulisan agar snapshot REPEATABLE READ tetap
                    // membaca baris terbaru yang baru di-commit koneksi lain setelah kunci diperoleh.
                    if ($write) {
                        $q->lockForUpdate();
                    }
                } else {
                    foreach ($spec['natural'] as $nc) {
                        $desired[$nc] === null ? $q->whereNull($nc) : $q->where($nc, $desired[$nc]);
                    }
                }
                $existing = $q->first();
            }

            if ($existing === null) {
                $s['create']++;
                if ($write) {
                    $ins = $desired;
                    foreach ($volatile as $c => $v) {
                        if (in_array($c, $destCols, true)) {
                            $ins[$c] = $v;
                        }
                    }
                    if ($hasTs[0]) {
                        $ins['created_at'] = $row['created_at'] ?? now();
                    }
                    if ($hasTs[1]) {
                        $ins['updated_at'] = $row['updated_at'] ?? now();
                    }
                    $id = DB::table($table)->insertGetId($ins);
                    $this->map[$table][$srcId] = ['state' => 'real', 'id' => (int) $id];
                } else {
                    $this->map[$table][$srcId] = ['state' => 'new', 'id' => null];
                }

                continue;
            }

            $diff = [];
            foreach ($cols as $c) {
                if (array_key_exists($c, $volatile)) {
                    continue;
                }
                if (ContentSpec::norm($existing->{$c} ?? null) !== ContentSpec::norm($desired[$c])) {
                    $diff[] = $c;
                }
            }

            if ($diff === []) {
                $s['unchanged']++;
                $this->map[$table][$srcId] = ['state' => 'real', 'id' => (int) $existing->id];

                continue;
            }

            if ($singleton && $this->option('replace-app-settings')) {
                $s['replace']++;
                if ($write) {
                    $upd = array_intersect_key($desired, array_flip($diff));
                    if ($hasTs[1]) {
                        $upd['updated_at'] = now();
                    }
                    DB::table($table)->where('id', $existing->id)->update($upd);
                }
                $this->map[$table][$srcId] = ['state' => 'real', 'id' => (int) $existing->id];

                continue;
            }

            $s['conflict']++;
            $this->conflicts[] = [
                'table' => $table,
                'key' => $this->keyLabel($spec, $row),
                'columns' => implode(', ', $diff),
            ];
            $this->map[$table][$srcId] = $this->onConflictMap((int) $existing->id);
        }

        foreach ($notes as $code => $n) {
            $this->warnings[] = match (true) {
                $code === 'split' => "{$table}: {$n} rentang jam dipecah menjadi jam mulai dan jam selesai.",
                str_starts_with($code, 'tz:') => "{$table}: label zona waktu '".substr($code, 3)."' pada {$n} nilai jam dihapus (kolom jam tidak menyimpan zona waktu).",
                default => "{$table}: {$code} ({$n})",
            };
        }

        $this->stats[$table] = $s;
    }

    private function keyLabel(array $spec, array $row): string
    {
        if ($spec['singleton'] ?? false) {
            return 'baris tunggal';
        }
        $parts = [];
        foreach ($spec['natural'] as $nc) {
            $parts[] = $nc.'='.(isset($spec['fk'][$nc]) ? '#'.($row[$nc] ?? 'null') : Str::limit((string) ($row[$nc] ?? ''), 60, '…'));
        }

        return implode(', ', $parts);
    }

    // ------------------------------------------------------------------
    // Aset
    // ------------------------------------------------------------------

    private function planAssets(string $root): void
    {
        $this->assetPlan = [];
        foreach ($this->manifest['assets'] ?? [] as $a) {
            $target = "{$root}/{$a['path']}";
            if (! is_file($target)) {
                $status = 'create';
            } else {
                $status = hash_file('sha256', $target) === $a['sha256'] ? 'unchanged' : 'conflict';
            }
            $this->assetPlan[] = ['path' => $a['path'], 'sha256' => $a['sha256'], 'status' => $status];
        }
    }

    private function copyAssets(string $root): void
    {
        foreach ($this->assetPlan as $a) {
            if ($a['status'] !== 'create') {
                continue; // unchanged: lewati; conflict (mode skip): jangan timpa berkas tujuan
            }
            $target = "{$root}/{$a['path']}";
            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0777, true);
            }
            copy("{$this->bundle}/assets/{$a['path']}", $target);
            if (hash_file('sha256', $target) !== $a['sha256']) {
                throw new RuntimeException("Checksum aset tidak cocok setelah disalin: {$a['path']}");
            }
        }
    }

    // ------------------------------------------------------------------
    // Verifikasi pasca-impor
    // ------------------------------------------------------------------

    private function verify(?string $assetsRoot): array
    {
        $issues = [];
        foreach (ContentSpec::tables() as $table => $spec) {
            foreach ($spec['fk'] as $col => $parent) {
                $parentTable = $parent === 'authors' ? 'users' : $parent;
                $orphans = DB::table("{$table} as c")
                    ->leftJoin("{$parentTable} as p", "c.{$col}", '=', 'p.id')
                    ->whereNotNull("c.{$col}")->whereNull('p.id')->count();
                if ($orphans > 0) {
                    $issues[] = "Relasi putus: {$table}.{$col} -> {$parentTable} ({$orphans} baris)";
                }
            }
        }
        foreach ($this->data['authors'] as $a) {
            $u = DB::table('users')->where('email', $this->authorEmail($a['_id']))->first();
            if (! $u || (int) $u->is_active !== 0) {
                $issues[] = "Profil pemilik #{$a['_id']} tidak ada atau tidak nonaktif";
            }
        }
        // Aset yang bentrok (mode skip) sengaja tidak ditimpa, jadi tidak diperiksa checksum-nya.
        $skipped = array_column(array_filter($this->assetPlan, fn ($p) => $p['status'] === 'conflict'), 'path');
        foreach ($assetsRoot === null ? [] : ($this->manifest['assets'] ?? []) as $a) {
            if (in_array($a['path'], $skipped, true)) {
                continue;
            }
            $t = "{$assetsRoot}/{$a['path']}";
            if (! is_file($t) || hash_file('sha256', $t) !== $a['sha256']) {
                $issues[] = "Aset tujuan hilang/berbeda checksum: {$a['path']}";
            }
        }

        return $issues;
    }

    // ------------------------------------------------------------------
    // Pelaporan
    // ------------------------------------------------------------------

    private function printReport(string $title): void
    {
        $rows = [];
        foreach ($this->stats as $t => $s) {
            $rows[] = [$t, $s['source'], $s['create'], $s['unchanged'], $s['conflict'], $s['skipped'], $s['replace'], $s['dest_before'], $s['dest_after'] ?? '-'];
        }
        $this->line("--- {$title}: jumlah baris per tabel ---");
        $this->table(['Tabel', 'Bundle', 'Dibuat', 'Tak berubah', 'Konflik', 'Dilewati', 'Diganti', 'Tujuan sebelum', 'Tujuan sesudah'], $rows);

        $assetCounts = array_count_values(array_column($this->assetPlan, 'status'));
        $this->line(sprintf(
            'Aset: %d berkas | akan/telah disalin: %d | sudah ada & checksum sama: %d | konflik checksum: %d',
            count($this->assetPlan), $assetCounts['create'] ?? 0, $assetCounts['unchanged'] ?? 0, $assetCounts['conflict'] ?? 0
        ));
        $this->line(sprintf(
            'Lampiran artikel (metadata tanpa berkas): %d | referensi lokal hilang di sumber: %d',
            $this->manifest['attachments_metadata_only'] ?? 0,
            array_sum(array_column($this->manifest['missing_local_references'] ?? [], 'rows'))
        ));

        foreach (array_unique($this->warnings) as $w) {
            $this->warn("Peringatan: {$w}");
        }
        foreach ($this->conflicts as $c) {
            $this->error("KONFLIK [{$c['table']}] {$c['key']} -> ".(isset($c['detail']) ? "nilai bermasalah: {$c['detail']}" : "kolom berbeda: {$c['columns']}"));
        }
        foreach ($this->assetPlan as $a) {
            if ($a['status'] === 'conflict') {
                $this->error("KONFLIK ASET {$a['path']} -> berkas tujuan sudah ada dengan checksum berbeda");
            }
        }
    }

    private function writeReport(string $mode, int $conflicts, array $issues = []): void
    {
        if (! ($path = $this->option('report'))) {
            return;
        }
        file_put_contents($path, json_encode([
            'mode' => $mode,
            'generated' => now()->toIso8601String(),
            'tables' => $this->stats,
            'conflicts' => $this->conflicts,
            'warnings' => array_values(array_unique($this->warnings)),
            'assets' => $this->assetPlan,
            'issues' => $issues,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }
}
