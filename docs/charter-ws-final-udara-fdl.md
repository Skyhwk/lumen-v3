# WS Final Udara — Pembacaan dan persetujuan hasil FDL

## Charter project

**Judul** — Gunakan hasil FDL dari `hasil_analisa_udara` saat evaluasi dan persetujuan WS Final Udara

**Tipe** — Feature

**Prioritas** — Normal

### Ringkasan bisnis

Petugas Technical Control perlu melihat nilai yang disetujui petugas lapangan, mengevaluasi hasil per titik atau kelompok, memilih hasil untuk pelaporan dan menyetujui sampel. Hasil pilihannya harus tetap sama saat dibuka kembali, diteruskan ke TQC dan digunakan oleh Draft LHP. Data historis dan hasil dari sumber lain tetap tersedia selama pengalihan.

### Batas pekerjaan

Pemeriksaan statis pada branch qa-backend-invoice, commit 375134495. Lima controller yang terlihat memakai HasilAnalisaUdaraService adalah FdlCahayaController, FdlGetaranController, FdlGetaranPersonalController, FdlIklimPanasController dan FdlIklimDinginController. Ini dasar pembagian gelombang pertama. Konfirmasi implementasi menu FDL lain pada branch integrasi sebelum memperluas pengalihan. Belum ada uji runtime dalam penyusunan dokumen ini.

Cakupan meliputi detail, evaluasi, pilih dan batal pilih LHPS, reject, finalisasi serta progres WS Final. TQC dan Draft diuji sebagai penerima. Penggantian seluruh pembaca TQC, penghentian header atau WS lama, input analis, perubahan formula dan migrasi historis massal berada di luar pekerjaan ini.

### Acceptance criteria

- [ ] AC01 Hasil FDL yang sah tampil satu kali per kejadian dengan nilai dan satuan yang benar, termasuk nol, struktur per sumbu dan data per shift. Uji WS04–WS06, WS13, WS17–WS18, WS22–WS23 dan WS27–WS29.
- [ ] AC02 Sampel lama, hasil dua sumber, hasil baru saja dan subkontrak dibedakan tanpa salah pasangan atau menghidupkan hasil yang ditolak. Uji WS05–WS09 dan masing-masing detail.
- [ ] AC03 Edit evaluasi terkait hanya memengaruhi target yang dipilih. Nilai asli tetap dapat ditelusuri. Uji WS08, WS14, WS19, WS24, WS30 dan WS31.
- [ ] AC04 Pilih, batal dan reject konsisten setelah refresh. Approval FDL ulang tidak menduplikasi hasil. Uji WS10–WS11, WS15, WS20, WS25 dan WS32.
- [ ] AC05 Progres daftar, jumlah per tab dan finalisasi sesuai kelengkapan sampel. Pilihan parameter tidak langsung menjadi approval TC. Uji WS03 dan WS12.
- [ ] AC06 Nilai pilihan sampai ke TQC dan Draft tanpa selisih baru. Uji WS16, WS21, WS26 dan WS33.
- [ ] AC07 Kegagalan tidak mengubah sebagian data. Pengalihan dapat dibatalkan per menu. Uji WS01, WS04, WS09–WS12 dan WS34.

## Keputusan desain yang diusulkan

1. Mulai WS01, WS02 dan WS03 bersamaan. Lanjutkan pemetaan per menu memakai contoh respons tanpa menunggu semua sumber FDL. Untuk implementasi pertama, pilih Pencahayaan karena bentuk nilainya sederhana.
2. Order dan header lama tetap menyediakan konteks, relasi lapangan dan identitas aksi yang masih diperlukan. Baca nilai dari hasil FDL baru melalui satu pembaca bersama dengan pemetaan khusus menu. Jangan menghitung ulang formula lapangan dan jangan memaksakan format hasilN atau MDL Input Analyst ke seluruh FDL.
3. Kontrak lama dipertahankan per menu. Periksa backend di app/Http/Controllers/api, app/Services/WsFinalApprovalService.php, app/Services/HasilAnalisaUdaraService.php dan frontend di src/pages/technical-control/ws-final-udara. Gunakan identitas server yang terverifikasi untuk semua aksi.
4. Selama TqcUdaraController masih membaca header dan ws_udara, bandingkan nilai dan pertahankan pasangan lama yang dibutuhkan. Bila sumber baru berbeda dari lama, tampilkan selisih untuk pemeriksaan dan tahan finalisasi yang berisiko meneruskan nilai berbeda. Jangan memperbarui nilai mentah lama otomatis.
5. Nilai evaluasi tambahan belum memiliki kolom khusus dalam skema 43 kolom. Untuk baris tanpa pasangan aman, izinkan pratinjau saat QA dan jangan aktifkan rilis penuh sampai penyimpanan evaluasi dan pembacaan TQC terbukti bekerja.

