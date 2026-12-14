<?php

namespace App\Http\Controllers;

use App\Services\TesterAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TesterRoleController extends Controller
{
    /**
     * Mulai atau berpindah ke peran uji sintetis.
     * Otorisasi Administrator reguler aktif ditegakkan di TesterAccess pada setiap permintaan.
     */
    public function switch(Request $request, string $role, TesterAccess $access): RedirectResponse
    {
        abort_unless($access->enabled(), 404);

        $persona = $access->switchTo($request, $role);
        $label = $access->personas()[$role]['label'] ?? $role;

        return redirect()->route('dashboard')
            ->with('success', "Uji sebagai {$label} ({$persona->name}) aktif. Tindakan menggunakan database lingkungan ini.");
    }

    public function return(Request $request, TesterAccess $access): RedirectResponse
    {
        abort_unless($access->enabled(), 404);

        $admin = $access->returnToOrigin($request);

        return $admin
            ? redirect()->route('admin.dashboard')->with('success', 'Kembali ke dashboard Administrator.')
            : redirect()->route('login')->with('error', 'Sesi Uji sebagai berakhir karena izin atau status akun berubah.');
    }
}
