# Roadmap Penambahan Menu Aturan Hari Kerja untuk Generate Absensi

**Status** Rancangan  
**Menu usulan** HRD → Absensi → Aturan Hari Kerja

## Tujuan

HRD bisa mengatur cara hitung hari kerja per jabatan dan mulai periode berlakunya dari sistem. Sampler dan Analyst berada di divisi **Teknis** dan tetap bisa memakai aturan masing-masing. Jabatan di divisi **GA** dikelola di menu yang sama. Generate Absensi manual dan command bulanan membaca aturan yang sama.

| Divisi | Jabatan | Aturan awal yang perlu diverifikasi |
| --- | --- | --- |
| Teknis | Sampler | Senin–Sabtu. Ikuti kalender perusahaan dan pengecualian `OFF` atau libur pada jadwal sesuai perilaku saat ini. |
| Teknis | Analyst | Berdasarkan jadwal shift karyawan. Tanggal dengan shift kerja dihitung, tanggal `OFF` atau libur dikeluarkan. |
| GA | OB dan OG | Senin–Sabtu sesuai konfigurasi kode saat ini. Cocokkan tiap jabatan dengan data dan konfigurasi yang aktif. |
| Divisi lain | Jabatan yang mengikuti pola umum | Senin–Jumat berdasarkan kalender perusahaan. Verifikasi juga jabatan yang sudah memiliki perlakuan khusus berdasarkan kode shift. |

## Rancangan menu dan aturan

- **Daftar aturan** menampilkan Divisi, Jabatan, Aturan Hari Kerja, dan Berlaku Mulai Periode. HRD bisa memfilter daftar berdasarkan divisi, jabatan, dan periode serta melihat riwayat perubahan.
- **Tambah atau ubah aturan** mengambil divisi dan jabatan dari master data. Divisi membantu memfilter pilihan. ID jabatan menjadi acuan penghitungan selama setiap kelompok yang butuh aturan berbeda punya ID jabatan yang berbeda.
- **Pilihan aturan** mencakup Senin–Jumat, Senin–Sabtu, dan Berdasarkan Jadwal Shift. Detail hari libur berasal dari Kalender Perusahaan. Jenis dan jadwal shift berasal dari Master Shift Karyawan dan Shift Karyawan.
- **Berlaku mulai periode** memakai key `YYYY-MM` rekap. Satu jabatan hanya memiliki satu aturan pada key periode yang sama. Simpan riwayat aturan, pengguna yang mengubah, dan waktu perubahan. Pertahankan batas tanggal STAFF dan SUPERVISOR dari `AbsensiPeriodeService`.
- **Periode dengan rekap aktif** tetap menampilkan angka yang sudah disimpan. Saat generate ulang periode lama, pilih aturan yang berlaku untuk key periode itu. Cocokkan juga jabatan historis dari sumber yang tersedia. Jika riwayat jabatan belum tersedia, tentukan prosedur untuk kasus pindah jabatan sebelum membuka generate ulang periode terdampak.
- **Jadwal shift kosong** ditandai `Jadwal belum diisi`. Usulan untuk QA dan HRD adalah menahan penyimpanan rekap berbasis shift saat jadwal satu periode kosong. Uji terpisah periode dengan jadwal yang seluruhnya `OFF`, karena kondisi itu berbeda dari jadwal yang belum dibuat.

## Tahapan pengerjaan