### Aturan pemilihan sumber

| Kondisi | Perilaku |
|---|---|
| Hanya histori lama | Pakai pembaca lama bila benar-benar belum dialihkan. |
| Dua sumber, satu kejadian terverifikasi | Tampilkan satu baris. Pakai nilai baru saat mode baru aktif dan simpan ID masing-masing sumber terpisah. |
| Dua kejadian sah | Pertahankan kedua identitas, walaupun nomor sampel dan parameter sama. |
| Hanya hasil baru | Detail harus dapat ditemukan dari order dan hasil baru meski query lama bergantung pada WS. Gunakan identitas baru secara eksplisit. Jangan membuat ID lama palsu. |
| Hasil baru ditolak atau dinonaktifkan | Jangan menampilkan ulang hasil lama sebagai aktif. Ikuti status dan aturan tampilan menu. |
| Referensi ambigu atau hasil baru wajib hilang | Catat kasus dan tahan aksi pada target tersebut. Jangan memilih baris pertama. |

### Status dan tanggung jawab

| Tahap | Data yang diperiksa |
|---|---|
| Approve FDL | is_approved dan approved_atasan_by/at dari petugas lapangan tetap utuh. |
| Pilih hasil pelaporan | lhps mengikuti pilihan yang sah pada approveWSApi. |
| Persetujuan akhir | approved_tc_by dan approved_tc_at mengikuti aksi final yang berhasil. Cocokkan dengan detail dan status sampel di WsFinalApprovalService. |
| Reject | Bedakan penolakan parameter dan sampel. Ikuti aksi aktual untuk alasan, pelaku, waktu, status aktif dan retest. Jangan menghapus riwayat. |

## Instruksi kerja

WS01–WS12 merupakan pekerjaan bersama. WS13–WS33 dapat dibagi per menu. WS34 menutup pengujian lintas menu. Dependensi menunjukkan syarat menyelesaikan task. Pemetaan dan pengumpulan data uji dapat dimulai lebih awal.

## Dasar

### WS01 — Selaraskan service FDL dengan skema aktif

**Dependensi** — Langsung

**Kerjakan**

1. Periksa SHOW CREATE TABLE di QA dan migration 28 Desember.
2. Hapus dependensi percobaan_ke dan tipe_percobaan pada siapkanData, pastikanBelumAda, pesan konflik, model dan payload pemanggil.
3. Sesuaikan pengenalan duplicate key dengan hasil_udara_sumber_unique dan kode MySQL 1062.

**Selesai jika**

- [ ] Satu approval sah tersimpan pada skema 43 kolom.
- [ ] Duplikat ditolak tanpa baris parsial dan error integritas lain tidak dilabeli duplikat.

### WS02 — Inventarisasi format hasil dan tindakan per menu

**Dependensi** — Langsung

**Kerjakan**

1. Ambil contoh anonim dari kelima controller dan simpan respons detail lama, request aksi yang benar-benar dipakai serta status sebelum dan sesudah.
2. Catat variasi JSON dan tipe nilai tiap field.

**Selesai jika**

- [ ] Ada contoh lama saja, dua sumber, data baru saja dan contoh ditolak per jenis pengujian di QA.

### WS03 — Rekam patokan progres sampai TQC

**Dependensi** — Langsung

**Kerjakan**

1. Telusuri index, tabCounts, appendProgressAndFilter, syncParameter, rejectParameter dan finalizeSamples serta pemanggil aktif tiap menu.
2. Rekam ID pilihan, nilai detail approval, progres dan hasil TQC.

**Selesai jika**

- [ ] Ada satu kasus lengkap dan satu kasus belum lengkap pada setiap menu, termasuk hitungan tab awal.

### WS04 — Ikat hasil FDL dengan header dan WS lama saat approve

**Dependensi** — WS01, WS02

**Kerjakan**

1. Teruskan legacy_header_type, legacy_header_id dan legacy_ws_value_udara_id aktual lewat lima controller serta siapkanData.
2. Ambil model dari updateOrCreate bila dipakai.
3. Validasi kecocokan order, parameter, jenis dan referensi dalam transaksi FDL.

