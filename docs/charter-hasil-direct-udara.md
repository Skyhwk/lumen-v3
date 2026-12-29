# Charter Project — Penyimpanan hasil Direct saat Approve Data Lapangan Udara

**Tipe** Feature

**Prioritas** Normal

**Cakupan** Web → Sampling → Data Lapangan → 14 menu Udara

## Ringkasan bisnis

Saat petugas menyetujui data lapangan, hasil Direct perlu tersimpan terpisah dari hasil Input Analyst. Tim harus bisa menelusuri hasil hingga ke pengukuran asal, termasuk ketika beberapa shift membentuk satu nilai. Petugas tetap menggunakan tombol Approve yang sama. WS Final, TQC dan LHP tetap menerima nilai sesuai proses berjalan.

## Acceptance criteria

- [ ] AC1. Ke-14 menu menyimpan hasil Direct saat syarat terpenuhi. Input Analyst dan data historis tidak berubah.
- [ ] AC2. Dengan input sama, jumlah hasil, nilai, presisi, satuan, NAB, titik dan sumbu sama dengan keluaran lama.
- [ ] AC3. Approval parsial yang sah hanya mencatat persetujuan. Klik ulang dan approval bersamaan tidak menggandakan hasil atau mempercepat perhitungan.
- [ ] AC4. Petugas dapat menelusuri input, hasil, waktu dan pelaku approval. Perbaikan yang sah memperbarui hasil yang tepat tanpa menimpa koreksi atau pilihan laporan secara otomatis.
- [ ] AC5. Jika satu penyimpanan wajib gagal, seluruh perubahan aksi dibatalkan dan notifikasi sukses tidak terkirim.
- [ ] AC6. Pengalihan dapat dimatikan per menu. Hasil tetap dapat diproses di WS Final, TQC, Draft dan LHP tanpa selisih tambahan.

## Kesepakatan implementasi kedua task

Gunakan [desain final dan matriks hasil](desain-dua-sumber-udara.md), [alur simpan](alur-identitas-direct-udara.svg) dan [alur pelaporan](alur-dua-sumber-udara.svg). Tabel `hasil_direct_udara` sudah dibuat. Tidak perlu migration kedua. Kedua paket hanya mengintegrasikan dan menguji menu masing-masing. Jangan membuat model, service atau config terpisah.

- P1 dan P2 masing-masing mencakup AC1–AC6 untuk tujuh menu miliknya. Gunakan lingkungan uji serta data pembanding sebelum pengalihan FDL. Simpan bukti per menu berupa input uji, hasil lama, hasil baru, status, dan hasil verifikasi di pembaca berikutnya.
- Pertahankan formula, validasi, hak akses, pembulatan, aturan approval, header dan WS lama. Pulihkan penulisan lama yang dikomentari di PR sesuai perilaku sebelumnya. Jangan meneruskan FDL baru ke `hasil_analisa_udara`. Jangan mengubah Input Analyst, memindahkan 28 FDL historis atau menggabungkan pasangan ambigu.
- Mode `legacy` mempertahankan jalur lama. Mode `dual` menyalin keluaran yang sama ke Direct dalam transaksi yang sama. Pertahankan pembacaan lama selama fase ini. Penggantian pembaca dan penghentian penulisan lama di luar kedua task.
- Backend menentukan `kode_menu` sesuai handler. Database menghitung `kelompok_hasil` dan `parameter_kunci`. Jangan menulis dua kolom generated. Kunci aktif memakai ID order, kelompok hasil dan parameter kunci. ID header, WS dan FDL terakhir hanya referensi penelusuran.
- Simpan sumber dan seluruh ID pembentuk di `input_fdl`, hasil asli di `hasil_analisa`. Pertahankan koreksi, evaluasi, pilihan LHPS dan audit TC yang sudah ada sesuai aturan menu. Reject biasa berbeda dari penonaktifan sah. Jika target ambigu, hentikan aksi sebelum menimpa data.

# P1 - Simpan hasil Lingkungan, Direct Lain, Partikulat, Iklim dan Pencahayaan

**Penanggung jawab** Programmer A · Backend · 7 menu

**Dependensi** Tabel tersedia. Model, writer dan config sudah tersedia. P1 dapat langsung dimulai secara paralel dengan P2.

## Deskripsi

Kerjakan integrasi tujuh menu berikut menggunakan komponen bersama yang tersedia. Pastikan satu persetujuan dapat menghasilkan beberapa parameter tanpa menghitung ulang formula.

