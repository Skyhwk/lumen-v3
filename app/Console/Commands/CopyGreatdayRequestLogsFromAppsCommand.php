<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class CopyGreatdayRequestLogsFromAppsCommand extends Command
{
    protected $signature = 'greatday:copy-request-logs-from-apps {--apply : Salin log yang belum ada}';
    protected $description = 'Salin request log dari apps tanpa menimpa log produksi';

    public function handle(): int
    {
        $host = env('DB_HOST_PROD');
        $base = config('database.connections.' . config('database.default', 'mysql'));
        if (!$host || !is_array($base) || ($base['driver'] ?? null) !== 'mysql') {
            $this->error('DB_HOST_PROD dan koneksi dasar MySQL wajib tersedia.');
            return 1;
        }
        $base['host'] = $host;
        $base['port'] = env('DB_PORT_PROD', $base['port'] ?? 3306);
        $base['username'] = env('DB_USERNAME_PROD', $base['username'] ?? '');
        $base['password'] = env('DB_PASSWORD_PROD', $base['password'] ?? '');
        $base['database'] = 'intilab_produksi';
        $base['unix_socket'] = '';
        config(['database.connections.greatday_log_copy' => $base]);
        $apply = (bool) $this->option('apply');
        $counts = ['missing' => 0, 'same' => 0, 'conflict' => 0];
        $columns = ['id', 'name_req', 'date_req', 'data_req', 'user_agent', 'result', 'path_info', 'ip', 'platform'];
        try {
            $db = DB::connection('greatday_log_copy');
            $db->table('intilab_apps.request_log')->select($columns)->orderBy('id')->chunk(500,
                function ($rows) use ($db, $apply, $columns, &$counts) {
                    foreach ($rows as $row) {
                        $target = $db->table('gd_request_log')->where('id', $row->id)->first($columns);
                        if (!$target) {
                            if ($apply) $db->table('gd_request_log')->insert((array) $row);
                            $counts['missing']++;
                        } else {
                            $same = true;
                            foreach ($columns as $column) {
                                if ($row->$column !== $target->$column) { $same = false; break; }
                            }
                            $counts[$same ? 'same' : 'conflict']++;
                        }
                    }
                });
        } catch (Throwable $e) {
            $this->error('Gagal membaca/menyalin log. Periksa skema dan koneksi; sebagian baris mungkin sudah disalin.');
            return 1;
        }
        $this->info(($apply ? 'APPLY' : 'PRATINJAU') . ' ' . json_encode($counts));
        $this->line('ID yang bentrok dilewati. Isi log tidak ditampilkan.');
        return 0;
    }
}
