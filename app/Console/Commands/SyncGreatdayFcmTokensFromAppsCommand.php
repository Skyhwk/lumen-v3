<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class SyncGreatdayFcmTokensFromAppsCommand extends Command
{
    protected $signature = 'greatday:sync-fcm-tokens-from-apps {--apply : Tulis perubahan ke gd_fcm_token}';
    protected $description = 'Pratinjau atau sinkronkan token FCM dari apps pada DB_HOST_PROD';

    public function handle(): int
    {
        $host = env('DB_HOST_PROD');
        if (!$host) {
            $this->error('DB_HOST_PROD wajib diisi.');
            return 1;
        }

        $base = config('database.connections.' . config('database.default', 'mysql'));
        if (!is_array($base) || ($base['driver'] ?? null) !== 'mysql') {
            $this->error('Koneksi dasar harus MySQL.');
            return 1;
        }
        $base['host'] = $host;
        $base['port'] = env('DB_PORT_PROD', $base['port'] ?? 3306);
        $base['username'] = env('DB_USERNAME_PROD', $base['username'] ?? '');
        $base['password'] = env('DB_PASSWORD_PROD', $base['password'] ?? '');
        $base['database'] = 'intilab_produksi';
        $base['unix_socket'] = '';
        config(['database.connections.greatday_fcm_sync' => $base]);
        $apply = (bool) $this->option('apply');
        $counts = ['insert' => 0, 'update' => 0, 'same_or_newer' => 0, 'conflict' => 0];

        try {
            $db = DB::connection('greatday_fcm_sync');
            $source = $db->table('intilab_apps.fcm_token')->get()->groupBy('user_id');
            foreach ($source as $userId => $rows) {
                if ((int) $userId <= 0 || $rows->count() !== 1 || !$rows->first()->fcm_token) {
                    $counts['conflict']++;
                    continue;
                }
                $row = $rows->first();
                $action = $db->transaction(function () use ($db, $userId, $row, $apply) {
                    $query = $db->table('gd_fcm_token')->where('user_id', $userId);
                    if ($apply) $query->lockForUpdate();
                    $targets = $query->get();
                    if ($targets->count() > 1) return 'conflict';
                    $target = $targets->first();
                    $values = ['user_id' => $userId, 'fcm_token' => $row->fcm_token,
                        'created_at' => $row->created_at, 'updated_at' => $row->updated_at];
                    if (!$target) {
                        if ($apply) $db->table('gd_fcm_token')->insert($values);
                        return 'insert';
                    }
                    if ((string) $target->fcm_token === (string) $row->fcm_token) return 'same_or_newer';
                    if (!$row->updated_at || !$target->updated_at || $row->updated_at === $target->updated_at) return 'conflict';
                    if ($row->updated_at < $target->updated_at) return 'same_or_newer';
                    if ($apply) $db->table('gd_fcm_token')->where('id', $target->id)->update([
                        'fcm_token' => $row->fcm_token, 'updated_at' => $row->updated_at,
                    ]);
                    return 'update';
                });
                $counts[$action]++;
            }
        } catch (Throwable $e) {
            $this->error('Sinkronisasi gagal. Periksa koneksi dan skema; sebagian baris mungkin sudah tersinkron.');
            return 1;
        }

        $this->info(($apply ? 'APPLY' : 'PRATINJAU') . ' ' . json_encode($counts));
        $this->line('Konflik dilewati. Token produksi saja tetap dipertahankan.');
        return 0;
    }
}
