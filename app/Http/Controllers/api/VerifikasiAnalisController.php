<?php

namespace App\Http\Controllers\api;

date_default_timezone_set('Asia/Jakarta');

use App\Http\Controllers\Controller;
use App\Models\DataKodeAnalisa;
use App\Models\LogLabelAnalisa;
use App\Models\OrderDetail;
use App\Models\ScanSampelAnalis;
use App\Models\ScanSampelTc;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mpdf;
use Yajra\Datatables\Datatables;

class VerifikasiAnalisController extends Controller
{
    /**
     * Daftar scan analis (1 baris / no_sampel).
     * Query dioptimasi: filter tanggal dulu, join agregat terbatas, tanpa JSON data.
     */
    public function index(Request $request)
    {
        $day = Carbon::parse($request->input('date', Carbon::today()->format('Y-m-d')))->startOfDay();
        $dayStart = $day->format('Y-m-d H:i:s');
        $dayEnd = $day->copy()->addDay()->format('Y-m-d H:i:s');

        $this->ensureLabelLogTable();

        // Batasi join hanya ke sampel yang di-scan analis pada tanggal filter
        $dayScan = DB::table('scan_sampel_analis')
            ->select('no_sampel')
            ->where('is_active', true)
            ->where('created_at', '>=', $dayStart)
            ->where('created_at', '<', $dayEnd);

        $samplingMeta = DB::table('order_detail as od')
            ->joinSub($dayScan, 'ds', function ($join) {
                $join->on('ds.no_sampel', '=', 'od.no_sampel');
            })
            ->where('od.is_active', true)
            ->whereNotNull('od.tanggal_sampling')
            ->groupBy('od.no_sampel')
            ->select([
                'od.no_sampel',
                DB::raw('MIN(od.tanggal_sampling) as tanggal_sampling'),
            ]);

        $tcMeta = DB::table('scan_sampel_tc as tc')
            ->joinSub($dayScan, 'ds', function ($join) {
                $join->on('ds.no_sampel', '=', 'tc.no_sampel');
            })
            ->groupBy('tc.no_sampel')
            ->select([
                'tc.no_sampel',
                DB::raw('MIN(tc.created_at) as created_at'),
            ]);

        $kodeMeta = DB::table('data_kode_analisa as k')
            ->joinSub($dayScan, 'ds', function ($join) {
                $join->on('ds.no_sampel', '=', 'k.no_sampel');
            })
            ->groupBy('k.no_sampel')
            ->select([
                'k.no_sampel',
                DB::raw("GROUP_CONCAT(DISTINCT CONCAT(k.kode_analisa, ' - ', k.no_urut) ORDER BY k.id SEPARATOR ', ') as kode_analisa"),
                DB::raw('COUNT(*) as count_kode_analisa'),
            ]);

        $logMeta = DB::table('log_label_analisa as l')
            ->joinSub($dayScan, 'ds', function ($join) {
                $join->on('ds.no_sampel', '=', 'l.no_sampel');
            })
            ->groupBy('l.no_sampel')
            ->select([
                'l.no_sampel',
                DB::raw("SUM(l.aksi = 'generate') as count_generate"),
                DB::raw("SUM(l.aksi = 'print') as count_print"),
                DB::raw("SUM(l.aksi = 'download') as count_download"),
                DB::raw("MAX(CASE WHEN l.aksi = 'generate' AND l.filename IS NOT NULL AND l.filename != '' THEN 1 ELSE 0 END) as has_label_generated"),
                DB::raw("MAX(CASE WHEN l.aksi = 'print' THEN 1 ELSE 0 END) as label_tercetak"),
            ]);

        $waktuSamplingSql = "CONCAT(DATE(sm.tanggal_sampling), ' 00:00:00')";
        $durasiMenitSql = "TIMESTAMPDIFF(MINUTE, {$waktuSamplingSql}, tc.created_at)";

        // Jangan select kolom JSON `data` di index (berat)
        $data = ScanSampelAnalis::query()
            ->from('scan_sampel_analis')
            ->select([
                'scan_sampel_analis.id',
                'scan_sampel_analis.no_sampel',
                'scan_sampel_analis.status',
                'scan_sampel_analis.created_by',
                'scan_sampel_analis.created_at',
                'scan_sampel_analis.updated_by',
                'scan_sampel_analis.updated_at',
                DB::raw("{$waktuSamplingSql} as waktu_sampling"),
                'tc.created_at as waktu_scanned_tc',
                DB::raw("{$durasiMenitSql} as durasi_perjalanan"),
                DB::raw('COALESCE(lg.label_tercetak, 0) as label_tercetak'),
                DB::raw('COALESCE(lg.has_label_generated, 0) as has_label_generated'),
                DB::raw('COALESCE(lg.count_generate, 0) as count_generate'),
                DB::raw('COALESCE(lg.count_print, 0) as count_print'),
                DB::raw('COALESCE(lg.count_download, 0) as count_download'),
                DB::raw('COALESCE(kd.count_kode_analisa, 0) as count_kode_analisa'),
                'kd.kode_analisa',
            ])
            ->leftJoinSub($samplingMeta, 'sm', function ($join) {
                $join->on('sm.no_sampel', '=', 'scan_sampel_analis.no_sampel');
            })
            ->leftJoinSub($tcMeta, 'tc', function ($join) {
                $join->on('tc.no_sampel', '=', 'scan_sampel_analis.no_sampel');
            })
            ->leftJoinSub($kodeMeta, 'kd', function ($join) {
                $join->on('kd.no_sampel', '=', 'scan_sampel_analis.no_sampel');
            })
            ->leftJoinSub($logMeta, 'lg', function ($join) {
                $join->on('lg.no_sampel', '=', 'scan_sampel_analis.no_sampel');
            })
            ->where('scan_sampel_analis.is_active', true)
            ->where('scan_sampel_analis.created_at', '>=', $dayStart)
            ->where('scan_sampel_analis.created_at', '<', $dayEnd);

        return Datatables::of($data)
            ->orderColumn('id', 'scan_sampel_analis.id $1')
            ->orderColumn('no_sampel', 'scan_sampel_analis.no_sampel $1')
            ->orderColumn('status', 'scan_sampel_analis.status $1')
            ->orderColumn('created_by', 'scan_sampel_analis.created_by $1')
            ->orderColumn('created_at', 'scan_sampel_analis.created_at $1')
            ->editColumn('label_tercetak', fn ($row) => (int) $row->label_tercetak)
            ->editColumn('has_label_generated', fn ($row) => (int) $row->has_label_generated)
            ->editColumn('count_generate', fn ($row) => (int) $row->count_generate)
            ->editColumn('count_print', fn ($row) => (int) $row->count_print)
            ->editColumn('count_download', fn ($row) => (int) $row->count_download)
            ->editColumn('count_kode_analisa', fn ($row) => (int) $row->count_kode_analisa)
            ->filterColumn('no_sampel', function ($query, $keyword) {
                $query->where('scan_sampel_analis.no_sampel', 'like', "%{$keyword}%");
            })
            ->filterColumn('kode_analisa', function ($query, $keyword) {
                $query->where('kd.kode_analisa', 'like', "%{$keyword}%");
            })
            ->filterColumn('status', function ($query, $keyword) {
                $query->where('scan_sampel_analis.status', 'like', "%{$keyword}%");
            })
            ->filterColumn('created_by', function ($query, $keyword) {
                $query->where('scan_sampel_analis.created_by', 'like', "%{$keyword}%");
            })
            ->filterColumn('created_at', function ($query, $keyword) {
                $query->whereRaw("DATE_FORMAT(scan_sampel_analis.created_at, '%d/%m/%Y %H:%i') like ?", ["%{$keyword}%"]);
            })
            ->filterColumn('waktu_sampling', function ($query, $keyword) {
                $query->whereRaw("DATE_FORMAT(sm.tanggal_sampling, '%d/%m/%Y') like ?", ["%{$keyword}%"]);
            })
            ->filterColumn('durasi_perjalanan', function ($query, $keyword) use ($durasiMenitSql) {
                $query->whereRaw("CAST({$durasiMenitSql} as CHAR) like ?", ["%{$keyword}%"]);
            })
            ->filterColumn('label_tercetak', function ($query, $keyword) {
                $kw = strtolower(trim($keyword));
                if (in_array($kw, ['ya', '1', 'sudah', 'tercetak'], true)) {
                    $query->whereRaw('COALESCE(lg.label_tercetak, 0) = 1');
                } elseif (in_array($kw, ['belum', '0', 'tidak'], true)) {
                    $query->whereRaw('COALESCE(lg.label_tercetak, 0) = 0');
                }
            })
            ->make(true);
    }

