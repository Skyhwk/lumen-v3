<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddAlamatKtpColumnsToMasterKaryawan extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('master_karyawan')) {
            return;
        }

        $columns = [
            'alamat_ktp' => function (Blueprint $table) {
                return $table->text('alamat_ktp')->nullable();
            },
            'provinsi_ktp' => function (Blueprint $table) {
                return $table->string('provinsi_ktp', 100)->nullable();
            },
            'kota_ktp' => function (Blueprint $table) {
                return $table->string('kota_ktp', 100)->nullable();
            },
            'kode_pos_ktp' => function (Blueprint $table) {
                return $table->string('kode_pos_ktp', 20)->nullable();
            },
        ];

        $missing = array_filter(array_keys($columns), function ($name) {
            return !Schema::hasColumn('master_karyawan', $name);
        });

        if (!$missing) {
            return;
        }

        Schema::table('master_karyawan', function (Blueprint $table) use ($columns, $missing) {
            $after = null;
            if (Schema::hasColumn('master_karyawan', 'alamat')) {
                $after = 'alamat';
            } elseif (Schema::hasColumn('master_karyawan', 'kode_pos')) {
                $after = 'kode_pos';
            }

            foreach ($columns as $name => $define) {
                if (in_array($name, $missing, true)) {
                    $column = $define($table);
                    if ($after) {
                        $column->after($after);
                    }
                }
                if (in_array($name, $missing, true) || Schema::hasColumn('master_karyawan', $name)) {
                    $after = $name;
                }
            }
        });
    }

    public function down()
    {
        // Non-destructive: kolom data karyawan tidak dihapus otomatis.
    }
}
