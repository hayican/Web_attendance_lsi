# Plan Perbaikan Audit Keamanan & Fungsional Non-MVP (PRD v10)

Plan ini disusun berdasarkan audit menyeluruh terhadap codebase aktual terhadap `docs/PRD.md` (v10), dengan fokus pada **celah keamanan/infrastruktur** dan **fitur non-MVP** (ESS, Master Data & Ganti Hari, HR Dashboard & Koreksi/Manual, Ekspor 3 Format, Audit Logs, serta Frontend non-MVP).

## Keputusan Terkunci (Disetujui User)

1. **Strategi 2 Fase**: Kerjakan berurutan **Fase 1 (Security & Data Integrity — Critical/High)** lalu **Fase 2 (PRD v10 Non-MVP Compliance & Polish — Medium/Low)**, jalankan test suite di akhir tiap fase.
2. **Profil Read-Only**: Nonaktifkan edit `name`/`email` mandiri di `/settings/profile` (hanya ganti password mandiri di `/settings/security` sesuai US-002; perubahan data karyawan hanya melalui HR Master Data).
3. **Hardening Docker & MySQL 8.4**: Hardening penuh pada `docker-compose.yml`, pisahkan dev-only services (`mailpit`, port host publik) ke `docker-compose.override.yml`, wajibkan `REDIS_PASSWORD`, batasi mount Nginx ke `./public`, dan perbaiki `docker/mysql/init.sql` agar hak akses `audit_logs` benar-benar `SELECT, INSERT` saja di MySQL 8.4.
4. **Canonical Audit Hash**: Belum ada data produksi _live_ — langsung terapkan canonical recursive `ksort` pada `AuditLogger::hashFor()` serta filter blacklist case-insensitive di level model `AuditLog::creating`.
5. **Ketegasan File 1 Talenta**: Tegakkan penuh PRD v10 US-008 (hanya `AUTO_APPROVED`/`APPROVED` diekspor sebagai `H`; `PENDING_REVIEW` tidak jadi `H`; hari ini setelah `effective_end_time` jadi `A`; tampilkan warning modal bila rentang mencakup hari berjalan).
6. **Enkripsi Cookie `lsi_device_id`**: Aktifkan enkripsi/HMAC Laravel pada `lsi_device_id` (hapus dari `encryptCookies(except: ...)`) dan paksa flag `Secure` aktif di environment produksi.

---

## Fase 1 — Security, Infrastructure & Critical/High Data Integrity

### 1A. Infrastruktur, Auth, Cookie & Evidence Security

- [x] **1.1 Hardening Redis, MySQL & Docker (`docker-compose.yml`, `docker-compose.override.yml`, `docker/mysql/init.sql`, `docker/nginx/default.conf`, `.env.example`)**
    - Hapus ekspos port `0.0.0.0:6379` (Redis), `0.0.0.0:3306` (MySQL), dan service `mailpit` dari `docker-compose.yml`; pindahkan ke `docker-compose.override.yml` dengan bind `127.0.0.1` untuk dev lokal.
    - Aktifkan `--requirepass ${REDIS_PASSWORD}` pada service `redis` dan sinkronkan `REDIS_PASSWORD` di service `app`/`queue`/`scheduler` & `.env.example`.
    - Perbaiki `docker/mysql/init.sql` (ganti dengan entrypoint `.sh` terparameterisasi env var, hilangkan hardcoded `lsi_migrator_secret`): karena `partial_revokes` MySQL 8 tidak mendukung table-level revoke dari DB-level grant, berikan grant eksplisit per tabel (atau pisahkan privilege) sehingga `lsi_user` hanya memiliki `SELECT, INSERT` pada `audit_logs`.
    - Gunakan `MYSQL_PWD` di healthcheck MySQL (bukan `-p...` di CLI arg).
    - Batasi volume mount Nginx hanya ke `./public:/var/www/html/public:ro` dan tambahkan security headers (`X-Content-Type-Options: nosniff`, `Referrer-Policy`, `Permissions-Policy`).
