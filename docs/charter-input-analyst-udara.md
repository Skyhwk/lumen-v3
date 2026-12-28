# Project 1 — Penyimpanan Hasil Input Analyst Udara ke Tabel Baru

## Pembagian kerja

**80 task dalam 13 kelompok.** Gunakan T01–T80 untuk penugasan. P01–P13 mengelompokkan pekerjaan dari charter sebelumnya. Nomor task menunjukkan urutan referensi. Pekerjaan paralel mengikuti kolom dependensi.

| Kelompok | Fokus | Task | Jumlah |
|---|---|---|---|
| P01 | Petakan jalur submit dan siapkan data pembanding | T01–T03 | 3 |
| P02 | Tetapkan kontrak data dan identitas pengujian Udara | T04–T07 | 4 |
| P03 | Bangun penyimpanan transaksional untuk Input Analyst Udara | T08–T14 | 7 |
| P04 | Simpan hasil Spektro UV-VIS, ICP dan Gravimetri jalur Lingkungan | T15–T23 | 9 |
| P05 | Simpan hasil Debu Personal dan Dust Fall | T24–T31 | 8 |
| P06 | Simpan hasil Mikrobiologi Udara per shift dan indeks | T32–T36 | 5 |
| P07 | Simpan hasil Other Udara dan koreksi subkontrak | T37–T39 | 3 |
| P08 | Uji submit dan pemuatan ulang daftar Input Analyst | T40–T42 | 3 |
| P09 | Sinkronkan status Worksheet, koreksi dan pilihan WS Final | T43–T59 | 17 |
| P10 | Bandingkan nilai per satuan dan MDL di WS Final serta TQC | T60–T68 | 9 |
| P11 | Siapkan pembuktian hasil dari Draft sampai LHP | T69–T74 | 6 |
| P12 | Jalankan pengujian integrasi dan rekonsiliasi per metode | T75–T78 | 4 |
| P13 | Aktifkan bertahap dan uji pemulihan jalur lama | T79–T80 | 2 |

### Bisa langsung dimulai

- T01 · QA · Rekam submit lama per STP
- T02 · Backend · Petakan sumber header dan nilai lama
- T04 · Backend · Verifikasi skema hasil_analisa_udara
- T05 · Backend · Tetapkan format sumber dan referensi historis
- T40 · Frontend · Uji pengiriman form dinamis per metode
- T60 · Backend · Petakan urutan baca nilai dan MDL per menu
- T69 · QA · Siapkan dokumen pembanding LHP lama

### Cara membagi pekerjaan

- Setelah T06, bagikan contoh JSON ke tim metode. Pemetaan dan uji dengan contoh data dapat berjalan saat T14 masih dikembangkan. T14 diperlukan saat menyambungkan penulisan nyata.
- Contoh alur ICP setelah kontrak siap adalah T15 dan T16 untuk dasar bersama, T19 untuk input ICP, T22 untuk integrasi, T48 dan T49 untuk tindakan Worksheet. Uji jalur laporan sesuai kategori sampel. Lihat dependensi setiap task untuk prasyarat lengkap.
- Untuk perubahan pada helper yang sama, pisahkan pemetaan per metode dan tunjuk satu pengembang integrasi untuk menyatukan perubahan pada addValueParamApi. Jalankan kasus masing-masing cabang sesegera mungkin. Dependensi lintas metode menunjukkan syarat menutup task gabungan.
- Setiap task selesai setelah kedua pemeriksaan lulus. Lampirkan contoh input dan keluaran tersamarkan untuk pemetaan, hasil tes serta ID baris untuk perubahan aplikasi, atau dokumen perbandingan untuk QA. Catat anomali lama secara terpisah.

## Charter project

### Judul

Penyimpanan Hasil Pengujian ke hasil_analisa_udara saat Submit Input Analyst Udara

### Tipe

Feature

### Prioritas

Normal

### Ringkasan bisnis

Saat ini hasil Input Analyst Udara tersimpan pada header dan tabel nilai yang berbeda menurut metode. Analis dan pemeriksa perlu menelusuri sampel, input, hasil per satuan, koreksi dan persetujuan dari pengujian yang sama. Perbedaan tempat penyimpanan menyulitkan penelusuran saat terdapat pengujian ulang atau beberapa hasil untuk satu parameter.

Setiap submit yang menghasilkan pengujian Udara harus mencatat hasil di `hasil_analisa_udara` dengan identitas yang dapat ditelusuri. Analis tetap bekerja menggunakan nomor sampel. Hasil yang diterima pelanggan harus sesuai dengan hasil yang dipilih dan disetujui hingga LHP.

### Ruang lingkup

- Input Analyst berdasarkan nomor sampel untuk Spektro UV-VIS, ICP, Gravimetri, Debu Personal, Dust Fall, Mikrobiologi dan Other kategori Udara. Direct Reading masuk hanya untuk Dust Fall yang disubmit dari Input Analyst.
- Termasuk pemeriksaan duplikat, retest yang didukung, status, koreksi dan kompatibilitas alur lanjutan untuk hasil yang berasal dari menu ini.
- Di luar cakupan adalah menu baru berbasis kode analisa, approval 14 menu Data Lapangan, impor instrumen, migrasi massal histori, perubahan rumus, perubahan format LHP dan penghentian seluruh tabel lama. Swab Test memiliki kategori tersendiri di controller dan hanya diuji regresi.
- Usulan transisi untuk Project 1 adalah menulis hasil baru bersama data lama yang masih diperlukan pembaca aktif dalam satu transaksi. Pembaca operasional tetap memakai jalur lama selama pembandingan. Peralihan seluruh pembaca dan penghentian penulisan lama memerlukan keputusan rilis terpisah.

### Acceptance criteria

- [ ] AC01 Analis dapat memilih kategori, metode, nomor sampel dan parameter seperti sebelumnya. Submit yang valid berhasil tanpa wajib mengisi kode analisa.
- [ ] AC02 Setiap pengujian Udara yang berhasil tercatat satu kali pada tabel baru dan terhubung ke order, parameter, metode, analis, waktu dan sumber yang tepat.
- [ ] AC03 Nilai input, shift, hasil per indeks, satuan, presisi, pembulatan dan catatan sesuai pembanding untuk setiap metode. Data wajib yang belum lengkap tidak menerbitkan hasil.
- [ ] AC04 Submit ulang, klik ganda dan dua permintaan bersamaan tidak menggandakan hasil. Retest yang sah dapat ditelusuri tanpa menghilangkan hasil awal.
- [ ] AC05 Hasil asli dan koreksi dapat dibedakan. Tampilan MDL untuk setiap satuan sesuai aturan pada tahap terkait, termasuk saat satu parameter memiliki beberapa nilai.
- [ ] AC06 Status awal, persetujuan otomatis atau manual, penolakan, penghapusan dan pemilihan hasil pelaporan sesuai tindakan yang didukung. Riwayat pelaku dan waktu dapat diperiksa.
- [ ] AC07 Kegagalan di salah satu tahap simpan tidak meninggalkan header, nilai, status atau hasil baru sebagian. Pengguna dapat memperbaiki input dan mengirim kembali.
- [ ] AC08 Worksheet, WS Final, TQC, Draft dan LHP tetap menampilkan hasil yang tepat. Hasil tersimpan pada draft lama tidak berubah akibat submit baru.
- [ ] AC09 Riwayat lama tetap terbaca. Kategori lain, hasil Direct, impor dan menu lain tidak ikut dialihkan atau terduplikasi.
- [ ] AC10 Tim dapat membandingkan hasil lama dan baru, menjelaskan setiap selisih dan mengembalikan jalur simpan lama tanpa menghapus hasil yang sudah masuk.

## Keputusan teknis untuk semua paket

### Alur yang harus dipertahankan

1. Di `src/pages/analyst/running/input-analyst/InputAnalyst.js`, muat kategori dan template melalui `getCategory` dan `getTemplate`. Gunakan `index` untuk daftar sampel dan parameter.
2. `ModalInputValue.js` menyusun input dinamis beserta `no_sample`, `id_stp`, `parameter`, `is_follow` dan pilihan `jenis_pengujian` yang tersedia. `handleSubmitModal` memanggil `InputParameterController.addValueParamApi` melalui X-Slice.
3. Di `app/Http/Controllers/api/InputParameterController.php`, pastikan kategori dari STP, order aktif dan parameter sesuai. Tentukan cabang sebelum menghitung. Validasi data lapangan, shift, formula, jenis pengujian dan hasil aktif sesuai cabang.
4. Jalankan perhitungan yang sama satu kali. Ambil input sebelum transformasi dan keluaran sebelum pemformatan tampilan. Petakan ke bentuk baru sekaligus bentuk lama yang masih diperlukan.
5. Simpan secara atomik, periksa hasil simpan dan kirim respons setelah commit. Muat ulang daftar agar parameter yang sudah diproses mengikuti aturan menu lama.
6. Saat hasil berubah di Worksheet dan WS Final, cocokkan ID sumber yang tepat. Bandingkan keluaran lama dan baru pada TQC dan Draft. Verifikasi dokumen LHP dari draft tersimpan.

