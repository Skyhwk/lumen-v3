# Approval per No. LHP di TQC Air dan peringatan di Draft LHP Air

Tahap pertama mencakup TQC Air sampai Adjust Draft LHP Air. Menu TQC lain menyusul setelah aturan Air lolos UAT. Gunakan kembali aturan yang sama jika sumber hasil, satuan, dan format batasnya sesuai.

| Paket | Hasil | Peran | Bergantung pada |
| --- | --- | --- | --- |
| P1 | TQC Air — review hasil, Approve per No. LHP, dan simpan keterangan | Fullstack | — |
| P2 | Draft LHP Air — tampilkan keterangan di daftar dan saat Adjust | Fullstack | Keterangan aktif dari P1 |

Satu penanggung jawab per menu menangani backend, frontend, dan pengujian. Kedua paket dapat dimulai setelah format data disepakati. Uji integrasi memakai hasil approval P1.

## Charter project

**Judul** — Approval per No. LHP dengan Keterangan Wajib di TQC Air dan Peringatan saat Adjust Draft LHP Air

**Tipe** — Feature  
**Prioritas** — Normal

**Ringkasan bisnis**

Petugas TQC perlu meninjau setiap LHP sebelum menyetujuinya. Jika ada hasil uji yang melampaui baku mutu sesuai regulasi, petugas wajib memberikan satu keterangan untuk LHP tersebut. Petugas Draft dapat membaca keterangan dari daftar maupun saat Adjust agar mengetahui hal yang perlu diperhatikan sebelum menyusun laporan.

**Acceptance criteria**

- [ ] TQC Air hanya menyediakan Approve untuk satu No. LHP dalam satu tindakan. Approve massal dan pilihan centang hilang.
- [ ] Petugas bisa melihat sampel, parameter, hasil, satuan, batas, dan regulasi yang menyebabkan keterangan wajib.
- [ ] Bila satu saja hasil melampaui batas, Approve gagal sampai keterangan diisi. Bila semua hasil memenuhi batas, Approve bisa dilakukan tanpa keterangan.
- [ ] DataTable menampilkan No. LHP dengan jelas. Modal detail lebih lebar dan semua aksi tetap terjangkau pada layar laptop.
- [ ] Di Draft LHP Air, hanya LHP dengan keterangan TQC yang menampilkan ikon peringatan. Klik ikon membuka modal berisi No. LHP dan keterangan.
- [ ] Saat Adjust, card **Butuh Perhatian Khusus** menampilkan keterangan yang sama. LHP tanpa keterangan tidak menampilkan card.
- [ ] Dua LHP dalam satu order tidak saling bertukar catatan. Reject, hak akses, penyimpanan Draft, dan isi PDF tetap sesuai alur lama.

### Kebutuhan pengguna

1. Sebagai petugas TQC, saya ingin mencari No. LHP atau sampel agar bisa membuka laporan yang tepat.
2. Sebagai petugas TQC, saya ingin melihat hasil dan batas tiap regulasi berdampingan agar tahu parameter yang perlu dijelaskan.
3. Sebagai petugas TQC, saya ingin menyetujui satu LHP setiap kali melakukan Approve agar LHP lain tidak ikut disetujui.
4. Sebagai petugas TQC, saya ingin mengisi satu keterangan untuk seluruh pelampauan dalam satu LHP agar tidak perlu mengulang catatan.
5. Sebagai petugas Draft, saya ingin mengenali LHP yang memiliki catatan dan membacanya tanpa membuka Adjust.
6. Sebagai petugas Draft, saya ingin tetap melihat catatan selama Adjust agar bisa menindaklanjutinya saat menyusun laporan.

### Kesepakatan antar-menu dan pengujian

P1 menentukan keterangan aktif berdasarkan No. LHP dan siklus approval. P2 membaca No. LHP dan teks keterangan aktif yang sama untuk ikon, modal, dan card. Nilai kosong berarti tidak ada peringatan. Draft tidak menghitung ulang pelampauan.

Uji penerimaan utama mengikuti alur Approve TQC Air sampai Adjust Draft LHP Air dengan dua LHP dalam satu order. Uji langsung ke backend memastikan validasi tetap berlaku saat form dilewati.

