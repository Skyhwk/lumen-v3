# Migrasi riwayat hasil Direct Udara dari WS lama

## Charter project

Tipe Feature · Prioritas Normal · Aplikasi Backend Lumen V3

### Ringkasan bisnis

Salin hasil historis dari 14 menu Data Lapangan Udara di `ws_value_udara` dan `ws_value_lingkungan` ke `hasil_direct_udara`. Pertahankan nilai yang pernah terbit, koreksi, pilihan WS Final, status dan riwayat petugas. Tabel lama tetap tersedia untuk operasional dan pembandingan.

### Acceptance criteria

- [ ] Laporan mencakup 14 menu, kedua sumber WS, hasil aktif dan riwayat nonaktif. Setiap baris sumber dapat ditelusuri ke target atau alasan pengecualiannya.
- [ ] Satu pengujian yang terwakili di dua WS hanya menghasilkan satu record. Hasil Input Analyst, Other dan Subkontrak tidak ikut tersalin.
- [ ] Nilai, indeks hasil, satuan, MDL, NAB, koreksi, status, LHPS dan audit sesuai sumber. Tidak ada kalkulasi atau approval ulang.
- [ ] Data ambigu dilaporkan beserta identitas sumber dan alasan. Data lama dan hasil yang sudah ada di target tidak ditimpa.
- [ ] Dry run tidak menulis database. Pengulangan migrasi dengan sumber yang sama menghasilkan nol insert tambahan, termasuk riwayat nonaktif.
- [ ] Laporan rekonsiliasi menyatakan berapa hasil yang berhasil, sudah sesuai, tertahan dan gagal. Seluruh selisih dapat dijelaskan sebelum pengalihan pembacaan.

## P1 - Buat dan uji migrasi historis 14 menu Direct Udara

### Identitas dan penugasan

Satu paket untuk satu programmer backend. Urutan 1. PIC, jadwal dan estimasi diisi koordinator.

### Deskripsi

Buat command migrasi yang dapat dijalankan per menu atau seluruh menu. Gunakan mode SELECT saja sebagai default, dengan opsi tulis eksplisit setelah laporan diperiksa. Siapkan laporan CSV, tes dan panduan eksekusi. Cakupan hanya penyalinan data ke tabel yang sudah tersedia. Tidak mengubah controller approval, formula, struktur tabel, konfigurasi aplikasi, Worksheet, WS Final, TQC, Draft atau LHP.

### Alur teknis

Hasil pertama yang diserahkan adalah laporan dry run beserta seluruh kandidat konflik. Ikuti langkah A–G di bawah untuk setiap menu. Programmer menguji mode tulis di QA. Koordinator dan TC meninjau keputusan konflik sebelum penggunaan di produksi.

1. Tetapkan batas pembacaan per sumber dan urutan ID yang stabil. Hitung total setiap tabel secara terpisah. Baca header dan FDL termasuk yang nonaktif, lalu cocokkan dari kedua arah untuk menemukan WS tanpa header dan header tanpa WS. Jangan menggunakan relasi model yang diam-diam menyaring riwayat.
2. Identifikasi sumber melalui tipe dan ID header, nomor sampel, order, parameter, STP, kategori dan anggota FDL. Periksa `id_po` terhadap order bila tersedia. Jika kosong, gunakan relasi lain yang membuktikan satu order. Jangan menebak berdasarkan nomor sampel, ID terbesar, nama parameter atau nilai yang sama.
3. Ikuti tabel pemetaan di bawah. Khusus Lingkungan, periksa STP 30 dan bukti Direct dari FDL. Singkirkan hasil Analyst yang berbagi header. Tentukan varian menu dari FDL, penanda personal dan metode yang cocok. Bila bukti tidak cukup, tahan.
4. Cocokkan WS Udara saja, WS Lingkungan saja, dan pasangan keduanya. Satukan dua sumber hanya bila terbukti mewakili satu hasil. Simpan kedua ID. Bila nilai pada indeks yang sama berbeda atau relasi bercabang, laporkan seluruh kandidat. Jangan membuat hasil baru dari FDL yang belum menghasilkan WS.
5. Susun data target sesuai kontrak di bawah. Jangan panggil jalur approval `HasilDirectUdaraWriter::write()` karena mengatur approval dan waktu. Gunakan proses insert khusus untuk mempertahankan status asli tanpa event bisnis.
6. Periksa konflik di seluruh kandidat sebelum membagi batch, termasuk antar-menu dalam kelompok yang sama dan terhadap data target hasil dual write. Tahan seluruh kelompok yang berebut satu kunci aktif. Jangan memilih baris yang kebetulan dibaca dahulu.
7. Buat laporan dry run dengan SELECT saja. Pisahkan hitungan baris fisik WS dari jumlah hasil setelah pemasangan. Laporkan juga irisan dengan 28 FDL historis di `hasil_analisa_udara` berdasarkan audit sebelumnya. Verifikasi ulang jumlahnya, jangan memindahkan atau menghapus baris tersebut.
8. Uji mode tulis pada database QA. Baca maksimal 1.000 hasil per batch, periksa ulang sumber dan target dalam transaksi, kunci order dengan urutan konsisten bersama penulis aktif. Bila sumber berubah sejak dry run, tahan dan laporkan. Insert hanya kandidat yang lolos. Jika gagal, rollback batch dan catat posisi terakhir yang sudah commit. Beri jeda 5 detik antarbatch. Simpan checkpoint di luar tabel bisnis.
9. Jalankan ulang terhadap sumber yang sama. Cocokkan identitas lama dan isi target untuk hasil aktif serta nonaktif. Lewati baris identik, laporkan perbedaan tanpa UPDATE. Hindari dua proses migrasi bersamaan. Jangan gunakan INSERT IGNORE, REPLACE atau upsert yang menimpa hasil.
10. Rekonsiliasi per menu dan kelompok. Lampirkan contoh verifikasi nilai yang dibaca WS Final sampai LHP yang sudah tersimpan untuk tiap menu yang memiliki contoh. Pertahankan perbedaan sah akibat koreksi atau MDL saat pembacaan. Serahkan command, cara melanjutkan batch gagal, hasil uji dan daftar konflik sebelum penulisan produksi.

