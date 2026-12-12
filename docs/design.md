# Design System: Hybrid Live Attendance (Arah A, revisi unslop)

Acuan tunggal untuk tampilan. Rute, payload, dan aturan bisnis mengikuti `docs/PRD.md` (PRD v13, 2 role: `EMPLOYEE` dan `HR_ADMIN`) dan `docs/api-contract.md`.

## 1. Arah
- **Produk:** absensi dan kunjungan toko karyawan PT. LSI (Ladang Lima), pabrik makanan singkong. HR memverifikasi.
- **Role:** `EMPLOYEE` (mobile-first) dan `HR_ADMIN` (desktop-first dengan sidebar).
- **Karakter:** tegas, jujur, sedikit hangat.
- **Dunia:** pabrik dan gudang singkong (karung goni, tepung, tanah, lembar timbang). Warnanya muncul di aksen dan data, bukan di permukaan.
- **Momen yang kaya:** (1) kartu status absen hari ini di layar `EMPLOYEE`; (2) donut dan bar kehadiran di dashboard `HR_ADMIN`.
- **Ciri khas:** satu titik status hidup (hijau, kuning, merah) di samping jam server. Dipakai konsisten untuk status GPS, absen, dan antrean HR.

## 2. Aturan
1. Permukaan netral: kanvas putih susu, kartu putih murni di mode terang; warm charcoal bertingkat (`#161514` kanvas, `#201E1C` kartu/popover, `#2B2825` muted/secondary, `#3B3631` border) di mode gelap. Tidak ada krem atau coklat di latar konten.
2. Satu aksen (coklat singkong `#8B5A2B`) untuk aksi utama, item aktif, dan data penting. Pengecualian yang disengaja: sidebar HR berwarna coklat penuh, sesuai referensi.
3. Karyawan (`EMPLOYEE`) mobile-first, HR (`HR_ADMIN`) desktop-first. Bahasa antarmuka hanya Bahasa Indonesia. Mendukung mode terang, gelap, dan sistem.
4. Semua jarak kelipatan 4px. Elemen sejenis punya ukuran sama.
5. Bobot teks hanya 400 dan 500 (600 untuk penekanan langka). Hierarki dari ukuran dan warna.
6. Sentence case. Tidak ada huruf kapital semua, tidak ada tanda seru, tidak ada judul sapaan ("Hello ..."). Judul menyebut konteks, misalnya "Rabu, 3 Desember".
7. Tanpa warna biru. Tanpa gradasi antar-warna, glow, atau bayangan berwarna.
8. Gerak hanya yang menjelaskan sesuatu. Transisi warna dan transform, tidak ada `transition-all`, tidak ada loop kecuali penanda live.

## 3. Token

### Warna
| Token | Nilai | Pemakaian |
|---|---|---|
| `--background` | `#F7F7F5` | Kanvas halaman (putih susu) |
| `--card` | `#FFFFFF` | Kartu, popover |
| `--muted` | `#F0EFEC` | Permukaan sekunder, hover, area input |
| `--border` | `#E8E7E4` | Garis halus |
| `--foreground` | `#1C1917` | Teks utama |
| `--muted-foreground` | `#6B6762` | Teks sekunder |
| `--primary` | `#8B5A2B` | Aksen: tombol utama, item aktif, donut, sidebar HR |
| `--primary-deep` | `#4E2E17` | Teks di atas permukaan terang saat butuh kontras, hover tombol |
| `--highlight` | `#E0A44A` | Satu sorotan data (bar bulan berjalan, penanda "sekarang") |
| `--success` | `#2FA36B` | AUTO_APPROVED, APPROVED, hadir |
| `--warning` | `#E8A317` | PENDING_REVIEW, terlambat |
| `--danger` | `#D64545` | REJECTED, alpa, error |

Teks pada tombol coklat memakai `--primary-foreground` (putih di mode terang, `#1A1510` di atas `#D4965A` pada mode gelap, kontras di atas 4.5:1). Badge status memakai latar lembut dari warna status dengan teks versi tua di mode terang dan teks pastel terang (`-300`/`-400`) di mode gelap, bukan teks putih di atas kuning.