### Pemetaan 43 kolom setelah migration

| Kelompok | Kolom | Aturan pengisian |
|---|---|---|
| ID hasil | id | Primary key otomatis untuk satu baris hasil. Gunakan untuk menargetkan perubahan yang tepat. |
| Order | id_order_detail, no_sampel, no_sampel_lama, tanggal_terima | Gunakan order aktif yang terverifikasi. Nomor lama hanya jika ada riwayat. |
| Parameter | id_parameter, nama_parameter, id_stp, jenis_analisa | Simpan ID dan nama saat pengujian. Validasi metode terhadap kategori. |
| Jenis | jenis_pengujian, is_personal | Simpan jenis yang diterima cabang. Isi personal hanya jika metodenya membedakan area dan personal. |
| Label | id_data_kode_analisa, kode_analisa | Nullable. Isi hanya bila relasinya terbukti tunggal. Jangan membuat kode atau mewajibkan scan. |
| Identitas | sumber_analisa, referensi_analisa | Ikuti nilai sumber dan pola referensi historis yang sudah diverifikasi. Referensi stabil, maksimal 100 karakter. |
| Input | input_analis, note | JSON input dan data pendukung terpakai, termasuk shift, faktor, asal pengukuran dan nilai antara yang diperlukan untuk audit. Simpan catatan analis terpisah. |
| Hasil | hasil_analisa | JSON hasil1 sampai hasilN sesuai indeks metode dan satuan yang tersedia. Pertahankan angka nol, operator dan posisi kosong. |
| Koreksi | input_koreksi, hasil_analisa_koreksi | Simpan masukan koreksi dan keluaran f_koreksi_N terpisah. Biarkan NULL jika belum ada. |
| Status | is_active, is_approved, lhps | Ikuti status aktual. Approval analis tidak otomatis memilih hasil LHP. |
| Audit | created_by, created_at, updated_by, updated_at | Identitas dari sesi dan waktu server. Hindari mengubah pembuat saat pembaruan. |
| Approval | approved_atasan_by, approved_atasan_at, approved_tc_by, approved_tc_at | Bedakan aksi atasan dan TC. Jangan mengarang pelaku saat otomatis. |
| Reject | notes_reject, rejected_by, rejected_at | Isi dari tindakan penolakan yang sah. |
| Retest | is_retest, notes_reject_retest | Ikuti penandaan hasil yang diminta diuji ulang. Jangan menyimpulkan status hanya dari akhiran referensi. |
| Hapus | deleted_by, deleted_at | Isi saat penghapusan logis bersama perubahan is_active. |
| Relasi lama | legacy_header_type, legacy_header_id, legacy_ws_value_udara_id, legacy_ws_value_lingkungan_id | Isi ID yang benar-benar terbentuk. Jangan masukkan ID Microbio ke kolom WS lain. |
| Migrasi | note_migrasi | Biarkan NULL pada input normal. Pertahankan catatan yang sudah ada saat koreksi histori. |

**Kunci unik** terdiri dari `id_order_detail`, `id_parameter`, `sumber_analisa`, `referensi_analisa`. Kolom `percobaan_ke` dan `tipe_percobaan` sudah dihapus. Pertahankan referensi histori berakhiran `#pN`. Jangan memakai akhiran sebagai bukti persetujuan retest.

**Contoh pembacaan MDL untuk QA.** Pada satu parameter, hasil1 bernilai 0.003 dengan MDL 0.005 dan hasil2 bernilai 0.12 dengan MDL 0.10. Pada jalur yang memakai MdlUdaraService, tampilan masing-masing adalah `<0.005` dan `0.12`. Bila f_koreksi_1 menjadi 0.007, tampilkan 0.007 untuk indeks 1 dan pertahankan hasil1 asli. Jika formula hanya menghasilkan teks beroperator, simpan teks tersebut dan input pendukung. Jangan menebak angka asli dari batas MDL.

## P01 — Petakan jalur submit dan siapkan data pembanding

### T01 — Rekam submit lama per STP

**QA** · Dependensi Langsung · AC01, AC03

**Area kerja** — InputAnalyst.js dan ModalInputValue.js

#### Kerjakan

1. Pilih sampel QA untuk UV-VIS, ICP, Gravimetri, Debu Personal, Dust Fall, Mikrobiologi dan Other.
2. Rekam request addValueParamApi serta status dan message pada sukses dan gagal.
3. Simpan input tersamarkan beserta kondisi awal agar dapat diputar ulang.

#### Selesai jika

- [ ] Setiap cabang aktif punya satu kasus valid dan satu kasus gagal.
- [ ] Kasus dapat dijalankan ulang dari salinan awal dengan respons sama.

### T02 — Petakan sumber header dan nilai lama

**Backend** · Dependensi Langsung · AC02, AC09

**Area kerja** — InputParameterController.addValueParamApi

#### Kerjakan

1. Telusuri setiap percabangan Udara berdasarkan STP, parameter dan jenis_pengujian.
2. Catat tabel, kolom relasi dan titik commit termasuk retest di luar helper.
3. Pisahkan insert baru, update subkontrak dan aksi yang hanya mengembalikan pesan.

#### Selesai jika

- [ ] Matriks mencakup WsValueUdara, WsValueLingkungan dan WsValueMicrobio.
- [ ] Tidak ada aksi tanpa hasil yang dianggap insert.

### T03 — Rekam nilai pembanding sampai laporan

**QA** · Dependensi T01, T02 · AC03, AC05, AC08

**Area kerja** — Database QA dan menu pelaporan

#### Kerjakan

1. Jalankan kasus valid dari kondisi bersih pada versi lama.
2. Ambil ID header, nilai per indeks, satuan, koreksi dan status sebelum serta sesudah approval.
3. Ikuti satu kasus per jalur laporan hingga PDF uji dan simpan rincian per parameter.

#### Selesai jika

- [ ] Setiap nilai dapat dicocokkan ke ID sumbernya.
- [ ] Tersedia kasus MDL, retest dan beberapa satuan pada satu parameter.

## P02 — Tetapkan kontrak data dan identitas pengujian Udara

### T04 — Verifikasi skema hasil_analisa_udara

**Backend** · Dependensi Langsung · AC02, AC09

**Area kerja** — Migration 2026_12_09 dan 2026_12_28

#### Kerjakan

1. Bandingkan definisi tabel di QA dengan matriks 43 kolom.
2. Periksa nullability, tipe JSON dan urutan kolom hasil_udara_sumber_unique.
3. Uji urutan migration pada database kosong terisolasi serta salinan skema lama.

#### Selesai jika

- [ ] Kedua skema akhir sama dan tidak memiliki percobaan_ke atau tipe_percobaan.
- [ ] Kunci identik ditolak dan referensi berbeda diterima.

### T05 — Tetapkan format sumber dan referensi historis

**Backend** · Dependensi Langsung · AC02, AC04, AC09

**Area kerja** — hasil_analisa_udara

#### Kerjakan

1. Baca kelompok sumber, tipe header dan pola referensi secara read-only.
2. Cocokkan contoh referensi biasa dan #pN terhadap ID sumber serta order.
3. Dokumentasikan pola yang dipakai untuk input baru tanpa kode analisa dan aturan pasangan ambigu.

#### Selesai jika

- [ ] Contoh histori dan contoh baru tidak bertabrakan.
- [ ] Tidak ada pembaruan referensi historis atau kewajiban scan.

### T06 — Tetapkan contoh JSON untuk pengembang metode

**Backend** · Dependensi T04, T05 · AC02, AC03, AC05

**Area kerja** — Kontrak input_analis dan hasil_analisa

#### Kerjakan

1. Pilih contoh histori dengan shift, angka 0, operator dan indeks kosong.
2. Tentukan daftar nilai input, hasilN, satuan, input_koreksi dan f_koreksi_N beserta tipe dan posisi NULL.
3. Bagikan contoh request dan keluaran per metode sebagai data uji bersama.

#### Selesai jika

- [ ] Data dapat dibaca ulang tanpa JSON berlapis.
- [ ] Indeks kosong tidak menggeser nilai berikutnya dan 0 tetap ada.

### T07 — Bedakan retry dari retest resmi

**Backend** · Dependensi T02, T05 · AC04, AC06

**Area kerja** — Aturan identitas pengujian

#### Kerjakan

1. Petakan sumber izin retest per metode dan kondisi yang menutup izin.
2. Tetapkan identitas stabil untuk retry, pengujian setelah hapus dan retest baru.
3. Buat tabel keputusan untuk hasil aktif, hasil nonaktif, izin terpakai dan riwayat tanpa pasangan.

#### Selesai jika

- [ ] Dua pengiriman kejadian sama memakai referensi sama.
- [ ] Retest berizin berbeda dari hasil awal dan tidak ditentukan dari #pN saja.

## P03 — Bangun penyimpanan transaksional untuk Input Analyst Udara

### T08 — Buat model hasil analisa Udara

**Backend** · Dependensi T04 · AC02, AC05

**Area kerja** — app/Models dan hasil_analisa_udara