### Pemetaan 14 menu

Kolom penghubung berikut adalah kandidat untuk diperiksa pada data historis. Validasi juga nomor sampel dan asal FDL. Kolom berawalan id_ pada tabel ini merujuk ke WS Udara, sedangkan lingkungan_header_id merujuk ke WS Lingkungan.

| Kode menu | Header dan penghubung | Data khusus |
|---|---|---|
| LINGKUNGAN_HIDUP | lingkungan_header, id_lingkungan_header atau lingkungan_header_id | hasil12/C11, hasil5/C4, hasil8/C7 |
| LINGKUNGAN_KERJA | lingkungan_header, dua relasi yang sama | Termasuk hasil18/C17 serta angin. Pertahankan tekanan kosong |
| DIRECT_LAIN | directlain_header, id_direct_lain_header | Shift, hasil1–5, 15–17, 23 |
| PARTIKULAT_METER | partikulat_header, id_partikulat_header | Pengukuran dan hasil1, 2, 16, 17 |
| KEBISINGAN | kebisingan_header, id_kebisingan_header | Durasi, min, max, LS, LM, LEQ dan hasil1/2 |
| KEBISINGAN_PERSONAL | kebisingan_header, id_kebisingan_header | Personal, pekerja, durasi, hasil1 dan NAB |
| KEBISINGAN_SOUND_METER | kebisingan_header, id_kebisingan_header | Pembacaan per shift, min, max, LS, LM, LEQ |
| PENCAHAYAAN | pencahayaan_header, id_pencahayaan_header | hasil1 numerik atau JSON, jenis, NAB, LHPS asli |
| GETARAN | getaran_header, id_getaran_header | Titik, sumbu, hasil terstruktur dan koreksi |
| GETARAN_PERSONAL | getaran_header, id_getaran_header | Personal, sumbu, satuan dan NAB |
| IKLIM_PANAS | isbb_header, id_iklim_header | hasil1/2, aktivitas, NAB dan ekuivalen |
| IKLIM_DINGIN | isbb_header, id_iklim_header | hasil1, hasil_asli, suhu, angin dan interpretasi |
| SINAR_UV | sinaruv_header, id_sinaruv_header bila tersedia | hasil1/2/3 mata, siku, betis, waktu dan NAB |
| MEDAN_LM | medanlm_header, id_medan_lm_header | hasil1, hasil_asli, hasil24–26, frekuensi dan NAB khusus bila tersedia |

### Kontrak penyimpanan

- Identitas berasal dari order, header dan parameter terverifikasi. Isi kode_menu dan id_stp sesuai sumber. Jangan memakai ID 0 sebagai pengganti ID asli.
- input_fdl memuat input yang bisa dibuktikan, tabel dan ID seluruh anggota, urutan shift, durasi dan pengukuran terkait. Jika input wajib tidak dapat ditelusuri, laporkan. Jangan mengarang data dari formula terkini.
- hasil_analisa mempertahankan hasilN pada indeks aslinya, satuan, nilai khusus menu dan JSON bertingkat. Pertahankan nol, NULL, tanda < dan presisi. Gunakan mapping C ke hasilN sesuai menu tanpa menghitung ulang.
- Pisahkan tipe_koreksi, input_koreksi, hasil_analisa_koreksi dan evaluasi_tc. Pertahankan nilai awal ketika koreksi tersedia.
- Salin is_active, is_approved atau is_approve, lhps, catatan, informasi pembuat, perubahan, approval atasan, TC dan reject sesuai bukti asal. Jangan mengganti pembuat atau tanggal yang hilang dengan operator migrasi atau waktu sekarang.
- Isi legacy_header_type, legacy_header_id dan kedua legacy_ws_value_*_id sesuai sumber yang benar-benar tersedia. Bandingkan identitas ini saat mengulang migrasi, termasuk riwayat nonaktif.
- Biarkan database menghitung kelompok_hasil dan parameter_kunci. Indeks aktif memakai id_order_detail + kelompok_hasil + parameter_kunci. Pencahayaan, kedua Getaran dan Sinar UV memakai 0 per order dalam kelompoknya. Kelompok lain memakai id_parameter. Riwayat nonaktif menghasilkan NULL. Untuk Iklim, tahan konflik Panas dengan hasil Iklim lain dalam order yang sama walaupun parameter berbeda.