### Kalibrasi Mode Gelap (`.dark` di `resources/css/app.css`)
| Token | Nilai | Pemakaian & Kontras |
|---|---|---|
| `--background` | `#161514` | Kanvas utama warm charcoal (tidak pekat `#000`) |
| `--card`, `--popover` | `#201E1C` | Elevasi kartu dan popover di atas kanvas |
| `--muted`, `--secondary`, `--accent` | `#2B2825` | Permukaan sekunder, hover baris, pill netral |
| `--border` / `--input` | `#3B3631` / `#453F39` | Garis pemisah & bingkai input yang terbaca lembut |
| `--foreground`, `--card-foreground` | `#F2EFEA` | Teks utama lembut (>14:1 di atas kartu, tidak silau `#FFF`) |
| `--muted-foreground` | `#B5AFA6` | Teks sekunder (≥6:1 di atas kartu dan muted) |
| `--primary` / `--primary-foreground` | `#D4965A` / `#1A1510` | Warm caramel untuk `text-primary`, ikon, link (≥6.5:1 di atas kartu) & tombol (7.0:1) |
| `--destructive` / `--destructive-foreground` | `#F87171` / `#1A1111` | Aksi & teks destructive terbaca jelas di atas kartu gelap |
| `--sidebar` / `--sidebar-accent` | `#4E3118` / `#633F20` | Sidebar cassava gelap hangat dengan teks `#F2EFEA` |
| `--success` / `--warning` / `--danger` | `#34D399` / `#FBBF24` / `#F87171` | Indikator status & angka KPI berkonstanta tinggi |
| `--notif-success` / `--notif-error` | `#15803D` / `#C93B3B` | Lencana notifikasi dengan ikon putih & border `#2E8555` / `#B93838` |

Kartu hero berlatar coklat penuh (`bg-primary` pada status absen, riwayat, pengajuan, panel login) menggunakan `dark:bg-[#5C3A1B]` agar teks putih dan lencana status di atasnya tetap kontras tinggi di mode gelap.

### Tipografi
- **Onest** untuk seluruh antarmuka (Google Fonts, bobot 400, 500, 600).
- Angka (jam, jarak, persen, jumlah) memakai `tabular-nums` dan satu format di seluruh layar.
- Skala: jam server 40/44, judul halaman 24/32, judul kartu 16/24, isi 14/20, keterangan 12/16. Bobot 500 untuk judul, 400 untuk isi.
- Tidak ada italic untuk penekanan.

### Bentuk
- Radius bertingkat: kontrol 10px, kartu 16px, panel dan sheet 20px. Radius dalam = radius luar dikurangi padding (minimal 4px).
- Bayangan: netral, kecil (`0 1px 2px rgb(28 25 23 / 0.06)`), hanya pada elemen yang melayang (bottom bar, popover).
- Jarak: padding kartu 16 (HP) dan 20–24 (desktop), jarak antar kartu 16, tepi halaman 16 (HP) dan 24–32 (desktop).
- Target sentuh minimal 48px, tombol aksi utama 56px.

