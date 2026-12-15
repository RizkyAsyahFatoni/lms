<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BrandingSettingsTest extends TestCase
{
    public function test_admin_can_view_branding_settings_page(): void
    {
        $admin = User::where('role', 'admin')->first() ?? User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($admin)->get('/admin/settings?tab=identity');
        $response->assertStatus(200);
        $response->assertSee('Identitas & Logo LMS', false);
        $response->assertSee('LMS KAB Berau', false);
    }

    public function test_admin_can_update_application_branding(): void
    {
        $admin = User::where('role', 'admin')->first() ?? User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($admin)->post('/admin/branding', [
            'app_name' => 'LMS KAB Berau Enterprise',
            'tagline' => 'Platform Pembelajaran ASN & Tenaga Kesehatan Terpadu',
            'badge_text' => 'OFFICIAL',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('app_settings', [
            'app_name' => 'LMS KAB Berau Enterprise',
            'badge_text' => 'OFFICIAL',
        ]);
    }

    public function test_app_name_appears_in_public_and_admin_layouts(): void
    {
        $setting = AppSetting::getSettings();
        $setting->update([
            'app_name' => 'LMS KAB Berau',
            'tagline' => 'Ekosistem Pembelajaran Digital Terintegrasi',
        ]);

        $publicResponse = $this->get('/');
        $publicResponse->assertStatus(200);
        $publicResponse->assertSee('LMS KAB Berau', false);

        $admin = User::where('role', 'admin')->first() ?? User::factory()->create(['role' => 'admin']);
        $adminResponse = $this->actingAs($admin)->get('/admin');
        $adminResponse->assertStatus(200);
        $adminResponse->assertSee('LMS KAB Berau', false);
    }

    public function test_admin_can_reset_logo_and_favicon(): void
    {
        $admin = User::where('role', 'admin')->first() ?? User::factory()->create(['role' => 'admin']);
        $setting = AppSetting::getSettings();
        $setting->update([
            'logo_path' => 'uploads/branding/custom_test_logo.png',
            'favicon_path' => 'uploads/branding/custom_test_favicon.ico',
        ]);

        $resetLogoResp = $this->actingAs($admin)->post('/admin/branding/reset-logo');
        $resetLogoResp->assertRedirect();
        $this->assertDatabaseHas('app_settings', ['logo_path' => null]);

        $resetFaviconResp = $this->actingAs($admin)->post('/admin/branding/reset-favicon');
        $resetFaviconResp->assertRedirect();
        $this->assertDatabaseHas('app_settings', ['favicon_path' => null]);
    }

    private function makeUploadedImage(string $name, int $width, int $height, string $format = 'png'): UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'sq_');
        $path = $tmp . '.' . $format;
        @rename($tmp, $path);

        $im = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($im, 38, 87, 42);
        imagefilledrectangle($im, 0, 0, $width - 1, $height - 1, $bg);

        if ($format === 'webp') {
            imagewebp($im, $path, 85);
            $mime = 'image/webp';
        } elseif ($format === 'jpg') {
            imagejpeg($im, $path, 85);
            $mime = 'image/jpeg';
        } else {
            imagepng($im, $path);
            $mime = 'image/png';
        }
        imagedestroy($im);

        return new UploadedFile($path, $name, $mime, null, true);
    }

    public function test_square_logo_lifecycle_upload_replace_preserve_fallback_reset_and_rejections(): void
    {
        $admin = User::where('role', 'admin')->whereNull('tester_kind')->first()
            ?? User::factory()->create(['role' => 'admin', 'is_active' => true, 'tester_kind' => null]);

        $setting = AppSetting::getSettings();
        $setting->update([
            'logo_path' => 'uploads/branding/existing_horizontal_logo.png',
            'favicon_path' => 'uploads/branding/existing_favicon.png',
            'square_logo_path' => null,
        ]);

        $createdFiles = [];
        try {
            // 1. Default bawaan tampil di footer dan login.
            $defaultUrl = asset(AppSetting::DEFAULT_SQUARE_LOGO_PATH);
            $this->get('/')->assertOk()->assertSee($defaultUrl, false);
            $this->get('/login')->assertOk()->assertSee($defaultUrl, false);
            $this->actingAs($admin)->get('/admin/settings?tab=identity')
                ->assertOk()
                ->assertSee('Logo Persegi (Footer &amp; Login)', false)
                ->assertSee('Ditampilkan pada footer dan halaman login. Disarankan 512 × 512 px.', false);

            // 2. Unggah gambar 1:1 selain 512x512 (256x256 PNG) -> diterima.
            $file1 = $this->makeUploadedImage('brand-square-256.png', 256, 256, 'png');
            $this->actingAs($admin)->post('/admin/settings/identity', [
                'app_name' => $setting->app_name,
                'tagline' => $setting->tagline,
                'badge_text' => $setting->badge_text,
                'square_logo' => $file1,
            ])->assertRedirect(route('admin.settings.index', ['tab' => 'identity']));

            $setting->refresh();
            $path1 = $setting->square_logo_path;
            $this->assertNotNull($path1);
            $this->assertStringStartsWith('uploads/branding/square_logo_', $path1);
            $this->assertFileExists(public_path($path1));
            $createdFiles[] = public_path($path1);
            $this->assertSame('uploads/branding/existing_horizontal_logo.png', $setting->logo_path);
            $this->assertSame('uploads/branding/existing_favicon.png', $setting->favicon_path);

            $this->get('/')->assertOk()->assertSee(asset($path1), false);
            auth()->logout();
            $this->get('/login')->assertOk()->assertSee(asset($path1), false);

            // 3. Ganti dengan gambar 1:1 WebP (512x512) -> mengganti file lama & tetap jaga Logo Utama/favicon.
            $file2 = $this->makeUploadedImage('brand-square-512.webp', 512, 512, 'webp');
            $this->actingAs($admin)->post('/admin/settings/identity', [
                'app_name' => $setting->app_name,
                'tagline' => $setting->tagline,
                'badge_text' => $setting->badge_text,
                'square_logo' => $file2,
            ])->assertRedirect(route('admin.settings.index', ['tab' => 'identity']));

            $setting->refresh();
            $path2 = $setting->square_logo_path;
            $this->assertNotNull($path2);
            $this->assertNotSame($path1, $path2);
            $this->assertFileExists(public_path($path2));
            $createdFiles[] = public_path($path2);
            $this->assertSame('uploads/branding/existing_horizontal_logo.png', $setting->logo_path);
            $this->assertSame('uploads/branding/existing_favicon.png', $setting->favicon_path);

            // 4. Simpan pengaturan lain tanpa memilih file -> logo persegi aktif tetap dipertahankan.
            $this->actingAs($admin)->post('/admin/settings/identity', [
                'app_name' => 'SIKOMPETEN BERAU Updated',
                'tagline' => 'Tagline Baru',
                'badge_text' => 'OFFICIAL',
            ])->assertRedirect(route('admin.settings.index', ['tab' => 'identity']));

            $setting->refresh();
            $this->assertSame($path2, $setting->square_logo_path);
            $this->assertSame('SIKOMPETEN BERAU Updated', $setting->app_name);

            // 5. Penolakan file non-persegi (400x200), tipe tidak didukung (svg), dan terlalu besar (>2MB).
            $nonSquare = $this->makeUploadedImage('wide.png', 400, 200, 'png');
            $this->actingAs($admin)->post('/admin/settings/identity', [
                'app_name' => $setting->app_name,
                'square_logo' => $nonSquare,
            ])->assertSessionHasErrors('square_logo');
            $this->assertSame($path2, $setting->fresh()->square_logo_path);

            $svgFile = UploadedFile::fake()->createWithContent('bad.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
            $this->actingAs($admin)->post('/admin/settings/identity', [
                'app_name' => $setting->app_name,
                'square_logo' => $svgFile,
            ])->assertSessionHasErrors('square_logo');
            $this->assertSame($path2, $setting->fresh()->square_logo_path);

            $tooBig = UploadedFile::fake()->create('huge.png', 2500, 'image/png');
            $this->actingAs($admin)->post('/admin/settings/identity', [
                'app_name' => $setting->app_name,
                'square_logo' => $tooBig,
            ])->assertSessionHasErrors('square_logo');
            $this->assertSame($path2, $setting->fresh()->square_logo_path);

            // 6. Fallback otomatis bila berkas kustom hilang di disk.
            $setting->update(['square_logo_path' => 'uploads/branding/missing_square_file.png']);
            $this->assertSame($defaultUrl, $setting->fresh()->square_logo_url);
            $this->get('/')->assertOk()->assertSee($defaultUrl, false);
            auth()->logout();
            $this->get('/login')->assertOk()->assertSee($defaultUrl, false);

            // Kembalikan ke $path2 lalu uji reset.
            $setting->update(['square_logo_path' => $path2]);
            $this->actingAs($admin)->post('/admin/settings/reset-square-logo')
                ->assertRedirect(route('admin.settings.index', ['tab' => 'identity']));

            $setting->refresh();
            $this->assertNull($setting->square_logo_path);
            $this->assertSame($defaultUrl, $setting->square_logo_url);
            $this->assertSame('uploads/branding/existing_horizontal_logo.png', $setting->logo_path);
            $this->assertSame('uploads/branding/existing_favicon.png', $setting->favicon_path);
            $this->get('/')->assertOk()->assertSee($defaultUrl, false);
            auth()->logout();
            $this->get('/login')->assertOk()->assertSee($defaultUrl, false);
        } finally {
            foreach ($createdFiles as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
        }
    }

    public function test_public_footer_preserves_all_texts_links_and_conditional_social_items(): void
    {
        $setting = AppSetting::getSettings();
        $setting->update([
            'footer_description' => 'Deskripsi Footer Uji Lengkap',
            'footer_address' => 'Jl. Uji Alamat No. 99, Tanjung Redeb',
            'contact_email' => 'uji@beraukab.go.id',
            'contact_phone' => '(0554) 99999',
            'footer_copyright' => '© 2026 Hak Cipta Uji Berau.',
            'social_instagram' => 'https://instagram.com/berau',
            'social_youtube' => 'https://youtube.com/berau',
            'social_linkedin' => null,
            'social_tiktok' => null,
            'social_twitter' => null,
            'social_facebook' => null,
        ]);

        $html = $this->get('/')->assertOk()->getContent();
        preg_match('/<footer\b[^>]*>.*<\/footer>/s', $html, $fm);
        $this->assertNotEmpty($fm, 'Tag footer tidak ditemukan');
        $footer = $fm[0];

        foreach ([
            'Deskripsi Footer Uji Lengkap',
            'Jl. Uji Alamat No. 99, Tanjung Redeb',
            'Fasilitas Platform',
            'Sertifikat Digital Terverifikasi QR',
            'Akses Modul Kapan Saja (24/7)',
            'Kurikulum Berstandar Kompetensi Nasional',
            'Katalog Modul Pembelajaran',
            'Artikel &amp; Wawasan ASN',
            'Pusat Bantuan',
            'uji@beraukab.go.id',
            '(0554) 99999',
            'Senin - Jumat, 08.00 - 16.00 WIB',
            '© 2026 Hak Cipta Uji Berau.',
            'Kebijakan Privasi',
            'Syarat &amp; Ketentuan',
            'Pendaftaran Trainer',
            'https://instagram.com/berau',
            'https://youtube.com/berau',
        ] as $expected) {
            $this->assertStringContainsString($expected, $footer);
        }

        // Kelompok "Kurikulum & Program" beserta 5 tautannya telah dihapus dari footer.
        foreach ([
            'Kurikulum &amp; Program',
            'Kompetensi Teknis Digital',
            'Kompetensi Manajerial ASN',
            'Kompetensi Teknis Umum',
            'Mandatory &amp; Pelatihan Wajib',
            'Gabung Sebagai Trainer',
        ] as $removed) {
            $this->assertStringNotContainsString($removed, $footer);
        }

        // Total tautan: 8 tautan tetap (5 Fasilitas Platform + 3 baris bawah) + 2 tautan sosial kondisional = 10.
        preg_match_all('/<a\b[^>]*href="([^"]*)"/i', $footer, $links);
        $this->assertCount(10, $links[1]);
    }
}
