<?php

/**
 * Label standar halaman login. Dilacak Git agar SAMA di lokal dan VPS.
 *
 * Dibaca dengan locale 'id' secara eksplisit (APP_LOCALE bisa berbeda antarlingkungan).
 * Konfigurasi koneksi SSO/Google (aktif/nonaktif, client id, URL, secret) tetap di database
 * masing-masing lingkungan; kolom button_label di database TIDAK dipakai untuk label tombol login.
 */
return [
    'sso_button' => 'Masuk dengan Akun ASN Digital LAN RI',
    'google_button' => 'Login Cepat Google ASN',
];