## 4. Komponen
| Komponen | Spesifikasi |
|---|---|
| **Kartu status absen** | Momen utama layar `EMPLOYEE`: satu-satunya blok berwarna penuh (coklat). Berisi konteks hari ini, shift, status, dan satu aksi utama. |
| **Titik status** | 8px, hijau/kuning/merah, di samping jam server dan status. Berdenyut hanya saat sesi GPS benar-benar aktif. |
| **Tombol utama** | Latar `--primary`, teks putih, radius 10px, tinggi 56px di HP. Terkunci: abu netral dengan alasan teks di bawahnya. |
| **Tombol sekunder** | Outline `--border`, teks `--foreground`. |
| **Badge status** | Pill kecil, latar lembut, titik status + teks. Satu komponen untuk AUTO_APPROVED, PENDING_REVIEW, APPROVED, REJECTED. |
| **Donut** | Satu warna aksen di atas jalur netral, angka di tengah. Dipakai untuk kehadiran, jarak, akurasi GPS, sisa cuti. |
| **Bar chart** | Batang abu netral, batang yang penting `--primary`, bulan berjalan `--highlight`. Label muted. |
| **Timeline** | Garis halus, penanda "sekarang" `--highlight`. |
| **Chip toko** | Pill horizontal yang bisa digeser, untuk 5 toko terakhir di tab Kunjungan. |
| **Stepper** | 3 langkah (GPS, Kamera, Kirim). Langkah aktif `--primary`. |
| **Tabel HR** | Header sticky, baris 48px, filter pill di atas, chip anomali berwarna status. |
| **Form** | Label di atas input, input 48px, pesan error `--danger` di bawah. Kolom alasan wajib diberi tanda jelas. |

## 5. Layout

### Karyawan (`EMPLOYEE` — `EmployeeLayout`)
- Satu kolom, lebar maks 512px di tengah.
- Header: logo, nama cabang, lonceng notifikasi. Tanpa garis bawah.
- Bottom bar membulat dengan tab aktif solid `--primary`:
  - **Absen** (termasuk tab Kunjungan terintegrasi saat kunjungan toko), **Riwayat**, **Pengajuan**, **Profil**.

### HR (`HR_ADMIN` — `AppSidebar`)
- Sidebar coklat penuh (`--primary`), lebar 240–280, item aktif putih. Logo di dalam chip putih agar terbaca.
- Konten di kartu inset. Bagian menu: Monitoring, Master Data, Pribadi & Audit.
- Dashboard: satu grafik utama paling besar, daftar peringkat dengan bar tipis di sisinya, tidak ada dua grafik berukuran sama. Kartu angka hanya berisi label, angka besar, dan perubahan beserta pembandingnya ("+12% vs bulan lalu").

## 6. Spesifikasi per halaman
| Halaman | Isi utama | Elemen wajib PRD v13 |
|---|---|---|
| Login | Logo, NIK/email, password | Pesan kunci akun, lupa password lewat HR |
| Ganti password dan PDP | Ganti password dulu, lalu PDP | Setuju/Tolak, logout saat Tolak |
| Absen & Kunjungan (`EMPLOYEE`) | Kartu status, jam server, jarak dan akurasi GPS, Clock-In/Out, tab Kunjungan (chip toko terakhir, toko terdekat, Visit In/Out) | Token GPS dan kamera, Muat Ulang GPS, alasan wajib, tombol terkunci saat Cuti/Izin/Sakit, REJECTED dan absen ulang, pengajuan toko NOO, kategori aktivitas dan catatan Visit Out |
| Riwayat | Timeline atau strip minggu | Badge status fase masuk, pulang, dan kunjungan |
| Pengajuan | Sisa cuti, daftar pengajuan Cuti/Izin/Sakit & koreksi absensi, form | Lampiran wajib untuk Sakit, status parsial |
| Profil dan pengaturan | Info akun (read-only), keamanan, tampilan, perizinan | |
| Dashboard HR | Satu grafik utama kehadiran, peringkat keterlambatan per cabang, antrean approval | Filter cabang dan tanggal |
| Approval & Rekap HR | Foto masuk vs referensi, peta dan jarak, badge | Setujui/Tolak dengan alasan, tidak bisa memproses milik sendiri |
| Master data, Ekspor, Audit | Tabel dan form dalam kartu | Ekspor, jejak audit read-only |

## 7. Catatan teknis
- Token ada di `resources/css/app.css` (`:root`, `.dark`, dan `@theme inline`). Komponen `ui/*` ikut berubah otomatis.
- Font dimuat lewat Google Fonts di `resources/views/app.blade.php`.
- Di CSS, `--accent` (shadcn) adalah abu netral untuk hover. Ochre ada di `--highlight`.
- Logo asli: `public/images/logo-ladang-lima.svg`.