#### Kerjakan

1. Ikuti model proyek untuk koneksi, nama tabel dan timestamp.
2. Atur konversi JSON, status dan tanggal sesuai skema tanpa mengubah nilai operator.
3. Batasi atribut internal dan uji simpan serta baca ulang di QA.

#### Selesai jika

- [ ] Field nullable tetap NULL dan catatan migrasi tidak berubah.
- [ ] Nilai array dan tipe angka sesuai contoh saat dibaca kembali.

### T09 — Batasi aktivasi per jalur Input Analyst

**Backend** · Dependensi T02 · AC01, AC09, AC10

**Area kerja** — InputParameterController.addValueParamApi

#### Kerjakan

1. Kenali asal menu dan kategori dari STP yang valid di server.
2. Tambahkan pengaturan nonaktif secara bawaan serta pilihan cabang per metode.
3. Arahkan cabang nonaktif ke perilaku lama tanpa memanggil penulis baru.

#### Selesai jika

- [ ] Aktivasi ICP saja tidak memengaruhi UV-VIS.
- [ ] Direct lapangan, impor, Air, Emisi, Padatan dan Swab Test terpisah tidak masuk.

### T10 — Validasi identitas order dan parameter

**Backend** · Dependensi T02, T05 · AC01, AC02

**Area kerja** — OrderDetail, Parameter dan STP

#### Kerjakan

1. Cocokkan no_sample dengan order aktif serta parameter order dan kategori metode.
2. Tolak hasil pencarian kosong atau ambigu dan periksa otorisasi pengguna.
3. Bentuk identitas dengan id_order_detail, no_sampel, tanggal_terima, id_parameter, nama_parameter dan id_stp.

#### Selesai jika

- [ ] Dua order bernomor sama tidak tertukar.
- [ ] Pengguna tanpa hak dan parameter di luar order tidak menghasilkan baris.

### T11 — Bentuk metadata hasil dan audit awal

**Backend** · Dependensi T06, T10 · AC02, AC06

**Area kerja** — Penyusunan baris hasil baru

#### Kerjakan

1. Ambil jenis_analisa, jenis_pengujian dan is_personal sesuai cabang.
2. Pasangkan label hanya jika relasi tunggal dan isi note, created_by serta created_at dari sumber sah.
3. Tetapkan status awal sesuai header termasuk approval otomatis dan biarkan metadata tahap berikut kosong.

#### Selesai jika

- [ ] Input tanpa label tersimpan tanpa kode buatan.
- [ ] Data audit dari request tidak dapat mengganti identitas sesi.

### T12 — Cegah duplikat pada submit bersamaan

**Backend** · Dependensi T07, T10 · AC04, AC09

**Area kerja** — Pemeriksaan sebelum insert

#### Kerjakan

1. Kunci order yang dipilih di dalam transaksi dan baca ulang header serta pasangan aktif.
2. Periksa referensi dan izin retest sesuai tabel keputusan sebelum membuat header.
3. Bedakan retry identik, konflik isi dan pelanggaran indeks unik tanpa menimpa hasil.

#### Selesai jika

- [ ] Dua koneksi serentak hanya membentuk satu kejadian.
- [ ] Perubahan nilai pada retry tidak mengganti hasil yang sudah disetujui.

### T13 — Simpan hasil baru beserta ID sumber lama

**Backend** · Dependensi T06, T08, T11 · AC02, AC03, AC05

**Area kerja** — Service penyimpanan yang diusulkan

#### Kerjakan

1. Terima hasil hitung yang sudah jadi dan daftar ID nyata dari cabang pemanggil.
2. Validasi kolom wajib dan pasangkan legacy_header_type, legacy_header_id serta ID WS yang tersedia.
3. Tulis satu baris dan kembalikan ID hasil tanpa commit mandiri.

#### Selesai jika

- [ ] Dua WS dari satu pengujian membentuk satu hasil.
- [ ] ID Microbio tidak masuk kolom WS Udara atau Lingkungan.

### T14 — Satukan transaksi header, nilai lama dan hasil baru

**Backend** · Dependensi T09, T12, T13 · AC04, AC07, AC10

**Area kerja** — Service transaksi Input Analyst

#### Kerjakan

1. Sediakan satu pemilik transaksi pada koneksi yang sama dan kunci sebelum penulisan.
2. Jalankan penyimpanan lama dan baru dengan hasil hitung yang sama lalu periksa kegagalan berupa exception maupun status gagal.
3. Rollback semua perubahan saat gagal dan kembalikan respons sukses hanya setelah commit.

#### Selesai jika

- [ ] Gagal setelah setiap titik tulis menyisakan nol perubahan.
- [ ] Retry setelah commit tidak menggandakan header atau nilai.

## P04 — Simpan hasil Spektro UV-VIS, ICP dan Gravimetri jalur Lingkungan

### T15 — Petakan sumber lapangan untuk HelperLingkungan

**Backend** · Dependensi T01, T06 · AC03

**Area kerja** — DetailLingkunganHidup, DetailLingkunganKerja dan DetailSenyawaVolatile

#### Kerjakan

1. Cocokkan nama parameter dan alias dengan pencarian helper.
2. Rekam sumber, tipe data dan nilai pengukuran yang benar-benar dipakai fungsi aktif.
3. Uji pemilihan ketika lebih dari satu sumber tersedia serta kondisi sumber wajib kosong.

#### Selesai jika

- [ ] Sumber yang terpilih sama dengan versi lama.
- [ ] Data wajib yang kurang tidak menghasilkan hasil final.

### T16 — Petakan keluaran C ke hasilN

**Backend** · Dependensi T06 · AC03, AC05

**Area kerja** — HelperLingkungan dan config/column_ws.php

#### Kerjakan

1. Baca batas indeks kedua tabel dari konfigurasi.
2. Petakan C ke hasil1 dan C1 ke hasil2 hingga salah satu rentang berakhir.
3. Salin satuan dan pisahkan nilai pengukuran pendukung dari hasil per indeks.

#### Selesai jika

- [ ] C kosong dan C1 berisi nol tetap menempatkan 0 pada hasil2.
- [ ] Indeks paling akhir sesuai batas konfigurasi tanpa pemotongan tambahan.

### T17 — Rekam absorbansi dan shift Spektro UV-VIS

**Backend** · Dependensi T15 · AC03, AC06

**Area kerja** — HelperLingkungan pada STP Spektro

#### Kerjakan

1. Ambil use_absorbansi, sampel, blanko dan catatan sebelum transformasi.
2. Susun input_analis mengikuti urutan data_shift untuk parameter biasa.
3. Petakan is_approved sesuai use_absorbansi tanpa mengisi approval TC.

#### Selesai jika

- [ ] Contoh absorbansi aktif dan nonaktif mengikuti header lama.
- [ ] Satu dan beberapa shift dapat direkonstruksi dari input tersimpan.

### T18 — Pertahankan pasangan shift O3

**Backend** · Dependensi T17 · AC03

**Area kerja** — Cabang isO3 di HelperLingkungan

#### Kerjakan

1. Identifikasi pasangan ks dan kb per shift sesuai array_chunk lama.
2. Rekam pasangan, durasi dan flow yang dipakai untuk setiap rerata.
3. Cocokkan keluaran dengan perhitungan lama termasuk jumlah data ganjil.

#### Selesai jika

- [ ] Dua pasangan berbeda tidak tercampur antarshift.
- [ ] Kasus tidak lengkap mengikuti validasi lama tanpa mengarang nilai.

### T19 — Petakan input dan shift ICP Udara

**Backend** · Dependensi T15 · AC03

**Area kerja** — InputParameterController.getShiftIcp dan HelperLingkungan

#### Kerjakan

1. Periksa kapan form memuat shift ICP dan nilai yang dikirim.
2. Ambil faktor, volume dan pengukuran yang dipakai per parameter dari input aktual.
3. Pertahankan pemilihan fungsi sesuai tipe data dan urutan shift.

#### Selesai jika

- [ ] Kasus satu dan beberapa shift cocok dengan pembanding ICP.
- [ ] Nilai kosong dan nol dapat dibedakan pada JSON input.

### T20 — Petakan penimbangan Gravimetri umum

**Backend** · Dependensi T15 · AC03

**Area kerja** — HelperLingkungan untuk Gravimetri Udara

#### Kerjakan

1. Pisahkan parameter umum dari Debu Personal dan Dust Fall.
2. Rekam w1, w2, b1, b2 dan volume bila digunakan oleh rumus.
3. Bandingkan nilai antara dan hasil tanpa pembulatan ulang.

#### Selesai jika

- [ ] Bobot dan blanko dapat dilacak ke hasil yang sama.
- [ ] Parameter khusus tidak melewati pemetaan umum.

### T21 — Hubungkan submit Spektro UV-VIS ke tabel baru

**Backend** · Dependensi T14, T16, T18 · AC02, AC03, AC06, AC07

**Area kerja** — HelperLingkungan cabang Spektro

#### Kerjakan

