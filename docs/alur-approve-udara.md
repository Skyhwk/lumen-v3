# Kapan Approve Udara menulis hasil pengujian?

**Pada jalur Input Analyst, hasil sudah tersimpan sebelum atasan menekan Approve Worksheet.** Pada FDL Direct, persetujuan bisa sekaligus menghitung dan menyimpan hasil. Pemindahan ke `hasil_analisa_udara` perlu mengikuti waktu simpan masing-masing jalur. Mengubah `approveData()` Worksheet saja akan melewatkan penulisan saat input, FDL, dan impor.

[![Flowchart penyimpanan dan persetujuan hasil Udara](alur-approve-udara.svg)](alur-approve-udara.svg)

## 1. Peta keputusan

Penelusuran menemukan **14 controller FDL Web dan 10 controller FDL LIMS** dengan kode pembentukan nilai Udara di method approval. Satu controller bisa menulis beberapa parameter dalam satu approval.

| Aksi pengguna | Kapan ada baris hasil? | Yang berubah saat aksi |
|---|---|---|
| Submit Input Analyst | Segera setelah formula berhasil, sebelum persetujuan manual | Header sesuai metode dan `ws_value_udara`. Beberapa metode juga mengisi `ws_value_lingkungan`. |
| Approve Worksheet | Hasil sudah ada | Status dan audit di header, serta riwayat menu `Analysis`. Tidak ada INSERT hasil pada handler yang diperiksa. |
| Approve FDL Direct | Saat parameter cocok dan syarat perhitungan terpenuhi | Status FDL, header yang disetujui, lalu INSERT atau UPDATE nilai sesuai menu. Urutan simpan berbeda per controller. |
| Approve FDL pendukung lab | Tindakan ini tidak membuat hasil WS | Contohnya Debu Personal, Mikrobiologi dan Senyawa Volatile. Pengolahan nilai dilakukan terpisah. |
| Approve parameter WS Final | Menggunakan hasil yang sudah ada | Pilihan `lhps`, catatan persetujuan dan, di jalur tertentu, NAB. Aksi Add Subkontrak dapat membuat hasil baru. |
| Approve sampel WS Final → TQC | Menggunakan hasil yang sudah ada | Contoh Ambient mengubah `order_detail.status` ke `1` lalu `2` dan mencatat riwayat. |

**Batas pemeriksaan.** Analisis 28 Desember 2026 pada backend `qa-backend-invoice` (`a24ab2990`), React `qa-frontend-patah` (`a118766fe`), serta metadata MySQL koneksi proyek. Fokus utama pada Web. Jalur LIMS, impor, dan penulis lain dipisahkan di bagian 5. Tidak menjalankan endpoint, worker, migration, atau membaca baris sampel. Jumlah data dan hasil perhitungan aktual belum diuji.

### Di mana status disimpan?

Pada skema yang diperiksa, `ws_value_udara` menyimpan nilai dan referensi header. Tabel ini tidak memiliki kolom `is_approved` atau `lhps`. Untuk mengetahui apakah sebuah nilai sudah disetujui, ikuti kolom penghubung pada bagian 2 dan 3 ke header sumber.

| Kolom status pada header | Tabel sumber |
|---|---|
| `is_approved` | `lingkungan_header`, `debu_personal_header`, `dustfall_header`, `microbio_header`, `swabtest_header`, `pencahayaan_header`, `kebisingan_header`, `sinaruv_header` |
| `is_approve` | `directlain_header`, `partikulat_header`, `getaran_header`, `isbb_header`, `medanlm_header`, `subkontrak` |
| `lhps` | Tersedia pada seluruh header di atas. Menandai pilihan hasil untuk pelaporan dan bisa berbeda dari status persetujuan awal. |

## 2. Submit Input Analyst dan Approve Worksheet

