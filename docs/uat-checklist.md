# UAT Testing Checklist — Web Attendance LSI

- **Baseline Branch:** `submain` (`c1fb999`)
- **Tanggal Dibuat:** 2026-12-09
- **Automated Gate Sebelum UAT:** `pint --test` PASS | `phpstan` 0 errors | `pest` 255/255 pass (1661 assertions) | `vp check` / `svelte-check` / `eslint` / `vp build` PASS

---

## 1. Autentikasi, Onboarding & Akses Role
- [ ] Login dengan NIK/email & password benar berhasil; password salah & akun nonaktif/terkunci ditolak dengan pesan jelas
- [ ] Redirect awal `/dashboard` sesuai role & perangkat:
  - [ ] `HR_ADMIN` di laptop/desktop -> masuk ke `/admin/dashboard`
  - [ ] `HR_ADMIN` di HP/mobile -> masuk ke `/admin/absen-saya`
  - [ ] `EMPLOYEE` -> masuk ke `/attendance/office`
- [ ] Verifikasi email, halaman wajib ganti password (`/settings/security`), dan halaman consent privasi/biometrik (`/consent`: Setuju lanjut, Tolak logout) berjalan normal
- [ ] `EMPLOYEE` akses URL `/admin/*` ditolak `403`
- [ ] `HR_ADMIN` tidak bisa approve/reject/koreksi absensi, cuti, atau pengajuan absensi milik sendiri
- [ ] Logout berhasil & sesi invalid (tidak bisa kembali ke halaman terproteksi setelah logout)

## 2. Absensi Kantor (`/attendance/office` & `/admin/absen-saya`)
- [ ] Izin GPS & kamera muncul rapi di sheet izin; jam server & badge status GPS tampil normal
- [ ] **Clock-In normal** (dalam radius kantor utama/multi-lokasi, akurasi baik, tepat waktu): foto kamera live + berhasil (`AUTO_APPROVED`)
- [ ] **Clock-In luar radius** / **akurasi GPS lemah** / **hari libur/OFF**: FE & BE wajib isi catatan `>= 10` karakter; terflag sesuai (`OUT_OF_RADIUS`, `LOW_GPS_ACCURACY`, `OFF_DAY_ATTENDANCE`) -> masuk `PENDING_REVIEW` + notif HR
- [ ] **Clock-In terlambat**: melewati jam shift + `grace_period_minutes` tercatat `late_minutes` & flag `LATE`
- [ ] **Clock-In setelah ditolak (`REJECTED`)**: wajib catatan `>= 10` karakter, bisa absen ulang sampai batas percobaan
- [ ] **Clock-In pada hari cuti aktif (`APPROVED` / `PARTIALLY_CANCELLED` hari yang masih `APPROVED`)**: ditolak
- [ ] **Clock-In pada hari `CUTI` berstatus `PENDING`**: otomatis membatalkan hari cuti `PENDING` tersebut & mengembalikan saldo `pending_days`
- [ ] **Shared Device (`SHARED_DEVICE`)**: 2 akun absen di device sama terdeteksi; log sebelumnya yang `AUTO_APPROVED` ikut turun jadi `PENDING_REVIEW` & kirim notif HR
- [ ] **Clock-Out normal & pulang cepat (`EARLY_LEAVE`)**: tersimpan sesuai shift & `auto_close_hours`; guard ketika masih ada Visit `IN_PROGRESS` bekerja sesuai aturan