1. Gunakan hasil pemetaan absorbansi dan O3 bersama hasilN.
2. Simpan LingkunganHeader dan WsValueUdara melalui transaksi bersama tanpa mengaktifkan insert WS Lingkungan yang dikomentari.
3. Baca ulang hasil baru dan cocokkan ID, status approval serta satuan.

#### Selesai jika

- [ ] Kasus O3 dan non-O3 menghasilkan satu baris per pengujian.
- [ ] Gagal insert baru membatalkan header dan WS.

### T22 — Hubungkan submit ICP ke tabel baru

**Backend** · Dependensi T14, T16, T19 · AC02, AC03, AC07

**Area kerja** — HelperLingkungan cabang ICP

#### Kerjakan

1. Masukkan input shift ICP dan keluaran formula ke pemetaan umum.
2. Pasangkan header serta ID WsValueUdara yang dihasilkan dengan identitas ICP.
3. Aktifkan hanya ICP di QA dan cocokkan hasil per satuan.

#### Selesai jika

- [ ] Satu parameter dengan beberapa hasil tetap satu baris.
- [ ] Pengiriman ulang tidak membuat header kedua.

### T23 — Hubungkan submit Gravimetri umum ke tabel baru

**Backend** · Dependensi T14, T16, T20 · AC02, AC03, AC07

**Area kerja** — HelperLingkungan cabang Gravimetri

#### Kerjakan

1. Teruskan bobot serta hasilN yang dihitung sekali ke service.
2. Pasangkan header dan WS lama dengan ID hasil baru dalam transaksi bersama.
3. Uji pembeda parameter umum dan khusus saat pengaturan Gravimetri aktif.

#### Selesai jika

- [ ] Hasil umum dan presisi sama dengan versi lama.
- [ ] Debu Personal dan Dust Fall tidak ditulis dua kali.

## P05 — Simpan hasil Debu Personal dan Dust Fall

### T24 — Rekam pengukuran Debu Personal per shift

**Backend** · Dependensi T01, T06 · AC03

**Area kerja** — HelperDebuPersonal dan DataLapanganDebuPersonal

#### Kerjakan

1. Cocokkan parameter 633, 634, 635 dan 222 dengan master QA.
2. Ambil flow, total_waktu, tekanan_udara dan suhu setiap pengukuran.
3. Pertahankan rerata flow, tekanan dan suhu serta penjumlahan waktu dengan format lama.

#### Selesai jika

- [ ] Dua shift berbeda menghasilkan total waktu dan rerata yang sesuai.
- [ ] Sumber wajib kosong tidak menerbitkan nilai.

### T25 — Petakan hasil Debu Personal per satuan

**Backend** · Dependensi T24 · AC03, AC05

**Area kerja** — Keluaran HelperDebuPersonal

#### Kerjakan

1. Ambil satuan sebelum dilepas dari data Lingkungan.
2. Petakan C15 ke hasil16 dan C16 ke hasil17 tanpa menukar indeks.
3. Sertakan nilai pengukuran serta penanda personal sesuai sumber.

#### Selesai jika

- [ ] Nilai berbeda pada C15 dan C16 dibaca pada posisi benar.
- [ ] Nilai 0 tidak berubah menjadi NULL.

### T26 — Hubungkan Debu Personal ke transaksi baru

**Backend** · Dependensi T14, T25 · AC02, AC04, AC07

**Area kerja** — DebuPersonalHeader dan kedua WS

#### Kerjakan

1. Gunakan ID header yang baru dibuat dan kedua ID nilai aktual.
2. Simpan satu hasil baru dengan data pengukuran dari T24 dan pemetaan T25.
3. Uji ulang cabang duplikat dan paksa kegagalan pada WS kedua.

#### Selesai jika

- [ ] Dua WS menghasilkan satu hasil dengan relasi lengkap.
- [ ] Tidak ada header yatim ketika salah satu penulisan gagal.

### T27 — Validasi pasangan pemasangan dan pengambilan Dust Fall

**Backend** · Dependensi T01, T06 · AC03

**Area kerja** — HelperDustFall dan DetailLingkunganHidup

#### Kerjakan

1. Ambil pengukuran sampel dan parameter 223 atau 224 sesuai master.
2. Pisahkan pemasangan_alat dan pengambilan_alat termasuk aturan pengenalan lama bila keterangan kosong.
3. Pertahankan prasyarat jumlah data dan periksa pasangan sebelum rumus dipanggil.

#### Selesai jika

- [ ] Hanya pemasangan atau hanya pengambilan tidak menerbitkan hasil.
- [ ] Urutan pengambilan dan pemasangan terbalik tetap dicocokkan sesuai aturan lama.

### T28 — Petakan bobot dan hasil Dust Fall

**Backend** · Dependensi T27 · AC03, AC05

**Area kerja** — HelperDustFall

#### Kerjakan

1. Rekam bk1, bk2, bki1, bki2, vl serta pengukuran lapangan terkait.
2. Ambil hasil perhitungan yang sama untuk C5 dan hasil6.
3. Simpan satuan sesuai keluaran dan periksa presisi tanpa menghitung ulang.

#### Selesai jika

- [ ] Hasil6 sama dengan C5 pada sampel yang sama.
- [ ] Bobot awal dan akhir tidak tertukar.

### T29 — Simpan Dust Fall dari STP reguler

**Backend** · Dependensi T14, T28 · AC02, AC04, AC07

**Area kerja** — Pemanggilan HelperDustFall dari STP Udara

#### Kerjakan

1. Pertahankan pemeriksaan header aktif dan pilihan parameter khusus.
2. Hubungkan DustFallHeader serta kedua WS ke transaksi baru.
3. Pastikan jalur ini tidak kembali masuk HelperLingkungan.

#### Selesai jika

- [ ] Satu submit menghasilkan satu hasil6 dan dua relasi WS.
- [ ] Header aktif ganda tidak lolos.

### T30 — Simpan Dust Fall dari Direct Reading Input Analyst

**Backend** · Dependensi T29 · AC01, AC04, AC09

**Area kerja** — addValueParamApi cabang DIRECT READING sample

#### Kerjakan

1. Batasi pada permintaan sample yang lolos seleksi parameter Dust Fall.
2. Gunakan integrasi HelperDustFall yang sama dengan T29 dan cek identitas lintas jalur.
3. Pisahkan pemicu dari approval Data Lapangan dan pertahankan penolakan duplo serta spike.

#### Selesai jika

- [ ] Submit dari STP lain untuk kejadian yang sama tidak menambah hasil.
- [ ] Approval FDL tidak memanggil penulis Input Analyst.

### T31 — Tangani retest Dust Fall yang melewati helper

**Backend** · Dependensi T14, T27 · AC02, AC04, AC07

**Area kerja** — addValueParamApi cabang DIRECT READING retest

#### Kerjakan

1. Periksa batas parameter 223, otorisasi retest dan syarat header pada jalur aktual.
2. Cocokkan keluaran valDustfall dengan pembaca lama sebelum memilih indeks dan tautkan WsValueLingkungan.
3. Simpan hanya saat hasil benar-benar terbentuk tanpa membuat ID WsValueUdara fiktif.

#### Selesai jika

- [ ] Retest sah terpisah dari hasil awal dan retry aman.
- [ ] Cabang tanpa dukungan retest tidak menulis hasil.

## P06 — Simpan hasil Mikrobiologi Udara per shift dan indeks

### T32 — Rekam input koloni dan volume per shift

**Backend** · Dependensi T01, T06 · AC03

**Area kerja** — HelperMikrobiologi

#### Kerjakan

1. Baca jumlah_coloni, volume, flow dan durasi sesuai sumber yang dipakai.
2. Simpan urutan data_shift, data_pershift dan volume_shift beserta input asal.
3. Cocokkan volume tunggal, rerata array dan kondisi array kosong dengan perilaku lama.

#### Selesai jika

- [ ] Jumlah koloni 0 tetap tersimpan.
- [ ] Volume tiap shift dapat ditelusuri ke rerata yang sama.

### T33 — Petakan hasil Mikrobiologi dengan FDL

**Backend** · Dependensi T32 · AC03, AC05

**Area kerja** — HelperMikrobiologi dan DetailMicrobiologi

#### Kerjakan

1. Ambil pengukuran aktif yang cocok dengan parameter.
2. Ikuti cabang count FDL positif dan petakan hasil ke hasil9.
3. Uji data lengkap serta pengukuran yang tidak lolos validasi.

#### Selesai jika

- [ ] Hasil9 sesuai keluaran formula.
- [ ] Indeks alternatif tidak terisi dari cabang ini.

### T34 — Petakan hasil alternatif Mikrobiologi dengan data Swab

**Backend** · Dependensi T32 · AC03, AC09

**Area kerja** — HelperMikrobiologi dan DataLapanganSwab

#### Kerjakan

1. Pastikan STP Mikrobiologi kategori Udara dan prasyarat swab terpenuhi ketika FDL mikro kosong.
2. Petakan hasil, hasil2, hasil3, hasil4, hasil5 ke hasil10, hasil11, hasil13, hasil14, hasil19.
3. Bedakan jalur ini dari HelperSwabTest kategori Swab Test.

