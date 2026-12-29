# Penyimpanan Hasil Udara saat Approve Data Lapangan

Tahap 1 mencakup 14 menu di **Web → Sampling → Data Lapangan** yang memiliki jalur penulisan ke `ws_value_udara`. Tujuannya memindahkan hasil dari jalur tersebut ke `hasil_analisa_udara`. Petugas tetap menggunakan tombol Approve yang sama.

[Flowchart saat ini](alur-approve-udara.svg) · [Penelusuran controller dan tabel](alur-approve-udara.md)

## Proses bisnis

### Apa yang terjadi saat petugas menekan Approve?

1. Sampler mencatat pengukuran untuk sampel, parameter dan waktu pengambilan yang sesuai.
2. Petugas yang memiliki akses memeriksa detail, memilih data yang belum disetujui, lalu mengonfirmasi Approve. Web mengirim ID data lapangan dan informasi tambahan sesuai menu.
3. Backend mencari FDL, order, parameter dan pengukuran terkait. Sistem menentukan apakah tindakan ini hanya menyetujui catatan lapangan atau juga menghasilkan nilai pengujian.
4. Jika persetujuan sebagian diperbolehkan, sistem mencatat persetujuan FDL dan menunggu data berikutnya. Bila input tidak sah, sistem mengembalikan kesalahan sesuai menu.
5. Bila syarat terpenuhi, sistem memakai rumus, pembulatan, satuan dan batas pengukuran yang berlaku. Saat ini hasil disimpan melalui header metode dan `ws_value_udara`. Lingkungan Hidup dan Lingkungan Kerja juga mengisi `ws_value_lingkungan`.
6. Petugas dapat melihat status persetujuan. Hasil Direct yang siap dapat dievaluasi di WS Final tanpa perlu Submit Input Analyst atau Approve Worksheet lagi. Pemilihan hasil untuk laporan tetap mengikuti aturan per menu.

**Satu approval FDL bisa menghasilkan nol, satu, atau beberapa hasil.** Contohnya, jika order Lingkungan Hidup hanya memuat Suhu, Kelembaban dan SO2, Approve FDL mengolah Suhu dan Kelembaban. SO2 jalur Spektro diproses saat analis submit. Jika approval Iklim baru mencakup dua dari tiga pengukuran, dua FDL tersebut bisa berstatus approved sementara hasil akhir belum terbentuk.

### Kapan hasil dibuat?

| Kelompok | Aturan yang perlu dipertahankan | Paket |
|---|---|---|
| Lingkungan Hidup dan Lingkungan Kerja | Cocokkan parameter order dengan daftar target. Satu persetujuan bisa menghasilkan beberapa nilai. Pertukaran Udara pada Lingkungan Kerja dihitung dari kelompok detail terkait. | P3 |
| Direct Lain | Hitung data yang telah disetujui per sampel dan parameter. Jumlah sebelumnya + 1 harus mencapai jumlah pengukuran dalam kelompok awalan shift. | P2 |
| Partikulat Meter | Periksa kelengkapan kelompok shift, kategori dan jenis PM, kemudian tunggu persetujuan yang memenuhi batas. Kelompok yang kurang data bisa ditolak dengan respons 400. | P2 |
| Iklim Panas dan Iklim Dingin | Hitung ketika jumlah persetujuan sebelumnya + 1 sama dengan jumlah pengukuran sampel. | P4 |
| Pencahayaan, Sinar UV, Medan Listrik dan Magnet | Proses pengukuran sesuai metode saat disetujui. Pencahayaan langsung menetapkan `lhps = 1`. | P5 |
| Kebisingan | Sesaat langsung mencari formula. Untuk 24 Jam sudah harus ada minimal 6 persetujuan sebelumnya, untuk 8 Jam minimal 7. | P6 |
| Kebisingan Personal dan Kebisingan Sound Meter | Personal menggunakan nilai yang sudah diinput serta NAB sesuai durasi. Sound Meter membutuhkan hasil pembacaan yang valid. | P6 |
| Getaran dan Getaran Personal | Gunakan hasil per titik dan satuan sesuai kategori atau keluaran formula personal. | P7 |

### Alur yang dituju

