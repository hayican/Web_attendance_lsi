# Design System: Hybrid Live Attendance (PT. LSI Brand Palette 60-30-10)

Acuan tunggal tampilan Web Attendance PT. LSI (Ladang Lima). Rute, payload, dan aturan bisnis mengikuti `docs/PRD.md` (PRD v13, 2 role: `EMPLOYEE` dan `HR_ADMIN`) serta `docs/api-contract.md`.

## 1. Arah & Identitas Brand
- **Produk:** absensi harian dan kunjungan toko karyawan PT. LSI (Ladang Lima) dengan verifikasi HR.
- **Role:** `EMPLOYEE` (mobile-first) dan `HR_ADMIN` (desktop-first dengan sidebar).
- **Sumber warna logo PT. LSI:** `#857769` (Warm Taupe), `#77b93f` (Leaf Green), `#00aaba` (LSI Teal), `#f49201` (LSI Amber).
- **Karakter:** tegas, bersih, konsisten dengan identitas perusahaan, mendukung Mode Terang dan Mode Gelap dengan kontras WCAG 2.1 AA (`>= 4.5:1`).
- **Momen utama:** (1) kartu status absen hari ini di layar `EMPLOYEE`; (2) ringkasan kehadiran, rekap harian, dan antrean verifikasi di dashboard `HR_ADMIN`.
- **Ciri khas:** titik status hidup (hijau, amber, merah) di samping jam server untuk status GPS, absensi, dan antrean HR.

## 2. Aturan Utama (60-30-10)
1. **60% Netral:** kanvas putih hangat (`#F7F6F4`) dan kartu putih (`#FFFFFF`) di Mode Terang; `#141210` dan `#1E1B18` di Mode Gelap. Tidak ada latar berwarna mencolok pada area konten.
2. **30% Struktur (`#857769` Warm Taupe -> `#5E5348` / `#3E3730`):** dipakai untuk Sidebar HR, Hero Card karyawan, dan badge netral/role agar 3 warna aksen cerah logo tidak saling bertabrakan.
3. **10% Aksen Semantik (1 warna = 1 makna):**
   - **Teal (`#007A87` light / `#00aaba` dark):** tombol utama (CTA), tab/nav aktif, focus ring, link, badge info/kunjungan toko.
   - **Green (`#4A7D1E` light / `#77b93f` dark):** Hadir, Disetujui, GPS dalam radius, notifikasi sukses.
   - **Amber (`#995800` light / `#f49201` dark):** Terlambat, Menunggu Review, luar radius, counter antrean HR, sorotan grafik.
   - **Danger (`#DC2626` light / `#F87171` dark, di luar logo):** Ditolak, Alpa, Hapus, Keluar, error GPS. Jangan pakai Amber untuk aksi destruktif.
4. Bahasa antarmuka hanya Bahasa Indonesia. Mendukung Mode Terang, Mode Gelap, dan ikuti Sistem.
5. Semua jarak kelipatan 4px. Elemen sejenis punya ukuran konsisten.
6. Bobot teks hanya 400 dan 500 (600 untuk penekanan langka). Hierarki dari ukuran dan warna.
7. Sentence case di seluruh antarmuka. Tidak ada ALL-CAPS, tidak ada tanda seru berlebihan, tidak ada sapaan generik.
8. Tidak ada gradasi antar-warna, glow, bayangan berwarna, atau `transition-all`. Gerak hanya transisi warna/transform bermakna.

## 3. Token Warna (`resources/css/app.css`)

Warna mentah logo (`#77b93f`, `#00aaba`, `#f49201`) memiliki kontras `< 4.5:1` terhadap putih `#FFFFFF`. Di Mode Terang, teks/tombol memakai shade AA di hue yang sama, sedangkan warna mentah dipakai untuk ikon, grafik, border aksen, dan Mode Gelap.

