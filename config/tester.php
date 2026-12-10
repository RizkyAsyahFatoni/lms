<?php

/**
 * Konfigurasi fitur "ganti peran penguji" (akses cepat).
 *
 * Nilai null = otomatis: aktif hanya pada APP_ENV local/testing.
 * Di staging (APP_ENV=production, APP_DEBUG=false) fitur HARUS dinyalakan eksplisit
 * lewat TESTER_ROLE_SWITCH=true, dan hanya dapat dipakai penguji yang sudah login
 * (akun dengan tester_kind='tester'). Di production nyata biarkan variabel kosong.
 */
return [

    // null = otomatis (local/testing). true/false = paksa.
    'enabled' => env('TESTER_ROLE_SWITCH'),

    // Akses cepat pengunjung anonim: MUTLAK hanya local/testing (di luar itu nilai ini diabaikan).
    // Di local/testing: null/true = aktif, false = matikan.
    'anonymous' => env('TESTER_ALLOW_ANONYMOUS'),

    // Simulasi SSO/Google. null = otomatis (local/testing). Di luar itu wajib true DAN penguji login.
    'mock_sso' => env('TESTER_MOCK_SSO'),

    // Akun penguji staging (diprovisi oleh `php artisan lms:tester-provision`).
    // Disimpan di variabel lingkungan Coolify, TIDAK PERNAH di repo/HTML/JavaScript.
    'email' => env('TESTER_EMAIL'),
    'password' => env('TESTER_PASSWORD'),
    'name' => env('TESTER_NAME', 'Penguji Staging'),

    // Domain email sintetis untuk akun peran (tidak dapat menerima email).
    'persona_domain' => 'tester.invalid',

    // Lima peran akses cepat. key => definisi.
    'personas' => [
        'admin' => [
            'label' => 'Administrator',
            'badge' => 'ADMIN',
            'icon' => '👑',
            'role' => 'admin',
            'name' => 'Persona Uji Administrator',
            'note' => 'Super Admin & Pengaturan Master BKPSDM',
            'tone' => 'purple',
        ],
        'peserta' => [
            'label' => 'Peserta ASN',
            'badge' => 'USER (ASN)',
            'icon' => '👤',
            'role' => 'asn_learner',
            'name' => 'Persona Uji Peserta ASN',
            'note' => 'Peserta ASN, Tracker 20 JP & Transkrip',
            'tone' => 'teal',
        ],
        'trainer' => [
            'label' => 'Trainer',
            'badge' => 'TRAINER',
            'icon' => '🎓',
            'role' => 'narasumber',
            'name' => 'Persona Uji Trainer',
            'note' => 'Widyaiswara / Penilaian & Kelas Ampu',
            'tone' => 'amber',
        ],
        'admin_opd' => [
            'label' => 'Admin OPD',
            'badge' => 'ADMIN OPD',
            'icon' => '🏛️',
            'role' => 'admin_opd',
            'name' => 'Persona Uji Admin OPD',
            'note' => 'Usulan Diklat & Kepatuhan JP',
            'tone' => 'sky',
        ],
        'pimpinan' => [
            'label' => 'Pimpinan',
            'badge' => 'PIMPINAN',
            'icon' => '🧭',
            'role' => 'pimpinan',
            'name' => 'Persona Uji Pimpinan',
            'note' => 'Dashboard Eksekutif & Kepatuhan OPD',
            'tone' => 'rose',
        ],
    ],
];
