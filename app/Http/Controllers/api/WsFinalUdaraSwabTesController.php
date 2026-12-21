<?php

namespace App\Http\Controllers\api;

use App\Helpers\HelperSatuan;
use App\Http\Controllers\Controller;
use App\Models\DataLapanganSwab;
use App\Models\DebuPersonalHeader;
use App\Models\DirectLainHeader;
use App\Models\DustfallHeader;
use App\Models\PartikulatHeader;
use App\Models\HistoryAppReject;
use App\Models\KebisinganHeader;
use App\Models\LingkunganHeader;
use App\Models\MasterBakumutu;
use App\Models\MasterKaryawan;
use App\Models\MasterRegulasi;
use App\Models\MdlUdara;
use App\Models\MicrobioHeader;
use App\Models\OrderDetail;
use App\Models\Parameter;
use App\Models\Subkontrak;
use App\Models\SwabTestHeader;
use App\Models\WsValueLingkungan;
use App\Models\WsValueUdara;
use App\Services\WsFinalResultEditLogService;
use Carbon\Carbon;
use Datatables;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WsFinalUdaraSwabTesController extends Controller
{

    public function index(Request $request)
    {
        $data = \App\Services\WsFinalApprovalService::appendProgressAndFilter(
            $this->collectSwabTesRows($request),
            $request
        );

        return Datatables::of($data)->make(true);
    }

    public function tabCounts(Request $request)
    {
        try {
            $data = \App\Services\WsFinalApprovalService::appendProgressAndFilter(
                $this->collectSwabTesRows($request),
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

    private function collectSwabTesRows(Request $request)
    {
        return OrderDetail::selectRaw('
            cfr,
            GROUP_CONCAT(no_sampel SEPARATOR ",") as no_sampel,
            MAX(nama_perusahaan) as nama_perusahaan,
            MAX(konsultan) as konsultan,
            MAX(no_quotation) as no_quotation,
            MAX(no_order) as no_order,
            MAX(parameter) as parameter,
            MAX(regulasi) as regulasi,
            MAX(kategori_2) as kategori_2,
            MAX(kategori_3) as kategori_3,
            GROUP_CONCAT(DISTINCT tanggal_sampling SEPARATOR ",") as tanggal_sampling,
            GROUP_CONCAT(DISTINCT   tanggal_terima SEPARATOR ",") as tanggal_terima,
            MIN(tanggal_terima) as tanggal_terima_min')
            ->with([
                'lhps_swab_udara',
                'orderHeader:id,nama_pic_order,jabatan_pic_order,no_pic_order,email_pic_order,alamat_sampling',
            ])
            ->where('is_active', true)
            ->whereIn('kategori_3', ['46-Udara Swab Test', '57-Swab Test'])
            ->where('status', 0)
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

    public function getDetailCfr(Request $request)
    {
        $data = OrderDetail::where('cfr', $request->cfr)
            ->where('status', 0)
            ->orderByDesc('id')
            ->get()
            ->map(function ($item) {
                $item->getAnyHeaderUdara();
                return $item;
            })->values()
            ->map(function ($item) {
                $item->getAnyDataLapanganUdara();
                return $item;
            });

        return response()->json([
            'data'    => $data,
            'message' => 'Data retrieved successfully',
        ], 200);
    }

    public function detail(Request $request)
    {
        DB::beginTransaction();
        try {
            // Decode parameter dari JSON string
            $parameters = json_decode($request->parameter, true);

            // Extract nama parameter (bagian setelah semicolon)
            $parameterNames = [];
            if (is_array($parameters)) {
                foreach ($parameters as $param) {
                    $parts = explode(';', $param);
                    if (isset($parts[1])) {
                        $parameterNames[] = trim($parts[1]);
                    }
                }
            }

            $regulasiArray = json_decode($request->regulasi, true);

            // Extract ID regulasi (bagian sebelum dash)
            $id_regulasi = null;
            if (is_array($regulasiArray) && count($regulasiArray) > 0) {
                $regulasiString = $regulasiArray[0];                // Ambil elemen pertama
                $parts          = explode('-', $regulasiString, 2); // Split hanya di dash pertama
                $id_regulasi    = ((int) trim($parts[0]));          // Ambil bagian sebelum dash
            }

            $data = SwabTestHeader::with(['ws_udara'])
                ->where('no_sampel', $request->no_sampel)
                ->where('is_approved', 1)
                ->where('status', 0)
                ->whereIn('parameter', $parameterNames)
                ->where('is_active', 1)
                ->get();

            if ($data->isEmpty()) {
                $data = MicrobioHeader::with(['ws_udara'])
                    ->where('no_sampel', $request->no_sampel)
                    ->where('is_approved', 1)
                    ->where('status', 0)
                    ->whereIn('parameter', $parameterNames)
                    ->where('is_active', 1)
                    ->get();
            }

            $data2 = SubKontrak::with(['ws_value_linkungan', 'ws_udara'])
                ->where('no_sampel', $request->no_sampel)
                ->where('is_approve', 1)
                ->whereIn('parameter', $parameterNames)
                ->where('is_active', 1)
                ->get();

            $merge = $data->merge($data2);

            foreach ($merge as $item) {
                $parameter = Parameter::where('nama_lab', $item->parameter)
                    ->where('is_active', 1)
                    ->first();
                $bakuMutu = MasterBakumutu::where("id_parameter", $parameter->id)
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

            $getSatuan  = new HelperSatuan;
            $parameters = collect(json_decode($request->parameter))->map(fn($item) => ['id' => explode(";", $item)[0], 'parameter' => explode(";", $item)[1]]);
            $mdlUdara   = MdlUdara::whereIn('parameter_id', $parameters->pluck('id'))->get();

            $getHasilUji = function ($index, $parameterId, $hasilUji) use ($mdlUdara) {
                if ($hasilUji && $hasilUji !== "-" && !str_contains($hasilUji, '<')) {
                    $colToSearch = "hasil" . ($index ?: 1);
                    $mdl         = $mdlUdara->where('parameter_id', $parameterId)->whereNotNull($colToSearch)->first();
                    if ($mdl && (float) $mdl->$colToSearch > (float) $hasilUji) {
                        $hasilUji = "<" . $mdl->$colToSearch;
                    }
                }

                return $hasilUji;
            };

            return Datatables::of($merge)
                ->addColumn('nilai_uji', function ($item) use ($getSatuan, $getHasilUji) {
                    $satuan = $item->satuan ?? null;
                    $index  = $getSatuan->udara($satuan);

                    $source = $item->ws_udara ?? $item->ws_value_linkungan ?? null;
                    if (!$source) {
                        return 'noWs';
                    }

                    $hasil = is_array($source) ? $source : $source->toArray();
                    $has   = function ($key) use ($hasil) {
                        return isset($hasil[$key]) && $hasil[$key] !== null && $hasil[$key] !== '';
                    };

                    if ($index === null) {
                        // 1) f_koreksi_c (tanpa nomor) lalu f_koreksi_c1..f_koreksi_c16
                        if ($has('f_koreksi_c')) return $getHasilUji(1, $item->id_parameter, $hasil['f_koreksi_c']);

                        for ($i = config('column_ws.ws_value_lingkungan.min'); $i <= config('column_ws.ws_value_lingkungan.max'); $i++) {
                            $k = "f_koreksi_c{$i}";
                            if ($has($k)) return $getHasilUji(1, $item->id_parameter, $hasil[$k]);
                        }

                        // 2) C (tanpa nomor) lalu C1..C16
                        if ($has('C')) return $hasil['C'];
                        for ($i = config('column_ws.ws_value_lingkungan.min'); $i <= config('column_ws.ws_value_lingkungan.max'); $i++) {
                            $k = "C{$i}";
                            if ($has($k)) return $getHasilUji(1, $item->id_parameter, $hasil[$k]);
                        }

                        // 3) f_koreksi_1..f_koreksi_17
                        for ($i = config('column_ws.ws_value_udara.min'); $i <= config('column_ws.ws_value_udara.max'); $i++) {
                            $k = "f_koreksi_{$i}";
                            if ($has($k)) return $getHasilUji(1, $item->id_parameter, $hasil[$k]);
                        }

                        // 4) hasil1..hasil17
                        for ($i = config('column_ws.ws_value_udara.min'); $i <= config('column_ws.ws_value_udara.max'); $i++) {
                            $k = "hasil{$i}";
                            if ($has($k)) return $getHasilUji(1, $item->id_parameter, $hasil[$k]);
                        }

                        return '-';
                    }

                    $CIndex     = $index == 1 ? '' : $index - 1;
                    $keysToTry  = [
                        "f_koreksi_c{$index}",
                        "C{$CIndex}",
                        "f_koreksi_{$index}",
                        "hasil{$index}",
                    ];

                    if ($index == 17) {
                        foreach ($keysToTry as $k) {
                            if ($has($k) && $hasil[$k]) return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                        }
                        foreach (['f_koreksi_c2', 'C2', 'f_koreksi_2', 'hasil2'] as $k) {
                            if ($has($k) && $hasil[$k]) return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                        }
                    } elseif ($index == 15) {
                        foreach ($keysToTry as $k) {
                            if ($has($k) && $hasil[$k]) return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                        }
                        foreach (['f_koreksi_c3', 'C3', 'f_koreksi_3', 'hasil3'] as $k) {
                            if ($has($k) && $hasil[$k]) return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                        }
                    } elseif ($index == 16) {
                        foreach ($keysToTry as $k) {
                            if ($has($k) && $hasil[$k]) return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                        }
                        foreach (['f_koreksi_c1', 'C1', 'f_koreksi_1', 'hasil1'] as $k) {
                            if ($has($k) && $hasil[$k]) return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                        }
                    } else {
                        foreach ($keysToTry as $k) {
                            if ($has($k) && isset($hasil[$k])) return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                        }
                        foreach (['f_koreksi_c1', 'C1', 'f_koreksi_1', 'hasil1'] as $k) {
                            if ($has($k) && isset($hasil[$k])) return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
                        }
                    }

                    return '-';
                })
                ->make(true);

        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => $th->getMessage(),
            ], 401);
        }
    }

    public function detailLapangan(Request $request)
    {
        $parameterNames = [];

        if (!isset($request->parameter) || $request->parameter == null || $request->parameter == '') {
            return response()->json(['message' => 'Parameter tidak ditemukan'], 401);
        }

        if (is_array($request->parameter)) {
            foreach ($request->parameter as $param) {
                $paramParts = explode(";", $param);
                if (isset($paramParts[1])) {
                    $parameterNames[] = trim($paramParts[1]);
                }
            }
        }

        $noOrder = explode('/', $request->no_sampel)[0] ?? null;

        $Lapangan = OrderDetail::where('no_order', $noOrder)->get();

        $lapangan2 = $Lapangan->map(function ($item) {
            return $item->no_sampel;
        })->unique()->sortBy(function ($item) {
            return (int) explode('/', $item)[1];
        })->values();

        $totLapangan = $lapangan2->count();

        try {
            $data = DataLapanganSwab::where('no_sampel', $request->no_sampel)->first();

            if (!$data) {
                return response()->json(['message' => 'Data Lapangan Tidak Ditemukan'], 401);
            }

            $urutan            = $lapangan2->search($data->no_sampel);
            $urutanDisplay     = $urutan + 1;
            $data['urutan']    = "{$urutanDisplay}/{$totLapangan}";
            $data['parameter'] = $parameterNames[0];

            return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
        } catch (\Exception $ex) {
            dd($ex);
        }
    }

    public function rejectAnalys(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = MicrobioHeader::where('id', $request->id)->update([
                'is_approved'  => 0,
                'notes_reject' => $request->note,
                'rejected_by'  => $this->karyawan,
                'rejected_at'  => Carbon::now(),
                'approved_by'  => null,
                'approved_at'  => null,
            ]);
            if ($data) {
                DB::commit();
                return response()->json(['message' => 'Berhasil, Silahkan Cek di Analys!', 'success' => true, 'status' => 200]);
            } else {
                DB::rollBack();
                return response()->json(['message' => 'Gagal Reject']);
            }
        } catch (\Exception $ex) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal Reject']);
        }
    }

    public function approveWSApi(Request $request)
    {
        if ($request->id) {
            if (in_array($request->kategori, $this->categoryKebisingan)) {
                $data = KebisinganHeader::where('parameter', $request->parameter)
                    ->where('lhps', 1)
                    ->where('no_sampel', $request->no_sampel)
                    ->first();
                $ws = WsValueUdara::where('no_sampel', $request->no_sampel)
                    ->first();
                if ($data) {
                    $data->update(['lhps' => 0]);
                } else {
                    KebisinganHeader::where('id', $request->id)
                        ->update(['lhps' => 1]);
                }
                if ($ws) {
                    $ws->nab = $request->nab;
                    $ws->save();
                }
                return response()->json([
                    'message' => 'Data has been Updated',
                    'success' => true,
                    'status'  => 200,
                ]);
            } else {
                $data = [];
            }
        } else {
            return response()->json([
                'message' => 'Gagal Approve',
                'status'  => 401,
            ], 401);
        }
    }

    public function AddSubKontrak(Request $request)
    {
        DB::beginTransaction();
        try {
            if ($request->subCategory == 11 || $request->subCategory == 27) {
                $data                  = new Subkontrak();
                $data->no_sampel       = $request->no_sampel;
                $data->category_id     = $request->category;
                $data->parameter       = $request->parameter;
                $data->note            = $request->keterangan;
                $data->jenis_pengujian = $request->jenis_pengujian;
                $data->is_active       = true;
                $data->is_approve      = 1;
                $data->approved_at     = Carbon::now()->format('Y-m-d H:i:s');
                $data->approved_by     = $this->karyawan;
                $data->created_at      = Carbon::now()->format('Y-m-d H:i:s');
                $data->created_by      = $this->karyawan;
                $data->save();

                $ws                = new WsValueLingkungan();
                $ws->no_sampel     = $request->no_sampel;
                $ws->id_subkontrak = $data->id;
                $ws->flow          = $request->flow;
                $ws->durasi        = $request->durasi;
                $ws->C             = $request->C;
                $ws->C1            = $request->C1;
                $ws->C2            = $request->C2;
                $ws->is_active     = true;
                $ws->status        = 0;
                $ws->save();
            }

            DB::commit();
            return response()->json([
                'message' => 'Data has ben Added',
                'success' => true,
                'status'  => 200,
            ], 200);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => $e->getMessage(),
                'status'  => 401,
            ], 401);
        }
    }

    public function validasiApproveWSApi(Request $request)
    {
        DB::beginTransaction();
        try {
            if ($request->id) {
                $data               = OrderDetail::where('id', $request->id)->first();
                $data->status       = 1;
                $data->keterangan_1 = $request->keterangan_1;
                $data->save();

                HistoryAppReject::insert([
                    'no_lhp'      => $data->cfr,
                    'no_sampel'   => $data->no_sampel,
                    'kategori_2'  => $data->kategori_2,
                    'kategori_3'  => $data->kategori_3,
                    'menu'        => 'WS Final Udara',
                    'status'      => 'approve',
                    'approved_at' => Carbon::now(),
                    'approved_by' => $this->karyawan,
                ]);

                DB::commit();
                $this->resultx = 'Data hasbeen Approved.!';
                return response()->json([
                    'message' => $this->resultx,
                    'status'  => 200,
                    'success' => true,
                ], 200);
            } else {
                return response()->json([
                    'message' => 'Data Not Found.!',
                    'status'  => 401,
                    'success' => false,
                ], 401);
            }
        } catch (Exception $e) {
            DB::rollback();
            return response()->json([
                'message' => $e->getMessage(),
            ], 401);
        }
    }

    public function KalkulasiKoreksi(Request $request)
    {
        try {
            $type_koreksi = $request->type;

            $id        = $request->id;
            $no_sampel = $request->no_sampel;
            $parameter = $request->parameter;

            $faktor_koreksi = (float) $request->faktor_koreksi;
            $hasilPengujian = html_entity_decode($request->hasil_pengujian);
            $hasilujic      = html_entity_decode($request->hasil_c);
            $hasilujic1     = html_entity_decode($request->hasil_c1);
            $hasilujic2     = html_entity_decode($request->hasil_c2);

            $hasil = $this->hitungKoreksi($request, $type_koreksi, $id, $no_sampel, $faktor_koreksi, $parameter, $hasilPengujian, $hasilujic, $hasilujic1, $hasilujic2);

            if (is_numeric($hasil)) {
                $hasil = number_format((float) $hasil, 4, '.', '');
            }

            return response()->json(['hasil' => $hasil]);
        } catch (\Exception $e) {
            dd($e);
            \Log::error('Error dalam KalkulasiKoreksi: ' . $e->getMessage());
            return response()->json(['error' => 'Terjadi kesalahan: ' . $e->getMessage()], 500);
        }
    }

    private function hitungKoreksi($request, $type_koreksi, $id, $no_sampel, $faktor_koreksi, $parameter, $hasilPengujian, $hasilujic, $hasilujic1, $hasilujic2)
    {
        try {
            $hasil = 0;
            $hasil = $this->rumusUdara($request, $no_sampel, $faktor_koreksi, $parameter, $hasilujic, $hasilujic1, $hasilujic2);
            return $hasil;
        } catch (\Exception $e) {
            dd($e);
            \Log::error('Error dalam hitungKoreksi: ' . $e->getMessage());
            throw $e;
        }
    }

    public function rumusUdara($request, $no_sampel, $faktor_koreksi, $parameter, $hasilujic, $hasilujic1, $hasilujic2)
    {
        $po = OrderDetail::where('no_sampel', $no_sampel)
            ->where('is_active', 1)
            ->where('parameter', 'like', '%' . $parameter . '%')
            ->first();
        try {
            function removeSpecialChars($value)
            {
                return is_string($value) ? str_replace('<', '', $value) : $value;
            }

            function cekSpecialChar($value)
            {
                return is_string($value) && strpos($value, '<') !== false;
            }

            function applyFormula($value, float $factor, $parameter)
            {
                $cleanedValue = removeSpecialChars($value);
                if ($cleanedValue == null || $cleanedValue === '') {
                    return '';
                }
                $hasil = '';
                $MDL   = floatval($cleanedValue);
                if (!is_nan($MDL)) {
                    if (cekSpecialChar($value)) {
                        $hasil = (($MDL / 0.072) * ($factor / 100)) + ($MDL / 0.072);
                        return $hasil;
                    } else {
                        $hasil = ($MDL * ($factor / 100)) + $MDL;
                        return $hasil;
                    }
                }
                return '';
            }

            $hasil = ['hasilc' => '', 'hasilc1' => '', 'hasilc2' => ''];

            $cases = [
                'SO2', "SO2 (6 Jam)", "SO2 (8 Jam)", "SO2 (24 Jam)",
                'NO2', "NO2 (6 Jam)", "NO2 (8 Jam)", "NO2 (24 Jam)",
                'O3', "O3 (8 Jam)",
                'TSP', "TSP (6 Jam)", "TSP (8 Jam)", "TSP (24 Jam)",
                'PM 2.5', "PM 2.5 (8 Jam)", "PM 2.5 (24 Jam)",
                'PM 10', "PM 10 (8 Jam)", "PM 10 (24 Jam)",
            ];

            foreach ($cases as $case) {
                if ($case == $parameter) {
                    $hasil['hasilc']  = (empty($hasilujic)) ? null : applyFormula($hasilujic, $faktor_koreksi, $parameter);
                    $hasil['hasilc1'] = (empty($hasilujic1)) ? null : applyFormula($hasilujic1, $faktor_koreksi, $parameter);
                    $hasil['hasilc2'] = (empty($hasilujic2)) ? null : applyFormula($hasilujic2, $faktor_koreksi, $parameter);

                    break;
                }

                if ($parameter == 'NO2' || $parameter == 'NO2 (24 Jam)' || $parameter == 'NO2 (8 Jam)' || $parameter == 'NO2 (6 Jam)') {
                    if ($hasil['hasilc'] < 0.4623) $hasil['hasilc'] = '<0.4623';
                    if ($hasil['hasilc1'] < 0.00046) $hasil['hasilc1'] = '<0.00046';
                    if ($hasil['hasilc2'] < 0.00025) $hasil['hasilc2'] = '<0.00025';
                }

                if ($parameter == 'SO2' || $parameter == 'SO2 (24 Jam)' || $parameter == 'SO2 (8 Jam)' || $parameter == 'SO2 (6 Jam)') {
                    if ($hasil['hasilc'] < 2.1531) $hasil['hasilc'] = '<2.1531';
                    if ($hasil['hasilc1'] < 0.0022) $hasil['hasilc1'] = '<0.0022';
                    if ($hasil['hasilc2'] < 0.00082) $hasil['hasilc2'] = '<0.00082';
                }

                if ($parameter == 'O3' || $parameter == 'O3 (8 Jam)') {
                    if ($hasil['hasilc'] < 0.1419) $hasil['hasilc'] = '<0.1419';
                    if ($hasil['hasilc1'] < 0.00014) $hasil['hasilc1'] = '<0.00014';
                    if ($hasil['hasilc2'] < 0.00007) $hasil['hasilc2'] = '<0.00007';
                }

                if ($po->kategori_3 == 27) {
                    if ($parameter == 'TSP') {
                        if (!isset($hasil['hasilc'], $hasil['hasilc1'], $hasil['hasilc2'])) {
                            return response()->json(['message' => 'Hasil dari rumus tidak valid.'], 400);
                        }
                        if ($hasil['hasilc'] < 0.001) $hasil['hasilc'] = '<0.001';
                        if ($hasil['hasilc1'] < 0.001) $hasil['hasilc1'] = '<0.001';
                        $hasil['hasilc2'] = null;
                    } elseif ($parameter == 'TSP (8 Jam)') {
                        if (!isset($hasil['hasilc'], $hasil['hasilc1'], $hasil['hasilc2'])) {
                            return response()->json(['message' => 'Hasil dari rumus tidak valid.'], 400);
                        }
                        if ($hasil['hasilc'] < 0.001) $hasil['hasilc'] = '<0.001';
                        if ($hasil['hasilc1'] < 0.001) $hasil['hasilc1'] = '<0.001';
                        $hasil['hasilc2'] = null;
                    }
                } elseif ($po->kategori_3 == 11) {
                    if ($parameter == 'TSP') {
                        if (!isset($hasil['hasilc'], $hasil['hasilc1'], $hasil['hasilc2'])) {
                            return response()->json(['message' => 'Hasil dari rumus tidak valid.'], 400);
                        }
                        if ($hasil['hasilc'] < 1.5151) $hasil['hasilc'] = '<1.5151';
                        if ($hasil['hasilc1'] < 0.0015) $hasil['hasilc1'] = '<0.0015';
                        if ($hasil['hasilc2'] == 0.0) $hasil['hasilc2'] = '';
                    }

                    if ($parameter == 'TSP (24 Jam)') {
                        if (!isset($hasil['hasilc'], $hasil['hasilc1'], $hasil['hasilc2'])) {
                            return response()->json(['message' => 'Hasil dari rumus tidak valid.'], 400);
                        }
                        if ($hasil['hasilc'] < 0.0631) $hasil['hasilc'] = '<0.0631';
                        if ($hasil['hasilc1'] < 0.000063) $hasil['hasilc1'] = '<0.000063';
                        if ($hasil['hasilc2'] == 0.0) $hasil['hasilc2'] = '';
                    }
                }

                if ($parameter == 'PM 10' || $parameter == 'PM 10 (8 Jam)' || $parameter == 'PM 10 (24 Jam)') {
                    if ($hasil['hasilc'] < 0.56) $hasil['hasilc'] = '<0.56';
                    if ($hasil['hasilc1'] < 0.00056) $hasil['hasilc1'] = '<0.00056';
                    if ($hasil['hasilc2'] == 0.0) $hasil['hasilc2'] = '';
                }

                if ($parameter == 'PM 2.5' || $parameter == 'PM 2.5 (8 Jam)' || $parameter == 'PM 2.5 (24 Jam)') {
                    if ($hasil['hasilc'] < 0.58) $hasil['hasilc'] = '<0.58';
                    if ($hasil['hasilc1'] < 0.00058) $hasil['hasilc1'] = '<0.00058';
                    if ($hasil['hasilc2'] == 0.0) $hasil['hasilc2'] = '';
                }
            }

            return $hasil;
        } catch (\Exception $e) {
            \Log::error('Error in rumusUdara: ' . $e->getMessage());
            return ['error' => 'Terjadi kesalahan saat memproses data'];
        }
    }

    public function saveData(Request $request)
    {
        $kategori_koreksi = $request->kategori;

        $id        = $request->id;
        $no_sampel = $request->no_sampel;
        $parameter = $request->parameter;

        $faktor_koreksi = (float) $request->faktor_koreksi;
        $hasil_c        = $request->hasil_c;
        $hasil_c1       = $request->hasil_c1;
        $hasil_c2       = $request->hasil_c2;

        if ($kategori_koreksi) {
            switch ($kategori_koreksi) {
                case '11':
                    $udara = LingkunganHeader::with('ws_value_linkungan')
                        ->where('no_sampel', $request->no_sampel)
                        ->where('is_active', 1)->first();

                    return $this->handleLingkungan($request, $no_sampel, $parameter, $hasil_c, $hasil_c1, $hasil_c2, $udara, $faktor_koreksi);

                case '27':
                    $udara = LingkunganHeader::with('ws_value_linkungan')
                        ->where('no_sampel', $request->no_sampel)
                        ->where('is_active', 1)->first();

                    return $this->handleLingkungan($request, $no_sampel, $parameter, $hasil_c, $hasil_c1, $hasil_c2, $udara, $faktor_koreksi);

                default:
                    return response()->json(['message' => 'Type koreksi tidak valid.'], 400);
            }
        } else {
            return response()->json(['message' => 'Type koreksi harus diisi.'], 400);
        }
    }

    private function handleLingkungan($request, $no_sampel, $parameter, $hasil_c, $hasil_c1, $hasil_c2, $udara, $faktor_koreksi)
    {
        try {
            DB::beginTransaction();
            $po = OrderDetail::where('no_sampel', $no_sampel)
                ->where('is_active', 1)
                ->where('parameter', 'like', '%' . $parameter . '%')
                ->first();
            if ($po) {
                $lingkungan = LingkunganHeader::where('no_sampel', $no_sampel)
                    ->where('parameter', $parameter)
                    ->where('is_active', 1)
                    ->first();

                if ($lingkungan) {
                    $valuews = WsValueLingkungan::where('no_sampel', $no_sampel)
                        ->where('lingkungan_header_id', $lingkungan->id)
                        ->where('is_active', 1)
                        ->first();

                    if ($lingkungan->tipe_koreksi == null) {
                        $nomor = 1;
                    } else {
                        if ($lingkungan->tipe_koreksi < 3) {
                            $nomor = $lingkungan->tipe_koreksi + 1;
                        } else {
                            return response()->json(['message' => 'Koreksi tidak bisa dilakukan lagi.'], 400);
                        }
                    }
                    $lingkungan->tipe_koreksi = $nomor;
                    $lingkungan->save();

                    if (!str_contains((string) $hasil_c, '<')) {
                        $hasil_c = number_format((float) $hasil_c, 4, '.', '');
                    }
                    if (!str_contains((string) $hasil_c1, '<')) {
                        $hasil_c1 = number_format((float) $hasil_c1, 4, '.', '');
                    }
                    if (!str_contains((string) $hasil_c2, '<')) {
                        $hasil_c2 = number_format((float) $hasil_c2, 4, '.', '');
                    }

                    if ($valuews) {
                        $valuews->f_koreksi_c   = $hasil_c;
                        $valuews->f_koreksi_c1  = $hasil_c1;
                        $valuews->f_koreksi_c2  = $hasil_c2;
                        $valuews->input_koreksi = $faktor_koreksi;
                        $valuews->save();
                    } else {
                        return response()->json(['message' => 'Data Valuews tidak ditemukan.'], 404);
                    }

                    DB::commit();
                    return response()->json(['message' => 'Data berhasil diupdate.', 'status' => 200, "success" => true], 200);
                }
            } else {
                return response()->json(['message' => 'Data tidak ditemukan di kategori AIR.'], 404);
            }
        } catch (\Exception $ex) {
            DB::rollBack();
            return response()->json(['message' => 'Terjadi kesalahan: ' . $ex->getMessage()], 500);
        }
    }

    public function getKaryawan(Request $request)
    {
        $data = MasterKaryawan::where('is_active', true)->get();
        return $data;
    }

    public function updateTindakan(Request $request)
    {
        try {
            if (in_array($request->kategori, $this->categoryKebisingan)) {
                $data           = WsValueUdara::where('id', $request->id)->first();
                $data->tindakan = $request->tindakan;
                $data->save();

                return response()->json([
                    'message' => 'Data berhasil diupdate.',
                    'status'  => 200,
                ]);
            }
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => $e->getMessage(),
                'status'  => 401,
            ], 401);
        }
    }

    public function handleReject(Request $request)
    {
        DB::beginTransaction();
        try {
            $header = SwabTestHeader::where('no_sampel', $request->no_sampel)->update([
                'is_approved'  => 0,
                'is_active'    => 0,
                'notes_reject' => $request->note,
                'rejected_by'  => $this->karyawan,
                'rejected_at'  => Carbon::now(),
            ]);

            if (!$header) {
                $header = MicrobioHeader::where('no_sampel', $request->no_sampel)->update([
                    'is_approved'  => 0,
                    'is_active'    => 0,
                    'notes_reject' => $request->note,
                    'rejected_by'  => $this->karyawan,
                    'rejected_at'  => Carbon::now(),
                ]);
            }

            DB::commit();

            return response()->json([
                'message' => 'Data berhasil direject.',
                'success' => true,
                'status'  => 200,
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal mereject data: ' . $th->getMessage(),
                'success' => false,
                'status'  => 500,
            ], 500);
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
                    'no_lhp'      => $detail->cfr,
                    'no_sampel'   => $detail->no_sampel,
                    'kategori_2'  => $detail->kategori_2,
                    'kategori_3'  => $detail->kategori_3,
                    'menu'        => 'WS Final Udara',
                    'status'      => 'approve',
                    'approved_at' => Carbon::now(),
                    'approved_by' => $this->karyawan,
                ]);
            }

            $header = SwabTestHeader::whereIn('no_sampel', $request->no_sampel_list)
                ->update(['lhps' => 1]);

            if (!$header) {
                $header = MicrobioHeader::whereIn('no_sampel', $request->no_sampel_list)
                    ->update(['lhps' => 1]);
            }

            $header2 = SubKontrak::whereIn('no_sampel', $request->no_sampel_list)
                ->update(['lhps' => 1]);

            \App\Services\WsFinalApprovalService::finalizeSamples($orderDetails, true, $this->karyawan);

            DB::commit();
            return response()->json([
                'message' => 'Data berhasil diapprove.',
                'success' => true,
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal mengapprove data: ' . $th->getMessage(),
                'success' => false,
            ], 500);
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
                'id_microbiologi_header' => MicrobioHeader::class,
            ];
            foreach ($wsList as $wsUdara) {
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

            $subkontrak = Subkontrak::create([
                'no_sampel' => $request->no_sampel,
                'parameter' => $request->parameter,
                'created_by' => $this->karyawan,
                'category_id' => 4,
                'is_approve' => 1,
                'approved_by' => $this->karyawan,
                'approved_at' => Carbon::now(),
            ]);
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
            dd($e);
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

    public function getRegulasi(Request $request)
    {
        $data = MasterRegulasi::where('id_kategori', 4)
            ->where('is_active', true)
            ->get();
        return response()->json([
            'data' => $data,
        ], 200);
    }

    public function getTableRegulasi(Request $request)
    {
        $data = DB::table('tabel_regulasi')
            ->whereJsonContains('id_regulasi', (string) $request->id)
            ->first();

        return response()->json([
            'data' => $data,
        ], 200);
    }
}