# Roadmap otomatisasi Kalkulasi Payroll

> **Posisi saat ini — Step 1 · Automatic Payroll Header Generation**  
> 22 Desember 2026 · Kode dan uji lokal Step 1 selesai. Migration aplikasi dan aktivasi scheduler masih tertunda.
> **Berikutnya** — Validasi data bersama HRD sebelum aktivasi. Generate Data tetap mengikuti filter lama sampai Step 2.

| Step | Hasil yang dituju | Status |
|---|---|---|
| **1** | **Header otomatis untuk kelompok yang memiliki karyawan** | **Uji lokal lulus · menunggu validasi HRD** |
| 2 | Generate Data menampilkan karyawan sesuai header | Ditunda ke Step 2 |
| 3 | Daftar anggota tersimpan per header | Usulan lanjutan |
| 4 | Detail gaji dihitung dan disimpan sebagai draft | Usulan lanjutan |
| 5 | Tanggal rencana pembayaran dihitung otomatis | Opsional, bisa dijadwalkan terpisah |

Step 1 dan 2 merupakan pembagian kerja yang sudah disepakati. Urutan dan cakupan Step 3–5 masih bisa berubah. Submit, Cancel, Approval, dan Transfer tetap mengikuti alur yang berlaku.

## Step 1 — Membuat Payroll Header setelah rekap absensi per grade

**Batas pekerjaan** — Backend saja. Gunakan Design B. Satu kelompok dengan minimal satu kandidat menghasilkan satu header. Tanpa kandidat, lewati kelompok itu. HRD tetap bisa membuat header manual. Tidak ada perubahan frontend, filter Generate Data, penyimpanan anggota, kalkulasi nominal, atau perhitungan tanggal bayar.

### 1.1 Penyesuaian database

- [ ] Periksa skema aktual, index, penomoran dokumen, dan contoh header manual termasuk header lama yang mencampur aktif dan keluar.
- [x] Siapkan migration dan rollback untuk dua kolom pada `payroll_header`. Sesuaikan [PayrollHeader](../app/Models/PayrollHeader.php). Tanpa tabel baru atau backfill.

| Kolom | Rancangan | Arti |
|---|---|---|
| `jadwal_penggajian` | TINYINT UNSIGNED NULL | Nilai H+ dari Master Sallary. Angka 0 berarti H. NULL untuk SPV atau Exit dan bisa ditemukan pada data lama. |
| `is_exit` | BOOLEAN DEFAULT 0 | 1 untuk kelompok keluar, 0 untuk reguler. Header lama dengan nilai default belum tentu khusus karyawan aktif. |

### 1.2 Satu service untuk membuat header

- [x] Buat `PayrollHeaderGeneratorService` yang menerima periode target agar proses ulang tetap menggunakan bulan yang dimaksud.
- [x] Tentukan periode default dari awal bulan berjalan dikurangi satu bulan, dalam format `YYYY-MM`. Gunakan [AbsensiPeriodeService](../app/Services/Hr/AbsensiPeriodeService.php) untuk rentang kerja.
- [x] Ambil kandidat dari `master_karyawan` dan konfigurasi [Master Sallary](../app/Models/MasterSallary.php) yang berlaku untuk periode tersebut. Verifikasi penggunaan `bulan_efektif` dan riwayat perubahan. Laporkan data yang tidak lengkap agar HRD bisa meninjaunya.
- [x] Pisahkan SPV dari Staff, tentukan kondisi reguler atau keluar sesuai periode, lalu kelompokkan dengan aturan di bawah. Jangan simpan daftar kandidat.
- [x] Buat header mengikuti format nomor dokumen existing. Catat jumlah header dibuat, dilewati, dan kasus yang perlu ditinjau.
- [x] Cegah duplikasi termasuk saat dua proses berjalan bersamaan. Cocokkan header aktif berdasarkan periode, status, H+ dan `is_exit`. Tangani NULL secara eksplisit. Jika header manual lama berpotensi tumpang tindih, laporkan untuk pemeriksaan tanpa menimpanya.

| Kelompok | `status_karyawan` di header | H+ | `is_exit` |
|---|---|---|---|
| Staff Tetap | Permanent | Sesuai karyawan, misalnya 2 atau 4 | 0 |
| Staff Special | Special | Contoh 2 | 0 |
| Staff Contract | Contract | Contoh 6 | 0 |
| Staff Training | Training | Contoh 10 | 0 |
| Staff keluar | Training, Special atau Permanent, masing-masing terpisah | NULL | 1 |
| SPV reguler | Supervisor | NULL | 0 |
| SPV keluar | Supervisor | NULL | 1 |

Nilai H+ reguler mengikuti `master_sallary.jadwal_penggajian`. Jika ada Permanent H+5 yang valid, buat kelompok H+5. Tidak perlu master kelompok baru. Gunakan `keterangan` sebagai label yang dibaca HRD.

### 1.3 Scheduler bulanan