- **Lingkungan Hidup** · [LINGKUNGAN_HIDUP](../app/Http/Controllers/api/FdlLingkunganHidupController.php) — Suhu, kelembapan dan ventilasi sesuai target order. Pertahankan pasangan hasil12/C11, hasil5/C4 dan hasil8/C7.
- **Lingkungan Kerja** · [LINGKUNGAN_KERJA](../app/Http/Controllers/api/FdlLingkunganKerjaController.php) — Seperti Lingkungan Hidup, termasuk aturan angin dan Pertukaran Udara (hasil18/C17). Tekanan tanpa nilai tetap kosong.
- **Direct Lain** · [DIRECT_LAIN](../app/Http/Controllers/api/FdlDirectLainController.php) — Kelompokkan input menurut awalan shift. Pertahankan hasil1–5, 15–17, 23 dan satuan.
- **Partikulat Meter** · [PARTIKULAT_METER](../app/Http/Controllers/api/FdlPartikulatMeterController.php) — Cek kategori PM, kelengkapan shift dan jumlah approval. Simpan hasil1, 2, 16, 17, satuan dan pengukuran.
- **Iklim Panas** · [IKLIM_PANAS](../app/Http/Controllers/api/FdlIklimPanasController.php) — Tunggu persetujuan lengkap. Hasil1/2, aktivitas, NAB dan ekuivalen. Berlaku penguncian tambahan per order.
- **Iklim Dingin** · [IKLIM_DINGIN](../app/Http/Controllers/api/FdlIklimDinginController.php) — Tunggu persetujuan lengkap. Hasil1, hasil_asli, rata_suhu, rata_kecepatan_angin, aktivitas, NAB dan interpretasi.
- **Pencahayaan** · [PENCAHAYAAN](../app/Http/Controllers/api/FdlCahayaController.php) — Hasil1 numerik atau JSON, jenis pengukuran, satuan dan NAB. Pertahankan pilihan LHPS otomatis yang berlaku.

