<?php

/**
 * Konfigurasi fitur "Uji sebagai" (UAT impersonation peran).
 *
 * Sakelar utama: TESTER_ROLE_SWITCH.
 * - Default di local/testing: aktif (kecuali TESTER_ROLE_SWITCH=false).
 * - Default di production/VPS: mati (harus TESTER_ROLE_SWITCH=true untuk UAT, kosong/false sesudahnya).
 *
 * Fitur ini tidak memerlukan TESTER_EMAIL, TESTER_PASSWORD, atau TESTER_ALLOW_ANONYMOUS.
 * Hanya Administrator reguler aktif (role admin/super_admin/bkpsdm, is_active=true, tester_kind=null)
 * yang boleh memulai atau berpindah peran uji.
 */
return [

    'enabled' => env('TESTER_ROLE_SWITCH'),

    // Domain email sintetis untuk akun peran uji (tidak dapat menerima email / login password).
    'persona_domain' => 'tester.invalid',

    // Enam peran kanonik yang didukung aplikasi. key => definisi.
    // Lima key pertama menjaga kesesuaian dengan persona sintetis yang sudah ada (persona-*@tester.invalid).
    'personas' => [
        'admin' => [
            'label' => 'Administrator',
            'badge' => 'ADMIN',
            'icon' => '👑',
            'role' => 'admin',
            'name' => 'Persona Uji Administrator',
            'note' => 'Super Admin & Pengaturan Master BKPSDM (sama hak dengan super_admin/bkpsdm)',
            'tone' => 'purple',
        ],
        'peserta' => [
            'label' => 'Peserta ASN',
            'badge' => 'PESERTA ASN',
            'icon' => '👤',
            'role' => 'asn_learner',
            'name' => 'Persona Uji Peserta ASN',
            'note' => 'Portal Belajar ASN, Tracker 20 JP & Transkrip (sama hak dengan student)',
            'tone' => 'teal',
        ],
        'trainer' => [
            'label' => 'Trainer',
            'badge' => 'TRAINER',
            'icon' => '🎓',
            'role' => 'narasumber',
            'name' => 'Persona Uji Trainer',
            'note' => 'Narasumber / Instruktur & Penilaian (sama hak dengan instructor)',
            'tone' => 'amber',
        ],
        'admin_opd' => [
            'label' => 'Admin OPD',
            'badge' => 'ADMIN OPD',
            'icon' => '🏛️',
            'role' => 'admin_opd',
            'name' => 'Persona Uji Admin OPD',
            'note' => 'Usulan Diklat OPD & Kepatuhan JP Unit Kerja',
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
        'reviewer_talent' => [
            'label' => 'Reviewer Talenta',
            'badge' => 'TALENTA',
            'icon' => '🔍',
            'role' => 'reviewer_talent',
            'name' => 'Persona Uji Reviewer Talenta',
            'note' => 'Evaluasi IDP & Pemetaan Talenta ASN',
            'tone' => 'indigo',
        ],
    ],
];