```mermaid
flowchart TD
    A["Petugas mengonfirmasi Approve FDL"] --> B{"Data dan order dapat diidentifikasi?"}
    B -->|Tidak| X["Tampilkan kesalahan dan batalkan perubahan"]
    B -->|Ya| C{"Aturan menu mengizinkan approval?"}
    C -->|Tidak| X
    C -->|Ya| D{"Ada parameter yang siap dihitung?"}
    D -->|Belum atau tidak ada target| E["Simpan status dan audit FDL saja"]
    D -->|Ya| F["Hitung per parameter atau kelompok pengukuran"]
    F --> G{"Hasil dan referensi sumber valid?"}
    G -->|Tidak| X
    G -->|Ya| H["Simpan status FDL, header yang diperlukan dan hasil_analisa_udara dalam satu transaksi"]
    H -->|Gagal| X
    H -->|Berhasil| I["Perbarui daftar FDL dan kirim notifikasi sesuai menu"]
    E --> K["Perbarui daftar FDL dan notifikasi sesuai menu tanpa hasil baru"]
    I --> J["WS Final dapat membaca hasil yang sudah terbentuk"]
```

## Charter project

**Judul**

Penyimpanan Hasil Pengujian Udara ke Satu Tabel saat Approve Data Lapangan

**Tipe**

Feature

**Prioritas**

Normal

**Ringkasan bisnis**

Saat ini setiap menu Data Lapangan Udara menyimpan hasil dengan cara berbeda. Sebagian menu menyimpan nilai yang sama di dua tabel. Tim perlu menyatukan penyimpanan agar asal pengukuran, nilai asli, satuan dan riwayat persetujuan dapat ditelusuri dari satu hasil. Petugas tetap bekerja dengan alur yang sama dan tim Technical Control tetap menerima hasil yang sesuai.

**Ruang lingkup**

Persetujuan baru dari 14 menu Web pada tabel di atas, termasuk persetujuan bertahap, persetujuan ulang, audit dan penyesuaian sumber data di menu yang memakai hasil tersebut. Data lapangan mentah dan header yang masih diperlukan untuk relasi tetap dipertahankan.

**Di luar tahap ini**

LIMS, perubahan form input sampler, perubahan rumus atau satuan, Input Analyst, Worksheet, impor, Subkontrak, pemindahan data historis, serta perubahan alur WS Final, TQC dan Draft LHP. FDL pendukung seperti Debu Personal, Mikrobiologi, Senyawa Volatile dan Sound Meter/LSM tidak diberi penulisan hasil baru. Ergonomi mempunyai jalur header tersendiri.

**Acceptance criteria**

- [ ] AC1. Setelah dialihkan, ke-14 menu menyimpan hasil baru hanya di `hasil_analisa_udara` tanpa menulis nilai ke `ws_value_udara` atau `ws_value_lingkungan`.
- [ ] AC2. Dengan input yang sama, nilai, satuan, pembulatan, titik ukur dan nilai ambang batas (NAB) sesuai sistem sebelumnya.
- [ ] AC3. Pengukuran bertahap baru menghasilkan nilai saat syarat menu terpenuhi.
- [ ] AC4. Approve berulang atau bersamaan tidak menggandakan hasil maupun menimpa hasil lain.
- [ ] AC5. Setiap hasil dapat ditelusuri ke order, parameter, input FDL, percobaan, petugas dan waktu persetujuan.
- [ ] AC6. Jika perhitungan atau penyimpanan wajib gagal, seluruh perubahan dari aksi tersebut dibatalkan.
- [ ] AC7. Hasil lama dan baru tetap dapat digunakan di Rekap Analyst, WS Final, TQC dan Draft LHP sesuai alur masing-masing.

## Pembagian kerja untuk dua programmer

| Paket | Penanggung jawab | Hasil kerja | Ketergantungan |
|---|---|---|---|
| P1 | Programmer A | Mekanisme penyimpanan bersama | Mulai langsung |
| P2 | Programmer B | Direct Lain dan Partikulat Meter | P1 untuk integrasi |
| P3 | Programmer A | Lingkungan Hidup dan Lingkungan Kerja | P1 |
| P4 | Programmer B | Iklim Panas dan Iklim Dingin | P1 |
| P5 | Programmer A | Pencahayaan, Sinar UV, Medan Listrik dan Magnet | P1 |
| P6 | Programmer B | Tiga menu Kebisingan | P1 |
| P7 | Programmer A | Getaran dan Getaran Personal | P1 |
| P8 | Programmer B | Pembacaan hasil di Rekap Analyst dan WS Final | P1 dan contoh hasil tiap metode |
| P9 | Programmer A | Pembacaan hasil di TQC dan Draft LHP | Pemetaan hasil dari P8 |
| P10 | Programmer B | Uji 14 menu dan verifikasi pengalihan | Siapkan pembanding dari awal, tutup setelah P1–P9 |