## 3. Kunjungan Toko / Visit (`?tab=kunjungan`)
- [ ] Cari & pilih toko aktif, lalu **Visit-In** dengan foto live & GPS berhasil
- [ ] **Pengajuan NOO (toko baru)**: deteksi toko sekitar + konfirmasi duplikat, maksimal 5/hari -> status pending & notif HR
- [ ] **Batalkan Visit-In**: kunjungan batal (`CANCELLED`) & draft Visit-Out di `localStorage` ikut terhapus
- [ ] **Visit-Out multi-kategori**:
  - [ ] Checkbox multi-select kategori aktivitas tampil & bisa dipilih lebih dari satu
  - [ ] Salah satu wajib: pilih `>= 1` checkbox **atau** isi catatan
  - [ ] Jika di luar radius / akurasi GPS lemah (dan tidak ada kategori exempt): wajib catatan `>= 10` karakter
  - [ ] Simulasi offline/gagal jaringan saat Visit-Out: error tampil & draft catatan/checkbox tetap tersimpan di `localStorage` sampai Visit-Out sukses

## 4. Riwayat & Kalender (`/attendance/history`)
- [ ] Kalender bulanan & navigasi antar bulan tampil lancar
- [ ] Warna penanda tanggal sesuai aturan:
  - [ ] **Merah**: belum absen sama sekali (bukan hari libur/cuti/masa sebelum `join_date`)
  - [ ] **Kuning**: baru Clock-In tanpa Clock-Out, atau salah satu Clock-In/Out berstatus `REJECTED`
  - [ ] **Hijau**: Clock-In & Clock-Out lengkap
  - [ ] Tanggal `PARTIALLY_CANCELLED` yang harinya masih `APPROVED` tampil sebagai cuti & tidak muncul tombol shortcut Clock-In
  - [ ] Tanggal sebelum `join_date` tampil "Akan Datang" (tidak bisa diajukan absensi)
- [ ] Klik tanggal bermasalah -> tombol cepat **Ajukan Absensi** mengarah ke halaman pengajuan dengan tanggal & tipe terisi otomatis
- [ ] Kartu riwayat kunjungan menampilkan badge multi-kategori aktivitas & jam sesuai timezone outlet

## 5. Pengajuan Cuti, Izin, Sakit & Pengajuan Absensi (`/leave` & `/admin/pengajuan-saya`)
- [ ] Label menu tampil **Cuti** (bukan "Cuti Tahunan"); saldo cuti tampil akurat (potongan `COLLECTIVE_LEAVE` hanya di hari kerja dasar)
- [ ] Pengajuan **Cuti**, **Izin**, **Sakit** (`SAKIT` wajib `>= 1` lampiran) berhasil
- [ ] **Pengajuan Absensi** ada di halaman Pengajuan:
  - [ ] Kalender mini pilih tanggal H-7 s.d. hari ini (tanggal sebelum `join_date` ditolak)
  - [ ] Mode hanya Clock-In / Clock-Out (tanpa mode Keduanya); jam pilihan dibatasi sesuai jam shift hari itu
  - [ ] Alasan opsional manual
- [ ] **Multi-lampiran seragam**: dropzone animasi ringan, maksimal **10 foto** (`Maksimal 2 MB` per file, total `<= 20 MB`), validasi file palsu/bukan gambar ditolak BE
- [ ] Batalkan pengajuan sendiri (`PENDING`): status `CANCELLED`, file lampiran di server ikut terhapus, saldo `pending_days` kembali

## 6. Notifikasi In-App (Desktop HR & Mobile Karyawan)
- [ ] **Header Desktop HR (`AppSidebarHeader`)**: ikon Bell + badge merah angka unread (`9+`), popover daftar maksimal 20 notif terbaru, dot unread, tutup via `Esc` atau klik di luar
- [ ] **Sheet Mobile (`EmployeeLayout`)**: buka sheet **tidak** langsung mark-all read; tersedia tombol manual `Tandai semua dibaca`
- [ ] Klik 1 item notif -> status jadi terbaca, unread berkurang, & navigasi ke URL target (klik `Tandai semua dibaca` -> semua jadi terbaca)
- [ ] **Trigger & Role URL**:
  - [ ] Karyawan ajukan Cuti/Izin/Sakit, Pengajuan Absensi, NOO, atau absensi `PENDING_REVIEW`/`SHARED_DEVICE` -> HR lain dapat notif (pengaju tidak self-notify)
  - [ ] HR approve/reject/koreksi/bulk-approve absensi, pengajuan, atau verifikasi NOO -> pemilik dapat notif & klik mengarah ke halaman yang benar (`HR_ADMIN`: `/admin/pengajuan-saya`, `/admin/absen-saya`, `/attendance/history`; `EMPLOYEE`: `/leave`, `/attendance/history`, `/attendance/sales`)
  - [ ] HR verifikasi NOO buatannya sendiri -> tidak dapat notif ke diri sendiri