- [x] **1.2 Enkripsi & Flag `Secure` pada Cookie `lsi_device_id`**
    - Hapus `EnsureDeviceCookie::COOKIE_NAME` dari `$middleware->encryptCookies(except: ...)` di `bootstrap/app.php`.
    - Di `app/Http/Middleware/EnsureDeviceCookie.php`, gunakan `secure: app()->isProduction() || $request->isSecure()`.
    - Tambahkan/perbarui test untuk memastikan cookie terenkripsi dan tetap persisten saat logout.
- [x] **1.3 Proteksi Penyajian File Bukti & SKD (`app/Http/Controllers/Security/EvidenceController.php`)**
    - Tambahkan header `Cache-Control: private, no-store, max-age=0` dan `X-Content-Type-Options: nosniff` pada seluruh response `EvidenceController::show()`.
    - Untuk file `application/pdf`, sajikan dengan `Content-Disposition: attachment` (atau `Content-Security-Policy: default-src 'none'; sandbox`) agar konten aktif PDF tidak pernah dieksekusi _inline_ di origin aplikasi.
- [x] **1.4 Jadikan `/settings/profile` Read-Only (`routes/settings.php`, `app/Http/Controllers/Settings/ProfileController.php`, halaman Profil Svelte)**
    - Hapus/nonaktifkan `PATCH /settings/profile` (`ProfileController::update`) agar karyawan tidak dapat mengubah `name`/`email` sendiri di luar HR Master Data.
    - Pastikan halaman profil karyawan/admin (`office/Profil.svelte`, `sales/Profil.svelte`, `admin/Profil.svelte`) tampil _read-only_ dengan tautan ke ganti password (`/settings/security`).
    - Perbarui test terkait profil jika ada.
- [x] **1.5 Perbaikan `AuditLogger` & Model `AuditLog` (`app/Services/AuditLogger.php`, `app/Models/AuditLog.php`)**
    - Terapkan recursive canonical `ksort` untuk associative array di `AuditLogger::hashFor()` agar `verifyHash()` 100% konsisten di MySQL (kolom `JSON`) maupun SQLite.
    - Buat penyaringan kolom sensitif bersifat case-insensitive + pattern-based (`password`, `secret`, `token`, `cookie`, `authorization`, `remember_token`, `xsrf`, `csrf`) dan tegakkan di `AuditLog::booted()` (`static::creating`) sesuai PRD Lampiran 1.
    - Pastikan jika `audit_chain_state` kosong sementara `audit_logs` sudah memiliki baris, inisialisasi mengambil `last_hash` dari `AuditLog::latest('id')->value('row_hash')` bukan `null`.

### 1B. Critical/High Functional & Data Integrity Bugs (Non-MVP)

- [x] **1.6 Tutup Bypass Horizon 90 Hari di `LeaveController::store()` (`app/Http/Controllers/Leave/LeaveController.php`)**
    - Jangan memanggil `LeaveBalanceService::isEffectiveWorkDay()` (yang menulis ke `user_shift_schedules` via `resolveOrCreateSchedule()`) sebelum cek horizon 90 hari selesai.
    - Pastikan pengecekan H-3 (`isAtLeastThreeEffectiveWorkDaysAhead`) dan backdate H-2 (`findMinBackdateDate`) bersifat **read-only** (tidak menyisipkan baris `user_shift_schedules` ke DB saat validasi).
- [x] **1.7 Lengkapi Indikator Wajib Antrean HR `/admin/leaves` (`app/Http/Controllers/Admin/LeaveApprovalController.php`, `resources/js/pages/admin/Leaves.svelte`)**
    - Kirim & tampilkan:
        1. Badge peringatan keras `"Ada absen/kunjungan REJECTED pada tanggal ini"` untuk `SAKIT` susulan di tanggal yang memiliki absen/kunjungan `REJECTED`.
        2. Label `"Sakit (Susulan)"` / `"Izin (Susulan)"` beserta status hari itu (`ALPA`) untuk pengajuan backdate.
        3. Label soft-warning `CUTI > 2 hari/bulan` di antrean `/admin/leaves` sebelum HR menekan Approve.
