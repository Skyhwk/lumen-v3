<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PrepareGreatdayStageOneCommand extends Command
{
    protected $signature = 'greatday:prepare-stage-one {--apply : Tulis hanya baris tujuan yang belum ada}';
    protected $description = 'Siapkan akun, sesi aktif, menu dan permission tanpa menimpa data produksi';

    protected function syncLegacyData(): bool
    {
        return false;
    }

    protected function includeSupport(): bool
    {
        return true;
    }

    public function handle(): int
    {
        $apps = DB::connection(config('greatday.apps_connection', 'intilab_apps'));
        $prod = DB::connection(config('greatday.produksi_connection', 'mysql'));
        $apply = (bool) $this->option('apply');
        $sync = $this->syncLegacyData();
        if ($sync && $apply) {
            $prod->useWriteConnectionWhenReading();
        }
        $updated = 0;
        $sessionConflicts = 0;
        $lockName = null;
        $locked = false;
        $counts = ['gd_user' => 0, 'gd_user_token' => 0, 'gd_menu' => 0, 'gd_permission' => 0, 'gd_fcm_token' => 0,
            'gd_temporary_register' => 0, 'gd_temporary_forgot' => 0, 'gd_one_time_password' => 0];
        if (!$this->includeSupport()) {
            unset($counts['gd_temporary_register'], $counts['gd_temporary_forgot'], $counts['gd_one_time_password']);
        }

        $insertMissing = function ($table, $key, $payload, $compare) use ($prod, $apply, $sync, &$counts, &$updated, &$sessionConflicts) {
            $existing = $prod->table($table)->where($key)->get();
            if ($existing->count() > 1) {
                throw new RuntimeException("Duplikat pada {$table}");
            }
            if ($existing->isNotEmpty()) {
                $row = $existing->first();
                $changes = [];
                foreach ($compare as $field) {
                    $same = $field === 'access'
                        ? json_decode($row->$field, true) == json_decode($payload[$field], true)
                        : (string) ($row->$field ?? '') === (string) ($payload[$field] ?? '');
                    if (!$same) {
                        $changes[$field] = $payload[$field];
                    }
                }
                if ($changes) {
                    if ($sync && in_array($table, ['gd_user', 'gd_menu', 'gd_permission', 'gd_fcm_token'], true)) {
                        $updated++;
                        if ($apply) {
                            $prod->table($table)->where($key)->update($changes);
                        }
                    } elseif ($sync && $table === 'gd_user_token') {
                        // Sesi yang berbeda harus login ulang, jangan diaktifkan kembali.
                        $sessionConflicts++;
                        if ($apply) {
                            $prod->table($table)->where($key)->update(['is_logged_in' => false, 'is_expired' => true]);
                        }
                    } else {
                        throw new RuntimeException("Data berbeda pada {$table}; perlu rekonsiliasi manual");
                    }
                }
                return;
            }
            if (isset($payload['id']) && $prod->table($table)->where('id', $payload['id'])->exists()) {
                throw new RuntimeException("Benturan ID pada {$table}");
            }
            $counts[$table]++;
            if ($apply) {
                $prod->table($table)->insert($payload);
            }
        };

        try {
            if ($sync) {
                if (config('greatday.use_produksi_gd_auth', false)) {
                    $this->info('Dilewati. ENV lama menunjukkan auth sudah memakai produksi.');
                    return 0;
                }
                if ($apps->getDatabaseName() === $prod->getDatabaseName()) {
                    throw new RuntimeException('Migrasi ditolak: database sumber dan tujuan sama.');
                }
                if (!$prod->getSchemaBuilder()->hasTable('gd_migration_map')) {
                    throw new RuntimeException('Tabel gd_migration_map belum tersedia.');
                }
                $marker = ['old_connection' => 'greatday_stage_one', 'old_table' => 'sync', 'old_id' => 1];
                if ($apply) {
                    $lockName = 'gd_stage_one_' . substr(sha1($prod->getDatabaseName()), 0, 32);
                    $locked = (int) $prod->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName], false)->acquired === 1;
                    if (!$locked) {
                        throw new RuntimeException('Sinkronisasi tahap 1 sedang berjalan.');
                    }
                }
                if ($prod->table('gd_migration_map')->where($marker)->exists()) {
                    $this->info('Sudah pernah sinkron. Tidak ada data yang diubah.');
                    return 0;
                }
                foreach (array_keys($counts) as $table) {
                    if (!$prod->getSchemaBuilder()->hasTable($table)) {
                        throw new RuntimeException("Tabel {$table} belum tersedia. Siapkan skema terlebih dahulu.");
                    }
                }
                if (!$prod->getSchemaBuilder()->hasTable('gd_request_log')) {
                    throw new RuntimeException('Tabel gd_request_log belum tersedia. Siapkan skema terlebih dahulu.');
                }
                foreach (['users' => 'user_id', 'permission' => 'userId', 'user_token' => 'token', 'fcm_token' => 'fcm_token'] as $table => $key) {
                    if ($apps->table($table)->select($key)->whereNotNull($key)
                        ->groupBy($key)->havingRaw('COUNT(*) > 1')->first()) {
                        throw new RuntimeException("Sumber {$table} memiliki key ganda. Rekonsiliasi sebelum sinkronisasi.");
                    }
                }
                $this->line('Sumber: ' . $apps->getDatabaseName() . ' | Tujuan: ' . $prod->getDatabaseName());
            }
            if ($apply) {
                $prod->beginTransaction();
            }
            foreach ($apps->table('users')->cursor() as $row) {
                $payload = [
                    'id' => $row->user_id, 'karyawan_id' => $row->user_id,
                    'username' => $row->username, 'email' => $row->email,
                    'password' => $row->password, 'is_active' => $row->is_active,
                    'created_by' => $row->created_by, 'created_at' => $row->created_at,
                    'updated_by' => $row->updated_by, 'updated_at' => $row->updated_at,
                    'deleted_by' => $row->deleted_by, 'deleted_at' => $row->deleted_at,
                ];
                $insertMissing('gd_user', ['karyawan_id' => $row->user_id], $payload,
                    ['username', 'email', 'password', 'is_active']);
            }
            foreach ($apps->table('user_token')->where('is_logged_in', true)->where('is_expired', false)->cursor() as $row) {
                $payload = [
                    'karyawan_id' => $row->user_id, 'token' => $row->token,
                    'create_date' => $row->create_date, 'expired' => $row->expired,
                    'is_logged_in' => $row->is_logged_in, 'is_expired' => $row->is_expired,
                    'type' => $row->type, 'is_impersonate' => $row->is_impersonate,
                    'impersonator_karyawan_id' => $row->impersonator_karyawan_id,
                ];
                $insertMissing('gd_user_token', ['token' => $row->token], $payload,
                    ['karyawan_id', 'is_logged_in', 'is_expired', 'is_impersonate', 'impersonator_karyawan_id']);
            }
            if ($sync) {
                foreach ($prod->table('gd_user_token')->where('is_logged_in', true)->where('is_expired', false)->cursor() as $row) {
                    if (!$apps->table('user_token')->where('token', $row->token)
                        ->where('is_logged_in', true)->where('is_expired', false)->exists()) {
                        $sessionConflicts++;
                        if ($apply) {
                            $prod->table('gd_user_token')->where('id', $row->id)
                                ->update(['is_logged_in' => false, 'is_expired' => true]);
                        }
                    }
                }
            }
            foreach ($apps->table('menu')->cursor() as $row) {
                $payload = (array) $row;
                $insertMissing('gd_menu', ['id' => $row->id], $payload,
                    ['name', 'group', 'groupIcon', 'path', 'icon', 'theme', 'is_active']);
            }
            foreach ($apps->table('permission')->cursor() as $row) {
                $insertMissing('gd_permission', ['userId' => $row->userId], (array) $row, ['access']);
            }
            foreach ($apps->table('fcm_token')->cursor() as $row) {
                $payload = (array) $row;
                unset($payload['id']);
                $insertMissing('gd_fcm_token', ['fcm_token' => $row->fcm_token], $payload, ['user_id']);
            }
            if ($this->includeSupport()) {
                foreach (['temporary_register', 'temporary_forgot'] as $table) {
                    foreach ($apps->table($table)->where('is_used', false)->where('expired_at', '>', \Carbon\Carbon::now())->cursor() as $row) {
                        $payload = (array) $row;
                        unset($payload['id']);
                        $insertMissing('gd_' . $table, ['token' => $row->token], $payload,
                            ['user_id', 'email', 'expired_at', 'is_used']);
                    }
                }
                foreach ($apps->table('one_time_password')->where('is_expired', false)
                    ->where('created_at', '>=', \Carbon\Carbon::now()->subMinutes(60))->cursor() as $row) {
                    $insertMissing('gd_one_time_password', ['id' => $row->id], (array) $row,
                        ['user_id', 'password', 'is_expired', 'created_at']);
                }
            }
            if ($sync) {
                foreach (['gd_user' => 'karyawan_id', 'gd_permission' => 'userId', 'gd_menu' => 'id'] as $table => $key) {
                        foreach ($prod->table($table)->cursor() as $row) {
                            if ($table === 'gd_user' && !(bool) $row->is_active) {
                                continue;
                            }
                            $source = ['gd_user' => 'users', 'gd_permission' => 'permission', 'gd_menu' => 'menu'][$table];
                            $sourceKey = $table === 'gd_user' ? 'user_id' : $key;
                            if (!$apps->table($source)->where($sourceKey, $row->$key)->exists()) {
                                throw new RuntimeException("Ada data tambahan pada {$table} yang perlu direkonsiliasi sebelum sinkronisasi.");
                            }
                        }
                }
            }
            if ($apply) {
                if ($sync) {
                    $prod->table('gd_migration_map')->insert($marker + [
                        'new_table' => 'gd_stage_one_sync', 'new_id' => 1, 'migrated_at' => \Carbon\Carbon::now(),
                    ]);
                }
                $prod->commit();
            }
        } catch (\Throwable $e) {
            if ($apply && $prod->transactionLevel() > 0) {
                $prod->rollBack();
            }
            $this->error($e instanceof RuntimeException && !($e instanceof \Illuminate\Database\QueryException)
                ? $e->getMessage() : 'Persiapan gagal. Periksa skema dan koneksi.');
            return 1;
        } finally {
            if ($locked) {
                $prod->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName], false);
            }
        }

        foreach ($counts as $table => $count) {
            $this->line("{$table}: {$count} " . ($apply ? 'ditambahkan' : 'akan ditambahkan'));
        }
        if ($sync) {
            $this->line('Baris akun/menu/permission ' . ($apply ? 'diperbarui' : 'akan diperbarui') . ": {$updated}");
            if ($sessionConflicts > 0) {
                $this->warn("{$sessionConflicts} sesi berbeda " . ($apply ? 'dicabut' : 'akan dicabut') . '. Pengguna perlu login ulang.');
            }
        }
        $this->info($apply ? 'Persiapan selesai. Jalankan verifikasi sebelum cutover.' : 'Dry run selesai. Tidak ada data ditulis.');
        return 0;
    }
}