### Acuan audit dan urutan keputusan

Gunakan [daftar 23 konflik](audit-konflik-direct-udara.csv) sebagai kasus uji. Angka acuan berasal dari beberapa SELECT pada 29 Desember 2026. Data produksi dapat berubah. Bangun ulang semua pasangan dari sumber di setiap dry run. Jangan menanam ID contoh dalam script atau membaca kolom `header_usulan` sebagai perintah INSERT.

| Pemeriksaan awal | Hasil audit | Cara memakai angka |
|---|---:|---|
| Baris FDL 14 menu | 188.744 | Satu hasil bisa berasal dari beberapa shift |
| Header dalam cakupan | 66.707 | 66.698 aktif. Identifikasi awal menu lewat FDL menyisakan 267 header yang belum pasti |
| Header dengan relasi utama WS Udara | 54.437 | Hitungan header. Hanya 54.435 ID WS berbeda karena dua WS dipakai lintas sumber |
| Header dengan kandidat tambahan | 11.700 | Harus melewati pemeriksaan FDL, order dan nilai |
| Header tanpa pasangan melalui dua pencarian tersebut | 570 | Termasuk 561 Direct Lain. Cari JSON gabungan atau bukti lain |
| Kelompok dengan dua header aktif | 23 | 46 header dan 46 WS Udara. Delapan di antaranya juga memiliki WS Lingkungan |
| Kelompok dengan satu header aktif dan satu nonaktif | 2 | Periksa riwayat terpisah dari 23 konflik aktif |

54.437 + 11.700 + 570 = 66.707 adalah kontrol cakupan pencocokan awal. Angka ini tidak menentukan jumlah insert. Konflik order, status, riwayat dan nilai kosong bisa terjadi pada baris yang sama.

**Urutan wajib** — bentuk seluruh kandidat → periksa riwayat nomor → verifikasi FDL dan order → pilih sumber WS → bandingkan isi → periksa benturan antarkandidat dan target → tentukan status. Jika satu pemeriksaan wajib gagal, tahan kandidat meskipun ada LHPS atau contoh serupa dalam CSV.

#### Langkah A — Ambil bukti sebelum menyaring

1. Buat identitas sumber dari nama tabel header dan ID. Catat ID WS Udara dan WS Lingkungan di kolom berbeda. ID 1 di dua tabel dapat menunjuk pengujian yang sama sekali berbeda.
2. Untuk setiap sumber, ambil nomor sekarang, nilai mentah `no_sampel_lama` bila kolom tersedia, parameter, metode, tanggal, status, petugas dan relasi ke FDL. Simpan bentuk mentah hanya dalam berkas audit terbatas. Bedakan kolom tidak tersedia, NULL, teks kosong dan format gagal dibaca.
3. Baca nomor lama dalam format teks biasa atau objek JSON dengan key `no_sample_lama` atau `no_sampel_lama`. Ambil `update_at` bila ada. Simpan nomor asli dan versi trim + huruf kapital untuk pembandingan. Pertahankan nol awal dan tanda garis miring. JSON rusak atau dua key yang bertentangan masuk laporan.
4. Bandingkan riwayat FDL, detail, header dan kedua WS. Lakukan pencarian balik atas nomor sekarang dalam riwayat baris lain. Bedakan satu rantai perubahan nomor dari dua nomor asal berbeda yang bergabung. Bila terjadi penggabungan, tahan kedua hasil walaupun satu ID order aktif ditemukan. Jangan memindahkan hasil kembali ke nomor asal secara otomatis.
5. Jangan menyimpulkan tidak pernah terjadi perubahan nomor hanya dari NULL. Pada 22 kelompok selain K15 tidak ditemukan bukti rename pada sumber yang diperiksa. Cocokkan juga pengukuran, shift, waktu dan audit reject.

#### Langkah B — Tentukan anggota FDL dan menu

Gunakan tabel dengan awalan `data_lapangan_` berikut. Pasangkan tanggal atau periode pengukuran jika sampel berulang. Periksa pengukuran dan parameter yang benar-benar dipesan. Jangan menggabungkan dua kelompok independen hanya karena memiliki nomor sampel sama.