- [x] **1.8 Panggil `recalculateLeaveRequestDays()` pada Mutasi Jadwal User/Pola (`app/Http/Controllers/Admin/MasterDataController.php`)**
    - Panggil `$this->balanceService->recalculateLeaveRequestDays($todayLocal, $lockedUser->id)` saat `updateUser()` mengubah `role`, `default_shift_pattern_id`, atau `office_location_id`.
    - Panggil `recalculateLeaveRequestDays()` untuk seluruh user aktif terdampak di `updateShiftPattern()`.
- [x] **1.9 Tutup Race Condition `ShiftScheduleGeneratorService::generateForUser()` (`app/Services/ShiftScheduleGeneratorService.php`)**
    - Bungkus pembacaan `user_shift_schedules` + `upsert` dalam `DB::transaction` dengan `lockForUpdate()` (lock baris user / jadwal tanggal target) agar tidak pernah menimpa baris `MANUAL_OVERRIDE` / Ganti Hari yang dibuat bersamaan.
    - Set `created_by => null` untuk baris `source = PATTERN` sesuai PRD US-001.
- [x] **1.10 Perbaiki 3 Bug High pada Ekspor File 1 Talenta (`app/Http/Controllers/Admin/ExportController.php`)**
    - Prioritas 5: Hanya ekspor sebagai Hadir (`H`) jika `in_array($log->clock_in_status, [AUTO_APPROVED, APPROVED], true)` — jangan ekspor `PENDING_REVIEW` sebagai `H`.
    - Prioritas 2 (`COLLECTIVE_LEAVE` dengan kehadiran sah utuh): Restorasi `Shift`, `Schedule In`, dan `Schedule Out` dari snapshot `attendance_logs` (`shift_id`, `schedule_start_time`, `schedule_end_time`), bukan `'dayoff'` / `'00:00'`.
    - Hari berjalan (`$dateStr === $todayLocal`): Jika waktu cabang sudah `>= effective_end_time` tanpa absensi sah, ekspor sebagai Alpa (`A`); jika rentang ekspor menyertakan `$todayLocal` yang jendelanya masih terbuka, sertakan peringatan pada response 409 warning modal.
- [x] **1.11 Perbaiki `correctAttendanceStatus()` (`app/Http/Controllers/Admin/HrDashboardController.php`)**
    - Tolak koreksi `phase = clock_out` (HTTP 409/422) jika baris `attendance_logs` tidak aktif (`is_active_attempt !== 1`) atau `clock_in_status === REJECTED`.
    - Hapus `clock_in_reject_reason` / `clock_out_reject_reason` menjadi `null` saat fase terkait dikoreksi ke `APPROVED` agar banner penolakan merah di `office/Riwayat.svelte` hilang.
- [x] **1.12 Verifikasi Fase 1**
    - Tambah/perbarui Pest Feature tests untuk seluruh poin 1.1–1.11.
    - Jalankan `vendor/bin/pint --dirty --format agent` dan `php artisan test --compact` (semua hijau).

---

## Fase 2 — PRD v10 Non-MVP Compliance, Concurrency & UI Polish (Medium/Low)

### 2A. Backend ESS, Saldo Cuti & Master Data

- [x] **2.1 Perbaiki `LeaveBalanceService::countCollectiveLeaveForUser()` & `recalculateLeaveRequestDays()` (`app/Services/LeaveBalanceService.php`)**
    - Hanya hitung `AttendanceLog` dengan `is_active_attempt = 1`, `clock_in_status = APPROVED`, `clock_out_status = APPROVED`, `clock_out_at IS NOT NULL` (hapus `AUTO_APPROVED`).
    - Ganti `whereBetween` datetime pada kolom `DATE` (`work_date`, `visit_date`) menjadi `whereDate` / `whereIn` tanggal ISO agar kompatibel penuh di SQLite & MySQL.
    - Di `recalculateLeaveRequestDays()`, deteksi jika `availableBalance()` menjadi negatif atau total `IZIN` bulanan melampaui 2 hari, kembalikan warning/metadata dan catat ke `audit_logs`.