Tahap ini tidak mencakup menu TQC lain, perubahan aturan Reject, atau penambahan catatan internal ke PDF.

## P1 - Rapikan tampilan TQC Air dan terapkan Approve per No. LHP dengan keterangan wajib jika hasil melampaui baku mutu

**Deskripsi**

Rapikan DataTable dan perbesar modal detail agar petugas dapat memeriksa hasil per regulasi. Hilangkan approval massal dan simpan satu keterangan per No. LHP, wajib bila ada hasil yang melampaui baku mutu.

**Alur teknis**

1. Di `TqcAirController::index` dan `technical-control/tqc/tqc-air/TqcAir.js`, sediakan satu aksi Approve per No. LHP. Tampilkan No. LHP, perusahaan, order, sampel, subkategori, tanggal, dan aksi. Pertahankan pencarian per sampel dan akses Reject per sampel.
2. Hapus checkbox, seleksi dengan Shift, tombol massal, dan `handleCollectSelected`. Pertahankan filter, hak akses, dan detail tren. Ambil rincian evaluasi saat modal dibuka agar daftar tetap ringan.
3. Telusuri sampel aktif berdasarkan `OrderDetail.cfr`. Ambil regulasi utama dan tambahan dari masing-masing sampel. Jangan menggunakan regulasi milik sampel pertama untuk seluruh LHP.
4. Cocokkan `TqcAirController::trenData` dengan `DraftAirController::handleDatadetail` dan `formatEntry`. Gunakan hasil yang dipilih untuk LHP. Selaraskan nilai koreksi dan hasil utama dengan Draft baru. Periksa perbedaan hasil kedua dan ketiga sebelum menetapkan nilai pembanding. Pisahkan data tren historis dari hasil saat ini.
5. Sertakan hasil lapangan dan sampel diantar yang dilaporkan, termasuk pH dan suhu. Ambil `MasterBakumutu` aktif berdasarkan ID regulasi dan parameter secara berkelompok. Pastikan satuan sebanding.
6. Evaluasi setiap pasangan parameter dan regulasi. Kembalikan rincian pelanggaran dan alasan bila suatu hasil tidak dapat dibandingkan. Bedakan batas yang memang tidak berlaku dari data yang gagal dibaca.
7. Di `ModalDetail.js`, perbesar modal utama dari `modal-lg` ke ukuran XL atau lebar responsif. Batasi tinggi area tabel, pertahankan header terlihat, dan tampilkan pelanggaran dengan label teks.
8. Tampilkan satu input keterangan per LHP dan indikator wajib dari hasil evaluasi. Kirim satu permintaan Approve, cegah klik ganda, pertahankan isi saat gagal, kosongkan saat berganti LHP, dan muat ulang daftar setelah sukses.
9. Di `TqcAirController::approveData`, tentukan No. LHP dari data server. Tolak permintaan lebih dari satu LHP, CFR kosong, akses tanpa izin, kategori selain Air, dan data yang tidak lagi menunggu TQC.
10. Dalam transaksi, kunci dan periksa ulang seluruh sampel terkait. Jalankan ulang evaluasi baku mutu dari data terbaru. Jika wajib, tolak keterangan kosong atau hanya spasi. Bila hasil berubah sejak ditinjau, minta petugas membuka ulang detail.
11. Periksa skema `HistoryAppReject` dan relasi yang tersedia. Siapkan migrasi bila perlu agar satu catatan terikat pada No. LHP dan siklus approval, lengkap dengan petugas dan waktu. Pertahankan riwayat per sampel. Pisahkan catatan TQC dari keterangan cetak Draft.
12. Simpan catatan, riwayat, dan perubahan status 1 ke 2 secara bersamaan. Batalkan seluruh perubahan jika salah satu gagal. Saat Draft dikembalikan ke TQC, pastikan persetujuan berikutnya menentukan catatan aktif tanpa menghapus riwayat.

**Checklist tes**