#### Selesai jika

- [ ] Nilai ketiga kosong tidak menggeser hasil14 atau hasil19.
- [ ] Tanpa kedua sumber wajib tidak terbentuk hasil buatan.

### T35 — Hubungkan sample Mikrobiologi ke tabel baru

**Backend** · Dependensi T14, T33, T34 · AC02, AC03, AC07

**Area kerja** — MicrobioHeader dan WsValueUdara

#### Kerjakan

1. Pilih pemetaan berdasarkan sumber aktif yang dipakai helper.
2. Tulis header, WS dan hasil baru dalam satu transaksi termasuk data per shift.
3. Pertahankan penolakan duplo dan spike saat tidak didukung.

#### Selesai jika

- [ ] Kedua cabang sample menunjukkan indeks sesuai sumber.
- [ ] Kegagalan setelah header membatalkan seluruh hasil.

### T36 — Simpan retest Mikrobiologi dari WsValueMicrobio

**Backend** · Dependensi T14, T32 · AC02, AC04, AC07

**Area kerja** — addValueParamApi cabang MIKROBIOLOGI retest

#### Kerjakan

1. Verifikasi parameter 587, 586, 266, 235, 619 dan 620 terhadap master serta syarat retest.
2. Telusuri keluaran Microbio dan pembacaan WsValueMicrobio untuk menetapkan indeks per parameter yang benar.
3. Pasangkan tipe dan ID header dengan hasil baru tanpa mengisi ID WS jenis lain.

#### Selesai jika

- [ ] Hasil retest terhubung ke pemeriksaan ulang yang sah.
- [ ] Kirim ulang retest yang sama tidak menciptakan hasil kedua.

## P07 — Simpan hasil Other Udara dan koreksi subkontrak

### T37 — Tentukan target Other Udara sebelum dan setelah batas tanggal

**Backend** · Dependensi T02, T06 · AC02, AC09

**Area kerja** — HelperOthers

#### Kerjakan

1. Batasi pada Other atau OTHER kategori Udara dan validasi jenis pengujian.
2. Uji tanggal terima sebelum 1 November 2025 dengan dan tanpa LingkunganHeader aktif.
3. Petakan jalur update atau insert termasuk tepat tanggal batas serta setelahnya.

#### Selesai jika

- [ ] Kasus sebelum batas dengan header aktif mengarah ke update.
- [ ] Tanggal batas dan kasus tanpa header mengikuti jalur insert lama.

### T38 — Perbarui koreksi subkontrak pada hasil historis

**Backend** · Dependensi T14, T37 · AC04, AC05, AC09

**Area kerja** — HelperOthers jalur update

#### Kerjakan

1. Cari pasangan ID WS dan header yang benar dalam order dan parameter target.
2. Salin koreksi hanya pada indeks yang disentuh kode lama dan simpan input serta audit perubahan.
3. Batalkan transaksi jika pasangan yang diperlukan ambigu atau hilang dan catat untuk rekonsiliasi.

#### Selesai jika

- [ ] Hasil asli dan note_migrasi tidak berubah.
- [ ] Hasil lain dengan nama parameter sama tidak ikut dikoreksi.

### T39 — Simpan hasil subkontrak baru

**Backend** · Dependensi T14, T37 · AC02, AC05, AC07

**Area kerja** — HelperOthers jalur insert

#### Kerjakan

1. Gunakan keluaran OthersSubkontrak dan identitas sumber subkontrak aktual.
2. Simpan f_koreksi_N sesuai rentang konfigurasi dengan bentuk hasil_analisa yang disepakati untuk kasus hanya koreksi.
3. Tautkan ID WsValueUdara dan pastikan tidak ada angka asli buatan.

#### Selesai jika

- [ ] Koreksi dapat dibaca untuk indeks pertama dan terakhir.
- [ ] Gagal simpan baru tidak meninggalkan subkontrak parsial.

## P08 — Uji submit dan pemuatan ulang daftar Input Analyst

### T40 — Uji pengiriman form dinamis per metode

**Frontend** · Dependensi Langsung · AC01, AC09

**Area kerja** — InputAnalyst.js, ModalInputValue.js dan Analysthelper.js

#### Kerjakan

1. Periksa getCategory, getTemplate dan pengiriman no_sample, id_stp, parameter, is_follow serta jenis_pengujian.
2. Rekam request dari kontrol dinamis termasuk shift, nilai nol dan field kosong.
3. Perbaiki hanya perbedaan yang mengubah kontrak awal.

#### Selesai jika

- [ ] Input valid dapat dikirim tanpa kode_analisa.
- [ ] Tidak ada pengubahan payload kategori lain.

### T41 — Tangani submit ganda dan kegagalan modal

**Frontend** · Dependensi T40 · AC01, AC04, AC07

**Area kerja** — ModalInputValue.js dan handleSubmitModal

#### Kerjakan

1. Gunakan respons simulasi sukses, error validasi, timeout dan konflik.
2. Periksa submittingRef, tombol submit dan pengembalian false saat gagal.
3. Pastikan modal hanya tertutup setelah sukses dan pesan backend dapat dipahami.

#### Selesai jika

- [ ] Klik cepat mengirim satu permintaan dari form.
- [ ] Setelah gagal input tetap ada dan tombol dapat digunakan kembali.

### T42 — Cocokkan daftar sampel setelah submit

**Backend** · Dependensi T02, T10 · AC01, AC04, AC09

**Area kerja** — InputParameterController.index dan daftar InputAnalyst.js

#### Kerjakan

1. Periksa filter sampel aktif, header selesai, ditolak dan dapat diinput kembali.
2. Bandingkan data lama saja dengan pasangan lama dan baru tanpa menggandakan daftar.
3. Uji refresh dan pencarian ulang nomor sampel sesudah tindakan.

#### Selesai jika

- [ ] Parameter selesai mengikuti visibilitas sebelumnya.
- [ ] Parameter lain pada order yang sama tetap bisa dipilih.

## P09 — Sinkronkan status Worksheet, koreksi dan pilihan WS Final

### T43 — Temukan pasangan hasil saat status berubah

**Backend** · Dependensi T05, T13 · AC02, AC06, AC09

**Area kerja** — Relasi sumber lama dan hasil_analisa_udara

#### Kerjakan

1. Cocokkan tipe header, ID header, ID WS bila tersedia, order, parameter dan sumber.
2. Bedakan histori yang belum dialihkan dari pasangan wajib yang hilang setelah aktivasi.
3. Kunci target dalam transaksi aksi lama dan hentikan perubahan ambigu.

#### Selesai jika

- [ ] ID numerik sama dari dua jenis header tidak saling memengaruhi.
- [ ] Histori murni tetap berjalan dan pasangan wajib yang hilang tercatat.

### T44 — Sinkronkan approval atasan pada hasil terpilih

**Backend** · Dependensi T43 · AC06, AC07

**Area kerja** — Pembaruan status bersama Worksheet

#### Kerjakan

1. Terima hasil terverifikasi dari T43 beserta status sebelum aksi.
2. Petakan is_approved dan approved_atasan_by serta approved_atasan_at mengikuti pelaku dan waktu aksi lama.
3. Pastikan approve ulang tidak menimpa metadata awal atau memicu pemilihan LHP.

#### Selesai jika

- [ ] Approve dua kali menghasilkan satu rekam persetujuan.
- [ ] Gagal tulis baru membatalkan persetujuan lama.

### T45 — Sinkronkan penghapusan logis hasil

**Backend** · Dependensi T43 · AC04, AC06, AC07

**Area kerja** — Pembaruan status bersama Worksheet

#### Kerjakan

1. Periksa hak hapus dan status awal sesuai aksi lama.
2. Isi is_active, deleted_by dan deleted_at untuk pasangan yang dihapus tanpa menghapus JSON historis.
3. Uji input ulang sesuai aturan identitas sesudah penghapusan.

#### Selesai jika

- [ ] Hasil nonaktif tidak muncul sebagai hasil aktif.
- [ ] Riwayat dan identitas input sebelumnya tetap dapat dibaca.

### T46 — Hubungkan approval Worksheet Spektro UV-VIS

**Backend** · Dependensi T44, T21 · AC06, AC07

**Area kerja** — SpektroUvVisUdaraController.approveData

#### Kerjakan

1. Identifikasi LingkunganHeader pada baris pilihan pengguna.
2. Bandingkan hasil otomatis use_absorbansi dengan hasil yang menunggu atasan.
3. Panggil T44 pada transaksi aksi yang sukses dan cocokkan tampilan setelah refresh.

#### Selesai jika

- [ ] Status kedua sisi sama hanya untuk hasil terpilih.
- [ ] Aksi ditolak tidak membuat jejak approval baru.

### T47 — Hubungkan hapus Worksheet Spektro UV-VIS

**Backend** · Dependensi T45, T21 · AC04, AC06, AC09

**Area kerja** — SpektroUvVisUdaraController.deleteData

#### Kerjakan