- [x] **2.2 Perbaiki Validasi `DINAS_LUAR`, `hr_conflict_warning` & Audit Log Leave (`app/Http/Controllers/Leave/LeaveController.php`, `app/Http/Controllers/Admin/LeaveApprovalController.php`)**
    - Jalankan validasi `scheduled_start_time + 8 jam <= 23:59` untuk `DINAS_LUAR` termasuk ketika `total_days = 0.0` (akhir pekan/libur).
    - Hitung `hr_conflict_warning` per tanggal (hanya `day_value > 0`), bukan agregat seluruh rentang.
    - Pindahkan/ulangi pengecekan `rejectedAttendanceSet`/`rejectedVisitSet` untuk `IZIN` backdate di dalam `DB::transaction()` pasca `lockForUpdate()`.
    - Catat `$days->pluck('id')->all()` (bukan raw `$dayIds`) di `partialCancel()` audit log, dan gunakan status aktual (`APPROVED` vs `PARTIALLY_CANCELLED`) di `OVERRIDE_LIMIT` audit log.
- [x] **2.3 Perketat Validasi & Lock di `MasterDataController` (`app/Http/Controllers/Admin/MasterDataController.php`)**
    - `overrideSchedule()`: Wajibkan `shift_id` jika `is_day_off = false` untuk non-sales; tolak penugasan `shift_id` kantor untuk `EMPLOYEE_SALES`.
    - `updateUser()`: Validasi `default_shift_pattern_id` tidak boleh `null` untuk `EMPLOYEE_OFFICE`/`HR_ADMIN` meskipun `role` tidak dikirim di payload.
    - Guard pindah role ke `EMPLOYEE_SALES`: sertakan `LeaveStatus::PARTIALLY_CANCELLED` yang masih memiliki `leave_request_days` `APPROVED` untuk `leave_date >= todayLocal`.
    - `importLeaveBalancesCsv()`: Evaluasi masa kerja `< 1 tahun` untuk tahun historis (`$rowYear < $today->year`) terhadap akhir tahun `$rowYear` (`YYYY-12-31`), bukan `$today`.
    - `importOutletsCsv()`: Tolak kode outlet duplikat dalam satu batch CSV (selaras `importLeaveBalancesCsv`).
    - Bungkus soft-delete dependency checks (`deactivateLocation`, `deactivateShift`, `deactivateShiftPattern`, `updateLocation`, `updateShift`, `updateShiftPattern`) dalam `DB::transaction()` dengan `lockForUpdate()`.
    - Hilangkan N+1 query di `auditLogsIndex()` saat filter aktif & validasi format `date_from`/`date_to`.
- [x] **2.4 Perbaiki Session, Throttle & Middleware Edge Cases**
    - `EnsureSingleSession`: Refresh TTL `active_session:{userId}` saat cocok dengan sesi aktif agar tidak _fail-open_ akibat sliding session.
    - `SecurityController::update()`: Panggil `$request->session()->regenerate()` dan perbarui `active_session:{userId}` setelah ganti password.
    - `LoginThrottleService`: Pastikan TTL selalu terpasang pada Redis key saat increment (hindari key permanen tanpa TTL).
    - `EnsureUserIsActive`, `EnsurePasswordChanged`, `EnsureConsentAccepted`: Kembalikan HTTP 401/403 JSON untuk request `api/*` / `expectsJson()`.

### 2B. Backend HR Dashboard, Manual HR & Ekspor File 2 / File 3