- [ ] **Error & Security**: saat gagal mark-read (simulasi offline / `419` / `429` / `404`), muncul banner error inline (tidak redirect diam-diam); akses endpoint mark-read milik user lain -> `404`

## 7. Dashboard HR, Verifikasi & Koreksi (`/admin/dashboard`)
- [ ] Ringkasan KPI, grafik kehadiran, & counter antrean review akurat
- [ ] Section **Rekap Kunjungan** tampil & menampilkan kunjungan semua karyawan termasuk kunjungan dari akun `HR_ADMIN`
- [ ] Antrean review bisa difilter termasuk flag `LATE_PERMISSION`
- [ ] Modal detail absensi (`AttendanceDetailModal`): foto selfie, peta lokasi/radius, Approve, Reject (wajib alasan -> email + notif), Koreksi Status
- [ ] **Bulk Approve**: muncul dialog konfirmasi sebelum eksekusi, tampil feedback error jelas bila gagal, sukses approve masal tanpa error & notif terkirim
- [ ] **Absen Manual HR**: `late_minutes` terhitung dikurangi `grace_period_minutes`

## 8. Rekap Harian & Detail Visit (`/admin/rekap-harian`)
- [ ] Data riwayat **Clock** dan **Visit** terpisah jelas di tabel/tab Rekap
- [ ] Filter status Visit mencakup `AUTO_CLOSED` dengan label bahasa Indonesia rapi
- [ ] Filter kategori aktivitas bekerja akurat meski nama kategori mengandung koma
- [ ] Modal detail Clock (`/admin/recap/detail`) & detail Visit (`/admin/recap/visit-detail/{id}`) menampilkan waktu sesuai timezone lokasi/outlet, koordinat, jarak radius, catatan, foto, & alasan cancel

## 9. Persetujuan Cuti & Pengajuan Absensi HR (`/admin/leaves`)
- [ ] Tab **Pengajuan Cuti/Izin/Sakit** & tab **Pengajuan Absensi** (badge jumlah `PENDING`) tampil; seluruh item `PENDING` tampil tanpa terpotong limit 100
- [ ] Multi-lampiran (`1..10` foto) bisa dilihat semua di modal/preview HR
- [ ] Approve & Reject pengajuan absensi (hari `CUTI` `PENDING` di tanggal sama ikut batal & saldo balik; absen hari OFF dapat `OFF_DAY_ATTENDANCE` & `late/early = 0`)
- [ ] Approve & Reject cuti (termasuk modal konfirmasi override aturan 2 hari/bulan)
- [ ] **Partial Cancel** cuti: checkbox tanggal `< hari ini` nonaktif (disabled), pembatalan sebagian mengembalikan saldo hanya hari yang dibatalkan

## 10. Export Excel & Mapping Kode (`/admin/export-mapping`)
- [ ] Export File 1 (`office-attendance`), File 2 (`sales-visits`), & File 3 (`audit` internal) terunduh tanpa error `500`
- [ ] File 3 menampilkan baris Clock **dan** Visit bila karyawan melakukan keduanya di tanggal sama
- [ ] File 2 & File 3 menampilkan gabungan multi-kategori Visit, status `COLLECTIVE_LEAVE` konsisten (`APPROVED`), dan bersih dari data/kolom `DINAS_LUAR`
- [ ] Perubahan di `/admin/export-mapping` langsung tercermin pada hasil file export

