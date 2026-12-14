# Penambahan Menu Aturan Hari Kerja untuk Generate Absensi

**Menu usulan** HRD → Absensi → Aturan Hari Kerja  
**Tipe** Feature  
**Prioritas usulan** Normal

## Tujuan

HRD bisa mengatur cara menghitung hari kerja dari satu menu. Sampler dan Analyst sama-sama di divisi Teknis, tetapi jadwalnya berbeda. Aturan untuk GA juga diatur di menu ini.

| Divisi | Jabatan | Aturan awal yang perlu dicek |
| --- | --- | --- |
| Teknis | Sampler | Senin–Sabtu |
| Teknis | Analyst | Sesuai jadwal shift karyawan |
| GA | OB dan OG | Senin–Sabtu |

Pilihan di menu adalah **Senin–Jumat**, **Senin–Sabtu**, dan **Berdasarkan Jadwal Shift**. Hari libur dan jadwal harian tetap diatur di menu Kalender Perusahaan dan Shift Karyawan.

## Kapan project dianggap selesai?

- [ ] **KP1.** HRD bisa menyimpan aturan yang berbeda untuk Sampler, Analyst, OB, dan OG. Hasil untuk jabatan lain yang aturannya tetap sama cocok dengan rekap sebelumnya.
- [ ] **KP2.** HRD bisa mencari aturan berdasarkan divisi, jabatan, dan periode. Riwayat menunjukkan siapa yang mengubah dan kapan. Hanya pengguna berizin yang bisa mengubah, dan satu jabatan hanya punya satu aturan untuk bulan mulai yang sama.
- [ ] **KP3.** Generate manual dan proses bulanan menghasilkan jumlah hari kerja dan tanggal masuk yang sama untuk data yang sama. Hari libur, shift OFF, jadwal kosong, dan scan yang belum lengkap sudah diuji.
- [ ] **KP4.** Jika aturan mulai berlaku Januari, generate ulang Desember tetap memakai aturan Desember. Periode STAFF dan SUPERVISOR serta kasus pindah jabatan juga sudah diuji.
- [ ] **KP5.** Preview Payroll membaca hasil rekap yang tepat. Angka payroll yang sudah disubmit tetap sama. Perhitungan saat rekap belum ada, cuti khusus Training, dan pengisian ulang rekap juga sudah diperiksa.

## Yang perlu disepakati dengan HRD dan Payroll

Pastikan jabatan mana saja yang masuk tiap aturan, mulai bulan berapa, dan jabatan mana yang dipakai saat generate ulang untuk karyawan yang sudah pindah jabatan. Untuk periode tanpa jadwal, usulannya adalah tampilkan **Jadwal belum diisi** dan tahan penyimpanan rekap karyawan tersebut. Jadwal yang seluruh harinya OFF dicek sebagai kasus tersendiri.

[Roadmap](roadmap-aturan-hari-kerja-absensi.md) · [Daftar task](task-aturan-hari-kerja-absensi.md)
