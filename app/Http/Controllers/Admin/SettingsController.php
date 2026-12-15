<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class SettingsController extends Controller
{
    /**
     * Display unified Settings page with top tabs: Identity, Footer, JP ASN.
     */
    public function index(Request $request): View
    {
        $setting = AppSetting::getSettings();
        $totalAsn = User::where('role', 'student')->whereNotNull('nip')->count();
        $totalUsers = User::count();

        return view('admin.settings.index', compact('setting', 'totalAsn', 'totalUsers'));
    }

    /**
     * Update LMS Identity, Logo and Favicon.
     */
    public function updateIdentity(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'app_name' => 'required|string|max:60',
            'tagline' => 'nullable|string|max:150',
            'badge_text' => 'nullable|string|max:20',
            'primary_color' => 'nullable|string|max:30',
            'logo' => 'nullable|image|mimes:png,jpg,jpeg,svg,webp|max:2048',
            'square_logo' => 'nullable|file|mimes:png,jpg,jpeg,webp|mimetypes:image/png,image/jpeg,image/webp|max:2048',
            'favicon' => 'nullable|file|mimes:ico,png,svg,webp|max:1024',
        ], [
            'square_logo.mimes' => 'Logo Persegi harus berformat PNG, JPG/JPEG, atau WebP.',
            'square_logo.mimetypes' => 'Logo Persegi harus berformat PNG, JPG/JPEG, atau WebP.',
            'square_logo.max' => 'Ukuran Logo Persegi maksimal 2 MB.',
        ]);

        unset($validated['logo'], $validated['square_logo'], $validated['favicon']);

        // Validasi dimensi nyata gambar persegi (rasio 1:1) di server.
        $squareFile = $request->file('square_logo');
        if ($squareFile !== null) {
            $imgInfo = @getimagesize($squareFile->getRealPath());
            $width = (int) ($imgInfo[0] ?? 0);
            $height = (int) ($imgInfo[1] ?? 0);
            $mime = (string) ($imgInfo['mime'] ?? '');
            if ($width < 1 || $height < 1 || ! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
                return redirect()->route('admin.settings.index', ['tab' => 'identity'])
                    ->withInput()
                    ->withErrors(['square_logo' => 'Berkas Logo Persegi tidak valid sebagai gambar PNG, JPG/JPEG, atau WebP.']);
            }
            if ($width !== $height) {
                return redirect()->route('admin.settings.index', ['tab' => 'identity'])
                    ->withInput()
                    ->withErrors(['square_logo' => "Logo Persegi harus memiliki rasio 1:1 (lebar dan tinggi sama). Gambar yang dipilih berukuran {$width} × {$height} px."]);
            }
        }

        $setting = AppSetting::getSettings();
        $oldSquarePath = $setting->square_logo_path;
        $newSquareRelative = null;
        $brandingDir = public_path('uploads/branding');

        try {
            if (! is_dir($brandingDir) && ! @mkdir($brandingDir, 0755, true) && ! is_dir($brandingDir)) {
                throw new \RuntimeException('Direktori unggahan branding tidak dapat dibuat.');
            }

            // Handle Custom Logo Upload
            if ($request->hasFile('logo')) {
                $logoFile = $request->file('logo');
                $logoName = 'logo_' . time() . '.' . $logoFile->getClientOriginalExtension();
                $logoFile->move($brandingDir, $logoName);
                $validated['logo_path'] = 'uploads/branding/' . $logoName;
            }

            // Handle Custom Square Logo Upload (Footer & Login)
            if ($squareFile !== null) {
                $ext = strtolower($squareFile->getClientOriginalExtension() ?: ($squareFile->extension() ?: 'png'));
                if ($ext === 'jpeg') {
                    $ext = 'jpg';
                }
                $squareName = 'square_logo_' . time() . '_' . Str::lower(Str::random(6)) . '.' . $ext;
                $squareFile->move($brandingDir, $squareName);
                $newSquareRelative = 'uploads/branding/' . $squareName;
                $validated['square_logo_path'] = $newSquareRelative;
            }

            // Handle Custom Favicon Upload
            if ($request->hasFile('favicon')) {
                $faviconFile = $request->file('favicon');
                $faviconName = 'favicon_' . time() . '.' . $faviconFile->getClientOriginalExtension();
                $faviconFile->move($brandingDir, $faviconName);
                $validated['favicon_path'] = 'uploads/branding/' . $faviconName;
            }

            $setting->update($validated);
        } catch (\Throwable $e) {
            if ($newSquareRelative !== null && is_file(public_path($newSquareRelative))) {
                @unlink(public_path($newSquareRelative));
            }

            return redirect()->route('admin.settings.index', ['tab' => 'identity'])
                ->withInput()
                ->withErrors(['square_logo' => 'Gagal menyimpan perubahan identitas atau file logo. Pastikan folder uploads/branding dapat ditulis lalu coba lagi.']);
        }

        // Hapus berkas logo persegi kustom lama hanya setelah simpan berhasil.
        if ($newSquareRelative !== null && $oldSquarePath && $oldSquarePath !== $newSquareRelative
            && str_starts_with($oldSquarePath, 'uploads/branding/square_logo_')
            && is_file(public_path($oldSquarePath))) {
            @unlink(public_path($oldSquarePath));
        }

        return redirect()->route('admin.settings.index', ['tab' => 'identity'])
            ->with('success', 'Identitas brand, nama aplikasi, logo, dan favicon berhasil disimpan!');
    }

    /**
     * Update Footer information, address, and social media.
     */
    public function updateFooter(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'footer_description' => 'nullable|string|max:1000',
            'footer_address' => 'nullable|string|max:500',
            'contact_email' => 'nullable|email|max:100',
            'contact_phone' => 'nullable|string|max:50',
            'footer_copyright' => 'nullable|string|max:255',
            'social_facebook' => 'nullable|url|max:255',
            'social_instagram' => 'nullable|url|max:255',
            'social_youtube' => 'nullable|url|max:255',
            'social_tiktok' => 'nullable|url|max:255',
            'social_twitter' => 'nullable|url|max:255',
            'social_linkedin' => 'nullable|url|max:255',
        ]);

        $setting = AppSetting::getSettings();
        $setting->update($validated);

        return redirect()->route('admin.settings.index', ['tab' => 'footer'])
            ->with('success', 'Pengaturan footer, kontak, dan tautan sosial media berhasil diperbarui!');
    }

    /**
     * Update ASN JP Target and Fiscal Period calculation cycle.
     */
    public function updateJp(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'jp_default_target' => 'required|integer|min:1|max:100',
            'jp_year_start_month' => 'required|integer|in:1,4',
        ]);

        $setting = AppSetting::getSettings();
        $setting->update($validated);

        return redirect()->route('admin.settings.index', ['tab' => 'jp'])
            ->with('success', 'Pengaturan target JP tahunan dan siklus periode perhitungan ASN berhasil diperbarui!');
    }

    /**
     * Update Homepage Grid Layout (2x4 / 2x3).
     */
    public function updateLayout(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'featured_grid_layout' => 'required|in:2x4,2x3',
        ]);

        $setting = AppSetting::getSettings();
        $setting->update($validated);

        return redirect()->route('admin.settings.index', ['tab' => 'layout'])
            ->with('success', 'Format tata letak Grid Program Unggulan Beranda berhasil diperbarui menjadi ' . ($request->featured_grid_layout === '2x4' ? '2x4 (4 Kolom per Baris)' : '2x3 (3 Kolom per Baris)') . '!');
    }

    /**
     * Reset logo to default LMS KAB Berau vector graphic.
     */
    public function resetLogo(): RedirectResponse
    {
        $setting = AppSetting::getSettings();
        $setting->update(['logo_path' => null]);

        return redirect()->route('admin.settings.index', ['tab' => 'identity'])
            ->with('success', 'Logo berhasil dikembalikan ke logo bawaan LMS KAB Berau!');
    }

    /**
     * Reset square logo (footer & login) to built-in default square asset.
     */
    public function resetSquareLogo(): RedirectResponse
    {
        $setting = AppSetting::getSettings();
        $oldSquarePath = $setting->square_logo_path;

        try {
            $setting->update(['square_logo_path' => null]);
        } catch (\Throwable $e) {
            return redirect()->route('admin.settings.index', ['tab' => 'identity'])
                ->withErrors(['square_logo' => 'Gagal mereset Logo Persegi di database. Silakan coba lagi.']);
        }

        if ($oldSquarePath && str_starts_with($oldSquarePath, 'uploads/branding/square_logo_')
            && is_file(public_path($oldSquarePath))) {
            @unlink(public_path($oldSquarePath));
        }

        return redirect()->route('admin.settings.index', ['tab' => 'identity'])
            ->with('success', 'Logo Persegi berhasil dikembalikan ke bawaan SIKOMPETEN BERAU!');
    }

    /**
     * Reset favicon to default.
     */
    public function resetFavicon(): RedirectResponse
    {
        $setting = AppSetting::getSettings();
        $setting->update(['favicon_path' => null]);

        return redirect()->route('admin.settings.index', ['tab' => 'identity'])
            ->with('success', 'Favicon berhasil dikembalikan ke favicon bawaan LMS KAB Berau!');
    }
}