## 11. Profil Karyawan, Data Master, Audit & Tampilan
- [ ] **Profil Karyawan (`/admin/employees`)**: search simbol `%` / `_` / `!` aman (tidak `500`), tambah karyawan wizard, edit profil (termasuk data bank lama / divisi nonaktif / `organization` lama & ubah `join_date`), reset password, unlock, adjust/import CSV saldo cuti, schedule override & cancel
- [ ] **Data Master (`/admin/master-data`)**:
  - [ ] Divisi: tambah, edit, nonaktifkan (ditolak jika masih ada pegawai aktif), divisi nonaktif tetap terlihat & bisa diaktifkan kembali
  - [ ] Lokasi Kantor & Toko/Outlet: tambah, edit, import CSV outlet (baris header dilewati otomatis), verifikasi/tolak NOO, nonaktifkan
  - [ ] Shift & Pola Shift: tambah, edit, guard nonaktifkan pola default kantor
  - [ ] Hari Libur & Kategori Aktivitas: CRUD normal
- [ ] **Audit Logs**: link navigasi tidak muncul di sidebar HR, tetapi akses langsung ke `/admin/audit-logs` tetap terbuka & berfungsi untuk HR
- [ ] **Tampilan & Palet Warna (`/settings/appearance`)**: palet kembali ke coklat singkong awal (`#8B5A2B`) di Light & Dark mode di seluruh halaman (sidebar, hero card, tombol, badge) tanpa sisa warna PT LSI (teal/taupe)

---

## Hasil UAT — 2026-12-09

**Lingkungan uji:** `http://localhost:8000`, Chromium headless via Chrome DevTools Protocol, kamera & geolokasi disimulasikan, akun seeder. `attendance:generate-schedules` dijalankan karena jadwal 3 bulan belum terbit. Beberapa akun uji (HR002/BUDINIBOS/RHMTTHL) di-reset password untuk pengujian; consent OFF002 diuji lalu dikembalikan; flag `SHARED_DEVICE` pada satu log uji disesuaikan sementara untuk menguji bulk approve lalu dikembalikan.

**Legenda:** `[x]` terverifikasi sesuai checklist · `[ ]` belum sesuai / belum teruji · catatan menyertai temuan.

### 1. Autentikasi, Onboarding & Akses Role
- [x] Login NIK/email & password benar; password salah ditolak dengan pesan. Akun nonaktif ditolak, tetapi pesannya generik (`These credentials do not match our records`), bukan pesan khusus akun nonaktif.
- [x] Redirect: HR desktop -> `/admin/dashboard`; HR mobile -> `/admin/absen-saya`; EMPLOYEE -> `/attendance/office`.
- [ ] Verifikasi email: route `verification.*` tidak terdaftar, halaman tidak tersedia untuk diuji. Halaman wajib ganti password (`/settings/security`) dan consent (`/consent`) berfungsi.
- [x] EMPLOYEE membuka `/admin/*` -> halaman 403.
- [x] HR tidak bisa approve/reject/koreksi milik sendiri: item menampilkan `Akun sendiri`; modal review sendiri menampilkan larangan dan tombol Setujui/Tolak disabled.
- [x] Logout berhasil; membuka URL terproteksi setelah logout kembali ke `/login`.