| Token | Mode Terang | Mode Gelap | Pemakaian |
|---|---|---|---|
| `--background` | `#F7F6F4` | `#141210` | Kanvas halaman |
| `--card` / `--popover` | `#FFFFFF` | `#1E1B18` | Kartu, popover, modal |
| `--muted` / `--accent` | `#F2F0ED` | `#292521` | Permukaan sekunder, hover, input |
| `--border` | `#E6E3DF` | `#332E2A` | Garis halus |
| `--foreground` | `#1C1917` | `#F5F3EF` | Teks utama |
| `--muted-foreground` | `#665F58` | `#A8A29E` | Teks sekunder |
| `--primary` | `#007A87` | `#00aaba` | CTA utama, tab/nav aktif, link |
| `--primary-foreground` | `#FFFFFF` | `#141210` | Teks di atas `--primary` (`5.08:1` / `6.64:1`) |
| `--secondary` | `#5E5348` | `#4A4138` | Hero Card, jangkar struktur Warm Taupe |
| `--sidebar-background` | `#5E5348` | `#3E3730` | Panel sidebar HR (`7.48:1` vs putih) |
| `--sidebar-accent` | `#73665A` | `#524840` | Icon rail dan hover sidebar HR |
| `--sidebar-border` | `#857769` | `#63584E` | Pemisah sidebar (logo Taupe asli) |
| `--sidebar-primary-foreground` | `#007A87` | `#00aaba` | Teks item sidebar aktif |
| `--ring` | `#00aaba` | `#00aaba` | Focus ring aksesibilitas |
| `--success` / `--notif-success` | `#4A7D1E` | `#77b93f` / `#4A7D1E` | Hadir, Disetujui, GPS valid |
| `--warning` | `#995800` | `#f49201` | Terlambat, Menunggu Review, luar radius |
| `--highlight` | `#f49201` | `#f49201` | Penanda grafik, bar aktif, counter HR |
| `--danger` / `--destructive` | `#DC2626` | `#F87171` / `#DC2626` | Ditolak, Alpa, aksi destruktif |

### Pasangan Badge Semantik (Mode Terang)
- **Netral / Role:** bg `#F2F0ED`, teks `#5E5348` (`6.58:1`)
- **Info / Kunjungan:** bg `#E6F6F8`, teks `#006E7A` (`5.38:1`)
- **Sukses / Hadir:** bg `#F1F8EA`, teks `#4A7D1E` (`4.56:1`)
- **Peringatan / Pending:** bg `#FEF4E6`, teks `#995800` (`5.15:1`)
- **Bahaya / Ditolak:** bg `#FEF2F2`, teks `#DC2626`

### Tipografi
- **Onest** untuk seluruh antarmuka (Google Fonts, bobot 400, 500, 600).
- Angka (jam, jarak, persen, jumlah) memakai `tabular-nums`.
- Skala: jam server 40/44, judul halaman 24/32, judul kartu 16/24, isi 14/20, keterangan 12/16. Bobot 500 untuk judul, 400 untuk isi.
- Tidak ada italic untuk penekanan.

### Bentuk & Ukuran
- Radius bertingkat: kontrol 10px, kartu 16px, panel/sheet 20px.
- Bayangan: netral, tipis (`0 1px 2px rgb(28 25 23 / 0.06)`), hanya pada elemen melayang (bottom bar, popover).
- Jarak: padding kartu 16px (HP) dan 20–24px (desktop), jarak antar kartu 16px.
- Target sentuh minimal 44–48px, tombol aksi utama 56px.

## 4. Komponen
| Komponen | Spesifikasi |
|---|---|
| **Hero Card absen** | Satu-satunya blok solid Warm Taupe (`#5E5348` light / `#3E3730` dark) di layar `EMPLOYEE`. Berisi konteks hari ini, shift, status, dan tombol aksi utama. |
| **Titik status** | 8px, hijau/amber/merah, di samping jam server dan status. Berdenyut hanya saat sesi GPS aktif. |
| **Tombol utama** | Latar `--primary`, teks `--primary-foreground`, radius 10px, tinggi 56px di HP. Terkunci: `--muted` dengan alasan teks di bawahnya. |
| **Tombol sekunder** | Outline `--border`, teks `--foreground`. |
| **Badge status** | Pill kecil, latar lembut, titik status + teks. Satu komponen untuk `AUTO_APPROVED`, `PENDING_REVIEW`, `APPROVED`, `REJECTED`. |
| **Grafik** | Series memakai `--chart-1` (`#00aaba`), `--chart-2` (`#77b93f`), `--chart-3` (`#f49201`), `--chart-4` (`#857769`). |
| **Chip toko** | Pill horizontal yang bisa digeser, untuk 5 toko terakhir pada tab Kunjungan. |
| **Stepper** | 3 langkah (GPS, Kamera, Kirim). Langkah aktif `--primary`. |
| **Tabel HR** | Header sticky sentence-case, baris 48px, filter pill di atas, badge anomali berwarna semantik. |
| **Form** | Label di atas input, input 48px, pesan error `--danger` di bawah. Kolom alasan wajib diberi tanda jelas. |

