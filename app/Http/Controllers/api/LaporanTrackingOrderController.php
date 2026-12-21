<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\LhpUdaraPsikologiHeader;
use App\Models\OrderDetail;
use App\Models\OrderHeader;
use App\Models\WsFinalApprovalDetail;
use App\Http\Controllers\external\LHPHandleController;
use Datatables;
use Exception;

class LaporanTrackingOrderController extends Controller
{
    public function indexOrder(Request $request)
    {
        try {
            $statusSelesai = $request->input('status_selesai', 0);
            if ($statusSelesai === 'selesai' || $statusSelesai === '1' || $statusSelesai === 1 || $statusSelesai === true) {
                $statusSelesai = 1;
            } else {
                $statusSelesai = 0;
            }

            $subOd = DB::table('order_detail')
                ->select(
                    'no_order',
                    DB::raw("MIN(COALESCE(NULLIF(periode, ''), tanggal_sampling)) as periode_detail")
                )
                ->where('is_active', true)
                ->groupBy('no_order');

            $query = DB::table("order_berjalan as ob") 
                ->leftJoinSub($subOd, 'od', 'od.no_order', '=', 'ob.no_order')
                ->leftJoin("order_header as oh", "oh.no_order", "=", "ob.no_order")
                ->leftJoin("master_karyawan as mk", "mk.id", "=", "ob.sales_id")
                ->select([
                    'ob.id',
                    'ob.no_order',
                    DB::raw("
                        CONCAT(
                            ROUND(
                                CAST(
                                    JSON_UNQUOTE(
                                        JSON_EXTRACT(ob.dataOrderDetail, '$[0].persentase_lhp_selesai')
                                    ) AS DECIMAL(10,6)
                                ),
                                2
                            ),
                            ' %'
                        ) as persentase
                    "),
                    DB::raw("
                        CASE 
                            WHEN JSON_EXTRACT(ob.dataOrderDetail, '$[0].jumlah_lhp') IS NOT NULL 
                            THEN CONCAT(                              
                                JSON_UNQUOTE(JSON_EXTRACT(ob.dataOrderDetail, '$[0].jumlah_lhp_selesai')),
                                '/',
                                JSON_UNQUOTE(JSON_EXTRACT(ob.dataOrderDetail, '$[0].jumlah_lhp'))                           
                            )
                            ELSE ''
                        END as progres
                    "),
                    'od.periode_detail as periode',
                    'ob.no_penawaran as no_quotation',
                    'ob.nama_perusahaan as nama_pelanggan',
                    'oh.konsultan as nama_konsultan',
                    'mk.nama_lengkap as sales_penanggung_jawab',
                ])
                ->where('ob.status_selesai', $statusSelesai)
                ->where(function ($q) {
                    $q->where('ob.jenis_order', 'NORMAL')
                      ->orWhereNull('ob.jenis_order');
                });

            if ($request->filled('periode')) {
                $periodeVal = $request->periode;
                $query->where('od.periode_detail', 'like', "{$periodeVal}%");
            }

            return Datatables::of($query)
                ->filterColumn('no_order', function ($query, $keyword) {
                    $query->where('ob.no_order', 'like', "%{$keyword}%");
                })
                ->filterColumn('persentase', function ($query, $keyword) {
                    $query->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(ob.dataOrderDetail, '$[0].persentase_lhp_selesai')) like ?", ["%{$keyword}%"]);
                })
                ->filterColumn('progres', function ($query, $keyword) {
                    $query->whereRaw("CONCAT(JSON_UNQUOTE(JSON_EXTRACT(ob.dataOrderDetail, '$[0].jumlah_lhp_selesai')), '/', JSON_UNQUOTE(JSON_EXTRACT(ob.dataOrderDetail, '$[0].jumlah_lhp'))) like ?", ["%{$keyword}%"]);
                })
                ->filterColumn('periode', function ($query, $keyword) {
                    $query->where('od.periode_detail', 'like', "%{$keyword}%");
                })
                ->filterColumn('no_quotation', function ($query, $keyword) {
                    $query->where('ob.no_penawaran', 'like', "%{$keyword}%");
                })
                ->filterColumn('nama_pelanggan', function ($query, $keyword) {
                    $query->where('ob.nama_perusahaan', 'like', "%{$keyword}%");
                })
                ->filterColumn('nama_konsultan', function ($query, $keyword) {
                    $query->where('oh.konsultan', 'like', "%{$keyword}%");
                })
                ->filterColumn('sales_penanggung_jawab', function ($query, $keyword) {
                    $query->where('mk.nama_lengkap', 'like', "%{$keyword}%");
                })
                ->make(true);
        } catch (Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function indexOrderKontrak(Request $request)
    {
        try {
            $statusSelesai = $request->input('status_selesai', 0);
            $targetSelesai = ($statusSelesai === 'selesai' || $statusSelesai === '1' || $statusSelesai === 1 || $statusSelesai === true);

            $query = DB::table("order_berjalan as ob") 
                ->leftJoin("order_header as oh", "oh.no_order", "=", "ob.no_order")
                ->leftJoin("master_karyawan as mk", "mk.id", "=", "ob.sales_id")
                ->select([
                    'ob.id',
                    'ob.no_order',
                    'ob.no_penawaran as no_quotation',
                    'ob.nama_perusahaan as nama_pelanggan',
                    'oh.konsultan as nama_konsultan',
                    'mk.nama_lengkap as sales_penanggung_jawab',
                    'ob.dataOrderDetail',
                    'ob.tgl_order',
                ])
                ->where('ob.jenis_order', 'KONTRAK');

            $periodFilter = $request->input('periode');
            if (!empty($periodFilter)) {
                if (strlen($periodFilter) === 7) {
                    $query->where('ob.dataOrderDetail', 'like', "%\"{$periodFilter}\"%");
                } else {
                    $query->where('ob.dataOrderDetail', 'like', "%\"{$periodFilter}-%");
                }
            }

            $orders = $query->get();
            $rows = collect();

            foreach ($orders as $ob) {
                $details = is_string($ob->dataOrderDetail) ? json_decode($ob->dataOrderDetail, true) : $ob->dataOrderDetail;
                if (is_array($details)) {
                    foreach ($details as $p) {
                        $isSelesai = !empty($p['status_selesai']);
                        if ($isSelesai === $targetSelesai) {
                            $periodeStr = $p['periode'] ?? '-';

                            if (!empty($periodFilter)) {
                                if (strlen($periodFilter) === 7) {
                                    if ($periodeStr !== $periodFilter) {
                                        continue;
                                    }
                                } else {
                                    $year = substr($periodeStr, 0, 4);
                                    if ($year != $periodFilter) {
                                        continue;
                                    }
                                }
                            }

                            $persentaseNum = isset($p['persentase_lhp_selesai']) ? round((float)$p['persentase_lhp_selesai'], 2) : 0;
                            $proses = isset($p['jumlah_lhp_selesai']) && isset($p['jumlah_lhp']) ? " {$p['jumlah_lhp_selesai']}/{$p['jumlah_lhp']}" : "";

                            $rows->push([
                                'id' => $ob->id,
                                'no_order' => $ob->no_order,
                                'persentase' => $persentaseNum . ' %',
                                'progres' => $proses,
                                'periode' => $periodeStr,
                                'no_quotation' => $ob->no_quotation,
                                'nama_pelanggan' => $ob->nama_pelanggan,
                                'nama_konsultan' => $ob->nama_konsultan,
                                'sales_penanggung_jawab' => $ob->sales_penanggung_jawab,
                            ]);
                        }
                    }
                }
            }

            return Datatables::of($rows)->make(true);
        } catch (Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 500);
        }
    }

      public function detailOrder(Request $request)
    {
        try {
            $noOrder = $request->no_order;

            if (!empty($noOrder)) {
                $order = DB::table('order_berjalan as ob')
                    ->leftJoin("order_header as oh", "oh.no_order", "=", "ob.no_order")
                    ->leftJoin("master_karyawan as mk", "mk.id", "=", "ob.sales_id")
                    ->select([
                        'ob.*',
                        'oh.konsultan as nama_konsultan',
                        'mk.nama_lengkap as sales_penanggung_jawab',
                    ])
                    ->where('ob.no_order', $noOrder)
                    ->first();

                if ($order) {
                    $periode = $request->periode;
                    if (strtoupper($order->jenis_order) === 'KONTRAK' && !empty($periode) && !empty($order->dataOrderDetail)) {
                        $details = is_string($order->dataOrderDetail) ? json_decode($order->dataOrderDetail, true) : $order->dataOrderDetail;
                        if (is_array($details)) {
                            $filtered = array_values(array_filter($details, function ($item) use ($periode) {
                                return isset($item['periode']) && $item['periode'] === $periode;
                            }));
                            $order->dataOrderDetail = json_encode($filtered);
                        }
                    }

                    $jadwalQuery = DB::table('jadwal')
                        ->where('no_quotation', $order->no_penawaran)
                        ->where('is_active', true);

                    if (strtoupper($order->jenis_order) === 'KONTRAK' && !empty($periode)) {
                        $jadwalQuery->where('periode', $periode);
                    }

                    $listJadwal = $jadwalQuery->get();

                    $linkLhpBase = DB::table('link_lhp')
                        ->where('no_order', $noOrder)
                        ->where(function ($q) {
                            $q->where('is_active', 1)->orWhereNull('is_active');
                        });

                    $linkLhp = null;
                    $isKontrak = strtoupper((string) ($order->jenis_order ?? '')) === 'KONTRAK';

                    // Kontrak: wajib match periode. Non-kontrak: coba periode dulu, fallback tanpa filter.
                    if (!empty($periode)) {
                        $linkLhp = (clone $linkLhpBase)
                            ->where('periode', $periode)
                            ->orderByDesc('id')
                            ->first([
                                'id',
                                'no_order',
                                'no_quotation',
                                'periode',
                                'jumlah_lhp',
                                'jumlah_lhp_rilis',
                                'list_lhp_rilis',
                                'is_completed',
                                'filename',
                            ]);
                    }

                    if (!$linkLhp && !$isKontrak) {
                        $linkLhp = (clone $linkLhpBase)
                            ->orderByDesc('id')
                            ->first([
                                'id',
                                'no_order',
                                'no_quotation',
                                'periode',
                                'jumlah_lhp',
                                'jumlah_lhp_rilis',
                                'list_lhp_rilis',
                                'is_completed',
                                'filename',
                            ]);
                    }

                    $lhpBundle = null;
                    if ($linkLhp && !empty($linkLhp->filename) && (int) $linkLhp->is_completed === 1) {
                        $lhpBundle = [
                            'available' => true,
                            'is_completed' => true,
                            'filename' => $linkLhp->filename,
                            'file_url' => 'laporan/hasil_pengujian/' . ltrim($linkLhp->filename, '/'),
                            'periode' => $linkLhp->periode,
                            'jumlah_lhp' => (int) $linkLhp->jumlah_lhp,
                            'jumlah_lhp_rilis' => (int) $linkLhp->jumlah_lhp_rilis,
                            'list_lhp_rilis' => json_decode($linkLhp->list_lhp_rilis ?: '[]', true),
                        ];
                    } else {
                        $lhpBundle = [
                            'available' => false,
                            'is_completed' => (bool) ($linkLhp->is_completed ?? false),
                            'filename' => $linkLhp->filename ?? null,
                            'file_url' => null,
                            'periode' => $linkLhp->periode ?? ($periode ?: null),
                            'jumlah_lhp' => (int) ($linkLhp->jumlah_lhp ?? 0),
                            'jumlah_lhp_rilis' => (int) ($linkLhp->jumlah_lhp_rilis ?? 0),
                            'list_lhp_rilis' => json_decode($linkLhp->list_lhp_rilis ?? '[]', true),
                        ];
                    }

                    return response()->json([
                        'status' => 'success',
                        'message' => 'Detail Order Berhasil Ditemukan',
                        'data' => [
                            'order' => $order,
                            'jadwal' => $listJadwal,
                            'lhp_bundle' => $lhpBundle,
                        ]
                    ], 200);
                }
            }

            return response()->json([
                'status' => 'error',
                'message' => 'No Order Tidak Ditemukan'
            ], 404);
            
        } catch (Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 500);
        }
    }

      public function detailStep(Request $request)
    {
        try {
            $type = $request->type; // 'sampling', 'analisa', 'drafting', 'lhp_release'
            $noSampel = $request->no_sampel;
            $noLhp = $request->no_lhp;
            if (empty($noSampel) && empty($noLhp)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Parameter no_sampel atau no_lhp wajib diisi'
                ], 400);
            }

            if ($type === 'order'){
                $no_order = explode('/', $request->no_lhp)[0];
                $orderHeader = OrderHeader::where('no_order', $no_order)->first();

                return response()->json([
                        'status' => 'success',
                        'message' => 'Data order berhasil ditemukan',
                        'data' => [
                            'no_order' => $orderHeader->no_order,
                            'no_quotation' => $orderHeader->no_quotation,
                            'no_document' => $orderHeader->no_document,
                            'nama_perusahaan' => $orderHeader->nama_perusahaan,
                            'created_by' => $orderHeader->created_by,
                            'created_at' => $orderHeader->created_at,
                        ]
                    ], 200);
            }
     
            if ($type === 'sampling') {
                $orderDetail = OrderDetail::withAnyDataLapangan()
                    ->where('is_active', true)
                    ->where(function ($q) use ($noSampel, $noLhp) {
                        if ($noSampel) {
                            $q->where('no_sampel', $noSampel);
                        } else if ($noLhp) {
                            $q->where('cfr', $noLhp);
                        }
                    })
                    ->first();

                if (!$orderDetail) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Data sampel tidak ditemukan'
                    ], 404);
                }

                if ($orderDetail->kategori_1 === 'SD') {
                    return response()->json([
                    'status' => 'success',
                    'message' => 'Detail step sampling berhasil ditemukan',
                    'type' => 'sampling',
                    'data' => [
                        'no_sampel' => $orderDetail->no_sampel,
                        'no_lhp' => $orderDetail->cfr,
                        'kategori' => $orderDetail->kategori_3,
                        'titik_lokasi' => $orderDetail->keterangan_1,
                        'info' => 'Sampel diantar'
                    ]
                ], 200);
                } else if ($orderDetail->kategori_1 === 'SP') {
                    return response()->json([
                    'status' => 'success',
                    'message' => 'Detail step sampling berhasil ditemukan',
                    'type' => 'sampling',
                    'data' => [
                        'no_sampel' => $orderDetail->no_sampel,
                        'no_lhp' => $orderDetail->cfr,
                        'kategori' => $orderDetail->kategori_3,
                        'titik_lokasi' => $orderDetail->keterangan_1,
                        'info' => 'Sampel di-Pick Up'
                    ]
                ], 200);
                }
                

                $dataLapangan = $orderDetail->any_data_lapangan;
                
                $dataLapanganDlh = $dataLapangan ? $dataLapangan->filter(function ($item) {
                    return $item instanceof \App\Models\DetailLingkunganHidup;
                })->values() : collect();

                if (count($dataLapanganDlh) > 0) {
                     return response()->json([
                    'status' => 'success',
                    'message' => 'Detail step sampling berhasil ditemukan',
                    'type' => 'sampling',
                    'data' => [
                        'no_sampel' => $orderDetail->no_sampel,
                        'no_lhp' => $orderDetail->cfr,
                        'kategori' => $orderDetail->kategori_3,
                        'titik_lokasi' => $orderDetail->keterangan_1,
                        'tanggal_sampling' => null,
                        'data_lapangan' => $dataLapanganDlh,
                    ]
                ], 200);
                }

                $firstLap = $dataLapangan->first();

                $dataLapanganFiltered = [];
                if ($firstLap) {
                    $itemLap = [
                        'created_at' => $firstLap->created_at ? (string) $firstLap->created_at : null,
                        'created_by' => $firstLap->created_by ?? null,
                    ];

                    $dataLapanganFiltered[] = $itemLap;
                }
                
                $tanggalSampling = ($firstLap && $firstLap->created_at) ? (string) $firstLap->created_at : ($orderDetail->tanggal_sampling ?? $orderDetail->tanggal_terima);

                return response()->json([
                    'status' => 'success',
                    'message' => 'Detail step sampling berhasil ditemukan',
                    'type' => 'sampling',
                    'data' => [
                        'no_sampel' => $orderDetail->no_sampel,
                        'no_lhp' => $orderDetail->cfr,
                        'kategori' => $orderDetail->kategori_3,
                        'titik_lokasi' => $orderDetail->keterangan_1,
                        'tanggal_sampling' => $tanggalSampling,
                        'data_lapangan' => $dataLapanganFiltered,
                    ]
                ], 200);
            }

            if ($type === 'analisa') {
                // panggil OrderDetail untuk cari no_order dan daftar sampel yang dicakup
                $targetSampleKey = $noSampel ?? $noLhp;

                $sampelsQuery = OrderDetail::where('is_active', true);
                if ($noSampel) {
                    $sampelsQuery->where('no_sampel', $noSampel);
                } elseif ($noLhp) {
                    $sampelsQuery->where(function ($q) use ($noLhp) {
                        $q->where('cfr', $noLhp)->orWhere('no_order', $noLhp);
                    });
                }
                $orderDetails = $sampelsQuery->get();

                if ($orderDetails->isEmpty() && $targetSampleKey) {
                    $firstOd = OrderDetail::where('is_active', true)
                        ->where('no_sampel', $targetSampleKey)
                        ->first();
                    if ($firstOd) {
                        $orderDetails = OrderDetail::where('is_active', true)
                            ->where('no_order', $firstOd->no_order)
                            ->get();
                    }
                }

                $orderDetail = $orderDetails->first();
                $noOrder = $orderDetail->no_order ?? null;
                $noSampels = $orderDetails->pluck('no_sampel')->filter()->unique()->values()->toArray();

                // fallback kalau ga ketemu no_order nya di OrderDetail (cari di ws_final_approval_header)
                if (!$noOrder && $noSampel) {
                    $header = DB::table('ws_final_approval_header')
                        ->where('no_sampel', $noSampel)
                        ->first();
                    $noOrder = $header ? $header->no_order : null;
                }

                if (!$noOrder) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'No. Order tidak ditemukan untuk sampel ini'
                    ], 404);
                }

                // cari ws_final_approval_detail nya (dukung multi sampel untuk satu LHP/Order)
                $analisaQuery = WsFinalApprovalDetail::from('ws_final_approval_detail as d')
                    ->join('ws_final_approval_header as h', 'h.id', '=', 'd.ws_final_approval_header_id')
                    ->where('h.no_order', $noOrder);

                if ($noSampel) {
                    $analisaQuery->where('d.no_sampel', $noSampel);
                } elseif (!empty($noSampels)) {
                    $analisaQuery->whereIn('d.no_sampel', $noSampels);
                }

                $analisaDetails = $analisaQuery->withDataAnalisa($orderDetail)
                    ->select([
                        'd.id',
                        'd.no_sampel',
                        'd.parameter_regulasi',
                        'd.parameter_lab',
                        'd.hasil',
                        'h.no_order',
                        'h.kategori',
                        'h.nama_titik',
                        'h.is_approved',
                        'h.approved_by',
                        'h.approved_at',
                    ])
                    ->orderBy('d.no_sampel', 'asc')
                    ->get();

                $dataLap = ($orderDetail && $orderDetail->any_data_lapangan) ? $orderDetail->any_data_lapangan->first() : null;

                $findTargetWs = function ($collection, $paramLab) {
                    if (!$collection || $collection->isEmpty()) return null;

                    // 1. Match langsung berdasar string parameter
                    $exact = $collection->firstWhere('hasil_parameter', $paramLab);
                    if ($exact) return $exact;

                    // 2. Pencocokan dinamis berbasis Tabel Master Parameter DB (id_parameter & nama_lab)
                    $masterParam = DB::table('parameter')
                        ->where('nama_lhp', $paramLab)
                        ->orWhere('nama_regulasi', $paramLab)
                        ->first();

                    if ($masterParam) {
                        $paramId = $masterParam->id;
                        $namaLab = $masterParam->nama_lab;

                        foreach ($collection as $ws) {
                            // cocokin dari ID Parameter pada relasi analyst header
                            $child = $ws->getHasilAnalyst();
                            if ($child && isset($child->id_parameter) && (int)$child->id_parameter === (int)$paramId) {
                                return $ws;
                            }

                            // cocokkan via nama_lab pada Master Parameter (misal: "Hidrokarbon Non Metana (NMHC)" -> nama_lab: "HCNM (3 Jam)")
                            if ($namaLab && $ws->hasil_parameter) {
                                $cleanWs = preg_replace('/[^a-zA-Z0-9]/', '', strtolower((string) $ws->hasil_parameter));
                                $cleanNamaLab = preg_replace('/[^a-zA-Z0-9]/', '', strtolower((string) $namaLab));
                                if ($cleanWs === $cleanNamaLab || strpos($cleanWs, $cleanNamaLab) === 0 || strpos($cleanNamaLab, $cleanWs) === 0) {
                                    return $ws;
                                }
                            }
                        }
                    }

                    // Fallback pencocokan string bersih (normalized)
                    $cleanLab = preg_replace('/[^a-zA-Z0-9]/', '', strtolower((string) $paramLab));
                    preg_match('/\(([^)]+)\)/u', (string) $paramLab, $matches);
                    $codeInParen = $matches[1] ?? null;

                    foreach ($collection as $ws) {
                        $wsParam = $ws->hasil_parameter;
                        if (!$wsParam) continue;

                        $cleanWs = preg_replace('/[^a-zA-Z0-9]/', '', strtolower((string) $wsParam));
                        if ($cleanWs === $cleanLab || strpos($cleanWs, $cleanLab) !== false || strpos($cleanLab, $cleanWs) !== false) {
                            return $ws;
                        }

                        if ($codeInParen) {
                            $cleanCode = preg_replace('/[^a-zA-Z0-9]/', '', strtolower((string) $codeInParen));
                            if ($cleanWs === $cleanCode || strpos($cleanWs, $cleanCode) === 0 || strpos($cleanCode, $cleanWs) === 0) {
                                return $ws;
                            }
                        }
                    }

                    return null;
                };

                // cari data Ws Value dari setiap Ws Detail
                $analisaDetailsFormatted = $analisaDetails->map(function ($item) use ($dataLap, $findTargetWs) {
                    $itemArray = $item->toArray();

                    $wsCollection = null;
                    if ($item->relationLoaded('wsValueAir') && $item->wsValueAir) {
                        $wsCollection = $item->wsValueAir;
                    } elseif ($item->relationLoaded('wsValueUdara') && $item->wsValueUdara) {
                        $wsCollection = $item->wsValueUdara;
                    } elseif ($item->relationLoaded('wsValueEmisiCerobong') && $item->wsValueEmisiCerobong) {
                        $wsCollection = $item->wsValueEmisiCerobong;
                    } elseif ($item->relationLoaded('wsValueSwab') && $item->wsValueSwab) {
                        $wsCollection = $item->wsValueSwab;
                    }

                    $targetWs = $findTargetWs($wsCollection, $item->parameter_lab);
                    $child = $targetWs ? $targetWs->getHasilAnalyst() : null;

                    // ambil created_at dan created_by dari data analisa
                    if ($child) {
                        $itemArray['ws_created_at'] = $child->created_at ?? null;
                        $itemArray['ws_created_by'] = $child->created_by ?? null;
                    } elseif ($dataLap) {
                        // kalau gaada data analisa, ambil dari data lapangan
                        $itemArray['ws_created_at'] = $dataLap->created_at ? (string) $dataLap->created_at : null;
                        $itemArray['ws_created_by'] = $dataLap->created_by ?? null;
                    } else {
                        $itemArray['ws_created_at'] = null;
                        $itemArray['ws_created_by'] = null;
                    }

                    return $itemArray;
                });

                $rekapPengujian = [];
                $cfr = $orderDetail->cfr ?? $noLhp;
                if ($cfr && $noOrder) {
                    $orderBerjalan = DB::table('order_berjalan')
                        ->where('no_order', $noOrder)
                        ->first(['dataOrderDetail']);

                    if ($orderBerjalan && !empty($orderBerjalan->dataOrderDetail)) {
                        $dataOrder = json_decode($orderBerjalan->dataOrderDetail, true);
                        $detailList = is_array($dataOrder) ? ($dataOrder[0]['detail'] ?? []) : [];

                        foreach ($detailList as $rawDetail) {
                            if (!is_array($rawDetail)) {
                                continue;
                            }
                            if (($rawDetail['cfr'] ?? null) !== $cfr) {
                                continue;
                            }

                            /** @var LHPHandleController $rekapBuilder */
                            $rekapBuilder = app(LHPHandleController::class);
                            $rekapPengujian = $rekapBuilder->getRekapPengujianFromOrderBerjalan($rawDetail);
                            break;
                        }
                    }
                }

                return response()->json([
                    'status' => 'success',
                    'message' => 'Detail step analisa berhasil ditemukan',
                    'type' => 'analisa',
                    'data' => [
                        'no_order' => $noOrder,
                        'no_sampel' => $noSampel ? $noSampel : (count($noSampels) === 1 ? $noSampels[0] : implode(', ', $noSampels)),
                        'no_lhp' => $orderDetail->cfr ?? $noLhp,
                        'kategori' => $orderDetail->kategori_3 ?? null,
                        'titik_lokasi' => $orderDetail->keterangan_1 ?? null,
                        'analisa_detail' => $analisaDetailsFormatted,
                        'rekap_pengujian' => $rekapPengujian,
                    ]
                ], 200);
            }

            if ($type === 'drafting') {
                $orderDetail = OrderDetail::withAnyLhps()
                    ->withAnyDataLapangan()
                    ->where('is_active', true)
                    ->where(function ($q) use ($noSampel, $noLhp) {
                        if ($noSampel) {
                            $q->where('no_sampel', $noSampel);
                        } else if ($noLhp) {
                            $q->where('cfr', $noLhp);
                        }
                    })
                    ->first();

                if (!$orderDetail) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Data sampel tidak ditemukan'
                    ], 404);
                }

                $anyLhps = $orderDetail->any_lhps;
                $firstLhp = $anyLhps ? $anyLhps->first() : null;

                $dataLapangan = $orderDetail->any_data_lapangan;
                $firstLap = $dataLapangan ? $dataLapangan->first() : null;
                $tanggalSampling = ($firstLap && $firstLap->created_at) ? (string) $firstLap->created_at : ($orderDetail->tanggal_sampling ?? null);

                $details = [];

                if ($firstLhp) {
                    $relations = method_exists($firstLhp, 'getRelations') ? $firstLhp->getRelations() : [];
                    $rawItems = [];

                    foreach ($relations as $relName => $relationData) {
                        if (empty($relationData) || $relName === 'link') continue;

                        if (is_iterable($relationData)) {
                            foreach ($relationData as $item) {
                                if (!is_object($item)) continue;

                                $itemNoSampel = $item->no_sampel ?? $item->no_sample ?? null;
                                if ($noSampel && $itemNoSampel && $itemNoSampel != $noSampel) {
                                    continue;
                                }

                                $rawItems[] = $item;
                            }
                        } elseif (is_object($relationData)) {
                            $itemNoSampel = $relationData->no_sampel ?? $relationData->no_sample ?? null;
                            if (!$noSampel || !$itemNoSampel || $itemNoSampel == $noSampel) {
                                $rawItems[] = $relationData;
                            }
                        }
                    }

                    if (empty($rawItems)) {
                        $rawItems[] = $firstLhp;
                    }

                    foreach ($rawItems as $item) {
                        $namaParam = $item->nama_parameter ?? $item->parameter ?? $item->parameter_lab ?? $item->parameter_regulasi ?? $item->param ?? null;
                        $hasilUji = $item->hasil_uji ?? $item->hasil ?? null;

                        if ($namaParam !== null || $hasilUji !== null) {
                            $details[] = [
                                'nama_parameter' => $namaParam,
                                'hasil_uji' => $hasilUji,
                                'tanggal_sampling' => $tanggalSampling,
                            ];
                        }
                    }
                }

                return response()->json([
                    'status' => 'success',
                    'message' => 'Detail step drafting berhasil ditemukan',
                    'type' => 'drafting',
                    'data' => [
                        'no_sampel' => $orderDetail->no_sampel,
                        'no_lhp' => $orderDetail->cfr,
                        'kategori' => $orderDetail->kategori_3,
                        'titik_lokasi' => $orderDetail->keterangan_1,
                        'tanggal_sampling' => $tanggalSampling,
                        'created_by' => $firstLhp->created_by ?? null,
                        'created_at' => $firstLhp->created_at ? (string) $firstLhp->created_at : null,
                        'detail' => $details,
                    ]
                ], 200);
            }

            if ($type === 'lhp_release') {
                $orderDetail = OrderDetail::withAnyLhps()
                    ->where('is_active', true)
                    ->where(function ($q) use ($noSampel, $noLhp) {
                        if ($noSampel) {
                            $q->where('no_sampel', $noSampel);
                        } else if ($noLhp) {
                            $q->where('cfr', $noLhp);
                        }
                    })
                    ->first();

                if (!$orderDetail) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Data sampel tidak ditemukan'
                    ], 404);
                }

                $anyLhps = $orderDetail->any_lhps;
                $firstLhp = $anyLhps ? $anyLhps->first() : null;

                $releaseInfo = null;
                if ($firstLhp) {
                    $releaseInfo = [
                        'file_lhp' => $firstLhp->file_lhp
                            ?? ($firstLhp instanceof LhpUdaraPsikologiHeader ? $firstLhp->no_dokumen : null),
                        'approved_by' => $firstLhp->approved_by ?? null,
                        'approved_at' => $firstLhp->approved_at ? (string) $firstLhp->approved_at : null,
                    ];
                }

                return response()->json([
                    'status' => 'success',
                    'message' => 'Detail step LHP release berhasil ditemukan',
                    'type' => 'lhp_release',
                    'data' => [
                        'no_sampel' => $orderDetail->no_sampel,
                        'no_lhp' => $orderDetail->cfr,
                        'kategori' => $orderDetail->kategori_3,
                        'titik_lokasi' => $orderDetail->keterangan_1,
                        'release' => $releaseInfo,
                    ]
                ], 200);
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Detail tidak tersedia.'
            ], 400);
        } catch (Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 500);
        }
    }
}