1. Periksa target LingkunganHeader dan relasi nilai yang disentuh controller.
2. Uji header yang hanya mempunyai WsValueUdara tanpa pasangan WsValueLingkungan.
3. Terapkan T45 pada pasangan sah dan laporkan anomali lama terpisah.

#### Selesai jika

- [ ] Baris yang dihapus tidak muncul lagi di daftar aktif.
- [ ] Hasil lain dan nilai final sebelumnya tidak tertimpa.

### T48 — Hubungkan approval Worksheet ICP

**Backend** · Dependensi T44, T22 · AC06, AC07

**Area kerja** — IcpUdaraController.approveData

#### Kerjakan

1. Identifikasi LingkunganHeader pada baris pilihan pengguna.
2. Periksa template ICP dan parameter yang memiliki beberapa shift.
3. Panggil T44 pada transaksi aksi yang sukses dan cocokkan tampilan setelah refresh.

#### Selesai jika

- [ ] Status kedua sisi sama hanya untuk hasil terpilih.
- [ ] Aksi ditolak tidak membuat jejak approval baru.

### T49 — Hubungkan hapus Worksheet ICP

**Backend** · Dependensi T45, T22 · AC04, AC06, AC09

**Area kerja** — IcpUdaraController.deleteData

#### Kerjakan

1. Periksa target LingkunganHeader dan relasi nilai yang disentuh controller.
2. Uji dua parameter pada nomor sampel sama dan hapus salah satunya.
3. Terapkan T45 pada pasangan sah dan laporkan anomali lama terpisah.

#### Selesai jika

- [ ] Baris yang dihapus tidak muncul lagi di daftar aktif.
- [ ] Hasil lain dan nilai final sebelumnya tidak tertimpa.

### T50 — Hubungkan approval Worksheet Gravimetri

**Backend** · Dependensi T44, T23, T26, T29 · AC06, AC07

**Area kerja** — GravimetriUdaraController.approveData

#### Kerjakan

1. Identifikasi LingkunganHeader, DebuPersonalHeader atau DustFallHeader pada baris pilihan pengguna.
2. Uji ID numerik yang sama pada tiga tabel termasuk ketika salah satu sudah approved.
3. Panggil T44 pada transaksi aksi yang sukses dan cocokkan tampilan setelah refresh.

#### Selesai jika

- [ ] Status kedua sisi sama hanya untuk hasil terpilih.
- [ ] Aksi ditolak tidak membuat jejak approval baru.

### T51 — Hubungkan hapus Worksheet Gravimetri

**Backend** · Dependensi T45, T23, T26, T29 · AC04, AC06, AC09

**Area kerja** — GravimetriUdaraController.deleteData

#### Kerjakan

1. Periksa target LingkunganHeader, DebuPersonalHeader atau DustFallHeader dan relasi nilai yang disentuh controller.
2. Uji penghapusan satu dari tiga header ber-ID sama dan pastikan jenis sumber dapat dibuktikan.
3. Terapkan T45 pada pasangan sah dan laporkan anomali lama terpisah.

#### Selesai jika

- [ ] Baris yang dihapus tidak muncul lagi di daftar aktif.
- [ ] Hasil lain dan nilai final sebelumnya tidak tertimpa.

### T52 — Hubungkan approval Worksheet Mikrobiologi

**Backend** · Dependensi T44, T35, T36 · AC06, AC07

**Area kerja** — MikrobiologiUdaraController.approveData

#### Kerjakan

1. Identifikasi MicrobioHeader pada baris pilihan pengguna.
2. Bandingkan approval untuk hasil9, hasil alternatif dan retest yang diizinkan.
3. Panggil T44 pada transaksi aksi yang sukses dan cocokkan tampilan setelah refresh.

#### Selesai jika

- [ ] Status kedua sisi sama hanya untuk hasil terpilih.
- [ ] Aksi ditolak tidak membuat jejak approval baru.

### T53 — Hubungkan hapus Worksheet Mikrobiologi

**Backend** · Dependensi T45, T35, T36 · AC04, AC06, AC09

**Area kerja** — MikrobiologiUdaraController.deleteData

#### Kerjakan

1. Periksa target MicrobioHeader dan relasi nilai yang disentuh controller.
2. Uji sample dengan WsValueUdara serta retest yang hanya mempunyai WsValueMicrobio.
3. Terapkan T45 pada pasangan sah dan laporkan anomali lama terpisah.

#### Selesai jika

- [ ] Baris yang dihapus tidak muncul lagi di daftar aktif.
- [ ] Hasil lain dan nilai final sebelumnya tidak tertimpa.

### T54 — Hubungkan hapus Worksheet Other Udara

**Backend** · Dependensi T38, T39, T45 · AC06, AC09

**Area kerja** — OthersUdaraController.deleteData

#### Kerjakan

1. Periksa Subkontrak dan pemakaian WsValueAir pada kode lama sebelum memilih pasangan.
2. Bedakan hasil baru milik subkontrak dari hasil lingkungan yang hanya mendapat koreksi.
3. Cocokkan efek hapus dengan aturan lama dan tahan perubahan ambigu untuk pemeriksaan.

#### Selesai jika

- [ ] Hasil subkontrak mandiri mengikuti status sumber.
- [ ] Hasil dasar lingkungan dan data kategori Air tidak ikut dihapus oleh integrasi.

### T55 — Sinkronkan koreksi otomatis per indeks

**Backend** · Dependensi T43 · AC05, AC07

**Area kerja** — KoreksiOtomatisService dan KalkulasiKoreksi

#### Kerjakan

1. Petakan jalur aktif yang mengubah faktor dan nilai keluaran.
2. Salin faktor ke input_koreksi dan keluaran ke hasil_analisa_koreksi pada posisi yang sama.
3. Uji kalkulasi ulang dan kegagalan penulisan dalam transaksi aksi.

#### Selesai jika

- [ ] Nilai koreksi 0 tersimpan sebagai 0.
- [ ] Hasil asli dan indeks lain tetap sama.

### T56 — Sinkronkan edit nilai uji manual

**Backend** · Dependensi T43 · AC05, AC06

**Area kerja** — updateNilaiUji pada WS Final Lingkungan Hidup dan Kerja

#### Kerjakan

1. Cocokkan ID header pilihan dengan order serta parameter sebelum edit.
2. Petakan perubahan nilai sesuai field lama dan pisahkan koreksi dari nilai formula asli.
3. Uji dua baris parameter sama dengan header berbeda.

#### Selesai jika

- [ ] Hanya ID target yang berubah.
- [ ] Pelaku dan waktu perubahan tercatat tanpa mengubah pembuat.

### T57 — Sinkronkan reject dan permintaan uji ulang

**Backend** · Dependensi T43, T07 · AC04, AC06

**Area kerja** — rejectAnalys dan aksi reject WS Final yang tersedia

#### Kerjakan

1. Catat keadaan sebelum reject biasa dan permintaan retest.
2. Isi notes_reject, rejected_by, rejected_at atau is_retest serta notes_reject_retest sesuai aksi sumber.
3. Uji pembukaan kembali input dan satu kali penggunaan izin retest.

#### Selesai jika

- [ ] Penolakan biasa tidak otomatis menjadi pengujian baru.
- [ ] Retest sah tetap dapat dilacak ke riwayat penolakan.

### T58 — Sinkronkan pilihan pelaporan dan approval TC

**Backend** · Dependensi T43, T44 · AC06, AC08

**Area kerja** — approveWSApi dan handleApproveSelected bila tersedia

#### Kerjakan

1. Identifikasi baris yang dipilih dan validasi status sebelum persetujuan.
2. Salin lhps dan approved_tc_by serta approved_tc_at sesuai aksi aktual.
3. Uji approval tunggal, pilihan jamak dan pembatalan bila tersedia.

#### Selesai jika

- [ ] Hasil yang tidak dipilih tidak masuk laporan.
- [ ] Approve ulang tidak mengubah identitas atasan.

### T59 — Pertahankan relasi setelah perubahan nomor sampel

**Backend** · Dependensi T43 · AC02, AC09

**Area kerja** — PerubahanSampelService

#### Kerjakan

1. Telusuri penyesuaian nomor untuk order yang punya hasil Input Analyst.
2. Gunakan id_order_detail untuk menjaga identitas dan ikuti format no_sampel_lama yang ada.
3. Uji dua order yang pernah memakai nomor serupa.

#### Selesai jika

- [ ] Pencarian nomor baru menemukan pengujian yang tepat.
- [ ] Riwayat lama, ID hasil dan referensi tetap utuh.

## P10 — Bandingkan nilai per satuan dan MDL di WS Final serta TQC

### T60 — Petakan urutan baca nilai dan MDL per menu

**Backend** · Dependensi Langsung · AC05, AC08

**Area kerja** — WsNilaiUjiResolver, MdlUdaraService dan pembaca WS Final

#### Kerjakan

1. Catat sumber prioritas, indeks satuan, koreksi, batas aktif dan format tampilan tiap pembaca.
2. Telusuri cabang khusus indeks kosong serta perbedaan pemeriksaan 0 dan string 0.
3. Buat tabel pembanding untuk WS Final, TQC dan Draft sebelum merancang pembacaan baru.

