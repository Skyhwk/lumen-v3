<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class StSanksiAndGantiRugi extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('surat_teguran_disipliner')) {
            Schema::table('surat_teguran_disipliner', function (Blueprint $table) {
                if (!Schema::hasColumn('surat_teguran_disipliner', 'dengan_sanksi')) {
                    $table->boolean('dengan_sanksi')->default(false)->after('uraian_pelanggaran');
                }
                if (!Schema::hasColumn('surat_teguran_disipliner', 'jenis_sanksi')) {
                    $table->string('jenis_sanksi', 30)->nullable()->after('dengan_sanksi');
                }
                if (!Schema::hasColumn('surat_teguran_disipliner', 'sanksi_lainnya_text')) {
                    $table->text('sanksi_lainnya_text')->nullable()->after('jenis_sanksi');
                }
                if (!Schema::hasColumn('surat_teguran_disipliner', 'harga_dasar_barang')) {
                    $table->decimal('harga_dasar_barang', 18, 2)->nullable()->after('sanksi_lainnya_text');
                }
                if (!Schema::hasColumn('surat_teguran_disipliner', 'persentase_ganti_rugi')) {
                    $table->decimal('persentase_ganti_rugi', 8, 2)->nullable()->after('harga_dasar_barang');
                }
                if (!Schema::hasColumn('surat_teguran_disipliner', 'nominal_ganti_rugi')) {
                    $table->decimal('nominal_ganti_rugi', 18, 2)->nullable()->after('persentase_ganti_rugi');
                }
                if (!Schema::hasColumn('surat_teguran_disipliner', 'surat_ganti_rugi_id')) {
                    $table->unsignedBigInteger('surat_ganti_rugi_id')->nullable()->after('nominal_ganti_rugi');
                }
            });
        }

        if (!Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')) {
            Schema::create('surat_pernyataan_ganti_rugi_disipliner', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('karyawan_id');
                $table->string('nomor_surat', 100)->unique();
                $table->unsignedSmallInteger('tahun_nomor')->nullable();
                $table->unsignedInteger('urutan_nomor')->nullable();
                $table->unsignedBigInteger('surat_teguran_id')->nullable();
                $table->unsignedBigInteger('bak_investigasi_id')->nullable();
                $table->string('nomor_bak', 100)->nullable();
                $table->decimal('harga_dasar_barang', 18, 2)->nullable();
                $table->decimal('persentase_ganti_rugi', 8, 2)->nullable();
                $table->decimal('nominal_ganti_rugi', 18, 2)->nullable();
                $table->string('status', 40)->default('menunggu_kesanggupan');
                $table->string('sumber_pembayaran', 30)->nullable();
                $table->string('metode_pembayaran', 20)->nullable();
                $table->string('cara_bayar_penuh', 20)->nullable();
                $table->date('tanggal_bayar_penuh')->nullable();
                $table->unsignedInteger('tenor')->nullable();
                $table->string('bulan_mulai_pemotongan', 7)->nullable();
                $table->decimal('nominal_potongan', 18, 2)->nullable();
                $table->longText('tahapan_json')->nullable();
                $table->text('catatan_kesanggupan')->nullable();
                $table->unsignedBigInteger('denda_karyawan_id')->nullable();
                $table->string('file_qr', 100)->nullable();
                $table->string('nama_berkas', 255)->nullable();
                $table->text('file_path')->nullable();
                $table->unsignedBigInteger('file_size')->nullable();
                $table->string('created_by', 150)->nullable();
                $table->string('updated_by', 150)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();

                $table->index(['karyawan_id', 'status'], 'spgr_karyawan_status_idx');
                $table->index('surat_teguran_id', 'spgr_st_idx');
            });
        }

        if (Schema::hasTable('denda_karyawan')) {
            Schema::table('denda_karyawan', function (Blueprint $table) {
                if (!Schema::hasColumn('denda_karyawan', 'source_type')) {
                    $table->string('source_type', 40)->nullable()->after('keterangan');
                }
                if (!Schema::hasColumn('denda_karyawan', 'source_id')) {
                    $table->unsignedBigInteger('source_id')->nullable()->after('source_type');
                }
                if (!Schema::hasColumn('denda_karyawan', 'surat_ganti_rugi_id')) {
                    $table->unsignedBigInteger('surat_ganti_rugi_id')->nullable()->after('source_id');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('denda_karyawan')) {
            Schema::table('denda_karyawan', function (Blueprint $table) {
                foreach (['surat_ganti_rugi_id', 'source_id', 'source_type'] as $col) {
                    if (Schema::hasColumn('denda_karyawan', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        Schema::dropIfExists('surat_pernyataan_ganti_rugi_disipliner');

        if (Schema::hasTable('surat_teguran_disipliner')) {
            Schema::table('surat_teguran_disipliner', function (Blueprint $table) {
                foreach ([
                    'surat_ganti_rugi_id',
                    'nominal_ganti_rugi',
                    'persentase_ganti_rugi',
                    'harga_dasar_barang',
                    'sanksi_lainnya_text',
                    'jenis_sanksi',
                    'dengan_sanksi',
                ] as $col) {
                    if (Schema::hasColumn('surat_teguran_disipliner', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
}