### 2. Absensi Kantor (`/attendance/office` & `/admin/absen-saya`)
- [x] Sheet izin GPS/kamera, jam server, dan badge GPS tampil. Status kamera di Chromium otomatis sempat "Diblokir" sampai tombol izin aplikasi ditekan (perilaku browser).
- [x] Clock-In normal di dalam radius: foto live, `AUTO_APPROVED`, `late_minutes` tercatat.
- [x] Clock-In luar radius: catatan <10 karakter ditolak FE; catatan >=10 -> `PENDING_REVIEW` + `OUT_OF_RADIUS` + notif HR.
- [ ] Clock-In hari libur/OFF (`OFF_DAY_ATTENDANCE`): belum diuji.
- [x] Clock-In terlambat: `late_minutes` 387/392/424 menit tercatat; badge Terlambat tampil.
- [ ] Retry setelah `REJECTED`: bisa absen ulang, tetapi catatan **tidak wajib** — UI menampilkan `Catatan Opsional` dan backend `$requiresClockInNotes` tidak memasukkan kondisi retry. Menyimpang dari checklist.
- [ ] Clock-In pada hari `CUTI` `APPROVED`/`PARTIALLY_CANCELLED`: belum diuji.
- [ ] Clock-In pada hari `CUTI` `PENDING` (auto-batal + saldo kembali): belum diuji.
- [x] Shared device: absensi `AUTO_APPROVED` sebelumnya turun ke `PENDING_REVIEW`, notif HR terkirim, HR dapat approve.
- [x] Clock-Out pulang cepat: `EARLY_LEAVE`/`PENDING_REVIEW`, `early_leave_minutes` 58; guard Visit `IN_PROGRESS` menampilkan `Clock-Out dikunci`. `auto_close_hours` belum diuji.

### 3. Kunjungan Toko / Visit (`?tab=kunjungan`)
- [x] Cari & pilih toko, Visit-In foto live + GPS -> 201.
- [x] NOO: deteksi toko sekitar + konfirmasi `Tetap ajukan toko baru`; batas 5 pengajuan/hari belum diuji.
- [x] Batalkan Visit-In -> `CANCELLED`; draft `localStorage` tidak tersisa.
- [x] Visit-Out multi-kategori (2 kategori) tersimpan; minimal 1 kategori/note ditegakkan.
- [x] Simulasi offline Visit-Out: pesan error tampil, draft kategori+catatan tetap tersimpan, retry online berhasil dan draft terhapus.
- [ ] Visit-Out di luar radius/GPS lemah wajib catatan >=10: teks terlihat, tetapi submit di luar radius belum diuji (visit dilakukan dalam radius).

### 4. Riwayat & Kalender (`/attendance/history`)
- [x] Kalender bulanan & navigasi antar bulan.
- [x] Warna: merah `Belum Absen`, kuning `Belum Lengkap`/`Menunggu Review`, hijau `Lengkap`, biru cuti/izin, abu-abu libur/mendatang.
- [ ] Tanggal `PARTIALLY_CANCELLED` yang masih punya hari `APPROVED` tampil cuti & tanpa shortcut Clock-In: belum diuji (partial cancel yang diuji menghabiskan satu-satunya hari efektif).
- [ ] Tanggal sebelum `join_date` tampil "Akan Datang": hanya tanggal mendatang yang terverifikasi.
- [ ] **TEMUAN:** klik tanggal 8 Desember lalu `Ajukan Absensi` menghasilkan URL `?date=2026-12-09&type=CLOCK_OUT`, bukan tanggal 8 / `CLOCK_IN`. Form terisi hari ini, bukan tanggal terpilih.
- [x] Kartu riwayat kunjungan menampilkan badge multi-kategori (`Cek Stok`, `Order Barang`) dan jam WIB; outlet non-WIB belum diuji.

### 5. Pengajuan Cuti, Izin, Sakit & Pengajuan Absensi
- [x] Label menu `Cuti`; saldo cuti tampil. Penyesuaian `+2` membuat sisa 13 dari jatah 12; terdapat tampilan `Prorata -0`.
- [x] Pengajuan Izin dan Sakit (SKD wajib) berhasil; submit Cuti belum diuji (tab Cuti baru muncul setelah generate schedule).
- [x] Pengajuan Absensi: kalender H-7 s/d hari ini, hanya Clock-In/Clock-Out, jam dibatasi 08:00–16:00 sesuai shift, alasan opsional; submit 201.
- [x] Lampiran: PNG valid 1 KB diterima; file `.png` palsu ditolak 422. Batas 10 file / 2 MB / total 20 MB belum diuji. Pesan validasi masih berbahasa Inggris.
- [x] Batalkan pengajuan `PENDING`: status `Dibatalkan`. Penghapusan file server & pengembalian `pending_days` belum diverifikasi.
- [ ] **TEMUAN:** kartu pengajuan berstatus `Dibatalkan` masih menampilkan teks `Menunggu cek HR` (karena belum ada reviewer).

