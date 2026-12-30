<?php
namespace App\Http\Controllers\api;
use App\Jobs\ApproveWsParameterJob;
use App\Helpers\HelperSatuan;
use App\Http\Controllers\Controller;
use App\Models\DataLapanganDebuPersonal;
use App\Models\DataLapanganErgonomi;
use App\Models\DataLapanganMedanLM;
use App\Models\DataLapanganSinarUV;
use App\Models\DebuPersonalHeader;
use App\Models\DetailLingkunganHidup;
use App\Models\DirectLainHeader;
use App\Models\ErgonomiHeader;
use App\Models\HistoryAppReject;
use App\Models\LingkunganHeader;
use App\Models\MasterBakumutu;
use App\Models\MasterKaryawan;
use App\Models\MasterRegulasi;
use App\Models\MdlUdara;
use App\Models\MedanLmHeader;
use App\Models\MicrobioHeader;
use App\Models\OrderDetail;
use App\Models\PartikulatHeader;
use App\Models\SinarUvHeader;
use App\Models\Subkontrak;
use App\Models\Parameter;
use App\Services\AnalystFormula;
use App\Services\MdlUdaraService;
use App\Services\WsFinalUdaraLingkunganKerjaDetailService;
use App\Services\WsFinalResultEditLogService;
use App\Models\WsValueLingkungan;
use App\Models\WsValueUdara;
use Carbon\Carbon;
use Datatables;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class WsFinalUdaraUdaraLingkunganKerjaController extends Controller
{
    private $categoryLingkunganKerja = [11, 27];

    public function index(Request $request)
    {
        $data = \App\Services\WsFinalApprovalService::appendProgressAndFilter(
            $this->collectLingkunganKerjaRows($request),
            $request
        );

        return Datatables::of($data)->make(true);
    }

    public function tabCounts(Request $request)
    {
        try {
            $data = \App\Services\WsFinalApprovalService::appendProgressAndFilter(
                $this->collectLingkunganKerjaRows($request),
                $request
            );
            $data = $this->filterByColumnSearch($data, $request);
            $tested = 0;
            $notTested = 0;
            foreach ($data as $item) {
                if ($this->isProgressComplete($item->progress ?? '')) {
                    $tested++;
                } else {
                    $notTested++;
                }
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'tested' => $tested,
                    'not_tested' => $notTested,
                ],
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'data' => [],
            ], 500);
        }
    }

    private function collectLingkunganKerjaRows(Request $request)
    {
        return OrderDetail::select(
            DB::raw('MAX(id) as max_id'),
            DB::raw("GROUP_CONCAT(DISTINCT id SEPARATOR ', ') as id"),
            DB::raw("GROUP_CONCAT(DISTINCT no_sampel SEPARATOR ', ') as no_sampel"),
            DB::raw("GROUP_CONCAT(DISTINCT tanggal_sampling SEPARATOR ', ') as tanggal_sampling"),
            DB::raw("GROUP_CONCAT(DISTINCT tanggal_terima SEPARATOR ', ') as tanggal_terima"),
            DB::raw("GROUP_CONCAT(DISTINCT no_order SEPARATOR ', ') as no_order"),
            DB::raw("GROUP_CONCAT(DISTINCT no_quotation SEPARATOR ', ') as no_quotation"),
            DB::raw("GROUP_CONCAT(DISTINCT nama_perusahaan SEPARATOR ', ') as nama_perusahaan"),
            DB::raw("GROUP_CONCAT(DISTINCT konsultan SEPARATOR ', ') as konsultan"),
            'cfr',
            DB::raw("GROUP_CONCAT(DISTINCT kategori_1 SEPARATOR ', ') as kategori_1"),
            DB::raw("GROUP_CONCAT(DISTINCT kategori_2 SEPARATOR ', ') as kategori_2"),
            DB::raw("GROUP_CONCAT(DISTINCT kategori_3 SEPARATOR ', ') as kategori_3"),
            DB::raw("GROUP_CONCAT(DISTINCT regulasi SEPARATOR '; ') as regulasi"),
            DB::raw("GROUP_CONCAT(DISTINCT parameter SEPARATOR '; ') as parameter"),
            DB::raw("GROUP_CONCAT(DISTINCT keterangan_1 SEPARATOR ', ') as keterangan_1")
        )
            ->where('is_active', 1)
            ->where('kategori_2', '4-Udara')
            ->whereIn('kategori_3', ['27-Udara Lingkungan Kerja'])
            ->where('status', 0)
            ->whereNotNull('tanggal_terima')
            ->whereJsonDoesntContain('parameter', ['318;Psikologi'])
            ->whereJsonDoesntContain('parameter', ['230;Ergonomi'])
            ->when($request->filled('year'), function ($q) use ($request) {
                return $q->whereYear('tanggal_sampling', $request->year);
            })
            ->groupBy('cfr')
            ->orderBy('tanggal_sampling')
            ->get();
    }

    private function isProgressComplete($progress)
    {
        $parts = array_map('trim', explode('/', (string) $progress, 2));
        if (count($parts) !== 2) {
            return false;
        }

        $tested = (int) $parts[0];
        $total = (int) $parts[1];

        return $total > 0 && $tested === $total;
    }

    private function filterByColumnSearch($data, Request $request)
    {
        $columns = $request->input('columns', []);
        if (!is_array($columns)) {
            return $data;
        }

        foreach ($columns as $column) {
            $keyword = $column['search']['value'] ?? '';
            if (!is_string($keyword) || $keyword === '') {
                continue;
            }
            $searchable = $column['searchable'] ?? true;
            if ($searchable === false || $searchable === 'false' || $searchable === '0' || $searchable === 0) {
                continue;
            }
            $name = $column['data'] ?? '';
            if (!is_string($name) || $name === '') {
                continue;
            }

            $needle = mb_strtolower($keyword);
            $data = $data->filter(function ($row) use ($name, $needle) {
                $value = data_get($row, $name);
                if ($value === null || is_array($value)) {
                    return false;
                }

                return mb_strpos(mb_strtolower((string) $value), $needle) !== false;
            })->values();
        }

        return $data;
    }

    public function handleDataDetail(Request $request)
    {
        $data = OrderDetail::where('is_active', 1)
            ->where('kategori_2', '4-Udara')
            ->whereIn('kategori_3', ['27-Udara Lingkungan Kerja'])
            ->where('status', 0)
            ->whereNotNull('tanggal_terima')
            ->where('id', $request->id)
            ->first();
        return response()->json(
            [
                'data' => $data,
                'message' => 'Data retrieved successfully',
            ],
            200
        );
    }

    public function getDetailCfr(Request $request)
    {
        $data = OrderDetail::where('cfr', $request->cfr)
            ->where('status', 0)
            ->orderByDesc('id')
            ->get()
            ->map(function ($item) {
                $item->getAnyHeaderUdara();
                return $item;
            })
            ->values()
            ->map(function ($item) {
                $item->getAnyDataLapanganUdara();
                return $item;
            });
        return response()->json(
            [
                'data' => $data,
                'message' => 'Data retrieved successfully',
            ],
            200
        );
    }

    public function convertHourToMinute($hour)
    {
        $minutes = $hour * 60;
        return $minutes;
    }

    public function detail(Request $request)
    {
        try {
            $parameters     = json_decode(html_entity_decode($request->parameter), true);
            $parameterArray = is_array($parameters) ? array_map('trim', explode(';', $parameters[0])) : [];
            // ERGONOMI
            if ($parameterArray[1] == 'Ergonomi') {
                $data = ErgonomiHeader::with('datalapangan')
                    ->where('no_sampel', $request->no_sampel)
                    ->where('is_approve', true)
                    ->where('is_active', true)
                    ->select('*') // pastikan select ada
                    ->addSelect(DB::raw("'ergonomi' as data_type"));
                return Datatables::of($data)->make(true);
            } else if ($parameterArray[1] == 'Sinar UV') {
                $data = SinarUvHeader::with('datalapangan', 'ws_udara', "order_detail")
                    ->where('no_sampel', $request->no_sampel)
                    ->where('is_approved', true)
                    ->where('is_active', true)
                    ->select('*')
                    ->addSelect(DB::raw("'sinar_uv' as data_type"))
                    ->get();
                foreach ($data as $item) {
                    $waktu = $item->datalapangan->waktu_pemaparan ?? null;
                    if ($waktu !== null) {
                        if ($waktu >= 1 && $waktu < 5) {
                            $item->nab = 0.05;
                        } elseif ($waktu >= 5 && $waktu < 10) {
                            $item->nab = 0.01;
                        } elseif ($waktu >= 10 && $waktu < 15) {
                            $item->nab = 0.005;
                        } elseif ($waktu >= 15 && $waktu < 30) {
                            $item->nab = 0.0033;
                        } elseif ($waktu >= 30 && $waktu < 60) {
                            $item->nab = 0.0017;
                        } elseif ($waktu >= 60 && $waktu < 120) {
                            $item->nab = 0.0008;
                        } elseif ($waktu >= 120 && $waktu < 240) {
                            $item->nab = 0.0004;
                        } elseif ($waktu >= 240 && $waktu < 480) {
                            $item->nab = 0.0002;
                        } elseif ($waktu >= 480) {
                            $item->nab = 0.0001;
                        } else {
                            $item->nab = null;
                        }
                    } else {
                        $item->nab = null;
                    }
                    $regulasi     = json_decode($item->order_detail->regulasi);
                    $item->method = $regulasi ? explode('-', $regulasi[0])[1] : null;
                }
                return Datatables::of($data)->make(true);
            } else if ($parameterArray[1] == 'Medan Magnit Statis' || $parameterArray[1] == 'Medan Listrik' || $parameterArray[1] == 'Power Density') {
                $data = MedanLmHeader::with('datalapangan', 'ws_udara')
                    ->where('no_sampel', $request->no_sampel)
                    ->where('is_approve', true)
                    ->where('is_active', true)
                    ->select('*')
                    ->addSelect(DB::raw("'medan_lm' as data_type"))->get();
                foreach ($data as $item) {
                    $regulasi     = json_decode($item->orderDetail->regulasi);
                    $item->method = $regulasi ? explode('-', $regulasi[0])[1] : null;
                }
                return Datatables::of($data)->make(true);
            }
            $directData = DirectLainHeader::with(['ws_udara'])
                ->where('no_sampel', $request->no_sampel)
                ->where('is_approve', 1)
                ->where('status', 0)
                ->select('id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active')
                ->addSelect(DB::raw("'direct' as data_type"))
                ->get();
            $directData = app(\App\Services\HasilDirectUdaraReader::class)->hydrate($directData);
            $partikulat = PartikulatHeader::with(['ws_udara'])
                ->where('no_sampel', $request->no_sampel)
                ->where('is_approve', 1)
                ->where('status', 0)
                ->select('id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active')
                ->addSelect(DB::raw("'partikulat' as data_type"))
                ->get();
            $partikulat = app(\App\Services\HasilDirectUdaraReader::class)->hydrate($partikulat);
            $lingkunganData = LingkunganHeader::with('ws_udara', 'ws_value_linkungan')
                ->where('no_sampel', $request->no_sampel)
                ->where('is_approved', 1)
                ->where('status', 0)
                ->select('id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approved', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active', 'note')
                ->addSelect(DB::raw("'lingkungan' as data_type"))
                ->get();
            $lingkunganData = app(\App\Services\HasilDirectUdaraReader::class)->hydrate($lingkunganData);
            $subkontrak = Subkontrak::with(['ws_udara'])
                ->where('no_sampel', $request->no_sampel)
                ->where('is_approve', 1)
                ->select('id', 'no_sampel', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'lhps as status', 'is_active')
                ->addSelect(DB::raw("'subKontrak' as data_type"))
                ->get();
            $microbio = MicrobioHeader::with(['ws_udara'])
                ->where('no_sampel', $request->no_sampel)
                ->where('is_approved', 1)
                ->where('status', 0)
                ->select('id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approved', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active')
                ->addSelect(DB::raw("'microbio' as data_type"))
                ->get();
            $debuPersonal = DebuPersonalHeader::with(['ws_udara'])
                ->where('no_sampel', $request->no_sampel)
                ->where('is_approved', 1)
                ->where('is_active', 1)
                ->select('id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approved', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active')
                ->addSelect(DB::raw("'debu_personal' as data_type"))
                ->get();
            $combinedData = collect()
                ->merge($lingkunganData)
                ->merge($subkontrak)
                ->merge($partikulat)
                ->merge($directData)
                ->merge($microbio)
                ->merge($debuPersonal);
            $processedData = $combinedData->map(function ($item) {
                switch ($item->data_type) {
                    case 'lingkungan':
                        $item->source = 'Lingkungan';
                        break;
                    case 'subKontrak':
                        $item->source = 'Subkontrak';
                        break;
                    case 'direct':
                        $item->source = 'Direct Lain';
                        break;
                    case 'partikulat':
                        $item->source = 'Partikulat';
                        break;
                    case 'microbio':
                        $item->source = 'Mikrobiologi';
                        break;
                    case 'debu_personal':
                        $item->source = 'Debu Personal';
                        break;
                }
                return $item;
            });
            // $id_regulasi = explode("-", json_decode($request->regulasi)[0])[0];
            $id_regulasi = $request->regulasi;
            foreach ($processedData as $item) {
                $dataLapangan = DetailLingkunganHidup::where('no_sampel', $item->no_sampel)
                    ->select('durasi_pengambilan')
                    ->where('parameter', $item->parameter)
                    ->first();
                $bakuMutu = MasterBakumutu::where("parameter", $item->parameter)
                    ->where('id_regulasi', $id_regulasi)
                    ->where('is_active', 1)
                    ->select('baku_mutu', 'satuan', 'method', 'nama_header')
                    ->first();
                $item->durasi      = $dataLapangan->durasi_pengambilan ?? null;
                $item->satuan      = $bakuMutu->satuan ?? null;
                $item->baku_mutu   = $bakuMutu->baku_mutu ?? null;
                $item->method      = $bakuMutu->method ?? null;
                $item->nama_header = $bakuMutu->nama_header ?? null;
            }
            $getSatuan = new HelperSatuan;
            $parameters = collect(json_decode($request->parameter))->map(fn($item) => ['id' => explode(";", $item)[0], 'parameter' => explode(";", $item)[1]]);
            $mdlUdara = MdlUdaraService::loadForParameterIds($parameters->pluck('id'));
            $getHasilUji = fn ($index, $parameterId, $hasilUji) => MdlUdaraService::formatHasilUjiForDisplay(
                $hasilUji,
                (int) $index,
                $parameterId,
                $mdlUdara
            );

            $parameterHasKoreksi = [
				"SO2",
				"SO2 (6 Jam)",
				"SO2 (8 Jam)",
				"SO2 (24 Jam)",
				"NO2",
				"NO2 (6 Jam)",
				"NO2 (8 Jam)",
				"NO2 (24 Jam)",
				"O3",
				"O3 (8 Jam)",
				"TSP",
				"TSP (6 Jam)",
				"TSP (24 Jam)",
				"TSP (8 Jam)",
				"PM 10",
				"PM 10 (8 Jam)",
				"PM 10 (24 Jam)",
				"PM 2.5 (8 Jam)",
				"PM 2.5 (24 Jam)",
				"PM 2.5",
				"CO",
				"C O",
				"CO (24 Jam)",
				"CO (8 Jam)",
				"CO (6 Jam)",
			];
            return Datatables::of($processedData)
                ->addColumn('nilai_uji', function ($item) use ($getSatuan, $getHasilUji) {
                    // ambil satuan dan index (boleh null)
                    $satuan = $item->satuan ?? null;
                    $index  = $getSatuan->udara($satuan);
                    // pilih sumber hasil: ws_udara dulu, kalau ga ada pakai ws_value_linkungan
                    $source = $item->ws_udara ?? $item->ws_value_linkungan ?? null;
                    if (! $source) {
                        return 'noWs';
                    }
                    // pastikan array
                    $hasil = is_array($source) ? $source : $source->toArray();
                    // helper kecil: cek tersedia dan tidak kosong
                    $has = function ($key) use ($hasil) {
                        return isset($hasil[$key]) && $hasil[$key] !== null && $hasil[$key] !== '';
                    };
                    // jika index tidak diketahui, coba serangkaian fallback (dari paling prioritas ke paling umum)
                    if ($index === null) {
                        // 1) f_koreksi_c (tanpa nomor) lalu f_koreksi_c1..f_koreksi_c16
                        if ($has('f_koreksi_c')) return $getHasilUji(1, $item->id_parameter, $hasil['f_koreksi_c']);
                        for ($i = config('column_ws.ws_value_lingkungan.min'); $i <= config('column_ws.ws_value_lingkungan.max'); $i++) {
                            if ((int) $i === 0) {
                                continue;
                            }
                            $k = "f_koreksi_c{$i}";
                            if ($has($k)) {
                                return $getHasilUji($i + 1, $item->id_parameter, $hasil[$k]);
                            }
                        }
                        // 2) C (tanpa nomor) lalu C1..C16
                        if ($has('C')) {
                            return $getHasilUji(1, $item->id_parameter, $hasil['C']);
                        }
                        for ($i = config('column_ws.ws_value_lingkungan.min'); $i <= config('column_ws.ws_value_lingkungan.max'); $i++) {
                            $k = "C{$i}";
                            if ($has($k)) {
                                return $getHasilUji($i + 1, $item->id_parameter, $hasil[$k]);
                            }
                        }
                        // 3) f_koreksi_1..f_koreksi_17
                        for ($i = config('column_ws.ws_value_udara.min'); $i <= config('column_ws.ws_value_udara.max'); $i++) {
                            $k = "f_koreksi_{$i}";
                            if ($has($k)) {
                                return $getHasilUji($i, $item->id_parameter, $hasil[$k]);
                            }
                        }
                        // 4) hasil1..hasil17
                        for ($i = config('column_ws.ws_value_udara.min'); $i <= config('column_ws.ws_value_udara.max'); $i++) {
                            $k = "hasil{$i}";
                            if ($has($k)) {
                                return $getHasilUji($i, $item->id_parameter, $hasil[$k]);
                            }
                        }
                        // kalau semua gagal
                        return '-';
                    }
                    $CIndex = $index == 1 ? '' : $index - 1;
                    // bila index diketahui, cek urutan preferensi khusus index itu
                    $keysToTry = [
                        "f_koreksi_c{$index}",
                        "C{$CIndex}",
                        "f_koreksi_{$index}",
                        "hasil{$index}",
                    ];
                    if ($index == 17) {
                        foreach ($keysToTry as $k) {
                            if ($has($k)) {
                                return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                            }
                        }
                        foreach (['f_koreksi_c2', 'C2', 'f_koreksi_2', 'hasil2'] as $k) {
                            if ($has($k)) {
                                return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                            }
                        }
                    } elseif ($index == 15) {
                        foreach ($keysToTry as $k) {
                            if ($has($k)) {
                                return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                            }
                        }
                        foreach (['f_koreksi_c3', 'C3', 'f_koreksi_3', 'hasil3'] as $k) {
                            if ($has($k)) {
                                return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                            }
                        }
                    } elseif ($index == 16) {
                        foreach ($keysToTry as $k) {
                            if ($has($k)) {
                                return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                            }
                        }
                        foreach (['f_koreksi_c1', 'C1', 'f_koreksi_1', 'hasil1'] as $k) {
                            if ($has($k)) {
                                return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                            }
                        }
                    } else {
                        foreach ($keysToTry as $k) {
                            if ($has($k)) {
                                return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                            }
                        }
                        foreach (['f_koreksi_c1', 'C1', 'f_koreksi_1', 'hasil1'] as $k) {
                            if ($has($k)) {
                                return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                            }
                        }
                    }
                    return '-';
                })->addColumn("koreksi_udara", function($item) use ($parameterHasKoreksi) {
					return $parameterHasKoreksi;
				})->addColumn("index_satuan", function($item) use ($getSatuan) {
					$satuan = $item->satuan ?? null;
					return $getSatuan->udara($satuan);
				})
                ->make(true);
        } catch (\Throwable $th) {
            return response()->json(
                [
                    'message' => $th->getMessage(),
                ],
                401
            );
        }
    }

    public function detailLapangan(Request $request)
    {
        $parameterNames = [];
        if (is_array($request->parameter)) {
            foreach ($request->parameter as $param) {
                $paramParts = explode(';', $param);
                if (isset($paramParts[1])) {
                    $parameterNames[] = trim($paramParts[1]);
                }
            }
        }
        if ($request->kategori == 11) {
            $noOrder = explode('/', $request->no_sampel)[0] ?? null;
            $Lapangan = OrderDetail::where('no_order', $noOrder)->get();
            $lapangan2 = $Lapangan
                ->map(function ($item) {
                    return $item->no_sampel;
                })
                ->unique()
                ->sortBy(function ($item) {
                    return (int) explode('/', $item)[1];
                })
                ->values();
            $totLapangan = $lapangan2->count();
            try {
                $data = DetailLingkunganHidup::where('no_sampel', $request->no_sampel)->first();
                // $urutan = $lapangan2->search($data->no_sampel);
                // $urutanDisplay = $urutan + 1;
                // $data['urutan'] = "{$urutanDisplay}/{$totLapangan}";
                if ($data) {
                    return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
                } else {
                    return response()->json(['data' => [], 'message' => 'Data tidak ditemukan', 'success' => false, 'status' => 404]);
                }
            } catch (\Exception $ex) {
                dd($ex);
            }
        } elseif ($request->kategori == 27) {
            // $parameters = json_decode(html_entity_decode($request->parameter), true);
            try {
                $noOrder = explode('/', $request->no_sampel)[0] ?? null;
                $Lapangan = OrderDetail::where('no_order', $noOrder)->get();
                $lapangan2 = $Lapangan
                    ->map(function ($item) {
                        return $item->no_sampel;
                    })
                    ->unique()
                    ->sortBy(function ($item) {
                        return (int) explode('/', $item)[1];
                    })
                    ->values();
                $totLapangan = $lapangan2->count();
                // Cek apakah 'Ergonomi' ada dalam array
                if (in_array('Ergonomi', $parameterNames)) {
                    $data = DataLapanganErgonomi::where('no_sampel', $request->no_sampel)->first();
                    $urutan = $lapangan2->search($data->no_sampel);
                    $urutanDisplay = $urutan + 1;
                    $data['urutan'] = "{$urutanDisplay}/{$totLapangan}";
                    if ($data) {
                        $dataArray = $data->toArray();
                        $dataArray['parameter'] = 'Ergonomi';
                        return response()->json([
                            'data' => $dataArray,
                            'message' => 'Berhasil mendapatkan data',
                            'success' => true,
                            'status' => 200,
                        ]);
                    }
                } elseif (in_array('Sinar UV', $parameterNames)) {
                    $data = DataLapanganSinarUV::where('no_sampel', $request->no_sampel)->first();
                    $urutan = $lapangan2->search($data->no_sampel);
                    $urutanDisplay = $urutan + 1;
                    $data['urutan'] = "{$urutanDisplay}/{$totLapangan}";
                    if ($data) {
                        $dataArray = $data->toArray();
                        $dataArray['parameter'] = 'Sinar UV';
                        return response()->json([
                            'data' => $dataArray,
                            'message' => 'Berhasil mendapatkan data',
                            'success' => true,
                            'status' => 200,
                        ]);
                    }
                } elseif (in_array('Debu (P8J)', $parameterNames)) {
                    $data = DataLapanganDebuPersonal::where('no_sampel', $request->no_sampel)->first();
                    if ($data) {
                        $dataArray = $data->toArray();
                        $dataArray['parameter'] = 'Debu (P8J)';
                        return response()->json([
                            'data' => $dataArray,
                            'message' => 'Berhasil mendapatkan data',
                            'success' => true,
                            'status' => 200,
                        ]);
                    }
                } elseif (in_array('Medan Magnit Statis', $parameterNames) || in_array('Medan Listrik', $parameterNames) || in_array('Power Density', $parameterNames)) {
                    $data = DataLapanganMedanLM::where('no_sampel', $request->no_sampel)->first();
                    $urutan = $lapangan2->search($data->no_sampel);
                    $urutanDisplay = $urutan + 1;
                    $data['urutan'] = "{$urutanDisplay}/{$totLapangan}";
                    if ($data) {
                        $dataArray = $data->toArray();
                        switch (true) {
                            case in_array('Medan Magnit Statis', $parameterNames):
                                $dataArray['parameter'] = 'Medan Magnit Statis';
                                break;
                            case in_array('Medan Listrik', $parameterNames):
                                $dataArray['parameter'] = 'Medan Listrik';
                                break;
                            case in_array('Power Density', $parameterNames):
                                $dataArray['parameter'] = 'Power Density';
                                break;
                        }
                        return response()->json([
                            'data' => $dataArray,
                            'message' => 'Berhasil mendapatkan data',
                            'success' => true,
                            'status' => 200,
                        ]);
                    }
                } else {
                    $data = OrderDetail::withAnyDataLapangan()->where('no_sampel', $request->no_sampel)->where('is_active', true)->first();
                    if ($data && $data->anyDataLapangan) {
                        // anyDataLapangan sudah berisi relasi yang ada
                        return response()->json([
                            'data' => $data->anyDataLapangan,
                            'message' => 'Berhasil mendapatkan data',
                            'success' => true,
                            'status' => 200,
                        ]);
                    } else {
                        return response()->json([
                            'message' => 'Data lapangan tidak ditemukan',
                            'success' => false,
                            'status' => 404,
                        ]);
                    }
                }
            } catch (\Exception $ex) {
                dd($ex);
            }
        } else {
            $data = [];
        }
    }

    public function rejectAnalys(Request $request)
    {
        try {
            if (in_array($request->kategori, $this->categoryLingkunganKerja)) {
                if ($request->data_type == 'lingkungan') {
                    // Update data for 'lingkungan'
                    $data = LingkunganHeader::where('id', $request->id)->update([
                        'is_approved' => 0,
                        'notes_reject' => $request->note,
                        'rejected_by' => $this->karyawan,
                        'rejected_at' => Carbon::now(),
                    ]);
                } elseif ($request->data_type == 'subKontrak') {
                    $data = Subkontrak::where('id', $request->id)->update([
                        'is_approve' => 0,
                        'is_active' => 0,
                        'notes_reject' => $request->note,
                        'rejected_by' => $this->karyawan,
                        'rejected_at' => Carbon::now(),
                    ]);
                } elseif ($request->data_type == 'direct') {
                    // Update data for 'direct'
                    $data = DirectLainHeader::where('id', $request->id)->update([
                        'is_approve' => 0,
                        'notes_reject' => $request->note,
                        'rejected_by' => $this->karyawan,
                        'rejected_at' => Carbon::now(),
                    ]);
                } elseif ($request->data_type == 'medan_lm') {
                    // Update data for 'direct'
                    $data = MedanLmHeader::where('id', $request->id)->update([
                        'is_approve' => 0,
                        'notes_reject' => $request->note,
                        'rejected_by' => $this->karyawan,
                        'rejected_at' => Carbon::now(),
                    ]);
                } elseif ($request->data_type == 'debu_personal') {
                    // Update data for 'direct'
                    $data = DebuPersonalHeader::where('id', $request->id)->update([
                        'is_approved' => 0,
                        'notes_reject' => $request->note,
                        'rejected_by' => $this->karyawan,
                        'rejected_at' => Carbon::now(),
                    ]);
                } elseif ($request->data_type == 'sinar_uv') {
                    // Update data for 'direct'
                    $data = SinarUvHeader::where('id', $request->id)->update([
                        'is_approve' => 0,
                        'notes_reject' => $request->note,
                        'rejected_by' => $this->karyawan,
                        'rejected_at' => Carbon::now(),
                    ]);
                } elseif ($request->data_type == 'microbio') {
                    $data = MicrobioHeader::where('id', $request->id)->update([
                        'is_approved' => 0,
                        'notes_reject' => $request->note,
                        'rejected_by' => $this->karyawan,
                        'rejected_at' => Carbon::now(),
                    ]);
                } elseif ($request->data_type == 'partikulat') {
                    $data = PartikulatHeader::where('id', $request->id)->update([
                        'is_approve' => 0,
                        'notes_reject' => $request->note,
                        'rejected_by' => $this->karyawan,
                        'rejected_at' => Carbon::now(),
                    ]);
                } else {
                    // If neither 'lingkungan' nor 'direct', return an error message
                    return response()->json(['message' => 'Invalid data_type provided.'], 400);
                }
                if ($data) {
                    app(\App\Services\WsFinalUdaraApprovalService::class)->rejectParameterAction($request, $this->karyawan);
                    return response()->json(['message' => 'Berhasil, Silahkan Cek di Analys!', 'success' => true, 'status' => 200]);
                } else {
                    return response()->json(['message' => 'Gagal', 'success' => false, 'status' => 400]);
                }
            } else {
                $data = [];
            }
        } catch (\Exception $ex) {
            dd($ex);
        }
    }

    public function approveWSApi(Request $request)
    {
        $user = $request->attributes->get('user');
        $karyawan = $user && isset($user->karyawan) && $user->karyawan ? $user->karyawan->nama_lengkap : $request->header('token');
        $response = $this->approveWSApiCore($request);
        if ($request->id && method_exists($response, 'getStatusCode') && in_array($response->getStatusCode(), [200, 201], true)) {
            app(\App\Services\WsFinalUdaraApprovalService::class)->syncParameterAction($request, $karyawan);
        }

        return $response;
    }

    private function approveWSApiCore(Request $request)
    {
        $user = $request->attributes->get('user');
        $karyawan = $user && isset($user->karyawan) && $user->karyawan ? $user->karyawan->nama_lengkap : $request->header('token');

        if ($request->id) {
            if (in_array($request->kategori, $this->categoryLingkunganKerja)) {
                if ($request->data_type == 'lingkungan') {
                    $data = LingkunganHeader::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();
                    // dd($data);
                    if ($data) {
                        $cek = LingkunganHeader::where('id', $data->id)->first();
                        $cek->lhps = 0;
                        $cek->save();
                        return response()->json(
                            [
                                'message' => 'Data has ben Rejected',
                                'success' => true,
                                'status' => 201,
                            ],
                            201
                        );
                    } else {
                        $dat = LingkunganHeader::where('id', $request->id)->first();
                        $dat->lhps = 1;
                        $dat->save();

                        dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

                        return response()->json(
                            [
                                'message' => 'Data has ben Approved',
                                'success' => true,
                                'status' => 200,
                            ],
                            200
                        );
                    }
                } elseif ($request->data_type == 'subKontrak') {
                    $data = Subkontrak::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();
                    if ($data) {
                        $cek = Subkontrak::where('id', $data->id)->first();
                        $cek->lhps = 0;
                        $cek->save();
                        return response()->json(
                            [
                                'message' => 'Data has ben Rejected',
                                'success' => true,
                                'status' => 201,
                            ],
                            201
                        );
                    } else {
                        $dat = Subkontrak::where('id', $request->id)->first();
                        $dat->lhps = 1;
                        $dat->save();

                        dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

                        return response()->json(
                            [
                                'message' => 'Data has ben Approved',
                                'success' => true,
                                'status' => 200,
                            ],
                            200
                        );
                    }
                } elseif ($request->data_type == 'direct') {
                    $data = DirectLainHeader::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();
                    if ($data) {
                        $cek = DirectLainHeader::where('id', $data->id)->first();
                        $cek->lhps = 0;
                        $cek->save();
                        return response()->json(
                            [
                                'message' => 'Data has ben Rejected',
                                'success' => true,
                                'status' => 201,
                            ],
                            201
                        );
                    } else {
                        $dat = DirectLainHeader::where('id', $request->id)->first();
                        $dat->lhps = 1;
                        $dat->save();

                        dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

                        return response()->json(
                            [
                                'message' => 'Data has ben Approved',
                                'success' => true,
                                'status' => 200,
                            ],
                            200
                        );
                    }
                } elseif ($request->data_type == 'medan_lm') {
                    $data = MedanLmHeader::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();
                    // dd($data);
                    if ($data) {
                        $cek = MedanLmHeader::where('id', $data->id)->first();
                        $cek->lhps = 0;
                        $cek->save();
                        return response()->json(
                            [
                                'message' => 'Data has ben Rejected',
                                'success' => true,
                                'status' => 201,
                            ],
                            201
                        );
                    } else {
                        $dat = MedanLmHeader::where('id', $request->id)->first();
                        $dat->lhps = 1;
                        $dat->save();

                        dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

                        return response()->json(
                            [
                                'message' => 'Data has ben Approved',
                                'success' => true,
                                'status' => 200,
                            ],
                            200
                        );
                    }
                } elseif ($request->data_type == 'microbio') {
                    $data = MicrobioHeader::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();
                    // dd($data);
                    if ($data) {
                        $cek = MicrobioHeader::where('id', $data->id)->first();
                        $cek->lhps = 0;
                        $cek->save();
                        return response()->json(
                            [
                                'message' => 'Data has ben Rejected',
                                'success' => true,
                                'status' => 201,
                            ],
                            201
                        );
                    } else {
                        $dat = MicrobioHeader::where('id', $request->id)->first();
                        $dat->lhps = 1;
                        $dat->save();

                        dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

                        return response()->json(
                            [
                                'message' => 'Data has ben Approved',
                                'success' => true,
                                'status' => 200,
                            ],
                            200
                        );
                    }
                } elseif ($request->data_type == 'debu_personal') {
                    $data = DebuPersonalHeader::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();
                    // dd($data);
                    if ($data) {
                        $cek = DebuPersonalHeader::where('id', $data->id)->first();
                        $cek->lhps = 0;
                        $cek->save();
                        return response()->json(
                            [
                                'message' => 'Data has ben Rejected',
                                'success' => true,
                                'status' => 201,
                            ],
                            201
                        );
                    } else {
                        $dat = DebuPersonalHeader::where('id', $request->id)->first();
                        $dat->lhps = 1;
                        $dat->save();

                        dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

                        return response()->json(
                            [
                                'message' => 'Data has ben Approved',
                                'success' => true,
                                'status' => 200,
                            ],
                            200
                        );
                    }
                } elseif ($request->data_type == 'partikulat') {
                    $data = PartikulatHeader::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();
                    // dd($data);
                    if ($data) {
                        $cek = PartikulatHeader::where('id', $data->id)->first();
                        $cek->lhps = 0;
                        $cek->save();
                        return response()->json(
                            [
                                'message' => 'Data has ben Rejected',
                                'success' => true,
                                'status' => 201,
                            ],
                            201
                        );
                    } else {
                        $dat = PartikulatHeader::where('id', $request->id)->first();
                        $dat->lhps = 1;
                        $dat->save();

                        dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

                        return response()->json(
                            [
                                'message' => 'Data has ben Approved',
                                'success' => true,
                                'status' => 200,
                            ],
                            200
                        );
                    }
                } else {
                    $data = SinarUvHeader::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();
                    $ws = WsValueUdara::where('no_sampel', $request->no_sampel)->first();
                    if ($data) {
                        $data->update([
                            'lhps' => 0,
                        ]);
                    } else {
                        $dat = SinarUvHeader::where('id', $request->id)
                            ->first()
                            ->update([
                                'lhps' => 1,
                            ]);
                    }
                    if ($ws) {
                        $ws->nab = $request->nab;
                        $ws->save();
                    }
                    return response()->json(
                        [
                            'message' => 'Data has ben Updated',
                            'success' => true,
                            'status' => 201,
                        ],
                        201
                    );
                }
            } else {
                $data = [];
            }
        } else {
            return response()->json(
                [
                    'message' => 'Gagal Approve',
                    'status' => 401,
                ],
                401
            );
        }

        return response()->json(
            [
                'message' => 'Gagal Approve',
                'status' => 401,
            ],
            401
        );
    }

    public function AddSubKontrak(Request $request)
    {
        $allowedGrades = ['MANAGER', 'SENIOR MANAGER', 'DIRECTOR'];
        if (!$this->grade || !in_array(strtoupper($this->grade), $allowedGrades)) {
            return response()->json(
                [
                    'message' => 'Akses ditolak. Hanya MANAGER, SENIOR MANAGER, dan DIRECTOR yang dapat menambah data.',
                    'success' => false,
                    'status' => 403,
                ],
                403
            );
        }

        DB::beginTransaction();
        try {
            $orderDetail = OrderDetail::where('no_sampel', $request->no_sampel)->where('is_active', true)->first();

            if (!$orderDetail) {
                return response()->json(
                    [
                        'message' => 'No Sample tidak ditemukan.',
                        'success' => false,
                        'status' => 404,
                    ],
                    404
                );
            }

            $categoryId = $request->category ?? 4;

            $dataParameter = Parameter::where('nama_lab', $request->parameter)->where('id_kategori', $categoryId)->where('is_active', true)->first();

            if (!$dataParameter) {
                return response()->json(
                    [
                        'message' => 'Parameter tidak ditemukan.',
                        'success' => false,
                        'status' => 404,
                    ],
                    404
                );
            }

            $dataParsing = (object) [
                'hp' => $request->hp,
                'fp' => $request->fp ?? 1,
                'parameter' => $request->parameter,
                'no_sample' => $request->no_sampel,
            ];

            $dataKalkulasi = AnalystFormula::where('function', 'OthersSubkontrak')->where('data', $dataParsing)->where('id_parameter', $dataParameter->id)->process();

            if (!is_array($dataKalkulasi) && $dataKalkulasi == 'Coming Soon') {
                return response()->json(
                    [
                        'message' => 'Formula is Coming Soon parameter : ' . $request->parameter,
                        'success' => false,
                        'status' => 404,
                    ],
                    404
                );
            }

            $exist = Subkontrak::where('no_sampel', trim($request->no_sampel))
                ->where('category_id', $categoryId)
                ->where('parameter', $request->parameter)
                ->where('is_active', true)
                ->first();

            if (isset($exist->id)) {
                $data = Subkontrak::find($exist->id);
                WsValueUdara::where('id_subkontrak', $data->id)
                    ->where('is_active', true)
                    ->update(['is_active' => false]);
            } else {
                $data = new Subkontrak();
                $data->created_by = $this->karyawan;
                $data->created_at = Carbon::now()->format('Y-m-d H:i:s');
            }

            $data->no_sampel = trim($request->no_sampel);
            $data->category_id = $categoryId;
            $data->parameter = $request->parameter;
            $data->jenis_pengujian = $request->jenis_pengujian ?? 'sample';
            $data->hp = $request->hp;
            $data->fp = $request->fp ?? null;
            $data->note = $request->keterangan ?? ($request->note ?? null);
            $data->is_active = true;
            $data->is_approve = 1;
            $data->approved_at = Carbon::now()->format('Y-m-d H:i:s');
            $data->approved_by = $this->karyawan;
            $data->save();

            $dataUdara = [
                'id_subkontrak' => $data->id,
                'no_sampel' => trim($request->no_sampel),
                'is_active' => true,
            ];

            for ($i = config('column_ws.ws_value_udara.min'); $i <= config('column_ws.ws_value_udara.max'); $i++) {
                $dataUdara['f_koreksi_' . $i] = $dataKalkulasi['hasil'];
            }

            WsValueUdara::create($dataUdara);

            DB::commit();
            return response()->json(
                [
                    'message' => 'Data berhasil disimpan dan di-approve oleh ' . $this->karyawan,
                    'success' => true,
                    'status' => 200,
                ],
                200
            );
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(
                [
                    'message' => $e->getMessage(),
                    'success' => false,
                    'status' => 401,
                ],
                401
            );
        }
    }

    public function validasiApproveWSApi(Request $request)
    {
        $result = \App\Services\WsFinalApprovalService::validateAndApprove($request->all(), $this->karyawan);
        if (!empty($result['success'])) {
            $order = OrderDetail::where('id', $request->id)->first();
            if ($order) {
                app(\App\Services\WsFinalUdaraApprovalService::class)->snapshotWorksheet(
                    $order,
                    $this->karyawan,
                    is_array($request->detail_data) ? $request->detail_data : []
                );
            }
        }
        return response()->json(
            [
                'message' => $result['message'],
                'status' => $result['status'],
                'success' => $result['success'] ?? false,
            ],
            $result['status']
        );
    }

    public function KalkulasiKoreksi(Request $request)
    {
        try {
            $id             = $request->id;
            $no_sampel      = $request->no_sampel;
            $parameter      = $request->parameter;
            $faktor_koreksi = (float) $request->faktor_koreksi;
			
            $index_satuan = $request->index_satuan;
            $keyToFetch = 'hasil' . $index_satuan;
            $inputValue = html_entity_decode($request->$keyToFetch ?? '');

            $hasilKalkulasi = $this->hitungKoreksi($request, $no_sampel, $faktor_koreksi, $parameter, $inputValue, $index_satuan);

            if (is_numeric($hasilKalkulasi)) {
                $hasilKalkulasi = number_format((float) $hasilKalkulasi, 4, '.', '');
            }

            return response()->json([
                'hasil' => [
                    $keyToFetch => $hasilKalkulasi
                ]
            ]);
        } catch (\Exception $e) {
            \Log::error('Error dalam KalkulasiKoreksi: ' . $e->getMessage());
            return response()->json(['error' => 'Terjadi kesalahan: ' . $e->getMessage()], 500);
        }
    }

    private function hitungKoreksi($request, $no_sampel, $faktor_koreksi, $parameter, $inputValue, $index_satuan)
    {
        try {
            return $this->rumusUdara($request, $no_sampel, $faktor_koreksi, $parameter, $inputValue, $index_satuan);
        } catch (\Exception $e) {
            \Log::error('Error dalam hitungKoreksi: ' . $e->getMessage());
            throw $e;
        }
    }

    public function rumusUdara($request, $no_sampel, $faktor_koreksi, $parameter, $inputValue, $index_satuan)
    {
        $po = OrderDetail::where('no_sampel', $no_sampel)
            ->where('is_active', 1)
            ->where('parameter', 'like', '%' . $parameter . '%')
            ->first();
            
        try {
            if ($inputValue === null || $inputValue === '' || $inputValue === '-') {
                return null;
            }

            $cleaned = is_string($inputValue) ? str_replace('<', '', $inputValue) : $inputValue;
            $num = floatval($cleaned);
            if (is_nan($num)) return null;

            $cekSpecialChar = is_string($inputValue) && strpos($inputValue, '<') !== false;
            
            if ($cekSpecialChar) {
                $result = (($num / 0.3856) * ($faktor_koreksi / 100)) + ($num / 0.3856);
            } else {
                $result = ($num * ($faktor_koreksi / 100)) + $num;
            }

			// Kondisi spesifik parameter O3
			if (in_array($parameter, ['O3', 'O3 (8 Jam)'])) {
				if ($index_satuan == 1 && $result < 0.1419) $result = '<0.1419';
				if ($index_satuan == 2 && $result < 0.00014) $result = '<0.00014';
				if ($index_satuan == 3 && $result < 0.00007) $result = '<0.00007';
			}

			// Kondisi spesifik parameter CO
			if (in_array($parameter, ['C O', 'CO', 'CO (8 Jam)', 'CO (24 Jam)', 'CO (6 Jam)'])) {
				if ($index_satuan == 3 && $result < 0.01) $result = '<0.01';
				if ($index_satuan == 16 && $result < 11.45) $result = '<11.45';
				if ($index_satuan == 17 && $result < 0.01145) $result = '<0.01145';
			}

			// Kondisi spesifik parameter SO2
            if (in_array($parameter, ['SO2', 'SO2 (6 Jam)', 'SO2 (8 Jam)', 'SO2 (24 Jam)'])) {
				if ($index_satuan == 1 && $result < 25.91) $result = '<25.91';
				if ($index_satuan == 3 && $result < 0.00082) $result = '<0.00082';
				if ($index_satuan == 17 && $result < 0.0259) $result = '<0.0259';
			}

			// Kondisi spesifik parameter NO2
            if (in_array($parameter, ['NO2', 'NO2 (6 Jam)', 'NO2 (8 Jam)', 'NO2 (24 Jam)'])) {
				if ($index_satuan == 1 && $result < 5.83) $result = '<5.83';
				if ($index_satuan == 3 && $result < 0.00025) $result = '<0.00025';
				if ($index_satuan == 17 && $result < 0.00583) $result = '<0.00583';
			}

            return $result;
        } catch (\Exception $e) {
            \Log::error('Error in rumusUdara: ' . $e->getMessage());
            return null;
        }
    }

    // ========================
    // 🔽 SAVE DATA SECTION 🔽
    // ========================

    public function saveData(Request $request)
    {
        $kategori_koreksi = $request->kategori;
        $id               = $request->id;
        $no_sampel        = $request->no_sampel;
        $parameter        = $request->parameter;
        $faktor_koreksi   = (float) $request->faktor_koreksi;
        
        $index_satuan = $request->index_satuan;
        $keyToFetch = 'f_koreksi_' . $index_satuan;
        $hasilKoreksi = $request->$keyToFetch ?? null;

        if ($kategori_koreksi) {
            switch ($kategori_koreksi) {
                case '11':
                case '27':
                    return $this->handleLingkungan($request, $no_sampel, $parameter, $hasilKoreksi, $faktor_koreksi, $index_satuan);
                default:
                    return response()->json(['message' => 'Type koreksi tidak valid.'], 400);
            }
        } else {
            return response()->json(['message' => 'Type koreksi harus diisi.'], 400);
        }
    }

    private function handleLingkungan($request, $no_sampel, $parameter, $hasilKoreksi, $faktor_koreksi, $index_satuan)
    {
        try {
            DB::beginTransaction();
            $po = OrderDetail::where('no_sampel', $no_sampel)
                ->where('is_active', 1)
                ->where('parameter', 'like', '%' . $parameter . '%')
                ->first();
            if (! $po) {
                return response()->json(['message' => 'Data tidak ditemukan di kategori Udara.'], 404);
            }
            $lingkungan = LingkunganHeader::where('no_sampel', $no_sampel)->where('parameter', $parameter)->where('is_active', 1)->first();
            if (!$lingkungan) {
                return response()->json(['message' => 'Data Lingkungan tidak ditemukan.'], 404);
            }
            
            $wsUdara = WsValueUdara::where('no_sampel', $no_sampel)
                ->where('id_lingkungan_header', $lingkungan->id)
                ->where('is_active', 1)
                ->first();
            if (! $wsUdara) {
                return response()->json(['message' => 'Data pada ws final tidak ditemukan.'], 404);
            }

            $nomor = $lingkungan->tipe_koreksi ? ($lingkungan->tipe_koreksi < 5 ? $lingkungan->tipe_koreksi + 1 : 5) : 1;
            if ($nomor > 5) {
                return response()->json(['message' => 'Koreksi tidak bisa dilakukan lagi.'], 400);
            }
            $lingkungan->tipe_koreksi = $nomor;
            $lingkungan->input_koreksi = $faktor_koreksi;
            $lingkungan->save();
            
            $val = $hasilKoreksi;
            if ($val === '-' || $val === '' || $val === null) {
                $val = null;
            } elseif (! str_contains((string) $val, '<') && is_numeric($val)) {
                $val = number_format((float) $val, 4, '.', '');
            }

            $colUdara = 'f_koreksi_' . $index_satuan; 
            $wsUdara->$colUdara = $val;
            $wsUdara->save();

            DB::commit();
            return response()->json(['message' => 'Data berhasil diupdate.', 'status' => 200, 'success' => true], 200);
        } catch (\Exception $ex) {
            DB::rollBack();
            \Log::error('Error dalam handleLingkungan: ' . $ex->getMessage());
            return response()->json(['message' => 'Terjadi kesalahan: ' . $ex->getMessage()], 500);
        }
    }

    public function getKaryawan(Request $request)
    {
        return MasterKaryawan::where('is_active', true)->get();
    }

    public function updateTindakan(Request $request)
    {
        try {
            $data = WsValueUdara::where('id', $request->id)->first();
            $data->tindakan = $request->tindakan;
            $data->save();
            return response()->json([
                'message' => 'Data berhasil diupdate.',
                'status' => 200,
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(
                [
                    'message' => $e->getMessage(),
                    'status' => 401,
                ],
                401
            );
        }
    }

    public function updateBagianTubuh(Request $request)
    {
        try {
            $data = MedanLmHeader::where('id', $request->id)->first();
            $data->bagian_tubuh = $request->bag_tubuh;
            $data->save();
            return response()->json([
                'message' => 'Data berhasil diupdate.',
                'status' => 200,
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(
                [
                    'message' => $e->getMessage(),
                    'status' => 401,
                ],
                401
            );
        }
    }

    public function updateNab(Request $request)
    {
        try {
            $data = WsValueUdara::where('id', $request->id)->first();
            $data->nab = $request->nab;
            $data->save();
            return response()->json([
                'message' => 'Data berhasil diupdate.',
                'status' => 200,
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(
                [
                    'message' => $e->getMessage(),
                    'status' => 401,
                ],
                401
            );
        }
    }

    public function getRegulasi(Request $request)
    {
        $data = MasterRegulasi::where('id_kategori', $request->id_kategori)->where('is_active', '1')->get();
        return response()->json([
            'data' => $data,
        ]);
    }

    public function ubahRegulasi(Request $request)
    {
        DB::beginTransaction();
        try {
            $regulasi = MasterRegulasi::where('id', $request->regulasi)->first();
            $new_regulasi = [$request->regulasi . '-' . $regulasi->peraturan];
            $data = OrderDetail::where('id', $request->id)->first();
            $data->regulasi = $new_regulasi;
            $data->save();
            DB::commit();
            return response()->json(
                [
                    'success' => true,
                    'message' => 'Regulasi berhasil diubah!',
                ],
                200
            );
        } catch (\Throwable $th) {
            DB::rollback();
            throw $th;
        }
    }

    public function handleApproveSelected(Request $request)
    {
        DB::beginTransaction();
        try {
            $orderDetails = OrderDetail::whereIn('no_sampel', $request->no_sampel_list)->get();
            OrderDetail::whereIn('no_sampel', $request->no_sampel_list)->update(['status' => 1]);
            foreach ($orderDetails as $detail) {
                HistoryAppReject::insert([
                    'no_lhp' => $detail->cfr,
                    'no_sampel' => $detail->no_sampel,
                    'kategori_2' => $detail->kategori_2,
                    'kategori_3' => $detail->kategori_3,
                    'menu' => 'WS Final Udara',
                    'status' => 'approve',
                    'approved_at' => Carbon::now(),
                    'approved_by' => $this->karyawan,
                ]);
            }
            foreach ($request->no_sampel_list as $no_sampel) {
                LingkunganHeader::where('no_sampel', $no_sampel)->update(['lhps' => 1]);
                Subkontrak::where('no_sampel', $no_sampel)->update(['lhps' => 1]);
                DirectLainHeader::where('no_sampel', $no_sampel)->update(['lhps' => 1]);
                MicrobioHeader::where('no_sampel', $no_sampel)->update(['lhps' => 1]);
                DebuPersonalHeader::where('no_sampel', $no_sampel)->update(['lhps' => 1]);
                PartikulatHeader::where('no_sampel', $no_sampel)->update(['lhps' => 1]);
            }
            \App\Services\WsFinalApprovalService::finalizeSamples($orderDetails, true, $this->karyawan);
            $approval = app(\App\Services\WsFinalUdaraApprovalService::class);
            foreach ($orderDetails as $detail) {
                $approval->markSampleApproved($detail, $this->karyawan);
            }
            DB::commit();
            return response()->json(
                [
                    'message' => 'Data berhasil diapprove.',
                    'success' => true,
                ],
                200
            );
        } catch (\Throwable $th) {
            DB::rollBack();
            dd($th);
        }
    }

    public function updateNilaiUji(Request $request)
    {
        DB::beginTransaction();
        try {
            if (!$request->filled('nilai_uji') || !trim((string) $request->catatan)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Nilai uji dan catatan wajib diisi',
                ], 422);
            }

            $wsList = WsValueUdara::where('no_sampel', $request->no_sampel)->get();
            if ($wsList->isEmpty()) {
                return response()->json(
                    [
                        'message' => 'Data WsValueUdara tidak ditemukan.',
                    ],
                    404
                );
            }
            $headerMap = [
                'id_direct_lain_header' => DirectLainHeader::class,
                'id_lingkungan_header' => LingkunganHeader::class,
                'id_partikulat_header' => PartikulatHeader::class,
                'id_debu_personal_header' => DebuPersonalHeader::class,
                'id_dustfall_header' => DustfallHeader::class,
            ];
            /**
             * =====================================================
             * 1️⃣ LOOP SEMUA WS UDARA
             * =====================================================
             */
            foreach ($wsList as $wsUdara) {
                // 🔹 CEK SUBKONTRAK
                if ($wsUdara->id_subkontrak) {
                    $valid = Subkontrak::where('id', $wsUdara->id_subkontrak)->where('parameter', $request->parameter)->exists();
                    if ($valid) {
                        for ($i = config('column_ws.ws_value_udara.min'); $i <= config('column_ws.ws_value_udara.max'); $i++) {
                            $wsUdara->{"f_koreksi_$i"} = $request->nilai_uji;
                        }
                        $wsUdara->save();
                        WsFinalResultEditLogService::record($request, $this->karyawan);
                        DB::commit();
                        return response()->json([
                            'success' => true,
                            'message' => 'Hasil berhasil direplace',
                        ]);
                    }
                }
                // 🔹 CEK HEADER
                foreach ($headerMap as $field => $model) {
                    if ($wsUdara->$field) {
                        $valid = $model::where('id', $wsUdara->$field)->where('parameter', $request->parameter)->where('is_active', 1)->exists();
                        if ($valid) {
                            for ($i = config('column_ws.ws_value_udara.min'); $i <= config('column_ws.ws_value_udara.max'); $i++) {
                                $wsUdara->{"f_koreksi_$i"} = $request->nilai_uji;
                            }
                            $wsUdara->save();
                            WsFinalResultEditLogService::record($request, $this->karyawan);
                            DB::commit();
                            return response()->json([
                                'success' => true,
                                'message' => 'Hasil berhasil direplace',
                            ]);
                        }
                    }
                }
            }
            /**
             * =====================================================
             * 2️⃣ JIKA TIDAK ADA YANG MATCH → BUAT SUBKONTRAK BARU
             * =====================================================
             */
            $subkontrak = Subkontrak::create([
                'no_sampel' => $request->no_sampel,
                'parameter' => $request->parameter,
                'created_by' => $this->karyawan,
                'category_id' => 4,
                'is_approve' => 1,
                'approved_by' => $this->karyawan,
                'approved_at' => Carbon::now(),
            ]);
            // pakai WS pertama sebagai target
            $wsUdara = $wsList->first();
            foreach ($headerMap as $field => $model) {
                $wsUdara->$field = null;
            }
            $wsUdara->id_subkontrak = $subkontrak->id;
            for ($i = config('column_ws.ws_value_udara.min'); $i <= config('column_ws.ws_value_udara.max'); $i++) {
                $wsUdara->{"f_koreksi_$i"} = $request->nilai_uji;
            }
            $wsUdara->save();
            WsFinalResultEditLogService::record($request, $this->karyawan);
            DB::commit();
            return response()->json([
                'success' => true,
                'message' => 'Hasil berhasil disimpan ke subkontrak baru',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error($e);
            return response()->json(
                [
                    'success' => false,
                    'message' => 'Terjadi kesalahan',
                ],
                500
            );
        }
    }
}
