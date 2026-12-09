<?php

namespace App\Services\ContentMigration;

/**
 * Spesifikasi eksplisit impor konten SQLite -> MySQL.
 *
 * Semua kolom yang boleh dipindahkan didaftar secara eksplisit per tabel.
 * Kolom yang tidak terdaftar (mis. NIP penandatangan, opd_request_id, kredensial,
 * token, data peserta) TIDAK PERNAH diekspor.
 */
final class ContentSpec
{
    /** Jumlah baris hasil inventarisasi (acuan pemeriksaan ekspor). */
    public const INVENTORY = [
        'categories' => 50,
        'courses' => 10,
        'lessons' => 40,
        'quizzes' => 12,
        'quiz_questions' => 16,
        'assignments' => 10,
        'sliders' => 4,
        'webinars' => 4,
        'articles' => 4,
        'article_attachments' => 6,
        'app_settings' => 1,
        'popups' => 1,
    ];

    /** Domain email sintetis untuk profil penulis/pengajar nonaktif. */
    public const AUTHOR_EMAIL_DOMAIN = 'content-import.invalid';

    /**
     * Urutan tabel = urutan dependensi (induk lebih dulu).
     *
     * columns   : kolom isi yang disalin (tanpa id, created_at, updated_at)
     * fk        : kolom => tabel induk ('authors' = profil penulis/pengajar sintetis)
     * natural   : kunci alami untuk deteksi duplikasi/idempotensi
     * volatile  : kolom penghitung; diisi nilai ini saat dibuat dan tidak dibandingkan
     * force     : kolom yang selalu dipaksa ke nilai ini (mis. metadata tanpa berkas)
     * assets    : kolom yang dapat merujuk berkas/URL gambar
     * singleton : baris tunggal (id = 1)
     */
    public static function tables(): array
    {
        return [
            'categories' => [
                'columns' => ['name', 'slug', 'icon', 'badge_color', 'description', 'parent_id', 'tags'],
                'fk' => ['parent_id' => 'categories'],
                'natural' => ['slug'],
            ],
            'courses' => [
                'columns' => [
                    'category_id', 'sub_category_id', 'instructor_id', 'created_by',
                    'title', 'slug', 'subtitle', 'description', 'thumbnail', 'level', 'price', 'rating',
                    'students_count', 'duration_hours', 'certificate_available', 'is_featured', 'is_published',
                    'cert_title', 'cert_institution_name', 'cert_institution_sub', 'cert_signatory_name',
                    'cert_signatory_role', 'cert_signature_image', 'cert_logo_url', 'cert_theme_color',
                    'cert_statement', 'jp', 'approval_status', 'course_type', 'sub_category',
                    'target_audience_type', 'target_audience_detail', 'cert_template_mode', 'cert_bg_image',
                    'cert_font_family', 'cert_font_size', 'cert_name_color', 'cert_name_vertical_pos',
                    'cert_show_qr', 'cert_show_number', 'cert_show_date', 'cert_show_seal', 'cert_show_jp',
                    'cert_seal_text', 'cert_elements_layout', 'cert_show_header', 'learning_objectives',
                    'target_audience_description', 'start_date', 'end_date', 'schedule_time', 'schedule_end_time',
                    'schedule_location', 'registration_deadline', 'learning_method', 'submitter_opd',
                    'show_in_calendar', 'calendar_visibility', 'calendar_opd_filter', 'calendar_color', 'tags',
                ],
                'fk' => [
                    'category_id' => 'categories',
                    'sub_category_id' => 'categories',
                    'instructor_id' => 'authors',
                    'created_by' => 'authors',
                ],
                'natural' => ['slug'],
                'volatile' => ['students_count' => 0],
                // Kolom baru (migrasi 2026_12_09_000001); tidak ada di sumber SQLite lama.
                'optional' => ['schedule_end_time'],
                // Rentang jam di schedule_time dipecah menjadi jam mulai + jam selesai.
                'time_range' => ['start' => 'schedule_time', 'end' => 'schedule_end_time'],
                'assets' => ['thumbnail', 'cert_signature_image', 'cert_logo_url', 'cert_bg_image'],
            ],
            'lessons' => [
                'columns' => [
                    'course_id', 'section_title', 'title', 'slug', 'order', 'type', 'video_url', 'content',
                    'duration_minutes', 'is_free_preview', 'pdf_url', 'external_url',
                ],
                'fk' => ['course_id' => 'courses'],
                'natural' => ['course_id', 'slug'],
                'assets' => ['video_url', 'pdf_url', 'external_url'],
            ],
            'quizzes' => [
                'columns' => [
                    'lesson_id', 'title', 'description', 'passing_score', 'duration_minutes', 'quiz_type',
                    'max_attempts', 'randomize_questions', 'show_result_immediately',
                ],
                'fk' => ['lesson_id' => 'lessons'],
                'natural' => ['lesson_id'],
            ],
            'quiz_questions' => [
                'columns' => ['quiz_id', 'question', 'options', 'correct_answer', 'explanation', 'order'],
                'fk' => ['quiz_id' => 'quizzes'],
                'natural' => ['quiz_id', 'order'],
            ],
            'assignments' => [
                'columns' => ['lesson_id', 'title', 'instructions', 'attachment_url', 'max_score'],
                'fk' => ['lesson_id' => 'lessons'],
                'natural' => ['lesson_id'],
                'assets' => ['attachment_url'],
            ],
            'sliders' => [
                'columns' => [
                    'title', 'subtitle', 'badge_text', 'image_url', 'cta_text', 'cta_link', 'order',
                    'is_active', 'course_id',
                ],
                'fk' => ['course_id' => 'courses'],
                'natural' => ['title', 'order'],
                'assets' => ['image_url'],
            ],
            'webinars' => [
                'columns' => [
                    'title', 'slug', 'speaker_name', 'speaker_title', 'speaker_avatar', 'event_date',
                    'time_start', 'time_end', 'location_type', 'registration_link', 'cover_image', 'quota',
                    'price', 'status', 'is_featured', 'course_id', 'delivery_mode', 'description',
                    'speaker_institution', 'speaker_bio', 'webinar_url', 'recording_url', 'cert_available',
                    'cert_signatory_name', 'cert_signatory_role', 'jp', 'show_in_calendar',
                    'calendar_visibility', 'calendar_opd_filter', 'calendar_color',
                ],
                'fk' => ['course_id' => 'courses'],
                'natural' => ['slug'],
                'assets' => ['speaker_avatar', 'cover_image'],
            ],
            'articles' => [
                'columns' => [
                    'user_id', 'title', 'slug', 'category', 'opd_name', 'author_name', 'excerpt', 'content',
                    'cover_image', 'is_published', 'views_count', 'published_at',
                ],
                'fk' => ['user_id' => 'authors'],
                'natural' => ['slug'],
                'volatile' => ['views_count' => 0],
                'assets' => ['cover_image'],
            ],
            'article_attachments' => [
                // Lampiran artikel dicatat sebagai METADATA saja (tanpa berkas/URL).
                'columns' => [
                    'article_id', 'title', 'attachment_type', 'file_path', 'file_name', 'file_size',
                    'file_extension', 'external_url', 'downloads_count',
                ],
                'fk' => ['article_id' => 'articles'],
                'natural' => ['article_id', 'file_name'],
                'volatile' => ['downloads_count' => 0],
                'force' => ['file_path' => null, 'external_url' => null],
            ],
            // Pengaturan tampilan: daftar kolom eksplisit (tanpa kredensial/integrasi).
            'app_settings' => [
                'columns' => [
                    'app_name', 'tagline', 'badge_text', 'logo_path', 'favicon_path', 'primary_color',
                    'footer_description', 'footer_address', 'contact_email', 'contact_phone',
                    'footer_copyright', 'social_facebook', 'social_instagram', 'social_youtube',
                    'social_tiktok', 'social_twitter', 'social_linkedin', 'jp_year_start_month',
                    'jp_default_target', 'featured_grid_layout',
                ],
                'fk' => [],
                'natural' => ['id'],
                'singleton' => true,
                'assets' => ['logo_path', 'favicon_path'],
            ],
            'popups' => [
                'columns' => [
                    'title', 'badge_text', 'content', 'image_url', 'button_text', 'button_link',
                    'is_active', 'starts_at', 'ends_at',
                ],
                'fk' => [],
                'natural' => ['title'],
                'assets' => ['image_url'],
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Referensi berkas
    // ------------------------------------------------------------------

    public static function isLocalHost(?string $host): bool
    {
        return in_array(strtolower((string) $host), ['localhost', '127.0.0.1', '::1', '[::1]'], true);
    }

    /** URL absolut ke host selain localhost (atau protocol-relative). */
    public static function isExternalUrl(string $ref): bool
    {
        if (! preg_match('#^(https?:)?//([^/:?\#]+)#i', $ref, $m)) {
            return false;
        }

        return ! self::isLocalHost($m[2]);
    }

    /** URL absolut yang menunjuk ke host lokal (mis. http://127.0.0.1:8008/...). */
    public static function isLocalhostUrl(string $ref): bool
    {
        return (bool) preg_match('#^https?://(localhost|127\.0\.0\.1|\[::1\])(:\d+)?(/|$)#i', $ref);
    }

    /** Ambil path dari referensi lokal (tanpa host, query, fragment, dan slash awal). */
    public static function localPath(string $ref): string
    {
        $p = $ref;
        if (preg_match('#^https?://[^/]+(/.*)?$#i', $p, $m)) {
            $p = $m[1] ?? '/';
        }
        $p = strtok($p, '?#') ?: '';

        return ltrim(str_replace('\\', '/', $p), '/');
    }

    /** Path relatif terhadap root aplikasi yang mungkin menyimpan berkas tersebut. */
    public static function candidates(string $path): array
    {
        if (str_contains($path, '..') || $path === '') {
            return [];
        }
        if (str_starts_with($path, 'storage/')) {
            return ['storage/app/public/'.substr($path, 8), 'public/'.$path];
        }

        return ['public/'.$path, 'storage/app/public/'.$path];
    }

    /** Cari berkas pada root; kembalikan path relatif (terhadap root) atau null. */
    public static function resolveFile(string $root, string $path): ?string
    {
        foreach (self::candidates($path) as $rel) {
            if (is_file($root.'/'.$rel)) {
                return $rel;
            }
        }

        return null;
    }

    /**
     * Urai jam kegiatan menjadi jam mulai + jam selesai (HH:MM).
     *
     * Diterima: kosong; satu jam ('9:00', '09:00'); rentang ('08:30 - 15:30', 'x s/d y')
     * dengan label zona opsional. Hanya 'WITA' (zona Kab. Berau) yang diterima, dengan catatan
     * bahwa labelnya dihapus. Semua bentuk lain dianggap AMBIGU dan dikembalikan sebagai error
     * (tidak pernah dipotong diam-diam).
     *
     * @return array{start:?string,end:?string,errors:string[],notes:string[]}
     */
    public static function parseTimeRange(mixed $start, mixed $end): array
    {
        $out = ['start' => null, 'end' => null, 'errors' => [], 'notes' => []];
        $s = $start === null ? '' : trim((string) $start);
        $e = $end === null ? '' : trim((string) $end);

        $t = '(\d{1,2}):(\d{2})(?::\d{2})?';
        $fmt = fn (string $h, string $m): ?string => ((int) $h <= 23 && (int) $m <= 59)
            ? sprintf('%02d:%02d', (int) $h, (int) $m)
            : null;
        $zone = function (string $z) use (&$out): bool {
            if ($z === '') {
                return true;
            }
            if (strtoupper($z) === 'WITA') {
                $out['notes'][] = 'tz:WITA';

                return true;
            }
            $out['errors'][] = "label zona waktu '{$z}' ambigu (hanya WITA diterima)";

            return false;
        };

        if ($s === '') {
            if ($e !== '') {
                $out['errors'][] = 'jam selesai terisi tetapi jam mulai kosong';
            }

            return $out;
        }

        // Satu jam, label zona opsional
        if (preg_match("#^{$t}\\s*([A-Za-z]+)?\$#", $s, $m)) {
            $a = $fmt($m[1], $m[2]);
            if ($a === null) {
                $out['errors'][] = "jam mulai '{$s}' di luar rentang 00:00-23:59";

                return $out;
            }
            $zone($m[3] ?? '');
            $out['start'] = $a;
            if ($e !== '') {
                if (! preg_match("#^{$t}\$#", $e, $m2) || ($b = $fmt($m2[1], $m2[2])) === null) {
                    $out['errors'][] = "jam selesai '{$e}' tidak valid";

                    return $out;
                }
                $out['end'] = $b;
            }

            return self::finishRange($out);
        }

        // Rentang jam di satu kolom
        if (preg_match("#^{$t}\\s*(?:-|\u{2013}|\u{2014}|s/d|sd)\\s*{$t}\\s*([A-Za-z]+)?\$#u", $s, $m)) {
            if ($e !== '') {
                $out['errors'][] = 'rentang jam di schedule_time dan jam selesai terpisah terisi bersamaan';

                return $out;
            }
            $a = $fmt($m[1], $m[2]);
            $b = $fmt($m[3], $m[4]);
            if ($a === null || $b === null) {
                $out['errors'][] = "rentang jam '{$s}' di luar 00:00-23:59";

                return $out;
            }
            $zone($m[5] ?? '');
            $out['start'] = $a;
            $out['end'] = $b;
            $out['notes'][] = 'split';

            return self::finishRange($out);
        }

        $out['errors'][] = "format jam '{$s}' tidak dikenali (diharapkan 'HH:MM' atau 'HH:MM - HH:MM')";

        return $out;
    }

    private static function finishRange(array $out): array
    {
        if ($out['errors'] === [] && $out['end'] !== null && $out['end'] <= $out['start']) {
            $out['errors'][] = "jam selesai {$out['end']} tidak setelah jam mulai {$out['start']}";
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Normalisasi nilai untuk perbandingan idempoten
    // ------------------------------------------------------------------

    public static function norm(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            return self::numStr($v);
        }

        $s = (string) $v;
        $t = trim($s);

        if ($t !== '' && ($t[0] === '{' || $t[0] === '[')) {
            $d = json_decode($t, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return 'json:'.json_encode(self::ksortRec($d), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        if ($t !== '' && is_numeric($t)) {
            return self::numStr((float) $t);
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})(\.\d+)?$/', $t, $m)) {
            return $m[2] === '00:00:00' ? $m[1] : $m[1].' '.$m[2];
        }

        return $s;
    }

    private static function numStr(float $f): string
    {
        $s = number_format($f, 6, '.', '');

        return rtrim(rtrim($s, '0'), '.') === '' ? '0' : rtrim(rtrim($s, '0'), '.');
    }

    private static function ksortRec(mixed $d): mixed
    {
        if (! is_array($d)) {
            return $d;
        }
        $isList = array_keys($d) === range(0, count($d) - 1);
        $d = array_map([self::class, 'ksortRec'], $d);
        if (! $isList) {
            ksort($d);
        }

        return $d;
    }
}