**Selesai jika**

- [ ] Kedua sisi dapat ditelusuri.
- [ ] Saat satu WS dipakai ulang, ID WS saja tidak dijadikan kunci.
- [ ] Kegagalan pasangan membatalkan transaksi.

### WS05 — Tentukan pasangan untuk data sebelum perubahan

**Dependensi** — WS02

**Kerjakan**

1. Cocokkan ID sumber di referensi_analisa dengan FDL, order dan parameter.
2. Periksa is_personal, jenis_pengujian, kelompok shift dan titik.
3. Buat laporan read-only untuk pasangan kosong, tunggal dan ambigu.

**Selesai jika**

- [ ] Dua titik pada satu sampel tetap berbeda.
- [ ] Tidak ada pasangan hasil tebakan dari first() berdasarkan no_sampel.

### WS06 — Buat pembaca bersama untuk detail WS Final FDL

**Dependensi** — WS02, WS05

**Kerjakan**

1. Ambil hasil per kelompok id_order_detail dengan sumber_analisa FDL dan parameter yang dibutuhkan.
2. Pisahkan data aktif, disetujui, ditolak dan diminta retest sesuai tampilan.
3. Gabungkan hanya pasangan terverifikasi.
4. Muat secara batch.

**Selesai jika**

- [ ] Satu sumber tampil sekali, dua kejadian sah tampil dua kali.
- [ ] Penolakan di sumber baru tidak memunculkan ulang hasil lama.
- [ ] Jumlah query tidak bertambah per baris.

### WS07 — Tetapkan identitas aksi dan kontrak respons

**Dependensi** — WS02

**Kerjakan**

1. Pertahankan ID header serta ws_udara.id lama.
2. Usulkan id_hasil_analisa_udara sebagai field tambahan terpisah.
3. Tinjau payload frontend untuk setiap aksi.
4. Bila ID lama tidak cukup, kirim ID hasil eksplisit dan validasi ulang di server.

**Selesai jika**

- [ ] ID header, WS dan hasil baru yang kebetulan sama tidak tertukar.
- [ ] Target di luar order atau hak akses ditolak.

### WS08 — Tetapkan tempat penyimpanan evaluasi TC

**Dependensi** — WS02, WS07

**Kerjakan**

1. Inventarisasi NAB, tindakan, ekuivalen dan interpretasi di WS lama.
2. Selama transisi pertahankan penyimpanan lama dengan ID WS tervalidasi.
3. Untuk hasil tanpa WS atau WS yang dipakai bersama, tentukan penyimpanan evaluasi per hasil sebelum mengaktifkan aksi tersebut.

**Selesai jika**

- [ ] Tidak ada pemakaian input_analis atau note untuk menampung evaluasi.
- [ ] Tanpa target tunggal, aksi diblokir dengan pesan dan tidak diarahkan ke WS lain.

### WS09 — Sediakan pembandingan dan pengalihan per menu

**Dependensi** — WS04, WS06, WS07

**Kerjakan**

1. Tambahkan pengaturan per menu dengan mode lama, banding dan baca baru.
2. Bandingkan sumber tanpa mengubah respons mode banding.
3. Catat selisih ID, nilai, satuan dan status tanpa data pelanggan.

**Selesai jika**

- [ ] Menu nonaktif tetap seperti semula.
- [ ] Mode baru bisa dinonaktifkan tanpa menghapus data.

### WS10 — Sinkronkan pilih dan batal pilih LHPS

**Dependensi** — WS03, WS04, WS07

**Kerjakan**

1. Pada approveWSApi, validasi target dan kunci pasangan.
2. Ikuti aturan jumlah pilihan lama lalu ubah lhps pada kedua sisi secara atomik.
3. Pertahankan respons pilih dan batal masing-masing menu.

**Selesai jika**

- [ ] Buka ulang detail setelah pilih dan batal.
- [ ] Hanya target berubah, approved_tc_by dan approved_tc_at belum terisi dari aksi memilih.

### WS11 — Tangani reject dan approval FDL ulang

**Dependensi** — WS03, WS04, WS07

**Kerjakan**

1. Bedakan rejectAnalys dari handleReject sampel sesuai perilaku aktual.
2. Petakan status dan alasan, lepaskan pilihan yang tidak sah serta sinkronkan progres.
3. Uji approval ulang karena indeks unik tetap mencakup baris nonaktif.
4. Bedakan retry dari pengukuran baru lewat identitas kejadian yang sah.

