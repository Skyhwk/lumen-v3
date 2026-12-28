<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateMasterKategoriSkK3Table extends Migration
{
    private const SEED = [
        'Iklim Kerja',
        'Kebisingan',
        'Pencahayaan',
        'Getaran',
        'Frekuensi Radio dan Gelombang Mikro',
        'Radiasi Sinar UV',
        'Medan Magnit Statis',
        'Debu',
        'Gas',
        'Mikrobiologi Udara',
        'Ergonomi',
        'Psikologi',
        'Kualitas Udara Dalam Ruangan',
        'Penerapan Hygiene Sanitasi Area Kerja',
    ];

    public function up()
    {
        if (!Schema::hasTable('master_kategori_sk_k3')) {
            Schema::create('master_kategori_sk_k3', function (Blueprint $table) {
                $table->id();
                $table->string('nama_kategori', 255);
                $table->boolean('is_active')->default(1);
                $table->string('created_by', 255)->nullable();
                $table->dateTime('created_at')->nullable();
                $table->string('updated_by', 255)->nullable();
                $table->dateTime('updated_at')->nullable();
                $table->string('deleted_by', 255)->nullable();
                $table->dateTime('deleted_at')->nullable();

                $table->index('is_active');
                $table->index('nama_kategori');
            });
        }

        $this->seed();
    }

    public function down()
    {
        Schema::dropIfExists('master_kategori_sk_k3');
    }

    private function seed(): void
    {
        if (!Schema::hasTable('master_kategori_sk_k3')) {
            return;
        }

        $now = date('Y-m-d H:i:s');

        foreach (self::SEED as $nama) {
            $exists = DB::table('master_kategori_sk_k3')
                ->whereRaw('LOWER(nama_kategori) = ?', [mb_strtolower($nama)])
                ->where('is_active', 1)
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('master_kategori_sk_k3')->insert([
                'nama_kategori' => $nama,
                'is_active' => 1,
                'created_by' => 'migration',
                'created_at' => $now,
            ]);
        }
    }
}
