<?php

namespace App\Console\Commands;

use App\Models\HasilAnalisaAir;
use App\Models\Parameter;
use App\Models\TemplateStp;
use App\Models\WsValueAir;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

class MigrateHasilAnalisaAirCommand extends Command
{
    protected $signature = 'ws:migrate-hasil-analisa-air
                            {type : colorimetri|gravimetri|titrimetri}
                            {--python : Jalankan worker CLI python-service-isl}
                            {--batch-size=1000 : Jumlah baris per transaksi Python (1-5000)}
                            {--dry-run : Simulasi tanpa insert}
                            {--limit= : Batas jumlah insert}';

    protected $description = 'Migrasi data analisa air dari header lama + ws_value_air ke hasil_analisa_air';

    /** @var array<int, int|null> */
    private array $stpCategoryCache = [];

    /** @var array<string, int|null> */
    private array $parameterIdCache = [];

    private const WORKSHEET_FIELDS = [
        'is_approved', 'is_total', 'is_retest', 'notes_reject', 'rejected_by',
        'rejected_at', 'notes_reject_retest', 'deleted_by', 'deleted_at',
    ];

    /**
     * @return array<string, array{table: string, ws_fk: string, input_fields: list<string>}>
     */
    private function typeConfigs(): array
    {
        return [
            'colorimetri' => [
                'table' => 'colorimetri',
                'ws_fk' => 'id_colorimetri',
                'input_fields' => ['hp', 'fp', 'note'],
            ],
            'titrimetri' => [
                'table' => 'titrimetri',
                'ws_fk' => 'id_titrimetri',
                'input_fields' => [
                    'konsentrasi_titan', 'vts', 'vtb', 'vs', 'fp', 'metode',
                    'do_sampel5', 'do_sampel0', 'do_blanko5', 'do_blanko0',
                    'vmb', 'vms', 'konsentrasi_standar', 'v_edta_a', 'v_edta_b',
                    'm_edta', 'vcu', 'note',
                ],
            ],
            'gravimetri' => [
                'table' => 'gravimetri',
                'ws_fk' => 'id_gravimetri',
                'input_fields' => ['bk_1', 'bk_2', 'bki_1', 'bki_2', 'vs', 'fp', 'note'],
            ],
        ];
    }