    /**
     * Detail sampel: botol dari scan analis + daftar Kode Analisa (multi tanpa duplikasi baris).
     */
    public function detail(Request $request)
    {
        try {
            $noSampel = trim((string) $request->input('no_sampel', ''));
            if ($noSampel === '') {
                return response()->json(['message' => 'No. Sampel wajib diisi', 'code' => 422], 422);
            }

            $scan = ScanSampelAnalis::where('no_sampel', $noSampel)
                ->where('is_active', true)
                ->first();

            if (!$scan) {
                return response()->json(['message' => 'Data scan analis tidak ditemukan', 'code' => 404], 404);
            }

            $botol = json_decode($scan->data ?? '[]', true);
            if (!is_array($botol)) {
                $botol = [];
            }

            $kodeRows = DataKodeAnalisa::where('no_sampel', $noSampel)
                ->orderBy('jenis_botol')
                ->orderBy('id')
                ->get()
                ->map(function ($row) {
                    return [
                        'id' => $row->id,
                        'jenis_botol' => $row->jenis_botol,
                        'id_parameter' => $row->id_parameter,
                        'nama_parameter' => $row->nama_parameter,
                        'kode_analisa' => $row->kode_analisa,
                        'no_urut' => $row->no_urut,
                        'kode_lengkap' => $row->kode_lengkap,
                        'tanggal_scanned' => $row->tanggal_scanned,
                    ];
                })
                ->values();

            $tc = ScanSampelTc::where('no_sampel', $noSampel)->first();
            $order = OrderDetail::where('no_sampel', $noSampel)->where('is_active', true)->first();

            return response()->json([
                'message' => 'OK',
                'data' => [
                    'scan' => $scan,
                    'botol' => array_values($botol),
                    'kode_analisa' => $kodeRows,
                    'waktu_scanned_tc' => $tc ? $tc->created_at : null,
                    'tanggal_sampling' => $order ? $order->tanggal_sampling : null,
                    'kategori' => ($order && $order->kategori_2)
                        ? $order->kategori_2
                        : ($tc ? $tc->kategori : null),
                ],
                'code' => 200,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
                'code' => 500,
            ], 500);
        }
    }