### 6. Notifikasi In-App
- [x] Header HR: Bell + badge unread (5), popover daftar notif, dot unread, tombol `Tandai semua dibaca`. Batas 20 item & tutup via `Esc`/klik luar belum diuji.
- [x] Sheet mobile employee: dibuka tidak auto mark-all (unread tetap 3); tombol manual tersedia.
- [x] Klik item: jadi terbaca, unread berkurang, navigasi ke URL target; `Tandai semua dibaca` membaca semua.
- [x] Trigger: pengajuan/absensi employee -> notif HR lain; approve/reject -> notif pemilik dengan URL `/leave`, `/attendance/history`, `/admin/leaves?tab=absensi`, `/admin/dashboard`. Self-notify HR belum diuji eksplisit.
- [x] Mark-read gagal (offline): banner inline `Koneksi gagal...`, tidak redirect diam-diam. Mark-read notif milik user lain -> 404.

### 7. Dashboard HR, Verifikasi & Koreksi
- [x] KPI, grafik kehadiran, dan counter antrean review tampil.
- [x] Rekap kunjungan tampil; kunjungan dari akun HR belum diuji.
- [x] Filter termasuk `LATE_PERMISSION` (`Izin masuk siang`); filter belum dijalankan.
- [x] Modal detail: foto, peta, akurasi/radius, Approve, Reject wajib alasan. **Koreksi Status tidak ditemukan di modal** (hanya Setujui/Tolak/Tutup); aksi koreksi terlihat sebagai tombol baris rekap.
- [x] Bulk Approve: dialog konfirmasi muncul, eksekusi 200, queue berkurang. Diuji pada item pending yang disiapkan (flag shared dihapus sementara). Feedback error gagal belum disimulasikan.
- [x] Absen Manual HR: clock-in 08:20 -> `late_minutes` 10 (08:20 - grace 10), source `MANUAL_HR`.

### 8. Rekap Harian & Detail Visit
- [x] Data Clock dan Visit terpisah di tab `Kehadiran (Clock)` dan `Kunjungan (Visit)`.
- [x] Filter status Visit memuat `AUTO_CLOSED (Ditutup otomatis)` berbahasa Indonesia.
- [x] Filter kategori akurat untuk nama berkoma (`Cek Stok, Display`).
- [x] Modal detail Clock & Visit menampilkan waktu lokal WIB, koordinat, radius, catatan, foto. Alasan cancel pada Visit `CANCELLED` belum diuji.

### 9. Persetujuan Cuti & Pengajuan Absensi HR
- [x] Tab `Cuti / Izin / Sakit` & `Pengajuan Absensi` dengan badge PENDING; daftar tampil. >100 item belum diuji.
- [x] `Lihat Lampiran` tersedia; beberapa foto 1..10 belum diuji.
- [x] Approve pengajuan absensi 200; approve Sakit 200. Reject & modal override aturan cuti 2 hari/bulan belum diuji.
- [x] Partial cancel: checkbox tanggal lampau disabled (`sudah lewat`); pembatalan tanggal future 200, status `Sebagian dibatalkan`. Pengembalian saldo belum diverifikasi angka.