#### Selesai jika

- [ ] Perbedaan perilaku lama tercatat per menu.
- [ ] Tiap kolom satuan memiliki aturan yang dapat diuji.

### T61 — Baca hasil JSON untuk simulasi di QA

**Backend** · Dependensi T06, T60 · AC05, AC08

**Area kerja** — Pembaca pembanding hasil_analisa_udara

#### Kerjakan

1. Pilih baris aktif yang sesuai dengan tahap dan ID sumber.
2. Susun hasilN dan f_koreksi_N ke bentuk yang dapat dibandingkan dengan pembaca lama.
3. Gunakan TemplateSatuan.column_number serta urutan fallback menu terkait.

#### Selesai jika

- [ ] Indeks 17 ke 2, 15 ke 3 dan 16 ke 1 teruji pada resolver yang memakainya.
- [ ] Pembacaan tidak mengubah JSON atau sumber produksi.

### T62 — Uji batas MDL per satuan

**QA** · Dependensi T60, T61 · AC05

**Area kerja** — MdlUdaraService.formatHasilUjiForDisplay

#### Kerjakan

1. Gunakan hasil1 0.003 dengan batas 0.005 dan hasil2 0.12 dengan batas 0.10.
2. Terapkan koreksi 0.007 pada indeks 1 lalu uji nilai sama dengan batas dan batas kosong.
3. Bandingkan juga angka 0, teks 0, operator, NULL, tanda - serta ## untuk setiap pembaca.

#### Selesai jika

- [ ] Indeks 1 tampil <0.005 sebelum koreksi dan 0.007 sesudahnya pada jalur layanan MDL.
- [ ] Indeks 2 tetap 0.12 tanpa operator ganda atau perubahan angka asli.

### T63 — Bandingkan detail WS Final Lingkungan Hidup

**QA** · Dependensi T03, T62, T21, T22, T23, T29, T30, T31, T38, T39 · AC05, AC08

**Area kerja** — WsFinalUdaraUdaraLingkunganHidupController

#### Kerjakan

1. Siapkan hasil aktif dan hasil lama yang bisa dibedakan nilainya.
2. Bandingkan prioritas WS Udara terhadap C lama dan hasil6 Dust Fall.
3. Cocokkan nilai, satuan, koreksi dan MDL dari dua sumber sebelum memilih hasil.

#### Selesai jika

- [ ] Tidak ada nilai dari baris nonaktif yang ikut terpilih.
- [ ] Rincian per indeks sesuai kasus pembanding Lingkungan Hidup.

### T64 — Bandingkan keputusan TQC Lingkungan Hidup

**QA** · Dependensi T63, T55, T56, T57, T58 · AC05, AC06, AC08

**Area kerja** — TqcUlhBakuMutuValidationService

#### Kerjakan

1. Gunakan ID hasil yang dipilih di WS Final Lingkungan Hidup.
2. Uji nilai normal, nilai dikoreksi dan hasil beroperator terhadap aturan validasi yang tersedia.
3. Bandingkan keputusan dan tampilan pada dua sumber termasuk kasus ditolak.

#### Selesai jika

- [ ] Status dan nilai identik dengan versi lama untuk input sama.
- [ ] Hasil yang ditolak tidak diteruskan sebagai pilihan yang disetujui.

### T65 — Bandingkan detail WS Final Lingkungan Kerja

**QA** · Dependensi T03, T62, T21, T22, T23, T26 · AC05, AC08

**Area kerja** — WsFinalUdaraLingkunganKerjaDetailService

#### Kerjakan

1. Siapkan hasil aktif dan hasil lama yang bisa dibedakan nilainya.
2. Bandingkan pembacaan hasil16 dan hasil17 Debu Personal untuk satuan berbeda.
3. Cocokkan nilai, satuan, koreksi dan MDL dari dua sumber sebelum memilih hasil.

#### Selesai jika

- [ ] Tidak ada nilai dari baris nonaktif yang ikut terpilih.
- [ ] Rincian per indeks sesuai kasus pembanding Lingkungan Kerja.

### T66 — Bandingkan keputusan TQC Lingkungan Kerja

**QA** · Dependensi T65, T55, T56, T57, T58 · AC05, AC06, AC08

**Area kerja** — TqcUlkBakuMutuValidationService

#### Kerjakan

1. Gunakan ID hasil yang dipilih di WS Final Lingkungan Kerja.
2. Uji nilai normal, nilai dikoreksi dan hasil beroperator terhadap aturan validasi yang tersedia.
3. Bandingkan keputusan dan tampilan pada dua sumber termasuk kasus ditolak.

#### Selesai jika

- [ ] Status dan nilai identik dengan versi lama untuk input sama.
- [ ] Hasil yang ditolak tidak diteruskan sebagai pilihan yang disetujui.

### T67 — Bandingkan detail WS Final Mikrobiologi

**QA** · Dependensi T03, T62, T35, T36 · AC05, AC08

**Area kerja** — WsFinalUdaraMikrobiologiUdaraController

#### Kerjakan

1. Siapkan hasil aktif dan hasil lama yang bisa dibedakan nilainya.
2. Bandingkan pemilihan hasil9 atau indeks alternatif dan retest dari sumber berbeda.
3. Cocokkan nilai, satuan, koreksi dan MDL dari dua sumber sebelum memilih hasil.

#### Selesai jika

- [ ] Tidak ada nilai dari baris nonaktif yang ikut terpilih.
- [ ] Rincian per indeks sesuai kasus pembanding Mikrobiologi.

### T68 — Bandingkan keputusan TQC Mikrobiologi

**QA** · Dependensi T67, T55, T56, T57, T58 · AC05, AC06, AC08

**Area kerja** — TqcUdaraMicrobiologiController

#### Kerjakan

1. Gunakan ID hasil yang dipilih di WS Final Mikrobiologi.
2. Uji nilai normal, nilai dikoreksi dan hasil beroperator terhadap aturan validasi yang tersedia.
3. Bandingkan keputusan dan tampilan pada dua sumber termasuk kasus ditolak.

#### Selesai jika

- [ ] Status dan nilai identik dengan versi lama untuk input sama.
- [ ] Hasil yang ditolak tidak diteruskan sebagai pilihan yang disetujui.

## P11 — Siapkan pembuktian hasil dari Draft sampai LHP

### T69 — Siapkan dokumen pembanding LHP lama

**QA** · Dependensi Langsung · AC08, AC09

**Area kerja** — Salinan QA untuk Ambient dan Mikrobiologi

#### Kerjakan

1. Pilih draft tersimpan, draft baru dan satu dokumen dengan keterangan tambahan bila ada.
2. Rekam nomor sampel tersamarkan, ID detail, hasil_uji, satuan dan metode.
3. Simpan dokumen uji sebagai pembanding tanpa mengirim ke pelanggan.

#### Selesai jika

- [ ] Kedua jenis laporan memiliki rincian yang dapat diperiksa.
- [ ] Dokumen historis asli tidak diperbarui.

### T70 — Uji pembentukan Draft Ambient

**QA** · Dependensi T64, T66, T69 · AC05, AC08

**Area kerja** — DraftUdaraAmbientController

#### Kerjakan

1. Ambil sampel siap draft dari Lingkungan Hidup dan Lingkungan Kerja sesuai rute aktual.
2. Bandingkan hasil dari JSON dengan pembaca lama sebelum menyimpan draft QA.
3. Periksa hasil_uji, metode, satuan, baku mutu dan baris custom yang tersimpan.

#### Selesai jika

- [ ] Hanya hasil pilihan masuk ke detail yang sesuai.
- [ ] MDL dan koreksi tidak diterapkan dua kali.

### T71 — Uji pembentukan Draft Mikrobiologi

**QA** · Dependensi T68, T69 · AC05, AC08

**Area kerja** — DraftUdaraMikrobiologiController.store

#### Kerjakan

1. Siapkan hasil dengan FDL, sumber alternatif dan retest sah.
2. Bandingkan nilai setiap parameter dengan hasil pilihan TQC.
3. Simpan draft QA dan baca LhpsMicrobiologiHeader beserta LhpsMicrobiologiDetail.

#### Selesai jika

- [ ] Nilai indeks alternatif tetap terkait parameter yang tepat.
- [ ] Tidak ada detail ganda setelah membuka ulang draft.

### T72 — Uji pembukaan ulang draft historis

**QA** · Dependensi T70, T71 · AC08, AC09

**Area kerja** — Draft Ambient dan Mikrobiologi tersimpan

#### Kerjakan

1. Catat hasil_uji dan keterangan pada dokumen T69.
2. Tambahkan input baru atau koreksi setelah draft uji disimpan.
3. Buka kembali tanpa menyimpan dan bandingkan isi dengan catatan awal.

#### Selesai jika

- [ ] Isi tersimpan tetap digunakan untuk draft lama.
- [ ] Draft baru mengikuti pilihan terbaru yang sah.

### T73 — Verifikasi dokumen LHP Ambient

**QA** · Dependensi T70 · AC08

