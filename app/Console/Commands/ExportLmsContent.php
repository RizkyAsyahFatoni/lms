<?php

namespace App\Console\Commands;

use App\Services\ContentMigration\ContentSpec;
use Illuminate\Console\Command;
use PDO;

/**
 * Ekspor konten publik (kategori, pelatihan, materi, kuis, tugas, slider, webinar,
 * artikel, pengaturan tampilan, popup) dari SQLite lokal menjadi bundle JSON + aset.
 *
 * Sumber hanya dibaca (PRAGMA query_only). Tidak ada kredensial, hash password,
 * NIK/NIP, token, data peserta, transaksi belajar, atau konfigurasi integrasi yang diekspor.
 */
class ExportLmsContent extends Command
{
    protected $signature = 'lms:content-export
        {--source= : Path SQLite sumber (default database/database.sqlite)}
        {--source-root= : Root aplikasi sumber untuk mencari aset (default base_path())}
        {--output= : Direktori bundle keluaran (default storage/app/content-bundle)}
        {--force : Timpa bundle keluaran yang sudah ada}
        {--no-strict : Jangan gagal bila jumlah baris berbeda dari inventaris}';

    protected $description = 'Ekspor konten LMS dari SQLite lokal ke bundle (JSON + aset + manifest checksum)';

    /** @var array<string,int> */
    private array $normalized = [];