Frontend menggunakan `Api.fetchPost` dan `makeSlice(controller, action)`. [Route POST /api/route](../routes/web.php#L34) melewati middleware autentikasi dan `decrypt.slice`. [BaseController](../app/Http/Controllers/BaseController.php#L11) memilih controller dan method dari `X-Slice`. ID dari FDL, Worksheet, dan WS Final memiliki arti berbeda.

### Contoh dari awal sampai selesai untuk Spektro UV-VIS

1. Analis mengirim `no_sample`, `id_stp`, parameter, tanggal dan input sesuai form melalui `src/pages/analyst/running/input-analyst/InputAnalyst.js` baris 191–225. [addValueParamApi](../app/Http/Controllers/api/InputParameterController.php#L871) menentukan kategori dan metode. [Cabang Udara](../app/Http/Controllers/api/InputParameterController.php#L1417) memisahkan Debu Personal, Dustfall dan Lingkungan.
2. [HelperLingkungan](../app/Http/Controllers/api/InputParameterController.php#L2894) menolak header aktif dengan sampel dan parameter yang sama (403). Ia mencari FDL dan detail Lingkungan Hidup, Lingkungan Kerja, atau Senyawa Volatile. Query detail ini tidak mensyaratkan `is_approve = 1`. Jika beberapa sumber cocok, penugasan terakhir menang, dengan urutan Hidup → Kerja → Volatile. Untuk Pb, sumber detail dipilih berurutan dari TSP 24 jam, TSP 8 jam, TSP, Pb 24 jam, Pb 8 jam, lalu Pb.
3. Sistem menyiapkan data shift, flow, durasi, tekanan, suhu, sampel dan blanko. Ia memeriksa order aktif dan formula aktif dari `analyst_formula`. Cl2 membedakan Ambient dan ULK, O3 memisahkan kelompok penjerap. [AnalystFormula::process](../app/Services/AnalystFormula.php#L53) memanggil helper sesuai nama formula atau method internal. FDL atau formula yang tidak tersedia menghentikan jalur normal sebelum penyimpanan.
4. [Dalam transaksi](../app/Http/Controllers/api/InputParameterController.php#L3296), simpan `lingkungan_header` beserta parameter, STP, tanggal terima, catatan, data shift dan audit pembuat. Bila data absorbansi lapangan mengisi `ks_all`, `use_absorbansi = 1` dan `is_approved = 1`. Cabang ini tidak mengisi sendiri `approved_by/at` atau memanggil riwayat manual.
5. Hubungkan `lingkungan_header.id` ke `ws_value_udara.id_lingkungan_header`. [Bentuk nilai dan INSERT](../app/Http/Controllers/api/InputParameterController.php#L3344), lalu commit. Saat exception yang ditangkap terjadi, transaksi di-rollback. Di jalur Web ini INSERT `ws_value_lingkungan` dikomentari. `id_po` juga tidak dimasukkan ke payload WS walaupun order sudah ditemukan.
6. Untuk hasil pending, atasan membuka Worksheet. [WorksheetUdaraIndex](../app/Services/WorksheetUdaraIndex.php#L24) memfilter tahun dan status. `src/pages/analyst/worksheet-udara/WorksheetUdaraTable.js` baris 261–282 memeriksa tab pending dan akses, meminta konfirmasi, lalu mengirim **ID header**. Gravimetri juga mengirim `worksheet_source`.
7. [approveData Spektro](../app/Http/Controllers/api/SpektroUvVisUdaraController.php#L25) mencari header aktif. Bila sudah disetujui, respons 401. Jika lolos, simpan `is_approved = 1`, `approved_by` dan `approved_at`. [ApproveAnalystService](../app/Services/ApproveAnalystService.php#L30) mencari `history_app_reject` berdasarkan sampel dan menu `Analysis`. Jika ditemukan, hanya `approved_at` yang diperbarui. Bila belum ada, service membuat riwayat. Handler lalu commit. Riwayat ini tidak mengidentifikasi satu percobaan secara unik.

```mermaid
flowchart TD
    A["Submit Input Analyst"] --> B{"Header aktif untuk sampel dan parameter ini?"}
    B -->|Ada| C["Tolak duplikat"]
    B -->|Belum| D["Ambil detail FDL, order aktif dan formula"]
    D --> E{"Data tersedia dan kalkulasi berhasil?"}
    E -->|Tidak| F["Kembalikan galat tanpa hasil baru"]
    E -->|Ya| G["Transaksi simpan lingkungan_header dan ws_value_udara"]
    G -->|Exception tertangkap| H["Rollback"]
    G -->|Commit| I{"Absorbansi lapangan digunakan?"}
    I -->|Ya| J["Header sudah approved saat submit"]
    I -->|Tidak| K["Worksheet pending"]
    K --> L["Atasan memilih Approve dengan ID header"]
    L --> M{"Sudah approved?"}
    M -->|Ya| N["Tolak approval ulang"]
    M -->|Tidak| O["Update header dan riwayat Analysis"]
    O --> P["Hasil tersedia untuk evaluasi WS Final"]
    J --> P
```

### Perbedaan antarmetode

| Metode atau sumber Web | Header → penghubung di `ws_value_udara` | Hasil dan jalur approval |
|---|---|---|
| Spektro 13, ICP 14, Gravimetri 19 jalur Lingkungan | `lingkungan_header` → `id_lingkungan_header` | [HelperLingkungan](../app/Http/Controllers/api/InputParameterController.php#L3380) menyalin `C → hasil1`, `C1 → hasil2` sampai `C18 → hasil19` pada konfigurasi lokal. [Spektro](../app/Http/Controllers/api/SpektroUvVisUdaraController.php#L25), [ICP](../app/Http/Controllers/api/IcpUdaraController.php#L29) dan [Gravimetri](../app/Http/Controllers/api/GravimetriUdaraController.php#L23) mengubah header. |
| Debu Personal, ID parameter 633, 634, 635, 222 | `debu_personal_header` → `id_debu_personal_header` | [HelperDebuPersonal](../app/Http/Controllers/api/InputParameterController.php#L2862) menulis juga `ws_value_lingkungan`. `C15/C16 → hasil16/hasil17` dan satuan. |
| Dustfall, ID parameter 223 dan 224 | `dustfall_header` → `id_dustfall_header` | [HelperDustFall](../app/Http/Controllers/api/InputParameterController.php#L3941) mengisi `C5` dan `hasil6` beserta satuan. Direct Reading jenis sample juga dapat memanggil helper ini. Cabang [retest 223](../app/Http/Controllers/api/InputParameterController.php#L1570) memuat penulisan khusus ke Lingkungan. |
| Mikrobiologi Udara 32 | `microbio_header` → `id_microbiologi_header` | [HelperMikrobiologi](../app/Http/Controllers/api/InputParameterController.php#L4136) mengisi `hasil9` bila ada detail mikrobiologi. Jalur alternatif Swab mengisi `hasil10/11/13/14/19`. [Approve](../app/Http/Controllers/api/MikrobiologiUdaraController.php#L52) mengubah header. |
| Swab Test, kategori tersendiri yang berbagi tabel | `swabtest_header` → `id_swab_header` | [HelperSwabTest](../app/Http/Controllers/api/InputParameterController.php#L4252) mengisi `hasil10/11/13/14/19` dan satuan. [WorksheetSwab](../app/Http/Controllers/api/WorksheetSwabController.php#L117) menyetujui header. Pisahkan keputusan migrasi kategori ini. |
| Other Udara | `subkontrak` → `id_subkontrak` | [HelperOthers](../app/Http/Controllers/api/InputParameterController.php#L4512) langsung menyetujui Subkontrak. Bila tanggal terima sebelum 1 November 2025 dan ada header Lingkungan aktif, tautkan WS terakhir dari header itu dan ubah koreksi yang sudah terisi. Selain itu buat WS dengan `f_koreksi_N`. |

Rentang [column_ws](../config/column_ws.php#L12) lokal adalah Udara 1–23 dan Lingkungan 0–18. Loop berhenti ketika salah satu rentang habis. Default file konfigurasi Udara 0–22 berbeda dari pengaturan lokal. Kolom `hasil20` sampai `hasil23` tidak otomatis terisi melalui loop Lingkungan. `tekanan_u` dipetakan ke `tekanan_udara`, sedangkan `flow`, `durasi`, `suhu`, `k_sample`, `k_blanko`, `Qs`, bobot dan volume disalin bila tersedia.

**Pemilihan sumber dan approval otomatis.** [GravimetriUdaraIndex](../app/Services/GravimetriUdaraIndex.php#L16) membedakan `lingkungan`, `debu_personal` dan `dustfall`. Tanpa sumber, controller lama mencari ID yang sama berurutan pada tiga tabel. [AnalystApprove](../app/Services/AnalystApprove.php#L94) juga memiliki jalur otomatis untuk header Lingkungan, Debu Personal, Dustfall dan Subkontrak yang memenuhi filter umur minimal 24 jam. Jalur itu memperbarui status dan audit `SYSTEM` tanpa membuat WS. Aktivasi [worker](../app/Helpers/WorkerApproveAnalyst.php#L11) di server belum diverifikasi.

## 3. Approve FDL yang menulis hasil

Dari `src/pages/sampling/data-lapangan/`, ID yang dipilih adalah **ID data lapangan**. Contohnya `FdlCahaya.js` baris 357 dan `FdlLingkunganHidup.js` baris 242 memanggil `approve`, sedangkan `FdlLingkunganKerja.js` baris 333 memanggil `approveData`. Satu klik bisa menghasilkan nol, satu, atau beberapa hasil. Diagram berikut merangkum keputusan bisnis. Urutan operasi database yang spesifik ada di tabel.

```mermaid
flowchart TD
    A["Approve FDL"] --> B["Cari pengukuran, sampel, order dan parameter"]
    B --> C{"Jenis FDL?"}
    C -->|Pendukung lab| D["Setujui FDL tanpa membuat nilai WS"]
    C -->|Lingkungan| E["Pilih parameter order dan detail yang didukung"]
    C -->|Direct khusus| F{"Syarat jumlah data atau shift terpenuhi?"}
    E -->|Tidak ada target| D
    E -->|Ada target| G["Hitung setiap parameter dengan rata-rata atau formula"]
    F -->|Belum, approval parsial valid| D
    F -->|Ya atau tanpa syarat jumlah| G
    F -->|Kelompok PM kurang| X["Respons 400, periksa transaksi"]
    G --> H["Simpan header sesuai sumber dan status approval"]
    H --> I{"Ada nilai untuk kunci pencarian controller?"}
    I -->|Belum| J["INSERT ws_value_udara"]
    I -->|Ada| K["UPDATE ws_value_udara"]
    J --> L["Selesaikan persetujuan FDL dan efek samping menu"]
    K --> L
    D --> M["Belum ada hasil WS baru dari aksi ini"]
```

### Lingkungan Hidup dan Lingkungan Kerja

[FDL Lingkungan Hidup](../app/Http/Controllers/api/FdlLingkunganHidupController.php#L93) dan [FDL Lingkungan Kerja](../app/Http/Controllers/api/FdlLingkunganKerjaController.php#L158) membaca `order_detail.parameter`, memisahkan ID dan nama parameter, lalu mencocokkan daftar target dengan detail sampel. Keduanya memakai `updateOrCreate` pada header STP 30 dengan `is_approved = 1`, lalu mengisi dua tabel hasil untuk target yang cocok.

| Parameter | Sumber dan aturan | `ws_value_lingkungan` | `ws_value_udara` |
|---|---|---|---|
| Suhu | Rata-rata `suhu` | `C11` | `hasil12`, °C |
| Kelembaban | Rata-rata `kelembapan` | `C4` | `hasil5`, % |
| Laju Ventilasi | Indoor memakai `laju_ventilasi`, lokasi lain memakai `kecepatan_angin` | `C7` | `hasil8`, m/s |
| Kecepatan Angin, hanya jalur Kerja | Pemilihan kolom mengikuti lokasi. Rata-rata dikali 3,6 dan diformat empat desimal. Kode tetap memberi label m/s. | `C7` | `hasil8`, m/s |
| Pertukaran Udara, hanya jalur Kerja | [Cabang tersendiri](../app/Http/Controllers/api/FdlLingkunganKerjaController.php#L210) berdasarkan detail. Formula menerima seluruh kelompok yang cocok dan dipanggil dalam loop detail. | `C17` | `hasil18` dan satuan dari formula |
| Tekanan Udara | Ada dalam daftar target keduanya tetapi tanpa pemetaan `hasilN` di blok simpan. | Tidak ada nilai C yang ditetapkan | Bisa ada baris tanpa nilai hasil. Jangan mengubahnya menjadi nol. |

Kunci header umumnya `no_sampel + id_parameter`, khusus Pertukaran Udara `no_sampel + parameter`. Kunci nilai adalah `no_sampel + id_lingkungan_header`, atau `no_sampel + lingkungan_header_id` di tabel Lingkungan. Update status FDL dan detail tetap terjadi bila daftar target kosong. Jalur Kerja memanggil notifikasi sebelum commit. Pengaturan pembulatan awal dan pemformatan akhir berbeda antarcontroller.

**Contoh.** Jika order Lingkungan Hidup memuat Suhu, Kelembaban, dan SO2 saja, dua target pertama menghasilkan dua pasangan baris WS bila belum ada. SO2 tidak dibuat oleh loop ini. Hasil SO2 jalur Spektro dibuat ketika analis submit. Approve Worksheet berikutnya tidak menambah baris hasil SO2.

### Direct lain dan metode khusus

Semua tautan berikut mengarah ke method `approve` Web. Nama kolom penghubung merujuk ke `ws_value_udara`. Istilah *aktif* menunjukkan filter yang relevan, bukan jaminan semua query memakainya.

| Menu dan aturan saat Approve | Header → penghubung | Nilai yang ditulis |
|---|---|---|
| [Pencahayaan](../app/Http/Controllers/api/FdlCahayaController.php#L143) mengambil parameter pertama order aktif, mendekode `pengukuran`, menjalankan formula, kemudian mencari header dan WS pertama per sampel tanpa filter aktif. | `pencahayaan_header` → `id_pencahayaan_header` | `hasil1`, satuan, `id_po`. Header langsung `is_approved = 1` dan `lhps = 1`. |
| [Direct Lain](../app/Http/Controllers/api/FdlDirectLainController.php#L137) menghitung jumlah approved sebelumnya per sampel dan parameter. Ia menyimpan approval baris sekarang. Bila jumlah sebelumnya + 1 ≥ jumlah baris dengan awalan shift yang sesuai, hitung kelompok itu. | `directlain_header` → `id_direct_lain_header` | `c1…c5, c15…c17, c23` dipetakan ke `hasil` dengan nomor yang sama. Upsert per sampel dan header jika hasil tersedia. |
| [Partikulat Meter](../app/Http/Controllers/api/FdlPartikulatMeterController.php#L154) membandingkan jumlah kelompok shift dengan total sampel dan parameter. Kelompok kurang memberi 400. Hasil ditulis bila jumlah approved sebelumnya + 1 ≥ total dan PM diizinkan. PM 10 dan PM 2.5 varian 24 Jam hanya diterima pada `27-Udara Lingkungan Kerja`. | `partikulat_header` → `id_partikulat_header` | Formula `DirectPartikulatPM`. `hasil1/2/16/17`, satuan. Header juga menyimpan `pengukuran` berupa JSON. |
| [Kebisingan](../app/Http/Controllers/api/FdlKebisinganController.php#L99) memakai jumlah **sebelum** baris kini disetujui. 24 Jam perlu ≥ 6, 8 Jam ≥ 7, Sesaat langsung mencari formula. Hasil disimpan hanya jika formula terpilih. | `kebisingan_header` → `id_kebisingan_header` | `hasil1/2`, satuan. Cari WS aktif per sampel dan header. |
| [Kebisingan Personal](../app/Http/Controllers/api/FdlKebisinganPersonalController.php#L185) memakai parameter pertama, menghitung NAB dari durasi dan menandai `is_personal`. [Kebisingan Sound Meter](../app/Http/Controllers/api/FdlKebisinganSoundMeterController.php#L92) memerlukan pembacaan yang diterima oleh `calculateSoundMeter`. | `kebisingan_header` → `id_kebisingan_header` | Personal menyalin `value_kebisingan` ke `hasil1` dan menyimpan `nab`. Sound Meter menyimpan `hasil1` dan dBA. Keduanya mencari WS aktif per sampel. |
| [Iklim Panas](../app/Http/Controllers/api/FdlIklimPanasController.php#L159) dan [Iklim Dingin](../app/Http/Controllers/api/FdlIklimDinginController.php#L159) menghitung satu sampel ketika jumlah approved sebelumnya + 1 **sama dengan** total pengukuran. | `isbb_header` → `id_iklim_header` | Panas menyimpan `hasil1/2` sebagai JSON. Dingin menyimpan `hasil1` dan `hasil_asli` dari `raw_data`. |
| [Getaran](../app/Http/Controllers/api/FdlGetaranController.php#L151) menghitung sesuai kategori dan satuan. [Getaran Personal](../app/Http/Controllers/api/FdlGetaranPersonalController.php#L160) menggunakan formula. | `getaran_header` → `id_getaran_header` | `hasil1` berupa JSON pada jalur Getaran atau keluaran formula Personal. |
| [Sinar UV](../app/Http/Controllers/api/FdlSinarUVController.php#L167) menghitung hasil dan NAB. | `sinaruv_header` → `id_sinaruv_header` | `hasil1/2/3` untuk mata, siku dan betis, serta `nab`. |
| [Medan Listrik dan Magnet](../app/Http/Controllers/api/FdlMedanLMController.php#L179) memproses data lapangan per parameter. | `medanlm_header` → `id_medan_lm_header` | `hasil1` dan `hasil_asli` berbentuk JSON, NAB khusus pada parameter tertentu. Kode juga mencoba menulis `hasil24/25/26` dan `frekuensi`. Lihat risiko skema di bagian 6. |

**Perhatikan jenis penyimpanannya.** `updateOrCreate` mencari berdasarkan kunci yang diberikan. `new WsValueUdara` dilanjutkan `save()` melakukan INSERT, sedangkan `save()` pada model hasil pencarian melakukan UPDATE bila nilai berubah. Getaran, Getaran Personal, Sinar UV dan Iklim Panas membuat WS baru ketika header belum ada. Bila header ada, keempatnya mengandalkan hasil pencarian WS aktif per sampel. Header tanpa WS atau sampel dengan beberapa WS perlu diuji tersendiri.

**FDL tanpa INSERT ke tabel ini.** [Debu Personal](../app/Http/Controllers/api/FdlDebuPersonalController.php#L134), [Mikrobiologi](../app/Http/Controllers/api/FdlMicrobiologiController.php#L90), [Senyawa Volatile](../app/Http/Controllers/api/FdlSenyawaVolatileController.php#L120) dan [Sound Meter / LSM](../app/Http/Controllers/api/FdlSoundMeterController.php#L91) menyetujui data lapangan tanpa membuat `ws_value_udara` di handler tersebut. [Ergonomi](../app/Http/Controllers/api/FdlErgonomiController.php#L93) memakai header tersendiri dengan `id_lapangan`. Jangan menggolongkan sumber hanya berdasarkan nomor STP.

## 4. Dari hasil yang disetujui sampai Draft LHP

1. **WS Final.** [Detail Lingkungan Hidup](../app/Http/Controllers/api/WsFinalUdaraUdaraLingkunganHidupController.php#L180) menggabungkan header yang memenuhi filter, lalu membaca `ws_udara` atau `ws_value_linkungan` sesuai sumber. [approveWSApi](../app/Http/Controllers/api/WsFinalUdaraUdaraLingkunganHidupController.php#L553) menggunakan `data_type` dan ID sumber. Contoh Lingkungan, bila parameter sudah dipilih untuk sampel ini, aksi membatalkan pilihan tersebut. Jika belum, set `lhps = 1` pada header pilihan dan kirim [ApproveWsParameterJob](../app/Jobs/ApproveWsParameterJob.php#L30). Ini bukan pembuatan nilai awal.
2. **Koreksi dan penolakan.** [updateNilaiUji](../app/Http/Controllers/api/WsFinalUdaraUdaraLingkunganHidupController.php#L1253) dapat mengubah `f_koreksi_N` serta mencatat log. [rejectAnalys](../app/Http/Controllers/api/WsFinalUdaraUdaraLingkunganHidupController.php#L461) menurunkan flag persetujuan header sesuai sumber dan mengisi alasan serta audit. Reject, batal pilih LHPS, hapus, dan retest harus tetap dibedakan.
3. **Approve sampel.** `src/pages/technical-control/ws-final-udara/udara-lingkungan-hidup/UdaraLingkunganHidup.js` baris 100–111 mengirim ID order, keterangan dan `detail_data`. [validasiApproveWSApi](../app/Http/Controllers/api/WsFinalUdaraUdaraLingkunganHidupController.php#L902) meneruskan ke [validateAndApprove](../app/Services/WsFinalApprovalService.php#L2204) untuk mengisi `order_detail.status = 1` dan riwayat. Bila tabel terkait tersedia, service menyimpan `ws_final_approval_header` serta detail dari `nilai_uji` yang dikirim. [Job parameter](../app/Services/WsFinalApprovalService.php#L2359) juga mempunyai jalur simpan detail.
4. **TQC dan Draft.** [TQC Ambient](../app/Http/Controllers/api/TqcUdaraLingkunganHidupController.php#L28) menampilkan status 1. Approve menjadikannya 2 dan mencatat riwayat, reject menjadi 0. [Draft Ambient](../app/Http/Controllers/api/DraftUdaraAmbientController.php#L635) memakai detail draft yang telah disimpan bila ditemukan. Untuk draft baru, [relasi OrderDetail](../app/Models/OrderDetail.php#L655) mengambil header aktif dan disetujui tanpa memfilter `lhps` secara seragam. [Draft ULK](../app/Http/Controllers/api/DraftUlkController.php#L854) dapat melengkapi sampel yang belum tersimpan.
5. **Pemilihan nilai.** [HelperSatuan](../app/Helpers/HelperSatuan.php#L10) membaca `template_satuan.column_number`. [Draft Ambient](../app/Http/Controllers/api/DraftUdaraAmbientController.php#L944) memilih sumber Udara jika ada isi, selain itu Lingkungan. [Pemilihan hasil](../app/Http/Controllers/api/DraftUdaraAmbientController.php#L1011) mendahulukan koreksi yang terisi untuk indeks tujuan, lalu nilai asli dan alternatif per satuan. Contoh indeks 2 menggunakan `f_koreksi_2` lalu `hasil2`, atau `f_koreksi_c1` lalu `C1` untuk sumber Lingkungan. Nilai nol tetap valid. [Ekstraksi WS Final](../app/Services/WsFinalApprovalService.php#L1934) mempunyai urutan alternatif sendiri.

**Efek samping model.** [SyncsWsFinalApproval](../app/Models/Concerns/SyncsWsFinalApproval.php#L16) menanggapi perubahan `lhps`. [OrderDetail](../app/Models/OrderDetail.php#L14) menanggapi perubahan status. Ada [pengecualian kategori](../app/Services/WsFinalApprovalService.php#L103), termasuk jalur biasa Ambient dan Lingkungan Kerja. Mengalihkan penyimpanan tanpa memeriksa job, event, dan data dari frontend berisiko membuat nilai persetujuan berbeda dari nilai di laporan.

## 5. Penulis lain yang perlu diperhitungkan

| Jalur | Perilaku yang perlu dipertahankan atau diperiksa |
|---|---|
| LIMS Input Analyst | [LimsInputParameterController](../app/Http/Controllers/api/LimsInputParameterController.php#L3313) mempunyai enam jalur `create` seperti Web. Khusus Lingkungan, ia memetakan `C…C16` ke `hasil1…hasil17` secara eksplisit **dan** menyimpan `ws_value_lingkungan`. |
| LIMS FDL | Ditemukan penulisan di 10 controller dengan pola `LimsFdl…Controller` untuk Cahaya, Getaran Personal, Iklim Panas, Kebisingan, Kebisingan Personal, Lingkungan Hidup, Lingkungan Kerja, Medan LM, Partikulat Meter dan Sinar UV. Contoh [Kebisingan](../app/Http/Controllers/api/LimsFdlKebisinganController.php#L775) memakai upsert. [Medan LM](../app/Http/Controllers/api/LimsFdlMedanLMController.php#L215) berbeda dari Web. Verifikasi koneksi dan ruang nomor order karena [Sector](../app/Models/Sector.php#L8) membedakan namespace model LIMS dan model biasa. |
| ICP | [DraftIcp::saveData](../app/Http/Controllers/api/DraftIcpController.php#L307) menyimpan header STP 14 dan WS Udara. [Import instrumen](../app/Http/Controllers/external/HandleFileInstrument.php#L732) dapat menulis kedua WS. [handleSubmitAllUdara](../app/Http/Controllers/api/DraftIcpController.php#L1162) memuat penulisan ke WS Lingkungan. |
| Sound Meter | [SoundMeter::submitData](../app/Http/Controllers/api/SoundMeterController.php#L392) dan [DataSoundMeter::submitData](../app/Http/Controllers/api/DataSoundMeterController.php#L312) dapat membuat hasil Kebisingan di luar Approve FDL. |
| Add Subkontrak WS Final | [Lingkungan Hidup](../app/Http/Controllers/api/WsFinalUdaraUdaraLingkunganHidupController.php#L844) dan [Lingkungan Kerja](../app/Http/Controllers/api/WsFinalUdaraUdaraLingkunganKerjaController.php#L1099) menonaktifkan WS aktif lama bila ditemukan, menyetujui Subkontrak dan membuat WS Udara baru berisi koreksi. [Pencahayaan](../app/Http/Controllers/api/WsFinalUdaraPencahayaanController.php#L559) justru menulis WS Lingkungan. |
| Impor nilai | [ImportHasilPengujian](../app/Http/Controllers/external/ImportHasilPengujian.php#L114) cabang Ambient dan [ULK](../app/Http/Controllers/external/ImportHasilPengujian.php#L344) dapat memperbarui baris atau membuat WS terkait Subkontrak berisi `f_koreksi_1…17`. |
| Pemutakhiran dan data lama | [FixingAnalyst](../app/Http/Controllers/api/FixingAnalystController.php#L244) mengubah nilai, [PerubahanSampelService](../app/Services/PerubahanSampelService.php#L185) mengubah nomor sampel. [AppAnalyst](../app/Http/Controllers/api/AppAnalystController.php#L1419) memuat penulisan Lingkungan. Lacak pemakaian aktual sebelum menonaktifkan tabel lama. |

Inventaris ini berdasarkan kode yang dapat menulis nilai. Belum ada bukti trafik setiap menu. Salinan bertanggal `InputParameterController-14-07-2026.php` dan helper privat `processAndUpdateWorkspace` yang tidak dipanggil oleh `FdlDirectLainController::approve` tidak dihitung sebagai pintu masuk tambahan.

## 6. Risiko sebelum implementasi

| Prioritas | Temuan | Dampak dan tindakan |
|---|---|---|
| Tinggi | [Migration pembuatan tabel](../database/migrations/2026_12_09_000000_create_hasil_analisa_udara_table.php#L11) kini mendefinisikan 45 kolom dan indeks yang sesuai dengan skema MySQL yang diperiksa. Versi sebelumnya hanya membuat 27 kolom. | Perubahan ini berlaku saat membuat tabel baru. Periksa skema instalasi lama secara terpisah. Migration tambahan pada commit `e9ea7d8b4` di `qa-backend-psikologi` menambahkan 17 kolom yang sudah tercakup dan tidak memuat `note_migrasi`. Jangan menjalankan keduanya pada tabel yang sudah lengkap. |
| Tinggi | Metadata `ws_value_udara` berisi 97 kolom, hanya primary key sebagai indeks yang terlihat. [Medan LM Web](../app/Http/Controllers/api/FdlMedanLMController.php#L236) mengisi empat atribut yang tidak terlihat pada skema itu. | Berisiko gagal saat `save()`. Uji pada skema yang dipakai deployment dan sepakati penyimpanan atribut ini. Belum direproduksi lewat endpoint. |
| Tinggi | Sebagian WS dicari hanya berdasarkan sampel. `id_po` bisa tidak diisi. Header `subkontrak` pada skema ini tidak memiliki `id_parameter`. [Kode analisa Worksheet](../app/Models/Concerns/HasWorksheetUdaraAnalysisCode.php#L23) memakai kecocokan sampel dan nama parameter lalu ID pertama. | Sampel berulang atau dua header dengan angka ID sama bisa tertukar. Validasi order, tipe sumber dan identitas percobaan. Pisahkan kecocokan ambigu ke laporan. |
| Tinggi | `ws_value_lingkungan` memiliki 77 kolom. Ada penulisan ganda, jalur hanya Lingkungan, dan WS dengan dua referensi akibat Subkontrak lama. | Gabungkan berdasarkan jenis header dan ID, lalu cek konflik per nilai. Menghitung setiap baris WS sebagai hasil terpisah dapat menggandakan atau menghilangkan nilai. |
| Tinggi | Jalur agregasi menghitung persetujuan sebelum update. Beberapa controller keluar dari transaksi lebih awal, misalnya PM kurang data. Kebisingan Personal menyimpan beberapa model tanpa transaksi eksplisit di handler. | Uji klik ganda, dua approval bersamaan, dan gagal simpan. Tambahkan transaksi atomik serta penguncian kelompok saat implementasi. Indeks unik saja tidak melindungi perhitungan jumlah. |
| Sedang | Konfigurasi indeks, konversi Kecepatan Angin, Tekanan Udara tanpa nilai, serta pencarian alternatif WS Final dan Draft berbeda. | Bandingkan hasil tampilan dan laporan dengan kondisi lama. Perubahan rumus, satuan atau aturan approval memerlukan keputusan bisnis tersendiri. |

Pemeriksaan hanya memakai `information_schema` dalam transaksi read-only. Tidak ada trigger terkait yang terlihat oleh akun ini. Status pemakaian tabel target dan jumlah baris tidak disimpulkan dari metadata.

## 7. Usulan satu tabel hasil

**Satu baris `hasil_analisa_udara` mewakili satu percobaan dari satu sumber untuk satu parameter pada satu order detail.** Satu baris bisa memuat banyak satuan. FDL mentah, order, master formula, riwayat persetujuan, dan salinan laporan tersimpan tetap menjalankan fungsi masing-masing. Tujuannya satu tempat penyimpanan hasil analisa dan status per percobaan.

Indeks unik `hasil_udara_sumber_percobaan_unique` sudah terlihat di database pada kombinasi `(id_order_detail, id_parameter, sumber_analisa, referensi_analisa, percobaan_ke)`. Kelima kolom ini wajib terisi. Nilai kode sumber dan format referensi di bawah adalah usulan yang perlu diselaraskan dengan data migrasi.

```mermaid
flowchart TD
    A["Submit analis, impor, atau Approve FDL"] --> B{"Sudah waktunya menyimpan hasil?"}
    B -->|Belum| C["Simpan status FDL yang sah saja"]
    B -->|Ya| D["Tentukan order, parameter, sumber, referensi dan percobaan"]
    D --> E{"Identitas tunggal dan valid?"}
    E -->|Tidak| F["Tolak transaksi baru atau catat konflik migrasi"]
    E -->|Ya| G["Validasi dan hitung sesuai metode"]
    G --> H["Simpan satu baris hasil_analisa_udara secara atomik"]
    H --> I{"Perlu approval manual?"}
    I -->|Ya| J["Worksheet menyetujui ID hasil yang sama"]
    I -->|Tidak| K["Gunakan status otomatis sesuai sumber"]
    J --> L["WS Final memilih hasil dan menyimpan koreksi terpisah"]
    K --> L
    L --> M["TQC dan Draft membaca melalui pemetaan yang sama"]
    M --> N["Pertahankan laporan tersimpan dan riwayat"]
```

| Data yang dibutuhkan | Pemetaan yang diusulkan |
|---|---|
| Identitas | `id_order_detail` dari order yang terverifikasi. Perlakukan `id_po` sebagai petunjuk. Cocokkan sampel, kategori, parameter dan sumber. `no_sampel`, `id_parameter`, `nama_parameter` dan `jenis_analisa` wajib ada. Pertahankan `id_stp`, `tanggal_terima`, `kode_analisa` dan `id_data_kode_analisa` jika tersedia. |
| Referensi sumber | Untuk analis gunakan ID baris kode analisa jika cocok tunggal. Untuk Direct gunakan identitas pengukuran mandiri atau kelompok yang menghasilkan satu nilai, termasuk lingkup shift yang sah. Nomor baris FDL terakhir tidak stabil sebagai identitas kelompok. Untuk impor atau Subkontrak gunakan referensi dokumen atau hasil yang stabil. |
| Input | `input_analis` wajib JSON. Simpan input sesuai metode, shift, absorbansi, referensi FDL dan konteks kalkulasi yang tersedia. Jangan membuat input fiktif untuk data historis. |
| Hasil asli | `hasil_analisa` wajib JSON. Pertahankan kunci `hasilN`, satuan, NAB, data pendukung dan struktur nilai khusus. Normalisasi `C → hasil1`, `C1 → hasil2` dan seterusnya hanya untuk pemetaan Lingkungan yang sesuai. Direct Lain memakai `c1 → hasil1`. Pertahankan nol, teks batas deteksi, presisi, data terstruktur dan perbedaan nilai kosong. |
| Koreksi | `input_koreksi` menyimpan masukan dan konteks koreksi termasuk arti `tipe_koreksi`. `hasil_analisa_koreksi` menyimpan `f_koreksi_N`. Jaga jejak nilai `f_koreksi_cN` dari Lingkungan dan Subkontrak tanpa hasil dasar. Jangan menimpa hasil asli. |
| Status | Normalisasi `is_approve` atau `is_approved` header ke `is_approved` hasil. Pisahkan audit `approved_atasan_*`, pilihan `lhps` dan audit `approved_tc_*`. Pertahankan sumber persetujuan otomatis tanpa mengarang nama atasan. Status sampel tetap di `order_detail`. |
| Riwayat | Simpan `is_active`, `no_sampel_lama`, catatan, reject, retest dan audit penghapusan. Isi `legacy_header_type`, `legacy_header_id`, `legacy_ws_value_udara_id`, `legacy_ws_value_lingkungan_id` sesuai asal. Gunakan `note_migrasi` untuk pengecualian yang sudah diselesaikan jika formatnya disepakati. |

**Aturan tulis yang disarankan.** Submit baru membuat percobaan. Approve Worksheet hanya mengubah status percobaan yang sama dan riwayat. Approval FDL yang membentuk hasil menghitung satu kali untuk lingkup yang disepakati. Pengulangan permintaan yang sama tidak boleh menambah percobaan atau menimpa hasil final. Retest yang sah membuat percobaan berikutnya. Pembetulan hasil tetap memakai jalur koreksi. Selama transisi, petakan ID lama bersama jenis header ke ID hasil baru agar tombol pada daftar dan detail menunjuk percobaan yang sama.

### Tahapan dan batas pengalihan

1. **Siapkan pembanding.** Samakan skema, sepakati identitas sumber, batas kategori Swab, perlakuan Subkontrak ganda serta arti audit TC per parameter dan per sampel. Lakukan dry run data historis dengan laporan cocok, tidak lengkap, ambigu dan konflik. Jangan membaca semua hasil dari `ws_value_udara` saja.
2. **Mulai dari Input Analyst.** Cocokkan header dengan kedua WS. Bandingkan data baru dengan keluaran lama di lingkungan uji sebelum mengganti pembacaan Worksheet. Pertahankan nama field respons, ID tindakan dan sumber Gravimetri selama masa transisi.
3. **Lanjutkan per kelompok FDL dan impor.** Uji persetujuan parsial, perhitungan agregat, LIMS dan Subkontrak. Aktifkan jalur baru bertahap per sumber setelah perbandingan lulus.
4. **Alihkan pembaca dan tindakan lanjutan.** Cakup koreksi, reject, retest, perubahan nomor sampel, WS Final, TQC, Draft dan proses otomatis. Hentikan penulisan ke WS lama setelah seluruh jalur dan selisih tervalidasi. Jangan menghapus tabel lama pada tahap ini.
5. **Jika perlu kembali.** Hentikan pengalihan sumber terkait, rekonsiliasi perubahan sejak perpindahan termasuk koreksi dan approval, lalu kembalikan pembaca dan penulis ke versi lama yang datanya sudah sinkron. Siapkan salinan pemulihan sebelum migrasi data.

### Skenario penerimaan sebelum implementasi dipakai

| Kasus uji | Hasil yang harus diperiksa |
|---|---|
| Spektro manual lalu Approve dua kali | Satu percobaan, hasil asli sama, perubahan status dan riwayat sesuai handler, tanpa baris tambahan. |
| Absorbansi tersedia, atau worker otomatis | Tidak menunggu klik manual. Audit sumber sesuai jalur yang benar. |
| ID Gravimetri sama di tiga tabel | Hanya sumber yang dipilih berubah. |
| Suhu, Kelembaban, SO2 dan parameter tanpa target | Jumlah hasil sesuai parameter yang benar-benar diproses. SO2 tetap berasal dari analis. |
| Pencahayaan, Sinar UV, Getaran, Medan LM | Bandingkan struktur JSON, nilai, NAB dan satuan. Uji `lhps` Pencahayaan serta kecocokan skema Medan LM. |
| Direct Lain lintas shift, PM kurang data, Iklim belum lengkap | Tidak ada nilai prematur. Hitung berdasarkan kelompok yang benar. Kegagalan tidak meninggalkan status parsial yang tidak sah. |
| Kebisingan 24 Jam dan 8 Jam | Bandingkan tepat sebelum dan saat ambang, serta dua approval yang datang bersamaan. |
| WS Lingkungan saja, kedua WS, koreksi saja, order ambigu | Satu hasil untuk satu percobaan yang cocok. Nilai berbeda atau identitas yang tidak pasti masuk laporan konflik. |
| Koreksi nol, teks MDL, ganti satuan, reject, retest | Hasil asli utuh, koreksi dan pilihan tampil sesuai pembaca lama, percobaan lama tetap terlacak. |
| WS Final → TQC → Draft baru dan tersimpan | Bandingkan status dan nilai yang terlihat, termasuk snapshot WS Final. Draft yang sudah tersimpan tidak diam-diam berubah. |

Daftar di atas adalah rencana verifikasi. Belum ada perubahan kode aplikasi atau pemindahan data.
