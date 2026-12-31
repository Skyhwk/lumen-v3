<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class VerifyGreatdayStageOneCommand extends Command
{
    protected $signature = 'greatday:verify-stage-one';
    protected $description = 'Periksa kesetaraan akun, sesi aktif, menu dan permission Greatday tanpa menulis data';

    public function handle(): int
    {
        $apps = DB::connection(config('greatday.apps_connection', 'intilab_apps'));
        $prod = DB::connection(config('greatday.produksi_connection', 'mysql'));
        $issues = ['akun' => 0, 'sesi' => 0, 'menu' => 0, 'permission' => 0, 'FCM' => 0, 'token pendukung' => 0];

        try {
            $synced = $prod->table('gd_migration_map')->where([
                'old_connection' => 'greatday_stage_one', 'old_table' => 'sync', 'old_id' => 1,
            ])->exists();
            foreach (['gd_temporary_register', 'gd_temporary_forgot', 'gd_one_time_password'] as $table) {
                if (!$prod->getSchemaBuilder()->hasTable($table)) {
                    $this->error("Tabel {$table} belum tersedia. Siapkan migration sebelum verifikasi lengkap.");
                    return 1;
                }
            }
            foreach ($apps->table('users')->cursor() as $row) {
                $matches = $prod->table('gd_user')->where('karyawan_id', $row->user_id)->get();
                if ($matches->count() !== 1) {
                    $issues['akun']++;
                    continue;
                }
                $target = $matches->first();
                if ($row->username !== $target->username || $row->email !== $target->email
                    || (bool) $row->is_active !== (bool) $target->is_active
                    || !hash_equals((string) $row->password, (string) $target->password)) {
                    $issues['akun']++;
                }
            }

            foreach ($apps->table('user_token')->where('is_logged_in', true)->where('is_expired', false)->cursor() as $row) {
                $target = $prod->table('gd_user_token')->where('token', $row->token)->first();
                if ($synced && $target && (!(bool) $target->is_logged_in || (bool) $target->is_expired)) {
                    continue;
                }
                if (!$target || (int) $target->karyawan_id !== (int) $row->user_id
                    || !(bool) $target->is_logged_in || (bool) $target->is_expired
                    || (bool) $target->is_impersonate !== (bool) $row->is_impersonate
                    || (int) $target->impersonator_karyawan_id !== (int) $row->impersonator_karyawan_id) {
                    $issues['sesi']++;
                }
            }

            foreach ($apps->table('menu')->cursor() as $row) {
                $target = $prod->table('gd_menu')->where('id', $row->id)->first();
                foreach (['name', 'group', 'groupIcon', 'path', 'icon', 'theme', 'is_active'] as $field) {
                    if (!$target || (string) $row->$field !== (string) $target->$field) {
                        $issues['menu']++;
                        break;
                    }
                }
            }

            foreach ($apps->table('permission')->cursor() as $row) {
                $matches = $prod->table('gd_permission')->where('userId', $row->userId)->get();
                if ($matches->count() !== 1 || json_decode($row->access, true) != json_decode($matches->first()->access, true)) {
                    $issues['permission']++;
                }
            }
            foreach ($apps->table('fcm_token')->cursor() as $row) {
                $target = $prod->table('gd_fcm_token')->where('fcm_token', $row->fcm_token)->get();
                if ($target->count() !== 1 || (int) $target->first()->user_id !== (int) $row->user_id) {
                    $issues['FCM']++;
                }
            }
            foreach ($prod->table('gd_user')->where('is_active', true)->cursor() as $row) {
                if (!$apps->table('users')->where('user_id', $row->karyawan_id)->where('is_active', true)->exists()) {
                    $issues['akun']++;
                }
            }
            foreach ($prod->table('gd_user_token')->where('is_logged_in', true)->where('is_expired', false)->cursor() as $row) {
                if (!$apps->table('user_token')->where('token', $row->token)
                    ->where('is_logged_in', true)->where('is_expired', false)->exists()) {
                    $issues['sesi']++;
                }
            }
            foreach ($prod->table('gd_menu')->cursor() as $row) {
                if (!$apps->table('menu')->where('id', $row->id)->exists()) {
                    $issues['menu']++;
                }
            }
            foreach ($prod->table('gd_permission')->cursor() as $row) {
                if (!$apps->table('permission')->where('userId', $row->userId)->exists()) {
                    $issues['permission']++;
                }
            }
            foreach (['temporary_register', 'temporary_forgot'] as $table) {
                foreach ($apps->table($table)->where('is_used', false)->where('expired_at', '>', \Carbon\Carbon::now())->cursor() as $row) {
                    $target = $prod->table('gd_' . $table)->where('token', $row->token)->first();
                    if (!$target || (int) $target->user_id !== (int) $row->user_id || (bool) $target->is_used) {
                        $issues['token pendukung']++;
                    }
                }
            }
            foreach ($apps->table('one_time_password')->where('is_expired', false)
                ->where('created_at', '>=', \Carbon\Carbon::now()->subMinutes(60))->cursor() as $row) {
                $target = $prod->table('gd_one_time_password')->where('id', $row->id)->first();
                if (!$target || (int) $target->user_id !== (int) $row->user_id
                    || (string) $target->password !== (string) $row->password || (bool) $target->is_expired) {
                    $issues['token pendukung']++;
                }
            }
        } catch (\Throwable $e) {
            $this->error('Pemeriksaan gagal. Periksa koneksi dan keberadaan tabel Greatday.');
            return 1;
        }

        foreach ($issues as $area => $count) {
            $this->line("{$area}: {$count} baris berbeda atau tidak ditemukan");
        }

        $this->line('Periksa juga token registrasi/reset dan OTP yang masih berlaku sebelum cutover.');
        return array_sum($issues) === 0 ? 0 : 1;
    }
}