**Selesai jika**

- [ ] Hasil ditolak tidak masuk TQC.
- [ ] Approval ulang sah tidak gagal karena kunci lama atau menimpa histori.
- [ ] Retry identik tidak membuat hasil kedua.

### WS12 — Hubungkan nilai pilihan ke WsFinalApprovalService

**Dependensi** — WS03, WS06, WS10, WS11

**Kerjakan**

1. Pastikan pengambilan hasil untuk detail persetujuan memakai pasangan yang terpilih dan pemetaan menu, termasuk saat refresh.
2. Pertahankan sumber lain dan jumlah parameter wajib.
3. Catat approved_tc_by dan approved_tc_at hanya saat finalisasi berhasil sesuai aksi lama.

**Selesai jika**

- [ ] Progres tidak berlipat.
- [ ] Sampel belum lengkap tetap tertahan.
- [ ] Kegagalan detail membatalkan status akhir.
- [ ] Nilai terpilih sama dengan data yang diteruskan.

## Pencahayaan

### WS13 — Tampilkan nilai dan satuan Pencahayaan

**Dependensi** — WS02, WS06, WS07

**Kerjakan**

1. Di WsFinalUdaraPencahayaanController.detail pasangkan PencahayaanHeader dengan referensi data_lapangan_cahaya.
2. Petakan hasil_analisa.hasil ke ws_udara.hasil1 dan satuan ke ws_udara.satuan.
3. Pertahankan data lapangan dan orderDetail.

**Selesai jika**

- [ ] Nilai 0, desimal dan satuan tampil sesuai hasil sumber.
- [ ] Pada React periksa ekspresi hasil1 atau tanda minus agar angka 0 tidak hilang.

### WS14 — Simpan NAB dan tindakan Pencahayaan

**Dependensi** — WS08, WS13

**Kerjakan**

1. Telusuri updateNab dan updateTindakan dari baris pilihan.
2. Gunakan ID WS terverifikasi untuk evaluasi dan kembalikan nilai saat detail dimuat ulang.

**Selesai jika**

- [ ] Edit satu titik tidak mengubah titik lain atau hasil pengukuran asli.
- [ ] Tanpa pasangan aman, tidak ada penulisan.

### WS15 — Hubungkan pilihan dan reject Pencahayaan

**Dependensi** — WS10, WS11, WS13

**Kerjakan**

1. Integrasikan approveWSApi, rejectAnalys dan handleReject yang digunakan.
2. Cocokkan ID header pilihan ke ID hasil FDL.
3. Periksa pengaruh pada detail serta hitungan tab.

**Selesai jika**

- [ ] Pilih, batal, pilih lagi dan tolak menghasilkan status konsisten setelah refresh.

### WS16 — Uji finalisasi Pencahayaan sebagai pilot

**Dependensi** — WS09, WS12, WS14, WS15

**Kerjakan**

1. Jalankan validasi, handleApproveAll dan pengecekan detail persetujuan pada QA.
2. Pilih dua sampel terpisah lalu bandingkan dengan TqcUdaraController dan draft uji yang memakai hasil tersebut.

**Selesai jika**

- [ ] Nilai pilihan, satuan, NAB, tindakan dan status sama di seluruh tahap terkait.
- [ ] Semua skenario uji wajib lulus sebelum perluasan.

## Getaran

### WS17 — Pisahkan sumber Getaran area dari Personal

**Dependensi** — WS02, WS06, WS07

**Kerjakan**

1. Pada WsFinalUdaraGetaranController.detail telusuri query utama WsValueUdara dan relasi getaran serta subkontrak.
2. Sertakan hasil FDL area berdasarkan identitas, is_personal dan jenis.
3. Pertahankan asal durasi paparan.

**Selesai jika**

- [ ] Sampel dengan Getaran dan Personal tidak saling menimpa.
- [ ] Hasil subkontrak tetap terbaca tanpa digandakan.

### WS18 — Petakan struktur hasil dan frekuensi Getaran

**Dependensi** — WS17

**Kerjakan**

1. Baca objek hasil_analisa langsung sesuai keluaran FdlGetaranController.
2. Pertahankan struktur percepatan, kecepatan per bagian tubuh dan kasus Hz yang memakai Kecepatan.
3. Periksa hasil_uji, f_koreksi_1 dan format JSON yang dibaca UI.

**Selesai jika**