## 5. Layout

### Karyawan (`EMPLOYEE` — `EmployeeLayout`)
- Satu kolom, lebar maks 512px di tengah.
- Header: logo, nama cabang, lonceng notifikasi. Tanpa garis bawah.
- Bottom bar membulat dengan tab aktif solid `--primary`:
  - **Absen** (termasuk tab Kunjungan terintegrasi saat karyawan melakukan kunjungan toko), **Riwayat**, **Pengajuan**, **Profil**.

### HR (`HR_ADMIN` — `AppSidebar`)
- Sidebar Warm Taupe dua nada (`--sidebar-accent` icon rail + `--sidebar-background` label panel), lebar 240–280px, item aktif menyatu ke `--background` dengan teks `--sidebar-primary-foreground`. Logo di dalam chip putih agar terbaca.
- Konten di kartu inset. Bagian menu: **Monitoring**, **Master Data**, **Pribadi & Audit**.
- Dashboard: satu grafik utama paling besar, daftar peringkat dengan bar tipis, kartu KPI berisi label, angka, dan pembanding.

## 6. Spesifikasi per Halaman
| Halaman | Isi utama | Elemen wajib PRD v13 |
|---|---|---|
| Login | Logo, NIK/email, password | Pesan kunci akun, lupa password lewat HR |
| Ganti password & PDP | Ganti password dulu, lalu persetujuan PDP | Setuju/Tolak, logout saat Tolak |
| Absen & Kunjungan (`EMPLOYEE`) | Hero Card, jam server, jarak & akurasi GPS, Clock-In/Out, tab Kunjungan (chip toko terakhir, toko terdekat, Visit In/Out) | Token GPS & kamera, Muat Ulang GPS, alasan wajib, terkunci saat Cuti/Izin/Sakit, pengajuan toko NOO, multi-kategori aktivitas & catatan Visit Out |
| Riwayat | Ringkasan kehadiran, timeline harian & kunjungan | Badge status fase masuk, pulang, dan kunjungan |
| Pengajuan | Sisa cuti, pengajuan Cuti/Izin/Sakit & koreksi absensi, daftar riwayat | Lampiran wajib untuk Sakit, status parsial |
| Profil & Pengaturan | Hero Card, Informasi akun (read-only), Keamanan, Tampilan (Terang/Gelap/Sistem), Perizinan (GPS/Kamera/UU PDP), Keluar | |
| Dashboard HR | Ringkasan kehadiran, peringkat keterlambatan, antrean verifikasi | Filter cabang dan tanggal |
| Rekap & Verifikasi HR | Foto masuk vs referensi, peta & jarak, badge status | Setujui/Tolak dengan alasan, anti-self-approve |
| Master Data, Ekspor, Audit | Tabel dan form dalam kartu | Ekspor laporan, jejak audit read-only |

## 7. Catatan Teknis
- Token dikelola terpusat di `resources/css/app.css` (`:root`, `.dark`, dan `@theme inline`).
- Font **Onest** dimuat lewat Google Fonts di `resources/views/app.blade.php`.
- Hindari hex hardcoded di komponen `.svelte`; gunakan token semantik (`bg-primary`, `bg-secondary`, `bg-sidebar`, `text-success`, `text-warning`, `text-danger`, `bg-muted`, `border-border`).
- Logo asli: `public/images/logo-ladang-lima.svg`.