    public function generateLabel(Request $request)
    {
        try {
            $noSampel = trim((string) $request->input('no_sampel', ''));
            if ($noSampel === '') {
                return response()->json(['message' => 'No. Sampel wajib diisi', 'code' => 422], 422);
            }

            $scan = ScanSampelAnalis::where('no_sampel', $noSampel)
                ->where('is_active', true)
                ->first();
            if (!$scan) {
                return response()->json(['message' => 'Data scan analis tidak ditemukan', 'code' => 404], 404);
            }

            $kodeRows = DataKodeAnalisa::where('no_sampel', $noSampel)
                ->orderBy('jenis_botol')
                ->orderBy('id')
                ->get();

            if ($kodeRows->isEmpty()) {
                return response()->json([
                    'message' => 'Kode Analisa belum tersedia untuk sampel ' . $noSampel . '. Generate label dibatalkan.',
                    'code' => 422,
                ], 422);
            }

            $labels = $this->buildAnalisaLabelsFromKode($kodeRows, $scan);
            if (empty($labels)) {
                return response()->json([
                    'message' => 'Tidak ada data Kode Analisa yang bisa dicetak',
                    'code' => 404,
                ], 404);
            }

            // 2 kolom × 58mm (thermal), teks center, font Arial
            $pageWidth = 116; // 2 x 58mm
            $pageHeight = $this->estimateLabelHeightMm();
            $margins = [
                'margin_left' => 0,
                'margin_right' => 0,
                'margin_top' => 1,
                'margin_bottom' => 1,
            ];
            $mpdf = new Mpdf(array_merge([
                'mode' => 'utf-8',
                'format' => [$pageWidth, $pageHeight],
                'default_font' => 'arial',
                'margin_header' => 0,
                'margin_footer' => 0,
            ], $margins));
            $mpdf->SetAutoPageBreak(false);

            $rows = array_chunk(array_values($labels), 2);
            foreach ($rows as $i => $pair) {
                if ($i > 0) {
                    $mpdf->AddPageByArray([
                        'orientation' => 'P',
                        'sheet-size' => [$pageWidth, $pageHeight],
                        'margin-left' => $margins['margin_left'],
                        'margin-right' => $margins['margin_right'],
                        'margin-top' => $margins['margin_top'],
                        'margin-bottom' => $margins['margin_bottom'],
                    ]);
                }

                $mpdf->WriteHTML(view('pdf.label_analisa', [
                    'labels' => $pair,
                ])->render());
            }

            $safeName = str_replace(['/', '\\'], '_', $noSampel);
            $filename = 'LABEL_ANALISA_' . $safeName . '_' . Carbon::now()->format('YmdHis') . '.pdf';
            $dir = public_path('label_analisa');
            if (!file_exists($dir)) {
                mkdir($dir, 0777, true);
                @chmod($dir, 0777);
            }
            $mpdf->Output($dir . '/' . $filename, \Mpdf\Output\Destination::FILE);

            $this->writeLabelLog($noSampel, 'generate', $filename, [
                'jumlah_label' => count($labels),
                'jumlah_kode' => $kodeRows->count(),
                'sumber' => 'data_kode_analisa',
                'hasil' => 'success',
            ]);

            return response()->json([
                'message' => 'Label Analisa berhasil digenerate',
                'data' => $filename,
                'path' => 'label_analisa/' . $filename,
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

            // View sengaja tidak dicatat di histori
            if ($noSampel === '' || !in_array($aksi, ['generate', 'download', 'print'], true)) {
                return response()->json(['message' => 'Payload log tidak valid', 'code' => 422], 422);
            }

            $this->writeLabelLog($noSampel, $aksi, $filename, [
                'source' => $request->input('source', 'web'),
                'hasil' => $request->input('hasil', 'success'),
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
            $log = LogLabelAnalisa::where('no_sampel', $noSampel)
                ->where('aksi', 'generate')
                ->whereNotNull('filename')
                ->orderBy('id', 'desc')
                ->first();

            if (!$log || empty($log->filename)) {
                return response()->json(['message' => 'Label Analisa belum digenerate', 'data' => null, 'code' => 404], 404);
            }

            $path = public_path('label_analisa/' . $log->filename);
            if (!file_exists($path)) {
                return response()->json(['message' => 'File label tidak ditemukan', 'data' => null, 'code' => 404], 404);
            }

            return response()->json([
                'message' => 'OK',
                'data' => $log->filename,
                'path' => 'label_analisa/' . $log->filename,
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
            $logs = LogLabelAnalisa::where('no_sampel', $noSampel)
                ->whereIn('aksi', ['generate', 'download', 'print'])
                ->orderBy('id', 'desc')
                ->limit(200)
                ->get(['id', 'no_sampel', 'aksi', 'filename', 'meta', 'created_by', 'created_at']);

            $summary = [
                'generate' => (int) LogLabelAnalisa::where('no_sampel', $noSampel)->where('aksi', 'generate')->count(),
                'print' => (int) LogLabelAnalisa::where('no_sampel', $noSampel)->where('aksi', 'print')->count(),
                'download' => (int) LogLabelAnalisa::where('no_sampel', $noSampel)->where('aksi', 'download')->count(),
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

    /**
     * @param \Illuminate\Support\Collection|DataKodeAnalisa[] $kodeRows
     */
    private function buildAnalisaLabelsFromKode($kodeRows, ScanSampelAnalis $scan): array
    {
        $labels = [];
        $baseDate = $scan->created_at
            ? Carbon::parse($scan->created_at)
            : Carbon::now('Asia/Jakarta');

        foreach ($kodeRows as $row) {
            $tanggal = $row->tanggal_scanned
                ? Carbon::parse($row->tanggal_scanned)
                : $baseDate->copy();

            $labels[] = [
                'hari_tanggal' => $this->formatHariTanggal($tanggal),
                'kode_lengkap' => $row->kode_lengkap,
                'jenis_botol' => (string) ($row->jenis_botol ?: '-'),
                'nama_parameter' => (string) ($row->nama_parameter ?: '-'),
                'no_sampel' => (string) $row->no_sampel,
            ];
        }

        return $labels;
    }

    /** Format contoh: SEL 01/12 */
    private function formatHariTanggal(Carbon $date): string
    {
        $map = [
            0 => 'MIN',
            1 => 'SEN',
            2 => 'SEL',
            3 => 'RAB',
            4 => 'KAM',
            5 => 'JUM',
            6 => 'SAB',
        ];
        $hari = $map[(int) $date->dayOfWeek] ?? 'ISL';
        return $hari . ' ' . $date->format('d/m');
    }

    private function estimateLabelHeightMm(): float
    {
        // Tinggi page ≈ tinggi box 28mm + margin atas/bawah
        return 30.0;
    }

    private function writeLabelLog(string $noSampel, string $aksi, $filename = null, array $meta = []): void
    {
        $this->ensureLabelLogTable();
        LogLabelAnalisa::create([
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
        if (Schema::hasTable('log_label_analisa')) {
            return;
        }

        Schema::create('log_label_analisa', function ($table) {
            $table->bigIncrements('id');
            $table->string('no_sampel', 100);
            $table->string('aksi', 20);
            $table->string('filename', 255)->nullable();
            $table->json('meta')->nullable();
            $table->string('created_by', 100)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['no_sampel', 'aksi'], 'idx_log_label_analisa_sampel_aksi');
        });
    }
}
