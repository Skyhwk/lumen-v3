<?php

namespace App\Http\Controllers\api;

date_default_timezone_set('Asia/Jakarta');

use Carbon\Carbon;
use Illuminate\Http\Request;
use Yajra\Datatables\Datatables;
use App\Http\Controllers\Controller;
use App\Helpers\ParameterLabelConfigHelper;
use App\Models\{
    QcLapangan,
    OrderDetail,
    Ftc,
    ScanSampelTc,
    ScanBotol,
    PersiapanSampelDetail,
    DataLapanganAir,
    LogLabelBotolTc,
    KonfigurasiLabelParameter,
    Parameter
};
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mpdf;

class VerifikasiBotolController extends Controller
{
    // V3 Verifikasi Sampel
    public function index(Request $request)
    {
        $filterDate = Carbon::parse($request->input('date', Carbon::today()->format('Y-m-d')))
            ->format('Y-m-d');

        // Subquery: tanggal sampling paling awal + durasi jadwal di tanggal tersebut.
        // Durasi Mapping (SamplingPlan): 0=Sesaat, 1=8 Jam, 2=1x24, 3=2x24, ...
        // Rentang tampil: start .. start + GREATEST(0, durasi - 1) hari.
        $samplingMeta = DB::table('order_detail as od')
            ->leftJoin('jadwal as j', function ($join) {
                $join->on('j.no_quotation', '=', 'od.no_quotation')
                    ->where('j.is_active', true)
                    ->whereRaw('DATE(j.tanggal) = DATE(od.tanggal_sampling)');
            })
            ->where('od.is_active', true)
            ->whereNotNull('od.tanggal_sampling')
            ->whereRaw('DATE(od.tanggal_sampling) = (
                SELECT MIN(DATE(od2.tanggal_sampling))
                FROM order_detail od2
                WHERE od2.no_sampel = od.no_sampel
                  AND od2.is_active = 1
                  AND od2.tanggal_sampling IS NOT NULL
            )')
            ->groupBy('od.no_sampel')
            ->select([
                'od.no_sampel',
                DB::raw('MIN(DATE(od.tanggal_sampling)) as tanggal_sampling'),
                DB::raw('COALESCE(MAX(j.durasi), 0) as durasi'),
                DB::raw('MIN(j.jam_mulai) as jam_mulai'),
            ]);

        $waktuSamplingSql = "CONCAT(sm.tanggal_sampling, ' ', TIME_FORMAT(COALESCE(sm.jam_mulai, '00:00:00'), '%H:%i:%s'))";
        $durasiMenitSql = "TIMESTAMPDIFF(MINUTE, {$waktuSamplingSql}, scan_sampel_tc.created_at)";
        $this->ensureLabelLogTable();
        $labelGeneratedSql = "(
            SELECT CASE WHEN EXISTS (
                SELECT 1 FROM log_label_botol_tc l
                WHERE l.no_sampel = scan_sampel_tc.no_sampel
                  AND l.aksi = 'generate'
                  AND l.filename IS NOT NULL
                  AND l.filename != ''
            ) THEN 1 ELSE 0 END
        )";
        $countGenerateSql = "(
            SELECT COUNT(*) FROM log_label_botol_tc l
            WHERE l.no_sampel = scan_sampel_tc.no_sampel AND l.aksi = 'generate'
        )";
        $countPrintSql = "(
            SELECT COUNT(*) FROM log_label_botol_tc l
            WHERE l.no_sampel = scan_sampel_tc.no_sampel AND l.aksi = 'print'
        )";
        $countDownloadSql = "(
            SELECT COUNT(*) FROM log_label_botol_tc l
            WHERE l.no_sampel = scan_sampel_tc.no_sampel AND l.aksi = 'download'
        )";
        $labelTercetakSql = "(
            SELECT CASE
                WHEN EXISTS (
                    SELECT 1 FROM log_label_botol_tc l
                    WHERE l.no_sampel = scan_sampel_tc.no_sampel
                      AND l.aksi IN ('generate', 'print')
                ) THEN 1
                ELSE COALESCE((
                    SELECT MAX(p.is_printed_label)
                    FROM persiapan_sampel_header p
                    WHERE p.is_active = 1
                      AND JSON_CONTAINS(p.no_sampel, JSON_QUOTE(scan_sampel_tc.no_sampel))
                ), 0)
            END
        )";

        $data = ScanSampelTc::query()
            ->select([
                'scan_sampel_tc.*',
                'sm.tanggal_sampling',
                'sm.durasi',
                'sm.jam_mulai',
                DB::raw("{$waktuSamplingSql} as waktu_sampling"),
                DB::raw("{$durasiMenitSql} as durasi_perjalanan"),
                DB::raw("{$labelTercetakSql} as label_tercetak"),
                DB::raw("{$labelGeneratedSql} as has_label_generated"),
                DB::raw("{$countGenerateSql} as count_generate"),
                DB::raw("{$countPrintSql} as count_print"),
                DB::raw("{$countDownloadSql} as count_download"),
            ])
            ->leftJoinSub($samplingMeta, 'sm', function ($join) {
                $join->on('sm.no_sampel', '=', 'scan_sampel_tc.no_sampel');
            })
            ->whereNotNull('sm.tanggal_sampling')
            ->whereRaw(
                "DATE(?) BETWEEN sm.tanggal_sampling AND DATE_ADD(sm.tanggal_sampling, INTERVAL GREATEST(0, CAST(sm.durasi AS SIGNED) - 1) DAY)",
                [$filterDate]
            );

        return Datatables::of($data)
            ->orderColumn('id', 'scan_sampel_tc.id $1')
            ->orderColumn('no_sampel', 'scan_sampel_tc.no_sampel $1')
            ->orderColumn('status', 'scan_sampel_tc.status $1')
            ->orderColumn('created_by', 'scan_sampel_tc.created_by $1')
            ->orderColumn('created_at', 'scan_sampel_tc.created_at $1')
            ->orderColumn('waktu_sampling', "{$waktuSamplingSql} \$1")
            ->orderColumn('durasi_perjalanan', "{$durasiMenitSql} \$1")
            ->orderColumn('label_tercetak', "{$labelTercetakSql} \$1")
            ->orderColumn('count_generate', "{$countGenerateSql} \$1")
            ->editColumn('waktu_sampling', function ($row) {
                if (empty($row->waktu_sampling)) {
                    return null;
                }
                return Carbon::parse($row->waktu_sampling)->format('Y-m-d H:i:s');
            })
            ->editColumn('durasi_perjalanan', function ($row) {
                if ($row->durasi_perjalanan === null) {
                    return null;
                }
                return (int) $row->durasi_perjalanan;
            })
            ->editColumn('label_tercetak', function ($row) {
                return (int) ($row->label_tercetak ?? 0) === 1 ? 1 : 0;
            })
            ->editColumn('has_label_generated', function ($row) {
                return (int) ($row->has_label_generated ?? 0) === 1 ? 1 : 0;
            })
            ->editColumn('count_generate', function ($row) {
                return (int) ($row->count_generate ?? 0);
            })
            ->editColumn('count_print', function ($row) {
                return (int) ($row->count_print ?? 0);
            })
            ->editColumn('count_download', function ($row) {
                return (int) ($row->count_download ?? 0);
            })
            ->filterColumn('no_sampel', function ($query, $keyword) {
                $query->where('scan_sampel_tc.no_sampel', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('status', function ($query, $keyword) {
                $query->where('scan_sampel_tc.status', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('created_by', function ($query, $keyword) {
                $query->where('scan_sampel_tc.created_by', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('created_at', function ($query, $keyword) {
                $query->where('scan_sampel_tc.created_at', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('waktu_sampling', function ($query, $keyword) use ($waktuSamplingSql) {
                $query->whereRaw("{$waktuSamplingSql} LIKE ?", ['%' . $keyword . '%']);
            })
            ->filterColumn('durasi_perjalanan', function ($query, $keyword) use ($durasiMenitSql) {
                $keyword = trim((string) $keyword);
                if ($keyword === '') {
                    return;
                }
                if (is_numeric($keyword)) {
                    $query->whereRaw("{$durasiMenitSql} = ?", [(int) $keyword]);
                    return;
                }
                // allow searching formatted text fragments via cast minutes (skip non-numeric text)
            })
            ->filterColumn('label_tercetak', function ($query, $keyword) use ($labelTercetakSql) {
                $keyword = strtolower(trim((string) $keyword));
                if ($keyword === '') {
                    return;
                }
                if (in_array($keyword, ['1', 'ya', 'yes', 'sudah', 'printed', 'tercetak'], true)) {
                    $query->whereRaw("{$labelTercetakSql} = 1");
                } elseif (in_array($keyword, ['0', 'tidak', 'no', 'belum'], true)) {
                    $query->whereRaw("COALESCE({$labelTercetakSql}, 0) = 0");
                }
            })
            ->make(true);
    }

    public function generateLabel(Request $request)
    {
        try {
            $noSampel = trim((string) $request->input('no_sampel', ''));
            if ($noSampel === '') {
                return response()->json(['message' => 'No. Sampel wajib diisi', 'code' => 422], 422);
            }

            $orderDetail = OrderDetail::where('no_sampel', $noSampel)
                ->where('is_active', true)
                ->orderBy('tanggal_sampling')
                ->first();

            if (!$orderDetail) {
                return response()->json(['message' => 'Order detail tidak ditemukan', 'code' => 404], 404);
            }

            $labels = $this->buildBottleLabels($orderDetail);
            if (empty($labels)) {
                return response()->json(['message' => 'Data botol/persiapan tidak tersedia untuk label', 'code' => 404], 404);
            }

            // Satu label = satu halaman 58mm (tinggi dinamis agar tidak kepotong/terpisah)
            $firstHeight = $this->estimateLabelHeightMm($labels[0]);
            $mpdf = new Mpdf([
                'mode' => 'utf-8',
                'format' => [58, $firstHeight],
                'margin_left' => 1,
                'margin_right' => 1,
                'margin_top' => 1,
                'margin_bottom' => 1,
                'margin_header' => 0,
                'margin_footer' => 0,
            ]);
            // Cegah auto page-break di tengah 1 label
            $mpdf->SetAutoPageBreak(false);

            foreach ($labels as $i => $label) {
                if ($i > 0) {
                    $mpdf->AddPageByArray([
                        'orientation' => 'P',
                        'sheet-size' => [58, $this->estimateLabelHeightMm($label)],
                        'margin-left' => 1,
                        'margin-right' => 1,
                        'margin-top' => 1,
                        'margin-bottom' => 1,
                    ]);
                }

                $mpdf->WriteHTML(view('pdf.label_botol_tc', [
                    'label' => $label,
                ])->render());
            }

            $safeName = str_replace(['/', '\\'], '_', $noSampel);
            $filename = 'LABEL_BOTOL_' . $safeName . '_' . Carbon::now()->format('YmdHis') . '.pdf';
            $dir = public_path('label_botol_tc');
            if (!file_exists($dir)) {
                mkdir($dir, 0755, true);
            }
            $mpdf->Output($dir . '/' . $filename, \Mpdf\Output\Destination::FILE);

            $this->writeLabelLog($noSampel, 'generate', $filename, [
                'jumlah_label' => count($labels),
                'kategori' => $orderDetail->kategori_2,
            ]);

            return response()->json([
                'message' => 'Label botol berhasil digenerate',
                'data' => $filename,
                'path' => 'label_botol_tc/' . $filename,
                'code' => 200,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
                'line' => $th->getLine(),
                'file' => $th->getFile(),
                'code' => 500,
            ], 500);
        }
    }

    public function logLabelAction(Request $request)
    {
        try {
            $noSampel = trim((string) $request->input('no_sampel', ''));
            $aksi = strtolower(trim((string) $request->input('aksi', '')));
            $filename = $request->input('filename');

            if ($noSampel === '' || !in_array($aksi, ['generate', 'download', 'print'], true)) {
                return response()->json(['message' => 'Payload log tidak valid', 'code' => 422], 422);
            }

            $this->writeLabelLog($noSampel, $aksi, $filename, [
                'source' => $request->input('source', 'web'),
            ]);

            return response()->json(['message' => 'Log tersimpan', 'code' => 200], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
                'code' => 500,
            ], 500);
        }
    }

    public function latestLabel(Request $request)
    {
        try {
            $noSampel = trim((string) $request->input('no_sampel', ''));
            if ($noSampel === '') {
                return response()->json(['message' => 'No. Sampel wajib diisi', 'code' => 422], 422);
            }

            $this->ensureLabelLogTable();
            $log = LogLabelBotolTc::where('no_sampel', $noSampel)
                ->where('aksi', 'generate')
                ->whereNotNull('filename')
                ->orderBy('id', 'desc')
                ->first();

            if (!$log || empty($log->filename)) {
                return response()->json(['message' => 'Label belum digenerate', 'data' => null, 'code' => 404], 404);
            }

            $path = public_path('label_botol_tc/' . $log->filename);
            if (!file_exists($path)) {
                return response()->json(['message' => 'File label tidak ditemukan', 'data' => null, 'code' => 404], 404);
            }

            return response()->json([
                'message' => 'OK',
                'data' => $log->filename,
                'path' => 'label_botol_tc/' . $log->filename,
                'code' => 200,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage(), 'code' => 500], 500);
        }
    }

    public function labelHistory(Request $request)
    {
        try {
            $noSampel = trim((string) $request->input('no_sampel', ''));
            if ($noSampel === '') {
                return response()->json(['message' => 'No. Sampel wajib diisi', 'code' => 422], 422);
            }

            $this->ensureLabelLogTable();
            $logs = LogLabelBotolTc::where('no_sampel', $noSampel)
                ->orderBy('id', 'desc')
                ->limit(200)
                ->get(['id', 'no_sampel', 'aksi', 'filename', 'meta', 'created_by', 'created_at']);

            $summary = [
                'generate' => (int) LogLabelBotolTc::where('no_sampel', $noSampel)->where('aksi', 'generate')->count(),
                'print' => (int) LogLabelBotolTc::where('no_sampel', $noSampel)->where('aksi', 'print')->count(),
                'download' => (int) LogLabelBotolTc::where('no_sampel', $noSampel)->where('aksi', 'download')->count(),
            ];

            return response()->json([
                'message' => 'OK',
                'data' => [
                    'summary' => $summary,
                    'logs' => $logs,
                ],
                'code' => 200,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage(), 'code' => 500], 500);
        }
    }

    private function buildBottleLabels(OrderDetail $orderDetail): array
    {
        $persiapan = json_decode($orderDetail->persiapan ?? '[]', true);
        if (!is_array($persiapan) || empty($persiapan)) {
            return [];
        }

        $tanggal = $orderDetail->tanggal_sampling
            ? Carbon::parse($orderDetail->tanggal_sampling)
            : Carbon::now();
        $dateLabel = $tanggal->format('d/m');
        $abbr = $this->makeKategoriAbbr($orderDetail->kategori_3);
        $topRight = trim(($abbr !== '' ? $abbr . ' ' : '') . $dateLabel);

        $paramsByRegen = $this->mapParametersByRegen($orderDetail);
        $labels = [];

        foreach ($persiapan as $botol) {
            $type = $botol['type_botol'] ?? ($botol['parameter'] ?? null);
            if (!$type) {
                continue;
            }

            $typeKey = strtoupper(trim((string) $type));
            $paramNames = $paramsByRegen[$typeKey] ?? $paramsByRegen[$type] ?? [];
            // Non-air: parameter di persiapan biasanya sudah nama_lab
            if (empty($paramNames) && !empty($botol['parameter'])) {
                $paramNames = [trim((string) $botol['parameter'])];
            }

            $copies = max(1, (int) ($botol['disiapkan'] ?? 1));
            $paramRows = $this->chunkParamsForLabel(array_values($paramNames));

            for ($i = 0; $i < $copies; $i++) {
                $labels[] = [
                    'top_right' => $topRight,
                    'preservative' => (string) $type,
                    'param_rows' => $paramRows ?: [['']],
                    'bottom_code' => $orderDetail->no_sampel,
                ];
            }
        }

        return $labels;
    }

    private function estimateLabelHeightMm(array $label): float
    {
        $rows = max(1, count($label['param_rows'] ?? []));
        // Chrome tetap (header/garis/no sampel/padding) + tinggi tiap baris checklist.
        // Oversize sengaja agar no.sampel tidak "tenggelam" saat data banyak.
        return round(max(36, min(72, 18 + ($rows * 5.0))), 1);
    }

    /**
     * Packing checklist final:
     * - nama pendek/sedang (max ≤ 12, incl. Fe Terlarut) => 4 kolom biar muat 1 lembar 58mm
     * - nama lebih panjang => 3 kolom
     * - nama sangat panjang (≥ 16) di baris => 2 kolom
     * Setiap baris di-pad ke jumlah kolom agar grid selalu rata.
     */
    private function chunkParamsForLabel(array $params): array
    {
        $clean = [];
        $maxLen = 0;
        foreach ($params as $param) {
            $param = trim((string) $param);
            if ($param === '') {
                continue;
            }
            $clean[] = $param;
            $maxLen = max($maxLen, mb_strlen($param));
        }

        if (empty($clean)) {
            return [['']];
        }

        $defaultCols = $maxLen <= 12 ? 4 : 3;
        $longThreshold = 16;
        $longCols = 2;

        $rows = [];
        $current = [];
        $currentCols = $defaultCols;

        foreach ($clean as $param) {
            $itemCols = mb_strlen($param) >= $longThreshold ? $longCols : $defaultCols;

            if (empty($current)) {
                $current[] = $param;
                $currentCols = $itemCols;
                continue;
            }

            $nextCols = min($currentCols, $itemCols);
            if (count($current) >= $nextCols) {
                $rows[] = $this->padParamRow($current, $currentCols);
                $current = [$param];
                $currentCols = $itemCols;
            } else {
                $current[] = $param;
                $currentCols = $nextCols;
            }
        }

        if (!empty($current)) {
            $rows[] = $this->padParamRow($current, $currentCols);
        }

        return $rows;
    }

    private function padParamRow(array $row, int $cols): array
    {
        $cols = max($cols, count($row), 1);
        while (count($row) < $cols) {
            $row[] = '';
        }
        return $row;
    }

    private function mapParametersByRegen(OrderDetail $orderDetail): array
    {
        $rawParams = json_decode($orderDetail->parameter ?? '[]', true);
        if (!is_array($rawParams) || empty($rawParams)) {
            return [];
        }

        $ids = [];
        $names = [];
        foreach ($rawParams as $item) {
            if (!is_string($item)) {
                continue;
            }
            if (strpos($item, ';') !== false) {
                [$id, $name] = explode(';', $item, 2);
                $ids[] = (int) $id;
                $names[] = $name;
            } else {
                $names[] = $item;
            }
        }

        // Label botol menampilkan nama_lab (bukan nama_regulasi)
        $namaLabById = empty($ids)
            ? collect()
            : Parameter::whereIn('id', $ids)->where('is_active', true)->pluck('nama_lab', 'id');

        $configs = KonfigurasiLabelParameter::where('is_active', true)
            ->where(function ($q) use ($ids, $names) {
                if (!empty($ids)) {
                    $q->whereIn('id_parameter', $ids);
                }
                if (!empty($names)) {
                    $q->orWhereIn('nama_parameter', $names);
                }
            })
            ->get();

        $byRegen = [];
        foreach ($configs as $cfg) {
            $regen = strtoupper(trim((string) ($cfg->regen ?: 'ORI')));
            if ($regen === '' || $regen === '-') {
                $regen = 'ORI';
            }

            $idParam = (int) $cfg->id_parameter;
            $display = trim((string) ($namaLabById[$idParam] ?? ''));

            // Jika id belum ketemu di order, cari nama_lab langsung dari master parameter
            if ($display === '' && $idParam > 0) {
                $display = trim((string) (Parameter::where('id', $idParam)->where('is_active', true)->value('nama_lab') ?? ''));
            }

            // Jangan pakai nama_regulasi / nama panjang konfigurasi sebagai fallback utama
            if ($display === '') {
                continue;
            }

            $byRegen[$regen][] = $display;
        }

        // Fallback: jika konfigurasi kosong, taruh semua nama_lab di ORI
        if (empty($byRegen) && ParameterLabelConfigHelper::isKategoriAir($orderDetail->kategori_2)) {
            foreach ($ids as $id) {
                $lab = trim((string) ($namaLabById[$id] ?? ''));
                if ($lab !== '') {
                    $byRegen['ORI'][] = $lab;
                }
            }
        }

        foreach ($byRegen as $key => $list) {
            $byRegen[$key] = array_values(array_unique(array_filter($list)));
        }

        return $byRegen;
    }

    private function makeKategoriAbbr(?string $kategori3): string
    {
        if (!$kategori3) {
            return 'ISL';
        }
        $parts = explode('-', $kategori3, 2);
        $name = trim($parts[1] ?? $kategori3);
        $words = preg_split('/\s+/', $name) ?: [];
        $abbr = '';
        foreach ($words as $word) {
            $letter = mb_substr(preg_replace('/[^A-Za-z]/', '', $word), 0, 1);
            if ($letter !== '') {
                $abbr .= strtoupper($letter);
            }
            if (mb_strlen($abbr) >= 3) {
                break;
            }
        }
        return $abbr !== '' ? $abbr : 'ISL';
    }

    private function writeLabelLog(string $noSampel, string $aksi, $filename = null, array $meta = []): void
    {
        $this->ensureLabelLogTable();
        LogLabelBotolTc::create([
            'no_sampel' => $noSampel,
            'aksi' => $aksi,
            'filename' => $filename,
            'meta' => !empty($meta) ? json_encode($meta) : null,
            'created_by' => $this->karyawan,
            'created_at' => Carbon::now(),
        ]);
    }

    private function ensureLabelLogTable(): void
    {
        if (Schema::hasTable('log_label_botol_tc')) {
            return;
        }

        Schema::create('log_label_botol_tc', function ($table) {
            $table->bigIncrements('id');
            $table->string('no_sampel', 100);
            $table->string('aksi', 20);
            $table->string('filename', 255)->nullable();
            $table->json('meta')->nullable();
            $table->string('created_by', 100)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['no_sampel', 'aksi'], 'idx_log_label_botol_tc_sampel_aksi');
        });
    }

    // Mobile Scan Sampel TC
    public function index_scan(Request $request)
    {
        $date = Carbon::parse($request->date);

        $data = ScanSampelTc::whereMonth('created_at', $date->month)
            ->whereYear('created_at', $date->year)
            ->orderBy('id', 'desc');
        return Datatables::of($data)
            ->filterColumn('status_jenis', function ($query, $keyword) {
                if (strtolower($keyword) === 'jenis sample sesuai') {
                    $query->where('status_jenis', 1);
                } elseif ($keyword === '-') {
                    $query->where('status_jenis', 0);
                }
            })
            ->make(true);
    }

    public function getSamplesByUser(Request $request)
    {
        $query = ScanSampelTc::where('created_by', $this->karyawan)
            ->orderBy('id', 'desc')
            ->limit(1000)
            ->get();

        return response()->json($query, 200);
    }

    public function dashboard(Request $request)
    {
        $today = Carbon::today();
        $month = Carbon::now()->month;

        $data = ScanSampelTc::selectRaw("
                SUM(CASE WHEN DATE(created_at) = ? THEN 1 ELSE 0 END) as total_hari_ini,
                SUM(CASE WHEN MONTH(created_at) = ? THEN 1 ELSE 0 END) as total_bulan_ini
            ", [$today, $month])
            ->where('created_by', $this->karyawan)
            ->first();

        $scanSamplers = $this->getTodoFromScanSampler();

        return response()->json([
            'today' => $data->total_hari_ini ?? 0,
            'thisMonth' => $data->total_bulan_ini ?? 0,
            'todo_count' => count($scanSamplers['todo_samples']),
            'todo_samples' => $scanSamplers['todo_samples'],
            'categories' => $scanSamplers['categories'],
        ], 200);
    }

    private function getTodoFromScanSampler()
    {
        try {
            // Ambil daftar no sampel yang sudah di-scan botol tapi belum masuk ke scan_sampel_tc
            $todo_samples = ScanBotol::whereBetween('created_at', [Carbon::parse('2025-10-03'), Carbon::now()])
                ->whereNotIn('no_sampel', function ($query) {
                    $query->select('no_sampel')
                        ->from('scan_sampel_tc')
                        ->whereBetween('created_at', [Carbon::parse('2025-10-03'), Carbon::now()]);
                })
                ->pluck('no_sampel')
                ->unique()
                ->toArray();

            // Ambil data order detail berdasarkan daftar no_sampel tersebut
            $order_detail = OrderDetail::select('no_sampel', 'kategori_3')
                ->whereIn('no_sampel', $todo_samples)
                ->where('is_active', true)
                ->get();

            // Kelompokkan berdasarkan kategori_3
            $categories = [];
            foreach ($order_detail as $item) {
                $kategori = $item->kategori_3 ?? 'Tidak Diketahui';
                $categories[$kategori][] = $item->no_sampel;
            }

            return [
                'categories' => $categories,
                'todo_samples' => $todo_samples,
            ];
        } catch (\Throwable $th) {
            throw new Exception($th);
        }
    }

    public function scan(Request $request)
    {
        try {
            $datachek = explode('/', $request->no_sampel);
            $data = null;
            $scan = null;

            $persiapan = null;
            $dataDisplay = null;
            $parameters = null;
            $lapangan = null;
            $categoris = null;
            if (isset($datachek[1])) {

                $persiapan = PersiapanSampelDetail::where('no_sampel', $request->no_sampel)->first();
                $data = OrderDetail::where('no_sampel', $request->no_sampel)->first();
                $scan = ScanSampelTc::where('no_sampel', $request->no_sampel)->first() ?: ScanBotol::where('no_sampel', $request->no_sampel)->first();
                $dataDisplay = json_decode($data->persiapan);
                $parameters = $persiapan ? json_decode($persiapan->parameters) : null;

                foreach ($dataDisplay as $item) {
                    if ($data->kategori_2 == '1-Air') {
                        $type = $item->type_botol;
                    } else {
                        $type = $item->parameter;
                    }

                    if($persiapan){
                        if (isset($parameters->air->$type)) {
                            $item->disiapkan = $parameters->air->$type->disiapkan;
                            if ($item->koding == $request->no_sampel) {
                                $item->jumlah = 1;
                            }
                        } else if (isset($parameters->udara->$type)) {
                            $item->disiapkan = $parameters->udara->$type->disiapkan;
                            if ($item->koding == $request->no_sampel) {
                                $item->jumlah = 1;
                            }
                        } else if (isset($parameters->padatan->$type)) {
                            $item->disiapkan = $parameters->padatan->$type->disiapkan;
                            if ($item->koding == $request->no_sampel) {
                                $item->jumlah = 1;
                            }
                        } else {
                            $item->disiapkan = null;
                        }
                    }
                }
            } else {

                $data = OrderDetail::whereNotNull('persiapan')
                    ->whereJsonContains('persiapan', ['koding' => $request->no_sampel])
                    ->where('is_active', true)
                    ->first();

                if (!$data) {
                    return response()->json(["message" => "Koding botol tidak ditemukan di Order Detail", "code" => 404], 404);
                }

                $lapangan = DataLapanganAir::where('no_sampel', $data->no_sampel)->first();
                $scan = ScanSampelTc::where('no_sampel', $data->no_sampel)->first();
                $persiapan = PersiapanSampelDetail::where('no_sampel', $data->no_sampel)->where('is_active', 1)->first();
                $dataDisplay = json_decode($data->persiapan);
                $parameters = $persiapan ? json_decode($persiapan->parameters) : null;

                foreach ($dataDisplay as $key => $item) {
                    if ($data->kategori_2 == '1-Air') {
                        $type = $item->type_botol;
                    } else {
                        $type = $item->parameter;
                    }

                    $paramExplane = ['SO2', 'NO2', 'Velocity', 'NOX'];

                    if (isset($parameters->emisi)) {
                        if (in_array($type, $paramExplane)) {
                            unset($dataDisplay[$key]);
                        }
                    }
                    if($persiapan){
                        if (isset($parameters->air->$type)) {
                            $item->disiapkan = $parameters->air->$type->disiapkan;
                            if ($item->koding == $request->no_sampel) {
                                $item->scanned = 1;
                            }
                        } else if (isset($parameters->udara->$type)) {
                            $item->disiapkan = $parameters->udara->$type->disiapkan;
                            if ($item->koding == $request->no_sampel) {
                                $item->scanned = 1;
                            }
                        } else if (isset($parameters->emisi->$type)) {


                            $item->disiapkan = $parameters->emisi->$type->disiapkan;
                            if ($item->koding == $request->no_sampel) {
                                $item->scanned = 1;
                            }
                        } else if (isset($parameters->padatan->$type)) {


                            $item->disiapkan = $parameters->padatan->$type->disiapkan;
                            if ($item->koding == $request->no_sampel) {
                                $item->scanned = 1;
                            }
                        } else {
                            $item->disiapkan = null;
                        }
                    }else{
                        if ($item->koding == $request->no_sampel) {
                            $item->jumlah = 1;
                        }
                    }
                }
            }

            foreach ($dataDisplay as $item) {
                if ($data->kategori_2 == '4-Udara' || $data->kategori_2 == '5-Emisi') {
                    $item->disiapkan = '1';
                }
            }

            if ($scan) {
                $rawScanData = isset($scan->data) ? $scan->data : ($scan->data_detail ?? null);
                $scanData = is_string($rawScanData) ? json_decode($rawScanData, true) : (is_array($rawScanData) ? $rawScanData : []);
                $scan->data = is_array($scanData) ? array_values($scanData) : [];
                if (isset($scan->filename) && is_string($scan->filename)) {
                    $scan->filename = json_decode($scan->filename, true);
                }
            }

            if ($data->kategori_2 == '4-Udara') {
                $categoris = "udara";
            } else if ($data->kategori_2 == '1-Air') {
                $categoris = "air";
            } else {
                $categoris = "emisi";
            }

            $dataDisplay = array_values(
                array_reduce($dataDisplay, function ($acc, $item) {
                    if (!isset($acc[$item->koding])) {
                        $acc[$item->koding] = $item;
                    }
                    return $acc;
                }, [])
            );

            $rawParameters = isset($data->parameter) ? $data->parameter : null;
            $parameterList = is_string($rawParameters) ? json_decode($rawParameters, true) : (is_array($rawParameters) ? $rawParameters : []);
            $totalParameter = is_array($parameterList) ? count($parameterList) : 0;

            return response()->json([
                'message' => 'Data berhasil didapatkan',
                'data' => $dataDisplay,
                'data_order' => $data,
                'data_lapangan' => $lapangan,
                'data_scan' => $scan,
                'no_sampel' => $data->no_sampel,
                'penamaan_titik' => $data->keterangan_1,
                'total_parameter' => $totalParameter,
                'kategori' => $categoris
            ], 200);
        } catch (\Exception $th) {
            return response()->json([
                "message" => $th->getMessage(),
                "line" => $th->getLine(),
                "file" => $th->getFile(),
                "code" => 404
            ], 404);
        }
    }

    public function save(Request $request)
    {
        DB::beginTransaction();
        try {
            if ($request->kategori == "1-Air") {
                $kondisi_sampel = '';
                $dokumentasi_lainnya = '';
                $path = 'scan_sampel_tc/';
                $savePath = public_path($path);
                if ($request->tipe == 'botol') {
                    $koding_map = array_map(function ($item) {
                        return $item['koding'];
                    }, $request->data_detail);

                    $no_sampel = OrderDetail::whereNotNull('persiapan')
                        ->whereJsonContains('persiapan', ['koding' => $koding_map[0] ?? $koding_map[1] ?? $koding_map[2]])
                        ->first()->no_sampel;

                    if (!$no_sampel) {
                        return response()->json(["message" => "No Sampel tidak ditemukan", "code" => 404], 404);
                    }
                }

                if (!empty($request->kondisi_sampel)) {
                    $base64Files = is_array($request->kondisi_sampel) ? $request->kondisi_sampel : [$request->kondisi_sampel];
                    foreach ($base64Files as $base64File) {
                        $result = $this->processAndSaveFile($base64File, $path, "KONDISI", $request->tipe == 'botol' ? $no_sampel : $request->no_sampel);
                        if (!$result['success']) {
                            throw new \Exception($result['message']);
                        }
                        $kondisi_sampel = $result['filename'];
                    }
                }
                if (!empty($request->dokumentasi_lainnya)) {
                    $base64Files = is_array($request->dokumentasi_lainnya) ? $request->dokumentasi_lainnya : [$request->dokumentasi_lainnya];
                    foreach ($base64Files as $base64File) {
                        $result = $this->processAndSaveFile($base64File, $path, "DOKLAIN", $request->tipe == 'botol' ? $no_sampel : $request->no_sampel);
                        if (!$result['success']) {
                            throw new \Exception($result['message']);
                        }
                        $dokumentasi_lainnya = $result['filename'];
                    }
                }


                $ftc = Ftc::where('no_sample', $request->tipe == 'sampel' ? $request->no_sampel : $no_sampel)->first();
                if($ftc == null){
                    $ftc = new Ftc();
                    $ftc->no_sample = $request->tipe == 'sampel' ? $request->no_sampel : $no_sampel;
                    $ftc->ftc_verifier = Carbon::now()->format('Y-m-d H:i:s');
                    $ftc->user_verifier = $this->user_id;
                    $ftc->save();
                } else {
                    if ($ftc->ftc_verifier == null && $ftc->user_verifier == null) {
                        $ftc->ftc_verifier = Carbon::now()->format('Y-m-d H:i:s');
                        $ftc->user_verifier = $this->user_id;
                        $ftc->save();
                    }
                }

                $scanSampelTc = ScanSampelTc::where('no_sampel', $request->tipe == 'sampel' ? $request->no_sampel : $no_sampel)->first();
                if ($scanSampelTc) {

                    $scanSampelTc->no_sampel = $request->tipe == 'sampel' ? $request->no_sampel : $no_sampel;
                    $scanSampelTc->kategori = $request->kategori;
                    $scanSampelTc->data_detail = json_encode($request->data_detail);
                    $scanSampelTc->status = 'lengkap';
                    $scanSampelTc->keterangan = $request->keterangan ?? null;
                    $scanSampelTc->kondisi_sampel = $kondisi_sampel ?? null;
                    $scanSampelTc->dokumentasi_lainya = $dokumentasi_lainya ?? null;
                    $scanSampelTc->filename = json_encode([$kondisi_sampel, $dokumentasi_lainnya]);
                    $scanSampelTc->updated_at = Carbon::now();
                    $scanSampelTc->updated_by = $this->karyawan;
                    $scanSampelTc->save();
                } else {
                    $scanSampelTc = new ScanSampelTc();
                    $scanSampelTc->no_sampel = $request->tipe == 'sampel' ? $request->no_sampel : $no_sampel;
                    $scanSampelTc->kategori = $request->kategori;
                    $scanSampelTc->data_detail = json_encode($request->data_detail);
                    $scanSampelTc->status = 'lengkap';
                    $scanSampelTc->keterangan = $request->keterangan ?? null;
                    $scanSampelTc->kondisi_sampel = $kondisi_sampel ?? null;
                    $scanSampelTc->dokumentasi_lainya = $dokumentasi_lainya ?? null;
                    $scanSampelTc->filename = json_encode([$kondisi_sampel, $dokumentasi_lainnya]);
                    $scanSampelTc->created_at = Carbon::now();
                    $scanSampelTc->created_by = $this->karyawan;
                    $scanSampelTc->save();
                }

                $order_detail = OrderDetail::where('no_sampel', $scanSampelTc->no_sampel)->where('is_active', true)->first();
                if ($order_detail) {
                    $order_detail->tanggal_terima = Carbon::now()->format('Y-m-d');
                    $order_detail->save();
                }
            } else {
                $kondisi_sampel = '';
                $dokumentasi_lainnya = '';
                $lampiranTitikNames = [];
                $path = 'scan_sampel_tc/';
                $savePath = public_path($path);
                if ($request->tipe == 'botol') {

                    $no_sampel = OrderDetail::whereNotNull('persiapan')
                        ->whereJsonContains('persiapan', ['koding' => $request->no_koding[0]])
                        ->first()->no_sampel;
                }

                if (!empty($request->kondisi_sampel)) {
                    $base64Files = is_array($request->kondisi_sampel) ? $request->kondisi_sampel : [$request->kondisi_sampel];
                    foreach ($base64Files as $base64File) {
                        $result = $this->processAndSaveFile($base64File, $path, "KONDISI", $request->tipe == 'botol' ? $no_sampel : $request->no_sampel);
                        if (!$result['success']) {
                            throw new \Exception($result['message']);
                        }
                        $kondisi_sampel = $result['filename'];
                    }
                }
                if (!empty($request->dokumentasi_lainnya)) {
                    $base64Files = is_array($request->dokumentasi_lainnya) ? $request->dokumentasi_lainnya : [$request->dokumentasi_lainnya];
                    foreach ($base64Files as $base64File) {
                        $result = $this->processAndSaveFile($base64File, $path, "DOKLAIN", $request->tipe == 'botol' ? $no_sampel : $request->no_sampel);
                        if (!$result['success']) {
                            throw new \Exception($result['message']);
                        }
                        $dokumentasi_lainnya = $result['filename'];
                    }
                }

                $ftc = Ftc::where('no_sample', $request->tipe == 'sampel' ? $request->no_sampel : $no_sampel)->first();
                if (!$ftc) {
                    $ftc = new Ftc();
                    $ftc->no_sample = $request->tipe == 'sampel' ? $request->no_sampel : $no_sampel;
                    $ftc->ftc_verifier = Carbon::now()->format('Y-m-d H:i:s');
                    $ftc->user_verifier = $this->user_id;
                } else {
                    if ($ftc->ftc_verifier == null && $ftc->user_verifier == null) {
                        $ftc->ftc_verifier = Carbon::now()->format('Y-m-d H:i:s');
                        $ftc->user_verifier = $this->user_id;
                    }
                }

                $ftc->save();


                $scanSampelTc = ScanSampelTc::where('no_sampel', $request->tipe == 'sampel' ? $request->no_sampel : $no_sampel)->first();
                if ($scanSampelTc) {
                    $scanSampelTc->no_sampel = $request->tipe == 'sampel' ? $request->no_sampel : $no_sampel;
                    $scanSampelTc->kategori = $request->kategori;
                    $scanSampelTc->data_detail = json_encode($request->data_detail);
                    $scanSampelTc->status = 'lengkap';
                    $scanSampelTc->keterangan = $request->keterangan ?? null;
                    $scanSampelTc->kondisi_sampel = $kondisi_sampel ?? null;
                    $scanSampelTc->dokumentasi_lainya = $dokumentasi_lainya ?? null;
                    $scanSampelTc->filename = json_encode([$kondisi_sampel, $dokumentasi_lainnya]);
                    $scanSampelTc->updated_at = Carbon::now();
                    $scanSampelTc->updated_by = $this->karyawan;
                    $scanSampelTc->save();
                } else {
                    $scanSampelTc = new ScanSampelTc();
                    $scanSampelTc->no_sampel = $request->tipe == 'sampel' ? $request->no_sampel : $no_sampel;
                    $scanSampelTc->kategori = $request->kategori;
                    $scanSampelTc->data_detail = json_encode($request->data_detail);
                    $scanSampelTc->status = 'lengkap';
                    $scanSampelTc->keterangan = $request->keterangan ?? null;
                    $scanSampelTc->kondisi_sampel = $kondisi_sampel ?? null;
                    $scanSampelTc->dokumentasi_lainya = $dokumentasi_lainya ?? null;
                    $scanSampelTc->filename = json_encode([$kondisi_sampel, $dokumentasi_lainnya]);
                    $scanSampelTc->created_at = Carbon::now();
                    $scanSampelTc->created_by = $this->karyawan;
                    $scanSampelTc->save();
                }

                $order_detail = OrderDetail::where('no_sampel', $scanSampelTc->no_sampel)->where('is_active', true)->first();
                if ($order_detail) {
                    $order_detail->tanggal_terima = Carbon::now()->format('Y-m-d');
                    $order_detail->save();
                }
            }

            DB::commit();

            return response()->json(["message" => "Berhasil disimpan", "code" => 200], 200);
        } catch (\Exception $th) {
            DB::rollBack();
            return response()->json(["message" => $th->getMessage(), 'getLine' => $th->getLine(), 'getFile' => $th->getFile(), "code" => 500], 500);
        }
    }

    protected function processAndSaveFile($base64File, $path, $prefix = null, $no_sampel)
    {
        try {
            // Extract file information from base64 string
            $fileData = $this->extractBase64FileData($base64File);

            if (!$fileData) {
                return response()->json([
                    'success' => false,
                    'message' => 'Format base64 tidak valid.'
                ], 401);
            }

            $fileType = $fileData['type'];
            $fileExtension = $fileData['extension'];
            $fileContent = $fileData['content'];

            $allowedExtensions = ['pdf', 'jpg', 'jpeg', 'png'];

            if (!in_array(strtolower($fileExtension), $allowedExtensions)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Format file tidak didukung. Hanya PDF, JPG, JPEG, dan PNG yang diizinkan.'
                ], 401);
            }

            // Generate filename
            $no_sampel = str_replace('/', '_', $no_sampel);
            $fileName = $prefix . '-' . $no_sampel . '_' . Carbon::now()->format('Ymdhis') . '_' . time() . '.' . $fileExtension;
            $fullPath = public_path($path . $fileName);

            // Decode base64 content
            $decodedContent = base64_decode($fileContent);

            if ($decodedContent === false) {
                return [
                    'success' => false,
                    'message' => 'Gagal decode base64 content'
                ];
            }

            // Validate file content
            if (empty($decodedContent)) {
                return [
                    'success' => false,
                    'message' => 'File content kosong'
                ];
            }


            $bytesWritten = file_put_contents($fullPath, $decodedContent);

            if ($bytesWritten === false) {
                return [
                    'success' => false,
                    'message' => 'Gagal menyimpan file'
                ];
            }

            if (!file_exists($fullPath)) {
                return [
                    'success' => false,
                    'message' => 'File tidak tersimpan dengan benar'
                ];
            }

            if (filesize($fullPath) === 0) {
                unlink($fullPath);
                return [
                    'success' => false,
                    'message' => 'File tersimpan dengan ukuran 0 bytes'
                ];
            }

            return [
                'success' => true,
                'filename' => $fileName,
                'bytes_written' => $bytesWritten
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Extract data from base64 file string
     */
    protected function extractBase64FileData($base64String)
    {
        if (strpos($base64String, ';base64,') === false) {
            return false;
        }

        // Get file data
        list($fileInfo, $fileContent) = explode(';base64,', $base64String);

        // Get file type
        list(, $fileType) = explode(':', $fileInfo);

        // Get file extension
        $fileExtension = $this->getExtensionFromMimeType($fileType);

        if (!$fileExtension) {
            return false;
        }

        return [
            'type' => $fileType,
            'extension' => $fileExtension,
            'content' => $fileContent
        ];
    }

    /**
     * Get file extension from mime type
     */
    protected function getExtensionFromMimeType($mimeType)
    {
        $mimeExtensionMap = [
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
        ];

        return $mimeExtensionMap[$mimeType] ?? null;
    }
}
