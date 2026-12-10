<?php

namespace App\Http\Controllers;

use App\Services\TesterAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TesterRoleController extends Controller
{
    /**
     * Ganti peran uji. Otorisasi (penguji login + izin, atau anonim hanya di local/testing)
     * ditegakkan di TesterAccess untuk SETIAP perpindahan.
     */
    public function switch(Request $request, string $role, TesterAccess $access): RedirectResponse
    {
        // Fitur mati => endpoint seolah tidak ada.
        abort_unless($access->enabled(), 404);

        $persona = $access->switchTo($request, $role);
        $label = $access->personas()[$role]['label'] ?? $role;

        return redirect()->route('dashboard')
            ->with('success', "Mode penguji: Anda sekarang bertindak sebagai {$label} ({$persona->name}).");
    }

    public function return(Request $request, TesterAccess $access): RedirectResponse
    {
        abort_unless($access->enabled(), 404);

        $tester = $access->returnToOrigin($request);

        return $tester
            ? redirect()->route('dashboard')->with('success', 'Kembali ke identitas penguji.')
            : redirect()->route('login')->with('info', 'Sesi uji diakhiri.');
    }
}