- [ ] Untuk batas maksimum inklusif 10, hasil 9 dan 10 tidak memicu kewajiban. Hasil 11 memicu kewajiban.
- [ ] Hasil 8 dengan batas 10 dan 5 menandai regulasi berbatas 5 saja.
- [ ] Hasil asli 12 dan koreksi sah 9 dibandingkan dengan batas 10 menggunakan nilai 9. Nilai nol tetap terbaca.
- [ ] Uji desimal koma, rentang pH, hasil bertanda kurang dari, data biota, satuan berbeda, dan batas kosong. Nilai yang ambigu tidak dianggap nol atau otomatis memenuhi batas.
- [ ] Permintaan langsung ke backend tanpa catatan wajib, berisi beberapa LHP, atau tanpa hak Approve gagal tanpa perubahan data.
- [ ] Dua parameter melampaui batas cukup dengan satu keterangan. LHP lain dalam order yang sama tetap menunggu TQC.
- [ ] Klik ganda tidak menggandakan riwayat. Simulasi gagal simpan catatan tidak memindahkan data ke Draft.
- [ ] Setelah Reject dan Approve ulang tanpa pelanggaran dan tanpa catatan, peringatan lama tidak muncul kembali.
- [ ] Tidak ada opsi bulk. Satu klik konfirmasi menghasilkan satu permintaan untuk LHP yang sedang dilihat.
- [ ] Petugas tanpa hak Approve tetap dapat melihat detail sesuai izin. Reject dan tren masih berfungsi.
- [ ] Uji layar 1366×768 dan layar sempit dengan banyak parameter. Tombol, kolom hasil, serta input dapat dijangkau.
- [ ] Batal, gagal simpan, lalu buka LHP lain. Keterangan dan hasil sebelumnya tidak terbawa.

## P2 - Tambahkan ikon peringatan di Draft LHP Air dan card Butuh Perhatian Khusus saat Adjust

**Deskripsi**

Tampilkan keterangan TQC aktif sebagai informasi internal yang hanya bisa dibaca oleh petugas Draft.

**Alur teknis**

1. Tambahkan informasi keterangan aktif dari P1 pada `DraftAirController::index` berdasarkan No. LHP. Hindari query tambahan per baris dan duplikasi baris akibat banyak riwayat.
2. Di `laporan/draft-lhp-air/DraftLhpAir.js`, tampilkan ikon peringatan di dekat No. LHP hanya bila ada keterangan. Klik ikon membuka modal berisi No. LHP dan teks catatan. Sediakan label yang bisa dibaca pembaca layar.
3. Di `DynamicModal.js`, tampilkan card **Butuh Perhatian Khusus** di atas form Adjust dengan sumber data yang sama. Render sebagai teks biasa, pertahankan baris baru, dan jangan masukkan ke field keterangan laporan.

**Checklist tes**

- [ ] Approve LHP A dengan catatan dan LHP B tanpa catatan pada order yang sama. Setelah refresh, hanya A memiliki ikon dan card.
- [ ] Isi modal dan card sama persis dengan catatan TQC, termasuk teks panjang, tanda khusus, dan baris baru.
- [ ] Data lama tanpa catatan tetap bisa di-Adjust. Simpan dan buka kembali Draft lalu cek PDF. Catatan internal tidak ikut tercetak.

## Keputusan bisnis sebelum implementasi

1. **Satu CFR dengan beberapa sampel.** Usulan satu kali Approve mencakup semua sampel aktif LHP tersebut jika semuanya siap. Jika status bercampur, tampilkan sampel penghambat. Konfirmasi khusus kasus Reject sebagian agar sampel yang sudah masuk Draft tidak diproses ulang.
2. **Rentang dan batas minimum.** Permintaan awal menyebut di atas baku mutu. Untuk pH 6–9, nilai 9,5 jelas melewati batas atas. Konfirmasi apakah 5,5 juga wajib diberi keterangan.
3. **Hasil yang belum bisa dibandingkan.** Usulan tampilkan alasan dan minta verifikasi bila batas seharusnya ada tetapi data tidak terbaca. Konfirmasi apakah petugas boleh melanjutkan dengan catatan. Parameter tanpa batas yang memang berlaku tidak otomatis dihitung sebagai pelanggaran.