- [x] Jadwalkan rekap di [Console Kernel](../app/Console/Kernel.php) setiap tanggal 1 pukul 10.00 WIB untuk STAFF dan tanggal 15 pukul 23.59 WIB untuk SUPERVISOR, termasuk hari libur.
- [x] Saat otomatisasi payroll aktif, jalankan pembuatan header hanya jika rekap berhasil (exit code 0). Gunakan grade dan bulan awal yang sama. Jika ada karyawan gagal, perbaiki rekap sebelum menjalankan ulang payroll.
- [x] Pastikan command dapat dijalankan ulang untuk periode tertentu dan hanya menambah kelompok yang belum ada.
- [ ] Uji di lingkungan pengujian dan bandingkan dengan daftar kelompok manual HRD sebelum mengaktifkan scheduler produksi.

**Contoh eksekusi Januari 2027**

| Kelompok | `periode_payroll` | Rentang kerja |
|---|---|---|
| Staff | `2026-12` | 1–31 Desember 2026 |
| SPV | `2026-12` | 16 Desember 2026–15 Januari 2027 |

Kunci SPV mengikuti bulan tanggal 16. Scheduler mengirim `--bulan=2026-12` pada 15 Januari karena resolver manual baru menganggap periode itu selesai pada tanggal 16. Periksa absensi yang masuk setelah rekap, terutama shift lintas tengah malam.

### Keputusan yang masih diperlukan sebelum aktivasi

- [ ] Pastikan penanganan Staff Contract yang keluar dan batas tanggal keluar untuk setiap kelompok. Cek kasus yang sebelumnya terlihat di bulan keluar dan bulan berikutnya agar tidak terhitung dua kali.
- [x] Hitung kelompok SPV termasuk SPV Exit saat rekap tanggal 15.
- [ ] Tentukan penanganan header lama yang ambigu. SPV lama dan SPV reguler baru bisa sama-sama memiliki H+ NULL dan `is_exit = 0`. Dua kolom ini tidak membuktikan asal header.

### Checklist selesai Step 1

- [x] Dua Permanent H+2 dan satu Permanent H+4 menghasilkan tepat dua header. Kelompok kosong menghasilkan nol header.
- [x] Reguler dan Exit terpisah. SPV tidak ikut kelompok Staff. Nilai H+0 tidak dianggap kosong.
- [x] Peralihan tahun dan Februari tahun kabisat menghasilkan periode yang tepat untuk Staff dan SPV.
- [x] Eksekusi ulang dan eksekusi bersamaan tidak menggandakan header atau nomor dokumen. Header manual dan data lama tetap utuh.
- [x] Tidak ada baris detail `payroll` atau transaksi potongan yang dibuat. Generate Data dan Submit existing tidak berubah.

> **Batas penggunaan setelah Step 1** — Generate Data masih dapat menampilkan daftar yang sama pada Permanent H+2 dan H+4. Keberhasilan membuat header belum membuktikan anggotanya sudah terpisah. Validasi Step 1 dari header yang terbentuk. Hindari memakai kelompok baru sebagai dasar Submit terpisah sampai Step 2 teruji.

Jika uji coba bermasalah, nonaktifkan jadwal otomatis, pertahankan jalur manual, dan rekonsiliasi header yang sudah terbentuk sebelum menjalankan ulang.

### Hasil verifikasi dan cara menjalankan Step 1

- [Service](../app/Services/Payroll/PayrollHeaderGeneratorService.php), [command](../app/Console/Commands/GeneratePayrollHeaders.php), dan [migration](../database/migrations/2026_12_22_000001_add_group_fields_to_payroll_header.php) tersedia. Pembuatan header manual dan otomatis berbagi kunci MySQL untuk nomor dokumen tahunan. Filter Generate Data tidak berubah.
- Uji SQLite terisolasi lulus 7 tes dengan 26 assertion. MySQL lokal sementara lulus migration naik/turun dan uji dua proses otomatis bersamaan dengan satu proses manual. Hasilnya dua header otomatis, satu manual, tiga nomor berbeda.
- Simulasi read-only pada 22 Desember 2026 untuk periode `2026-12` menghasilkan 18 calon header. Ada 226 kandidat dengan Master Sallary efektif atau H+ tidak valid, termasuk 69 Permanent tanpa konfigurasi efektif dan 3 tanpa H+. Ada 35 kandidat di luar grade/status yang didukung. Hasil bisa berubah hingga cutoff.
- Konfigurasi sementara menggunakan grade/status saat command dijalankan, tanggal mulai kerja, dan tanggal efektif keluar dalam rentang periode untuk karyawan nonaktif. Riwayat gaji ditelusuri dari versi aktif melalui `previous_id`. Perubahan grade/status historis belum direkonstruksi. Contract Exit dilewati dan dilaporkan. Header Staff manual tanpa H+ menahan pembuatan kelompok status yang sama pada periode tersebut. SPV reguler existing dianggap sudah tersedia.

Jalankan dari `C:\Project\Backend\lumen-v3`. Simulasi dapat dijalankan sebelum migration. Opsi periode mengacu pada bulan awal periode kerja.