- [ ] Data per bagian tubuh tidak diringkas menjadi satu angka.
- [ ] Hasil Hz dan non-Hz cocok dengan pembanding, termasuk nol dan koreksi.

### WS19 — Simpan evaluasi Getaran per target

**Dependensi** — WS08, WS18

**Kerjakan**

1. Hubungkan updateTindakan dan updateNab dengan pasangan yang telah divalidasi.
2. Muat kembali detail dengan durasi dan struktur nilai tanpa mengubah keluaran FDL.

**Selesai jika**

- [ ] Perubahan NAB tidak mengganti sumbu, titik atau data Personal.

### WS20 — Hubungkan pilihan dan reject Getaran

**Dependensi** — WS10, WS11, WS18

**Kerjakan**

1. Gunakan ID header Getaran yang dibuktikan dari baris pilihan pada approveWSApi dan penolakan.
2. Uji dua titik dengan parameter sama dan satu baris subkontrak.

**Selesai jika**

- [ ] Hanya baris terpilih yang berubah dan status tetap benar setelah refresh.

### WS21 — Uji finalisasi Getaran

**Dependensi** — WS09, WS12, WS19, WS20

**Kerjakan**

1. Jalankan validasi dan handleApproveAll.
2. Bandingkan nilai yang masuk ke detail persetujuan dengan pilihan WS Final, TQC dan draft uji.

**Selesai jika**

- [ ] Tidak ada nilai kosong akibat pembacaan objek sebagai angka.
- [ ] Durasi dan hasil yang diteruskan benar.

## Getaran Personal

### WS22 — Ambil hasil Personal yang tepat

**Dependensi** — WS02, WS06, WS07

**Kerjakan**

1. Pada WsFinalUdaraGetaranPersonalController.detail ganti ketergantungan pada pencarian WS pertama menurut no_sampel untuk jalur baru.
2. Cocokkan GetaranHeader, jenis personal, referensi dan order.

**Selesai jika**

- [ ] Baris area dengan nomor sampel sama tidak dapat terpilih sebagai hasil Personal.

### WS23 — Petakan sumbu dan durasi Personal

**Dependensi** — WS22

**Kerjakan**

1. Baca hasil_analisa.hasil dari FdlGetaranPersonalController.
2. Pertahankan komponen X, Y, Z bila ada dan encode sesuai kontrak frontend tepat satu kali.
3. Periksa penggunaan hasil1 sampai hasil3 pada tampilan.

**Selesai jika**

- [ ] UI tidak gagal JSON.parse.
- [ ] Sumbu nol tetap terlihat, komponen kosong tidak diganti nilai dari titik lain.

### WS24 — Simpan evaluasi dan koreksi Personal

**Dependensi** — WS08, WS23

**Kerjakan**

1. Hubungkan NAB dan tindakan pada WS pasangan.
2. Periksa pemakaian KalkulasiKoreksi serta saveData di UI.
3. Jika dipakai, simpan masukan dan nilai koreksi per komponen terpisah dari hasil asli.

**Selesai jika**

- [ ] Edit dan koreksi satu komponen tidak mengubah nilai FDL, titik atau komponen lain.

### WS25 — Hubungkan pilihan dan reject Personal

**Dependensi** — WS10, WS11, WS23

**Kerjakan**

1. Uji approveWSApi, rejectAnalys dan handleReject pada hasil Personal dengan header bernomor sama pada data lain.
2. Sinkronkan target yang sah.

**Selesai jika**

- [ ] Batal pilih dan reject tidak mengubah hasil Getaran area.

### WS26 — Uji finalisasi Getaran Personal

**Dependensi** — WS09, WS12, WS24, WS25

**Kerjakan**

1. Jalankan handleApproveAll serta validasi yang berlaku.
2. Bandingkan hasil per komponen dan durasi dengan detail persetujuan, TQC dan draft QA.

**Selesai jika**

- [ ] Hanya pengukuran Personal yang dipilih masuk ke tahap berikutnya.

## Iklim Kerja

### WS27 — Petakan hasil Iklim Panas

**Dependensi** — WS02, WS06, WS07

**Kerjakan**

1. Di WsFinalUdaraIklimKerjaController.detail cocokkan IklimHeader dan referensi kelompok panas.
2. Petakan hasil ke hasil1 dan hasil_2 ke hasil2 sesuai serialisasi lama.
3. Pertahankan urutan shift dan nilai per kelompok.

**Selesai jika**

