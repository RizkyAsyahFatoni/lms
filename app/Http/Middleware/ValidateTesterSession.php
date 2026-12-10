<?php

namespace App\Http\Middleware;

use App\Services\TesterAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validasi ulang sesi yang memakai identitas persona (akun peran uji) pada SETIAP request.
 *
 * Penguji yang sedang menjadi Administrator tidak boleh mempertahankan akses admin bila izin penguji
 * dicabut, akun dinonaktifkan, fitur dimatikan, atau akun persona diubah di luar jalur ganti peran.
 * Sesi yang tidak sah langsung diakhiri sebelum request mencapai middleware peran/rute.
 */
class ValidateTesterSession
{
    public function __construct(private readonly TesterAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $user = Auth::user();
        $isPersona = $user !== null && ($user->tester_kind ?? null) === 'persona';
        $hasMarker = $request->session()->has(TesterAccess::SESSION_PERSONA);

        if (! $isPersona && ! $hasMarker) {
            return $next($request);
        }

        if ($this->access->personaSessionValid($request, $user)) {
            return $next($request);
        }

        // Pengunjung tanpa login tetapi membawa penanda basi: cukup bersihkan penanda.
        if ($user === null) {
            $request->session()->forget([TesterAccess::SESSION_ORIGIN, TesterAccess::SESSION_ANONYMOUS, TesterAccess::SESSION_PERSONA]);

            return $next($request);
        }

        $this->access->endTesterSession($request);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Sesi uji berakhir.'], 401);
        }

        return redirect()->route('login')
            ->with('error', 'Sesi mode penguji berakhir karena izin atau status akun berubah. Silakan masuk kembali.');
    }
}