| Menu | Akhiran tabel FDL | Pemeriksaan sumber |
|---|---|---|
| Lingkungan Hidup / Kerja | `lingkungan_hidup`, `lingkungan_kerja` | Periksa juga `detail_lingkungan_hidup` atau `detail_lingkungan_kerja` per parameter. STP 30 saja belum membuktikan asal Direct |
| Direct Lain | `direct_lain` | Nomor + parameter + jenis pengukuran. Pisahkan Sesaat dari grup 8 Jam. Simpan L1–L3 sebagai anggota jika memang satu rangkaian |
| Partikulat Meter | `partikulat_meter` | Bedakan PM 2.5 dan PM 10, durasi, kategori dan kelompok shift |
| Kebisingan | `kebisingan` | Sesaat memakai pengukuran FDL terkait. Cocokkan min, max dan waktu. Untuk 8/24 jam periksa seluruh anggota sesuai aturan historis. Jangan memakai ID yang terakhir di-approve sebagai identitas |
| Kebisingan Personal / Sound Meter | `kebisingan_personal`, `kebisingan_by_sound_meter` | Cocokkan jenis sumber, durasi, pekerja atau pembacaan alat. Tabel Sound Meter tidak memiliki kolom nomor lama pada audit |
| Pencahayaan | `cahaya` | Cocokkan jenis, titik, pengukuran, waktu dan referensi dokumentasi. Dua salinan identik tidak otomatis berarti dua titik |
| Getaran / Personal | `getaran`, `getaran_personal` | Verifikasi sumber personal, sumbu, titik, satuan, durasi dan kronologi reject |
| Iklim Panas / Dingin | `iklim_panas`, `iklim_dingin` | Bedakan kelompok berdasarkan sumber, aktivitas dan periode. Cek semua parameter Iklim pada order yang sama |
| Sinar UV | `sinaruv` | Cocokkan pengukuran mata, siku, betis dan waktu paparan |
| Medan LM | `medan_lm` | Cocokkan parameter dan jenis medan, termasuk satuan dan frekuensi jika tersedia |

Untuk pengukuran bertahap, simpan urutan pengukuran sesuai shift. Bandingkan daftar ID tanpa memperhatikan urutan approval. Jangan memasukkan ID dari salinan duplikat sebagai pengukuran tambahan. Bila tidak bisa membuktikan anggota yang benar, beri alasan `FDL_CONFLICT` dan tahan.

#### Langkah C — Buktikan kepemilikan order dan parameter

1. Uji `ws_value_udara.id_po` terhadap `order_detail.id`. Nomor, kategori, periode dan parameter yang dipesan harus sesuai. Pada audit ada 27.685 relasi dengan id_po terisi tetapi tidak cocok ke sampel order dan 339 nomor sampel dengan beberapa order aktif di seluruh database.
2. Baca setiap elemen JSON `order_detail.parameter`. Pisahkan ID dan nama pada pemisah pertama. Cocokkan ID secara utuh, hindari pencarian substring. Bila ID header kosong, nama harus menunjuk tepat satu parameter pada order yang juga konsisten dengan master, kategori dan FDL.
3. Jika id_po kosong atau salah, kumpulkan seluruh order dengan nomor yang cocok. Saring kategori, parameter, periode, tanggal sampling, CFR dan riwayat nomor. Bedakan kandidat aktif dengan riwayat nonaktif. Jangan memilih order baru untuk hasil historis semata-mata karena order itu aktif.
4. Jika tinggal satu kandidat dengan bukti FDL dan identitas order yang konsisten, catat ID asal, ID usulan, bukti penerimaan dan alasan opsi lain ditolak. Jika ada bukti bertentangan atau tidak ada kandidat, tahan sebagai `ORDER_CONFLICT`. Jangan mengubah id_po sumber.
5. Periksa WS Final dan LHP yang aktif serta disetujui sesuai kategori, nomor sampel, parameter, periode dan revisi. Nilai laporan dapat mengikuti koreksi, MDL dan pembulatan. Bandingkan nilai efektif dengan aturan pembaca lama. Jangan menyalin angka cetak LHP ke hasil awal atau menganggap hasil sama sebagai bukti identitas tunggal.

#### Langkah D — Pilih pasangan WS dan tangani pengecualian