**Area kerja** — LhpUdaraAmbientController

#### Kerjakan

1. Cocokkan LhpsLingHeader, LhpsLingDetail dan LhpsLingCustom berdasarkan ID draft.
2. Buat PDF pada QA tanpa distribusi pelanggan.
3. Bandingkan setiap parameter, nilai beroperator, satuan dan urutan dengan data tersimpan.

#### Selesai jika

- [ ] Dokumen sesuai detail yang dipilih dan disetujui.
- [ ] Tidak ada hasil pengujian lain dengan nomor mirip.

### T74 — Verifikasi dokumen LHP Mikrobiologi

**QA** · Dependensi T71 · AC08

**Area kerja** — LhpMikrobiologiController

#### Kerjakan

1. Cocokkan header dan detail mikrobiologi dengan draft QA.
2. Periksa dokumen uji dan cetak ulang yang tersedia.
3. Bandingkan satuan, metode, nilai dan status retest dengan dokumen pembanding.

#### Selesai jika

- [ ] Hasil terbit berasal dari detail yang disetujui.
- [ ] Cetak ulang tidak mengambil hasil input baru secara tidak sengaja.

## P12 — Jalankan pengujian integrasi dan rekonsiliasi per metode

### T75 — Uji kegagalan dan konkurensi seluruh pola simpan

**QA** · Dependensi T14, T21, T26, T35, T39, T41 · AC04, AC07

**Area kerja** — Pengujian integrasi pada database QA

#### Kerjakan

1. Paksa kegagalan setelah header, WS pertama, WS kedua bila ada dan penulisan hasil baru.
2. Kirim dua request serentak dari koneksi berbeda lalu ulangi setelah simulasi timeout.
3. Bandingkan jumlah baris, status dan ID sebelum serta sesudah untuk pola satu WS, dua WS dan koreksi.

#### Selesai jika

- [ ] Kegagalan bersih tanpa baris parsial dan koneksi tidak menyisakan transaksi.
- [ ] Hanya satu kejadian untuk retry identik dan perubahan isi ditolak.

### T76 — Buat laporan rekonsiliasi dua arah

**Backend** · Dependensi T02, T06, T13 · AC02, AC03, AC10

**Area kerja** — Pemeriksaan read-only sumber lama dan baru

#### Kerjakan

1. Batasi periode aktivasi serta cabang lalu kelompokkan berdasarkan kejadian dan pasangan ID.
2. Cari hasil hilang, ganda, tanpa sumber, salah indeks dan beda status dari kedua arah.
3. Uji laporan dengan kasus sengaja berbeda di QA dan pisahkan histori sebelum aktivasi.

#### Selesai jika

- [ ] Satu kejadian dengan dua WS tetap dihitung satu.
- [ ] Setiap selisih menunjukkan ID dan kolom penyebab.

### T77 — Uji batas cakupan dan histori

**QA** · Dependensi T09, T40, T42, T59 · AC01, AC09

**Area kerja** — Form Input Analyst dan sumber non-Input Analyst

#### Kerjakan

1. Jalankan kasus Air, Emisi, Padatan, Swab Test, approval FDL dan impor di QA.
2. Bandingkan sebelum dan sesudah aktivasi cabang Udara termasuk penggantian nomor sampel.
3. Cek jumlah hasil baru berdasarkan sumber tanpa memasukkan proses lain.

#### Selesai jika

- [ ] Tidak ada penulisan tambahan dari kategori di luar cakupan.
- [ ] Pencarian histori dan menu lama tetap berjalan.

### T78 — Rekonsiliasi hasil UAT per cabang

**QA** · Dependensi T03, T30, T31, T46, T47, T48, T49, T50, T51, T52, T53, T54, T72, T73, T74, T75, T76, T77 · AC01, AC02, AC03, AC04, AC05, AC06, AC07, AC08, AC09, AC10

**Area kerja** — Matriks pengujian SPV

#### Kerjakan

1. Jalankan ulang kasus T01 dari keadaan identik saat pengaturan mati dan aktif.
2. Bandingkan hasil T76, status setiap aksi, jumlah query dan waktu respons serta dokumen uji.
3. Catat perbedaan lama terpisah dari regresi lalu ulangi kasus gagal dan lampirkan bukti per AC.

#### Selesai jika

- [ ] Tidak ada kehilangan, duplikasi atau selisih baru yang belum diselesaikan.
- [ ] SPV dapat menelusuri setiap AC ke bukti kasus nyata.

## P13 — Aktifkan bertahap dan uji pemulihan jalur lama

### T79 — Latih pemulihan tanpa menghapus data

**Rilis** · Dependensi T09, T14, T43, T76 · AC07, AC09, AC10

**Area kerja** — Simulasi rilis di QA

#### Kerjakan

1. Catat waktu, ID terakhir dan kondisi skema lalu aktifkan satu metode.
2. Nonaktifkan penulisan baru ketika ada simulasi selisih dan biarkan transaksi berjalan selesai.
3. Periksa pasangan yang sudah terbentuk, sinkronisasi status dan daftar kejadian selama jeda sebelum aktivasi ulang.

#### Selesai jika

- [ ] Submit lama tetap berfungsi dan histori baru tidak hilang.
- [ ] Tidak ada rollback skema atau duplikasi setelah aktivasi kembali.

### T80 — Aktifkan dan pantau tiap cabang setelah persetujuan

**Rilis** · Dependensi T78, T79 · AC07, AC08, AC10

**Area kerja** — Prosedur rilis per metode

#### Kerjakan

1. Verifikasi versi migration, cadangan, konfigurasi awal mati dan persetujuan SPV.
2. Aktifkan satu cabang, catat waktu dan ID pertama lalu cocokkan error, waktu respons, hasil serta status dengan laporan T76.
3. Ulangi per cabang hanya setelah bukti sesuai dan kembali ke prosedur T79 bila ada selisih.

#### Selesai jika

- [ ] Setiap metode punya catatan aktivasi, bukti rekonsiliasi dan keputusan lanjut atau berhenti.
- [ ] Daftar pembaca lama diserahkan sebelum rencana penghentian jalur lama.

## Matriks penerimaan SPV

| Kriteria | Task pembuktian |
|---|---|
| AC01 | T01, T09, T10, T30, T40, T41, T42, T77, T78 |
| AC02 | T02, T04, T05, T06, T08, T10, T11, T13, T21, T22, T23, T26, T29, T31, T35, T36, T37, T39, T43, T59, T76, T78 |
| AC03 | T01, T03, T06, T13, T15, T16, T17, T18, T19, T20, T21, T22, T23, T24, T25, T27, T28, T32, T33, T34, T35, T76, T78 |
| AC04 | T05, T07, T12, T14, T26, T29, T30, T31, T36, T38, T41, T42, T45, T47, T49, T51, T53, T57, T75, T78 |
| AC05 | T03, T06, T08, T13, T16, T25, T28, T33, T38, T39, T55, T56, T60, T61, T62, T63, T64, T65, T66, T67, T68, T70, T71, T78 |
| AC06 | T07, T11, T17, T21, T43, T44, T45, T46, T47, T48, T49, T50, T51, T52, T53, T54, T56, T57, T58, T64, T66, T68, T78 |
| AC07 | T14, T21, T22, T23, T26, T29, T31, T35, T36, T39, T41, T44, T45, T46, T48, T50, T52, T55, T75, T78, T79, T80 |
| AC08 | T03, T58, T60, T61, T63, T64, T65, T66, T67, T68, T69, T70, T71, T72, T73, T74, T78, T80 |
| AC09 | T02, T04, T05, T09, T12, T30, T34, T37, T38, T40, T42, T43, T47, T49, T51, T53, T54, T59, T69, T72, T77, T78, T79 |
| AC10 | T09, T14, T76, T78, T79, T80 |

## Bukti yang dilampirkan per kasus

| Metode dan skenario | ID order, parameter dan sumber | Hasil lama dan baru per indeks | Koreksi, MDL dan satuan | Status dan nilai LHP | Keputusan QA |
|---|---|---|---|---|---|
| Isi satu baris per kasus | Gunakan identitas uji | Catat juga nilai kosong | Cantumkan indeks yang dipilih | Sertakan bukti sesuai tahap | Lulus atau gagal beserta alasan |

## Asumsi dan keputusan sebelum rilis

- Dokumen ini adalah rencana implementasi. Service, pengaturan aktivasi dan pembacaan pembanding merupakan usulan pekerjaan. Migration penghapusan dua kolom sudah dijalankan pada database proyek. Periksa ulang environment lain.
- T05 dan T06 menetapkan format sumber, referensi dan JSON berdasarkan contoh histori yang nyata. Jangan menetapkan nilai literal baru sebelum pemeriksaan tersebut.
- T01–T03 dan T60 membekukan perilaku lama sebagai pembanding. Perubahan aturan MDL, dukungan jenis pengujian baru atau perluasan ke Swab Test memerlukan keputusan tersendiri.
- Penanggung jawab per nama, tanggal target dan jadwal rilis diisi oleh SPV. Bukti uji menggunakan data QA tersamarkan.