Masing-masing memegang tujuh menu. Programmer A menjadi pemilik kode penyimpanan bersama. Programmer B dapat langsung menyiapkan contoh data, hasil pembanding, dan pengujian kondisi shift sebelum P1 selesai. Sepakati format masukan P1 di awal. Masing-masing memperbaiki temuan pada menu miliknya.

## Instruksi kerja

Acuan backend berada di `app/Http/Controllers/api/`. Halaman Web berada di `src/pages/sampling/data-lapangan/`. Tetap gunakan `POST /api/route` dan `X-Slice` yang ada. Semua method pembentuk hasil di bawah bernama `approve`, kecuali `FdlLingkunganKerjaController::approveData`.

**Checklist wajib untuk tiap menu P2–P7**

- [ ] Simpan contoh input dan hasil lama sebelum mengalihkan menu di lingkungan uji. Bandingkan jumlah hasil, nilai, presisi, satuan dan status pada input yang sama.
- [ ] Setelah pengalihan, pastikan Approve hanya menulis nilai melalui P1. Periksa juga bahwa baris lama di kedua tabel WS tidak ikut berubah.
- [ ] Telusuri hasil sampai ke seluruh ID FDL pembentuknya, petugas dan waktu Approve. Uji klik ganda, Reject lalu Approve ulang sesuai aturan menu. Pastikan riwayat, koreksi dan pilihan TC tetap terlindungi.
- [ ] Simulasikan gagal simpan setelah perubahan status. Periksa bahwa status, header dan hasil kembali seperti sebelum aksi, tanpa notifikasi sukses.

### P1 - Satukan cara menyimpan hasil Approve FDL Udara

**Programmer A · AC1, AC4, AC5, AC6**

**Kerjakan** service bersama untuk menyimpan hasil ke `hasil_analisa_udara`. Controller masing-masing menu tetap menentukan kapan hasil boleh dibuat dan menjalankan formula. Service menerima hasil per parameter beserta input dan referensi FDL. Satu percobaan untuk satu parameter disimpan dalam satu baris, termasuk jika ada beberapa titik ukur atau satuan.

**Alur teknis**

