<?php

namespace App\Http\Controllers\api;

use App\Helpers\HelperSatuan;
use App\Http\Controllers\Controller;
use App\Models\Parameter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Datatables;
use Carbon\Carbon;
use App\Models\HistoryAppReject;
use App\Models\HasilDirectUdara;
use App\Models\OrderDetail;
use App\Models\WsValueUdara;
use App\Models\DataLapanganMedanLM;
use App\Models\MasterKaryawan;
use App\Models\Subkontrak;
use App\Models\MasterBakumutu;
use App\Models\LingkunganHeader;
use App\Models\DirectLainHeader;
use App\Models\ErgonomiHeader;
use App\Models\SinarUvHeader;
use App\Models\MedanLmHeader;
use App\Models\DebuPersonalHeader;
use App\Models\ParameterFdl;

class WSFinalUdaraMedanMagnetController extends Controller
{
    private $categoryLingkunganKerja = [27];

    public function index(Request $request)
    {
        $data = \App\Services\WsFinalApprovalService::appendProgressAndFilter(
            $this->collectGelombangMikroRows($request),
            $request
        );

        return Datatables::of($data)->make(true);
    }

    public function tabCounts(Request $request)
    {
        try {
            $data = \App\Services\WsFinalApprovalService::appendProgressAndFilter(
                $this->collectGelombangMikroRows($request),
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

    private function collectGelombangMikroRows(Request $request)
    {
        $parameter = ParameterFdl::select('parameters')->where('nama_fdl', 'listrik_dan_magnet')->where('is_active', 1)->first();
        $parameterList = json_decode($parameter->parameters ?? '[]', true);
        $parameterList = is_array($parameterList) ? array_values(array_filter($parameterList)) : [];

        $regexPattern = implode('|', array_map(function ($val) {
            return preg_quote($val, '/');
        }, $parameterList));

        return OrderDetail::select(
            DB::raw("MAX(id) as max_id"),
            DB::raw("GROUP_CONCAT(DISTINCT tanggal_sampling SEPARATOR ', ') as tanggal_sampling"),
            DB::raw("GROUP_CONCAT(DISTINCT tanggal_terima SEPARATOR ', ') as tanggal_terima"),
            DB::raw("GROUP_CONCAT(DISTINCT no_sampel SEPARATOR ', ') as no_sampel"),
            'no_order',
            'nama_perusahaan',
            'cfr',
            'kategori_2',
            'kategori_3'
        )
            ->where('is_active', $request->is_active)
            ->where('kategori_2', '4-Udara')
            ->where('kategori_3', '27-Udara Lingkungan Kerja')
            ->where('status', 0)
            ->whereNotNull('tanggal_terima')
            ->when($regexPattern !== '', function ($q) use ($regexPattern) {
                return $q->whereRaw('parameter REGEXP ?', [$regexPattern]);
            }, function ($q) {
                return $q->whereRaw('1 = 0');
            })
            ->when($request->filled('year'), function ($q) use ($request) {
                return $q->whereYear('tanggal_sampling', $request->year);
            })
            ->groupBy('cfr', 'kategori_2', 'kategori_3', 'nama_perusahaan', 'no_order')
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

    private function hasAnyParameterName(array $names, array $candidates): bool
    {
        return count(array_intersect($names, $candidates)) > 0;
    }

    private function parseParameterNames($raw): array
    {
        $decoded = html_entity_decode((string) $raw);
        $decoded = str_replace('&quot;', '"', $decoded);
        $parsed = json_decode($decoded, true);

        if (is_array($parsed)) {
            return array_values(array_filter(array_map(function ($item) {
                $parts = explode(';', (string) $item);
                return trim($parts[1] ?? '');
            }, $parsed)));
        }

        $fallback = explode(';', $decoded);
        $name = trim($fallback[1] ?? '');
        $name = rtrim($name, ']"');

        return $name !== '' ? [$name] : [];
    }

    private function evaluationColumnVisibility(Request $request): array
    {
        $kategori3 = explode('-', (string) $request->kategori)[0];
        $names = $this->parseParameterNames($request->parameter);

        if ($kategori3 === '11') {
            return [
                'medan_magnet' => true,
                'power_density' => true,
                'medan_listrik' => true,
                'gelombang_elektro' => true,
            ];
        }

        if ($kategori3 === '27') {
            return [
                'medan_magnet' => $this->hasAnyParameterName($names, [
                    'Medan Magnet',
                    'Medan Magnet Statis',
                    'Medan Magnit Statis',
                ]),
                'power_density' => $this->hasAnyParameterName($names, ['Power Density']),
                'medan_listrik' => $this->hasAnyParameterName($names, ['Medan Listrik']),
                'gelombang_elektro' => $this->hasAnyParameterName($names, [
                    'Gelombang Elektro',
                    'Power Density',
                ]),
            ];
        }

        return [
            'medan_magnet' => false,
            'power_density' => false,
            'medan_listrik' => false,
            'gelombang_elektro' => false,
        ];
    }

    public function getDetailCfr(Request $request)
    {
        $data = OrderDetail::where('cfr', $request->cfr)
            ->orderByDesc('id')
            ->get()
            ->where('status', 0)
            ->map(function ($item) {
                $item->getAnyDataLapanganUdara();
                return $item;
            })->values();

        return response()->json([
            'data' => $data,
            'message' => 'Data retrieved successfully',
        ], 200);
    }

    public function detail(Request $request)
    {
        try {
            $hasilDirectList = HasilDirectUdara::where('no_sampel', $request->no_sampel)
                ->where('kode_menu', 'MEDAN_LM')
                ->where('is_approved', 1)
                ->where('is_active', 1)
                ->get();

            $regulasiDecoded = json_decode((string) $request->regulasi, true);
            $id_regulasi = (is_array($regulasiDecoded) && !empty($regulasiDecoded[0]))
                ? explode('-', (string) $regulasiDecoded[0])[0]
                : null;

            $rows = collect();

            foreach ($hasilDirectList as $hasilDirectUdara) {
                $inputFdl     = is_array($hasilDirectUdara->input_fdl) ? $hasilDirectUdara->input_fdl : [];
                $hasilAnalisa = is_array($hasilDirectUdara->hasil_analisa) ? $hasilDirectUdara->hasil_analisa : [];
                $hasilKoreksi = is_array($hasilDirectUdara->hasil_analisa_koreksi) ? $hasilDirectUdara->hasil_analisa_koreksi : [];
                $evaluasiTc   = is_array($hasilDirectUdara->evaluasi_tc) ? $hasilDirectUdara->evaluasi_tc : [];
                $legacyWs     = $hasilDirectUdara->legacy_ws_value_udara_id
                    ? WsValueUdara::find($hasilDirectUdara->legacy_ws_value_udara_id)
                    : null;

                $paramName = $hasilDirectUdara->nama_parameter;
                $fdlId = $inputFdl['id_fdl'][0] ?? null;
                $dataLapangan = $fdlId
                    ? DataLapanganMedanLM::find($fdlId)
                    : DataLapanganMedanLM::where('no_sampel', $hasilDirectUdara->no_sampel)
                        ->where('parameter', $paramName)
                        ->first();

                $bakuMutu = $id_regulasi
                    ? MasterBakumutu::where('id_parameter', $hasilDirectUdara->id_parameter)
                        ->where('id_regulasi', $id_regulasi)
                        ->where('is_active', 1)
                        ->select('baku_mutu', 'satuan', 'method')
                        ->first()
                    : null;

                $hasil1Raw = $hasilKoreksi['hasil1'] ?? $hasilAnalisa['hasil1'] ?? null;
                if (is_string($hasil1Raw)) {
                    $hasil1 = json_decode($hasil1Raw, true) ?: [];
                } elseif (is_array($hasil1Raw)) {
                    $hasil1 = $hasil1Raw;
                } else {
                    $hasil1 = [];
                }

                $satuanRegulasi = optional($bakuMutu)->satuan ?? ($hasilAnalisa['satuan'] ?? ($legacyWs->satuan ?? null));
                $frekuensi = $hasilKoreksi['frekuensi']
                    ?? $hasilAnalisa['frekuensi']
                    ?? ($legacyWs->frekuensi ?? null)
                    ?? ($hasil1['rata_frekuensi'] ?? null);

                $wsLike = (object) array_merge(
                    $legacyWs ? $legacyWs->toArray() : [],
                    $hasilAnalisa,
                    $hasilKoreksi
                );

                if ($this->isMedanMagnetWsSatuanParameter($paramName)) {
                    $rataMagnet = HelperSatuan::resolveWsHasilBySatuan($wsLike, $satuanRegulasi)
                        ?? $hasil1['rata_magnet'] ?? $hasil1['medan_magnet'] ?? null;
                } else {
                    $rataMagnet = $hasil1['rata_magnet'] ?? $hasil1['medan_magnet'] ?? $hasil1['medan_magnet_am'] ?? null;
                }

                $rataListrik = $hasil1['rata_listrik'] ?? $hasil1['medan_listrik'] ?? null;
                $nab = $evaluasiTc['nab'] ?? $hasilAnalisa['nab'] ?? ($legacyWs->nab ?? null);
                $nabPowerDensity = $evaluasiTc['nab_power_density'] ?? $hasilAnalisa['nab_power_density'] ?? ($legacyWs->nab_power_density ?? null);
                $nabMedanListrik = $evaluasiTc['nab_medan_listrik'] ?? $hasilAnalisa['nab_medan_listrik'] ?? ($legacyWs->nab_medan_listrik ?? null);
                $nabMedanMagnet = $evaluasiTc['nab_medan_magnet'] ?? $hasilAnalisa['nab_medan_magnet'] ?? ($legacyWs->nab_medan_magnet ?? null);
                $tindakan = $evaluasiTc['tindakan'] ?? ($legacyWs->tindakan ?? null);

                $rows->push([
                    'id'                => $hasilDirectUdara->id,
                    'no_sampel'         => $hasilDirectUdara->no_sampel,
                    'id_parameter'      => $hasilDirectUdara->id_parameter,
                    'parameter'         => $paramName,
                    'data_type'         => 'medan_lm',
                    'source'            => 'medan_lm',
                    'lhps'              => (int) $hasilDirectUdara->lhps,
                    'is_approve'        => (int) $hasilDirectUdara->is_approved,
                    'is_approved'       => (int) $hasilDirectUdara->is_approved,
                    'created_by'        => $hasilDirectUdara->approved_atasan_by ?? $hasilDirectUdara->created_by,
                    'approved_by'       => $hasilDirectUdara->approved_atasan_by,
                    'approved_at'       => $hasilDirectUdara->approved_atasan_at,
                    'created_at'        => $hasilDirectUdara->created_at,
                    'waktu_pemaparan'   => $inputFdl['waktu_pemaparan'] ?? optional($dataLapangan)->waktu_pemaparan,
                    'sumber_radiasi'    => optional($dataLapangan)->sumber_radiasi,
                    'waktu_pengukuran'  => optional($dataLapangan)->waktu_pengukuran,
                    'penamaan_titik'    => optional($dataLapangan)->keterangan,
                    'lokasi'            => optional($dataLapangan)->lokasi,
                    'satuan'            => $satuanRegulasi,
                    'baku_mutu'         => optional($bakuMutu)->baku_mutu,
                    'method'            => optional($bakuMutu)->method ?? Parameter::where('id', $hasilDirectUdara->id_parameter)->value('method') ?? '-',
                    'nab'               => $nab,
                    'nab_power_density' => $nabPowerDensity,
                    'nab_medan_listrik' => $nabMedanListrik,
                    'nab_medan_magnet'  => $nabMedanMagnet,
                    'tindakan'          => $tindakan,
                    'medan_magnet_am'   => $hasil1['medan_magnet_am'] ?? null,
                    'hasil_watt'        => $hasil1['hasil_watt'] ?? null,
                    'hasil_mwatt'       => $hasil1['hasil_mwatt'] ?? null,
                    'rata_magnet'       => $rataMagnet,
                    'rata_listrik'      => $rataListrik,
                    'rata_frekuensi'    => $frekuensi,
                    'datalapangan'      => $dataLapangan ? $dataLapangan->toArray() : null,
                    'ws_udara'          => [
                        'id'                => $hasilDirectUdara->id,
                        'nab'               => $nab,
                        'nab_power_density' => $nabPowerDensity,
                        'nab_medan_listrik' => $nabMedanListrik,
                        'nab_medan_magnet'  => $nabMedanMagnet,
                        'tindakan'          => $tindakan,
                        'parsed_hasil'      => [
                            'rata_frekuensi' => $frekuensi,
                        ],
                    ],
                ]);
            }

            return Datatables::of($rows)
                ->with([
                    'extracted_values'  => $this->parseParameterNames($request->parameter),
                    'column_visibility' => $this->evaluationColumnVisibility($request),
                ])
                ->make(true);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
                'line' => $th->getLine(),
            ], 401);
        }
    }

    public function detailLapangan(Request $request)
    {
        $parameterNames = [];

        if (is_array($request->parameter)) {
            foreach ($request->parameter as $param) {
                $paramParts = $param;
                if (isset($paramParts[1])) {
                    $parameterNames[] = trim($paramParts);
                }
            }
        }

        if ($request->kategori == 27) {
            try {
                $noOrder = explode('/', $request->no_sampel)[0] ?? null;
                $Lapangan = OrderDetail::where('no_order', $noOrder)
                    ->where(function ($q) use ($parameterNames) {
                        foreach ($parameterNames as $param) {
                            $q->orWhereJsonContains('parameter', $param);
                        }
                    })
                    ->get();

                $lapangan2 = $Lapangan->map(function ($item) {
                    return $item->no_sampel;
                })->unique()->sortBy(function ($item) {
                    return (int) explode('/', $item)[1];
                })->values();

                $totLapangan = $lapangan2->count();

                $parameterNamesClean = array_map(function ($p) {
                    return explode(';', $p)[1] ?? $p;
                }, $parameterNames);

                $data = DataLapanganMedanLM::where('no_sampel', $request->no_sampel)->first();
                if ($data) {
                    $urutan = $lapangan2->search($data->no_sampel);
                    $urutanDisplay = $urutan + 1;
                    $totLapangan = $lapangan2->count();

                    $dataArray = $data->toArray();
                    $dataArray['urutan'] = "{$urutanDisplay}/{$totLapangan}";

                    if ($this->hasAnyParameterName($parameterNamesClean, ['Medan Magnet Statis', 'Medan Magnit Statis'])) {
                        $dataArray['parameter'] = 'Medan Magnet Statis';
                    } elseif (in_array('Medan Listrik', $parameterNamesClean)) {
                        $dataArray['parameter'] = 'Medan Listrik';
                    } elseif (in_array('Power Density', $parameterNamesClean)) {
                        $dataArray['parameter'] = 'Power Density';
                    } elseif (in_array('Gelombang Elektro', $parameterNamesClean)) {
                        $dataArray['parameter'] = 'Gelombang Elektro';
                    }

                    return response()->json([
                        'data' => $dataArray,
                        'message' => 'Berhasil mendapatkan data',
                        'success' => true,
                        'status' => 200
                    ]);
                }
            } catch (\Exception $ex) {
                return response()->json([
                    'line' => $ex->getLine(),
                    'message' => 'error ' . $ex->getMessage(),
                ], 500);
            }
        } else {
            $data = [];
        }
    }

    public function rejectAnalys(Request $request)
    {
        try {
            if (in_array($request->kategori, $this->categoryLingkunganKerja)) {
                if ($request->data_type == 'subKontrak') {
                    $data = Subkontrak::where('id', $request->id)->update([
                        'is_approve' => 0,
                        'is_active' => 0,
                        'notes_reject' => $request->note,
                        'rejected_by' => $this->karyawan,
                        'rejected_at' => Carbon::now(),
                    ]);
                } else if ($request->data_type == 'medan_lm') {
                    if (!$request->filled('id')) {
                        return response()->json([
                            'message' => 'ID tidak ditemukan.',
                            'success' => false,
                            'status'  => 422,
                        ], 422);
                    }

                    DB::beginTransaction();
                    try {
                        $direct = HasilDirectUdara::where('id', $request->id)
                            ->where('kode_menu', 'MEDAN_LM')
                            ->where('is_active', 1)
                            ->first();

                        if (!$direct) {
                            DB::rollBack();
                            return response()->json([
                                'message' => 'Data hasil direct tidak ditemukan.',
                                'success' => false,
                                'status'  => 404,
                            ], 404);
                        }

                        $now = Carbon::now()->format('Y-m-d H:i:s');

                        $direct->is_approved    = 0;
                        $direct->lhps           = 0;
                        $direct->approved_tc_by = null;
                        $direct->approved_tc_at = null;
                        $direct->notes_reject   = $request->note;
                        $direct->rejected_by    = $this->karyawan;
                        $direct->rejected_at    = $now;
                        $direct->updated_by     = $this->karyawan;
                        $direct->updated_at     = $now;
                        $direct->save();

                        if ($direct->legacy_header_id) {
                            MedanLmHeader::where('id', $direct->legacy_header_id)->update([
                                'is_approve'   => 0,
                                'lhps'         => 0,
                                'notes_reject' => $request->note,
                                'rejected_by'  => $this->karyawan,
                                'rejected_at'  => $now,
                                'approved_by'  => null,
                                'approved_at'  => null,
                            ]);
                        }

                        \App\Services\WsFinalApprovalService::rejectDirectUdara($direct);

                        DB::commit();
                        return response()->json([
                            'message' => 'Berhasil, Silahkan Cek di Analys!',
                            'success' => true,
                            'status'  => 200,
                        ], 200);
                    } catch (\Throwable $ex) {
                        DB::rollBack();
                        return response()->json([
                            'message' => 'Gagal mereject data: ' . $ex->getMessage(),
                            'success' => false,
                            'status'  => 500,
                        ], 500);
                    }
                } else {
                    return response()->json(['message' => 'Invalid data_type provided.'], 400);
                }

                if ($data) {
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
        if ($request->id) {
            if (in_array($request->kategori, $this->categoryLingkunganKerja)) {
                if ($request->data_type == 'subKontrak') {
                    $data = Subkontrak::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();

                    if ($data) {
                        $cek = Subkontrak::where('id', $data->id)->first();
                        $cek->lhps = 0;
                        $cek->save();

                        return response()->json([
                            'message' => 'Data has ben Rejected',
                            'success' => true,
                            'status' => 201,
                        ], 201);
                    } else {
                        $dat = Subkontrak::where('id', $request->id)->first();
                        $dat->lhps = 1;
                        $dat->save();

                        return response()->json([
                            'message' => 'Data has ben Approved',
                            'success' => true,
                            'status' => 200,
                        ], 200);
                    }
                } else if ($request->data_type == 'medan_lm') {
                    DB::beginTransaction();
                    try {
                        $direct = HasilDirectUdara::where('id', $request->id)
                            ->where('kode_menu', 'MEDAN_LM')
                            ->where('is_active', 1)
                            ->first();

                        if (!$direct) {
                            DB::rollBack();
                            return response()->json([
                                'message' => 'Data hasil direct tidak ditemukan.',
                                'success' => false,
                                'status'  => 404,
                            ], 404);
                        }

                        if ($request->filled('no_sampel') && $direct->no_sampel !== $request->no_sampel) {
                            DB::rollBack();
                            return response()->json([
                                'message' => 'Nomor sampel tidak sesuai dengan baris hasil direct.',
                                'success' => false,
                                'status'  => 422,
                            ], 422);
                        }

                        if ($request->filled('parameter') && $direct->nama_parameter && $direct->nama_parameter !== $request->parameter) {
                            DB::rollBack();
                            return response()->json([
                                'message' => 'Parameter tidak sesuai dengan baris hasil direct.',
                                'success' => false,
                                'status'  => 422,
                            ], 422);
                        }

                        $now = Carbon::now()->format('Y-m-d H:i:s');
                        $cancelling = (int) $direct->lhps === 1;

                        if ($cancelling) {
                            $direct->lhps           = 0;
                            $direct->approved_tc_at = null;
                            $direct->approved_tc_by = null;
                        } else {
                            $direct->lhps           = 1;
                            $direct->approved_tc_at = $now;
                            $direct->approved_tc_by = $this->karyawan;
                        }

                        $direct->updated_at = $now;
                        $direct->updated_by = $this->karyawan;
                        $direct->save();

                        if ($direct->legacy_header_id) {
                            MedanLmHeader::where('id', $direct->legacy_header_id)
                                ->update(['lhps' => $cancelling ? 0 : 1]);
                        }

                        \App\Services\WsFinalApprovalService::approveDirectUdara($direct, $this->karyawan);

                        DB::commit();
                        return response()->json([
                            'message' => $cancelling ? 'Data has ben Rejected' : 'Data has ben Approved',
                            'success' => true,
                            'status'  => $cancelling ? 201 : 200,
                        ], $cancelling ? 201 : 200);
                    } catch (\Throwable $th) {
                        DB::rollBack();
                        return response()->json([
                            'message' => 'Gagal Approve: ' . $th->getMessage(),
                            'success' => false,
                            'status'  => 500,
                        ], 500);
                    }
                } else {
                    return response()->json([
                        'message' => 'Data Tidak Ditemukan',
                        'status' => 401,
                    ], 401);
                }
            } else {
                $data = [];
            }
        } else {
            return response()->json([
                'message' => 'Gagal Approve',
                'status' => 401,
            ], 401);
        }
    }

    public function AddSubKontrak(Request $request)
    {
        DB::beginTransaction();
        try {
            if ($request->subCategory == 11 || $request->subCategory == 27) {
                $data = new Subkontrak();
                $data->no_sampel = $request->no_sampel;
                $data->category_id = $request->category;
                $data->parameter = $request->parameter;
                $data->note = $request->keterangan;
                $data->jenis_pengujian = $request->jenis_pengujian;
                $data->is_active = true;
                $data->is_approve = 1;
                $data->approved_at = Carbon::now()->format('Y-m-d H:i:s');
                $data->approved_by = $this->karyawan;
                $data->created_at = Carbon::now()->format('Y-m-d H:i:s');
                $data->created_by = $this->karyawan;
                $data->save();

                $ws = new WsValueLingkungan();
                $ws->no_sampel = $request->no_sampel;
                $ws->id_subkontrak = $data->id;
                $ws->flow = $request->flow;
                $ws->durasi = $request->durasi;
                $ws->C = $request->C;
                $ws->C1 = $request->C1;
                $ws->C2 = $request->C2;
                $ws->is_active = true;
                $ws->status = 0;
                $ws->save();
            }

            DB::commit();
            return response()->json([
                'message' => 'Data has ben Added',
                'success' => true,
                'status' => 200,
            ], 200);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => $e->getMessage(),
                'status' => 401
            ], 401);
        }
    }

    public function validasiApproveWSApi(Request $request)
    {
        DB::beginTransaction();
        try {
            if (!$request->filled('id')) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Data Not Found.!',
                    'status'  => 401,
                    'success' => false,
                ], 401);
            }

            $data = OrderDetail::where('id', $request->id)
                ->where('is_active', 1)
                ->first();

            if (!$data) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Data Not Found.!',
                    'status'  => 404,
                    'success' => false,
                ], 404);
            }

            $now = Carbon::now()->format('Y-m-d H:i:s');

            Subkontrak::where('no_sampel', $data->no_sampel)
                ->where('is_active', 1)
                ->update(['lhps' => 1]);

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
                'approved_at' => $now,
                'approved_by' => $this->karyawan,
            ]);

            $directs = HasilDirectUdara::where('is_active', 1)
                ->where('kode_menu', 'MEDAN_LM')
                ->where('is_approved', 1)
                ->where('id_order_detail', $data->id)
                ->get();

            foreach ($directs as $direct) {
                $direct->lhps           = 1;
                $direct->approved_tc_at = $now;
                $direct->approved_tc_by = $this->karyawan;
                $direct->updated_at     = $now;
                $direct->updated_by     = $this->karyawan;
                $direct->save();
            }

            if ($directs->isNotEmpty()) {
                $legacyHeaderIds = $directs->pluck('legacy_header_id')->filter()->unique()->values()->all();
                if (!empty($legacyHeaderIds)) {
                    MedanLmHeader::whereIn('id', $legacyHeaderIds)->update(['lhps' => 1]);
                }

                \App\Services\WsFinalApprovalService::approveDirectUdaraBatch(
                    $directs,
                    $this->karyawan,
                    collect([$data])
                );
            } else {
                MedanLmHeader::where('no_sampel', $data->no_sampel)
                    ->where('is_active', 1)
                    ->update(['lhps' => 1]);

                \App\Services\WsFinalApprovalService::finalizeSample($data, true, $this->karyawan);
            }

            DB::commit();
            $this->resultx = 'Data hasbeen Approved.!';

            return response()->json([
                'message' => $this->resultx,
                'status'  => 200,
                'success' => true,
            ], 200);
        } catch (\Throwable $e) {
            DB::rollback();
            return response()->json([
                'message' => $e->getMessage(),
            ], 401);
        }
    }

    public function getKaryawan(Request $request)
    {
        return MasterKaryawan::where('is_active', true)->get();
    }

    public function updateTindakan(Request $request)
    {
        try {
            if (!$request->filled('id')) {
                return response()->json([
                    'message' => 'ID tidak ditemukan.',
                    'status'  => 422,
                ], 422);
            }

            $direct = HasilDirectUdara::where('kode_menu', 'MEDAN_LM')
                ->where('is_active', 1)
                ->where('id', $request->id)
                ->first();

            if (!$direct) {
                return response()->json([
                    'message' => 'Data hasil direct tidak ditemukan.',
                    'status'  => 404,
                ], 404);
            }

            $evaluasiTc = is_array($direct->evaluasi_tc) ? $direct->evaluasi_tc : [];
            $evaluasiTc['tindakan'] = $request->tindakan;
            $direct->evaluasi_tc = $evaluasiTc;
            $direct->save();

            if ($direct->legacy_ws_value_udara_id) {
                WsValueUdara::where('id', $direct->legacy_ws_value_udara_id)
                    ->update(['tindakan' => $request->tindakan]);
            }

            return response()->json([
                'message' => 'Data berhasil diupdate.',
                'status'  => 200,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'status'  => 401,
            ], 401);
        }
    }

    public function updateBagianTubuh(Request $request)
    {
        try {
            if (!$request->filled('id')) {
                return response()->json([
                    'message' => 'ID tidak ditemukan.',
                    'status'  => 422,
                ], 422);
            }

            $direct = HasilDirectUdara::where('kode_menu', 'MEDAN_LM')
                ->where('is_active', 1)
                ->where('id', $request->id)
                ->first();

            if (!$direct) {
                return response()->json([
                    'message' => 'Data hasil direct tidak ditemukan.',
                    'status'  => 404,
                ], 404);
            }

            $evaluasiTc = is_array($direct->evaluasi_tc) ? $direct->evaluasi_tc : [];
            $evaluasiTc['bagian_tubuh'] = $request->bag_tubuh;
            $direct->evaluasi_tc = $evaluasiTc;
            $direct->save();

            if ($direct->legacy_header_id) {
                MedanLmHeader::where('id', $direct->legacy_header_id)
                    ->update(['bagian_tubuh' => $request->bag_tubuh]);
            }

            return response()->json([
                'message' => 'Data berhasil diupdate.',
                'status'  => 200,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'status'  => 401,
            ], 401);
        }
    }

    public function updateNab(Request $request)
    {
        try {
            if (!$request->filled('id')) {
                return response()->json([
                    'message' => 'ID tidak ditemukan.',
                    'status'  => 422,
                ], 422);
            }

            $direct = HasilDirectUdara::where('kode_menu', 'MEDAN_LM')
                ->where('is_active', 1)
                ->where('id', $request->id)
                ->first();

            if (!$direct) {
                return response()->json([
                    'message' => 'Data hasil direct tidak ditemukan.',
                    'status'  => 404,
                ], 404);
            }

            $evaluasiTc = is_array($direct->evaluasi_tc) ? $direct->evaluasi_tc : [];
            $legacyUpdates = [];

            if ($request->filled('nab')) {
                $evaluasiTc['nab'] = $request->nab;
                $legacyUpdates['nab'] = $request->nab;
            }
            if ($request->filled('nab_power_density')) {
                $evaluasiTc['nab_power_density'] = $request->nab_power_density;
                $legacyUpdates['nab_power_density'] = $request->nab_power_density;
            }
            if ($request->filled('nab_medan_listrik')) {
                $evaluasiTc['nab_medan_listrik'] = $request->nab_medan_listrik;
                $legacyUpdates['nab_medan_listrik'] = $request->nab_medan_listrik;
            }
            if ($request->filled('nab_medan_magnet')) {
                $evaluasiTc['nab_medan_magnet'] = $request->nab_medan_magnet;
                $legacyUpdates['nab_medan_magnet'] = $request->nab_medan_magnet;
            }

            $direct->evaluasi_tc = $evaluasiTc;
            $direct->save();

            if ($direct->legacy_ws_value_udara_id && !empty($legacyUpdates)) {
                WsValueUdara::where('id', $direct->legacy_ws_value_udara_id)
                    ->update($legacyUpdates);
            }

            return response()->json([
                'message' => 'Data berhasil diupdate.',
                'status'  => 200,
            ]);
        } catch (\Throwable $e) {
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
            $now = Carbon::now()->format('Y-m-d H:i:s');
            $orderDetail = OrderDetail::where('no_sampel', $request->no_sampel)
                ->where('is_active', 1)
                ->first();

            $directs = HasilDirectUdara::where('is_active', 1)
                ->where('kode_menu', 'MEDAN_LM')
                ->when($orderDetail, function ($q) use ($orderDetail) {
                    $q->where('id_order_detail', $orderDetail->id);
                }, function ($q) use ($request) {
                    $q->where('no_sampel', $request->no_sampel);
                })
                ->get();

            $updatedFdl = false;
            $legacyHeaderIds = [];

            foreach ($directs as $direct) {
                $direct->is_approved    = 0;
                $direct->lhps           = 0;
                $direct->approved_tc_by = null;
                $direct->approved_tc_at = null;
                $direct->rejected_by    = $this->karyawan;
                $direct->rejected_at    = $now;
                if ($request->filled('note')) {
                    $direct->notes_reject = $request->note;
                }
                $direct->updated_by = $this->karyawan;
                $direct->updated_at = $now;
                $direct->save();

                if ($direct->legacy_header_id) {
                    $legacyHeaderIds[] = $direct->legacy_header_id;
                }

                $fdlIds = is_array($direct->input_fdl['id_fdl'] ?? null)
                    ? array_filter($direct->input_fdl['id_fdl'])
                    : [];

                $q = DataLapanganMedanLM::where('no_sampel', $request->no_sampel);
                if (!empty($fdlIds)) {
                    $q->whereIn('id', $fdlIds);
                }
                $updatedFdl = $q->update(['is_approve' => 0]) > 0 || $updatedFdl;

                \App\Services\WsFinalApprovalService::rejectDirectUdara($direct, $orderDetail);
            }

            if (!$updatedFdl) {
                DataLapanganMedanLM::where('no_sampel', $request->no_sampel)->update([
                    'is_approve' => 0,
                ]);
            }

            $legacyHeaderIds = array_values(array_unique($legacyHeaderIds));
            if (!empty($legacyHeaderIds)) {
                MedanLmHeader::whereIn('id', $legacyHeaderIds)->update([
                    'is_approve'  => 0,
                    'lhps'        => 0,
                    'rejected_by' => $this->karyawan,
                    'rejected_at' => $now,
                ]);
            } else {
                MedanLmHeader::where('no_sampel', $request->no_sampel)
                    ->where('is_active', 1)
                    ->update([
                        'is_approve' => 0,
                        'lhps'       => 0,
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

    public function handleApproveAll(Request $request)
    {
        DB::beginTransaction();
        try {
            $now = Carbon::now()->format('Y-m-d H:i:s');
            $noSampelList = is_array($request->no_sampel_list) ? $request->no_sampel_list : [];

            $orderDetails = OrderDetail::whereIn('no_sampel', $noSampelList)
                ->where('is_active', 1)
                ->get();

            $orderDetailIds = $orderDetails->pluck('id')->all();

            OrderDetail::whereIn('id', $orderDetailIds)->update(['status' => 1]);

            foreach ($orderDetails as $detail) {
                HistoryAppReject::insert([
                    'no_lhp'      => $detail->cfr,
                    'no_sampel'   => $detail->no_sampel,
                    'kategori_2'  => $detail->kategori_2,
                    'kategori_3'  => $detail->kategori_3,
                    'menu'        => 'WS Final Udara',
                    'status'      => 'approve',
                    'approved_at' => $now,
                    'approved_by' => $this->karyawan,
                ]);
            }

            $directs = HasilDirectUdara::where('is_active', 1)
                ->where('kode_menu', 'MEDAN_LM')
                ->where('is_approved', 1)
                ->whereIn('id_order_detail', $orderDetailIds)
                ->get();

            foreach ($directs as $direct) {
                $direct->lhps           = 1;
                $direct->approved_tc_at = $now;
                $direct->approved_tc_by = $this->karyawan;
                $direct->updated_at     = $now;
                $direct->updated_by     = $this->karyawan;
                $direct->save();
            }

            $legacyHeaderIds = $directs->pluck('legacy_header_id')->filter()->unique()->values()->all();
            if (!empty($legacyHeaderIds)) {
                MedanLmHeader::whereIn('id', $legacyHeaderIds)->update(['lhps' => 1]);
            }

            if ($directs->isNotEmpty()) {
                \App\Services\WsFinalApprovalService::approveDirectUdaraBatch(
                    $directs,
                    $this->karyawan,
                    $orderDetails
                );
            }

            $directOrderIds = $directs->pluck('id_order_detail')->unique()->all();
            $legacyOnlyDetails = $orderDetails->whereNotIn('id', $directOrderIds)->values();
            if ($legacyOnlyDetails->isNotEmpty()) {
                MedanLmHeader::whereIn('no_sampel', $legacyOnlyDetails->pluck('no_sampel')->all())
                    ->where('is_active', 1)
                    ->update(['lhps' => 1]);

                \App\Services\WsFinalApprovalService::finalizeSamples($legacyOnlyDetails, true, $this->karyawan);
            }

            DB::commit();

            return response()->json([
                'message' => 'Data berhasil diapprove.',
                'success' => true,
                'status'  => 200,
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal mengapprove data: ' . $th->getMessage(),
                'success' => false,
                'status'  => 500,
            ], 500);
        }
    }

    private function isMedanMagnetWsSatuanParameter(?string $parameter): bool
    {
        return in_array($parameter, [
            'Medan Magnet',
            'Kekuatan Medan Magnet',
            'Medan Magnet Statis',
            'Medan Magnit Statis',
        ], true);
    }
}
