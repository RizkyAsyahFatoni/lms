# Fitur UAT ("Uji sebagai"), Bootstrap Admin, dan Build Frontend

Panduan operasional untuk menyamakan halaman login dan menjalankan UAT berbasis impersonasi **Administrator reguler** di laptop maupun VPS. **Database, materi, pengguna, branding instansi, dan konfigurasi integrasi dikelola mandiri di tiap lingkungan.**

## 1. Halaman login yang sama di semua lingkungan

Seluruh lingkungan (`local`, `testing`, maupun `production`/VPS) memakai satu view ([login.blade.php](file:///c:/laragon/www/lms/resources/views/auth/login.blade.php)) tanpa kartu demo publik, tanpa tombol "Isi otomatis cepat", tanpa login anonim 1-klik, dan tanpa simulasi SSO/Google.

* **Label tombol SSO dan Google** dibaca dari berkas bahasa yang dilacak Git ([lang/id/login.php](file:///c:/laragon/www/lms/lang/id/login.php)) dengan locale `id` secara eksplisit.
* **Branding instansi & konfigurasi integrasi** tetap berasal dari database lingkungan masing-masing.
* Alur login email/sandi, pendaftaran akun umum, serta redirect/callback SSO dan Google OAuth yang sah dipertahankan.

## 2. Bootstrap Administrator pertama

Jika database belum memiliki Administrator reguler aktif (`role` dalam `admin`/`super_admin`/`bkpsdm`, `is_active = true`, `tester_kind = null`), jalankan secara manual dari terminal interaktif:

```bash
php artisan lms:admin-bootstrap
```

Perintah meminta nama, email, kata sandi (minimal 12 karakter, tersembunyi), dan konfirmasi sandi. Perintah berhenti tanpa mengubah apa pun jika:
* sudah ada Administrator reguler aktif, atau
* email sudah digunakan akun mana pun (tanpa membedakan huruf besar/kecil), termasuk akun penguji lama atau akun persona.

## 3. Fitur UAT "Uji sebagai"

Sakelar fitur dikendalikan oleh **`TESTER_ROLE_SWITCH`** (`true` untuk menyalakan, kosong/`false` untuk mematikan setelah UAT selesai). Fitur ini **tidak memerlukan** `TESTER_EMAIL`, `TESTER_PASSWORD`, atau `TESTER_ALLOW_ANONYMOUS`.

Peran uji sintetis yang didukung (`persona-*@tester.invalid`):
1. **Administrator** (`admin` — hak identik dengan `super_admin` dan `bkpsdm`)
2. **Peserta ASN** (`asn_learner` — hak identik dengan `student`)
3. **Trainer** (`narasumber` — hak identik dengan `instructor`)
4. **Admin OPD** (`admin_opd`)
5. **Pimpinan** (`pimpinan`)
6. **Reviewer Talenta** (`reviewer_talent`)

Keamanan (ditegakkan di server):
* Hanya **Administrator reguler aktif** (`tester_kind = null`) yang login dapat memulai sesi **Uji sebagai** dari dashboard `/admin`.
* Akun penguji lama (`tester_kind = 'tester'`), persona (`tester_kind = 'persona'`), Admin OPD, peserta, narasumber, pimpinan, dan pengunjung anonim ditolak (`403`).
* Setiap request selama impersonasi divalidasi ulang oleh middleware `ValidateTesterSession` (status fitur, izin Administrator asal, serta keaktifan dan peran persona). Pencabutan izin, penonaktifan akun, atau pematian `TESTER_ROLE_SWITCH` langsung mengakhiri sesi uji.
* Setiap mulai, pindah peran, kembali, dan akhir sesi dicatat ke `activity_logs`.

## 4. Build frontend

Folder `public/build` tidak dilacak Git. Setelah `git pull` / pindah branch di lingkungan mana pun:

```powershell
npm ci
npm run build
```