| Kasus | Pemeriksaan dan keputusan |
|---|---|
| Relasi biasa | Gunakan tabel pemetaan 14 menu. Cari seluruh WS per header dan seluruh header per WS. Cocokkan nomor dan FDL sebelum menerima. Pisahkan ID subkontrak dan jalur Analyst. Jika sumber bercampur tanpa bukti pemisah, tahan |
| Dua WS untuk satu hasil | Bandingkan key yang sepadan beserta koreksi. Jika konsisten, buat satu target dan isi kedua ID legacy. Jika berbeda, catat indeks, dua nilai dan sumbernya sebagai `VALUE_CONFLICT`. Jangan mengambil angka terbesar atau mengganti NULL dengan nol |
| Salah kolom header | Dari 11.705 relasi Kebisingan dengan nomor berbeda, 11.703 punya kandidat ID dan nomor cocok pada tabel lain. Tiga sudah memiliki relasi Direct Lain biasa. Uji angka `id_kebisingan_header` terhadap Pencahayaan, Direct Lain, Getaran, Iklim, Sinar UV dan Medan LM. Wajib cocok dengan nomor WS, FDL, kategori, parameter, bentuk hasil dan order. Simpan tipe header yang sebenarnya. Hanya satu kandidat konsisten boleh diajukan |
| Dua tipe header sama-sama cocok | WS 32644 dan 32648 cocok ke Kebisingan 26320/26322 serta Pencahayaan 9725/9729. Order hanya memuat 268 Kebisingan dan LHP Kebisingan menunjukkan 70.4 dan 70. Usulkan Kebisingan setelah pemeriksaan ulang. Jangan memakai ulang WS untuk Pencahayaan. Catat relasi yang ditolak |
| Nomor WS berbeda | WS 62646/62647 bernomor KPJD022504/008 dan /007. Header Pencahayaan 12043/12044, FDL dan LHP mengarah ke /119 dan /118 dengan hasil 348.93 dan 162.58. Order usulan 133645 dan 133644. Simpan bukti ketidaksesuaian, jangan membuat riwayat rename yang tidak tercatat |
| WS hampir sama tetapi milik pihak lain | Untuk WPAR012502/001, WS 78855 memiliki id_subkontrak. Jangan pasangkan ke header Partikulat 764 hanya karena nomor sama. WS 78856 terhubung ke header 765 untuk PM 10 |
| Lingkungan | Pada 1.951 header STP 30, semua id_po kosong. Ada 1.946 pasangan kedua WS dan 5 WS Udara saja. Header 59444–59448 tanpa ID parameter mengarah ke 1193 Pertukaran Udara berdasarkan order dan nama. WS 66242–66246 memakai hasil1 bernilai 1 kali/jam. Pertahankan indeks lama, jangan pindahkan ke hasil18 |
| Nilai awal kosong | Ada 203 hasil Lingkungan dengan LHPS terpilih dan hasil awal kosong. Delapan memiliki koreksi WS Udara. Pertahankan nilai awal kosong dan koreksi terpisah bila sumber terbukti. Untuk 195 lainnya telusuri detail FDL, WS Final, Draft dan LHP. Tahan sebagai `EMPTY_RESULT` jika sumber nilai belum terbukti |
| Direct Lain JSON gabungan | Dari 561 header tanpa pasangan langsung, 256 memiliki kandidat JSON satu sampel dan 305 masih perlu ditelusuri. Contoh WS 27974 untuk GNRC012502/002 memuat avgH2CO 0.071 dan avgVOC 0.455. Periksa header 562 dan 563, FDL, parameter order, satuan serta mapping pembaca lama. Key lain dapat berupa nilai bawaan. Jangan menghasilkan baris untuk semua key |
| Data audit tidak lengkap | Pada 1.457 header Kebisingan, created_at kosong meski approved_at ada. Target mewajibkan created_at dan created_by. Tahan dengan `MISSING_AUDIT` bila sumber waktu asli tidak dapat dibuktikan. Jangan mengganti dengan waktu approval, waktu migrasi atau mengubah schema dalam paket ini |

Untuk JSON gabungan, uji pemetaan O2 → avgO2, CO2 → avgCO2, CO → avgCO, VOC → avgVOC, HCHO → avgHCHO dan H2CO → avgH2CO terhadap pembaca lama. Bedakan HCHO dan H2CO. Hanya izinkan satu WS dipakai beberapa hasil jika setiap parameter punya header, FDL dan key yang terbukti. Simpan jalur key dan ID sumber pada laporan. Jika mapping belum dibuktikan, tahan dengan `LEGACY_JSON`.

#### Langkah E — Putuskan konflik hasil aktif

Pertahankan unique index `(id_order_detail, kelompok_hasil, parameter_kunci)`. Untuk pemeriksaan awal, kelompokkan berdasarkan sampel dan cakupan parameter. Ulangi pemeriksaan berdasarkan ID order yang telah dibuktikan. Sampel yang sama dapat mengarah ke order berbeda. Penyaringan satu menu tidak boleh menyembunyikan benturan dengan menu lain.

