<?php

namespace App\Http\Controllers\api;

use App\Jobs\ApproveWsParameterJob;
use App\Helpers\HelperSatuan;
use App\Helpers\KoreksiO2Master;
use App\Http\Controllers\Controller;
use App\Models\DataLapanganEmisiCerobong;
use App\Models\EmisiCerobongHeader;
use App\Models\HistoryAppReject;
use App\Models\IsokinetikHeader;
use App\Models\MasterBakumutu;
use App\Models\MasterRegulasi;
use App\Models\MdlEmisi;
use App\Models\OrderDetail;
use App\Models\Parameter;
use App\Models\Subkontrak;
use App\Models\WsValueEmisiCerobong;
use App\Services\WsFinalEmisiUpdateNilaiUjiService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Datatables;

class WsFinalEmisiEmisiSumberTidakBergerakController extends Controller
{

    public function index(Request $request)
    {
        $data =
            \App\Services\WsFinalApprovalService::appendProgressAndFilter(
                $this->collectEmisiSumberTidakBergerakRows($request),
                $request
            );
        // OrderDetail::with(['dataLapanganEmisiCerobong'])->where('is_active', $request->is_active)
        //     ->where('kategori_2', '5-Emisi')
        //     ->where('kategori_3', '34-Emisi Sumber Tidak Bergerak')
        // 	->where('parameter', 'not like', '%Iso-%')
        //     ->where('status', 0)
        //     ->whereNotNull('tanggal_terima')
        //     ->when($request->filled('year'), function ($q) use ($request) {
        //         return $q->whereYear('tanggal_sampling', (int) $request->year);
        //     })
        //     ->when($request->filled('from') && $request->filled('to'), function ($q) use ($request) {
        //         $from = $request->from . '-01';
        //         $to = date('Y-m-t', strtotime($request->to . '-01'));
        //         return $q->whereBetween('tanggal_sampling', [$from, $to]);
        //     })
        //     ->when(
        //         !$request->filled('year') && !$request->filled('from') && !$request->filled('to') && $request->date,
        //         fn($q) => $q->whereYear('tanggal_sampling', explode('-', $request->date)[0])->whereMonth('tanggal_sampling', explode('-', $request->date)[1])
        //     )
        //     ->orderBy('tanggal_sampling', 'asc');
        return Datatables::of($data)->make(true);
    }

