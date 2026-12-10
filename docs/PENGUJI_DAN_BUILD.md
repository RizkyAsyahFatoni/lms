# Mode penguji (ganti peran) dan build frontend

Panduan singkat untuk menyamakan **tampilan dan fungsi** LMS lokal dengan VPS pengembangan.
Perubahan layout/fungsi cukup dikirim lewat commit kode. **Database, materi, pengguna, branding di
database, dan unggahan dikelola mandiri di tiap lingkungan** dan tidak disentuh oleh fitur ini.

## 1. Halaman login yang sama

Lokal dan VPS memakai satu view (`resources/views/auth/login.blade.php`) dan satu komponen
(`resources/views/components/auth/quick-access.blade.php`). Teks tombol SSO/Google, logo, dan nama
aplikasi dibaca dari tabel `sso_settings`, `google_settings`, dan `app_settings`. Itu **data** di
masing-masing lingkungan, jadi bisa berbeda dan diatur sendiri lewat panel admin.

## 2. Fitur penguji (lima peran)

Peran: **Administrator, Peserta ASN, Trainer, Admin OPD, Pimpinan**.

| Lingkungan | Perilaku |
|---|---|
| Lokal (`APP_ENV=local`/`testing`) | Otomatis aktif. Tombol di halaman login langsung bekerja tanpa kata sandi. |
| VPS dev (`APP_ENV=production`, `APP_DEBUG=false`) | **Mati secara default.** Setelah dinyalakan, tombol tampil tetapi terkunci untuk pengunjung. Penguji login sekali dengan akun penguji, lalu memakai widget **Mode Penguji** (kiri bawah) untuk berganti peran dan tombol **Kembali ke penguji**. |

Keamanan (semua ditegakkan di server, bukan di HTML/JavaScript):

* Izin penguji (`users.tester_kind = 'tester'`, aktif) diperiksa pada **setiap** perpindahan peran dan kembali.
  Izin yang dicabut di tengah sesi langsung berlaku.
* Pengunjung anonim ditolak (403). Fitur mati menjawab 404. CSRF wajib.
* Peran berpindah ke akun sintetis `persona-*@tester.invalid` yang dibuat otomatis di lingkungan itu
  (kata sandi acak yang tidak diketahui siapa pun; tidak bisa login lewat form). Identitas penguji disimpan
  di sesi server dan dapat dipulihkan.
* Tidak ada kata sandi demo di HTML/JavaScript. Simulasi SSO/Google hanya untuk penguji berizin
  (atau anonim di lokal) dan mengabaikan email/NIP dari request.
* Peran **Administrator** memberi akses admin penuh: batasi siapa yang memegang akun penguji.
* Akun sintetis muncul di daftar pengguna admin dengan domain `@tester.invalid`.

### Pengaturan di VPS (sekali saja)

Variabel lingkungan (Coolify → Environment Variables):

| Variabel | Nilai | Catatan |
|---|---|---|
| `TESTER_ROLE_SWITCH` | `true` | menyalakan fitur (default mati) |
| `TESTER_MOCK_SSO` | `true` | opsional; tampilkan simulasi SSO bagi penguji |
| `TESTER_EMAIL` | email penguji | akun dibuat oleh perintah di bawah |
| `TESTER_PASSWORD` | minimal 12 karakter | tandai **Secret**; tidak pernah dicetak |
| `TESTER_NAME` | opsional | nama tampilan |

Jangan isi `TESTER_ALLOW_ANONYMOUS`. Di lingkungan yang tidak boleh memakai fitur ini, biarkan semua
`TESTER_*` kosong: tombol, widget, dan endpoint tidak aktif (endpoint menjawab 404).

Setelah **Redeploy** pertama (yang menjalankan migrasi seperti biasa, termasuk kolom `users.tester_kind`),
buka terminal container sekali:

```bash
php artisan lms:tester-provision
```

Perintah ini idempoten: membuat/memperbarui akun penguji dari variabel di atas dan menyiapkan kelima akun
peran. Jalankan lagi bila `TESTER_PASSWORD` diganti. (Opsional: tambahkan perintah yang sama di akhir
Post-deployment command yang sudah ada agar otomatis.)

## 3. Build frontend dan redeploy

CSS/JS dibangun dari sumber yang sama di lokal dan VPS (`package-lock.json` + `tailwind.config.js` +
`resources/**/*.blade.php`). Folder `public/build` **tidak dilacak Git**, jadi tiap lingkungan membangunnya sendiri.
Build lokal yang lama membuat warna branding tampak berbeda dari VPS. Setelah `git pull`/pindah branch:

```powershell
npm ci
npm run build
```

Alur deploy yang sudah berjalan **tidak berubah**: push ke GitHub lalu klik **Redeploy** di Coolify
(Start Command Nginx dan perintah deploy yang ada tetap dipakai). Perubahan layout atau fungsi cukup
dikirim lewat commit kode.