- Bandingkan seluruh indeks hasil dan koreksi, satuan, NAB, struktur JSON, input, anggota FDL, status, petugas, waktu, reject, LHPS dan jejak pelaporan. Laporkan perbedaan per field. Urutan key objek JSON boleh berbeda, urutan array pengukuran tetap penting. Bedakan key hilang, NULL, nol dan teks kosong.
- Dua header aktif untuk kunci sama harus ditahan bersama selama belum ada keputusan. Jangan menambahkan UUID, mengubah parameter kunci, menggabungkan hasil dengan rata-rata atau menjadikan salah satunya nonaktif untuk melewati indeks.
- Jika hanya satu record sah untuk pelaporan dan pasangannya terbukti duplikat, ajukan satu header utama. Catat header dan WS lain sebagai pasangan yang dikecualikan beserta bukti dan tautan ke hasil utama. Pertahankan data sumber. Jika kedua record harus dipertahankan aktif, tahan seluruh kelompok untuk keputusan pemilik proses.
- Simpan keputusan terpisah per kelompok, meliputi ID kasus, ID sumber yang dipilih dan dikecualikan, order dan parameter tujuan, alasan, bukti, pemeriksa dan waktu keputusan. Keputusan berlaku untuk versi sumber yang diperiksa. Jika data berubah, batalkan kelayakan dan jalankan dry run ulang.

**Daftar kasus uji berdasarkan audit**

Buka [CSV pasangan sumber](audit-konflik-direct-udara.csv). Kolom A dan B menunjukkan dua header dan WS masing-masing. Tanda `|` memisahkan beberapa ID atau hasil A dan B. Daftar ID FDL menunjukkan kandidat kelompok, tanpa menyatakan urutan pasangan. Header usulan kosong berarti belum ada pilihan. Kolom yang berisi usulan tetap memerlukan pemeriksaan ulang.

| Kasus | Bukti dan pilihan awal | Perlakuan pada dry run |
|---|---|---|
| K01–K04 · Lingkungan Kerja | Empat detail FDL masing-masing punya dua hasil sama. Catatan reject pada pasangan yang tidak dipilih berisi “doubel”. LHP mendukung 56.0, 71.0, 23.3 dan 29.6. Header usulan berturut-turut 78428, 81929, 78429, 81930 | Verifikasi kedua ID WS, satu detail per parameter, status dan LHP. Setelah disetujui, salin satu hasil per kelompok. Catat 78424, 81931, 78425, 81932 sebagai duplikat yang tetap di sumber |
| K05–K09 · Direct Lain | Dua kasus Sesaat memiliki masing-masing satu FDL. Tiga kasus 8 Jam masing-masing punya satu rangkaian L1–L3. Kedua hasil approved, LHPS 0, selisih pembuatan 0–3 detik | Tahan kelimanya. Cocokkan seluruh input, anggota shift, hasil, koreksi dan referensi downstream. Tanpa pembeda yang sah jangan memilih sendiri. Minta keputusan record utama jika terbukti satu kegiatan |
| K10–K14 · Kebisingan | Tiga Sesaat masing-masing satu FDL dan dua 8 Jam masing-masing satu rangkaian L1–L8. Hasil identik, satu approved dan LHPS 1. Kandidat 10894, 10806, 11080, 10669, 10455 | Verifikasi pilihan berdasarkan status dan FDL. Pulihkan relasi order karena id_po lama tidak cocok. Belum ada konfirmasi LHP pada audit. Tahan jika relasi belum terbukti |
| K15 · Kebisingan Sesaat | AAPA022419/009 berasal dari dua sampel berbeda. FDL 31044 → header 12450 → WS 18164, hasil 48.8, asal AAPA022416/009. FDL 31093 → header 12461 → WS 18175, hasil 63, asal AAPA022413/009. Riwayat tiga lapisan cocok, kedua hasil approved dan LHPS 0 | `CONFLICT_RENAME_SAMPLE`. Tahan keduanya. Order 57141, 57022 dan 60480 masih aktif saat audit. Minta konfirmasi kepemilikan hasil kepada pemilik proses. Jangan mengembalikan ke order awal tanpa keputusan |
| K16–K20 · Pencahayaan | Dua FDL per sampel dengan input, dokumentasi dan waktu sama, petugas approval FDL berbeda. Satu header approved dan LHPS 1. Kandidat 4570, 5464, 4615, 4463, 3516 | Periksa relasi alternatif id_kebisingan_header, order dan audit petugas. Catat kedua ID FDL. Jika sumber yang membentuk hasil utama tidak bisa dibedakan, tahan. Jangan menghitung salinan FDL sebagai titik baru |
| K21 · Pencahayaan | DEAK022601/026, FDL 33388, dua header 15586 dan 15587 sama-sama approved dan LHPS 1. Hasil serta LHP 180.92. Waktu FDL mendukung 15587 | Tahan. Selisih satu detik hanya bukti pendukung. Periksa sumber WS Final dan keputusan record utama. Jangan membuat dua target atau memilih berdasarkan waktu saja |
| K22–K23 · Getaran Personal | TETS012518/071 dan /072. Header 889 dan 890 bernilai nol pada 25 Juli 2025. FDL 547 dan 546 mencatat reject 29 Juli lalu approval yang waktunya sama dengan header 892 dan 893. Nilai berikutnya 0.20550 dan 0.06888 | `REAPPROVAL_CANDIDATE`. Tahan. WS 46242/46243 memakai id_po 151002/151003 milik Pencahayaan. Periksa order 151012/151013, riwayat reject, kepemilikan hasil dan ketiadaan LHP. Jangan menghapus atau menimpa nilai nol |