```powershell
php artisan payroll:generate-headers --period=2026-12 --dry-run
php -d extension=pdo_sqlite vendor/bin/phpunit --do-not-cache-result tests/Unit/PayrollHeaderGeneratorServiceTest.php
```

Setelah validasi HRD dan persetujuan deployment, jalankan migration khusus ini dan ulangi simulasi.

```powershell
php artisan migrate --path=database/migrations/2026_12_22_000001_add_group_fields_to_payroll_header.php
php artisan payroll:generate-headers --dry-run
```

Pastikan server menjalankan `schedule:run` tiap menit dan tidak menjalankan cron STAFF langsung secara ganda. Jadwal absensi aktif terpisah dari flag payroll. Setelah migration dan validasi, aktifkan `PAYROLL_HEADER_AUTO_GENERATE=true` untuk menjalankan payroll setelah absensi. Nilai default `false` hanya menonaktifkan payroll.

Untuk mengisi kelompok yang terlewat, tinjau `php artisan payroll:generate-headers --period=2026-12 --grade=SUPERVISOR --dry-run` lalu hapus `--dry-run` untuk menyimpan. Gunakan `--grade=STAFF` untuk Staff. Tanpa grade, command manual tetap memproses kedua kelompok. Simpan cadangan sebelum rollback skema karena kedua kolom akan hilang.

## Step 2 — Menyaring karyawan saat HRD memilih Generate Data

Mulai setelah Step 1 selesai. Titik awal pemeriksaan ada di [KalkulasiPayrollController](../app/Http/Controllers/api/KalkulasiPayrollController.php), terutama `showData`, dan [PayrollRecordSyncService](../app/Services/PayrollRecordSyncService.php).

- [ ] Gunakan identitas header yang dipilih dan aturan kelompok Step 1. Pertahankan pembatasan akses SPV dan perilaku header lama.
- [ ] Pisahkan H+ untuk Staff reguler serta aktif dan keluar. Verifikasi kelengkapan rekap SPV setelah tanggal 15.
- [ ] Uji bahwa daftar H+2 dan H+4 tidak beririsan, tidak ada karyawan yang hilang tanpa penjelasan, dan Submit/Cancel lama tetap berfungsi.

**Selesai jika** HRD dapat membuka setiap header dan memperoleh daftar yang sesuai tanpa perubahan rumus gaji.

## Step 3 — Menyimpan daftar anggota per header (usulan)

- [ ] Tentukan kapan daftar anggota dikunci, termasuk untuk SPV, dan bagaimana HRD mengoreksi perpindahan kelompok.
- [ ] Simpan anggota per periode. Catat perubahan dan lindungi data yang sudah disubmit.
- [ ] Uji promosi atau perubahan H+ bulan berikutnya. Daftar periode sebelumnya harus tetap sama.

**Selesai jika** HRD dapat menelusuri anggota suatu periode meski data master berubah.

## Step 4 — Menghitung draft Payroll Detail (usulan)

- [ ] Gunakan aturan kalkulasi existing setelah rekap dan komponen gaji tersedia. Tampilkan data yang masih kurang untuk diperiksa HRD.
- [ ] Pisahkan penyimpanan draft dari transaksi potongan pada Submit. Jangan timpa hasil yang sudah disubmit atau disetujui.
- [ ] Bandingkan komponen dan take-home pay per orang dengan periode manual yang sudah selesai. Uji hitung ulang tanpa potongan ganda.

**Selesai jika** HRD dapat memeriksa draft sebelum Submit dan seluruh selisih uji sudah dijelaskan.

## Step 5 — Menghitung rencana tanggal pembayaran (opsional)

- [ ] Konfirmasi kalender kerja payroll, termasuk Sabtu, hari libur dan hari kerja pengganti.
- [ ] Gunakan hari kerja pertama bulan berikutnya sebagai **H+0**. H+2 jatuh pada hari kerja ketiga. Selaraskan petunjuk input Master Sallary dengan aturan ini.
- [ ] Untuk SPV, gunakan tanggal 20 bulan penutupan periode. Jika libur, geser ke hari kerja berikutnya. Verifikasi konfigurasi Master Sallary yang berbeda. Jadwal Exit tetap ditetapkan HRD.
- [ ] Uji hari libur beruntun dan pastikan rencana pembayaran tidak mengubah tanggal transfer aktual.

**Selesai jika** HRD dapat memverifikasi tanggal rencana terhadap kalender tanpa memicu transfer.

## Riwayat keputusan

| Tanggal | Keputusan |
|---|---|
| 22 Desember 2026 | Sepakati Opsi A dan Design B. Step 1 hanya dua kolom, satu service, dan scheduler. Pindahkan filter Generate Data ke Step 2. Tunda perhitungan tanggal bayar. |
| 22 Desember 2026 | Implementasi Step 1 dan tes lokal selesai. Tinjau kelengkapan Master Sallary dan hasil simulasi sebelum aktivasi. |

Saat melanjutkan pekerjaan, perbarui posisi di awal dokumen, centang hasil yang sudah diverifikasi, lalu tambahkan tanggal dan bukti pengujian atau keputusan di tabel ini.
