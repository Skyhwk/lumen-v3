<?php

namespace App\Services;

use App\Jobs\RecordKodeAnalisaJob;
use App\Models\DataKodeAnalisa;
use App\Models\HargaParameter;
use App\Models\JobTask;
use App\Models\MasterTemplateKodeAnalisa;
use App\Models\OrderDetail;
use App\Models\Parameter;
use Carbon\Carbon;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class KodeAnalisaService
{
    /**
     * Pastikan sampel masih aktif sebelum pencatatan dijadwalkan.
     */
    public function validateForSample(string $noSampel): void
    {
        $order = OrderDetail::where('no_sampel', $noSampel)
            ->where('is_active', true)
            ->first();

        if (!$order) {
            throw ValidationException::withMessages([
                'no_sampel' => ['Order detail untuk sampel ' . $noSampel . ' tidak ditemukan.'],
            ]);
        }
    }

    /**
     * Dispatch job pembentukan data (foreach parameter/botol di dalam job).
     * Nomor urut dialokasi di job agar request bersamaan tidak tabrakan.
     */
    public function dispatchRecordForSample(string $noSampel, $tanggalScanned = null, string $source = 'scan_or_submit', ?string $scannedBy = null): void
    {
        $tanggal = Carbon::parse($tanggalScanned ?: 'now', 'Asia/Jakarta')
            ->timezone('Asia/Jakarta')
            ->toDateString();

        JobTask::insert([
            'job' => 'RecordKodeAnalisa',
            'status' => 'processing',
            'no_document' => $noSampel,
            'timestamp' => Carbon::now()->format('Y-m-d H:i:s'),
        ]);

        app(Dispatcher::class)->dispatch(
            new RecordKodeAnalisaJob($noSampel, $tanggal, $source, $scannedBy)
        );
    }

    /**
     * Satu alur pencatatan untuk scan TC dan submit lab.
     * Dipanggil dari RecordKodeAnalisaJob.
     * Idempotent per (no_sampel, jenis_botol, id_parameter).
     * Foreach kandidat parameter×botol di sini.
     *
     * @return \Illuminate\Support\Collection|DataKodeAnalisa[]
     */
    public function recordForSample(string $noSampel, $tanggalScanned = null, ?string $scannedBy = null)
    {
        $tanggal = Carbon::parse($tanggalScanned ?: 'now', 'Asia/Jakarta')
            ->timezone('Asia/Jakarta')
            ->toDateString();

        // Lock global harian: serialisasi alokasi no_urut antar job bersamaan.
        $dayLock = 'kode-analisa-day-' . $tanggal;
        $this->acquireLock($dayLock);

        try {
            return DB::transaction(function () use ($noSampel, $tanggal, $scannedBy) {
                $order = OrderDetail::where('no_sampel', $noSampel)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first();

                if (!$order) {
                    throw ValidationException::withMessages([
                        'no_sampel' => ['Order detail untuk sampel ' . $noSampel . ' tidak ditemukan.'],
                    ]);
                }

                $candidates = $this->buildCandidates($order);
                if (empty($candidates)) {
                    return collect();
                }

                $existing = DataKodeAnalisa::where('no_sampel', $noSampel)
                    ->lockForUpdate()
                    ->get()
                    ->keyBy(function ($row) {
                        return $this->rowKey($row->jenis_botol, (int) $row->id_parameter);
                    });

                $results = collect();
                $next = null;
                foreach ($candidates as $candidate) {
                    $key = $this->rowKey($candidate['jenis_botol'], (int) $candidate['id_parameter']);
                    if ($existing->has($key)) {
                        $results->push($existing->get($key));
                        continue;
                    }

                    if ($next === null) {
                        $max = DataKodeAnalisa::where('tanggal_scanned', $tanggal)
                            ->max(DB::raw('CAST(no_urut AS DECIMAL(10, 0))'));
                        $next = (int) $max + 1;
                    }

                    $created = DataKodeAnalisa::create([
                        'no_sampel' => $noSampel,
                        'jenis_botol' => $candidate['jenis_botol'],
                        'id_parameter' => $candidate['id_parameter'],
                        'nama_parameter' => $candidate['nama_parameter'],
                        'kode_analisa' => $candidate['kode_analisa'],
                        'no_urut' => str_pad((string) $next, 3, '0', STR_PAD_LEFT),
                        'tanggal_scanned' => $tanggal,
                        'scanned_by' => trim((string) $scannedBy) ?: 'system',
                    ]);
                    $next++;
                    $existing->put($key, $created);
                    $results->push($created);
                }

                return $results->values();
            }, 5);
        } finally {
            $this->releaseLock($dayLock);
        }
    }

    /**
     * Ambil record tersimpan, cocokkan sampel + botol + parameter.
     */
    public function getForSample(string $noSampel, $idParameter = null, $jenisBotol = null)
    {
        $query = DataKodeAnalisa::where('no_sampel', $noSampel);
        if ($idParameter !== null && $idParameter !== '') {
            $query->where('id_parameter', (int) $idParameter);
        }
        if ($jenisBotol !== null && $jenisBotol !== '') {
            $query->where('jenis_botol', $jenisBotol);
        }
        return $query->orderBy('id')->get();
    }

    public function resolveKodeLengkap(string $noSampel, $idParameter = null, $jenisBotol = null, $namaParameter = null): ?string
    {
        $query = DataKodeAnalisa::where('no_sampel', $noSampel);
        if ($idParameter !== null && $idParameter !== '') {
            $query->where('id_parameter', (int) $idParameter);
        } elseif ($namaParameter !== null && $namaParameter !== '') {
            $query->where('nama_parameter', $namaParameter);
        }
        if ($jenisBotol !== null && $jenisBotol !== '') {
            $query->where('jenis_botol', $jenisBotol);
        }

        $rows = $query->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return null;
        }
        if ($rows->count() === 1) {
            return $rows->first()->kode_lengkap;
        }

        // Beberapa jenis botol untuk parameter sama: kembalikan daftar terpisah koma.
        return $rows->map(function ($row) {
            return $row->kode_lengkap . ' (' . $row->jenis_botol . ')';
        })->implode(', ');
    }

    /**
     * @return array<int, array{jenis_botol:string,id_parameter:int,nama_parameter:string,kode_analisa:string}>
     */
    protected function buildCandidates(OrderDetail $order): array
    {
        $parameters = $this->parseOrderParameters($order->parameter);
        if (empty($parameters)) {
            return [];
        }

        $ids = array_column($parameters, 'id');
        $namaLabs = Parameter::whereIn('id', $ids)->pluck('nama_lab', 'id');
        $kategori = $this->normalizeKategori($order->kategori_1 ?: $order->kategori_2);
        $isAir = stripos((string) ($order->kategori_1 ?: $order->kategori_2), 'Air') !== false
            || stripos((string) $order->kategori_2, '1-Air') !== false
            || $kategori === 'Air';

        $hargaMap = [];
        if ($isAir) {
            $hargaRows = HargaParameter::whereIn('id_parameter', $ids)
                ->where('is_active', true)
                ->orderByDesc('tanggal_berlaku')
                ->orderByDesc('id')
                ->get();
            foreach ($hargaRows as $harga) {
                $pid = (int) $harga->id_parameter;
                if (!isset($hargaMap[$pid])) {
                    $hargaMap[$pid] = $harga;
                }
            }
        }

        $persiapan = json_decode($order->persiapan ?: '[]', true);
        if (!is_array($persiapan)) {
            $persiapan = [];
        }

        $candidates = [];
        $seen = [];

        if ($isAir) {
            $botolTypes = [];
            foreach ($persiapan as $item) {
                $type = $item['type_botol'] ?? null;
                if ($type) {
                    $botolTypes[$type] = true;
                }
            }

            foreach ($parameters as $param) {
                $harga = $hargaMap[$param['id']] ?? null;
                $jenisBotol = $harga ? trim((string) $harga->regen) : '';
                if ($jenisBotol === '') {
                    continue;
                }
                // Hanya botol yang benar-benar ada di persiapan sampel (jika persiapan terisi).
                if (!empty($botolTypes) && !isset($botolTypes[$jenisBotol])) {
                    continue;
                }

                $namaParameter = $namaLabs[$param['id']] ?? ($param['nama'] ?: $harga->nama_parameter);
                $key = $this->rowKey($jenisBotol, $param['id']);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $candidates[] = [
                    'jenis_botol' => $jenisBotol,
                    'id_parameter' => $param['id'],
                    'nama_parameter' => (string) $namaParameter,
                    'kategori' => $kategori,
                ];
            }
        } else {
            // Udara/Emisi/dll: jenis_botol = label parameter di persiapan (atau nama parameter).
            $persiapanParams = [];
            foreach ($persiapan as $item) {
                $label = $item['parameter'] ?? null;
                if ($label) {
                    $persiapanParams[$label] = true;
                }
            }

            foreach ($parameters as $param) {
                $namaParameter = $namaLabs[$param['id']] ?? $param['nama'];
                $jenisBotol = $namaParameter;
                if (!empty($persiapanParams) && !isset($persiapanParams[$namaParameter]) && !isset($persiapanParams[$param['nama']])) {
                    // Tetap catat jika label order cocok salah satu key persiapan.
                    $matched = false;
                    foreach (array_keys($persiapanParams) as $label) {
                        if (strcasecmp((string) $label, (string) $namaParameter) === 0
                            || strcasecmp((string) $label, (string) $param['nama']) === 0) {
                            $jenisBotol = $label;
                            $matched = true;
                            break;
                        }
                    }
                    if (!$matched) {
                        continue;
                    }
                } elseif (isset($persiapanParams[$param['nama']])) {
                    $jenisBotol = $param['nama'];
                }

                $key = $this->rowKey($jenisBotol, $param['id']);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $candidates[] = [
                    'jenis_botol' => $jenisBotol,
                    'id_parameter' => $param['id'],
                    'nama_parameter' => (string) $namaParameter,
                    'kategori' => $kategori,
                ];
            }
        }

        foreach ($candidates as &$candidate) {
            $template = $this->findTemplate($candidate['id_parameter'], $candidate['kategori']);
            $kode = trim((string) ($template->kode_analisa ?? ''));
            $candidate['kode_analisa'] = $kode !== '' ? $kode : 'N/A';
        }
        unset($candidate);

        return $candidates;
    }

    protected function findTemplate(int $idParameter, string $kategori)
    {
        $templates = MasterTemplateKodeAnalisa::active()->get();
        $kategoriNorm = $this->normalizeKategori($kategori);

        $match = $templates->first(function ($template) use ($idParameter, $kategoriNorm) {
            if (!$template->matchesParameterId($idParameter)) {
                return false;
            }
            $tplKat = $this->normalizeKategori((string) $template->nama_kategori);
            return $tplKat === '' || $kategoriNorm === '' || $tplKat === $kategoriNorm;
        });

        if ($match) {
            return $match;
        }

        // Fallback: cocok parameter tanpa filter kategori ketat.
        return $templates->first(function ($template) use ($idParameter) {
            return $template->matchesParameterId($idParameter);
        });
    }

    protected function parseOrderParameters($raw): array
    {
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $entry) {
            $parts = explode(';', (string) $entry, 2);
            $id = (int) ($parts[0] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $out[] = [
                'id' => $id,
                'nama' => trim((string) ($parts[1] ?? '')),
            ];
        }
        return $out;
    }

    protected function normalizeKategori(string $kategori): string
    {
        $kategori = trim($kategori);
        if ($kategori === '') {
            return '';
        }
        if (preg_match('/^\d+-(.+)$/', $kategori, $m)) {
            $kategori = $m[1];
        }
        // "Air Limbah Domestik" / kategori_2 detail → root Air/Udara/Emisi bila diawali.
        foreach (['Air', 'Udara', 'Emisi', 'Padatan', 'Tanah', 'Swab'] as $root) {
            if (stripos($kategori, $root) === 0 || strcasecmp($kategori, $root) === 0) {
                return $root;
            }
        }
        return $kategori;
    }

    protected function rowKey(string $jenisBotol, int $idParameter): string
    {
        return $jenisBotol . '|' . $idParameter;
    }

    protected function acquireLock(string $name): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        [$result] = DB::connection()->selectFromWriteConnection('SELECT GET_LOCK(?, 10) as acquired', [$name]);
        if ((int) $result->acquired !== 1) {
            throw new RuntimeException('Gagal memperoleh kunci nomor urut harian Kode Analisa.');
        }
    }

    protected function releaseLock(string $name): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        try {
            DB::connection()->selectFromWriteConnection('SELECT RELEASE_LOCK(?)', [$name]);
        } catch (Throwable $e) {
            // ignore
        }
    }
}