    public function tabCounts(Request $request)
    {
        try {
            $data = \App\Services\WsFinalApprovalService::appendProgressAndFilter(
                $this->collectEmisiSumberTidakBergerakRows($request),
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

    private function collectEmisiSumberTidakBergerakRows(Request $request)
    {
        return
            OrderDetail::with(['dataLapanganEmisiCerobong'])->where('is_active', $request->is_active)
            ->where('kategori_2', '5-Emisi')
            ->where('kategori_3', '34-Emisi Sumber Tidak Bergerak')
            ->where('parameter', 'not like', '%Iso-%')
            ->where('status', 0)
            ->whereNotNull('tanggal_terima')
            ->when($request->filled('year'), function ($q) use ($request) {
                return $q->whereYear('tanggal_sampling', (int) $request->year);
            })
            ->when($request->filled('from') && $request->filled('to'), function ($q) use ($request) {
                $from = $request->from . '-01';
                $to = date('Y-m-t', strtotime($request->to . '-01'));
                return $q->whereBetween('tanggal_sampling', [$from, $to]);
            })
            ->when(
                !$request->filled('year') && !$request->filled('from') && !$request->filled('to') && $request->date,
                fn($q) => $q->whereYear('tanggal_sampling', explode('-', $request->date)[0])->whereMonth('tanggal_sampling', explode('-', $request->date)[1])
            )
            ->orderBy('tanggal_sampling', 'asc')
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

    public function detail(Request $request)
    {
        // $paramOrder = $request->paramOrder;
        // dd($paramOrder);
        $parameter = OrderDetail::where('no_sampel', $request->no_sampel)
            ->where('is_active', true)
            ->first()->parameter;
        $parameterArray = json_decode($parameter, true);
        $parameterNames = array_map(function ($param) {
            $parts = explode(';', $param);
            return trim(end($parts));
        }, $parameterArray);
        $data1 = IsokinetikHeader::with(['ws_value'])
            ->where('is_approved', 1)
            ->where('is_active', 1)
            ->where('parameter', '!=', 'Iso-ResTime')
            ->whereIn('parameter', $parameterNames)
            ->where('no_sampel', $request->no_sampel)
            ->get()->map(function ($item) {
                $item['data_type'] = 'isokinetik_header';
                return $item;
            });
        $data2 = EmisiCerobongHeader::with(['ws_value_cerobong', 'data_lapangan'])
            ->where('no_sampel', $request->no_sampel)
            ->where('is_approved', 1)
            ->whereIn('parameter', $parameterNames)
            ->where('is_active', 1)
            ->get()
            ->map(function ($item) {
                $item['data_type'] = 'emisi_cerobong_header';
                if (
                    isset($item['data_lapangan']['arah_pengamat_opasitas']) &&
                    is_string($item['data_lapangan']['arah_pengamat_opasitas'])
                ) {
                    $item['data_lapangan']['arah_pengamat_opasitas'] = json_decode($item['data_lapangan']['arah_pengamat_opasitas'], true);
                }
                if (
                    isset($item['data_lapangan']['jarak_pengamat']) &&
                    is_string($item['data_lapangan']['jarak_pengamat'])
                ) {
                    $item['data_lapangan']['jarak_pengamat'] = json_decode($item['data_lapangan']['jarak_pengamat'], true);
                }
                if (
                    isset($item['data_lapangan']['warna_emisi']) &&
                    is_string($item['data_lapangan']['warna_emisi'])
                ) {
                    $item['data_lapangan']['warna_emisi'] = json_decode($item['data_lapangan']['warna_emisi'], true);
                }
                if (
                    isset($item['data_lapangan']['warna_latar']) &&
                    is_string($item['data_lapangan']['warna_latar'])
                ) {
                    $item['data_lapangan']['warna_latar'] = json_decode($item['data_lapangan']['warna_latar'], true);
                }
                return $item;
            });
        $data3 = Subkontrak::with(['ws_value_cerobong'])
            ->where('no_sampel', $request->no_sampel)
            ->where('is_approve', 1)
            // ->whereIn('parameter', $paramOrder)
            ->where('is_active', 1)
            ->get()
            ->map(function ($item) {
                $item['data_type'] = 'subkontrak';
                return $item;
            });
        $data1Arr = $data1->toArray();
        $data2Arr = $data2->toArray();
        $data3Arr = $data3->toArray();
        $data = array_merge($data1Arr, $data2Arr, $data3Arr);
        // dd($data);
        foreach ($data as &$item) {
            $item['method']            = null;
            $item['baku_mutu']         = null;
            $item['satuan']            = null;
            $item['jenis_persyaratan'] = null;
            $item['koreksi_o2']        = null;
            $item['regulasi']          = $request->regulasi ?: null;
            if ($request->regulasi) {
                $bakuMutu = KoreksiO2Master::findBakumutu($request->regulasi, $item['parameter']);
                if ($bakuMutu) {
                    $item['method']            = $bakuMutu->method;
                    $item['baku_mutu']         = $bakuMutu->baku_mutu;
                    $item['satuan']            = $bakuMutu->satuan;
                    $item['jenis_persyaratan'] = $bakuMutu->nama_header;
                    $item['koreksi_o2']        = KoreksiO2Master::availableValue($bakuMutu->koreksi_o2);
                }
            }
        }
        $getSatuan = new HelperSatuan;
        $parameters = collect(json_decode($parameter))->map(fn($item) => ['id' => explode(";", $item)[0], 'parameter' => explode(";", $item)[1]]);
        $mdlEmisi = MdlEmisi::whereIn('parameter_id', $parameters->pluck('id'))->get();
        $getHasilUji = function ($index, $parameterId, $hasilUji) use ($mdlEmisi) {
            if ($hasilUji && $hasilUji !== "-" && !str_contains($hasilUji, '<')) {
                $colToSearch = "C$index";
                $mdlEmisi = $mdlEmisi->where('parameter_id', $parameterId)->whereNotNull($colToSearch)->first();
                if ($mdlEmisi && (float) $mdlEmisi->$colToSearch > (float) $hasilUji) {
                    $hasilUji = "<" . $mdlEmisi->$colToSearch;
                }
            }
            return $hasilUji;
        };
        $parameterMap = $parameters->pluck('id', 'parameter');
        $resolveIdParameter = function (array $item) use ($parameterMap) {
            $idParameter = $item['id_parameter'] ?? null;
            if ($idParameter === null && isset($item['parameter'])) {
                $idParameter = $parameterMap[$item['parameter']] ?? null;
            }

            return $idParameter;
        };
        return Datatables::of($data)
            ->addColumn('nilai_uji', function ($item)
            use ($getSatuan, $getHasilUji, $resolveIdParameter) {
                $satuan = $item['satuan'] ?? '-';
                $index  = $getSatuan->emisi($satuan);
                $ws = $item['ws_value_cerobong'] ?? null;
                if (!$ws) return "noWs";
                $ws = (array) $ws;
                $idParameter = $resolveIdParameter($item);
                if ($index === null) {
                    // kalau masih null, ini header non-uji
                    if ($idParameter === null) {
                        return $ws['f_koreksi_c'] ?? '-';
                    }
                    $nilai = null;
                    for ($i = config('column_ws.ws_value_emisi.min'); $i <= config('column_ws.ws_value_emisi.max'); $i++) {
                        $key = $i === 0 ? 'f_koreksi_c' : 'f_koreksi_c' . $i;
                        if (!empty($ws[$key])) {
                            $nilai = $ws[$key];
                            break;
                        }
                    }
                    if ($nilai === null) {
                        for ($i = config('column_ws.ws_value_emisi.min'); $i <= config('column_ws.ws_value_emisi.max'); $i++) {
                            $key = $i === 0 ? 'C' : 'C' . $i;
                            if ($i == 3) {
                                $nilai = !empty($ws[$key])
                                    ? $ws[$key]
                                    : ($ws['C3_persen'] ?? null);
                                break;
                            } elseif (!empty($ws[$key])) {
                                $nilai = $ws[$key];
                                break;
                            }
                        }
                    }
                    $nilai = $nilai ?? '-';
                    return $getHasilUji('', $idParameter, $nilai);
                }
                // ===== index !== null =====
                $field       = $index;
                $hasilKey    = "C$field";
                $fKoreksiKey = "f_koreksi_c$field";
                $nilai = $ws[$fKoreksiKey] ?? $ws[$hasilKey] ?? null;
                if ($nilai !== null) {
                    return $getHasilUji($index, $idParameter, $nilai);
                }
                $nilai = $ws['f_koreksi_c'] ?? $ws['C'] ?? '-';
                return $getHasilUji($index, $idParameter, $nilai);
            })
            ->addColumn('nilai_terkoreksi', function ($item)
            use ($getSatuan, $getHasilUji, $resolveIdParameter) {
                $ws = $item['ws_value_cerobong'] ?? null;
                if (! $ws) {
                    return '-';
                }
                $ws         = (array) $ws;
                $satuan     = $item['satuan'] ?? null;
                $nilai      = $this->resolveNilaiTerkoreksiRaw($ws, $getSatuan, $satuan);
                if ($nilai === null) {
                    return '-';
                }
                $index        = $satuan ? $getSatuan->emisi($satuan) : null;
                $idParameter  = $resolveIdParameter($item);
                $indexForMdl  = $index === null ? '' : $index;

                return $getHasilUji($indexForMdl, $idParameter, $nilai);
            })
            ->addColumn('nama_verifikator', function ($item) {
                $ws = $item['ws_value_cerobong'] ?? null;
                if (is_array($ws)) {
                    return $ws['created_by'] ?? $item['created_by'] ?? '-';
                }
                if (is_object($ws)) {
                    return $ws->created_by ?? $item['created_by'] ?? '-';
                }

                return $item['created_by'] ?? '-';
            })
            ->make(true);
    }

    public function detailLapangan(Request $request)
    {
        try {
            $data = DataLapanganEmisiCerobong::where('no_sampel', $request->no_sampel)
                ->get();
            return response()->json([
                'data'    => $data,
                'success' => true,
                'status'  => 200,
            ]);
        } catch (\Exception $ex) {
            return response()->json([
                'message' => $ex->getMessage(),
                'success' => false,
                'status'  => 400,
            ]);
        }
    }

    public function koreksiO2(Request $request)
    {
        DB::beginTransaction();
        try {
            $dataLapangan = DataLapanganEmisiCerobong::where('no_sampel', $request->no_sampel)->first();
            $orderDetail = OrderDetail::where('no_sampel', $request->no_sampel)
                ->where('is_active', true)
                ->first();
            if (!$orderDetail) {
                return response()->json([
                    'message' => 'Data tidak ditemukan di kategori EMISI.'
                ], 404);
            }
            $faktor_koreksi = KoreksiO2Master::resolveFaktor($request, $orderDetail, $request->parameter);
            $emisiCerobong = EmisiCerobongHeader::where([
                'no_sampel' => $request->no_sampel,
                'parameter' => $request->parameter,
                'is_active' => true
            ])->first();
            $emisiSubkontrak = Subkontrak::where([
                'no_sampel' => $request->no_sampel,
                'parameter' => $request->parameter,
                'is_active' => true
            ])->first();
            $wsQuery = WsValueEmisiCerobong::where('no_sampel', $request->no_sampel)
                ->where('is_active', true);
            if ($emisiCerobong) {
                $wsQuery->where('id_emisi_cerobong_header', $emisiCerobong->id);
            } elseif ($emisiSubkontrak) {
                $wsQuery->where('id_subkontrak', $emisiSubkontrak->id);
            } else {
                return response()->json([
                    'message' => 'Data emisi tidak ditemukan.'
                ], 404);
            }
            $wsValue = $wsQuery->first();
            if (!$wsValue) {
                return response()->json([
                    'message' => 'Data C1 tidak ditemukan.',
                    'success' => false
                ], 404);
            }

            $keterangan = $request->jenis_koreksi ?? [];
            // logic koreksi o2
            if ($faktor_koreksi > 0) {
                $satuan = $request->filled('satuan')
                    ? $request->satuan
                    : ($wsValue->satuan ?? null);
                $parameterId = $request->filled('id_parameter')
                    ? (int) $request->id_parameter
                    : Parameter::where('nama_lab', $request->parameter)
                        ->where('id_kategori', 5)
                        ->where('is_active', true)
                        ->value('id');
                $rawHasil = $this->resolveHasilUjiKoreksiO2(
                    $wsValue,
                    $satuan,
                    $parameterId ? (int) $parameterId : null
                );
                if ($rawHasil === null) {
                    return response()->json([
                        'message' => 'Data hasil uji untuk koreksi tidak ditemukan.',
                        'success' => false,
                    ], 404);
                }
                $keterangan[] = 'Angka koreksi ' . $faktor_koreksi . '%';
                $wsValue->input_koreksi = $faktor_koreksi;
                // kalau hasil nya mdl maka gunakan hasil mdl pada nil_koreksi
                if (strpos($rawHasil, '<') !== false) {
                    $wsValue->nil_koreksi = $rawHasil;
                } else {
                    $nilaiUji = $this->parseNumericHasilUji($rawHasil);
                    if ($nilaiUji === null) {
                        return response()->json([
                            'message' => 'Nilai uji tidak valid untuk koreksi O2.',
                            'success' => false,
                        ], 422);
                    }
                    $o2 = (float) $dataLapangan->O2;
                    $pembagiO2 = 21 - $o2;
                    if (abs($pembagiO2) < 1e-9) {
                        return response()->json([
                            'message' => 'Nilai O2 lapangan tidak valid untuk koreksi.',
                            'success' => false,
                        ], 422);
                    }
                    $hasil = ((21 - $faktor_koreksi) / $pembagiO2) * $nilaiUji;
                    $getSatuan = new HelperSatuan;
                    $index = $satuan ? $getSatuan->emisi($satuan) : null;
                    $wsValue->nil_koreksi = $this->formatHasilKoreksiO2WithMdl(
                        $hasil,
                        $index ?? '',
                        $parameterId ? (int) $parameterId : null
                    );
                }
                $wsValue->keterangan_koreksi = json_encode($keterangan);
                $wsValue->C3_persen = $dataLapangan->O2;
                if ($satuan) {
                    $wsValue->satuan = $satuan;
                }
            } else {
                $wsValue->keterangan_koreksi = json_encode($keterangan);
                $wsValue->nil_koreksi = NULL;
            }
            // logic koreksi o2 end

            $wsValue->is_active = true;
            $wsValue->updated_at = Carbon::now();
            $wsValue->updated_by = $this->karyawan;
            $wsValue->save();
            DB::commit();
            return response()->json([
                'message' => 'Data berhasil diupdate.',
                'success' => true
            ], 200);
        } catch (\DomainException $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode());
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'message' => 'Terjadi kesalahan: ' . $e->getMessage()
            ], 500);
        }
    }

    public function rejectAnalys(Request $request)
    {
        try {
            if ($request->type == 'emisi_cerobong_header') {
                $data = EmisiCerobongHeader::where('id', $request->id)->update([
                    'is_approved'  => 0,
                    'is_active'    => false,
                    'notes_reject' => $request->note,
                    'rejected_by'  => $this->karyawan,
                    'rejected_at'  => Carbon::now()->format('Y-m-d H:i:s'),
                ]);
                if ($data) {
                    return response()->json(['message' => 'Berhasil, Silahkan Cek di Analys!', 'success' => true, 'status' => 200]);
                } else {
                    return response()->json(['message' => 'Gagal']);
                }
            } else if ($request->type == 'subkontrak') {
                $data = SubKontrak::where('id', $request->id)->update([
                    'is_approve'   => 0,
                    'is_active'    => false,
                    'notes_reject' => $request->note,
                    'rejected_by'  => $this->karyawan,
                    'rejected_at'  => Carbon::now()->format('Y-m-d H:i:s'),
                ]);
                if ($data) {
                    return response()->json(['message' => 'Berhasil, Silahkan Cek di Analys!', 'success' => true, 'status' => 200]);
                } else {
                    return response()->json(['message' => 'Gagal']);
                }
            } else {
                return response()->json([
                    'message' => 'Data Tidak Ditemukan',
                ], 401);
            }
        } catch (\Exception $ex) {
            return response()->json(['message' => $ex->getMessage(), 'success' => false, 'status' => 400]);
        }
    }

    public function approveWSApi(Request $request)
    {
        $user = $request->attributes->get('user');
        $karyawan = ($user && isset($user->karyawan) && $user->karyawan)
            ? $user->karyawan->nama_lengkap
            : $request->header('token');

        if ($request->type == "emisi_cerobong_header") {
            $data = EmisiCerobongHeader::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();
            // dd($data);
            if ($data) {
                $cek       = EmisiCerobongHeader::where('id', $data->id)->first();
                $cek->lhps = 0;
                $cek->save();
                $has       = EmisiCerobongHeader::where('id', $request->id)->first();
                $has->lhps = 0;
                $has->save();
                return response()->json([
                    'message' => 'Data has ben Rejected',
                    'success' => true,
                    'status'  => 200,
                ], 201);
            } else {
                $dat       = EmisiCerobongHeader::where('id', $request->id)->first();
                $dat->lhps = 1;
                $dat->save();

                dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

                return response()->json([
                    'message' => 'Data has ben Approved',
                    'success' => true,
                    'status'  => 200,
                ], 200);
            }
        } else if ($request->type == "subkontrak") {
            $cek = Subkontrak::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();
            if ($cek) {
                $cek = Subkontrak::where([
                    'id' => $cek->id,
                ])->update([
                    'lhps'        => 0,
                    'is_reject'   => 1,
                    'rejected_at' => Carbon::now()->format('Y-m-d H:i:s'),
                    'rejected_by' => $this->karyawan,
                ]);
                $cek = Subkontrak::where([
                    'id' => $request->id,
                ])->update([
                    'lhps'        => 0,
                    'is_reject'   => 1,
                    'rejected_at' => Carbon::now()->format('Y-m-d H:i:s'),
                    'rejected_by' => $this->karyawan,
                ]);
                return response()->json([
                    'message' => 'Data has ben Rejected',
                    'success' => true,
                    'status'  => 200,
                ], 201);
            }
            $data = Subkontrak::where([
                'id' => $request->id,
            ])->update([
                'lhps' => 1,
            ]);


            if ($data) {
                dispatch(new ApproveWsParameterJob($request->all(), $karyawan));
                return response()->json([
                    'message' => 'Data has ben Approved',
                    'success' => true,
                    'status'  => 200,
                ], 200);
            }
        } else if ($request->type == "isokinetik_header") {
            $data = IsokinetikHeader::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();
            // dd($data);
            if ($data) {
                $cek       = IsokinetikHeader::where('id', $data->id)->first();
                $cek->lhps = 0;
                $cek->save();
                $has       = IsokinetikHeader::where('id', $request->id)->first();
                $has->lhps = 0;
                $has->save();
                return response()->json([
                    'message' => 'Data has ben Rejected',
                    'success' => true,
                    'status'  => 200,
                ], 201);
            } else {
                $dat       = IsokinetikHeader::where('id', $request->id)->first();
                $dat->lhps = 1;
                $dat->save();

                dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

                return response()->json([
                    'message' => 'Data has ben Approved',
                    'success' => true,
                    'status'  => 200,
                ], 200);
            }
        } else {
            return response()->json([
                'message' => 'Gagal Approve',
                'success' => false,
                'status'  => 401,
            ], 401);
        }
    }

    public function KalkulasiKoreksi(Request $request)
    {
        try {
            $id        = $request->id;
            $no_sampel = $request->no_sample;
            $parameter = $request->parameter;
            $faktor_koreksi = (float) $request->faktor_koreksi;
            $hasilujic      = $request->hasil_c;
            $satuan         = $request->satuan;
            $hasil = $this->hitungKoreksi($request, $id, $no_sampel, $faktor_koreksi, $parameter, $hasilujic, $satuan);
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
    private function hitungKoreksi($request, $id, $no_sampel, $faktor_koreksi, $parameter, $hasilujic, $satuan)
    {
        try {
            $hasil = 0;
            $hasil = $this->rumusEmisiC($request, $no_sampel, $faktor_koreksi, $parameter, $hasilujic, $satuan);
            return $hasil;
        } catch (\Exception $e) {
            dd($e);
            \Log::error('Error dalam hitungKoreksi: ' . $e->getMessage());
            throw $e;
        }
    }

    public function rumusEmisiC($request, $no_sampel, $faktor_koreksi, $parameter, $hasilujic, $satuan)
    {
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
            if (! is_nan($MDL)) {
                if (cekSpecialChar($value)) {
                    $hasil = $factor;
                    return $hasil;
                } else {
                    $hasil = ($MDL * ($factor / 100));
                    return number_format((float) $hasil, 4, '.', '');
                }
            }
            return '';
        }
        $hasil = ['hasilc' => ''];
        $cases = [
            'SO2',
            'NO2',
            'NOx',
            'NO',
            "C O",
        ];
        foreach ($cases as $case) {
            if ($case == $parameter) {
                $hasil['hasilc'] = (empty($hasilujic)) ? '-' : applyFormula($hasilujic, $faktor_koreksi, $parameter);
                break;
            }
        }
        return $hasil;
    }
    private function mapSatuanKeField($satuan)
    {
        $map = [
            "ug/nm3"   => "f_koreksi_c",
            "mg/nm3"   => "f_koreksi_c1",
            "ppm"      => "f_koreksi_c2",
            "ug/m3"    => "f_koreksi_c3",
            "mg/m3"    => "f_koreksi_c4",
            "%"        => "f_koreksi_c5",
            "°c"       => "f_koreksi_c6",
            "g/gmol"   => "f_koreksi_c7",
            "m3/s"     => "f_koreksi_c8",
            "m/s"      => "f_koreksi_c9",
            "kg/tahun" => "f_koreksi_c10",
        ];
        // Normalisasi satuan (lowercase, hilangkan spasi, ubah ³ jadi 3)
        $key = strtolower(str_replace(['³', ' '], ['3', ''], $satuan));
        return $map[$key] ?? null;
    }
    private function handleEmisic($request, $no_sampel, $faktor_koreksi, $parameter, $hasilujic, $satuan)
    {
        DB::beginTransaction();
        try {
            $targetField = $this->mapSatuanKeField($satuan);
            if (! $targetField) {
                return response()->json([
                    'message' => "Satuan tidak dikenali untuk koreksi: {$satuan}",
                    'success' => false,
                    'status'  => 400,
                ], 400);
            }
            // Ambil seluruh data dari model EmisiC
            $emisiC = EmisiCerobongHeader::where('no_sampel', $no_sampel)
                ->where('parameter', $parameter)
                ->where('is_active', 1)
                ->first();
            if ($emisiC != null) {
                $valuews = WsValueEmisiCerobong::where('no_sampel', $no_sampel)
                    ->where('id_emisi_cerobong_header', $emisiC->id)
                    ->where('is_active', 1)
                    ->first();
                if ($emisiC->tipe_koreksi == null) {
                    $nomor = 1;
                } else {
                    if ($emisiC->tipe_koreksi < 3) {
                        $nomor = $emisiC->tipe_koreksi + 1;
                    } else {
                        return response()->json(['message' => 'Koreksi tidak bisa dilakukan lagi.', 'success' => false, 'status' => 400], 400);
                    }
                }
                $emisiC->tipe_koreksi = $nomor;
                $emisiC->save();
                $raw = trim($hasilujic);
                if ($raw === '' || $raw === null) {
                    $nilai = null;
                } elseif (str_contains($raw, '<')) {
                    // MDL case, simpan apa adanya, bersih kan spasi
                    $nilai = str_replace(' ', '', $raw);
                } else {
                    $nilai = number_format((float) $raw, 4, '.', '');
                }
                if ($valuews) {
                    $valuews->input_koreksi = $faktor_koreksi;
                    $valuews->satuan        = $satuan;
                    $valuews->$targetField  = $nilai;
                    $valuews->save();
                } else {
                    return response()->json(['message' => 'Data Valuews tidak ditemukan.', 'success' => false, 'status' => 404], 404);
                }
                DB::commit(); // Commit transaksi jika semua berhasil
                return response()->json(['message' => 'Data berhasil diupdate.', 'vlue' => $valuews, 'success' => true, 'status' => 200], 200);
            }
        } catch (\Exception $e) {
            DB::rollback(); // Rollback transaksi jika ada kesalahan
            return response()->json(['message' => 'Terjadi kesalahan: ' . $e->getMessage() . $e->getLine()], 500);
        }
    }

    public function saveData(Request $request)
    {
        $type_koreksi = $request->type;
        $id        = $request->id;
        $no_sampel = $request->no_sampel;
        $parameter = $request->parameter;
        $satuan    = $request->satuan;
        $hasilujic = $request->hasil_c;
        if ($hasilujic == null || $hasilujic == '-') {
            return response()->json(['message' => 'Hasil Uji tidak boleh kosong atau - .'], 400);
        }
        $faktor_koreksi = (float) $request->faktor_koreksi;
        if ($type_koreksi) {
            switch ($type_koreksi) {
                case 'emisic':
                    // Proses untuk emisic
                    return $this->handleEmisic($request, $no_sampel, $faktor_koreksi, $parameter, $hasilujic, $satuan);
                default:
                    return response()->json(['message' => 'Type koreksi tidak valid.'], 400);
            }
        } else {
            return response()->json(['message' => 'Type koreksi harus diisi.'], 400);
        }
    }

    public function validasiApproveWSApi(Request $request)
    {
        $result = \App\Services\WsFinalApprovalService::validateAndApprove($request->all(), $this->karyawan);
        return response()->json([
            'message' => $result['message'],
            'status'  => $result['status'],
            'success' => $result['success'] ?? false,
        ], $result['status']);
    }

    public function addValue(Request $request)
    {
        DB::beginTransaction();
        try {
            $subKontrak = Subkontrak::create([
                'category_id'     => $request->category_id,
                'no_sampel'       => $request->no_sampel,
                'parameter'       => explode(",", $request->parameter)[1],
                'jenis_pengujian' => "sample",
                'lhps'            => 0,
                'is_approve'      => 1,
                'approved_by'     => $this->karyawan,
                'created_at'      => Carbon::now()->format('Y-m-d H:i:s'),
                'created_by'      => $this->karyawan,
            ]);
            $data                = new WsValueEmisiCerobong();
            $data->id_subkontrak = $subKontrak->id;
            $data->no_sampel     = $request->no_sampel;
            $data->id_parameter  = explode(",", $request->parameter)[0];
            $data->suhu          = $request->suhu;
            $data->Pa            = $request->Pa;
            $data->C             = $request->C;
            $data->C1            = $request->C1;
            $data->is_active     = true;
            $data->created_at    = Carbon::now()->format('Y-m-d H:i:s');
            $data->created_by    = $this->karyawan;
            $data->save();
            DB::commit();
            return response()->json([
                'message' => 'Data Berhasil Disimpan',
                'status'  => 200,
                'success' => true,
            ], 200);
        } catch (exception $e) {
            DB::rollback();
            return response()->json([
                'message' => $e->getMessage(),
                'status'  => 500,
                'line'    => $e->getLine(),
            ], 500);
        }
    }

    public function updateNilaiUji(Request $request)
    {
        return WsFinalEmisiUpdateNilaiUjiService::handle($request, $this->karyawan);
    }

    public function getRegulasi(Request $request)
    {
        $data = MasterRegulasi::where('id_kategori', $request->id_kategori)
            ->where('is_active', '1')->get();
        return response()->json([
            'data' => $data,
        ]);
    }

    public function ubahRegulasi(Request $request)
    {
        DB::beginTransaction();
        try {
            $regulasi       = MasterRegulasi::where('id', $request->regulasi)->first();
            $new_regulasi   = [$request->regulasi . '-' . $regulasi->peraturan];
            $data           = OrderDetail::where('id', $request->id)->first();
            $data->regulasi = $new_regulasi;
            $data->save();
            DB::commit();
            return response()->json([
                'success' => true,
                'message' => 'Regulasi berhasil diubah!',
            ], 200);
        } catch (\Throwable $th) {
            DB::rollback();
            throw $th;
        }
    }

    private function resolveNilaiTerkoreksiRaw(array $ws, HelperSatuan $getSatuan, ?string $satuan): ?string
    {
        if (isset($ws['nil_koreksi']) && $ws['nil_koreksi'] !== null && $ws['nil_koreksi'] !== '') {
            return (string) $ws['nil_koreksi'];
        }

        // $index = $satuan ? $getSatuan->emisi($satuan) : null;

        // if ($index === null) {
        //     for ($i = config('column_ws.ws_value_emisi.min'); $i <= config('column_ws.ws_value_emisi.max'); $i++) {
        //         $key = $i === 0 ? 'f_koreksi_c' : 'f_koreksi_c' . $i;
        //         if (! empty($ws[$key])) {
        //             return (string) $ws[$key];
        //         }
        //     }

        //     return null;
        // }

        // $fKoreksiKey = "f_koreksi_c$index";
        // if (isset($ws[$fKoreksiKey]) && $ws[$fKoreksiKey] !== null && $ws[$fKoreksiKey] !== '') {
        //     return (string) $ws[$fKoreksiKey];
        // }

        return null;
    }

    private function resolveHasilUjiKoreksiO2(
        WsValueEmisiCerobong $wsValue,
        ?string $satuan,
        ?int $parameterId = null
    ): ?string {
        $getSatuan = new HelperSatuan;
        $index     = $satuan ? $getSatuan->emisi($satuan) : null;
        $ws        = $wsValue->toArray();

        $withMdl = function ($nilai, $mdlIndex) use ($parameterId) {
            if ($nilai === null || $nilai === '') {
                return null;
            }

            return $this->applyMdlEmisiToHasilUji($mdlIndex, $parameterId, (string) $nilai);
        };

        if ($index === null) {
            for ($i = config('column_ws.ws_value_emisi.min'); $i <= config('column_ws.ws_value_emisi.max'); $i++) {
                $key = $i === 0 ? 'f_koreksi_c' : 'f_koreksi_c' . $i;
                if (! empty($ws[$key])) {
                    return $withMdl($ws[$key], '');
                }
            }
            for ($i = config('column_ws.ws_value_emisi.min'); $i <= config('column_ws.ws_value_emisi.max'); $i++) {
                $key = $i === 0 ? 'C' : 'C' . $i;
                if ($i === 3) {
                    $nilai = ! empty($ws[$key]) ? $ws[$key] : ($ws['C3_persen'] ?? null);
                    if (! empty($nilai)) {
                        return $withMdl($nilai, '');
                    }
                } elseif (! empty($ws[$key])) {
                    return $withMdl($ws[$key], '');
                }
            }

            return null;
        }

        $hasilKey    = "C$index";
        $fKoreksiKey = "f_koreksi_c$index";
        $nilai       = $ws[$fKoreksiKey] ?? $ws[$hasilKey] ?? null;
        if ($nilai !== null && $nilai !== '') {
            return $withMdl($nilai, $index);
        }

        $fallback = $ws['f_koreksi_c'] ?? $ws['C'] ?? null;

        return $fallback !== null && $fallback !== '' ? $withMdl($fallback, $index) : null;
    }

    /**
     * Samakan perilaku kolom nilai_uji: bila hasil di bawah MDL emisi, kembalikan format &lt;mdl.
     */
    private function applyMdlEmisiToHasilUji($index, ?int $parameterId, string $hasilUji): string
    {
        if ($hasilUji === '-' || str_contains($hasilUji, '<') || ! $parameterId) {
            return $hasilUji;
        }

        $colToSearch = 'C' . $index;
        if (! is_numeric($hasilUji)) {
            return $hasilUji;
        }

        $mdlEmisi = MdlEmisi::where('parameter_id', $parameterId)
            ->whereNotNull($colToSearch)
            ->first();

        if ($mdlEmisi && (float) $mdlEmisi->$colToSearch > (float) $hasilUji) {
            return '<' . $mdlEmisi->$colToSearch;
        }

        return $hasilUji;
    }

    private function parseNumericHasilUji(?string $raw): ?float
    {
        if ($raw === null || $raw === '' || $raw === '-') {
            return null;
        }
        $cleaned = str_replace(['<', ' '], '', $raw);
        if ($cleaned === '') {
            return null;
        }

        return is_numeric($cleaned) ? (float) $cleaned : null;
    }

    private function formatHasilKoreksiO2WithMdl(float $hasil, $index, ?int $parameterId): string
    {
        if ($parameterId) {
            $colToSearch = "C$index";
            $mdlEmisi    = MdlEmisi::where('parameter_id', $parameterId)
                ->whereNotNull($colToSearch)
                ->first();

            if ($mdlEmisi && $mdlEmisi->$colToSearch !== null && $mdlEmisi->$colToSearch !== '') {
                if ((float) $hasil < (float) $mdlEmisi->$colToSearch) {
                    return '<' . $mdlEmisi->$colToSearch;
                }
            }
        }

        return number_format($hasil, 4, '.', '');
    }
}
