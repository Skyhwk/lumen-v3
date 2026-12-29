# Desain pemisahan hasil udara

**Desain final untuk Web · dasar kode `13ea77a78` · tabel sudah dibuat, integrasi aplikasi belum diterapkan**

[Charter dan dua paket implementasi](charter-hasil-direct-udara.md) · [Migration tabel](../database/migrations/2026_12_29_090000_create_hasil_direct_udara_table.php)

Gunakan `hasil_analisa_udara` untuk hasil baru yang terbit saat **Submit Input Analyst** dan `hasil_direct_udara` untuk hasil baru yang terbit saat **Approve Data Lapangan (FDL)**. WS Final dan proses setelahnya memakai satu layanan pembacaan. Tidak perlu menyalin setiap hasil ke tabel gabungan ketiga.

[Alur sampai LHP](alur-dua-sumber-udara.svg) · [Detail simpan Direct](alur-identitas-direct-udara.svg) · [Struktur tabel](#ddl-acuan-mysql-8042)

![Alur dua sumber hasil udara sampai penerbitan LHP](alur-dua-sumber-udara.svg)

## 1. Batas pemisahan

Pertanyaan penentu adalah **aksi mana yang menerbitkan hasil akhir parameter ini?** Nama metode, keberadaan data lapangan, dan istilah “Direct” pada tampilan saja tidak cukup.

| Kejadian | Tujuan hasil baru | Contoh |
|---|---|---|
| Analis submit nilai yang memakai data lapangan sebagai faktor perhitungan | `hasil_analisa_udara` | SO₂ memakai suhu dan tekanan FDL. Form asli analis tetap di `input_analis`. |
| Analis submit melalui jalur yang sudah ditangani writer, termasuk Other | `hasil_analisa_udara` | Pertahankan hubungan dengan header/WS subkontrak yang tepat. Jangan mengambil semua subkontrak melalui jalur ini. |
| Approve FDL langsung menghasilkan satu atau beberapa nilai | `hasil_direct_udara` | Jika order berisi Suhu, Kelembapan dan SO₂, FDL yang hanya menerbitkan dua parameter pertama membuat dua baris Direct. |
| Approve FDL parsial yang sah | Belum ada baris hasil akhir | Simpan status pengukuran sesuai aturan menu. Input belum lengkap yang menurut menu harus ditolak tetap ditolak. |
| Data historis sebelum pengalihan | Tetap di tempat asal | Termasuk FDL yang sudah ada di `hasil_analisa_udara`, header lama, `ws_value_udara`, `ws_value_lingkungan` dan WS khusus. |

Tahap desain ini tidak mengubah rumus, data input, MDL, NAB, pembulatan, satuan, urutan persetujuan, otorisasi, template laporan atau pilihan hasil lama. Tidak ada pemindahan massal, penghapusan kolom, pengisian ulang ataupun perhitungan ulang historis. Jalur LIMS, impor dan aplikasi lain tetap memakai perilaku masing-masing sampai diverifikasi terpisah.

## 2. Model data

### A. Input Analyst

Pertahankan skema dan unique index saat ini pada `hasil_analisa_udara`.

```text
(id_order_detail, id_parameter, sumber_analisa, referensi_analisa)
```

- Untuk tulisan baru dari [InputAnalystUdaraWriter](../app/Services/InputAnalystUdaraWriter.php#L66), gunakan `sumber_analisa = ANALIS`. Tujuh metode yang sudah dipetakan ialah Spektro UV-Vis, ICP, Gravimetri, Debu Personal, Dust Fall, Mikrobiologi dan Other.
- Pertahankan referensi berbasis header atau WS yang sudah ada. Retest yang sah memakai identitas pengujian baru setelah aturan metode mengizinkannya. Submit ulang pengujian yang sama tidak membuat riwayat baru. Pertahankan aturan khusus Other untuk update WS yang sama.
- Bedakan reject approval, penonaktifan hasil dan retest. Contoh [reject WS Final Lingkungan](../app/Http/Controllers/api/WsFinalUdaraUdaraLingkunganKerjaController.php#L685) menurunkan status approval. [HelperLingkungan](../app/Http/Controllers/api/InputParameterController.php#L2911) memeriksa header aktif sebelum menerima input baru.
- `input_analis` berisi field form asli sesuai metode. Simpan hasil persis seperti keluaran yang dipakai WS, termasuk string MDL, nol dan detail per shift. Jika nilai mentah sebelum MDL tidak disediakan, jangan merekonstruksinya.
- Jangan hapus `sumber_analisa` atau memaksa semua baris lama menjadi ANALIS. Untuk menu kode analisa mendatang, putuskan identitas saat kontrak inputnya tersedia.

### B. Direct FDL · desain final

**Satu baris aktif untuk satu identitas hasil.** Kuncinya adalah `(id_order_detail, kelompok_hasil, parameter_kunci)`. Berlaku sejak penulisan pertama, termasuk ketika semua kolom legacy kosong. ID hasil tetap sama saat approval ulang biasa. Hasil majemuk seperti tiga posisi UV atau banyak sumbu getaran tetap dalam satu baris. FDL multiparameter menghasilkan satu baris per parameter yang sah.

[Flowchart keputusan simpan Direct](alur-identitas-direct-udara.svg) · [Matriks 14 menu](#3-matriks-14-menu) · [Checklist implementasi](#7-checklist-penerimaan)

#### Dasar keputusan dari audit historis

Audit SELECT pada 14 menu mencakup 188.744 baris FDL dan 66.703 header dalam cakupan pemeriksaan, dengan STP 30 untuk Lingkungan. Agregat berasal dari beberapa query tanpa snapshot transaksi.

| Bukti | Dampak terhadap desain |
|---|---|
| 25 kombinasi sampel dan parameter memiliki beberapa header, 23 di antaranya aktif ganda. Enam kelompok aktif juga terverifikasi memakai ID order WS yang sama, lima Direct Lain dan satu Pencahayaan. | Nilai yang dibandingkan identik, penyebabnya belum terbukti. Satu kelompok Pencahayaan bahkan punya dua pilihan LHPS aktif. Jangan menggabungkan, menghapus atau mengimpor otomatis pasangan tersebut. |
| 11.705 relasi WS Kebisingan dan 2 Pencahayaan memiliki nomor sampel berbeda dari header. Dua WS cocok dengan dua header berbeda parameter. | ID WS hanya alat rekonsiliasi. Periksa tipe, ID, sampel, parameter dan order. |
| 339 nomor sampel mempunyai beberapa order aktif. Semua 1.949 WS Lingkungan STP 30 yang diperiksa memiliki id_po NULL, dan 5 header tidak mempunyai id_parameter. | Selesaikan identitas sebelum insert. Bila tidak pasti, tahan pengalihan kelompok ini. Jangan memasukkan nol sebagai ID asli. |
| Tidak ditemukan beberapa ID parameter per sampel pada Getaran, Pencahayaan, Sinar UV dan Iklim. Tidak ditemukan sampel yang sama pada Iklim Panas dan Dingin. | Pertahankan cakupan pencarian lama dan cek khusus Iklim. Hasil audit tidak membuktikan bahwa kasus baru mustahil terjadi. |
| 28 FDL sudah tersimpan di tabel Analyst tanpa tautan header/WS. Hanya 20 punya satu kandidat header menurut sampel dan parameter. | Semua 28 tetap di tempatnya. Satu kandidat saja belum membuktikan hubungan. |

**Batas keputusan.** Indeks ini sengaja mencegah dua baris aktif pada identitas yang sama untuk penulisan baru. Bila kemudian terbukti ada dua pengujian independen sah dalam kunci tersebut, hentikan pengalihan menu terkait sampai identitas sesi resminya tersedia. Jangan membuat pembeda dari waktu klik, urutan approval, shift terakhir, ID FDL terkecil atau ID header.

#### DDL acuan MySQL 8.0.42

34 kolom termasuk dua kolom hasil perhitungan database dan empat referensi transisi nullable. Migration dijalankan di `intilab_produksi` dalam batch 406. Verifikasi metadata menunjukkan 34 kolom, 8 indeks termasuk primary key, dan 3 CHECK aktif. Tabel kosong saat verifikasi. SQL berikut hanya untuk referensi.

```sql
CREATE TABLE hasil_direct_udara (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_order_detail BIGINT UNSIGNED NOT NULL,
    no_sampel VARCHAR(100) NOT NULL,
    id_parameter BIGINT UNSIGNED NOT NULL,
    nama_parameter VARCHAR(255) NOT NULL,
    kode_menu VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kelompok_hasil VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin
        GENERATED ALWAYS AS (
            CASE kode_menu
                WHEN 'LINGKUNGAN_HIDUP' THEN 'LINGKUNGAN'
                WHEN 'LINGKUNGAN_KERJA' THEN 'LINGKUNGAN'
                WHEN 'DIRECT_LAIN' THEN 'DIRECT_LAIN'
                WHEN 'PARTIKULAT_METER' THEN 'PARTIKULAT'
                WHEN 'KEBISINGAN' THEN 'KEBISINGAN'
                WHEN 'KEBISINGAN_PERSONAL' THEN 'KEBISINGAN'
                WHEN 'KEBISINGAN_SOUND_METER' THEN 'KEBISINGAN'
                WHEN 'PENCAHAYAAN' THEN 'PENCAHAYAAN'
                WHEN 'GETARAN' THEN 'GETARAN'
                WHEN 'GETARAN_PERSONAL' THEN 'GETARAN'
                WHEN 'IKLIM_PANAS' THEN 'IKLIM'
                WHEN 'IKLIM_DINGIN' THEN 'IKLIM'
                WHEN 'SINAR_UV' THEN 'SINAR_UV'
                WHEN 'MEDAN_LM' THEN 'MEDAN_LM'
                ELSE NULL
            END
        ) STORED,
    id_stp BIGINT UNSIGNED NULL,
    input_fdl JSON NOT NULL,
    hasil_analisa JSON NOT NULL,
    tipe_koreksi TINYINT UNSIGNED NULL,
    input_koreksi JSON NULL,
    hasil_analisa_koreksi JSON NULL,
    evaluasi_tc JSON NULL,
    is_active TINYINT UNSIGNED NOT NULL DEFAULT 1,
    is_approved TINYINT UNSIGNED NOT NULL DEFAULT 0,
    lhps TINYINT UNSIGNED NOT NULL DEFAULT 0,
    approved_atasan_by VARCHAR(255) NULL,
    approved_atasan_at DATETIME NULL,
    approved_tc_by VARCHAR(255) NULL,
    approved_tc_at DATETIME NULL,
    rejected_by VARCHAR(255) NULL,
    rejected_at DATETIME NULL,
    notes_reject TEXT NULL,
    note TEXT NULL,
    created_by VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_by VARCHAR(255) NULL,
    updated_at DATETIME NULL,
    legacy_header_type VARCHAR(100) NULL,
    legacy_header_id BIGINT UNSIGNED NULL,
    legacy_ws_value_udara_id BIGINT UNSIGNED NULL,
    legacy_ws_value_lingkungan_id BIGINT UNSIGNED NULL,
    parameter_kunci BIGINT UNSIGNED GENERATED ALWAYS AS (
        CASE
            WHEN is_active = 0 THEN NULL
            WHEN kelompok_hasil IN ('PENCAHAYAAN', 'GETARAN', 'SINAR_UV') THEN 0
            ELSE id_parameter
        END
    ) STORED,
    PRIMARY KEY (id),
    CONSTRAINT chk_direct_menu CHECK (
        kelompok_hasil IS NOT NULL AND kode_menu = TRIM(kode_menu)
        AND LENGTH(kode_menu) = LENGTH(TRIM(kode_menu))
    ),
    CONSTRAINT chk_direct_ids CHECK (id_order_detail > 0 AND id_parameter > 0),
    CONSTRAINT chk_direct_flags CHECK (
        is_active IN (0,1) AND is_approved IN (0,1) AND lhps IN (0,1)
    ),
    UNIQUE KEY hasil_direct_udara_unique
        (id_order_detail, kelompok_hasil, parameter_kunci),
    KEY direct_order_param (id_order_detail, id_parameter, is_active),
    KEY direct_sample_param (no_sampel, id_parameter, is_active),
    KEY direct_lhps (id_order_detail, is_active, is_approved, lhps),
    KEY direct_header (legacy_header_type, legacy_header_id),
    KEY direct_ws_udara (legacy_ws_value_udara_id),
    KEY direct_ws_lingkungan (legacy_ws_value_lingkungan_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

#### Kepemilikan dan penggunaan kolom

| Data | Aturan penulisan |
|---|---|
| Order dan parameter | ID positif dari sumber terverifikasi. Cocokkan parameter dengan order. Nama dan nomor sampel mengikuti perubahan resmi. Pergantian nomor dalam order sama tidak membuat identitas baru. Pergantian order harus memeriksa benturan kedua order dalam transaksi. |
| Menu dan identitas | Backend menetapkan kode dari handler yang sah. Database membentuk kedua kolom generated. Jangan sertakan kedua kolom itu dalam INSERT atau UPDATE. Kode tidak dikenal ditolak. `id_stp` opsional sesuai metode. |
| `input_fdl` | Input asli yang dipakai formula beserta tabel dan ID seluruh anggota, shift, durasi serta audit pengukuran yang tersedia. Pertahankan akses ke FDL untuk detail pekerjaan, lokasi dan petugas. |
| `hasil_analisa` | Nilai asli dari formula dan keluaran header yang dibutuhkan pembaca. Pertahankan bentuk objek/array, satuan, presisi, nilai nol, tanda MDL dan NAB awal. Jangan menjalankan formula dua kali. |
| Koreksi | Simpan `tipe_koreksi`, `input_koreksi` dan `hasil_analisa_koreksi` secara terpisah. Pertahankan penomoran dan pemetaan `f_koreksi_N` maupun `f_koreksi_cN` pada [WS Final](../app/Http/Controllers/api/WsFinalUdaraUdaraLingkunganKerjaController.php#L1319). |
| `evaluasi_tc` | Perubahan NAB, NAB khusus Medan, ekuivalen dan interpretasi seperti pada [WS Final Iklim](../app/Http/Controllers/api/WsFinalUdaraIklimKerjaController.php#L579). Bedakan field belum diubah, dikosongkan dan bernilai nol. Terapkan nilai efektif sesuai aturan masing-masing pembaca. |
| Status dan audit | `is_active` menguasai kunci, `is_approved` menyatakan approval sumber, `lhps` pilihan pelaporan. Gunakan petugas dan waktu aksi sebenarnya. Audit TC per hasil hanya jika aksinya tersedia. Status sampel dan histori tetap di order serta proses lama. Catatan dan reject mengikuti menu. |
| Referensi lama | Simpan tipe dan ID header serta ID WS yang benar-benar dibuat/diperbarui ketika dual. Keempat kolom boleh NULL. Seluruh indeks legacy bersifat biasa. Mematikan penulisan lama tidak mengubah identitas Direct. |

## 3. Matriks 14 menu

Setiap baris memakai ID order. Kolom kunci di bawah hanya menunjukkan komponen ketiga saat aktif. Nilai 0 adalah penanda lingkup order dalam kelompok, bukan ID parameter pengujian. Baris nonaktif selalu memiliki `parameter_kunci = NULL`, sehingga beberapa riwayat nonaktif dapat disimpan. Kelompok yang sama menggunakan ruang identitas yang sama walau kode menunya berbeda.

| Kode menu | Kelompok | Kunci aktif | Aturan dan data yang harus tetap tersedia |
|---|---|---|---|
| `LINGKUNGAN_HIDUP` | `LINGKUNGAN` | `id_parameter` | Suhu, kelembapan dan ventilasi sesuai target order. Pertahankan pasangan hasil12/C11, hasil5/C4 dan hasil8/C7. |
| `LINGKUNGAN_KERJA` | `LINGKUNGAN` | `id_parameter` | Seperti Lingkungan Hidup, termasuk aturan angin dan Pertukaran Udara (hasil18/C17). Tekanan tanpa nilai tetap kosong. |
| `DIRECT_LAIN` | `DIRECT_LAIN` | `id_parameter` | Kelompokkan input menurut awalan shift. Pertahankan hasil1–5, 15–17, 23 dan satuan. |
| `PARTIKULAT_METER` | `PARTIKULAT` | `id_parameter` | Cek kategori PM, kelengkapan shift dan jumlah approval. Simpan hasil1, 2, 16, 17, satuan dan pengukuran. |
| `KEBISINGAN` | `KEBISINGAN` | `id_parameter` | Sesaat sesuai formula. Untuk 24 jam perlu ≥6 approval sebelumnya, untuk 8 jam ≥7. Pertahankan hasil1/2, min, max, LS, LM, LEQ, leq_ls, leq_lm, suhu, kelembapan dan satuan. |
| `KEBISINGAN_PERSONAL` | `KEBISINGAN` | `id_parameter` | Hasil1 dan NAB sesuai durasi. Pertahankan relasi ke pekerja, departemen dan durasi paparan. |
| `KEBISINGAN_SOUND_METER` | `KEBISINGAN` | `id_parameter` | Cek pembacaan. Simpan hasil1, LS, LM, LEQ, min, max, data_per_shift dan satuan. |
| `PENCAHAYAAN` | `PENCAHAYAAN` | 0 | Hasil1 numerik atau JSON, jenis pengukuran, satuan dan NAB. Pertahankan pilihan LHPS otomatis yang berlaku. |
| `GETARAN` | `GETARAN` | 0 | Pertahankan hasil1 terstruktur per titik dan sumbu, satuan, NAB serta koreksi. |
| `GETARAN_PERSONAL` | `GETARAN` | 0 | Pertahankan hasil1 terstruktur, satuan tiap sumbu, NAB dan sumber personal. |
| `IKLIM_PANAS` | `IKLIM` | `id_parameter` | Tunggu persetujuan lengkap. Hasil1/2, aktivitas, NAB dan ekuivalen. Berlaku penguncian tambahan per order. |
| `IKLIM_DINGIN` | `IKLIM` | `id_parameter` | Tunggu persetujuan lengkap. Hasil1, hasil_asli, rata_suhu, rata_kecepatan_angin, aktivitas, NAB dan interpretasi. |
| `SINAR_UV` | `SINAR_UV` | 0 | Hasil1/2/3 untuk mata, siku dan betis. Sertakan waktu paparan dan NAB. |
| `MEDAN_LM` | `MEDAN_LM` | `id_parameter` | Medan listrik dan magnet. Hasil1, hasil_asli, hasil24–26, frekuensi, satuan dan NAB umum, listrik, magnet serta power density bila tersedia. |

### Aturan transaksi yang melengkapi indeks

- **Iklim.** Kedua jalur wajib mengunci baris order yang sama lebih dulu. Baca semua hasil aktif kelompok IKLIM dengan locking read. Untuk Panas, izinkan satu hasil aktif per order. Untuk Dingin, pertahankan pencarian per parameter. Jika Panas sudah ada atau hendak dibuat dan ditemukan parameter atau sumber Iklim lain yang tidak dapat dipasangkan, hentikan aksi dan rollback. Jangan menimpa Dingin atau sebaliknya. Aturan lintas parameter ini dijaga service, bukan unique index.
- **Sumber berbeda dalam kelompok sama.** Kebisingan reguler dan Sound Meter untuk order dan parameter yang sama menyasar satu kunci. Getaran dan Getaran Personal berbagi satu kunci per order. Verifikasi asal sebelum update. Jika dua input independen berebut kunci, tolak konflik dan periksa, jangan memilih yang terbaru.
- **Reject dan approval ulang.** Jika menurut menu reject membatalkan kelayakan hasil, tahan dari pelaporan dan pertahankan identitas aktif selama perbaikan. Jika aksi hanya mengubah status FDL atau TC, tetap ikuti efek lama. Jangan otomatis menonaktifkan hasil atau mengubah LHPS, koreksi, evaluasi dan laporan terbit. Hanya penonaktifan sah yang melepaskan kunci.
- **Pengaktifan kembali.** Ikuti metode yang menggunakan kembali baris lama bila targetnya terbukti. Pastikan kunci tersedia sebelum mengaktifkan. Jangan mencari semua baris NULL untuk memilih satu riwayat secara arbitrer.

### Contoh Kebisingan 24 jam

Order 90, parameter 25 dan pengukuran 101–107 menghasilkan kunci `(90, KEBISINGAN, 25)`.

| Kejadian | Dampak |
|---|---|
| L1–L6 disetujui | Status FDL saja selama syarat belum terpenuhi. |
| L7 disetujui | Insert ID 501 dengan tujuh sumber pengukuran. |
| Klik L7 kembali | Tetap ID 501. Tidak menambah hitungan atau notifikasi. |
| L3 dikembalikan untuk perbaikan | Ikuti pembatalan yang diizinkan dan pastikan kelayakan hasil sesuai aturan lama. |
| L3 diperbaiki dan disetujui ulang | Jika syarat kembali terpenuhi, update ID 501 dengan hasil perhitungan lama. Urutan klik tidak mengubah identitas. |
| ID 501 dinonaktifkan secara sah | Kunci menjadi NULL. Pengujian baru yang sah dapat memakai kunci aktif tersebut. |

## 4. Alur simpan

### Kontrak integrasi untuk P1 dan P2

[Model](../app/Models/HasilDirectUdara.php), [writer](../app/Services/HasilDirectUdaraWriter.php), [config](../config/direct_udara.php) dan [unit test](../tests/Unit/HasilDirectUdaraWriterTest.php) tersedia bersama. Kedua programmer bisa langsung mengerjakan controller masing-masing. Lumen memuat config dari folder `config` saat bootstrap.

**Contoh Kebisingan.** Gunakan `app(HasilDirectUdaraWriter::class)` dengan import `App\Services\HasilDirectUdaraWriter`. Potongan berikut ditempatkan dalam transaksi controller yang sama. Gunakan kode tetap dari matriks menu. Verifikasi otorisasi, kecocokan nomor sampel FDL dan order, serta parameter order pada controller. Jangan ambil kode menu atau pelaku dari payload bebas.

```php
// Setelah order teridentifikasi, sebelum mengunci anggota atau menghitung approval.
$menu = 'KEBISINGAN';
$writer = app(HasilDirectUdaraWriter::class);
$writer->lockOrder($menu, $order);
```

Kunci dan baca ulang anggota FDL dalam urutan ID tetap. Bila aksi sudah selesai, keluar tanpa notifikasi ulang. Jalankan validasi dan formula yang sudah ada. Untuk approval parsial yang sah, simpan status saja. Saat hasil siap, jalankan penyimpanan lama dan tambahkan pemanggilan berikut sebelum commit, sekali per parameter.

```php
if ($writer->enabled($menu)) {
    $inputFdl['id_fdl'] = $anggota->pluck('id')->sort()->values()->all();
    $writer->write($menu, $order, $parameter, $inputFdl, $hasilAnalisa, $this->karyawan, [
        'approved_at' => $waktuApproval,
        'legacy_header_type' => $header->getTable(),
        'legacy_header_id' => $header->getKey(),
        'legacy_ws_value_udara_id' => $ws->getKey(),
    ]);
}
```

- `$order` dan `$parameter` adalah model Web `OrderDetail` dan `Parameter` yang sudah diidentifikasi. Muat setidaknya ID, nomor sampel order dan nama_lab parameter. `$anggota` memuat sumber pembentuk hasil, gunakan daftar satu ID untuk pengukuran mandiri. Simpan urutan pengukuran sesuai formula dalam field tersendiri. `$inputFdl` dan `$hasilAnalisa` adalah array, termasuk detail per metode. Jangan encode seluruh payload menjadi string JSON.
- Opsi tambahan yang didukung ialah `legacy_ws_value_lingkungan_id`, `id_stp` dan `lhps` (boolean atau 0/1 saat insert). Default LHPS aktif untuk Pencahayaan. Bila tidak ada referensi, hilangkan opsi terkait. Jika diisi, tipe dan ID header harus berpasangan. Audit approval menggunakan waktu aksi yang sama dengan jalur lama.
- Saat reject sumber untuk perbaikan yang diizinkan, panggil `$writer->reject($menu, $order, $parameter, $idFdl, $this->karyawan, $alasan)` dalam transaksi setelah mengunci order dan memverifikasi aturan menu. Gunakan ID anggota yang benar. Jika belum ada hasil aktif, method mengembalikan null. Jangan panggil untuk reject TC atau proses yang hanya mengubah status FDL.
- `write` mengembalikan model yang tersimpan atau null pada legacy. Permintaan identik tidak mengubah audit. Hasil aktif yang masih disetujui dengan isi berbeda memicu konflik. Perbaikan biasa setelah reject memperbarui ID tersebut. Writer mempertahankan evaluasi, koreksi dan LHPS. Jangan gunakan reject buatan untuk melewati konflik. Penonaktifan historis dan aksi pelaporan tidak ditangani writer ini.
- Controller mengelola transaksi, status FDL, notifikasi dan seluruh operasi lama. Tangkap `Throwable` untuk rollback atau gunakan transaksi closure dengan exception pada kegagalan. Jangan menangkap kegagalan writer lalu melanjutkan commit.

### Submit Input Analyst

1. Tetap gunakan validasi, pencarian FDL, formula dan transaksi [InputParameterController](../app/Http/Controllers/api/InputParameterController.php#L2911). Ambil keluaran sesudah seluruh aturan MDL dan pembulatan lama.
2. Dalam mode `legacy`, jalankan penyimpanan lama. Dalam mode `dual`, simpan header dan WS lama kemudian teruskan objek yang sudah disimpan ke writer yang ada. Jangan hitung ulang untuk salinan baru.
3. Commit hanya jika seluruh simpan wajib berhasil. Pertahankan tahapan approval Worksheet yang berlaku. Sebelum mengalihkan pembacaan, pastikan perubahan status setelah submit, termasuk reject, hapus dan retest, tersinkron. Writer submit saja tidak mencukupi.

### Approve Direct FDL

![Keputusan insert dan update Direct](alur-identitas-direct-udara.svg)

```mermaid
flowchart TD
  A[Approve FDL] --> B[Mulai transaksi dan kunci order serta kelompok]
  B --> C{Order, parameter, hak akses dan status sah?}
  C -->|Tidak| X[Rollback dan kembalikan kesalahan]
  C -->|Ya| D{Aksi yang sama sudah selesai?}
  D -->|Ya| E[Selesai tanpa menulis ulang]
  D -->|Belum| F[Validasi dan hitung approval sah sesuai menu]
  F --> G{Ketentuan menu}
  G -->|Tidak sah| X
  G -->|Parsial diizinkan| H[Simpan status FDL saja]
  G -->|Siap terbit| I[Jalankan perhitungan lama sekali per hasil]
  I --> M{Mode tulis Direct aktif?}
  M -->|Legacy| J[Simpan status dan jalur lama]
  M -->|Dual atau Direct saja| N[Periksa identitas aktif dan aturan Iklim]
  N --> O{Target setiap parameter}
  O -->|Konflik| X
  O -->|Tidak ada| P[Insert hasil Direct]
  O -->|Sama dan boleh diperbarui| Q[Update ID yang sama]
  P --> R[Simpan status FDL, sertakan WS lama saat dual]
  Q --> R
  J --> K{Semua operasi wajib berhasil?}
  R --> K
  H --> K
  K -->|Tidak| X
  K -->|Ya| L[Commit lalu notifikasi sesuai aturan menu]
```

- Controller tetap menentukan kelayakan, formula dan pemetaan per menu. `HasilDirectUdaraWriter` menerima data siap simpan beserta identitas kelompok, input dan referensi WS. Writer tidak memilih formula dan tidak membuka transaksi mandiri.
- Kunci baris order yang selalu ada terlebih dahulu, lalu anggota dalam urutan ID tetap dan hasil terkait. Baca ulang status setelah memperoleh kunci. Kunci tidak boleh hanya bergantung pada hasil yang belum ada. Semua operasi menggunakan koneksi yang sama. Akhiri transaksi pada setiap cabang termasuk klik ulang.
- Gunakan hasil yang sama untuk header, WS lama dan Direct selama dual. Jika parameter kedua gagal, rollback parameter pertama, status, header, hasil dan pilihan yang terkait. Tangani kegagalan formula serta keluaran kosong sesuai kontrak menu. Nilai 0 tetap sah.
- Cari kunci dengan order, kelompok dan parameter efektif. Verifikasi identitas sumber sebelum update. Jangan menggunakan upsert buta untuk konflik unique. Jika ada benturan transaksi, rollback dan ulangi validasi dari awal. Saat dual, catat ID legacy sesudah simpan lama dan sebelum commit. Mode Direct saja merupakan target lanjutan.
- Saat reject/revisi yang diizinkan, kunci target yang sama dan periksa aturan WS Final, TC serta laporan. Jika versi lama harus dinonaktifkan dan diganti dalam satu aksi, lakukan keduanya secara atomik. Jangan ubah laporan terbit secara diam-diam.

## 5. Satu alur baca untuk WS Final hingga LHP

Usulkan `HasilUdaraReader` dengan adapter untuk Analyst, Direct dan sumber lama. Ambil data per kumpulan ID order. Gunakan hasil pembacaan yang sama untuk daftar, detail dan progres, lalu terapkan aturan per menu. Layanan ini tidak menjalankan formula.

| Kebutuhan | Aturan |
|---|---|
| Identitas aksi | Kirim pasangan `asal_hasil + id_hasil`, misalnya `ANALIS:501`, `DIRECT:501`. Untuk legacy sertakan tipe header dan ID WS bila perlu. Server memakai daftar sumber yang diizinkan dan memeriksa ulang order, parameter, otorisasi dan status. |
| Data transisi | Cocokkan salinan dengan ID WS dan tipe/ID header yang eksplisit beserta order dan parameter. Bedakan tabel WS Udara dan Lingkungan. Nomor sampel atau nama parameter saja tidak cukup. |
| FDL historis | Jika ditemukan `hasil_analisa_udara.sumber_analisa = FDL`, baca melalui adapter historis. Jangan menampilkannya sebagai hasil analis. Bila kelompok sudah dialihkan, gunakan hubungan yang terbukti dengan hasil Direct. |
| Sumber ganda | Tentukan pemilik per menu dan kejadian sebelum memfilter status. Bila baris baru sudah ditolak, nonaktif atau tidak layak, jangan memunculkan kembali salinan lama. Jika tidak ada pasangan yang pasti, tetap gunakan jalur historis untuk kelompok tersebut dan tandai selisih untuk pemeriksaan. Jangan memilih ID terbesar untuk memasangkan salinan. |
| Dua hasil sah | Jika Analyst dan Direct benar-benar berbeda, tampilkan terpisah sesuai menu. Pemilihan untuk laporan mengikuti aturan lama, tanpa prioritas otomatis berdasarkan sumber. |
| Evaluasi, koreksi dan LHPS | Aksi mengarah ke tepat satu hasil. Pada dual, sinkronkan salinan terkait dalam satu transaksi. Kunci order saat memilih lintas tabel. Pertahankan aturan batal pilih, reject dan finalisasi. Job dan notifikasi hanya dipicu sekali. |
| TQC dan Draft | Gunakan hasil yang dipilih sesuai kategori. Pertahankan indeks satuan, aturan koreksi dan alternatif masing-masing pembaca. MDL seperti `<0.01` tetap string. Nol tidak sama dengan kosong. |
| LHP | Pertahankan sumber draft tersimpan dan detail laporan yang digunakan saat ini. Membuka LHP lama tidak boleh memicu pembacaan ulang nilai terbaru untuk mengganti angka terbit. |

**Validasi TQC.** [TqcDirectBakuMutuValidationService](../app/Services/TqcDirectBakuMutuValidationService.php#L848) juga memilih WS aktif terbaru dan memiliki jalur cadangan. Jangan mengganti pemilihan itu dengan filter LHPS tunggal atau urutan ID tabel baru. Bandingkan keputusan validasi, termasuk kasus JSON, dengan pembaca lama sebelum pengalihan. Bila urutan lama belum dapat disetarakan, pertahankan pembaca lama untuk menu tersebut.

**Contoh Draft Ambient.** Untuk indeks 2 pada jalur Udara, periksa koreksi `f_koreksi_2` lalu `hasil2` dan alternatif yang berlaku. Pada jalur Lingkungan pertahankan pemetaan `f_koreksi_c1` dan `C1` sesuai implementasi. Jangan mengubah semua menu menjadi satu aturan pencarian nilai. Pertahankan JSON getaran, NAB, hasil per titik dan data per shift sampai ke adapter yang memahami struktur itu.

**Titik integrasi untuk diperiksa tim**

- [WS Final Lingkungan Kerja](../app/Http/Controllers/api/WsFinalUdaraUdaraLingkunganKerjaController.php#L282) dan [TQC Lingkungan Kerja](../app/Http/Controllers/api/TqcUdaraLingkunganKerjaController.php#L436) masih membaca header dan relasi WS.
- [Sinkronisasi LHPS](../app/Models/Concerns/SyncsWsFinalApproval.php#L16) dan [WsFinalApprovalService](../app/Services/WsFinalApprovalService.php#L103) memiliki efek samping dan pengecualian kategori. Jangan menjalankan observer lama dan job baru untuk kejadian yang sama.
- [Draft Ambient](../app/Http/Controllers/api/DraftUdaraAmbientController.php#L963) dan [LHP Ambient](../app/Http/Controllers/api/LhpUdaraAmbientController.php#L22) menjadi contoh uji dari evaluasi hingga dokumen tersimpan. Ulangi untuk masing-masing kategori, termasuk jalur yang melewati sebagian tahap.

## 6. Urutan penerapan tanpa mengubah data lama

| Tahap | Pekerjaan | Syarat lanjut |
|---|---|---|
| 0. Tetapkan pembanding | Rekam contoh keluaran dari versi sebelum pengalihan FDL untuk 14 menu, termasuk kasus gagal. Inventarisasi data lama dan FDL yang mungkin sudah tersimpan di tabel Analyst secara baca saja. | Setiap menu punya pemetaan input, output, identitas kelompok, header, WS dan pembaca. |
| 1. Siapkan jalur Direct | Gunakan tabel dan writer bersama yang sudah tersedia. Sediakan jalur legacy yang benar-benar berfungsi per menu. Pisahkan pemanggilan FDL dari service tabel Analyst. | Tidak ada perubahan struktur atau isi tabel lama oleh migration. |
| 2. Tulis ganda | Aktifkan per menu di lingkungan uji. Header dan WS lama tetap mengikuti operasi normal. Hasil baru hanya masuk ke tabel tujuan masing-masing. | Bandingkan nilai, satuan, status dan jumlah hasil. Gagal satu operasi membatalkan semua. |
| 3. Bandingkan pembacaan | Jalankan reader baru di belakang layar. UI tetap memakai jalur lama. Catat selisih ID dan field tanpa menyalin data sensitif ke log. | Tidak ada selisih yang belum dijelaskan atau pasangan ambigu pada kelompok yang dialihkan. |
| 4. Alihkan per menu | Uji WS Final, aksi evaluasi, TQC, Draft dan LHP bersama. Pertahankan dual selama periode verifikasi. | Lulus uji regresi dan uji kembali ke pembaca lama. |
| 5. Evaluasi penghentian penulisan lama | Keputusan terpisah setelah seluruh pembaca, job, koreksi, header dan kebutuhan audit siap. | Tidak termasuk usulan implementasi awal. Data historis tetap dipertahankan. |

Konfigurasi [Input Analyst](../config/input_analyst_udara.php) sudah mendukung `legacy` dan `dual` per metode. Setiap menu Direct menggunakan `DIRECT_UDARA_<KODE_MENU>` dengan nilai `legacy` (default) atau `dual`. Contoh `DIRECT_UDARA_KEBISINGAN=dual` hanya mengaktifkan Kebisingan reguler pada controller yang sudah terintegrasi. Config aplikasi tersedia di `direct_udara.menus.KEBISINGAN`. Jangan mengganti mode di tengah transaksi. Pengalihan pembaca dan mode Direct saja masih rancangan.

**Batas rollback.** Selama dual, alihkan pembacaan kembali ke legacy terlebih dahulu setelah memastikan semua aksi pasca-submit sudah tercermin di sana. Lalu hentikan salinan baru bila perlu. Pertahankan seluruh baris baru. Catat periode yang hanya menulis legacy agar saat diaktifkan kembali pembaca tidak memilih salinan usang. Data yang hanya tersedia di tabel baru harus tetap dapat dibaca melalui adapter historis. Jangan menjalankan rollback yang menjatuhkan tabel berisi hasil.

**Kondisi kode yang harus ditangani sebelum uji.** Pada revisi yang ditinjau, [service FDL lama](../app/Services/HasilAnalisaUdaraService.php#L265) masih memakai kolom yang [sudah dihapus oleh migration](../database/migrations/2026_12_28_140000_remove_percobaan_columns_from_hasil_analisa_udara.php#L33). Sebagian menu seperti [Partikulat Meter](../app/Http/Controllers/api/FdlPartikulatMeterController.php#L256) mengomentari penulisan lama. Mode legacy harus mengacu pada perilaku sebelum perubahan tersebut. Mengubah flag saja belum cukup. Jangan menambahkan kembali kolom percobaan.

## 7. Checklist penerimaan

- [ ] Jalankan DDL di MySQL uji. Verifikasi 14 kode, 9 kelompok, 34 kolom, penolakan kode asing, ID nol dan flag tidak valid. Aplikasi tidak menulis kolom generated.
- [ ] Ulangi insert aktif dengan empat kolom legacy NULL. Duplikat kunci harus ditolak. Dua parameter Lingkungan berbeda harus berhasil.
- [ ] Uji Getaran lintas menu dan Kebisingan lintas metode. Periksa dua request Iklim Panas/Dingin bersamaan pada order sama dengan parameter berbeda. Tidak boleh saling menimpa.
- [ ] Nonaktifkan dua hasil berturut-turut secara sah. Pastikan keduanya tersimpan dan hanya satu aktif. Uji aktivasi ulang saat kunci sudah terpakai.
- [ ] Periksa enam kelompok historis aktif ganda dan 28 FDL di tabel Analyst secara terpisah. Pastikan tidak terjadi penggabungan otomatis.

- [ ] Untuk setiap metode dan menu, bandingkan contoh identik sebelum/sesudah sampai ke angka di LHP. Termasuk nol, MDL, pembulatan, satuan, koreksi nol, NAB, frekuensi, sumbu dan nilai per shift.
- [ ] Order campuran Suhu, Kelembapan dan SO₂ menghasilkan dua Direct serta satu Analyst setelah masing-masing aksi selesai. Tidak ada salinan yang tampil dua kali.
- [ ] Approve bertahap berurutan, acak, klik ulang dan dua request bersamaan menghasilkan satu hasil aktif per kunci saat syarat terpenuhi.
- [ ] Reject anggota, perbaiki, lalu approve kembali dengan urutan berbeda. ID hasil tetap sama pada perbaikan biasa. Pastikan status, koreksi dan pilihan mengikuti aturan menu.
- [ ] Retest Analyst dua kali tidak menimpa hasil terdahulu. Reject WS yang hanya mengubah approval tidak otomatis membuat retest.
- [ ] Pakai ID numerik sama pada kedua tabel. Edit, pilih LHPS, batal pilih dan reject hanya mengenai sumber yang dipilih. Uji aksi bersamaan lintas sumber.
- [ ] Gagalkan simpan parameter kedua dan periksa rollback status, header, WS dan semua hasil tanpa notifikasi sukses.
- [ ] Uji sampel lama saja, dual, FDL historis di tabel Analyst, hasil tanpa pasangan dan sumber yang ditolak. Pastikan sampel ambigu tidak salah pasang.
- [ ] Bandingkan dokumen lama sebelum dan sesudah pengalihan. Uji proses kembali ke legacy tanpa kehilangan data dan tanpa mengubah LHP terbit.