1. Cocokkan [skema target](../database/migrations/2026_12_09_000000_create_hasil_analisa_udara_table.php#L11) dengan lingkungan uji dan format data migrasi yang sudah tersedia. Sepakati nilai `sumber_analisa` dan bentuk `referensi_analisa`. Gunakan identitas pengukuran mandiri atau kelompok yang menghasilkan satu nilai. Hindari ID baris terakhir untuk hasil gabungan.
2. Gunakan kunci unik `id_order_detail + id_parameter + sumber_analisa + referensi_analisa + percobaan_ke`. Cocokkan order dengan sumber FDL. Jika ada beberapa kandidat, jangan memilih baris pertama secara otomatis. Permintaan yang diulang tidak menaikkan nomor percobaan.
3. Simpan referensi dan input perhitungan di `input_analis`. Pertahankan kunci `hasilN`, satuan, nilai asli terstruktur dan NAB di `hasil_analisa` sesuai metode. Simpan jenis analisa, identitas sampel, parameter, waktu, status dan pelaku sesuai asalnya. Pisahkan `is_approved`, `lhps`, audit atasan dan audit TC. Jangan mengisi petugas TC dari petugas FDL atau menghapus koreksi yang sudah ada.
4. Dalam satu transaksi, kunci kelompok pengukuran, periksa ulang status, hitung jumlah persetujuan sah, lalu simpan status, header dan seluruh hasil. Batalkan transaksi pada setiap kegagalan, termasuk respons validasi setelah perubahan status. Kirim notifikasi sukses yang berlaku setelah commit.
5. Siapkan cara mengaktifkan penyimpanan baru per menu di lingkungan uji. Saat aktif, gunakan satu tujuan penulisan nilai. Pastikan hasil tetap dapat ditelusuri dari header yang dipakai pembaca lama. Dokumentasikan kebutuhan penyesuaian pembaca untuk P8.

**Selesai jika**

- [ ] Programmer B dapat memakai service dengan contoh satu pengukuran, satu kelompok pengukuran dan satu approval berisi dua parameter. Sertakan contoh input dan isi baris yang diharapkan untuk ketiganya.
- [ ] Dua permintaan identik untuk satu parameter menghasilkan satu baris dan tidak mengubah audit persetujuan yang sudah sah.
- [ ] Dua order atau parameter berbeda dengan nomor sampel sama tidak saling menimpa. Identitas ambigu menghasilkan pesan yang dapat ditindaklanjuti.
- [ ] Simulasi gagal menyimpan parameter kedua membatalkan seluruh perubahan dari aksi yang sama. Nilai nol, teks dan JSON tetap terbaca.

### P2 - Simpan hasil Direct Lain dan Partikulat Meter sesuai kelompok pengukuran

**Programmer B · AC1–AC6**

**Kerjakan** penggantian `WsValueUdara::updateOrCreate` di kedua method `approve` dengan service P1. Simpan daftar ID pengukuran yang dipakai formula, shift, parameter, hasil dan satuan di `hasil_analisa_udara`.

**Alur teknis**

1. Di [Direct Lain](../app/Http/Controllers/api/FdlDirectLainController.php#L137), kelompokkan input formula berdasarkan sampel, parameter dan awalan shift. Hitung persetujuan sebelumnya per sampel dan parameter. Jalankan formula ketika jumlah tersebut ditambah satu mencapai atau melebihi jumlah anggota kelompok.
2. Di [Partikulat Meter](../app/Http/Controllers/api/FdlPartikulatMeterController.php#L154), bandingkan jumlah anggota kelompok shift dengan total pengukuran sampel dan parameter. Jika kurang, kembalikan 400 dan batalkan perubahan. Jika lengkap, hitung setelah jumlah persetujuan termasuk aksi ini mencapai total dan jenis PM diizinkan. PM 10 dan PM 2.5 varian 24 Jam hanya berlaku pada `27-Udara Lingkungan Kerja`.
3. Hubungkan ke P1. Direct Lain memakai `hasil1–5`, `hasil15–17` dan `hasil23`. Partikulat memakai `hasil1/2/16/17`. Pertahankan satuan dan data perhitungan kelompok.

**Selesai jika**

- [ ] Untuk tiga pengukuran Direct Lain dalam satu shift tanpa pengukuran lain, dua approval pertama belum menghasilkan nilai. Approval ketiga menghasilkan satu baris.
- [ ] Uji dua awalan shift pada sampel dan parameter yang sama. Bandingkan ID anggota yang masuk formula, jumlah persetujuan dan waktu munculnya hasil dengan sistem lama.
- [ ] Kelompok PM kurang data mengikuti penolakan 400 tanpa perubahan parsial. Uji PM 24 Jam untuk kategori yang menerima dan yang mengecualikannya.
- [ ] Persetujuan ulang maupun bersamaan pada kelompok yang sama tidak menggandakan hasil.

### P3 - Simpan hasil per parameter Lingkungan Hidup dan Lingkungan Kerja

**Programmer A · AC1–AC6**

**Kerjakan** penggantian tiga blok yang menulis ke `ws_value_udara` dan `ws_value_lingkungan` dengan service P1. Ubah satu blok di `approve` Lingkungan Hidup dan dua blok di `approveData` Lingkungan Kerja. Simpan satu baris di `hasil_analisa_udara` per parameter Direct yang menghasilkan nilai.

**Alur teknis**

1. Petakan blok [Lingkungan Hidup](../app/Http/Controllers/api/FdlLingkunganHidupController.php#L124), [Pertukaran Udara](../app/Http/Controllers/api/FdlLingkunganKerjaController.php#L210) dan [parameter Lingkungan Kerja lainnya](../app/Http/Controllers/api/FdlLingkunganKerjaController.php#L276). Pertahankan filter target order dan sumber detail lapangan.
2. Gunakan P1 untuk setiap parameter yang cocok. Suhu memakai `hasil12`, Kelembaban `hasil5`, Laju Ventilasi dan Kecepatan Angin `hasil8`, Pertukaran Udara `hasil18`. Jaga pembeda indoor/outdoor, STP 30, satuan dan pembulatan.
3. Pertahankan status serta audit FDL dan detailnya. Pastikan banyak detail Pertukaran Udara yang membentuk satu perhitungan tidak menghasilkan baris ganda. Periksa pembacaan hasil Lingkungan di [Rekap Analyst](../app/Http/Controllers/api/RekapAnalystController.php#L185).

**Selesai jika**

- [ ] Order berisi Suhu, Kelembaban dan SO2 menghasilkan dua nilai Direct. Order tanpa target Direct tetap bisa disetujui tanpa hasil baru.
- [ ] Uji indoor, outdoor dan beberapa detail Pertukaran Udara. Jumlah hasil, indeks, satuan dan nilai sama dengan pembanding.
- [ ] Tekanan Udara tanpa pemetaan nilai tidak diubah menjadi nol. Perbedaan konversi Kecepatan Angin dicatat untuk keputusan pemilik proses.

### P4 - Simpan hasil Iklim Panas dan Iklim Dingin setelah pengukuran lengkap

**Programmer B · AC1–AC6**

**Kerjakan** perubahan pada `approve` Iklim Panas dan Iklim Dingin. Selama jumlah pengukuran yang disetujui masih kurang, simpan status dan audit FDL saja. Saat jumlahnya sama dengan total pengukuran sampel, hitung dan simpan satu hasil gabungan di `hasil_analisa_udara` melalui P1 untuk metode tersebut.

**Alur teknis**

1. Pertahankan syarat jumlah persetujuan di [Iklim Panas](../app/Http/Controllers/api/FdlIklimPanasController.php#L191) dan [Iklim Dingin](../app/Http/Controllers/api/FdlIklimDinginController.php#L191).
2. Gunakan P1 untuk menyimpan `hasil1` dan `hasil2` terstruktur pada Iklim Panas, serta `hasil1` dan `hasil_asli` pada Iklim Dingin. Simpan konteks perhitungan dari pengukuran yang dipakai.

**Selesai jika**

- [ ] Dari tiga pengukuran, persetujuan pertama dan kedua hanya memperbarui FDL. Persetujuan ketiga menghasilkan satu hasil gabungan.
- [ ] Dua persetujuan terakhir yang datang bersamaan tetap menghasilkan satu hasil. Nilai JSON dapat dibaca tanpa pengodean ganda.
- [ ] Jika formula gagal pada persetujuan terakhir, dua persetujuan sebelumnya tetap tersimpan dan aksi terakhir tidak selesai sebagian.

### P5 - Simpan hasil Pencahayaan, Sinar UV dan Medan Listrik dan Magnet

**Programmer A · AC1, AC2, AC4, AC5, AC6**

**Kerjakan** penggantian penyimpanan `WsValueUdara` pada `approve` ketiga menu dengan service P1. Simpan seluruh titik dan nilai ambang batas (NAB) untuk parameter yang sama dalam satu baris `hasil_analisa_udara`.

**Alur teknis**

1. Di [Pencahayaan](../app/Http/Controllers/api/FdlCahayaController.php#L143), pertahankan hasil formula, satuan, `is_approved = 1` dan `lhps = 1`. Di [Sinar UV](../app/Http/Controllers/api/FdlSinarUVController.php#L167), simpan nilai mata, siku dan betis pada `hasil1/2/3` serta NAB.
2. Di [Medan LM](../app/Http/Controllers/api/FdlMedanLMController.php#L179), jaga `hasil1`, `hasil_asli` dan NAB yang relevan. Cocokkan `hasil24/25/26` dan `frekuensi` dari formula dengan data uji. Keempat atribut ini dipakai controller tetapi tidak terlihat sebagai kolom di WS lama yang diperiksa.
3. Gunakan identitas sumber yang tepat melalui P1. Verifikasi nilai terstruktur dan satuan terhadap tampilan detail.

**Selesai jika**

- [ ] Pencahayaan tetap terpilih untuk laporan. Sinar UV mempertahankan urutan tiga titik dan NAB.
- [ ] Contoh Medan LM biasa dan Power Density dapat ditelusuri sampai ke keluaran formula. Kolom tambahan yang tersedia tidak hilang.
- [ ] Dua parameter dengan nomor sampel sama tidak saling mengganti. Hasil belum bisa dinyatakan setara bila pembanding Medan LM belum disepakati.

### P6 - Simpan hasil Kebisingan, Kebisingan Personal dan Kebisingan Sound Meter

**Programmer B · AC1–AC7**

**Kerjakan** perubahan pada `approve` ketiga menu Kebisingan agar hasil masuk ke `hasil_analisa_udara` melalui P1. Bedakan sumber pengukuran umum, Personal dan Sound Meter meskipun nomor sampelnya sama.

**Alur teknis**

1. Di [Kebisingan](../app/Http/Controllers/api/FdlKebisinganController.php#L176), hitung Sesaat langsung saat formula tersedia. Untuk 24 Jam, hitung mulai persetujuan ke-7. Untuk 8 Jam, hitung mulai persetujuan ke-8. Simpan `hasil1`, `hasil2` dan satuan sesuai keluaran formula.
2. Di [Kebisingan Personal](../app/Http/Controllers/api/FdlKebisinganPersonalController.php#L185), `approveData` hanya menyimpan nilai unggahan dan nama file. Hubungkan P1 pada `approve` yang menggunakan `value_kebisingan` dan menghitung NAB dari durasi. Pertahankan penanda personal.
3. Di [Kebisingan Sound Meter](../app/Http/Controllers/api/FdlKebisinganSoundMeterController.php#L92), validasi hasil pembacaan dan simpan `hasil1` dalam dBA. Sesuaikan [viewDetail](../app/Http/Controllers/api/FdlKebisinganSoundMeterController.php#L514) agar kolom `lsm` tetap terisi dari hasil baru. Pertahankan jalur [Sound Meter/LSM](../app/Http/Controllers/api/FdlSoundMeterController.php#L91) yang hanya menyetujui FDL.

**Selesai jika**

- [ ] Uji Sesaat, persetujuan ke-6 dan ke-7 untuk 24 Jam, serta ke-7 dan ke-8 untuk 8 Jam. Pastikan hasil muncul sesuai ambang.
- [ ] Konfirmasi unggahan Personal belum menghasilkan baris akhir. Approve menghasilkan satu nilai dengan NAB yang sesuai.
- [ ] Tanpa pembacaan yang valid, Sound Meter mengembalikan 422. Setelah berhasil, buka ulang detail dan cocokkan nilai LSM meski tidak ada baris WS lama. Ketiga sumber Kebisingan tidak saling menimpa.

### P7 - Simpan hasil Getaran dan Getaran Personal sesuai titik ukur

**Programmer A · AC1, AC2, AC4, AC5, AC6**

**Kerjakan** penggantian penyimpanan `WsValueUdara` pada `approve` Getaran dan Getaran Personal dengan service P1. Simpan hasil kedua metode secara terpisah di `hasil_analisa_udara` meskipun nomor sampelnya sama.

**Alur teknis**

1. Pertahankan konversi satuan serta pemilihan kategori dan titik di [Getaran](../app/Http/Controllers/api/FdlGetaranController.php#L151). Di [Getaran Personal](../app/Http/Controllers/api/FdlGetaranPersonalController.php#L160), gunakan keluaran formula yang ada.
2. Hubungkan keduanya dengan P1. Simpan nilai di `hasil1` sesuai struktur masing-masing. Pastikan identitas sumber membedakan kedua metode.

**Selesai jika**

- [ ] Untuk input tangan dan pinggang, hasil hanya memuat kedua titik tersebut. Ketika input betis tersedia, cocokkan percepatan dan kecepatan di ketiga titik dengan hasil lama.
- [ ] Getaran Personal menyimpan keluaran formula personal pada `hasil1` dan dapat ditelusuri ke FDL personal yang sesuai.
- [ ] Approve ulang pada satu sumber tidak menggandakan hasil atau memengaruhi sumber personal lainnya.

### P8 - Tampilkan hasil Approve FDL di Rekap Analyst dan WS Final

**Programmer B · AC2, AC4, AC5, AC7**

**Kerjakan** penyesuaian pembacaan nilai dan tindakan pada hasil Direct. Pertahankan format respons, akses dan mekanisme persetujuan yang dipakai Web.

**Alur teknis**

1. Petakan sumber hasil setiap metode di [Rekap Analyst](../app/Http/Controllers/api/RekapAnalystController.php#L140) dan WS Final terkait, termasuk [Lingkungan Hidup](../app/Http/Controllers/api/WsFinalUdaraUdaraLingkunganHidupController.php#L187) dan [Lingkungan Kerja](../app/Http/Controllers/api/WsFinalUdaraUdaraLingkunganKerjaController.php). Periksa relasi `ws_udara` dan `ws_value_linkungan` yang dipakai saat ini.
2. Gunakan identitas P1 dan relasi header untuk menemukan percobaan yang tepat. Baca nilai baru jika tersedia untuk percobaan itu. Pertahankan pembacaan lama untuk hasil yang belum dialihkan. Jika kedua sumber mewakili percobaan yang sama, tampilkan sekali. Catat selisih untuk diperiksa sebelum pengalihan.
3. Pastikan pilih atau batal pilih LHPS, koreksi dan Reject tetap mengarah ke hasil yang dipilih. Simpan koreksi hasil baru terpisah dari nilai asli. Periksa nilai yang diteruskan ke [WsFinalApprovalService](../app/Services/WsFinalApprovalService.php) saat persetujuan sampel.

**Selesai jika**

- [ ] Uji hasil lama saja, hasil baru tanpa baris WS dan satu percobaan yang ada di kedua sumber. Nilai tampil sekali dengan satuan yang benar.
- [ ] Dua percobaan sah tetap dapat dibedakan. Koreksi satu percobaan menjadi nol tidak mengubah nilai asli atau percobaan lain.
- [ ] Pilih dan batalkan pilihan parameter, lalu buka ulang detail. Status dan hasil untuk TQC sesuai pilihan terakhir yang sah.

### P9 - Pertahankan hasil pilihan WS Final di TQC dan Draft LHP

**Programmer A · AC2, AC5, AC7**

**Kerjakan** penyesuaian sumber nilai pada detail TQC dan pembuatan Draft LHP untuk kategori yang menerima hasil dari 14 menu.

**Alur teknis**

1. Gunakan pemetaan P8 pada jalur yang masih mengambil nilai langsung dari WS lama. Periksa [TQC Lingkungan Hidup](../app/Http/Controllers/api/TqcUdaraLingkunganHidupController.php#L385), [TQC Kebisingan](../app/Http/Controllers/api/TqcKebisinganController.php#L50) dan kategori terkait. Cocokkan hasil dengan pilihan yang sah sesuai aturan tiap kategori.
2. Untuk draft baru, pertahankan pemilihan indeks satuan dan urutan koreksi terhadap nilai asli di [Ambient](../app/Http/Controllers/api/DraftUdaraAmbientController.php#L944) dan [ULK](../app/Http/Controllers/api/DraftUlkController.php#L1006). Periksa juga struktur per titik pada [Getaran](../app/Http/Controllers/api/DraftUdaraGetaranController.php#L716) dan metode khusus lainnya.
3. Pertahankan nilai detail draft yang sudah tersimpan. Isi detail baru hanya sesuai perilaku menu saat ini. Jaga aturan Approve dan Reject TQC.

**Selesai jika**

- [ ] Hasil baru tanpa baris WS lama dapat diteruskan dari WS Final ke TQC hingga Draft LHP yang sesuai.
- [ ] Uji nilai asli, koreksi nol, perubahan satuan dan data beberapa titik. Nilai dan presisi sesuai pembanding per kategori.
- [ ] Membuka kembali draft lama tidak mengganti nilai yang telah disimpan. Approve dan Reject TQC tetap menghasilkan status seperti sebelumnya.

### P10 - Buktikan hasil 14 menu tetap terbaca sebelum pengalihan

**Programmer B · AC1–AC7**

**Kerjakan** pengujian seluruh 14 menu di lingkungan uji. Isi satu baris bukti per menu pada lembar verifikasi di bawah. Jika ada selisih, catat hasil lama, hasil baru, langkah reproduksi dan PIC perbaikan. Uji ulang setelah diperbaiki.

**Alur teknis**

1. Siapkan satu contoh normal per menu dan kasus batas dari P1–P7. Jalankan alur lama dan baru dengan input setara di lingkungan uji terpisah. Catat menu, ID FDL, order, parameter, status, jumlah hasil, nilai, satuan dan bukti tampilan.
2. Periksa daftar pending dan approved, audit, notifikasi yang sebelumnya aktif, serta Reject lalu Approve ulang. Bedakan pembatalan persetujuan dari pengembalian data ke sampler. Jangan otomatis menghapus hasil yang sudah dikoreksi atau dipilih TC.
3. Uji data lama saja, data baru saja, serta data dari kedua sumber untuk hasil yang sama. Periksa Rekap Analyst, WS Final, TQC dan Draft LHP yang relevan. Uji khusus hasil baru tanpa baris di kedua WS lama agar ketergantungan lama terlihat.
4. Periksa bahwa approval di Debu Personal, Mikrobiologi, Senyawa Volatile, LSM dan jalur LIMS tetap berperilaku seperti sebelumnya. Catat per menu apakah jalur tulis lulus, pembaca masih perlu penyesuaian, atau menu siap dialihkan. Sertakan bukti dan penanggung jawab tindak lanjut.

**Selesai jika**

- [ ] Tersedia hasil uji untuk 14 menu. Setiap nilai baru dapat ditelusuri ke sumber FDL, parameter dan order yang sesuai.
- [ ] Klik ulang, approval bersamaan, gagal kalkulasi, reject dan approve ulang sudah diuji. Tidak ada notifikasi sukses palsu atau nilai ganda.
- [ ] Untuk setiap menu yang dinyatakan siap, alur baru menulis hasil hanya ke `hasil_analisa_udara`. Pembaca menampilkan hasil lama dan baru dengan benar, termasuk koreksi dan draft yang sudah tersimpan.

### Lembar verifikasi P10

Isi kolom bukti dengan tautan hasil uji atau ID kasus, lalu catat status **Lulus** atau **Tertahan** beserta alasan dan PIC perbaikan. Setiap baris juga wajib memenuhi checklist P2–P7 dan pengujian P8–P9 yang relevan.

| Menu | Paket | Kasus pembeda yang harus dibuktikan | Bukti | Status |
|---|---|---|---|---|
| Direct Lain | P2 | Dua awalan shift pada satu sampel dan parameter, ulangi approval terakhir | — | Belum diuji |
| Partikulat Meter | P2 | Data kurang menghasilkan 400, PM 24 Jam mengikuti kategori | — | Belum diuji |
| Lingkungan Hidup | P3 | Suhu, Kelembaban dan SO2 menghasilkan dua nilai Direct | — | Belum diuji |
| Lingkungan Kerja | P3 | Beberapa detail Pertukaran Udara menghasilkan satu nilai per kelompok | — | Belum diuji |
| Iklim Panas | P4 | Dari tiga pengukuran, hasil baru muncul pada persetujuan ketiga | — | Belum diuji |
| Iklim Dingin | P4 | Gagal pada persetujuan terakhir, ulangi dan cocokkan hasil serta data asli | — | Belum diuji |
| Pencahayaan | P5 | Hasil sah langsung terpilih untuk laporan | — | Belum diuji |
| Sinar UV | P5 | Urutan mata, siku dan betis serta NAB sesuai | — | Belum diuji |
| Medan Listrik dan Magnet | P5 | Bandingkan parameter biasa dan Power Density termasuk frekuensi | — | Belum diuji |
| Kebisingan | P6 | Sesaat, 24 Jam ke-6/7 dan 8 Jam ke-7/8 saat formula tersedia | — | Belum diuji |
| Kebisingan Personal | P6 | Unggah tanpa hasil akhir, lalu Approve dengan NAB sesuai durasi | — | Belum diuji |
| Kebisingan Sound Meter | P6 | Pembacaan kosong ditolak, nilai sah tampil di detail LSM | — | Belum diuji |
| Getaran | P7 | Bandingkan dua dan tiga titik serta konversi satuan | — | Belum diuji |
| Getaran Personal | P7 | Hasil formula personal tetap terpisah dari Getaran | — | Belum diuji |

## Batas pengalihan dan keputusan bisnis

**Usulan pelaksanaan.** Uji pengalihan per menu. Jika hasil baru belum bisa digunakan tanpa baris di WS lama, tandai menu Tertahan dan perbaiki jalur terkait sebelum mengalihkannya. Jika muncul selisih setelah pengalihan, hentikan pengalihan menu tersebut dan cocokkan hasil yang sudah masuk sebelum kembali ke jalur lama. Tutup charter setelah 14 menu lulus dan AC1–AC7 terpenuhi.

| Hal yang perlu dipastikan | Arahan untuk dua programmer |
|---|---|
| Tekanan Udara dan Kecepatan Angin | Daftar target memuat Tekanan Udara tanpa pemetaan hasil. Kecepatan Angin pada Lingkungan Kerja dikali 3,6 dengan label m/s. Catat pembanding dan minta keputusan pemilik proses sebelum mengubah rumus atau satuan. |
| Referensi lintas shift | Lingkup hitungan dan lingkup data formula Direct Lain atau Partikulat bisa berbeda. Uji sampel lintas shift dan pastikan satu hasil mewakili kelompok yang disepakati. |
| Reject setelah WS Final | Beberapa handler hanya mengembalikan status FDL. Pastikan keputusan untuk nilai yang sudah dikoreksi atau dipilih TC sebelum mengaktifkan perubahan yang dapat menimpanya. |
| Penugasan | Nama kedua programmer, tanggal target dan estimasi diisi oleh penanggung jawab tim. |

Dokumen ini berisi rancangan pekerjaan dari pembacaan kode. Checklist merupakan target pengujian tim, belum merupakan hasil UAT.