- [x] **2.5 Perbaiki `HrDashboardController` (`app/Http/Controllers/Admin/HrDashboardController.php`)**
    - `MISSED_CLOCK_OUT`: Gunakan snapshot `schedule_end_time` + faktor `DINAS_LUAR` (`effective_end_time`) baik di `index()` maupun `reviewAttendance()`, dan hitung ulang `early_leave_minutes` jika HR mengisi jam pulang lebih awal.
    - `correctAttendanceStatus`: Saat edit jam, hitung `late_minutes`/`early_leave_minutes` memakai `leaveRequest->scheduled_start_time` untuk `DINAS_LUAR`, dan pertahankan `0` untuk hari non-efektif (`COLLECTIVE_LEAVE`/`OFF_DAY_ATTENDANCE` tanpa `DINAS_LUAR`).
    - `storeManualAttendance`: Isi seluruh kolom snapshot (`schedule_start_time`, `schedule_end_time`, `grace_period_minutes`, `auto_close_hours`, `office_lat`, `office_lng`, `office_radius_m`) serta `late_minutes`/`early_leave_minutes` untuk kantor; gunakan `$outlet->timezone` untuk parse jam sales; validasi `work_date >= join_date`.
    - Rekap harian: Tampilkan `'Alpa (Ada Pengajuan Pending)'` juga untuk tanggal `< todayLocal`; ikutkan `PENDING` `DINAS_LUAR` saat menghitung `effective_end_time` hari ini.
    - `bulk_eligible` pada visit: Set `false` jika `visit_status === IN_PROGRESS`.
- [x] **2.6 Perbaiki Ekspor File 2 & File 3 (`app/Http/Controllers/Admin/ExportController.php`)**
    - File 2 (`salesVisits`): Pastikan warning 409 mendeteksi visit `PENDING_REVIEW` meskipun di hari yang sama ada visit lain yang sudah `APPROVED`; gunakan `visit_date` (timezone cabang induk) untuk kolom `Date` sesuai FR-1.
    - File 3 (`auditInternal`): Tambahkan ringkasan rentang lapangan harian sales (`Visit Out terakhir - Visit In pertama`), tampilkan status `'Cuti Bersama'` & `'Cuti Bersama (Kehadiran Belum Sah)'`, dan pastikan percobaan `REJECTED` tetap terekspor saat ada percobaan ulang.

### 2C. Frontend Non-MVP Polish (`resources/js/pages/admin/*`, `office/Pengajuan.svelte`)

- [x] **2.7 `resources/js/pages/admin/MasterData.svelte`**
    - Perbaiki parser `csvOutletRows` agar men-skip baris header `code,name,address,latitude,longitude,radius_m,timezone`.
- [x] **2.8 `resources/js/pages/admin/Dashboard.svelte`**
    - Tambahkan dialog konfirmasi sebelum `runBulkApprove()` dan tampilkan error feedback jika non-2xx.
    - Disable checkbox Bulk Approve jika `item.review_locked` true (`IN_PROGRESS` / `DINAS_LUAR PENDING`).
    - Tambahkan opsi filter `LATE_PERMISSION` di filter anomali.
    - Ganti download File 3 dari `window.location.href` ke `fetch()` + penanganan pesan error validasi (422) yang sama dengan File 1/2.
    - Tampilkan info penginput & alasan pada badge `MANUAL_HR`, tautan cepat ke `/admin/leaves` pada `Belum Absen (Pending ...)`, dan sisa waktu absen ulang pada antrean hari ini.
- [x] **2.9 `resources/js/pages/admin/Leaves.svelte` & `resources/js/pages/office/Pengajuan.svelte`**
    - Tampilkan teks `'Berkas melewati retensi 12 bulan'` bila `type === 'SAKIT'` dan `attachment_url === null`.
    - Nonaktifkan checkbox tanggal masa lalu (`leave_date < today`) pada modal pembatalan parsial `admin/Leaves.svelte`.
    - Izinkan upload lampiran opsional (surat tugas) untuk `DINAS_LUAR` di `office/Pengajuan.svelte`.
- [x] **2.10 Verifikasi Akhir Fase 2**
    - Tambah/perbarui Pest tests untuk seluruh poin 2.1–2.6.
    - Jalankan:
        - `vendor/bin/pint --dirty --format agent`
        - `php artisan test --compact`
        - `npm run types:check`
        - `npm run lint:eslint`
        - `npm run build`
    - Pastikan semua hijau (0 errors, 0 failures) sebelum melaporkan selesai.