    public function handle(): int
    {
        $type = strtolower(trim((string) $this->argument('type')));
        $dryRun = (bool) $this->option('dry-run');
        $limit = $this->option('limit');
        if (($this->input->hasParameterOption('--limit') || $limit !== null)
            && !filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            $this->error('--limit harus berupa bilangan bulat positif.');
            return 1;
        }
        $limit = $limit === null ? null : (int) $limit;

        $configs = $this->typeConfigs();
        if (!isset($configs[$type])) {
            $this->error('Type harus salah satu: ' . implode(', ', array_keys($configs)));

            return 1;
        }

        if ($this->option('python')) {
            return $this->runPython($type, $dryRun, $limit);
        }

        if ($dryRun) {
            return $this->runPhp($type, $configs[$type], true, $limit);
        }

        $lock = DB::selectOne("SELECT SHA1(CONCAT(DATABASE(), ':hasil_analisa_air:', ?)) AS lock_name", [$type])->lock_name;
        if ((int) DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lock])->acquired !== 1) {
            $this->error('Migrasi untuk metode ini sedang berjalan.');
            return 1;
        }
        try {
            return $this->runPhp($type, $configs[$type], false, $limit);
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private function runPython(string $type, bool $dryRun, ?int $limit): int
    {
        $root = env('PYTHON_SERVICE_ISL_PATH', dirname(base_path()) . '/python-service-isl');
        $bin = env('PYTHON_SERVICE_ISL_BIN', $root . (PHP_OS_FAMILY === 'Windows'
            ? '/venv/Scripts/python.exe' : '/venv/bin/python'));
        $worker = $root . '/services/migrate_hasil_analisa_air.py';
        if (!is_file($worker) || !is_file($bin)) {
            $this->error('Worker atau interpreter tidak ditemukan. Periksa PYTHON_SERVICE_ISL_PATH dan PYTHON_SERVICE_ISL_BIN.');
            return 1;
        }
        $db = config('database.connections.' . config('database.default'));
        if (($db['driver'] ?? null) !== 'mysql' || !empty($db['prefix'])) {
            $this->error('Worker membutuhkan koneksi MySQL tanpa prefix.');
            return 1;
        }
        $args = [$bin, $worker, $type, '--config-stdin', '--batch-size=' . $this->option('batch-size')];
        if ($dryRun) {
            $args[] = '--dry-run';
        }
        if ($limit !== null) {
            $args[] = '--limit=' . $limit;
        }
        // Never put database credentials in process arguments or console output.
        $input = json_encode([
            'DB_HOST' => $db['host'],
            'DB_PORT' => $db['port'],
            'DB_DATABASE' => $db['database'],
            'DB_USERNAME' => $db['username'],
            'DB_PASSWORD' => $db['password'],
            'DB_SOCKET' => $db['unix_socket'] ?? null,
            'DB_TIMEZONE' => $db['timezone'] ?? null,
        ], JSON_THROW_ON_ERROR);
        $process = new Process($args, $root, null, $input, null);
        return $process->run(function ($stream, $buffer) {
            $this->output->write($buffer, false, \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
        });
    }

    private function runPhp(string $type, array $config, bool $dryRun, ?int $limit): int
    {
        if (!DB::getSchemaBuilder()->hasTable('hasil_analisa_air')) {
            $this->error('Tabel hasil_analisa_air tidak ada.');

            return 1;
        }

        if (!DB::getSchemaBuilder()->hasTable($config['table'])) {
            $this->error("Tabel {$config['table']} tidak ada.");

            return 1;
        }

        $commandStartedAt = microtime(true);
        $this->line('Memory limit runtime: ' . ini_get('memory_limit'));

        $planStartedAt = microtime(true);
        $existingSourceIds = $this->loadExistingSourceIds($type);
        $stats = [
            'planned' => 0,
            'inserted' => 0,
            'skipped_exists' => 0,
            'skipped_no_ws' => 0,
            'skipped_sample_dup' => 0,
            'skipped_limit' => 0,
        ];

        $plan = $this->buildMigrationPlan($config['table'], $stats);
        $planDuration = microtime(true) - $planStartedAt;

        if ($plan['total_active'] === 0) {
            $this->info("Tidak ada header {$type} aktif.");
            $this->info('Durasi: ' . $this->formatDuration(microtime(true) - $commandStartedAt));

            return 0;
        }

        $this->info(sprintf(
            'Estimasi ~%d baris diproses (dari %d header aktif). Dry-run: %s',
            $plan['processable_estimate'],
            $plan['total_active'],
            $dryRun ? 'ya' : 'tidak'
        ));

        $insertedCount = 0;
        $migrateStartedAt = microtime(true);
        $worksheetFields = array_intersect(
            self::WORKSHEET_FIELDS,
            DB::getSchemaBuilder()->getColumnListing($config['table']),
            DB::getSchemaBuilder()->getColumnListing('hasil_analisa_air')
        );
        $headerColumns = $this->headerSelectColumns(array_merge($config['input_fields'], $worksheetFields));

        DB::table($config['table'])
            ->select(['id', 'no_sampel', 'parameter', 'jenis_pengujian'])
            ->whereIn('template_stp', DB::table('template_stp')->select('id')->where('category_id', 1))
            ->where('is_active', true)
            ->orderBy('id')
            ->chunk(200, function ($rows) use (
                $type,
                $config,
                $plan,
                $headerColumns,
                $worksheetFields,
                $dryRun,
                $limit,
                &$existingSourceIds,
                &$stats,
                &$insertedCount
            ) {
                if ($limit !== null && $insertedCount >= $limit) {
                    return false;
                }

                $batch = [];

                foreach ($rows as $row) {
                    $id = (int) $row->id;
                    $jenis = $this->normalizeJenis($row->jenis_pengujian);
                    $key = $this->sampleGroupKeyFromParts($row->no_sampel, $row->parameter);
                    $percobaanKe = 1;

                    if ($jenis === 'sample') {
                        if (($plan['sample_best'][$key] ?? null) !== $id) {
                            continue;
                        }
                    } elseif ($jenis === 'retest') {
                        if (!isset($plan['retest_percobaan'][$id])) {
                            continue;
                        }
                        $percobaanKe = $plan['retest_percobaan'][$id];
                    }

                    $batch[$id] = ['id' => $id, 'percobaan_ke' => $percobaanKe];
                }

                if ($batch === []) {
                    return;
                }

                $ids = array_keys($batch);
                $headers = DB::table($config['table'])
                    ->select($headerColumns)
                    ->whereIn('id', $ids)
                    ->get()
                    ->keyBy('id');
                $wsByHeader = $this->loadWsValueMap($ids, $config['ws_fk']);

                foreach ($batch as $item) {
                    if ($limit !== null && $insertedCount >= $limit) {
                        $stats['skipped_limit']++;
                        return false;
                    }

                    $headerId = $item['id'];
                    $percobaanKe = $item['percobaan_ke'];

                    if (isset($existingSourceIds[$headerId])) {
                        $stats['skipped_exists']++;
                        continue;
                    }

                    $header = $headers->get($headerId);
                    if (!$header) {
                        continue;
                    }

                    $ws = $wsByHeader[$headerId] ?? null;
                    if (!$ws) {
                        $stats['skipped_no_ws']++;
                        $this->warn("Lewati {$type} #{$headerId}: ws_value_air tidak ditemukan.");

                        continue;
                    }

                    $payload = $this->buildRowPayload($type, $config['input_fields'], $header, $ws, $percobaanKe);
                    foreach ($worksheetFields as $field) {
                        $payload[$field] = in_array($field, ['is_approved', 'is_total', 'is_retest'], true)
                            ? (int) ($header->{$field} ?? 0) : $header->{$field};
                    }

                    if ($dryRun) {
                        $this->line(sprintf(
                            '[dry-run] %s #%d → %s / %s / %s%s',
                            $type,
                            $headerId,
                            $payload['no_sampel'],
                            $payload['nama_parameter'],
                            $payload['jenis_pengujian'],
                            $percobaanKe !== null ? " / percobaan {$percobaanKe}" : ''
                        ));
                    } else {
                        HasilAnalisaAir::create($payload);
                        $existingSourceIds[$headerId] = true;
                    }

                    $insertedCount++;
                    $stats['planned']++;
                    if (!$dryRun) {
                        $stats['inserted']++;
                    }
                }
            });

        $migrateDuration = microtime(true) - $migrateStartedAt;
        $totalDuration = microtime(true) - $commandStartedAt;

        $this->table(
            ['Metrik', 'Jumlah'],
            collect($stats)->map(function ($v, $k) {
                return [$k, $v];
            })->values()->all()
        );

        $this->info(sprintf(
            'Durasi: total %s | rencana %s | migrasi %s',
            $this->formatDuration($totalDuration),
            $this->formatDuration($planDuration),
            $this->formatDuration($migrateDuration)
        ));

        return 0;
    }

    /**
     * @param  list<string>  $inputFields
     * @return list<string>
     */
    private function headerSelectColumns(array $inputFields): array
    {
        return array_values(array_unique(array_merge(
            [
                'id', 'no_sampel', 'parameter', 'template_stp', 'jenis_pengujian',
                'is_approved', 'approved_by', 'approved_at', 'is_active',
                'created_by', 'created_at',
            ],
            $inputFields
        )));
    }

    /**
     * @return array<int, bool>
     */
    private function loadExistingSourceIds(string $sourceTable): array
    {
        $map = [];

        DB::table('hasil_analisa_air')
            ->selectRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(input_analis, '$.source_id')) AS UNSIGNED) AS source_id")
            ->whereRaw('JSON_UNQUOTE(JSON_EXTRACT(input_analis, \'$.source_table\')) = ?', [$sourceTable])
            ->whereNotNull('input_analis')
            ->orderBy('id')
            ->chunk(2000, function ($rows) use (&$map) {
                foreach ($rows as $row) {
                    if (!empty($row->source_id)) {
                        $map[(int) $row->source_id] = true;
                    }
                }
            });

        return $map;
    }

    /**
     * @param  array<string, int>  $stats
     * @return array{
     *     sample_best: array<string, int>,
     *     retest_percobaan: array<int, int>,
     *     total_active: int,
     *     processable_estimate: int
     * }
     */
    private function buildMigrationPlan(string $table, array &$stats): array
    {
        $sampleBest = [];
        $sampleBestMeta = [];
        $sampleRowCountByKey = [];
        $retestBuckets = [];
        $otherCount = 0;
        $totalActive = 0;

        DB::table($table)
            ->select(['id', 'no_sampel', 'parameter', 'jenis_pengujian', 'lhps', 'created_at'])
            ->whereIn('template_stp', DB::table('template_stp')->select('id')->where('category_id', 1))
            ->where('is_active', true)
            ->orderBy('id')
            ->chunk(2000, function ($rows) use (
                &$sampleBest,
                &$sampleBestMeta,
                &$sampleRowCountByKey,
                &$retestBuckets,
                &$otherCount,
                &$totalActive
            ) {
                foreach ($rows as $row) {
                    $totalActive++;
                    $jenis = $this->normalizeJenis($row->jenis_pengujian);
                    $key = $this->sampleGroupKeyFromParts($row->no_sampel, $row->parameter);
                    $id = (int) $row->id;
                    $lhps = (int) ($row->lhps ?? 0);

                    if ($jenis === 'sample') {
                        $sampleRowCountByKey[$key] = ($sampleRowCountByKey[$key] ?? 0) + 1;
                        $candidate = ['id' => $id, 'lhps' => $lhps];
                        if (
                            !isset($sampleBestMeta[$key])
                            || $this->isBetterSampleCandidate($candidate, $sampleBestMeta[$key])
                        ) {
                            $sampleBestMeta[$key] = $candidate;
                            $sampleBest[$key] = $id;
                        }

                        continue;
                    }

                    if ($jenis === 'retest') {
                        $retestBuckets[$key][] = [
                            'id' => $id,
                            'created_at' => $row->created_at,
                        ];

                        continue;
                    }

                    $otherCount++;
                }
            });

        $stats['skipped_sample_dup'] = 0;
        foreach ($sampleRowCountByKey as $count) {
            $stats['skipped_sample_dup'] += max(0, $count - 1);
        }

        $retestPercobaan = [];
        foreach ($retestBuckets as $items) {
            usort($items, function (array $a, array $b) {
                $cmp = strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? ''));
                if ($cmp !== 0) {
                    return $cmp;
                }

                return $a['id'] <=> $b['id'];
            });
            $ke = 1;
            foreach ($items as $item) {
                $retestPercobaan[$item['id']] = $ke++;
            }
        }

        return [
            'sample_best' => $sampleBest,
            'retest_percobaan' => $retestPercobaan,
            'total_active' => $totalActive,
            'processable_estimate' => count($sampleBest) + count($retestPercobaan) + $otherCount,
        ];
    }

    /**
     * @param  list<int>  $headerIds
     * @return array<int, WsValueAir>
     */
    private function loadWsValueMap(array $headerIds, string $wsFk): array
    {
        $map = [];

        foreach (array_chunk($headerIds, 100) as $idChunk) {
            $rows = WsValueAir::query()
                ->whereIn($wsFk, $idChunk)
                ->orderBy('id')
                ->get();

            foreach ($rows as $ws) {
                $headerId = (int) $ws->{$wsFk};
                if (!isset($map[$headerId])) {
                    $map[$headerId] = $ws;
                    continue;
                }
                $existing = $map[$headerId];
                if (!(bool) $existing->is_active && (bool) $ws->is_active) {
                    $map[$headerId] = $ws;
                }
            }
        }

        return $map;
    }

    /**
     * @param  array{id: int, lhps: int}  $candidate
     * @param  array{id: int, lhps: int}  $current
     */
    private function isBetterSampleCandidate(array $candidate, array $current): bool
    {
        if ($candidate['lhps'] !== $current['lhps']) {
            return $candidate['lhps'] > $current['lhps'];
        }

        return $candidate['id'] > $current['id'];
    }

    private function sampleGroupKeyFromParts($noSampel, $parameter): string
    {
        return trim((string) $noSampel) . '|' . trim((string) $parameter);
    }

    private function normalizeJenis(?string $jenis): string
    {
        return strtolower(trim((string) $jenis));
    }

    /**
     * @param  list<string>  $inputFields
     * @return array<string, mixed>
     */
    private function buildInputAnalis(string $type, object $header, array $inputFields): array
    {
        $input = ['source_table' => $type, 'source_id' => (int) $header->id];
        foreach ($inputFields as $field) {
            $value = $header->{$field} ?? null;
            if ($value === null) {
                continue;
            }
            if (is_string($value) && trim($value) === '') {
                continue;
            }
            $input[$field] = $value;
        }

        return $input;
    }

    /**
     * @param  list<string>  $inputFields
     * @return array<string, mixed>
     */
    private function buildRowPayload(
        string $type,
        array $inputFields,
        object $header,
        WsValueAir $ws,
        ?int $percobaanKe
    ): array {
        $idParameter = $this->resolveParameterId($header->parameter, $header->template_stp);
        $isApproved = (int) ($header->is_approved ?? 0) === 1;

        return [
            'id_data_kode_analisa' => null,
            'no_sampel' => $header->no_sampel,
            'id_parameter' => $idParameter,
            'nama_parameter' => $header->parameter,
            'id_stp' => $header->template_stp,
            'jenis_pengujian' => $header->jenis_pengujian,
            'percobaan_ke' => $percobaanKe,
            'input_analis' => $this->buildInputAnalis($type, $header, $inputFields),
            'hasil_analisa' => $ws->hasil !== null ? (string) $ws->hasil : null,
            'approved_atasan_by' => $isApproved ? $header->approved_by : null,
            'approved_atasan_at' => $isApproved ? $header->approved_at : null,
            'approved_tc_by' => null,
            'approved_tc_at' => null,
            'is_active' => (bool) $header->is_active && (bool) $ws->is_active,
            'created_by' => $header->created_by,
            'created_at' => $header->created_at,
            'updated_by' => null,
            'updated_at' => null,
        ];
    }

    private function resolveParameterId(?string $namaLab, $templateStpId): ?int
    {
        $namaLab = trim((string) $namaLab);
        if ($namaLab === '') {
            return null;
        }

        $categoryId = $this->resolveStpCategoryId($templateStpId);
        $cacheKey = $namaLab . '|' . ($categoryId ?? 'null');
        if (array_key_exists($cacheKey, $this->parameterIdCache)) {
            return $this->parameterIdCache[$cacheKey];
        }

        $query = Parameter::query()
            ->where('nama_lab', $namaLab)
            ->where('is_active', true);

        if ($categoryId !== null) {
            $query->where('id_kategori', $categoryId);
        }

        $id = $query->orderBy('id')->value('id');
        $this->parameterIdCache[$cacheKey] = $id !== null ? (int) $id : null;

        return $this->parameterIdCache[$cacheKey];
    }

    private function resolveStpCategoryId($templateStpId): ?int
    {
        $stpId = (int) $templateStpId;
        if ($stpId <= 0) {
            return null;
        }

        if (!array_key_exists($stpId, $this->stpCategoryCache)) {
            $categoryId = TemplateStp::query()->where('id', $stpId)->value('category_id');
            $this->stpCategoryCache[$stpId] = $categoryId !== null ? (int) $categoryId : null;
        }

        return $this->stpCategoryCache[$stpId];
    }

    private function formatDuration(float $seconds): string
    {
        if ($seconds < 60) {
            return sprintf('%.2f detik', $seconds);
        }

        $minutes = (int) floor($seconds / 60);
        $remainder = $seconds - ($minutes * 60);

        return sprintf('%d menit %.2f detik', $minutes, $remainder);
    }
}