Ikuti [kontrak dan contoh pemanggilan](desain-dua-sumber-udara.md#kontrak-integrasi-untuk-p1-dan-p2). Gunakan app/Services/HasilDirectUdaraWriter.php dan config/direct_udara.php. Uji `DIRECT_UDARA_<KODE_MENU>=dual` hanya pada lingkungan uji. Default legacy. Simpan semua ID pembentuk di input_fdl.id_fdl. Jika writer gagal, rollback seluruh transaksi.

## Alur teknis

1. Gunakan HasilDirectUdaraWriter yang tersedia. Tetapkan kode tiap menu dari handler. Panggil lockOrder sebelum menghitung approval, write saat hasil siap dan reject untuk perbaikan sumber sesuai aturan menu.
2. Gunakan metode `approveData` untuk Lingkungan Kerja dan `approve` untuk enam menu lainnya. Mulai transaksi pada koneksi yang sama. Kunci order, anggota pengukuran dalam urutan ID tetap dan hasil terkait. Validasi ulang status sebelum menghitung.
3. Pisahkan parameter Direct dari parameter pendukung lab. Petakan ID dan nama dari pasangan order yang benar. Pertahankan aturan Pertukaran Udara, kelompok shift Direct Lain, kategori dan kelengkapan PM.
4. Kunci seluruh hasil Iklim aktif per order pada kedua jalur. Iklim Panas hanya boleh memiliki satu hasil aktif per order. Tolak konflik sumber atau parameter sebelum menimpa hasil. Pertahankan LHPS otomatis Pencahayaan sesuai aturan lama.
5. Gunakan satu keluaran perhitungan untuk kedua jalur simpan. Jika kunci tersedia lakukan insert. Jika ada hasil yang sama dan perbaikan diizinkan, update ID yang sama. Klik ulang tanpa perubahan tidak menulis lagi. Tangani konflik transaksi dengan membaca ulang keadaan terbaru.
6. Simpan setiap hasil, header, WS dan status dalam satu transaksi. Batalkan seluruh aksi bila validasi atau simpan wajib gagal. Kirim notifikasi yang berlaku setelah commit.

## Checklist tes

- [ ] Uji ketujuh menu dalam mode legacy dan dual. Bandingkan nilai sampai Draft dan LHP uji serta periksa sumber FDL.
- [ ] Order Suhu, Kelembapan dan SO₂ menerbitkan dua hasil Direct bila SO₂ menunggu Analyst. Gagalkan parameter kedua dan pastikan semuanya rollback.
- [ ] Uji Direct Lain dan PM sebelum dan sesudah shift lengkap, kategori tidak sah, nilai nol, klik ganda dan satuan PM.
- [ ] Uji dua approval Iklim bersamaan serta konflik Panas/Dingin. Verifikasi rata-rata, data asli dan hasil per posisi yang berlaku.
- [ ] Uji Pencahayaan dengan beberapa pengukuran, hasil numerik dan JSON, LHPS otomatis, reject dan approve ulang.
- [ ] Periksa pemetaan ketujuh kode menu, ID anggota FDL dan pasangan header serta WS yang dikirim ke writer. Pastikan mode satu menu tidak memengaruhi menu lain.

**Selesai jika** ketujuh menu lulus AC1–AC6 dan bukti perbandingan per menu serta uji rollback tersedia.

# P2 - Simpan hasil Kebisingan, Getaran, Sinar UV dan Medan Listrik dan Magnet

**Penanggung jawab** Programmer B · Backend · 7 menu

**Dependensi** Model, writer dan config sudah tersedia. P2 dapat langsung dimulai secara paralel dengan P1.

## Deskripsi

Kerjakan tujuh menu berikut. Pertahankan hasil gabungan beberapa shift, informasi personal, nilai per posisi dan struktur hasil multidimensi sampai ke pembaca laporan.

- **Kebisingan** · [KEBISINGAN](../app/Http/Controllers/api/FdlKebisinganController.php) — Sesaat sesuai formula. Untuk 24 jam perlu ≥6 approval sebelumnya, untuk 8 jam ≥7. Pertahankan hasil1/2, min, max, LS, LM, LEQ, leq_ls, leq_lm, suhu, kelembapan dan satuan.
- **Kebisingan Personal** · [KEBISINGAN_PERSONAL](../app/Http/Controllers/api/FdlKebisinganPersonalController.php) — Hasil1 dan NAB sesuai durasi. Pertahankan relasi ke pekerja, departemen dan durasi paparan.
- **Kebisingan Sound Meter** · [KEBISINGAN_SOUND_METER](../app/Http/Controllers/api/FdlKebisinganSoundMeterController.php) — Cek pembacaan. Simpan hasil1, LS, LM, LEQ, min, max, data_per_shift dan satuan.
- **Getaran** · [GETARAN](../app/Http/Controllers/api/FdlGetaranController.php) — Pertahankan hasil1 terstruktur per titik dan sumbu, satuan, NAB serta koreksi.
- **Getaran Personal** · [GETARAN_PERSONAL](../app/Http/Controllers/api/FdlGetaranPersonalController.php) — Pertahankan hasil1 terstruktur, satuan tiap sumbu, NAB dan sumber personal.
- **Sinar UV** · [SINAR_UV](../app/Http/Controllers/api/FdlSinarUVController.php) — Hasil1/2/3 untuk mata, siku dan betis. Sertakan waktu paparan dan NAB.
- **Medan Listrik dan Magnet** · [MEDAN_LM](../app/Http/Controllers/api/FdlMedanLMController.php) — Medan listrik dan magnet. Hasil1, hasil_asli, hasil24–26, frekuensi, satuan dan NAB umum, listrik, magnet serta power density bila tersedia.

Ikuti [kontrak dan contoh pemanggilan](desain-dua-sumber-udara.md#kontrak-integrasi-untuk-p1-dan-p2). Gunakan app/Services/HasilDirectUdaraWriter.php dan config/direct_udara.php. Uji `DIRECT_UDARA_<KODE_MENU>=dual` hanya pada lingkungan uji. Default legacy. Simpan semua ID pembentuk di input_fdl.id_fdl. Jika writer gagal, rollback seluruh transaksi.

## Alur teknis

1. Petakan input, header dan hasil WS lama tiap metode `approve`. Siapkan contoh output sebelum pengalihan termasuk bentuk data, satuan, waktu paparan dan NAB.
2. Gunakan HasilDirectUdaraWriter yang tersedia. Panggil lockOrder sebelum menghitung approval, write saat hasil siap dan reject untuk perbaikan sumber sesuai aturan menu. Tentukan menu dari handler, verifikasi kesesuaian ID FDL, order dan parameter. Periksa ulang status setelah kunci diperoleh.
3. Pada Kebisingan, hitung hanya persetujuan sah. Jangan menjadikan ID terakhir sebagai identitas hasil. Pertahankan validasi Sound Meter dan perhitungan durasi Personal.
4. Untuk Getaran, simpan struktur titik, sumbu dan satuan tanpa encoding ganda. Pada Sinar UV pertahankan urutan mata, siku dan betis. Untuk Medan, cocokkan hasil asli, frekuensi, indeks tambahan dan NAB khusus dengan keluaran metode.
5. Cek sumber pada kunci bersama sebelum update. Jika Kebisingan dan Sound Meter atau dua jalur Getaran menyasar hasil berbeda dengan kunci yang sama, batalkan aksi dan laporkan konflik. Jangan memindahkan hasil antarmenu secara otomatis.
6. Ikuti aturan reject dan perbaikan setiap menu. Pertahankan ID hasil untuk perbaikan biasa. Uji rollback dan pastikan notifikasi sukses hanya setelah commit.

## Checklist tes

- [ ] Uji ketujuh menu dalam mode legacy dan dual. Cocokkan nilai serta keputusan validasi baku mutu TQC sampai Draft dan LHP uji.
- [ ] Uji Kebisingan Sesaat, 8 jam dan 24 jam tepat sebelum serta sesudah batas approval. Ulangi satu shift, kirim dua request bersamaan, lalu reject dan perbaiki shift yang bukan terakhir.
- [ ] Verifikasi durasi Personal dan NAB. Uji Sound Meter tanpa pembacaan dan dengan data per shift lengkap.
- [ ] Bandingkan Getaran dan Getaran Personal per titik dan sumbu. Uji benturan antarjalur tanpa menimpa hasil lama.
- [ ] Verifikasi tiga posisi UV, beberapa parameter Medan pada satu order, frekuensi, satuan dan NAB khusus.
- [ ] Simulasikan gagal simpan Direct setelah WS lama ditulis. Periksa rollback, audit, notifikasi, koreksi dan pilihan LHPS. Matikan dual satu menu dan pastikan menu lain tetap berjalan.

**Selesai jika** ketujuh menu lulus AC1–AC6 dan bukti perbandingan hasil serta konflik antarjalur tersedia.
