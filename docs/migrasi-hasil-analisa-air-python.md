# Migrasi hasil analisa Air lewat Python

Jalankan dari root `lumen-v3`. Gunakan MySQL 8, tabel `hasil_analisa_air` yang sudah tersedia dan Python 3.10+ dengan dependensi `python-service-isl/requirement.txt`. Worker CLI memakai dua koneksi ke database aktif Lumen. Artisan mengirim pengaturan melalui stdin. Flask tidak perlu dinyalakan.

Secara default kedua project berada di direktori yang sama dan virtual environment ada di `python-service-isl/venv`. Jika lokasi berbeda, atur `PYTHON_SERVICE_ISL_PATH` ke direktori project Python dan `PYTHON_SERVICE_ISL_BIN` ke file interpreter di konfigurasi environment Lumen.

## Simulasi

```sh
php artisan ws:migrate-hasil-analisa-air gravimetri --python --dry-run --limit=100
php artisan ws:migrate-hasil-analisa-air titrimetri --python --dry-run
php artisan ws:migrate-hasil-analisa-air colorimetri --python --dry-run
```

`planned` menghitung baris yang memenuhi syarat. `inserted` tetap nol selama simulasi. Batas berlaku pada jumlah baris yang memenuhi syarat, sehingga MySQL masih perlu memeriksa sumber untuk menentukan sampel dan urutan retest. Simulasi tidak menguji constraint saat insert.

## Penulisan

Worker Python bekerja dalam dua tahap.

1. Worker menjalankan `SELECT` dalam transaksi baca saja dengan isolasi `READ COMMITTED`. Hasil yang lolos seleksi ditampung di memori hingga 8 MiB, lalu dipindahkan ke file sementara jika lebih besar. Sediakan ruang yang cukup di direktori sementara sistem. Jika tahap baca gagal, worker belum melakukan insert apa pun.
2. Worker menutup koneksi baca sebelum insert pertama. Worker melakukan bulk insert dan commit per batch, dengan ukuran standar 1.000 baris. Setelah commit berhasil, worker menunggu 5 detik sebelum memulai batch berikutnya. Jeda berlaku juga jika ukuran batch diubah lewat `--batch-size`. Tidak ada jeda setelah batch terakhir atau saat `--dry-run`. File sementara dihapus saat proses selesai.

`GET_LOCK` mengoordinasikan migrasi PHP dan Python untuk metode yang sama selama kedua tahap. Kunci ini tidak mengunci tabel. MySQL tetap dapat mengambil kunci pada baris atau indeks tujuan selama tiap transaksi insert. Perubahan data sumber setelah pemilihan tidak masuk ke hasil yang sudah ditampung.

Periksa tujuan database dan hasil simulasi sebelum menjalankan perintah berikut. Tanpa `--limit` semua baris yang memenuhi syarat diproses.

```sh
php artisan ws:migrate-hasil-analisa-air gravimetri --python --batch-size=1000
```

- Pilih satu metode per perintah. Tanpa `--python`, Artisan memakai PHP. Script lama `python scripts/migrate_hasil_analisa_air.py gravimetri --dry-run` memanggil worker yang sama dan membaca file `.env` Lumen. Gunakan Artisan untuk mengikuti konfigurasi aplikasi yang aktif.
- Hanya header aktif dengan `template_stp.category_id = 1` yang masuk. STP kosong, tidak ditemukan atau kategori lain dilewati. Untuk setiap pasangan nomor sampel dan parameter, sampel dengan `lhps` tertinggi lalu ID terbesar dipilih. Retest diurutkan menurut waktu pembuatan lalu ID. WS aktif paling awal diutamakan. Jika hanya ada WS nonaktif, hasil ikut nonaktif.
- `id_data_kode_analisa` tetap kosong sesuai migrasi awal. Tidak ada pencocokan otomatis terhadap kode botol. Kolom tambahan worksheet disalin jika tersedia di kedua sisi.
- Jalankan saat sumber stabil. Kunci MySQL mencegah dua penulis untuk metode yang sama. Setiap batch berisi 1–5000 baris dan memiliki transaksi sendiri. Jika gagal, batch sebelumnya tetap tersimpan. Jalankan ulang setelah penyebabnya diperbaiki.
- Proses hanya menambahkan data. Penanda `input_analis.source_table` dan `input_analis.source_id` mencegah impor ulang sumber yang sama. Periksa hasil migrasi lama yang belum memiliki penanda secara terpisah karena tidak bisa dikenali otomatis.