Kontrol awal CSV adalah 14 kelompok `VERIFIKASI_UTAMA` dan 9 `TAHAN`. Keduanya belum boleh ditulis sampai lolos validasi dan rekonsiliasi. Setiap konflik baru di luar CSV harus ikut dilaporkan. Jika suatu kasus tidak ditemukan lagi, tampilkan perubahan sumbernya.

**Riwayat nonaktif** — uji juga Iklim Dingin ENLG012501/197 (header 1781 nonaktif −2.2 dan 1818 aktif 8.9) serta Kebisingan 24 Jam GOTR022602/004 (29165 aktif 64.4 dan 29166 nonaktif dengan hasil NULL). Keduanya memiliki LHPS 1 pada kedua header. Jangan menyimpulkan hasil aktif dari LHPS saja. Validasi tiap record terpisah termasuk kelengkapan hasil dan audit.

#### Langkah F — Cek hasil yang sudah ada dan lindungi pengulangan

1. Cari berdasarkan tipe dan ID header serta masing-masing referensi WS yang tersedia. Periksa juga kunci aktif dan ID anggota FDL. Bandingkan semua kecocokan, termasuk riwayat nonaktif. Jangan membatasi pencarian ke satu baris pertama.
2. Jika satu target sudah mewakili sumber yang sama dan seluruh isi yang dipetakan setara, beri `ALREADY_EXISTS`. Jika identitas sama tetapi isi berbeda, beberapa target cocok atau kunci ditempati sumber lain, tahan dengan `TARGET_CONFLICT`. Jangan memulihkan nilai lama di atas koreksi yang lebih baru.
3. Periksa kembali lima hasil Direct yang teramati saat audit dan record baru setelah itu. Cocokkan 28 FDL di tabel Analyst secara terpisah. Audit sebelumnya menemukan 20 dengan satu kandidat menurut sampel dan parameter dan 8 tanpa kandidat. Tidak ada izin menyalin dari tabel Analyst. Tahan potensi irisan yang belum dapat dijelaskan.
4. Jika sumber belum ada, hanya kandidat tanpa konflik atau keputusan pemulihan yang sudah disetujui boleh masuk daftar tulis. Kunci transaksi per order dan cek ulang target, termasuk baris yang muncul setelah batas dry run. Untuk riwayat nonaktif, unique index dengan NULL tidak mencegah duplikasi. Periksa identitas legacy dalam transaksi meski kunci aktif kosong.

#### Langkah G — Antarmuka command dan laporan

Contoh kontrak CLI yang harus dibuat programmer. Nama berikut merupakan usulan. Jalankan dari root backend Lumen V3. Tanpa opsi tulis, command hanya menjalankan SELECT dan membuat laporan lokal. Tolak kombinasi dry run dengan execute, menu tidak dikenal dan resume tanpa checkpoint yang sesuai.

```bash
php artisan migrate:hasil-direct-udara --dry-run
php artisan migrate:hasil-direct-udara --menu=KEBISINGAN --dry-run --run-id=QA-001
php artisan migrate:hasil-direct-udara --menu=KEBISINGAN --execute --run-id=QA-001
php artisan migrate:hasil-direct-udara --menu=KEBISINGAN --execute --run-id=QA-001 --resume
```

Jika run ID tidak diberikan pada dry run, buat dan tampilkan ID baru. Contoh execute hanya untuk QA setelah laporan dry run diperiksa. Ikat run ID ke lingkungan, menu, batas ID tiap tabel, versi aturan, daftar kandidat dan keputusan konflik. Tolak mode tulis bila daftar tersebut tidak tersedia atau berbeda. Gunakan baris resume hanya bila proses terputus. Jika commit berhasil sebelum checkpoint tercatat, periksa kembali pasangan target sebelum mengulang batch. Tidak boleh ada perubahan tabel lama, pemanggilan event approval, job, notifikasi atau penerbitan ulang laporan.

| Berkas yang diserahkan | Isi minimal |
|---|---|
| `ringkasan.csv` | Run ID, waktu, batas ID, 14 kode menu, jumlah FDL, header, WS per tabel, hasil unik dan jumlah per status. Pisahkan hitungan relasi dari jumlah baris fisik |
| `pasangan.csv` | ID kasus, menu, daftar ID FDL dan detail, shift, tipe/ID header, kedua ID WS, nomor lama/sekarang, id_po, kandidat order, order dan parameter terpilih, kunci aktif, metode pencocokan, status, ID target |
| `konflik.csv` | Seluruh kandidat dan alasan termasuk opsi yang ditolak. Tampilkan kolom berbeda, nilai relevan awal/koreksi, status, LHPS, waktu, bukti laporan, tindakan berikutnya dan siapa yang perlu memutuskan |
| `keputusan.csv` | Keputusan penanganan per kelompok sesuai langkah E, termasuk sumber yang dikecualikan. Jangan menganggap usulan otomatis sebagai persetujuan |
| `batch.csv` | Batch, ID sumber, ID target hasil insert, status commit, checkpoint, jumlah gagal dan kesalahan yang sudah disaring. Tandai berhasil sesudah commit |