| Fase | Pengerjaan | Hasil yang diperiksa | Peran yang disarankan | Dependensi |
| --- | --- | --- | --- | --- |
| 1. Verifikasi aturan saat ini | Cocokkan ID divisi Teknis dan GA, ID jabatan Sampler, variasi Analyst, OB dan OG, serta nilai konfigurasi yang efektif. Ambil sampel rekap sebelum perubahan untuk tiap kelompok dan satu jabatan di luar Teknis atau GA. Catat hari kerja, masuk kerja dan tidak hadir. | Mapping jabatan dan angka pembanding disetujui HRD. Periode mulainya, sumber jabatan historis, dan perlakuan jadwal kosong tercatat. | HRD dan backend | Awal |
| 2. Simpan aturan dan sediakan API | Siapkan penyimpanan aturan per jabatan dan periode, isi setelan awal dari hasil fase 1, lalu buat API daftar, simpan dan riwayat. Terapkan hak akses baca dan ubah sesuai izin HRD. Validasi ID jabatan, periode, mode, serta duplikasi hingga tingkat penyimpanan. | Satu aturan berlaku per jabatan dan periode, riwayat terbaca, dan permintaan tanpa izin ditolak. Kontrak API tersedia untuk frontend. | Backend pengaturan | Fase 1 |
| 3. Buat menu Aturan Hari Kerja | Buat daftar, filter, form tambah dan ubah, serta riwayat sesuai kontrak API. Pakai data master divisi dan jabatan yang sudah tersedia. Tampilkan feedback ketika kombinasi periode bentrok atau pengaturan gagal disimpan. | HRD bisa memasukkan aturan berbeda untuk Sampler dan Analyst di Teknis serta mengelola aturan GA dari layar yang sama. | Frontend | Kontrak API fase 2 |
| 4. Hubungkan ke rekap dan payroll | Terapkan pemilihan aturan per jabatan dan periode di service penghitungan. Gunakan aturan yang sama untuk generate manual, preview simulasi, dan command bulanan. Telusuri pembacaan aturan di fallback payroll, hari kerja untuk cuti khusus Training, dan command backfill sebelum mengganti konfigurasi lama. Dokumentasikan perbedaan hasil yang memang disetujui HRD. | Tanggal kerja dan angka rekap konsisten untuk jalur yang menghitung data yang sama. Payroll yang sudah disubmit tetap membaca snapshot-nya. Jalur backfill yang bergantung pada konfigurasi lama sudah dipetakan dan diuji terpisah. | Backend rekap dan payroll | Penyimpanan dan kontrak aturan fase 2. Bisa paralel dengan fase 3 |
| 5. UAT dan rilis | Jalankan simulasi di QA, bandingkan dengan angka fase 1, lalu uji manual dan command pada data uji yang sama. Setelah disetujui, siapkan aturan awal sebelum pembacaan baru diaktifkan. Pertahankan opsi pemulihan ke versi pembacaan sebelumnya selama rilis. | HRD menyetujui angka rekap dan Payroll memverifikasi preview serta snapshot. Riwayat aturan tetap tersimpan jika pembacaan perlu dikembalikan. | QA, HRD dan Payroll | Fase 3 dan 4 |

## Checklist UAT

- [ ] Sampler dan Analyst dalam divisi Teknis menghasilkan tanggal kerja sesuai aturan masing-masing untuk periode yang sama.
- [ ] OB dan OG mengikuti aturan GA yang tersimpan. Jabatan pembanding di luar Teknis dan GA tetap menghasilkan angka sesuai baseline.
- [ ] Sabtu kerja, hari libur perusahaan, jadwal `OFF`, dan absen dengan scan masuk atau keluar yang belum lengkap menghasilkan rekap sesuai aturan yang disetujui.
- [ ] Jadwal shift kosong dan jadwal dengan seluruh tanggal `OFF` masing-masing mengikuti perlakuan yang disepakati.
- [ ] Generate manual dan command bulanan menghasilkan `hari_kerja` serta daftar tanggal masuk yang sama untuk data dan periode uji yang sama. Saat membandingkan dalam QA, perhitungkan bahwa command secara default melewati rekap aktif.
- [ ] Perubahan aturan mulai periode berikutnya tidak mengubah hasil hitung ulang periode sebelumnya untuk jabatan yang sama. Uji batas bulan STAFF, periode lintas bulan SUPERVISOR, dan contoh karyawan pindah jabatan.
- [ ] Preview payroll memakai rekap yang sesuai. Payroll yang sudah disubmit tetap menampilkan angka snapshot. Uji juga kasus rekap belum tersedia dan cuti khusus Training yang menghitung tanggal kerja.
- [ ] Pengguna tanpa izin ubah ditolak oleh API. Dua permintaan untuk jabatan dan periode yang sama tetap menghasilkan satu aturan yang berlaku.

## Referensi implementasi

| Area | Lokasi yang sudah ditelusuri |
| --- | --- |
| Konfigurasi hari Sabtu dan ID divisi Analyst | [`config/payroll.php`](../config/payroll.php) |
| Generate manual dan command bulanan | [`UpdateAbsensiController`](../app/Http/Controllers/api/UpdateAbsensiController.php), [`GenerateMonthlyAbsensiCommand`](../app/Console/Commands/GenerateMonthlyAbsensiCommand.php), [`MonthlyAbsensiGenerateOrchestrator`](../app/Services/Hr/MonthlyAbsensiGenerateOrchestrator.php) |
| Aturan hari kerja dan periode | [`PayrollWorkingDaysService`](../app/Services/Payroll/PayrollWorkingDaysService.php), [`AbsensiPeriodeService`](../app/Services/Hr/AbsensiPeriodeService.php) |
| Data jadwal dan kalender | [`ShiftKaryawan`](../app/Models/ShiftKaryawan.php), [`RekapLiburKalender`](../app/Models/RekapLiburKalender.php) |
| Pembaca hasil rekap, cuti Training dan backfill | [`KalkulasiPayrollController`](../app/Http/Controllers/api/KalkulasiPayrollController.php), [`PayrollTrainingSpecialLeaveService`](../app/Services/Payroll/PayrollTrainingSpecialLeaveService.php), [`BackfillRekapHariKerjaCommand`](../app/Console/Commands/BackfillRekapHariKerjaCommand.php) |