- [ ] Dua keluaran tidak tertukar.
- [ ] Shift wajib yang belum lengkap tidak memunculkan hasil final.

### WS28 — Petakan hasil Iklim Dingin

**Dependensi** — WS02, WS06, WS07

**Kerjakan**

1. Cocokkan jenis dan referensi kelompok dingin.
2. Gunakan hasil_analisa.hasil untuk hasil1.
3. Pertahankan raw_data sebagai rincian pendukung dan periksa unit dari sumber lama.

**Selesai jika**

- [ ] Data mentah tidak menjadi hasil kedua.
- [ ] Shift tidak lengkap tidak diteruskan.

### WS29 — Satukan detail Panas dan Dingin tanpa duplikasi

**Dependensi** — WS27, WS28

**Kerjakan**

1. Pertahankan relasi iklim_panas, iklim_dingin dan orderDetail.
2. Uji urutan pengukuran yang berubah, referensi shift pertama dan approval berulang pada kelompok yang sama.

**Selesai jika**

- [ ] Satu kelompok selesai muncul satu kali.
- [ ] Hasil Panas dan Dingin tetap dibedakan oleh identitas masing-masing.

### WS30 — Simpan NAB dan tindakan Iklim

**Dependensi** — WS08, WS29

**Kerjakan**

1. Hubungkan updateNab dan updateTindakan dengan target WS pasangan yang tepat.
2. Uji edit dan buka ulang kedua jenis iklim.

**Selesai jika**

- [ ] Perubahan tidak berpindah antarkelompok atau mengubah input pengukuran.

### WS31 — Simpan ekuivalen dan interpretasi Iklim

**Dependensi** — WS08, WS29

**Kerjakan**

1. Telusuri handleEkuivalen dan updateInterpretasi.
2. Pertahankan struktur data evaluasi lama dan aturan pembaruan tiap jenis iklim.

**Selesai jika**

- [ ] Nilai baru tersedia setelah refresh tanpa mengubah hasil, hasil_2 atau raw_data.

### WS32 — Hubungkan pilihan dan reject Iklim

**Dependensi** — WS10, WS11, WS29

**Kerjakan**

1. Gunakan identitas kelompok terpilih untuk approveWSApi dan reject.
2. Periksa dampak penolakan terhadap shift dan syarat approval ulang.

**Selesai jika**

- [ ] Kelompok yang ditolak tidak masuk TQC dan kelompok lain tetap utuh.

### WS33 — Uji finalisasi Iklim Kerja

**Dependensi** — WS09, WS12, WS30, WS31, WS32

**Kerjakan**

1. Jalankan handleApproveSelected dengan sampel lengkap dan belum lengkap.
2. Cocokkan keluaran panas serta dingin pada detail persetujuan, TQC dan draft QA.

**Selesai jika**

- [ ] Hanya sampel yang lolos validasi yang diteruskan sesuai aturan approval pilihan.

## Rilis

### WS34 — Rekonsiliasi dan siapkan pengalihan per menu

**Dependensi** — WS16, WS21, WS26, WS33

**Kerjakan**

1. Bandingkan ID kejadian, nilai terpilih, progres dan TQC untuk seluruh kasus.
2. Uji kembali jalur lama setelah menonaktifkan pembacaan baru.
3. Dokumentasikan selisih, waktu dan ID batas tiap menu.

**Selesai jika**

- [ ] Semua selisih baru selesai.
- [ ] Pengaturan dapat dikembalikan tanpa kehilangan hasil atau menggandakan status.

## Bukti uji wajib per menu

- Rekam ID order, parameter, jenis, referensi FDL, ID hasil, ID header dan ID WS bila ada. Lampirkan respons lama dan baru yang disamarkan.
- Bandingkan skenario pada tabel pemilihan sumber, nilai nol, nilai kosong, pilihan ganda, koreksi bila ada, approval ulang dan dua petugas yang mengubah baris sama.
- Paksa satu kegagalan setelah sisi pertama ditulis. Buktikan bahwa kedua sisi, pilihan, hitungan progres dan status persetujuan kembali seperti semula.
- Lampirkan nilai yang dipilih di WS Final, detail persetujuan, hasil TQC dan draft QA. Untuk kasus tanpa WS, catat apakah seluruh aksi dan penerima sudah mendukungnya.
- Simulasikan menonaktifkan pembacaan baru lalu buka ulang sampel. Tahan rilis menu bila hasil berubah atau evaluasi tidak lagi dapat ditemukan.