Simpan laporan yang memuat informasi produksi di lokasi internal terbatas. Hindari mengekspor foto, token dan data pribadi yang tidak diperlukan. Gunakan data tersamarkan untuk tes otomatis.

**Status akhir per unit hasil** — gunakan satu status utama dan daftar alasan tambahan. Status dry run adalah `READY_DIRECT`, `READY_RECOVERED`, `ALREADY_EXISTS`, `CONFLICT`, `INCOMPLETE` atau `EXCLUDED`. Hanya dua status READY yang bisa masuk batch. Kandidat pemulihan tanpa keputusan tetap CONFLICT. Sumber tanpa WS diberi INCOMPLETE dengan alasan MISSING_WS. Baris duplikat yang sudah diputuskan diberi EXCLUDED dengan ID sumber utama. Sesudah eksekusi, bedakan MIGRATED, FAILED dan PENDING. Jika rollback, tidak ada baris batch tersebut berstatus MIGRATED.

**Rekonsiliasi** — pada tingkat sumber, pertanggungjawabkan setiap ID fisik lewat daftar relasi atau alasan pengecualian. Pada tingkat hasil, hitung satu kali per unit yang dinilai. Dua WS untuk satu hasil dihitung satu unit, satu JSON yang sah untuk beberapa parameter dihitung per header dan parameter. Jangan menjumlahkan kandidat alternatif yang belum dipilih sebagai hasil tambahan. Setelah eksekusi, cocokkan setiap ID target dengan sumber, bandingkan kembali nilai per indeks dan laporkan perubahan yang terjadi selama proses. Jangan menyatakan migrasi tuntas jika masih ada kelompok yang belum diputuskan.

#### Bukti yang harus diserahkan untuk menyelesaikan paket

- [ ] Command, dokumentasi parameter, aturan pemetaan per menu, pengujian otomatis dan petunjuk resume tersedia dalam satu penyerahan.
- [ ] Dry run pertama menghasilkan laporan lengkap tanpa INSERT, UPDATE, DELETE atau DDL. Lampirkan pemeriksaan query di QA dan perbandingan kondisi awal/akhir.
- [ ] Uji seluruh K01–K23 serta dua kelompok nonaktif. Lampirkan alasan jika hasil aktual berbeda dari acuan. Uji satu konflik baru di luar daftar untuk membuktikan aturan tidak bergantung pada ID contoh.
- [ ] Uji batas 1.000/1.001 hasil, benturan antarbatch, perubahan sumber setelah dry run, target yang masuk dari dual write, kegagalan sebelum commit dan berhenti setelah commit sebelum checkpoint.
- [ ] Uji ulang data yang sama di QA termasuk riwayat nonaktif. Hasil yang sama menambah nol record. Data konflik tetap utuh dan tercatat.
- [ ] Serahkan ringkasan selisih kepada koordinator dan TC untuk keputusan kasus tertahan. Eksekusi produksi dan pengalihan pembacaan tidak termasuk bukti penyelesaian paket ini.

### Checklist tes

- [ ] Uji WS Udara saja, WS Lingkungan saja, kedua WS cocok, kedua WS berbeda dan header tanpa WS.
- [ ] Uji nama sampel berbeda, beberapa order aktif, parameter kosong, id_po kosong, menu ambigu, header ganda dan data Analyst dengan sampel yang sama.
- [ ] Uji benturan antarmenu dan antarbatch, snapshot dual write, riwayat nonaktif dengan LHPS, koreksi nol serta input bertahap.
- [ ] Verifikasi seluruh 14 kode menu masuk laporan meskipun jumlah kandidat nol. Cantumkan tipe dan ID header, kedua ID WS, order, parameter, ID target, status, alasan dan field berbeda.
- [ ] Buktikan dry run tidak mengubah database, kegagalan batch tidak meninggalkan hasil parsial, resume berhasil dan eksekusi kedua menambah nol baris.
- [ ] Cocokkan jumlah hasil unik dengan jumlah siap atau tersalin, sudah sesuai, konflik, tidak lengkap dan gagal. Laporkan sumber di luar cakupan secara terpisah.

### Referensi

- [Desain dan catatan audit 14 menu](desain-dua-sumber-udara.md)
- [Skema dan indeks](../database/migrations/2026_12_29_090000_create_hasil_direct_udara_table.php)
- [Aturan writer approval](../app/Services/HasilDirectUdaraWriter.php)