    public function handle(): int
    {
        $source = $this->option('source') ?: database_path('database.sqlite');
        $root = rtrim(str_replace('\\', '/', $this->option('source-root') ?: base_path()), '/');
        $out = rtrim(str_replace('\\', '/', $this->option('output') ?: storage_path('app/content-bundle')), '/');

        if (! is_file($source)) {
            $this->error("Database sumber tidak ditemukan: {$source}");

            return self::FAILURE;
        }
        if (is_dir($out) && count(array_diff(scandir($out), ['.', '..'])) > 0) {
            if (! $this->option('force')) {
                $this->error("Direktori keluaran tidak kosong: {$out} (gunakan --force untuk menimpa bundle lama)");

                return self::FAILURE;
            }
            $this->removeDir($out);
        }

        $pdo = new PDO('sqlite:'.$source, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA query_only = ON');

        $spec = ContentSpec::tables();
        $tables = [];
        $warnings = [];

        // 1. Baca baris dengan daftar kolom eksplisit + ruang lingkup relasi
        $scope = [];
        foreach ($spec as $table => $def) {
            $srcCols = array_column($pdo->query("PRAGMA table_info(\"{$table}\")")->fetchAll(PDO::FETCH_ASSOC), 'name');
            if ($srcCols === []) {
                $this->error("Tabel sumber tidak ada: {$table}");

                return self::FAILURE;
            }
            $cols = array_values(array_intersect($def['columns'], $srcCols));
            foreach (array_diff($def['columns'], $srcCols) as $missing) {
                if (in_array($missing, $def['optional'] ?? [], true)) {
                    continue;
                }
                $warnings[] = "Kolom {$table}.{$missing} tidak ada di sumber (dilewati)";
            }
            $select = array_merge(['id'], $cols, array_intersect(['created_at', 'updated_at'], $srcCols));
            $sql = 'SELECT '.implode(', ', array_map(fn ($c) => "\"{$c}\"", $select))." FROM \"{$table}\"";
            $where = $this->scopeClause($table, $scope);
            $rows = $pdo->query($sql.($where ? " WHERE {$where}" : '').' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

            $rows = array_map(function (array $r) use ($table, $def) {
                $r['_id'] = $r['id'];
                unset($r['id']);
                foreach (($def['force'] ?? []) as $c => $v) {
                    $r[$c] = $v;
                }
                foreach (($def['assets'] ?? []) as $c) {
                    if (isset($r[$c]) && is_string($r[$c]) && $r[$c] !== '') {
                        $r[$c] = $this->normalizeLocalhostUrl($table, $c, $r[$c]);
                    }
                }

                return $r;
            }, $rows);

            if ($table === 'categories') {
                $rows = $this->parentsFirst($rows);
            }

            $tables[$table] = $rows;
            $scope[$table] = array_column($rows, '_id');
        }

        // 2. Pemilik konten (profil penulis/pengajar) hanya berdasarkan relasi sumber
        $authors = $this->collectAuthors($pdo, $tables);

        // 3. Aset yang dirujuk
        [$assets, $missing, $external] = $this->collectAssets($spec, $tables, $root);

        // 4. Tulis bundle
        @mkdir($out.'/assets', 0777, true);
        foreach ($assets as $rel => &$a) {
            $dest = $out.'/assets/'.$rel;
            @mkdir(dirname($dest), 0777, true);
            copy($root.'/'.$rel, $dest);
            $a['sha256'] = hash_file('sha256', $dest);
            $a['size'] = filesize($dest);
        }
        unset($a);

        $data = [
            'schema_version' => 1,
            'authors' => $authors,
            'tables' => $tables,
        ];
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        file_put_contents($out.'/data.json', $json);

        $counts = array_map('count', $tables);
        $manifest = [
            'schema_version' => 1,
            'generated_at' => now()->toIso8601String(),
            'source_file' => basename($source),
            'data_sha256' => hash('sha256', $json),
            'counts' => $counts + ['authors' => count($authors)],
            'assets' => array_map(
                fn ($rel, $a) => ['path' => $rel, 'sha256' => $a['sha256'], 'size' => $a['size'], 'referenced_by' => $a['refs']],
                array_keys($assets),
                array_values($assets)
            ),
            'missing_local_references' => $missing,
            'external_references' => $external,
            'normalized_localhost_urls' => $this->normalized,
            'attachments_metadata_only' => count($tables['article_attachments'] ?? []),
            'excluded_by_design' => [
                'courses.cert_signatory_nip', 'courses.opd_request_id', 'webinars.cert_signatory_nip',
                'users.* (kecuali nama tampilan pemilik konten)', 'enrollments/lesson_progress/quiz_attempts/assignment_submissions/certificates',
                'mail/google/sso/payment/simpeg settings, api_keys',
            ],
            'warnings' => $warnings,
        ];
        file_put_contents($out.'/manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        // 5. Ringkasan + pemeriksaan inventaris
        $rowsOut = [];
        $mismatch = false;
        foreach (ContentSpec::INVENTORY as $t => $expected) {
            $actual = $counts[$t] ?? 0;
            $ok = $actual === $expected;
            $mismatch = $mismatch || ! $ok;
            $rowsOut[] = [$t, $expected, $actual, $ok ? 'OK' : 'BEDA'];
        }
        $rowsOut[] = ['authors (profil sintetis)', 6, count($authors), count($authors) === 6 ? 'OK' : 'BEDA'];
        $mismatch = $mismatch || count($authors) !== 6;
        $this->table(['Tabel', 'Inventaris', 'Diekspor', 'Status'], $rowsOut);
        $this->line('Aset lokal dalam bundle : '.count($assets));
        $this->line('Referensi lokal hilang  : '.array_sum(array_column($missing, 'rows')));
        $this->line('URL localhost dinormalisasi: '.json_encode($this->normalized));
        $this->line("Bundle ditulis ke: {$out}");

        if ($mismatch && ! $this->option('no-strict')) {
            $this->error('Jumlah baris berbeda dari inventaris (gunakan --no-strict untuk mengabaikan).');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function scopeClause(string $table, array $scope): ?string
    {
        $in = fn (string $col, string $parent) => "\"{$col}\" IN (".implode(',', array_map('intval', $scope[$parent] ?? [0])).')';

        return match ($table) {
            'lessons' => $in('course_id', 'courses'),
            'quizzes' => $in('lesson_id', 'lessons'),
            'quiz_questions' => $in('quiz_id', 'quizzes'),
            'assignments' => $in('lesson_id', 'lessons'),
            'article_attachments' => $in('article_id', 'articles'),
            'app_settings' => 'id = (SELECT MIN(id) FROM "app_settings")',
            default => null,
        };
    }

    /** Induk lebih dulu agar parent_id selalu tersedia saat impor. */
    private function parentsFirst(array $rows): array
    {
        $byId = [];
        foreach ($rows as $r) {
            $byId[$r['_id']] = $r;
        }
        $ordered = [];
        $visit = function ($id) use (&$visit, &$ordered, $byId) {
            if (isset($ordered[$id]) || ! isset($byId[$id])) {
                return;
            }
            if (! empty($byId[$id]['parent_id'])) {
                $visit($byId[$id]['parent_id']);
            }
            $ordered[$id] = $byId[$id];
        };
        foreach (array_keys($byId) as $id) {
            $visit($id);
        }

        return array_values($ordered);
    }

    /** Hanya nama tampilan + peran tanpa hak istimewa; tanpa email/NIP/NIK/hash. */
    private function collectAuthors(PDO $pdo, array $tables): array
    {
        $refs = [];
        foreach ([['courses', 'instructor_id'], ['courses', 'created_by'], ['articles', 'user_id']] as [$t, $c]) {
            foreach ($tables[$t] as $row) {
                if (! empty($row[$c])) {
                    $refs[(int) $row[$c]][] = "{$t}.{$c}";
                }
            }
        }
        ksort($refs);

        $authors = [];
        $stmt = $pdo->prepare('SELECT name, role FROM users WHERE id = ?');
        foreach ($refs as $id => $by) {
            $stmt->execute([$id]);
            $u = $stmt->fetch(PDO::FETCH_ASSOC);
            if (! $u) {
                $this->warn("Pemilik konten id={$id} tidak ditemukan di sumber.");

                continue;
            }
            $authors[] = [
                '_id' => $id,
                'name' => $u['name'],
                // Peran tanpa hak istimewa: admin dipetakan ke instructor
                'role' => $u['role'] === 'narasumber' ? 'narasumber' : 'instructor',
                'referenced_by' => array_values(array_unique($by)),
            ];
        }

        return $authors;
    }

    /** @return array{0:array,1:array,2:array} [assets, missing, external] */
    private function collectAssets(array $spec, array $tables, string $root): array
    {
        $assets = [];
        $missing = [];
        $external = [];
        foreach ($spec as $table => $def) {
            foreach (($def['assets'] ?? []) as $col) {
                foreach ($tables[$table] as $row) {
                    $ref = $row[$col] ?? null;
                    if (! is_string($ref) || trim($ref) === '') {
                        continue;
                    }
                    $label = "{$table}.{$col}";
                    if (ContentSpec::isExternalUrl($ref)) {
                        $external[$label] = ($external[$label] ?? 0) + 1;

                        continue;
                    }
                    $path = ContentSpec::localPath($ref);
                    $rel = ContentSpec::resolveFile($root, $path);
                    if ($rel === null) {
                        $missing[$label.'|'.$path] = [
                            'column' => $label, 'reference' => $path, 'rows' => ($missing[$label.'|'.$path]['rows'] ?? 0) + 1,
                        ];

                        continue;
                    }
                    $assets[$rel]['refs'][$label] = ($assets[$rel]['refs'][$label] ?? 0) + 1;
                }
            }
        }
        ksort($assets);

        return [$assets, array_values($missing), $external];
    }

    /** URL absolut ke 127.0.0.1/localhost -> path relatif root ("/uploads/..."). */
    private function normalizeLocalhostUrl(string $table, string $col, string $value): string
    {
        if (! ContentSpec::isLocalhostUrl($value)) {
            return $value;
        }
        $this->normalized["{$table}.{$col}"] = ($this->normalized["{$table}.{$col}"] ?? 0) + 1;

        return '/'.ContentSpec::localPath($value);
    }

    private function removeDir(string $dir): void
    {
        foreach (array_diff(scandir($dir), ['.', '..']) as $f) {
            $p = $dir.'/'.$f;
            is_dir($p) ? $this->removeDir($p) : unlink($p);
        }
        rmdir($dir);
    }
}
