# Task Breakdown — Sprint 1: Production Hardening & Security (Must Fix #1–#10 & Should Fix #11–#17)

Acuan: `docs/api-contract.md` (Bagian 6), temuan audit read-only penuh (Must fix #1–#10 & Should fix #11–#17).
Semua pekerjaan dibagi ke 3 slice tanpa tumpang tindih file agar dapat dikerjakan paralel lalu diverifikasi menyeluruh.

---

## `[BACKEND — Slice A]` Auth, Security, Admin MasterData, HR Dashboard, Export & Docker

**Scope File (eksklusif):**

- `app/Models/Holiday.php`
- `database/seeders/DatabaseSeeder.php`
- `routes/settings.php`
- `app/Http/Middleware/EnsureSingleSession.php`
- `app/Services/CsvSanitizer.php`
- `app/Http/Controllers/Admin/MasterDataController.php`
- `app/Http/Controllers/Admin/HrDashboardController.php`
- `app/Http/Controllers/Admin/ExportController.php`
- `app/Http/Controllers/Admin/LeaveApprovalController.php`
- `docker/php/Dockerfile`, `docker-compose.yml`, `docker/nginx/default.conf`
- Test terkait: `tests/Feature/Admin/**`, `tests/Feature/Auth/LsiAuthTest.php`, `tests/Feature/Settings/ProfileUpdateTest.php`, `tests/Feature/Export/**`, `tests/Feature/Leave/LeaveApprovalTest.php` (atau file test admin/export yang ada)

**Daftar Perbaikan:**

1. **#1 User baru HR tidak terkunci `verified`:** Di `MasterDataController::storeUser()` dan `DatabaseSeeder.php`, set `email_verified_at` via `forceFill(['email_verified_at' => now('UTC')])->save()` (JANGAN masukkan `email_verified_at` ke `#[Fillable]` agar tetap aman dari mass-assignment).
2. **#3 `holidays.location_scope_id`:** Di `Holiday::booted()`, tambahkan `static::saving(fn (Holiday $h) => $h->location_scope_id = $h->location_id ?? 0);` dan cast `'location_scope_id' => 'integer'`.
3. **#6 Session revocation & `/settings/*` middleware:**
    - `MasterDataController::resetPassword()`: rotasi `remember_token`, hapus baris `sessions` user saat driver database, dan set `Cache::put(EnsureSingleSession::key($user->id), 'revoked:'.Str::uuid(), now()->addMinutes((int) config('session.lifetime', 120)))`.
    - `routes/settings.php`: pasang `['auth', 'verified', 'active', 'password.changed', 'consent']` untuk `/settings`, `/settings/profile` (`GET`/`PATCH`), dan `/settings/appearance`; sisakan hanya `/settings/security` dan `PUT /settings/password` pada `['auth', 'verified', 'active']`.
4. **#7 Race condition di `LeaveApprovalController` & `MasterDataController`:**
    - `LeaveApprovalController::approve()`, `reject()`, `partialCancel()`: pindahkan guard status ke dalam `DB::transaction()` setelah `LeaveRequest::whereKey($leaveRequest->id)->lockForUpdate()->firstOrFail()`, kunci `LeaveBalance` dengan `lockForUpdate()`; pada `partialCancel()`, tolak pembatalan hari `DINAS_LUAR` yang punya `AttendanceLog` aktif; pada `checkExceedsMonthlyLimit()` filter `status = PENDING`; perbaiki `hasHrConflict()` dengan hitung per tanggal (`leave_date`).
    - `MasterDataController::updateUser()`: pindahkan guard minimal 2 HR Admin aktif ke dalam `DB::transaction()` dengan `lockForUpdate()`.
    - `MasterDataController::overrideSchedule()` & `cancelScheduleOverride()`: bungkus pengecekan & penulisan di `DB::transaction()` dengan `lockForUpdate()`.
5. **#9 Docker & Nginx:**
    - `docker/php/Dockerfile` & `docker-compose.yml`: selaraskan user container `app`, `queue`, dan `scheduler` (`www-data`) agar kepemilikan file `storage/logs` & volume private konsisten; tambahkan `command: ["--log-bin-trust-function-creators=1"]` di service `mysql`.
    - `docker/nginx/default.conf`: tambahkan `server_tokens off;`, `always` pada `add_header`, dan `try_files $uri =404;` pada `location ~ \.php$`.
6. **#10 `CsvSanitizer` & `ExportController`:**
    - `CsvSanitizer::sanitizeCell()`: hapus dead check `"\t"`/`"\r"` setelah `trim()` (cek karakter kontrol sebelum trim bila diperlukan), kecualikan literal `'-'` dan pola angka/koordinat `/^-?\d+(?:\.\d+)?(?:,-?\d+(?:\.\d+)?)?$/` agar koordinat Indonesia `-6.2088,106.8456` tidak rusak.
    - `ExportController::officeAttendance()`: tambahkan fallback `defaultShiftPattern` saat `UserShiftSchedule` tidak ada; batasi cek pending leave ke role `EMPLOYEE_OFFICE` & `HR_ADMIN`.
    - `ExportController::salesVisits()`: gunakan `isEligibleForAnnualLeave()` untuk `CB`/`CBU`, scope query `SalesVisit` ke `$salesUserIds`, jangan hitung ganda kunjungan `IN_PROGRESS` di `$pendingReviewCount`.
    - `ExportController::streamCsv()`: hapus pemanggilan `sanitizeRows()` kedua yang duplikat.
7. **#12 Review & `bulkApprove` guards (`HrDashboardController`):**
    - `bulkApprove()`: tambahkan `'max:100'` pada `items` dan lewati kunjungan dengan `visit_status` `IN_PROGRESS` atau `CANCELLED`.
    - `reviewAttendance()` & `reviewVisit()`: jalankan dalam `DB::transaction()` dengan `lockForUpdate()`, pastikan status target adalah `PENDING_REVIEW` (dan kunjungan bukan `CANCELLED`), validasi `$outAt->greaterThan($salesVisit->visit_in_at)` agar durasi tidak negatif, serta ikut tolak `clock_out` jika `clock_in` ditolak.
    - `correctAttendanceStatus()` & `storeManualAttendance()`: bungkus pengecekan, penyimpanan, dan `$this->audit->log()` dalam satu transaksi dengan lock.
8. **#14 Single-session JSON `401`:** `EnsureSingleSession`: jika `$request->expectsJson() || $request->is('api/*')`, kembalikan `response()->json(['message' => '...'], 401)` setelah logout & invalidasi sesi.
9. **#15 Batch limits & preload (`MasterDataController`):** Tambahkan `'max:500'` pada `rows` di `importLeaveBalancesCsv()` dan `importOutletsCsv()`, preload users/locations dengan `whereIn`, pakai timezone `Asia/Jakarta` di `storeUser()`/`updateUser()`/`assertShiftUnused()`, dan pastikan `verifyNooOutlet()` hanya memproses outlet `PENDING_VERIFICATION`.
10. **#17 Validasi ketat Admin:**
    - `MasterDataController`: `date_format:H:i,H:i:s` untuk `start_time`/`end_time`; `Rule::exists(...)->where(...)` untuk lokasi `OFFICE`/`ACTIVE`, `ShiftPattern` aktif, `Shift` aktif.
    - `HrDashboardController`: validasi `?date=` (`Y-m-d` fallback ke `todayLocal`), validasi user/outlet/shift/kategori aktif di `storeManualAttendance()`, hitung `attempt_no = max(attempt_no) + 1`.

---

## `[BACKEND — Slice B]` Attendance, Sales Visit, Leave, Core Services & Scheduled Commands

**Scope File (eksklusif):**

- `app/Http/Controllers/Attendance/OfficeAttendanceController.php`
- `app/Http/Controllers/Attendance/SalesVisitController.php`
- `app/Http/Controllers/Leave/LeaveController.php`
- `app/Services/ImageEvidenceService.php`
- `app/Services/TokenGuardService.php`
- `app/Services/GeoLocationService.php`
- `app/Services/ScheduleResolverService.php`
- `app/Services/ShiftScheduleGeneratorService.php`
- `app/Services/LeaveBalanceService.php`
- `app/Services/AttendanceHelperService.php`
- `app/Services/AntiFraudService.php`
- `app/Console/Commands/CloseMissedAttendanceCommand.php`
- `app/Console/Commands/PruneRetentionCommand.php`
- `app/Console/Commands/PruneOrphanFilesCommand.php`
- `app/Console/Commands/GenerateShiftSchedulesCommand.php`
- `app/Console/Commands/AnnualLeaveMaintenanceCommand.php`
- Test terkait: `tests/Feature/Attendance/**`, `tests/Feature/Leave/EssLeaveTest.php`, `tests/Feature/Console/ScheduledCommandsTest.php`, `tests/Feature/Security/TokenAndEvidenceTest.php`

**Daftar Perbaikan:**

1. **#4 DoS backdate & N+1 di `LeaveController::store()`:**
    - Batasi rentang `start_date` ke `end_date` maksimal 90 hari (dan tolak `start_date` yang lebih tua dari batas wajar, mis. `start_date->diffInDays($endDate) > 90` atau `start_date < $todayLocal->subDays(90)` untuk `SAKIT`/`IZIN`) sebelum loop.
    - Preload `UserShiftSchedule`, `LeaveRequestDay`, `AttendanceLog`, `SalesVisit`, dan `Holiday` memakai `whereBetween` sebelum loop.
2. **#5 Image decompression bomb & unchecked write (`ImageEvidenceService`):**
    - Di `assertValidImage()`, baca `@getimagesize($realPath)` dan tolak bila invalid atau `$w * $h > 25_000_000` atau `max($w, $h) > 6000` sebelum `decodePath()`.
    - Cek nilai balik `Storage::disk('local')->put()` dan `putFileAs()`; lempar `RuntimeException` bila `false`.
3. **#7 Race conditions di Attendance, SalesVisit, Leave, & Helpers:**
    - `OfficeAttendanceController::clockIn()` & `clockOut()`: kunci `User` / `AttendanceLog` dengan `lockForUpdate()` di dalam `DB::transaction()`, re-cek `hasApprovedTimeOff`, `activeExists`, `lastRejected`, `clock_out_at === null && clock_out_status === null && is_active_attempt === 1 && clock_in_status !== REJECTED`, tangkap `QueryException` `'23000'` untuk replay `clock_out_idempotency_key`.
    - `SalesVisitController::storeNoo()`, `visitIn()`, `cancelVisitIn()`, `visitOut()`: kunci `User` / `SalesVisit` dengan `lockForUpdate()` di dalam `DB::transaction()`, re-cek kuota 5 NOO/hari, `hasApprovedTimeOff`, `visit_status === IN_PROGRESS`, kuota 3 batal/hari, tangkap `QueryException` `'23000'` untuk replay `visit_out_idempotency_key`. Escape wildcard `%`/`_`/`\` pada `LIKE` di `searchOutlets()` dan tambah `limit(30)` / bounding box di `storeNoo()`.
    - `LeaveController::store()` & `cancelOwn()`: kunci `User` & `LeaveBalance` / `LeaveRequest` dengan `lockForUpdate()` di dalam `DB::transaction()`; hapus `$attachmentPath` jika transaksi gagal (`catch Throwable`).
    - `ScheduleResolverService::resolveOrCreateSchedule()`: tangkap `QueryException` `'23000'` dan query ulang `first()`.
    - `AttendanceHelperService::cancelPendingLeaveDayOnPresence()`: kunci `LeaveRequest`, `LeaveRequestDay`, dan `LeaveBalance`; tutup header jika tidak ada lagi hari `day_value > 0` yang masih `PENDING`/`APPROVED` (ikut batalkan baris `day_value = 0` sisa).
    - `LeaveBalanceService`: tangani race `'23000'` di `ensureBalanceForYear()`; kunci `LeaveBalance` dalam `DB::transaction()` di `recalculateLeaveRequestDays()`.
4. **#8 `DINAS_LUAR` shift `start_time` & clamp 23:59:59:**
    - `LeaveController.php:278`: ubah `->with('shift:id,end_time')` menjadi `->with('shift:id,start_time,end_time')`, serta samakan `buildCalendarContext()` memakai `$user->default_shift_pattern_id === null`.
    - `ScheduleResolverService::effectiveEndTime()`: jepit hasil maksimal `23:59:59` di `$workDate`.
5. **#11 `TokenGuardService`:**
    - Scope cache key dengan `userId` (`"{$prefix}:{$userId}:{$token}"`) agar user lain tidak bisa menghapus token user A, dan gunakan `Cache::lock("consume:{$prefix}:{$userId}:{$token}", 5)` saat konsumsi atomik (tetap kompatibel dengan `TokenAndEvidenceTest` — perbarui test hanya bila test mengasumsikan bug penghapusan lintas-user).
6. **#13 Notes validation & `LOW_ACCURACY` & `EARLY_LEAVE`:**
    - `OfficeAttendanceController::clockIn()`: hapus `! $isInsideOfficeRadius &&` dari `$requiresClockInNotes`.
    - `OfficeAttendanceController::clockOut()`: gunakan `max(1, (int) ceil($nowLocal->diffInSeconds($effectiveEnd) / 60))` untuk `EARLY_LEAVE`, samakan kondisi `(! $isDayOff || $dinasLuar !== null)`, dan gunakan `$log->location` saat mengecek hari kerja/libur cabang.
    - `GeoLocationService::evaluate()`: pisahkan evaluasi jarak dan akurasi (atau pastikan `LOW_ACCURACY` `> 100m` terdeteksi meski `radius_m <= 100`; cek test eksisting agar ekspektasi flag tetap konsisten).
7. **#15 N+1 `ShiftScheduleGeneratorService` & `LeaveBalanceService`:**
    - `ShiftScheduleGeneratorService::generateForUser()`: 1 query `whereBetween` + bulk `upsert()` baris non-`MANUAL_OVERRIDE`.
    - `LeaveBalanceService::syncCollectiveLeaveForYear()`: preload `Holiday` (COLLECTIVE_LEAVE tahun itu) dan `LeaveBalance` per user sebelum loop.
8. **#16 Scheduled Commands & `AntiFraudService`:**
    - `CloseMissedAttendanceCommand`: `chunkById(200)`, transaksi + `lockForUpdate()` per baris, samakan batas `23:59:59`, utamakan snapshot `schedule_end_time`.
    - `PruneRetentionCommand`: `chunkById(200)`, tambah `orWhereNotNull('clock_out_lat')->orWhereNotNull('clock_out_ip')` (dan kolom `lng`), cek hasil `$disk->delete($path)` sebelum nulling DB.
    - `PruneOrphanFilesCommand`: `whereNotNull` + `cursor()`, `try/catch (UnableToRetrieveMetadata)` pada `lastModified()`.
    - `GenerateShiftSchedulesCommand` & `AnnualLeaveMaintenanceCommand`: `with('officeLocation')->chunkById(100, ...)`, hitung `$today` sesuai timezone cabang masing-masing user di `AnnualLeaveMaintenanceCommand`.
    - `AntiFraudService`: `detectImpossibleTravel()` cek jendela 12–24 jam UTC lintas tengah malam; `detectAndMarkSharedDevice()` gunakan jendela UTC + `lockForUpdate()`; kecualikan `VisitStatus::CANCELLED` di `detectRepeatedCoords`/`detectConstantAccuracy`.

---

## `[FRONTEND — Slice C]` XSS Peta Verifikasi, Kamera Selfie, GPS/Session Error & Theme Guard

**Scope File (eksklusif):**

- `resources/js/components/VerificationMap.svelte`
- `resources/js/pages/admin/Dashboard.svelte`
- `resources/js/components/LiveCameraCapture.svelte`
- `resources/js/lib/imageCompressor.ts`
- `resources/js/lib/gpsClient.ts`
- `resources/js/lib/theme.svelte.ts`

**Daftar Perbaikan:**

1. **#2 Stored XSS + viewport `VerificationMap.svelte` & `Dashboard.svelte`:**
    - Ganti `.bindPopup(label)` menjadi DOM node dengan `textContent` (`const el = document.createElement('span'); el.textContent = label; marker.bindPopup(el);`).
    - Jika `userLat !== null && userLng !== null`, panggil `map.fitBounds([[targetLat, targetLng], [userLat, userLng]], { padding: [32, 32], maxZoom: 17 })` agar posisi di luar radius tetap terlihat.
    - Panggil `requestAnimationFrame(() => map?.invalidateSize())` saat mount dalam modal.
    - Di `Dashboard.svelte`, bungkus `<VerificationMap ... />` dengan `{#key ...}` berdasarkan ID/koordinat review aktif agar perubahan item selalu memperbarui peta.
2. **#14 `LiveCameraCapture.svelte` & `imageCompressor.ts`:**
    - Tambahkan state `isVideoReady` (`onloadeddata`/`oncanplay`, verifikasi `videoEl.readyState >= 2 && videoEl.videoWidth > 0`) dan nonaktifkan tombol `"Ambil Foto Selfie"` sampai video benar-benar siap.
    - Di `startCamera()`: cegah pemanggilan ganda paralel, hentikan `stream` lama sebelum `getUserMedia()`, dan bersihkan `cameraToken` di blok `catch`.
    - Di `imageCompressor.ts`: bila hasil di `quality === 0.3` masih `> 300 * 1024` byte, perkecil dimensi secara bertahap (mis. skala 0.75× hingga <= 300 KB atau sisi minimum 320 px); di `LiveCameraCapture.svelte`, tampilkan label yang akurat saat `>= 300 KB` (jangan cetak `(< 300 KB)` di cabang peringatan).
3. **#14 `gpsClient.ts`:**
    - Bungkus `decodeURIComponent` di `readXsrfToken()` dengan `try/catch` (return `''` bila cookie rusak).
    - Pisahkan `try/catch` untuk `issueGpsSessionToken()` dari blok `getCurrentPosition()`: bila server mengembalikan `401`/`419` (sesi berakhir / CSRF), laporkan pesan sesi berakhir yang jelas (bukan `"Pastikan GPS aktif"`); bila `5xx`/jaringan, laporkan error koneksi server. Pastikan seluruh pemanggil `requestFreshGps()` tetap kompatibel dengan tipe kembaliannya.
4. **Guard `localStorage` di `theme.svelte.ts`:**
    - Bungkus `localStorage.setItem` / `localStorage.getItem` dengan `try/catch` agar WebView ketat tidak membatalkan inisialisasi `initializeFlashToast()` di `app.ts`.