### 10. Export Excel & Mapping Kode
- [x] File 1 (`office-attendance`), File 2 (`sales-visits`), File 3 (`audit-internal`) terunduh tanpa 500. File 1 menampilkan warning modal saat rentang memuat hari berjalan.
- [x] File 3 memuat baris Clock dan Visit untuk karyawan yang melakukan keduanya di tanggal yang sama.
- [x] File 2 & 3 menampilkan multi-kategori Visit dan tidak memiliki kolom `DINAS_LUAR`. Data `COLLECTIVE_LEAVE` tidak tersedia untuk diuji.
- [x] Perubahan mapping `timeoff_annual` dari `CT` ke `CTX` langsung tercermin di File 1 (Time Off Code `CTX`), lalu dikembalikan ke `CT`.

### 11. Profil Karyawan, Data Master, Audit & Tampilan
- [x] Search simbol `%`, `_`, `!` aman (0 hasil, tanpa 500).
- [ ] Tambah karyawan wizard, unlock, dan import CSV saldo belum dijalankan. Edit modal, reset password, saldo cuti, dan schedule override terbuka/berfungsi. Aksi-aksi tersebut berada di `/admin/master-data` (tab Karyawan), bukan di `/admin/employees`.
- [x] Tab master data (Karyawan, Pola & Jam Shift, Kantor, Outlet & NOO, Kategori, Divisi, Hari Libur) tampil; CRUD penuh belum semua dijalankan.
- [x] Audit Logs dapat diakses langsung oleh HR, link sidebar tidak ada. **TEMUAN: 72 catatan -> 43 terverifikasi, 15 catatan lama, 14 "tidak valid".**
- [x] Appearance light `--primary: #8B5A2B`. Dark `--primary: #9E6834` (sidebar tetap coklat), tidak persis `#8B5A2B`.

### Temuan Ringkas (prioritas)
1. **P1 — Shortcut Ajukan Absensi salah tanggal/tipe** (Bagian 4): tanggal 8 Des -> form 9 Des `CLOCK_OUT`.
2. **P1 — Retry Clock-In setelah REJECTED tidak mewajibkan catatan >=10** (Bagian 2): UI `Opsional`, backend tidak memvalidasi retry (kecuali setelah jam shift).
3. **P1 — Verifikasi email tidak tersedia** (Bagian 1): route `verification.*` tidak terdaftar.
4. **P2 — Audit log 14 catatan "tidak valid"** (Bagian 11): perlu investigasi hash/chain.
5. **P2 — Pengajuan `Dibatalkan` masih menampilkan `Menunggu cek HR`** (Bagian 5).
6. **P2 — Sesi GPS cepat kedaluwarsa** saat Visit-In/Visit-Out setelah ambil foto/berpikir; submit gagal `Sesi GPS tidak valid`, harus `Muat ulang GPS`.
7. **P2 — Koreksi Status tidak ada di `AttendanceDetailModal`** (Bagian 7), meski ada aksi koreksi di baris rekap.
8. **P3 — Aksi profil karyawan (reset/unlock/saldo/jadwal) berada di Data Master**, bukan di `/admin/employees` seperti checklist.
9. **P3 — Pesan validasi lampiran berbahasa Inggris**; `Prorata -0`; outlet aktif tanpa `code` sehingga UI menampilkan `NOO`/`Toko baru`; dark primary bukan `#8B5A2B`.
10. **P3 — Login akun nonaktif memakai pesan generik**, bukan pesan "akun nonaktif".

### Catatan Lingkungan
- Pengujian kamera memakai `--use-fake-device-for-media-stream`; geolokasi diatur lewat CDP. Status izin kamera di Chromium otomatis tidak identik dengan Chrome pengguna nyata.
- Beberapa data uji baru dibuat selama UAT (absensi, visit, pengajuan cuti/izin/sakit/absensi, notifikasi) dan tidak dibersihkan karena menjadi bukti alur.
- Item yang ditandai `[ ]` bukan berarti gagal total; beberapa tidak dapat diuji tanpa data khusus (hari OFF, cuti `APPROVED` hari ini, cuti `PENDING` hari ini, `COLLECTIVE_LEAVE`, 10 lampiran, >100 pengajuan).
