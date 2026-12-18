<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\{
    QuotationKontrakH,QuotationKontrakD,SamplingPlan,QuotationNonKontrak,Jadwal,AnalystFormula,Colorimetri,OrderHeader,OrderDetail,Invoice,PersiapanSampelHeader,PersiapanSampelDetail,LhpsAirDetail,LhpsAirCustom,MasterBakumutu,HargaParameter,KelengkapanKonfirmasiQs,Parameter,DataLapanganAir,LhpUdaraPsikologiHeader,SampelTidakSelesai,MasterKaryawan,QrDocument,DataLapanganPartikulatMeter,DetailSenyawaVolatile,DetailLingkunganHidup,DataLapanganDirectLain,DetailLingkunganKerja,DetailMicrobiologi,DataLapanganKebisinganPersonal,DataLapanganKebisingan,DataLapanganCahaya,DataLapanganGetaran,DataLapanganGetaranPersonal,DataLapanganIklimPanas,DataLapanganIklimDingin,DataLapanganSwab,DataLapanganErgonomi,DataLapanganDebuPersonal,DataLapanganMedanLM,DataLapanganSinarUV,DataLapanganPsikologi,DataLapanganEmisiKendaraan,DataLapanganEmisiCerobong,DataLapanganIsokinetikHasil,Gravimetri,MasterPelanggan,Titrimetri,WsValueAir, DataLapanganIsokinetikBeratMolekul,DataLapanganIsokinetikKadarAir,DataLapanganIsokinetikPenentuanKecepatanLinier,DataLapanganIsokinetikSurveiLapangan,DataLapanganKebisinganBySoundMeter,DataLapanganKecerahan,DataLapanganLapisanMinyak,DataLapanganMicrobiologi,DataLapanganSampah,DataLapanganSenyawaVolatile,DataLapanganUnion,DataLimbah,DataPsikologi,DetailFlowMeter,DetailSoundMeter,DailyQsd,SertifikatWebinarHeader,SertifikatWebinarDetail,LayoutCertificate,JenisFont,TemplateBackground,MasterTargetSales,SarHeader,TemplatePaketAnalisa,DataLapanganEmisiOrder,LhpsAdverseOdorHeader,LhpsAirHeader,LhpsEmisiCHeader,LhpsEmisiHeader,LhpsEmisiIsokinetikHeader,LhpsErgonomiHeader,LhpsGetaranHeader,LhpsHygieneSanitasiHeader,LhpsIklimHeader,LhpsKebisinganHeader,LhpsKebisinganPersonalHeader,LhpsLingHeader,LhpsMedanLMHeader,LhpsMicrobiologiHeader,LhpsPadatanHeader,LhpsPencahayaanHeader,LhpsSinarUVHeader,LhpsSwabTesHeader,RekapLiburKalender,LinkLhp
};
use App\Jobs\CombineLHPJob;
use App\Services\{
    CombineLHPService,GetAtasan,SamplingPlanServices,RenderSamplingPlan,JadwalServices,RenderInvoice,RenderInvoiceTitik,GeneratePraSampling,GenerateQrDocumentLhp,GenerateWebinarSertificate,LhpTemplate,RandomSalesAssign,SendEmail,GetBawahan,SnapshotPersiapanService,GenerateToken,GenerateDokumenCocService,GenerateStrukSarService,PortalNotificationService,AppsBasService
};
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log as FacadesLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Log;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Throwable;
use Yajra\DataTables\Facades\DataTables;
use App\Services\SalesDailyQSD;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use Mpdf;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Illuminate\Support\Facades\Schema;

Carbon::setLocale('id');



class TestingController extends Controller
{
    private function buildStrukturSales(array $data)
    {
        // mapping by id biar cepat
        $byId = [];
        foreach ($data as $row) {
            $row['atasan_langsung'] = json_decode($row['atasan_langsung'], true) ?? [];
            $byId[$row['id']] = $row;
        }

        // cari ROOT (manager / spv yg tidak punya manager di data)
        $roots = [];
        foreach ($byId as $row) {
            if (!in_array($row['grade'], ['MANAGER', 'SUPERVISOR'])) {
                continue;
            }

            $punyaAtasanDiData = false;
            foreach ($row['atasan_langsung'] as $atasanId) {
                if (isset($byId[$atasanId]) && $byId[$atasanId]['grade'] === 'MANAGER') {
                    $punyaAtasanDiData = true;
                    break;
                }
            }

            if (!$punyaAtasanDiData) {
                $roots[$row['id']] = [
                    'id'   => $row['id'],
                    'nama' => $row['nama_lengkap'],
                    'grade' => $row['grade'],
                    'child' => []
                ];
            }
        }

        // helper cari bawahan langsung
        $getBawahan = function ($atasanId) use ($byId) {
            $out = [];
            foreach ($byId as $row) {
                if (in_array($atasanId, $row['atasan_langsung'])) {
                    $out[] = $row;
                }
            }
            return $out;
        };

        // bangun struktur
        foreach ($roots as $rootId => &$root) {

            // ROOT MANAGER → MANAGER > SUPERVISOR > STAFF
            if ($root['grade'] === 'MANAGER') {

                $supervisors = $getBawahan($rootId);
                foreach ($supervisors as $spv) {
                    if ($spv['grade'] !== 'SUPERVISOR') continue;

                    $spvNode = [
                        'id'   => $spv['id'],
                        'nama' => $spv['nama_lengkap'],
                        'grade' => 'SUPERVISOR',
                        'child' => []
                    ];

                    $staffs = $getBawahan($spv['id']);
                    foreach ($staffs as $staff) {
                        if (
                            $staff['grade'] === 'STAFF' &&
                            in_array($staff['id_jabatan'], [24, 148])
                        ) {
                            $spvNode['child'][] = [
                                'id'   => $staff['id'],
                                'nama' => $staff['nama_lengkap'],
                                'grade' => 'STAFF',
                                'id_jabatan' => $staff['id_jabatan']
                            ];
                        }
                    }

                    if (!empty($spvNode['child'])) {
                        $root['child'][] = $spvNode;
                    }
                }

                // ROOT SUPERVISOR → SUPERVISOR > STAFF
            } else {

                $staffs = $getBawahan($rootId);
                foreach ($staffs as $staff) {
                    if (
                        $staff['grade'] === 'STAFF' &&
                        in_array($staff['id_jabatan'], [24, 148])
                    ) {
                        $root['child'][] = [
                            'id'   => $staff['id'],
                            'nama' => $staff['nama_lengkap'],
                            'grade' => 'STAFF',
                            'id_jabatan' => $staff['id_jabatan']
                        ];
                    }
                }
            }
        }

        return array_values($roots);
    }

    public function show(Request $request)
    {
        // Tambahkan ini di baris paling atas fungsi dekripsi kamu
        
        try {
            switch ($request->menu) {
                case 'dahboar-lhp':
                    //step 1 ambil data kalender perusahaan
                    $dbKalenderPerusahaan = RekapLiburKalender::where('tahun', date('Y'))
                        ->where('is_active', 1)
                        ->first();

                    if ($dbKalenderPerusahaan == null) {
                        return response()->json(['message' => 'kalender kerja belum di setting'], 401);
                    }

                    $kalenderPerusahaan = json_decode($dbKalenderPerusahaan->tanggal, true);

                    $hariIni = date('Y-m-d'); 
                    $bulanIni = date('Y-m');  

                    if (!isset($kalenderPerusahaan[$bulanIni])) {
                        return response()->json(['message' => 'Jadwal kalender untuk bulan ini belum tersedia'], 404);
                    }

                    $hariKerjaBulanIni = $kalenderPerusahaan[$bulanIni];
                    $indexHariKerja = array_search($hariIni, $hariKerjaBulanIni);

                    if ($indexHariKerja !== false) {
                        $hariKerjaKe = $indexHariKerja + 1; 

                        $tanggalHariKerjaLalu = array_slice($hariKerjaBulanIni, 0, $hariKerjaKe);
                        $tanggalAwal = $hariKerjaBulanIni[0];

                        // =========================================================
                        // PERBAIKAN 1: Query Database Aman dari Jam/Waktu
                        // =========================================================
                        // Kita ganti whereIn menjadi orWhereDate agar Laravel otomatis memotong 
                        // bagian jam di database dan hanya mencocokkan tanggalnya saja.
                        $listOrder = OrderDetail::where(function ($query) use ($tanggalHariKerjaLalu) {
                            foreach ($tanggalHariKerjaLalu as $tgl) {
                                $query->orWhereDate('tanggal_terima', $tgl);
                            }
                        })
                        ->where('is_active', true) 
                        ->get(['no_sampel', 'status', 'tanggal_terima']); 

                        // =========================================================
                        // PERBAIKAN 2: Filter Status "Belum Selesai" Lebih Longgar
                        // =========================================================
                        // 1. KLASIFIKASI KUMULATIF 
                        $selesaiDraft_All = $listOrder->where('status', 2)->pluck('no_sampel')->values();
                        $siapRilis_All = $listOrder->where('status', 3)->pluck('no_sampel')->values();
                        
                        $prosesAnalis_All = $listOrder->filter(function($item) { return $item->status == 0; })->pluck('no_sampel')->values();
                        $menungguTqc_All = $listOrder->filter(function($item) { return $item->status == 1; })->pluck('no_sampel')->values();

                        // =========================================================
                        // PERBAIKAN 3: Filter Current Day Aman dari Objek Carbon
                        // =========================================================
                        $listOrderHariIni = $listOrder->filter(function ($order) use ($hariIni) {
                            if (empty($order->tanggal_terima)) return false;
                            try {
                                $tanggalStr = is_object($order->tanggal_terima) 
                                    ? $order->tanggal_terima->format('Y-m-d') 
                                    : \Carbon\Carbon::parse($order->tanggal_terima)->format('Y-m-d');
                                return $tanggalStr === $hariIni;
                            } catch (\Exception $e) {
                                return false;
                            }
                        });

                        // 2. KLASIFIKASI CURRENT DAY
                        $selesaiDraft_Today = $listOrderHariIni->where('status', 2)->pluck('no_sampel')->values();
                        $siapRilis_Today = $listOrderHariIni->where('status', 3)->pluck('no_sampel')->values();
                        
                        $prosesAnalis_Today = $listOrderHariIni->filter(function($item) { return $item->status == 0; })->pluck('no_sampel')->values();
                        $menungguTqc_Today = $listOrderHariIni->filter(function($item) { return $item->status == 1; })->pluck('no_sampel')->values();

                        // =========================================================
                        // 4. RANGKAI RESPONSE JSON
                        // =========================================================
                        return response()->json([
                            'status_hari' => 'Hari Kerja',
                            'hari_kerja_ke' => $hariKerjaKe,
                            'rentang_waktu' => [
                                'tanggal_awal' => $tanggalAwal,
                                'tanggal_sekarang' => $hariIni
                            ],
                            'total_sampel_keseluruhan' => $listOrder->count(),
                            
                            'rekap_kumulatif_awal_bulan' => [
                                'sudah_selesai_draft' => [
                                    'jumlah' => $selesaiDraft_All->count(),
                                    'daftar_no_sampel' => $selesaiDraft_All
                                ],
                                'siap_rilis_10_hari' => [
                                    'jumlah' => $siapRilis_All->count(),
                                    'daftar_no_sampel' => $siapRilis_All
                                ],
                                'proses_analis' => [
                                    'jumlah' => $prosesAnalis_All->count(),
                                    'daftar_no_sampel' => $prosesAnalis_All
                                ],
                                'menunggu_tqc' => [
                                    'jumlah' => $menungguTqc_All->count(),
                                    'daftar_no_sampel' => $menungguTqc_All
                                ]
                            ],

                            'rekap_khusus_hari_ini' => [
                                'total_sampel_hari_ini' => $listOrderHariIni->count(),
                                'sudah_selesai_draft' => [
                                    'jumlah' => $selesaiDraft_Today->count(),
                                    'daftar_no_sampel' => $selesaiDraft_Today
                                ],
                                'siap_rilis' => [
                                    'jumlah' => $siapRilis_Today->count(),
                                    'daftar_no_sampel' => $siapRilis_Today
                                ],
                                'proses_analis' => [
                                    'jumlah' => $prosesAnalis_Today->count(),
                                    'daftar_no_sampel' => $prosesAnalis_Today
                                ],
                                'menunggu_tqc' => [
                                    'jumlah' => $menungguTqc_Today->count(),
                                    'daftar_no_sampel' => $menungguTqc_Today
                                ]
                            ],
                            'debug_tanggal_fetched' => $listOrder->pluck('tanggal_terima')->map(function($d) {
                                return is_object($d) ? $d->format('Y-m-d H:i:s') : (string)$d;
                            })->unique()->values()
                        ]);

                    } else {
                        // ... handling libur (sama seperti sebelumnya) ...
                        return response()->json([
                            'tanggal_sekarang' => $hariIni,
                            'status' => 'Libur',
                            'message' => 'Hari ini bukan hari kerja (Sabtu/Minggu/Libur Nasional)'
                        ], 400);
                    }
                    
                    break;
                case 'contract-order':
                    // 1. Ambil data Order per Perusahaan
                    $subTahun = substr($request->year, -2);
                    $orders = OrderHeader::select(
                        'nama_perusahaan',
                        DB::raw('MAX(wilayah) as wilayah'),
                        // Menggabungkan no_document menjadi string untuk referensi jika perlu
                        DB::raw('GROUP_CONCAT(DISTINCT no_document SEPARATOR ", ") as daftar_no_doc'),
                        DB::raw('SUM(total_dpp) as summary')
                    )
                        ->where('is_active', 1)
                        ->where('nama_perusahaan', $request->nama_perusahaan)
                        ->where('no_document', "LIKE", "%QTC/$subTahun%")
                        ->groupBy('nama_perusahaan')
                        ->get();

                    dd($orders);

                    // 2. Ambil semua no_document unik dari perusahaan tersebut untuk ditarik detailnya
                    // Kita perlu memecah kembali daftar_no_doc jika ada banyak dokumen
                    $allNoDocs = [];
                    foreach ($orders as $o) {
                        $docs = explode(', ', $o->daftar_no_doc);
                        $allNoDocs = array_merge($allNoDocs, $docs);
                    }
                    $allNoDocs = array_unique($allNoDocs);

                    // 3. Tarik semua data Quotation Detail berdasarkan kumpulan no_document tersebut
                    $allQuotations = QuotationKontrakH::with(['detail' => function ($q) use ($request) {
                        $q->where('periode_kontrak', 'LIKE', '%' . $request->year . '%');
                    }])
                        ->whereIn('no_document', $allNoDocs)
                        ->get()
                        ->groupBy('no_document');

                    // 4. Inisialisasi Total untuk Footer
                    $bulanTotals = [
                        'january' => 0,
                        'february' => 0,
                        'march' => 0,
                        'april' => 0,
                        'may' => 0,
                        'june' => 0,
                        'july' => 0,
                        'august' => 0,
                        'september' => 0,
                        'october' => 0,
                        'november' => 0,
                        'december' => 0,
                    ];

                    // 5. Mapping data Bulanan ke setiap baris Perusahaan
                    foreach ($orders as $order) {
                        // Ambil semua dokumen milik perusahaan ini
                        $myDocs = explode(', ', $order->daftar_no_doc);

                        // Kumpulkan semua header quotation yang terkait dengan dokumen-dokumen perusahaan ini
                        $relatedQuotationHeaders = [];
                        foreach ($myDocs as $docNo) {
                            if (isset($allQuotations[$docNo])) {
                                // allQuotations[$docNo] berisi Collection dari QuotationKontrakH
                                foreach ($allQuotations[$docNo] as $qHeader) {
                                    $relatedQuotationHeaders[] = $qHeader;
                                }
                            }
                        }

                        // Proses akumulasi bulanan untuk semua dokumen milik perusahaan ini
                        $bulanSummary = $this->processDetails($relatedQuotationHeaders);
                        $order->bulan_summary = $bulanSummary;

                        // Tambahkan ke total footer
                        foreach ($bulanSummary as $key => $val) {
                            $bulanTotals[$key] += $val;
                        }
                    }

                    // 6. Return Data (Contoh format JSON untuk DataTables)
                    // Pake datatables dari collection
                    return response()->json(["data" => $orders], 200);
                    break;
                case 'getForecast':
                    // 1️⃣ Order detail → map no_order => tgl_sampling
                    $orderSamplingFromDetail = OrderDetail::query()
                        ->join('order_header as oh', 'oh.no_order', '=', 'order_detail.no_order')
                        ->where('order_detail.is_active', 1)
                        ->whereYear('order_detail.tanggal_sampling', '>=', 2024)
                        ->selectRaw('
                        order_detail.no_order,
                        MIN(order_detail.tanggal_sampling) AS tgl_sampling,
                        oh.sales_id
                    ')
                        ->groupBy('order_detail.no_order', 'oh.sales_id')
                        ->get()
                        ->keyBy('no_order')
                        ->map(function ($row) {
                            return [
                                'tgl_sampling' => $row->tgl_sampling,
                                'sales_id'     => $row->sales_id,
                            ];
                        });

                    $orderSamplingFromHeader = OrderHeader::query()
                        ->whereNotExists(function ($q) {
                            $q->select(DB::raw(1))
                                ->from('order_detail as od')
                                ->whereColumn('od.id_order_header', 'order_header.id')
                                ->where('od.is_active', 1);
                        })
                        ->whereNotNull('no_document')
                        ->select('no_order', 'sales_id')
                        ->distinct()
                        ->get()
                        ->keyBy('no_order')
                        ->map(fn($row) => [
                            'tgl_sampling' => null,
                            'sales_id'     => $row->sales_id,
                        ]);

                    $orderSamplingMap = $orderSamplingFromDetail
                        ->merge($orderSamplingFromHeader)
                        ->toArray();

                    // 2️⃣ Ambil pelanggan + invoice + relasi
                    $invoice = MasterPelanggan::query()
                        ->with([
                            'invoices.recordPembayaran',
                            'invoices.recordWithdraw'
                        ])
                        ->select('id_pelanggan', 'nama_pelanggan', 'sales_penanggung_jawab', 'sales_id')
                        ->where('is_active', 1)
                        ->where('id_pelanggan', 'AATI01')
                        ->whereHas('invoices')
                        ->get()
                        ->map(function ($pelanggan) use ($orderSamplingMap) {

                            $tagihan = $pelanggan->invoices->sum('nilai_tagihan');

                            $invoices = $pelanggan->invoices
                                ->groupBy('no_invoice')
                                ->map(function ($group, $noInvoice) use ($orderSamplingMap) {

                                    $first = $group->first();

                                    $nilaiTagihan = $group->sum('nilai_tagihan');

                                    $pembayaran = $first->recordPembayaran->sum('nilai_pembayaran');
                                    $withdraw   = $first->recordWithdraw->sum('nilai_pembayaran');
                                    $terbayar   = $pembayaran + $withdraw;

                                    $pph = $first->recordWithdraw->sum(function ($item) {
                                        return $item->keterangan_pelunasan === 'PPH'
                                            ? $item->nilai_pembayaran
                                            : 0;
                                    });

                                    $periode = $group->pluck('periode')->filter()->unique()->values();
                                    $noOrder = $group->pluck('no_order')->unique()->values();

                                    $tglSampling = $noOrder
                                        ->map(fn($no) => $orderSamplingMap[$no]['tgl_sampling'] ?? null)
                                        ->filter()
                                        ->values();

                                    $sales_id = $noOrder
                                        ->map(fn($no) => $orderSamplingMap[$no]['sales_id'] ?? null)
                                        ->filter()
                                        ->unique()
                                        ->values();
                                    // ->first(); // biasanya 1 invoice = 1 sales
                                    if ($noInvoice == 'ISL/INV/2600413') dd($sales_id, $noOrder);
                                    return [
                                        'id_pelanggan'   => $first->pelanggan_id,
                                        'no_quotation'   => $group->pluck('no_quotation')->unique()->implode(','),
                                        'no_order'       => $noOrder->implode(','),
                                        'no_invoice'     => $noInvoice,
                                        'periode'        => $periode->isEmpty() ? null : $periode->implode(','),
                                        'tgl_sampling'   => $tglSampling->isEmpty() ? null : $tglSampling->implode(','),
                                        'tgl_invoice'    => $first->tgl_invoice,
                                        'tgl_jatuh_tempo' => $first->tgl_jatuh_tempo,
                                        'nilai_tagihan'  => $nilaiTagihan,
                                        'terbayar'       => $terbayar,
                                        'pph'            => $pph,
                                        'is_complete'    => abs($nilaiTagihan - $terbayar) <= 10 ? 1 : 0,
                                        'sales_id'       => $sales_id
                                    ];
                                })
                                ->values();

                            $totalTerbayar = $invoices->sum('terbayar');
                            $totalPph      = $invoices->sum('pph');

                            return [
                                'id_pelanggan'            => $pelanggan->id_pelanggan,
                                'nama_pelanggan'          => $pelanggan->nama_pelanggan,
                                'sales_penanggung_jawab'  => $pelanggan->sales_penanggung_jawab,
                                'sales_id'                => $pelanggan->sales_id,
                                'jumlah_invoice'          => $invoices->count(),
                                'nilai_tagihan'           => $tagihan,
                                'terbayar'                => $totalTerbayar,
                                'total_pph'               => $totalPph,
                                'is_complete'             => abs($tagihan - $totalTerbayar) <= 10 ? 1 : 0,
                                'invoices'                => $invoices->toArray(),
                            ];
                        })
                        ->values()
                        ->toArray();
                    // dd($invoice);

                    // $orderDetail = OrderDetail::query()
                    //     ->where('is_active', 1)
                    //     ->whereYear('tanggal_sampling', '>=', '2024')
                    //     ->selectRaw('no_order, periode, MIN(tanggal_sampling) as tgl_sampling')
                    //     ->groupBy('no_order', 'periode')
                    //     ->get()->toArray();

                    // $invoice = MasterPelanggan::with(['invoices'])
                    // ->selectRaw('id_pelanggan, nama_pelanggan, sales_penanggung_jawab, sales_id')
                    // ->where('is_active', 1)
                    // ->whereHas('invoices')
                    // // ->where('id_pelanggan', 'KSDE01')
                    // ->get()
                    // ->map(function($q) use ($orderDetail) {
                    //     $tagihan = $q->invoices->sum('nilai_tagihan');

                    //     $invoices = $q->invoices->groupBy('no_invoice')->map(function($group, $inv) use ($orderDetail) {
                    //         $nilaiTagihan = $group->sum('nilai_tagihan');
                    //         $recordPembayaran = $group[0]->recordPembayaran->sum('nilai_pembayaran') ?? 0;
                    //         $recordWithdraw = $group[0]->recordWithdraw->sum('nilai_pembayaran') ?? 0;
                    //         $terbayar = $recordPembayaran + $recordWithdraw;
                    //         $id_pelanggan = $group[0]->pelanggan_id;
                    //         $no_order = $group->pluck('no_order')->toArray();
                    //         $no_quotation = $group->pluck('no_quotation')->toArray();
                    //         $periode = $group->pluck('periode')
                    //             ->filter(fn ($v) => !is_null($v) && $v !== '')
                    //             ->values()
                    //             ->toArray();

                    //         $tgl_sampling = collect($orderDetail)->whereIn('no_order', $no_order)->pluck('tgl_sampling')->values()
                    //         ->toArray();

                    //         $pph = $group[0]->recordWithdraw->sum(function($item) {
                    //             return ($item->keterangan_pelunasan == 'PPH' ? $item->nilai_pembayaran : 0);
                    //         }) ?? 0;

                    //         return [
                    //             "id_pelanggan" => $id_pelanggan,
                    //             "no_quotation" => implode(',', $no_quotation),
                    //             "no_order" => implode(',', $no_order),
                    //             "no_invoice" => $inv,
                    //             "periode" => empty($periode) ? null : implode(',', $periode),
                    //             "tgl_sampling" => empty($tgl_sampling) ? null : implode(',', $tgl_sampling),
                    //             "tgl_invoice" => $group[0]->tgl_invoice,
                    //             "tgl_jatuh_tempo" => $group[0]->tgl_jatuh_tempo,
                    //             "nilai_tagihan" => $nilaiTagihan,
                    //             "terbayar" => $terbayar,
                    //             "pph" => $pph,
                    //             "is_complete" => abs($nilaiTagihan - $terbayar) <= 10 ? 1 : 0,
                    //         ];
                    //     })->values()->toArray();

                    //     $totalPph = collect($invoices)->sum(function($invoice) {
                    //         return $invoice['pph'] ?? 0;
                    //     });
                    //     $terbayar = collect($invoices)->sum(function($invoice) {
                    //         return $invoice['terbayar'] ?? 0;
                    //     });
                    //     $status = abs($tagihan - $terbayar) <= 10 ? 1 : 0;

                    //     return [
                    //         'id_pelanggan' => $q->id_pelanggan,
                    //         'nama_pelanggan' => $q->nama_pelanggan,
                    //         'sales_penanggung_jawab' => $q->sales_penanggung_jawab,
                    //         'sales_id' => $q->sales_id,
                    //         'jumlah_invoice' => count($invoices),
                    //         'nilai_tagihan' => $tagihan,
                    //         'terbayar' => $terbayar,
                    //         'total_pph' => $totalPph,
                    //         'is_complete' => abs($tagihan - $terbayar) <= 10 ? 1 : 0,
                    //         'invoices' => $invoices,
                    //     ];
                    // })->values()->toArray();
                    // dd($invoice);
                    // $pelanggan = MasterPelanggan::query()
                    //     ->select('id_pelanggan', 'nama_pelanggan', 'sales_penanggung_jawab', 'sales_id')
                    //     ->where('is_active', 1)
                    //     ->whereHas('invoices')
                    //     ->with([
                    //         'invoices' => function ($q) {
                    //             $q->withSum('recordPembayaran as total_bayar', 'nilai_pembayaran')
                    //             ->withSum('recordWithdraw as total_withdraw', 'nilai_pembayaran')
                    //             ->withSum([
                    //                     'recordWithdraw as pph' => function ($q) {
                    //                         $q->where('keterangan_pelunasan', 'PPH');
                    //                     }
                    //                 ], 'nilai_pembayaran');
                    //         }
                    //     ])
                    //     ->get();

                    // /**
                    //  * Ambil tanggal sampling SEKALI SAJA
                    //  */
                    // $samplingMap = OrderDetail::query()
                    //     ->where('is_active', 1)
                    //     ->selectRaw("
                    //         no_order,
                    //         COALESCE(NULLIF(periode,'null'),'all') as periode,
                    //         MIN(tanggal_sampling) as tgl_sampling
                    //     ")
                    //     ->groupBy('no_order', 'periode')
                    //     ->get()
                    //     ->groupBy(fn ($i) => $i->no_order.'|'.$i->periode);

                    // /**
                    //  * Mapping final
                    //  */
                    // $result = $pelanggan->map(function ($q) use ($samplingMap) {

                    //     $totalTagihan = $q->invoices->sum('nilai_tagihan');
                    //     $totalTerbayar = $q->invoices->sum(fn ($b) => ($b->total_bayar ?? 0) + ($b->total_withdraw ?? 0));

                    //     $invoices = $q->invoices->map(function ($b) use ($samplingMap) {

                    //         $periode = in_array($b->periode, ['all', null, 'null']) ? 'all' : $b->periode;
                    //         $key = $b->no_order.'|'.$periode;

                    //         $tgl_sampling = optional(
                    //             optional($samplingMap->get($key))->first()
                    //         )->tgl_sampling;

                    //         $totalBayar = ($b->total_bayar ?? 0) + ($b->total_withdraw ?? 0);

                    //         return [
                    //             "id_pelanggan"    => $b->pelanggan_id,
                    //             "no_quotation"    => $b->no_quotation,
                    //             "no_order"        => $b->no_order,
                    //             "no_invoice"      => $b->no_invoice,
                    //             "periode"         => $b->periode,
                    //             "tgl_sampling"    => $tgl_sampling,
                    //             "tgl_invoice"     => $b->tgl_invoice,
                    //             "tgl_jatuh_tempo" => $b->tgl_jatuh_tempo,
                    //             "nilai_tagihan"   => $b->nilai_tagihan,
                    //             "terbayar"        => $totalBayar,
                    //             "pph"             => $b->pph ?? 0,
                    //             "is_complete"     => abs($b->nilai_tagihan - $totalBayar) <= 10 ? 1 : 0,
                    //         ];
                    //     })->values()->toArray();

                    //     return [
                    //         'id_pelanggan'            => $q->id_pelanggan,
                    //         'nama_pelanggan'          => $q->nama_pelanggan,
                    //         'sales_penanggung_jawab'  => $q->sales_penanggung_jawab,
                    //         'sales_id'                => $q->sales_id,
                    //         'jumlah_invoice'          => count($invoices),
                    //         'nilai_tagihan'           => $totalTagihan,
                    //         'terbayar'                => $totalTerbayar,
                    //         'total_pph'               => collect($invoices)->sum('pph'),
                    //         'is_complete'             => abs($totalTagihan - $totalTerbayar) <= 10 ? 1 : 0,
                    //         'invoices'                => $invoices,
                    //     ];
                    // })->values()->toArray();

                    return response()->json([
                        'success' => true,
                        'julahData' => count($invoice),
                        'data' => $invoice
                    ]);


                    $jadwalKontrak = Jadwal::selectRaw('no_quotation, periode, MIN(tanggal) as tanggal')
                        ->whereYear('tanggal', '2026')
                        ->where('is_active', 1)
                        ->whereNotNull('periode')
                        ->whereNotNull('no_quotation')
                        ->groupBy('no_quotation', 'periode')
                        ->get();

                    $jadwalNonKontrak = Jadwal::selectRaw('no_quotation, NULL as periode, MIN(tanggal) as tanggal')
                        ->whereYear('tanggal', '2026')
                        ->where('is_active', 1)
                        ->whereNull('periode')
                        ->whereNotNull('no_quotation')
                        ->groupBy('no_quotation')
                        ->get();

                    $order = OrderHeader::where('is_active', 1)
                        ->where('is_revisi', 0)
                        ->pluck('no_document')->toArray();

                    $data = $jadwalKontrak
                        ->concat($jadwalNonKontrak)
                        ->filter(function ($q) use ($order) {
                            return !in_array($q->no_quotation, $order);
                        })
                        ->sortBy('tanggal')
                        ->values()->toArray();

                    dd(count($data));

                    return response()->json([
                        'success' => true,
                        'data' => $data
                    ]);

                    break;
                case 'generateSertificate':
                    $getHeader = SertifikatWebinarHeader::with(['details'])->where('id', 7)->first();
                    $getDetail = $getHeader->details;
                    $layout = LayoutCertificate::where('id', $getHeader->id_layout)->first();
                    $font = JenisFont::where('id', $getHeader->id_font)->first();
                    $template = TemplateBackground::where('id', $getHeader->id_template)->first();
                    foreach ($getDetail as $key => $value) {
                        /**
                         * Mulai generate sertifikat satu per satu
                         */

                        $panelis = collect($getHeader->speakers)->map(function ($speaker) {
                            unset($speaker['karyawan_id']);
                            return $speaker;
                        })->values()->toArray();

                        $no_sertifikat = $getHeader->webinar_code . '-' . $value->number_attend;
                        $filename = $no_sertifikat . '.pdf';
                        $generate = GenerateWebinarSertificate::make($filename)
                            ->options([
                                'layout'            => $layout->nama_file,
                                'font'              => $font->jenis_font ?? 'roboto',
                                'template'          => $template->nama_template,
                                'recipientName'     => $value->name,
                                'id'                => $value->id,
                                'webinarTitle'      => $getHeader->title,
                                'webinarTopic'      => $getHeader->topic,
                                'webinarSubTopic'   => $getHeader->sub_topic,
                                'webinarDate'       => $getHeader->date,
                                'panelis'           => $panelis,
                                'noSertifikat'      => $no_sertifikat,
                            ])
                            ->generate();

                        if ($generate instanceof \Exception) {
                            return response()->json([
                                'message' => 'Gagal menggenerate sertifikat',
                                'line' => $generate->getLine(),
                                'status' => '500'
                            ], 500);
                        }

                        $value->update([
                            'filename' => $filename
                        ]);

                        FacadesLog::info('update ' . $value->id . ' ' . $filename);
                    }

                    dd('done');
                    break;
                case 'addSubscriber':
                    $endpoint = 'https://mail.intilab.com/api/promotion@intilab.com/subscribers';
                    $token = 'lC16g5AzgC7M2ODh7lWedWGSL3rYPS';

                    // 1. Ambil email valid & distinct
                    $emails = DB::table('kontak_pelanggan as kp')
                        ->select('kp.email_perusahaan')
                        ->whereNotNull('kp.email_perusahaan')
                        ->whereRaw("kp.email_perusahaan REGEXP '^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\\.[A-Za-z]{2,}$'")
                        ->distinct()
                        ->pluck('email_perusahaan');

                    if ($emails->isEmpty()) {
                        return 'Tidak ada email valid.';
                    }

                    $success = 0;
                    $duplicate = 0;
                    $failed = 0;

                    // Pastikan Http client tersedia
                    // untuk Laravel 7+ sudah built-in, pakai Illuminate\Support\Facades\Http;


                    // 2. Bulk subscribe
                    foreach ($emails as $email) {
                        try {
                            $response = Http::withHeaders([
                                'X-MLMMJADMIN-API-AUTH-TOKEN' => $token,
                                'Content-Type' => 'application/json',
                            ])
                                ->timeout(10)
                                ->withoutVerifying()
                                ->post($endpoint, [
                                    'email' => $email
                                ]);

                            // Uncomment ini jika mau debug response
                            // dd($response->body());

                            if ($response->successful()) {
                                $success++;
                                FacadesLog::error("Subscribe Success ({$response->status()}): {$email}");
                            } elseif ($response->status() == 409) {
                                // email sudah subscribe
                                $duplicate++;
                                FacadesLog::error("Subscribe duplicate ({$response->status()}): {$email}");
                            } else {
                                $failed++;
                                FacadesLog::error("Subscribe gagal ({$response->status()}): {$email}");
                            }
                        } catch (\Exception $e) {
                            $failed++;
                            FacadesLog::error("Error subscribe: {$email} - " . $e->getMessage());
                        }
                    }

                    return [
                        'total_email' => $emails->count(),
                        'success'     => $success,
                        'duplicate'   => $duplicate,
                        'failed'      => $failed
                    ];
                    break;
                case 'send-promo':
                    $body = view('Email.Intilabbration')->render();
                    $email = SendEmail::where('to', 'promotion@intilab.com')
                        // $email = SendEmail::where('to', 'dedi@intilab.com')
                        ->where('subject', '🎁 Kado Istimewa Intilabration 7th')
                        ->where('body', $body)
                        ->where('cc', null)
                        ->where('bcc', null)
                        ->where('replyto', ['m.promo@intilab.com'])
                        ->where('attachments', null)
                        ->where('karyawan', $this->karyawan)
                        ->fromPromoSales()
                        ->send();

                    dd($email);
                    break;
                case 'this':

                    $data = (new SalesDailyQSD())->run();
                    dd($data);
                    return response()->json(['message' => 'Berhasil update tanggal sampling'], 200);
                    break;
                case 'attributes':
                    dd($request->attributes->get('user')->karyawan);
                    break;
                case 'request-sampling':
                    $data = QuotationKontrakH::with(['detail', 'sampling'])
                        ->where('id_cabang', $request->cabang);

                    if ($request->has('status')) {
                        $data = $data->where('flag_status', '!=', $request->status);
                    } else {
                        $data = $data->where('is_active', true)
                            ->where('is_approved', true);
                    }

                    if ($request->has('flag')) {
                        $data = $data->where('flag_status', $request->flag);
                    }

                    if ($request->tanggal_penawaran != "") {
                        $data = $data->whereYear('tanggal_penawaran', $request->tanggal_penawaran);
                    }

                    if ($request->has('is_emailed')) {
                        $data = $data->where('is_emailed', $request->is_emailed);
                    }

                    // $idjabatan = $request->attributes->get('user')->karyawan->id_jabatan;
                    // if (!in_array($idjabatan, explode(',', env('JABATAN')))) {
                    //     $data = $data->where('sales_id', $this->user_id);
                    // }
                    // $idjabatan = $request->attributes->get('user')->karyawan->id_jabatan;
                    // if (!in_array('25', explode(',', env('JABATAN')))) {
                    //     $data = $data->where('sales_id', '37');
                    // }

                    return DataTables::of($data->limit(100))
                        ->addColumn('count_jadwal', function ($row) {
                            return $row->sampling->sum(function ($sampling) {
                                return $sampling->jadwal->count();
                            });
                        })
                        ->addColumn('count_detail', function ($row) {
                            return $row->detail->count();
                        })
                        ->make(true);
                case 'table_name':
                    $dev = DB::table('INFORMATION_SCHEMA.COLUMNS')
                        ->select('COLUMN_NAME')
                        ->where('TABLE_NAME', $request->dev)
                        ->where('TABLE_SCHEMA', 'intilab_produksi') // or specify the database name
                        ->pluck('COLUMN_NAME');

                    $intilab = DB::table('INFORMATION_SCHEMA.COLUMNS')
                        ->select('COLUMN_NAME')
                        ->where('TABLE_NAME', $request->intilab)
                        ->where('TABLE_SCHEMA', 'intilab_2024') // or specify the database name
                        ->pluck('COLUMN_NAME');
                    return response()->json([
                        "dev_2024" => $dev,
                        "intilab_2024" => $intilab
                    ], 200);
                case "getAtasan":
                    $data = GetAtasan::where('user_id', 54)->get()->pluck('email')->toArray();
                    $bcc = GetAtasan::where('user_id', 54)->get()->pluck('email')->toArray();
                    $bcc = array_filter($bcc, function ($item) {
                        return $item !== 'kharina@intilab.com';
                    });

                    return response()->json($bcc, 200);

                case 'nodoc':
                    $data = SamplingPlanServices::on('tanggal_penawaran', "2025-01-17")->createNoDocSampling();
                    return response()->json($data, 200);
                case 'getpraNoSample':
                    $data = SamplingPlan::with('praNoSample')->where('no_quotation', $request->no_quotation)->get();

                    return response()->json($data, 200);
                case 'renderJadwal':
                    $data = QuotationNonKontrak::leftjoin('master_karyawan as a', 'request_quotation.sales_id', '=', 'a.id')
                        ->leftjoin('master_karyawan as u', 'request_quotation.updated_by', '=', 'u.id')
                        ->select(
                            'request_quotation.*',
                            'a.nama_lengkap as addby',
                            'u.nama_lengkap as updateby',
                            'a.email as email_addby',
                            'u.email as email_updateby',
                            'a.atasan_langsung as atasan_addby',
                            'u.atasan_langsung as atasan_updateby',
                        )
                        ->where('request_quotation.is_active', true)
                        ->where('request_quotation.no_document', $request->no_document)
                        ->first();

                    $data1 = QuotationNonKontrak::with(['sales:id,nama_lengkap,email,atasan_langsung', 'updatedby:id,nama_lengkap,email,atasan_langsung'])
                        ->where('no_document', $request->no_document)
                        ->where('is_active', true)
                        ->first();
                    return response()->json([
                        'data' => $data,
                        'data1' => $data1
                    ], 200);
                case 'db_name':
                    $tables = DB::table('INFORMATION_SCHEMA.TABLES')
                        ->select('TABLE_NAME')
                        ->where('TABLE_SCHEMA', 'intilab_2024')
                        ->pluck('TABLE_NAME');

                    return response()->json($tables, 200);
                case 'update-nodoc':
                    $rows = SamplingPlan::where('no_document', 'like', '%ISL/SP/25-I%')->orderBy('no_document')->get(['no_document', 'quotation_id', 'status_quotation', 'id'])->toArray();
                    $num = 0;
                    foreach ($rows as $row) {
                        $num++;
                        // Buat nomor baru dengan format 8 digit, misalnya: 00000001, 00000002, ...
                        $newNo = 'ISL/SP/25-I/' . str_pad($num, 8, '0', STR_PAD_LEFT);

                        // Update record berdasarkan id
                        SamplingPlan::where('id', $row['id'])
                            ->update(['no_document' => $newNo]);
                    }
                    return response()->json('berhasil update nodoc', 200);
                case 'render-doc':
                    $rows = SamplingPlan::whereIn('no_document', ['ISL/SP/24-XII/09103597'])
                        ->where('status', 1)
                        ->where('is_active', 1)
                        ->where('is_approved', 1)
                        ->orderBy('no_document', 'asc')
                        ->get(['no_document', 'quotation_id', 'status_quotation', 'id'])
                        ->toArray();
                    // dd($rows);
                    foreach ($rows as $row) {
                        if ($row['status_quotation'] == 'kontrak') {
                            $render = RenderSamplingPlan::onKontrak($row['quotation_id']);
                        } else {
                            $render = RenderSamplingPlan::onNonKontrak($row['quotation_id']);
                        }
                        $render->save();
                    }
                    return response()->json('berhasil render', 200);
                case 'update-jadwal':
                    /* cek no document */
                    $noDoc24 = SamplingPlan::where('no_quotation', 'like', '%ISL/QTC/24-%')
                        ->where('is_active', 'false')->get(['id', 'no_document']);

                    $noDoc25 = SamplingPlan::where('no_quotation', 'like', '%ISL/QTC/25-%')
                        ->where('is_active', 'false')->get(['id', 'no_document']);

                    $jadwal24 = Jadwal::whereIn('id_sampling', $noDoc24->pluck('id'))->where('is_active', true)->update(['is_active' => false]);
                    $jadwal25 = Jadwal::whereIn('id_sampling', $noDoc25->pluck('id'))->where('is_active', true)->update(['is_active' => false]);


                    return response()->json(['jadwal24' => $jadwal24, 'jadwal25' => $jadwal25], 200);
                case 'render-email-sp':
                    // $sp=SamplingPlan::select('no_quotation','quotation_id','status_quotation')->where('is_active',true)
                    // ->where('status',true)
                    // ->where('is_approved',true)
                    // ->groupBy('no_quotation','quotation_id','status_quotation')->get();
                    // return response()->json($sp, 200);

                    $checkJadwal = JadwalServices::on('no_quotation', 'ISL/QTC/24-I/000136')->countJadwalApproved();
                    $chekQoutations = JadwalServices::on('no_quotation', 'ISL/QTC/24-I/000136')
                        ->on('quotation_id', 128)->countQuotation();
                    if ($chekQoutations == $checkJadwal) {
                        return response()->json('sama', 200);
                    } else {
                        return response()->json('selisih ' . $checkJadwal . '/' . $chekQoutations, 200);
                    }
                case 'kategori':
                    $kategori = Jadwal::where('no_quotation', 'LIKE', '%ISL/QTC/25-II/000523R2%')
                        ->where('is_active', 1)
                        ->select(DB::raw('CONCAT(kategori) as kategori'))
                        ->groupBy('kategori')
                        ->pluck('kategori')->toArray();

                    $semua_kategori = [];
                    foreach ($kategori as $sublist) {
                        $semua_kategori = array_merge($semua_kategori, json_decode($sublist, true));
                    }

                    dd($semua_kategori);
                    return response()->json(['data' => $kategori], 200);
                case 'update perisapan':

                    // Build the query to retrieve PersiapanSampelHeader records
                    if ($request->mode == 'byNoOrder') {
                        try {
                            //code...
                            $query = PersiapanSampelHeader::with([
                                'psDetail' => function ($q) {
                                    $q->where('is_active', 1)
                                        ->select('id_persiapan_sampel_header', 'no_sampel', 'parameters');
                                }
                            ])
                                ->whereNotNull('no_sampel')
                                ->whereNotNull('filename')
                                ->where('is_active', 1)
                                ->where('no_order', $request->no_order);

                            if (isset($request->periode) && $request->periode !== null) {
                                $query->where('periode', $request->periode);
                            }
                            $headers = $query->get();
                            // Extract and flatten 'no_sampel' values from the 'psDetail' relationship
                            $sampleNumbers = $headers->flatMap(function ($header) {
                                return $header->psDetail->pluck('no_sampel');
                            })
                                ->unique() // Get only distinct sample numbers
                                ->values(); // Reset array keys after unique()

                            $data = OrderDetail::where('is_active', 1)
                                ->whereIn('no_sampel', $sampleNumbers)
                                ->where(function ($query) {
                                    $query->whereJsonDoesntContain('parameter', '309;Pencahayaan')
                                        ->whereJsonDoesntContain('parameter', '268;Kebisingan')
                                        ->whereJsonDoesntContain('parameter', '318;Psikologi')
                                        ->whereJsonDoesntContain('parameter', '230;Ergonomi');
                                })
                                ->where('kategori_1', '!=', 'SD')
                                ->whereNull('tanggal_terima')
                                ->where('tanggal_sampling', $request->tanggal_sampling);

                            if (isset($request->periode) && $request->periode != null) {
                                $data->where('periode', $request->periode);
                            }
                            $data->update(['persiapan' => '[]']);

                            $updatePersiapan = PersiapanSampelDetail::whereIn('no_sampel', $sampleNumbers)
                                ->where('is_active', 1)
                                ->update(['parameters' => NULL]);
                            return response()->json('berhasil di kosongkan', 200);
                        } catch (\Exception $ex) {
                            //throw $th;
                            return response()->json(['message' => $ex->getMessage(), 'line' => $ex->getLine()]);
                        }
                    } else if ($request->mode == 'byTanggal') {
                        try {
                            //code...
                            $query = PersiapanSampelHeader::with([
                                'psDetail' => function ($q) {
                                    $q->where('is_active', 1)
                                        ->select('id_persiapan_sampel_header', 'no_sampel', 'parameters');
                                }
                            ])
                                ->whereNotNull('no_sampel')
                                ->where('is_active', 1)
                                ->where('no_quotation', 'like', '%24-%')
                                ->whereBetween('tanggal_sampling', ['2025-08-07', '2025-08-31'])
                                ->whereRaw('JSON_LENGTH(no_sampel) > 0');

                            $headers = $query->get();

                            // Flatten 'no_sampel' dari relasi psDetail
                            $sampleNumbers = $headers->flatMap(function ($header) {
                                return $header->psDetail->pluck('no_sampel');
                            })->unique()->values();

                            $data = OrderDetail::where('is_active', 1)
                                ->whereIn('no_sampel', $sampleNumbers)
                                ->where(function ($query) {
                                    $query->whereJsonDoesntContain('parameter', '309;Pencahayaan')
                                        ->whereJsonDoesntContain('parameter', '268;Kebisingan')
                                        ->whereJsonDoesntContain('parameter', '318;Psikologi')
                                        ->whereJsonDoesntContain('parameter', '230;Ergonomi');
                                })
                                ->where('kategori_1', '!=', 'SD')
                                ->whereNull('tanggal_terima');

                            if (isset($request->periode) && $request->periode != null) {
                                $data->where('periode', $request->periode);
                            }
                            $data->update(['persiapan' => '[]']);

                            $updatePersiapan = PersiapanSampelDetail::whereIn('no_sampel', $sampleNumbers)
                                ->where('is_active', 1)
                                ->update(['parameters' => NULL]);
                            return response()->json('berhasil di kosongkan', 200);
                        } catch (\Exception $ex) {
                            //throw $th;
                            return response()->json(['message' => $ex->getMessage(), 'line' => $ex->getLine()]);
                        }
                    } else if ($request->mode == 'spek') {
                        try {
                            //code...
                            $query = PersiapanSampelHeader::with([
                                'psDetail' => function ($q) {
                                    $q->where('is_active', 1)
                                        ->select('id_persiapan_sampel_header', 'no_sampel', 'parameters');
                                }
                            ])
                                ->whereNotNull('no_sampel')
                                ->where('is_active', 1)
                                ->where('no_order', $request->no_order)
                                ->where('tanggal_sampling', $request->tanggal_sampling)
                                ->whereRaw('JSON_LENGTH(no_sampel) > 0');

                            $headers = $query->get();

                            // Flatten 'no_sampel' dari relasi psDetail
                            $sampleNumbers = $headers->flatMap(function ($header) {
                                return $header->psDetail->pluck('no_sampel');
                            })->unique()->values();

                            $data = OrderDetail::where('is_active', 1)
                                ->whereIn('no_sampel', $sampleNumbers)
                                ->where(function ($query) {
                                    $query->whereJsonDoesntContain('parameter', '309;Pencahayaan')
                                        ->whereJsonDoesntContain('parameter', '268;Kebisingan')
                                        ->whereJsonDoesntContain('parameter', '318;Psikologi')
                                        ->whereJsonDoesntContain('parameter', '230;Ergonomi');
                                })
                                ->where('kategori_1', '!=', 'SD')
                                ->whereNull('tanggal_terima');

                            if (isset($request->periode) && $request->periode != null) {
                                $data->where('periode', $request->periode);
                            }
                            $data->update(['persiapan' => '[]']);

                            $updatePersiapan = PersiapanSampelDetail::whereIn('no_sampel', $sampleNumbers)
                                ->where('is_active', 1)
                                ->update(['parameters' => NULL]);
                            return response()->json('berhasil di kosongkan', 200);
                        } catch (\Exception $ex) {
                            //throw $th;
                            return response()->json(['message' => $ex->getMessage(), 'line' => $ex->getLine()]);
                        }
                    }
                case 'get no order':
                    try {
                        $noOrder = OrderHeader::where('no_document', $request->noqt)
                            ->where('is_revisi', 0)
                            ->where('is_active', 1)
                            ->first();
                        if ($noOrder != null) {
                            return response()->json(["no_order" => $noOrder->no_order], 200);
                        } else {
                            return response()->json(["no_order" => 'sedang revisi'], 200);
                        }
                    } catch (\Exception $ex) {
                        //throw $th;
                        return response()->json(['message' => $ex->getMessage(), 'line' => $ex->getLine()], 400);
                    }
                case 'global label':
                    if ($request->mode == 'byrangetanggal') {
                        DB::beginTransaction();
                        try {
                            $data = OrderHeader::select('id', 'no_document')
                                ->whereBetween(
                                    DB::raw("SUBSTRING_INDEX(SUBSTRING_INDEX(no_document, '/', 3), '/', -1)"),
                                    ['24-V', '25-III']
                                )
                                ->where('is_revisi', 0)
                                ->get()
                                ->pluck('id')
                                ->toArray();
                            $allNoSampel = [];
                            OrderDetail::whereIn('id_order_header', $data)
                                ->where('kategori_1', '!=', 'SD')
                                ->whereNull('tanggal_terima')
                                ->whereBetween('tanggal_sampling', ['2025-08-15', '2025-08-31'])
                                ->where('is_active', 1)
                                ->chunk(500, function ($details) use (&$allNoSampel) {
                                    foreach ($details as $value) {
                                        $allNoSampel[] = $value->no_sampel;
                                    }
                                });
                            DB::commit();
                        } catch (\Exception $ex) {
                            //throw $th;
                            DB::rollback();
                            return response()->json(['message' => $ex->getMessage(), 'line' => $ex->getLine(), 'file' => $ex->getFile()], 400);
                        }
                        return response()->json($allNoSampel);
                    } else if ($request->mode == 'bynosampel') {
                        DB::beginTransaction();
                        try {
                            $data = OrderDetail::where('kategori_1', '!=', 'SD')
                                ->whereNull('tanggal_terima')
                                ->whereIn('no_sampel', $request->no_sampel)
                                ->where('is_active', 1)
                                ->get();

                            if ($data->isEmpty()) {
                                return response()->json(['error' => 'Data tidak ditemukan'], 404);
                            }

                            foreach ($data as $value) {
                                $kategoriParts = explode("-", $value->kategori_2);
                                $kategoriType = $kategoriParts[1] ?? null;
                                $id_kategori = $kategoriParts[0] ?? null;

                                if ($kategoriType === 'Air') {
                                    // Ambil nama parameter
                                    $parameter_names = array_map(function ($p) {
                                        return explode(';', $p)[1] ?? null;
                                    }, json_decode($value->parameter, true) ?? []);

                                    // Ambil parameter dari HargaParameter
                                    $params = HargaParameter::where('id_kategori', $id_kategori)
                                        ->where('is_active', true)
                                        ->whereIn('nama_parameter', $parameter_names)
                                        ->get();

                                    // Mapping parameter -> object
                                    $param_map = [];
                                    foreach ($params as $param) {
                                        $param_map[$param->nama_parameter] = $param;
                                    }

                                    // Hitung volume botol
                                    $botol_volumes = [];
                                    foreach (json_decode($value->parameter, true) ?? [] as $parameter) {
                                        $param_name = explode(';', $parameter)[1] ?? null;
                                        if ($param_name && isset($param_map[$param_name])) {
                                            $param = $param_map[$param_name];
                                            if (!isset($botol_volumes[$param->regen])) {
                                                $botol_volumes[$param->regen] = 0;
                                            }
                                            $botol_volumes[$param->regen] += ($param->volume && $param->volume !== '-')
                                                ? (float) $param->volume
                                                : 0;
                                        }
                                    }

                                    // Generate botol & barcode
                                    $botol = [];

                                    $ketentuan_botol = [
                                        'ORI' => 1000,
                                        'H2SO4' => 1000,
                                        'M100' => 100,
                                        'HNO3' => 500,
                                        'M1000' => 1000,
                                        'BENTHOS' => 100
                                    ];

                                    foreach ($botol_volumes as $type => $volume) {
                                        $typeUpper = strtoupper($type);
                                        if (!isset($ketentuan_botol[$typeUpper])) {
                                            // kalau ketentuan botol tidak ditemukan → skip
                                            continue;
                                        }

                                        $koding = $value->koding_sampling . strtoupper(Str::random(5));

                                        // Hitung jumlah botol
                                        $jumlah_botol = ceil($volume / $ketentuan_botol[$typeUpper]);

                                        $botol[] = (object) [
                                            'koding' => $koding,
                                            'type_botol' => $type,
                                            'volume' => $volume,
                                            'file' => $koding . '.png',
                                            'disiapkan' => (int) $jumlah_botol
                                        ];

                                        if (!file_exists(public_path('barcode/botol'))) {
                                            mkdir(public_path('barcode/botol'), 0777, true);
                                        }

                                        // generate barcode/QR
                                        self::generateQR($koding, '/barcode/botol');
                                    }

                                    $value->persiapan = json_encode($botol);
                                    $value->save();
                                } else {
                                    if (in_array($value->kategori_2, ['4-Udara', '5-Emisi'])) {
                                        $cek_ketentuan_parameter = DB::table('konfigurasi_pra_sampling')
                                            ->whereIn('parameter', json_decode($value->parameter, true) ?? [])
                                            ->where('is_active', 1)
                                            ->get();

                                        $persiapan = [];
                                        foreach ($cek_ketentuan_parameter as $ketentuan) {
                                            $koding = $value->koding_sampling . strtoupper(Str::random(5));

                                            $persiapan[] = [
                                                'parameter' => explode(';', $ketentuan->parameter)[1] ?? null,
                                                'disiapkan' => $ketentuan->ketentuan,
                                                'koding' => $koding,
                                                'file' => $koding . '.png'
                                            ];

                                            if (!file_exists(public_path('barcode/penjerap'))) {
                                                mkdir(public_path('barcode/penjerap'), 0777, true);
                                            }

                                            // generate barcode/QR
                                            self::generateQR($koding, '/barcode/penjerap');
                                        }

                                        $value->persiapan = json_encode($persiapan);
                                        $value->save();
                                    }
                                }
                            }

                            DB::commit();
                            return response()->json(['message' => "berhasil update"], 200);
                        } catch (\Exception $ex) {
                            //throw $th;
                            DB::rollback();
                            return response()->json(['message' => $ex->getMessage(), 'line' => $ex->getLine(), 'file' => $ex->getFile()], 400);
                        }
                    }
                case 'app bas':
                    try {

                        // Filter data untuk hanya mendapatkan data yang memiliki 'sampler' sesuai dengan $this->karyawan
                        $isProgrammer = MasterKaryawan::where('nama_lengkap', 'Afdhal Luthfi')->whereIn('id_jabatan', [41, 42])->exists();
                        $orderDetail = OrderDetail::with([
                            'orderHeader:id,tanggal_order,nama_perusahaan,konsultan,no_document,alamat_sampling,nama_pic_order,nama_pic_sampling,no_tlp_pic_sampling,jabatan_pic_sampling,jabatan_pic_order,is_revisi,email_pic_order,email_pic_sampling',
                            'orderHeader.samplingPlan',
                            'orderHeader.samplingPlan.jadwal' => function ($q) use ($isProgrammer) {
                                $q->select(['id_sampling', 'kategori', 'tanggal', 'durasi', 'jam_mulai', 'jam_selesai', DB::raw('GROUP_CONCAT(DISTINCT sampler SEPARATOR ",") AS sampler')])
                                    ->where('is_active', true)
                                    ->when(!$isProgrammer, function ($query) {
                                        $query->where('sampler', $this->karyawan);
                                    })
                                    ->groupBy(['id_sampling', 'kategori', 'tanggal', 'durasi', 'jam_mulai', 'jam_selesai']);
                            },
                            'orderHeader.docCodeSampling' => function ($q) {
                                $q->where('menu', 'STPS');
                            }
                        ])
                            ->select(['id_order_header', 'no_order', 'kategori_2', 'periode', 'tanggal_sampling', 'parameter', 'no_sampel', 'keterangan_1'])
                            ->where('is_active', true)
                            ->where('kategori_1', '!=', 'SD')
                            ->where('no_quotation', 'ISL/QTC/25-I/000041R13');
                        if ($isProgrammer) {
                            // $orderDetail->whereBetween('tanggal_sampling', [
                            //     Carbon::now()->startOfMonth()->toDateString(),
                            //     Carbon::now()->endOfMonth()->toDateString()
                            // ]);
                            $orderDetail->where('tanggal_sampling', '2025-08-05');
                        } else {
                            $orderDetail->whereBetween('tanggal_sampling', [
                                // "2025-04-31",
                                Carbon::now()->subDays(8)->toDateString(),
                                Carbon::now()->toDateString()
                            ]);
                        }
                        $orderDetail->groupBy(['id_order_header', 'no_order', 'kategori_2', 'periode', 'tanggal_sampling', 'parameter', 'no_sampel', 'keterangan_1']);

                        $orderDetail = $orderDetail->get()->toArray();

                        $formattedData = array_reduce($orderDetail, function ($carry, $item) {
                            if (empty($item['order_header']) || empty($item['order_header']['sampling']))
                                return $carry;

                            $samplingPlan = $item['order_header']['sampling'];
                            $periode = $item['periode'] ?? '';

                            $targetPlan = $periode ? current(array_filter($samplingPlan, fn($plan) => isset($plan['periode_kontrak']) && $plan['periode_kontrak'] == $periode)) : current($samplingPlan);

                            if (!$targetPlan)
                                return $carry;

                            $results = [];
                            $jadwal = $targetPlan['jadwal'] ?? [];

                            // dd($jadwal);
                            foreach ($jadwal as $schedule) {
                                if ($schedule['tanggal'] == $item['tanggal_sampling']) {
                                    $results[] = [
                                        'nomor_quotation' => $item['order_header']['no_document'] ?? '',
                                        'nama_perusahaan' => $item['order_header']['nama_perusahaan'] ?? '',
                                        'status_sampling' => $item['kategori_1'] ?? '',
                                        'periode' => $periode,
                                        'jadwal' => $schedule['tanggal'],
                                        'durasi' => $schedule['durasi'],
                                        'jadwal_jam_mulai' => $schedule['jam_mulai'],
                                        'jadwal_jam_selesai' => $schedule['jam_selesai'],
                                        'kategori' => implode(',', json_decode($schedule['kategori'], true) ?? []),
                                        'sampler' => $schedule['sampler'] ?? '',
                                        'no_order' => $item['no_order'] ?? '',
                                        'alamat_sampling' => $item['order_header']['alamat_sampling'] ?? '',
                                        'konsultan' => $item['order_header']['konsultan'] ?? '',
                                        'is_revisi' => $item['order_header']['is_revisi'] ?? '',
                                        'info_pendukung' => json_encode([
                                            'nama_pic_order' => $item['order_header']['nama_pic_order'],
                                            'nama_pic_sampling' => $item['order_header']['nama_pic_sampling'],
                                            'no_tlp_pic_sampling' => $item['order_header']['no_tlp_pic_sampling'],
                                            'jabatan_pic_sampling' => $item['order_header']['jabatan_pic_sampling'],
                                            'jabatan_pic_order' => $item['order_header']['jabatan_pic_order']
                                        ]),
                                        'info_sampling' => json_encode([
                                            'id_sp' => $targetPlan['id'],
                                            'id_request' => $targetPlan['quotation_id'],
                                            'status_quotation' => $targetPlan['status_quotation'],
                                        ]),
                                        'email_pic_sampling' => $item['order_header']['email_pic_sampling'] ?? '',
                                        'nama_pic_sampling' => $item['order_header']['nama_pic_sampling'] ?? '',
                                        'parameter' => $item['parameter'],
                                        'kategori_2' => $item['kategori_2'],
                                        'no_sample' => $item['no_sampel'],
                                        'keterangan_1' => $item['keterangan_1']
                                    ];
                                }
                            }

                            return array_merge($carry, $results);
                        }, []);

                        $groupedData = [];

                        // dd(json_decode($formattedData[0]['parameters'], true));

                        foreach ($formattedData as $item) {
                            // Group TANPA field 'sampler'
                            $key = implode('|', [
                                $item['nomor_quotation'],
                                $item['nama_perusahaan'],
                                $item['status_sampling'],
                                $item['periode'],
                                $item['jadwal'],
                                $item['durasi'],
                                $item['no_order'],
                                $item['alamat_sampling'],
                                $item['konsultan'],
                                $item['kategori'],
                                $item['info_pendukung'],
                                $item['jadwal_jam_mulai'],
                                $item['jadwal_jam_selesai'],
                                $item['info_sampling'],
                                $item['email_pic_sampling'],
                                $item['nama_pic_sampling'],
                            ]);

                            if (!isset($groupedData[$key])) {
                                // Simpan semua data kecuali sampler ke dalam base_data
                                $groupedData[$key] = [
                                    'base_data' => [
                                        'nomor_quotation' => $item['nomor_quotation'],
                                        'nama_perusahaan' => $item['nama_perusahaan'],
                                        'status_sampling' => $item['status_sampling'],
                                        'periode' => $item['periode'],
                                        'jadwal' => $item['jadwal'],
                                        'durasi' => $item['durasi'],
                                        'kategori' => $item['kategori'],
                                        'no_order' => $item['no_order'],
                                        'alamat_sampling' => $item['alamat_sampling'],
                                        'konsultan' => $item['konsultan'],
                                        'info_pendukung' => $item['info_pendukung'],
                                        'jadwal_jam_mulai' => $item['jadwal_jam_mulai'],
                                        'jadwal_jam_selesai' => $item['jadwal_jam_selesai'],
                                        'info_sampling' => $item['info_sampling'],
                                        'is_revisi' => $item['is_revisi'],
                                        'email_pic_sampling' => $item['email_pic_sampling'],
                                        'nama_pic_sampling' => $item['nama_pic_sampling'],
                                        'parameter' => $item['parameter'],
                                        'no_sample' => $item['no_sample'],
                                        'kategori_2' => $item['kategori_2'],
                                        'keterangan_1' => $item['keterangan_1'],
                                    ],
                                    'samplers' => [],
                                ];
                            }

                            // Hindari duplicate sampler
                            if (!in_array($item['sampler'], $groupedData[$key]['samplers'])) {
                                $groupedData[$key]['samplers'][] = $item['sampler'];
                            }
                        }

                        // dd($groupedData);

                        // Buat final result: 1 data per sampler
                        $finalResult = [];

                        foreach ($groupedData as $group) {
                            foreach ($group['samplers'] as $sampler) {
                                $finalResult[] = array_merge($group['base_data'], [
                                    'sampler' => $sampler
                                ]);
                            }
                        }

                        $finalResult = array_values($finalResult);

                        // Ambil semua no_order dari hasil akhir
                        $orderNos = array_column($finalResult, 'no_order');

                        // Ambil data catatan, informasi teknis, dan tanda_tangan_bas dari tabel PersiapanSampelHeader berdasarkan no_order

                        // Add detail_bas_documents to each item
                        foreach ($finalResult as &$item) {
                            $persiapanHeaders = PersiapanSampelHeader::where('no_order', $item['no_order'])->where('is_active', true)->where('tanggal_sampling', $item['jadwal'])->orderBy('id', 'desc')->first();
                            // dd($persiapanHeaders);
                            if (isset($persiapanHeaders)) {
                                $header = $persiapanHeaders;
                                // dd($item);
                                if ($header->detail_bas_documents) {
                                    $item['detail_bas_documents'] = json_decode($header->detail_bas_documents, true);

                                    // Iterasi untuk setiap dokumen
                                    foreach ($item['detail_bas_documents'] as $docIndex => $document) {
                                        if (isset($document['tanda_tangan']) && is_array($document['tanda_tangan'])) {
                                            foreach ($document['tanda_tangan'] as $key => $ttd) {
                                                // Lakukan pengecekan apakah data sudah berupa data URI (data:image/png;base64,...)
                                                if (strpos($ttd['tanda_tangan'], 'data:') === 0) {
                                                    $item['detail_bas_documents'][$docIndex]['tanda_tangan'][$key]['tanda_tangan_lama'] = $ttd['tanda_tangan'];
                                                } else {
                                                    $sign = $this->decodeImageToBase64($ttd['tanda_tangan']);
                                                    if ($sign->status != 'error') {
                                                        $item['detail_bas_documents'][$docIndex]['tanda_tangan'][$key]['tanda_tangan_lama'] = $ttd['tanda_tangan'];
                                                        $item['detail_bas_documents'][$docIndex]['tanda_tangan'][$key]['tanda_tangan'] = $sign->base64;
                                                    } else {
                                                        $item['detail_bas_documents'][$docIndex]['tanda_tangan'][$key]['tanda_tangan_lama'] = $ttd['tanda_tangan'];
                                                    }
                                                }
                                            }
                                        }
                                    }
                                } else {
                                    $item['detail_bas_documents'] = [];

                                    if ($header->catatan || $header->informasi_teknis || $header->tanda_tangan_bas || $header->waktu_mulai || $header->waktu_selesai) {
                                        $document = [
                                            'tanda_tangan' => [],
                                            'filename' => $header->filename_bas ?? '',
                                            'catatan' => $header->catatan ?? '',
                                            'informasi_teknis' => $header->informasi_teknis ?? '',
                                            'waktu_mulai' => $header->waktu_mulai ?? '',
                                            'waktu_selesai' => $header->waktu_selesai ?? '',
                                            'no_sampel' => []
                                        ];

                                        if ($header->tanda_tangan_bas) {
                                            $ttd_bas = json_decode($header->tanda_tangan_bas, true) ?? [];
                                            $signatures = [];

                                            foreach ($ttd_bas as $ttd) {
                                                $sign = $this->decodeImageToBase64($ttd['tanda_tangan']);
                                                if ($sign->status != 'error') {
                                                    $signatures[] = [
                                                        'nama' => $ttd['nama'],
                                                        'role' => $ttd['role'],
                                                        'tanda_tangan' => $sign->base64,
                                                        'tanda_tangan_lama' => $ttd['tanda_tangan']
                                                    ];
                                                }
                                            }

                                            $document['tanda_tangan'] = $signatures;
                                        }

                                        $item['detail_bas_documents'][] = $document;
                                    }
                                }

                                $item['catatan'] = $header->catatan ?? '';
                                $item['informasi_teknis'] = $header->informasi_teknis ?? '';
                                $item['waktu_mulai'] = $header->waktu_mulai ?? '';
                                $item['waktu_selesai'] = $header->waktu_selesai ?? '';

                                if ($header->tanda_tangan_bas) {
                                    $ttd_bas = json_decode($header->tanda_tangan_bas, true) ?? [];
                                    $signature = array_map(function ($ttd) {
                                        $sign = $this->decodeImageToBase64($ttd['tanda_tangan']);
                                        if ($sign->status == 'error') {
                                            return null;
                                        }

                                        return [
                                            'nama' => $ttd['nama'],
                                            'role' => $ttd['role'],
                                            'tanda_tangan' => $sign->base64,
                                            'tanda_tangan_lama' => $ttd['tanda_tangan']
                                        ];
                                    }, $ttd_bas);
                                    $signature = array_filter($signature, function ($item) {
                                        return $item !== null;
                                    });
                                    $item['tanda_tangan_bas'] = $signature;
                                } else {
                                    $item['tanda_tangan_bas'] = [];
                                }
                            } else {
                                $item['detail_bas_documents'] = [];
                                $item['catatan'] = '';
                                $item['informasi_teknis'] = '';
                                $item['waktu_mulai'] = '';
                                $item['waktu_selesai'] = '';
                                $item['tanda_tangan_bas'] = [];
                            }
                        }
                        unset($item);
                        if ($isProgrammer) {
                            $filteredResult = $finalResult;
                        } else {
                            $filteredResult = array_filter($finalResult, function ($item) {
                                return isset($item['sampler']) && $item['sampler'] == $this->karyawan;
                            });
                        }

                        // Reindex array setelah filter jika diperlukan
                        $filteredResult = array_values($filteredResult);

                        // Jika tidak ada hasil yang sesuai, bisa mengembalikan pesan atau melakukan tindakan lain
                        if (count($filteredResult) === 0) {
                            return response()->json([
                                'message' => 'Data tidak ditemukan untuk sampler yang sesuai dengan karyawan.'
                            ], 200);
                        }

                        // filter tanggal sampling sesuai durasi jadwal
                        $today = Carbon::today();
                        $filtered = [];

                        foreach ($filteredResult as $item) {
                            $jadwal = Carbon::parse($item['jadwal']);
                            $durasi = (int) $item['durasi'];

                            if ($durasi <= 1) { // sesaat ato 8jam
                                if ($jadwal->isSameDay($today))
                                    $filtered[] = $item;
                            } else {
                                $endDate = $jadwal->copy()->addDays($durasi - 1);
                                if ($today->between($jadwal, $endDate))
                                    $filtered[] = $item;
                            }
                        }

                        $orderD = OrderDetail::where('no_order', $request->no_order)
                            ->where('is_active', true)
                            ->where('tanggal_sampling', $request->tanggal_sampling)
                            ->get()
                            ->map(function ($item) {
                                return (object) $item->toArray(); // ubah ke stdClass
                            });

                        if (!$orderD->isEmpty()) {
                            $detail_sampling_sampel = [];

                            foreach ($orderD as $key => $item) {
                                $item->no_sample = $item->no_sampel;
                                if ($item->kategori_2 === "1-Air") {
                                    $exists = DataLapanganAir::where('no_sampel', $item->no_sample)->exists();
                                    $detail_sampling_sampel[$key]['status'] = $exists ? 'selesai' : 'belum selesai';
                                    $detail_sampling_sampel[$key]['no_sampel'] = $item->no_sample;
                                    $detail_sampling_sampel[$key]['kategori_3'] = $item->kategori_3;
                                    $detail_sampling_sampel[$key]['keterangan_1'] = $item->keterangan_1;
                                    $detail_sampling_sampel[$key]['parameter'] = $item->parameter;

                                    $dataSampelBelumSelesai = SampelTidakSelesai::where('no_sampel', $item->no_sample)->first();
                                    $detail_sampling_sampel[$key]['status_sampel'] = (bool) $dataSampelBelumSelesai;
                                } else {
                                    $detail_sampling_sampel[$key]['status'] = $this->getStatusSampling($item);
                                    $detail_sampling_sampel[$key]['no_sampel'] = $item->no_sample;
                                    $detail_sampling_sampel[$key]['kategori_3'] = $item->kategori_3;
                                    $detail_sampling_sampel[$key]['keterangan_1'] = $item->keterangan_1;
                                    $detail_sampling_sampel[$key]['parameter'] = $item->parameter;

                                    $dataSampelBelumSelesai = SampelTidakSelesai::where('no_sampel', $item->no_sample)->first();
                                    $detail_sampling_sampel[$key]['status_sampel'] = (bool) $dataSampelBelumSelesai;
                                }
                            }
                            // dd($detail_sampling_sampel);

                            // Gabungkan detail_sampling_sampel ke filteredResult
                            foreach ($filteredResult as $key => $value) {
                                $kategoriItems = explode(',', $value['kategori']);

                                $matchedDetails = [];

                                foreach ($kategoriItems as $item) {
                                    $parts = explode('-', $item);
                                    $nomor = trim(end($parts));

                                    $katNoOrder = $value['no_order'] . '/' . $nomor;

                                    foreach ($detail_sampling_sampel as $detail) {
                                        if ($detail['no_sampel'] === $katNoOrder) {
                                            $matchedDetails[] = $detail;
                                            break;
                                        }
                                    }
                                }
                                $filteredResult[$key]['detail_sampling_sampel'] = $matchedDetails;
                            }
                        }
                        return response()->json($filteredResult, 200);
                        return DataTables::of($filteredResult)->make(true);
                    } catch (\Exception $ex) {
                        dd($ex);
                        return response()->json([
                            'message' => $ex->getMessage(),
                            'line' => $ex->getLine(),
                        ], 500);
                    }
                case 'decode':
                    $decrypt = $this->makeDecrypt($request->decrypt);
                    return response()->json($decrypt);
                case 'chekregen':
                    $db = OrderDetail::where('no_sampel', $request->no_sampel)
                        ->where('is_active', 1)->first();
                    if ($db != null) {

                        $raw = json_decode($db->parameter, true);

                        $parameter = array_map(function ($item) {
                            $parts = explode(';', $item);
                            return $parts[1] ?? null;
                        }, $raw);
                        $chekRegen = HargaParameter::whereIn('nama_parameter', $parameter)->get(['nama_parameter', 'regen', 'nama_kategori']);
                        return response()->json(["data" => $chekRegen], 200);
                    }
                case 'cs_render':
                    $orderDetail = OrderDetail::where('tanggal_sampling', $request->tanggal_sampling)
                        ->where('no_order', $request->no_order)
                        ->where('is_active', 1)
                        ->select('no_quotation', 'no_sampel', 'tanggal_sampling', 'file_koding_sampel', 'parameter', 'kategori_2', 'kategori_3', 'konsultan', 'no_order', 'keterangan_1', 'nama_perusahaan')
                        ->get();
                    $noSampel = $orderDetail->pluck('no_sampel')->unique();
                    $pSDetailMap = PersiapanSampelDetail::whereIn('no_sampel', $noSampel)
                        ->select('id_persiapan_sampel_header', 'no_sampel', 'parameters') // Hanya ambil kolom yg perlu
                        ->get()
                        ->keyBy('no_sampel');
                    $idPsh = null;
                    foreach ($orderDetail as $item) {
                        $jumlahBotol = 0;
                        $jumlahLabel = 0;
                        // Cek apakah 'no_sampel' ada di map kita (lookup O(1) - sangat cepat)
                        if (isset($pSDetailMap[$item->no_sampel])) {

                            $psd = $pSDetailMap[$item->no_sampel]; // Langsung ambil data, tanpa loop
                            $idPsh = $psd->id_persiapan_sampel_header;
                            $parameters = json_decode($psd->parameters);

                            if (is_array($parameters) || is_object($parameters)) {
                                foreach ($parameters as $category) {
                                    foreach ($category as $key => $values) {
                                        if (is_object($values) && isset($values->disiapkan)) {
                                            $disiapkan = (int) $values->disiapkan;
                                            $jumlahBotol += $disiapkan;
                                            $jumlahLabel += ($disiapkan * 2);
                                        }
                                    }
                                }
                            }
                        }

                        $item->jumlah_botol = $jumlahBotol;
                        $item->jumlah_label = $jumlahLabel;
                        $item->status_c1 = $this->checkLengthData($item->kategori_2, $item->kategori_3, json_decode($item->parameter), $item->no_sampel);
                    }
                    $psHeader = PersiapanSampelHeader::where('id', $idPsh)->where('is_active', 1)->first();
                    $ttd = json_decode($psHeader->detail_cs_documents, true);

                    $noDocument = explode('/', $psHeader->no_document);
                    $noDocument[1] = 'CS';
                    $noDocument = implode('/', $noDocument);

                    $qr_img = '';
                    $qr = QrDocument::where('id_document', $psHeader->id)
                        ->where('type_document', 'coding_sample')
                        ->whereJsonContains('data->no_document', $noDocument)
                        ->first();
                    if ($qr) {
                        $qr_data = json_decode($qr->data, true);
                        if (isset($qr_data['no_document']) && $qr_data['no_document'] == $noDocument) {
                            $qr_img = '<img src="' . public_path() . '/qr_documents/' . $qr->file . '.svg" width="50px" height="50px"><br>' . $qr->kode_qr;
                        }
                    }

                    $signatureData = (object) [
                        'ttd_sampler' => $ttd[0]['ttd_sampler_cs'],
                        'ttd_pic'     => $ttd[0]['ttd_pic_cs'],
                        'nama_pic'    => $ttd[0]['nama_pic_cs'],
                        'nama_sampler' => $ttd[0]['nama_sampler_cs'],
                    ];

                    try {
                        $pdf = new Mpdf([
                            'mode' => 'utf-8',
                            'format' => 'A4',
                            'margin_header' => 3,
                            'margin_bottom' => 3,
                            'margin_footer' => 3,
                            'setAutoTopMargin' => 'stretch',
                            'setAutoBottomMargin' => 'stretch',
                            'orientation' => 'P'
                        ]);

                        $konsultan = '';
                        if ($orderDetail->first()->konsultan)
                            $konsultan = ' (' . $orderDetail->first()->konsultan . ')';
                        $micro_time_float = microtime(true);
                        $microtime_unique = str_replace('.', '_', (string) $micro_time_float);
                        $base_filename = 'RE_DOC_CS_' . $orderDetail->first()->no_order;
                        $filename = $base_filename . '_' . $microtime_unique . '.pdf';

                        $pdf->setFooter([
                            'odd' => [
                                'C' => [
                                    'content' => 'Hal {PAGENO} dari {nbpg}',
                                    'font-size' => 6,
                                    'font-style' => 'I',
                                    'font-family' => 'serif',
                                    'color' => '#606060'
                                ],
                                'R' => [
                                    'content' => 'Note : Dokumen ini diterbitkan otomatis oleh sistem <br> {DATE YmdGi}',
                                    'font-size' => 5,
                                    'font-style' => 'I',
                                    'font-family' => 'serif',
                                    'color' => '#000000'
                                ],
                                'L' => [
                                    'content' => '' . $qr_img . '',
                                    'font-size' => 4,
                                    'font-style' => 'I',
                                    'font-family' => 'serif',
                                    'color' => '#000000'
                                ],
                                'line' => -1,
                            ]
                        ]);

                        $pdf->WriteHTML('
                            <!DOCTYPE html>
                                <html>
                                    <head>
                                        <style>
                                            .custom1 { font-size: 12px; font-weight: bold; }
                                            .custom2 { font-size: 15px; font-weight: bold; text-align: center; padding: 5px; }
                                            .custom3 { font-size: 12px; font-weight: bold; text-align: center; border: 1px solid #000000; padding: 5px;}
                                            .custom4 { font-size: 12px; font-weight: bold; border: 1px solid #000000;padding: 5px;}
                                            .custom5 { font-size: 10px; border: 1px solid #000000; padding: 5px;}
                                            .custom6 { font-size: 10px; font-weight: bold; text-align: center; border: 1px solid #000000; padding: 5px;}
                                        </style>
                                    </head>
                                    <body>
                                    <table width="100%" style="border-collapse: collapse; font-family: Arial, Helvetica, sans-serif;">
                                        <tr>
                                            <td class="custom1" width="200">PT INTI SURYA LABORATORIUM</td>
                                            <td class="custom2" width="320">CODING SAMPLE</br><p style="text-align: center; font-size: x-small;">' . $noDocument . '</p></td>
                                            <td class="custom3">' . Carbon::parse($orderDetail->first()->tanggal_sampling)->translatedFormat('d F Y') . '</td>
                                        </tr>
                                        <tr><td colspan="3" style="padding: 2px;"></td></tr>
                                        <tr>
                                            <td class="custom4">
                                                <table width="100%">
                                                    <tr><td style="font-size: 9px;">NO QUOTE :</td></tr>
                                                    <tr><td style="text-align: center;">' . $orderDetail->first()->no_quotation . '</td></tr>
                                                </table>
                                            </td>
                                            <td width="120" class="custom4" style="text-align: center;">' . $orderDetail->first()->nama_perusahaan . $konsultan . '</td>
                                            <td class="custom3">' . $orderDetail->first()->no_order . '</td>
                                        </tr>
                                        <tr><td colspan="3" style="padding: 2px;"></td></tr>
                                    </table>
                        ');

                        $pdf->defaultheaderline = 0;
                        $pdf->SetHeader('
                                    <table width="100%" style="border-collapse: collapse; font-family: Arial, Helvetica, sans-serif;">
                                        <tr>
                                            <td class="custom1" width="200">PT INTI SURYA LABORATORIUM</td>
                                            <td class="custom2" width="320">CODING SAMPLING</td>
                                            <td class="custom3">' . Carbon::parse($orderDetail->first()->tanggal_sampling)->translatedFormat('d F Y') . '</td>
                                        </tr>
                                        <tr><td colspan="3" style="padding: 2px;"></td></tr>
                                        <tr>
                                            <td class="custom4">
                                                <table width="100%">
                                                    <tr><td style="font-size: 9px;">NO QUOTE :</td></tr>
                                                    <tr><td style="text-align: center;">' . $orderDetail->first()->no_quotation . '</td></tr>
                                                </table>
                                            </td>
                                            <td width="120" class="custom4">' . $orderDetail->first()->nama_perusahaan . $konsultan . '</td>
                                            <td class="custom3">' . $orderDetail->first()->no_order . '</td>
                                        </tr>

                                        <tr><td colspan="3" style="padding: 2px;"></td></tr>
                                    </table>
                        ');

                        $pdf->WriteHTML('
                                    <table width="100%" style="border-collapse: collapse; font-family: Arial, Helvetica, sans-serif;">
                                        <tr>
                                            <th class="custom6" width="90">CS</th>
                                            <th class="custom6" width="70">KATEGORI</th>
                                            <th class="custom6">DESKRIPSI</th>
                                            <th class="custom6" width="128">BARCODE</th>
                                            <th class="custom6" width="28">CS</t>
                                            <th class="custom6" width="28">C-1</th>
                                            <th class="custom6" width="28">C-2</t>
                                            <th class="custom6" width="28">C-3</th>
                                        </tr>
                        ');

                        foreach ($orderDetail as $item) {

                            $pdf->WriteHTML('
                                        <tr>
                                            <td class="custom5" width="90">' . $item->no_sampel . '</td>
                                            <td class="custom5" width="70">' . explode("-", $item->kategori_3)[1] . '</td>
                                            <td class="custom5" height="60">' . $item->keterangan_1 . '</td>
                                            <td class="custom5" width="128"><img src="' . public_path() . '/barcode/sample/' . $item->file_koding_sampel . '" style="height: 30px; width:180px;"></td>
                                            <td class="custom5" width="28">' . $item->jumlah_botol . '</td>
                                            <td class="custom5" width="28" style="text-align: center;">' . ($item->status_c1 == 1 ? '✔' : '') . '</td>
                                            <td class="custom5" width="28"></td>
                                            <td class="custom5" width="28"></td>
                                        </tr>
                            ');
                        }
                        $sign_sampler = $this->decodeImageToBase64($signatureData->ttd_sampler);
                        $sign_pic = null;
                        if ($signatureData->ttd_pic != null) $sign_pic = $this->decodeImageToBase64($signatureData->ttd_pic);
                        if ($sign_sampler->status === 'error' || $sign_pic && $sign_pic->status === 'error') {
                            return response()->json([
                                'message' => $sign_pic->message ?? $sign_sampler->message
                            ], 400);
                        }
                        $ttd_sampler = $signatureData->ttd_sampler && $sign_sampler->status !== 'error' ? '<img src="' . $sign_sampler->base64 . '" style="height: 60px; max-width: 150px;">' : '';
                        $ttd_pic = $signatureData->ttd_pic && $sign_pic->status !== 'error' ? '<img src="' . $sign_pic->base64 . '" style="height: 60px; max-width: 150px;">' : '';

                        $pdf->WriteHTML('</table>'); // Tutup table sebelumnya

                        // Buat table baru untuk signature
                        $signatureTable = '
                        <table class="table" width="100%" style="border: none; margin-top: 20px;">
                            <tr>
                                <td style="border: none; width: 30%; text-align: center; height: 80px;">' . $ttd_sampler . '</td>
                                <td style="border: none; width: 20%; text-align: center; height: 80px;"></td>
                                <td style="border: none; width: 20%; text-align: center; height: 80px;"></td>
                                <td style="border: none; width: 30%; text-align: center; height: 80px;">' . $ttd_pic . '</td>
                            </tr>
                            <tr>
                                <td style="border: none; width: 30%; text-align: center;"><strong>' . strtoupper($signatureData->nama_sampler) . '</strong></td>
                                <td style="border: none; width: 20%; text-align: center;"></td>
                                <td style="border: none; width: 20%; text-align: center;"></td>
                                <td style="border: none; width: 30%; text-align: center;"><strong>' . strtoupper($signatureData->nama_pic) . '</strong></td>
                            </tr>
                            <tr>
                                <td style="border: none; width: 30%; text-align: center;"><strong>Sampler</strong></td>
                                <td style="border: none; width: 20%; text-align: center;"></td>
                                <td style="border: none; width: 20%; text-align: center;"></td>
                                <td style="border: none; width: 30%; text-align: center;"><strong>Penanggung Jawab</strong></td>
                            </tr>
                        </table>';

                        $pdf->WriteHTML($signatureTable);

                        // Tutup HTML document
                        $pdf->WriteHTML('</body></html>');
                        $dir = public_path("cs");

                        if (!file_exists($dir)) {
                            mkdir($dir, 0755, true);
                        }
                        $pdf->Output(public_path() . '/dokumen/cs/' . $filename, 'F');
                        return response()->json(['status' => false, 'data' => $filename], 200);
                    } catch (\Exception $ex) {
                        return response()->json([
                            'message' => $ex->getMessage(),
                            'line' => $ex->getLine(),
                            'file' => $ex->getFile(),
                        ], 500);
                    }

                case 'sni_ergonomi':
                    DB::beginTransaction();

                    try {

                        $datas = DataLapanganErgonomi::where('method', 8)
                            ->whereIn('no_sampel', $request->no_sampel)
                            ->get();

                        foreach ($datas as $data) {
                            $pengukuran = json_decode($data->pengukuran, true) ?? [];

                            // ===============================
                            // CONFIG DURASI
                            // ===============================
                            $durasiConfig = [
                                // ===== ATAS =====
                                'Leher' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 2,
                                ],
                                'Rotasi Lengan' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 2,
                                ],
                                'Gerakan Lengan Sedang' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 2,
                                ],
                                'Kuliat Tertekan' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 2,
                                ],
                                'Getaran Lokal' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 2,
                                ],

                                'Bahu' => [
                                    '0-25%'  => 1,
                                    '25-50%' => 2,
                                    '50-100%' => 3,
                                ],
                                'Pergelangan Tangan' => [
                                    '0-25%'  => 1,
                                    '25-50%' => 2,
                                    '50-100%' => 3,
                                ],
                                'Gerakan Lengan Intensif' => [
                                    '0-25%'  => 1,
                                    '25-50%' => 2,
                                    '50-100%' => 3,
                                ],
                                'Memencet atau Menjepit' => [
                                    '0-25%'  => 1,
                                    '25-50%' => 2,
                                    '50-100%' => 3,
                                ],
                                'Menggunakan Telapak Tangan' => [
                                    '0-25%'  => 1,
                                    '25-50%' => 2,
                                    '50-100%' => 3,
                                ],

                                'Mengetik Berselang' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 0,
                                    '50-100%' => 1,
                                ],
                                'Temperatur' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 0,
                                    '50-100%' => 1,
                                ],
                                'Pencahayaan' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 0,
                                    '50-100%' => 1,
                                ],

                                'Penggenggam Kuat' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 3,
                                ],
                                'Mengetik Intensif' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 3,
                                ],

                                // ===== BAWAH =====
                                'Tubuh Membungkuk 20°-45°' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 2,
                                ],
                                'Tubuh Menekuk 30°' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 2,
                                ],
                                'Gerakan Paha' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 2,
                                ],
                                'Pergelangan Kaki' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 2,
                                ],
                                'Aktivitas Pergelangan Kaki' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 2,
                                ],
                                'Duduk Tanpa Sandaran' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 2,
                                ],
                                'Tubuh Tertekan Benda' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 2,
                                ],
                                'Getaran Seluruh Tubuh' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 2,
                                ],
                                'Beban Sedang' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 1,
                                    '50-100%' => 2,
                                ],
                                'Beban Berat' => [
                                    '0-25%'  => 1,
                                    '25-50%' => 2,
                                    '50-100%' => 3,
                                ],

                                'Tubuh Membungkuk >45°' => [
                                    '0-25%'  => 1,
                                    '25-50%' => 2,
                                    '50-100%' => 3,
                                ],
                                'Tubuh Pemuntiran Torso' => [
                                    '0-25%'  => 1,
                                    '25-50%' => 2,
                                    '50-100%' => 3,
                                ],
                                'Posisi Berlutut' => [
                                    '0-25%'  => 1,
                                    '25-50%' => 2,
                                    '50-100%' => 3,
                                ],
                                'Lutut Untuk Memukul' => [
                                    '0-25%'  => 1,
                                    '25-50%' => 2,
                                    '50-100%' => 3,
                                ],

                                'Duduk Tanpa Pijakan' => [
                                    '0-25%'  => 0,
                                    '25-50%' => 0,
                                    '50-100%' => 1,
                                ],
                            ];

                            // ===============================
                            // AMAN TARIK DATA
                            // ===============================
                            $atas  = (isset($pengukuran['Tubuh_Bagian_Atas'])  && is_array($pengukuran['Tubuh_Bagian_Atas']))
                                ? $pengukuran['Tubuh_Bagian_Atas']  : [];

                            $bawah = (isset($pengukuran['Tubuh_Bagian_Bawah']) && is_array($pengukuran['Tubuh_Bagian_Bawah']))
                                ? $pengukuran['Tubuh_Bagian_Bawah'] : [];

                            $manualHandling = $pengukuran['Manual_Handling'] ?? 'Tidak';

                            // ===============================
                            // MANUAL HANDLING
                            // ===============================
                            $totalPoin1 = 0;
                            $totalPoin2 = 0;

                            if (is_array($manualHandling)) {

                                if (
                                    isset($manualHandling['Posisi Angkat Beban']) &&
                                    isset($manualHandling['Estimasi Berat Benda'])
                                ) {
                                    $totalPoin1 = $this->hitungRisiko(
                                        $manualHandling['Posisi Angkat Beban'],
                                        $manualHandling['Estimasi Berat Benda']
                                    );
                                }

                                if (isset($manualHandling['Faktor Resiko']) && is_array($manualHandling['Faktor Resiko'])) {
                                    foreach ($manualHandling['Faktor Resiko'] as $faktor) {
                                        if (is_array($faktor)) {
                                            foreach ($faktor as $nilai) {
                                                if ($nilai !== 'Tidak') {
                                                    $skor = intval(explode('-', $nilai)[0] ?? 0);
                                                    $totalPoin2 += $skor;
                                                }
                                            }
                                        }
                                        // elseif ($faktor !== 'Tidak') {
                                        //     $skor = intval(explode('-', $faktor)[0] ?? 0);
                                        //     $totalPoin2 += $skor;
                                        // }
                                    }
                                }
                                $manualHandling['Total Poin 1'] = $totalPoin1;
                                $manualHandling['Faktor Resiko']['Total Poin 2'] = $totalPoin2;
                                $manualHandling['Total Poin Akhir'] = $totalPoin1 + $totalPoin2;
                            }

                            // ===============================
                            // HITUNG + PERBAIKI
                            // ===============================
                            $hasilAtas  = $this->hitungDurasiDanPerbaiki($atas, $durasiConfig, $data->no_sampel);
                            $hasilBawah = $this->hitungDurasiDanPerbaiki($bawah, $durasiConfig, $data->no_sampel);
                            $jumlahSkorPostur = $hasilAtas['total'] + $hasilBawah['total'];

                            // ===============================
                            // SIMPAN ULANG
                            // ===============================
                            $pengukuran['Tubuh_Bagian_Atas']   = $hasilAtas['data'];
                            $pengukuran['Tubuh_Bagian_Bawah'] = $hasilBawah['data'];
                            $pengukuran['Jumlah_Skor_Postur'] = $jumlahSkorPostur;
                            $pengukuran['Manual_Handling']   = $manualHandling;

                            $data->updated_at = Carbon::now()->format('Y-m-d H:i:s');
                            $data->pengukuran = json_encode($pengukuran, JSON_UNESCAPED_UNICODE);
                            $data->save();
                        }
                        DB::commit();  // semua sukses baru dikunci ke DB

                        return response()->json(['message' => 'Proses selesai'], 200);
                    } catch (\Throwable $e) {

                        DB::rollBack();  // SEMUA perubahan dibatalkan

                        return response()->json([
                            'status' => false,
                            'message' => 'Terjadi error, semua data dibatalkan',
                            'error' => $e->getMessage(),
                            'line' => $e->getLine()
                        ], 500);
                    }
                case 'tracing_datalapangan':
                    $models = [
                        DataLapanganCahaya::class,
                        DataLapanganDebuPersonal::class,
                        DataLapanganDirectLain::class,
                        DataLapanganEmisiCerobong::class,
                        DataLapanganEmisiKendaraan::class,
                        DataLapanganEmisiOrder::class,
                        DataLapanganGetaran::class,
                        DataLapanganGetaranPersonal::class,
                        DataLapanganIklimDingin::class,
                        DataLapanganIklimPanas::class,
                        DataLapanganIsokinetikBeratMolekul::class,
                        DataLapanganIsokinetikKadarAir::class,
                        DataLapanganIsokinetikPenentuanKecepatanLinier::class,
                        DataLapanganKebisingan::class,
                        DataLapanganKebisinganBySoundMeter::class,
                        DataLapanganKebisinganPersonal::class,
                        DataLapanganKecerahan::class,
                        DataLapanganLapisanMinyak::class,
                        DataLapanganMedanLM::class,
                        DataLapanganMicrobiologi::class,
                        DataLapanganPartikulatMeter::class,
                        DataLapanganPsikologi::class,
                        DataLapanganSampah::class,
                        DataLapanganSenyawaVolatile::class,
                        DataLapanganSinarUV::class,
                        DataLapanganSwab::class,
                        DataLimbah::class,
                        DetailFlowMeter::class,
                        DetailLingkunganHidup::class,
                        DetailLingkunganKerja::class,
                        DetailMicrobiologi::class,
                        DetailSenyawaVolatile::class,
                        DetailSoundMeter::class
                    ];
                    $noSampelCari = $request->input('no_sampel');

                    // ===== 1. Tracing Data Lapangan (existing logic) =====
                    $results = [];
                    foreach ($models as $modelClass) {
                        $dataFound = $modelClass::where('no_sampel', $noSampelCari)->get();
                        if ($dataFound->isNotEmpty()) {
                            foreach ($dataFound as $item) {
                                $namaModel = class_basename($modelClass);
                                $parameterValue = $item->parameter ?? '-';
                                $results[] = [
                                    'no_sampel' => $item->no_sampel,
                                    'parameter' => $parameterValue,
                                    'nama_model' => $namaModel,
                                ];
                            }
                        }
                    }

                    // ===== 2. Cek apakah parameter sudah terdaftar di RequiredParameters =====
                    $sample = OrderDetail::where('no_sampel', $noSampelCari)->first();

                    $registrationCheck = [];
                    if ($sample && $sample->parameter) {
                        $parametersRaw = json_decode($sample->parameter);

                        // Ambil ICP template (sekali saja)
                        $templateIcp = \App\Models\TemplateStp::where('name', 'icp')
                            ->where('category_id', 4)
                            ->first();

                        $icpParameters = [];
                        if ($templateIcp && $templateIcp->param) {
                            $icpParameters = json_decode($templateIcp->param, true) ?? [];
                        }

                        // Ambil RequiredParameters sesuai kategori_2 sample
                        $requiredParameters = \App\Models\RequiredParameters::all()->map(function ($item) {
                            return [
                                'parameter'     => $item->parameter,
                                'requiredCount' => $item->required_count,
                                'category'      => $item->category,
                                'model'         => $item->model,
                                'model2'        => $item->model2,
                            ];
                        });

                        $filteredRequired = collect($requiredParameters)
                            ->where('category', $sample->kategori_2);

                        $registered = [];
                        $unregistered = [];

                        // Buat lookup dari $results yang sudah di-trace (group by parameter -> count)
                        $resultsCollection = collect($results);

                        if (is_array($parametersRaw)) {
                            foreach ($parametersRaw as $item) {
                                $parameterName = explode(";", $item)[1] ?? null;
                                if (!$parameterName) continue;

                                $matched = $filteredRequired
                                    ->where('parameter', $parameterName)
                                    ->first();

                                if ($matched) {
                                    // Hitung actual_count: jumlah data di model yang sesuai untuk no_sampel ini
                                    $actualCount = 0;
                                    $modelClass = $matched['model'];
                                    $model2Class = $matched['model2'] ?? null;

                                    if ($modelClass) {
                                        try {
                                            $actualCount += $modelClass::where('no_sampel', $noSampelCari)
                                                ->where('parameter', $parameterName)
                                                ->count();
                                        } catch (\Exception $e) {
                                            // model mungkin tidak punya kolom parameter
                                        }
                                    }

                                    if ($model2Class) {
                                        try {
                                            $actualCount += $model2Class::where('no_sampel', $noSampelCari)
                                                ->where('parameter', $parameterName)
                                                ->count();
                                        } catch (\Exception $e) {
                                            // model2 mungkin tidak punya kolom parameter
                                        }
                                    }

                                    $requiredCount = (int) ($matched['requiredCount'] ?? 1);
                                    $isComplete = $actualCount >= $requiredCount;

                                    $registered[] = [
                                        'parameter'      => $parameterName,
                                        'category'       => $matched['category'],
                                        'model'          => $matched['model'] ? class_basename($matched['model']) : '-',
                                        'required_count' => $requiredCount,
                                        'actual_count'   => $actualCount,
                                        'status'         => 'TERDAFTAR',
                                        'completion'     => $isComplete ? 'SELESAI' : 'BELUM SELESAI',
                                    ];
                                } else {
                                    $unregistered[] = [
                                        'parameter'   => $parameterName,
                                        'kategori_2'  => $sample->kategori_2,
                                        'status'      => 'BELUM TERDAFTAR',
                                        'completion'  => 'TIDAK DIKETAHUI',
                                    ];
                                }
                            }
                        }

                        $totalSelesai = collect($registered)->where('completion', 'SELESAI')->count();
                        $totalBelumSelesai = collect($registered)->where('completion', 'BELUM SELESAI')->count();

                        $registrationCheck = [
                            'no_sampel'             => $noSampelCari,
                            'kategori_2'            => $sample->kategori_2,
                            'total_parameter'       => count($registered) + count($unregistered),
                            'total_terdaftar'       => count($registered),
                            'total_belum_terdaftar' => count($unregistered),
                            'total_selesai'         => $totalSelesai,
                            'total_belum_selesai'   => $totalBelumSelesai,
                            'registered'            => $registered,
                            'unregistered'          => $unregistered,
                        ];
                    }

                    return response()->json([
                        'total_found_data_lapangan' => count($results),
                        'data_lapangan'             => $results,
                        'parameter_registration'    => $registrationCheck,
                    ]);

                // ====================================================================
                // CASE: debug-status-sampling
                // Replika logika BasOnlineController::getStatusSampling + verifyStatus
                // Input: no_sampel (string)
                // Output: detail per-parameter, step-by-step debugging
                // ====================================================================
                case 'debug-status-sampling':
                    $noSampel = $request->input('no_sampel');
                    if (!$noSampel) {
                        return response()->json(['error' => 'no_sampel wajib diisi'], 422);
                    }

                    $sample = OrderDetail::where('no_sampel', $noSampel)->first();
                    if (!$sample) {
                        return response()->json(['error' => "Sample {$noSampel} tidak ditemukan di OrderDetail"], 404);
                    }

                    $debugResult = [];
                    $debugResult['no_sampel'] = $noSampel;
                    $debugResult['kategori_2'] = $sample->kategori_2;

                    try {
                        $parametersRaw = json_decode($sample->parameter);
                        $debugResult['total_raw_parameters'] = is_array($parametersRaw) ? count($parametersRaw) : 0;

                        // 1. Template ICP (sama persis seperti BasOnline)
                        $templateIcp = \App\Models\TemplateStp::where('name', 'icp')
                            ->where('category_id', 4)
                            ->first();

                        $icpParameters = [];
                        if ($templateIcp && $templateIcp->param) {
                            $icpParameters = json_decode($templateIcp->param, true) ?? [];
                        }

                        // 2. Required Parameters dari DB (sama persis seperti BasOnline getRequiredParameters)
                        $allRequiredParams = \App\Models\RequiredParameters::all()->map(function ($item) {
                            return [
                                'parameter'     => $item->parameter,
                                'requiredCount' => $item->required_count,
                                'category'      => $item->category,
                                'model'         => $item->model,
                                'model2'        => $item->model2,
                                'model3'        => $item->model3 ?? null,
                            ];
                        });

                        $filteredRequired = collect($allRequiredParams)
                            ->where('category', $sample->kategori_2);

                        // 3. Matching parameters (sama persis seperti array_reduce di BasOnline)
                        $parameters = [];
                        $matchDebug = [];

                        if (is_array($parametersRaw)) {
                            foreach ($parametersRaw as $item) {
                                $parameterName = explode(";", $item)[1] ?? null;
                                if (!$parameterName) continue;

                                $matched = $filteredRequired
                                    ->where('parameter', $parameterName)
                                    ->first();

                                if ($matched === null) {
                                    $matchDebug[] = [
                                        'parameter' => $parameterName,
                                        'step' => 'MATCH',
                                        'result' => 'TIDAK DITEMUKAN di RequiredParameters',
                                        'note' => "Parameter '{$parameterName}' dengan category '{$sample->kategori_2}' tidak ada di DB required_parameters",
                                    ];
                                    // Di BasOnline ini akan throw Exception!
                                    continue;
                                }

                                $parameters[] = $matched;
                                $matchDebug[] = [
                                    'parameter' => $parameterName,
                                    'step' => 'MATCH',
                                    'result' => 'DITEMUKAN',
                                    'model' => $matched['model'],
                                    'model2' => $matched['model2'],
                                    'requiredCount' => $matched['requiredCount'],
                                ];
                            }
                        }

                        $debugResult['matching_debug'] = $matchDebug;

                        // 4. Filter: buang yang null atau tanpa model (kecuali Padatan)
                        $parametersFiltered = array_filter($parameters, function ($param) {
                            if ($param == null) return false;
                            if ($param['category'] == '6-Padatan') return is_array($param);
                            return is_array($param) && isset($param['model']);
                        });

                        $debugResult['total_after_filter'] = count($parametersFiltered);

                        // 5. Loop per parameter: replika persis BasOnline getStatusSampling
                        $parameterBypass = ['Gelombang Elektro', 'N-Propil Asetat (SC)', 'Xylene secara personil sampling (SC)'];
                        $status = 'selesai';
                        $parameterDetails = [];

                        $environmentModels = [
                            DetailLingkunganHidup::class,
                            DetailLingkunganKerja::class,
                            DetailMicrobiologi::class,
                        ];

                        $modelsWithParameter = [
                            DetailLingkunganHidup::class,
                            DetailSenyawaVolatile::class,
                            DetailMicrobiologi::class,
                            DataLapanganDirectLain::class,
                        ];

                        if (!empty($parametersFiltered)) {
                            foreach ($parametersFiltered as $parameter) {
                                $paramName = $parameter['parameter'];
                                $detail = [
                                    'parameter' => $paramName,
                                    'category' => $parameter['category'],
                                    'model' => $parameter['model'],
                                    'model2' => $parameter['model2'] ?? null,
                                    'model3' => $parameter['model3'] ?? null,
                                    'requiredCount' => $parameter['requiredCount'],
                                    'bypassed' => false,
                                    'bypass_reason' => null,
                                    'verify_path' => null,
                                    'verify_detail' => [],
                                    'verified' => null,
                                    'final_status' => null,
                                ];

                                // --- BYPASS CHECKS (sama persis) ---
                                if ($parameter['category'] == '6-Padatan') {
                                    $detail['bypassed'] = true;
                                    $detail['bypass_reason'] = 'Kategori 6-Padatan → di-skip';
                                    $detail['final_status'] = 'BYPASS';
                                    $parameterDetails[] = $detail;
                                    continue;
                                }

                                if (in_array($paramName, $parameterBypass)) {
                                    $detail['bypassed'] = true;
                                    $detail['bypass_reason'] = "Parameter '{$paramName}' ada di parameterBypass list";
                                    $detail['final_status'] = 'BYPASS';
                                    $parameterDetails[] = $detail;
                                    continue;
                                }

                                

                                // --- ICP BYPASS (sama persis) ---
                                if (in_array($paramName, $icpParameters)) {
                                    if (!preg_match('/(jam|\d+j)/i', $paramName)) {
                                        $detail['bypassed'] = true;
                                        $detail['bypass_reason'] = "ICP Template bypass: '{$paramName}' tidak mengandung 'jam' atau digit+j";
                                        $detail['final_status'] = 'BYPASS';
                                        $parameterDetails[] = $detail;
                                        continue;
                                    }
                                    $detail['verify_detail'][] = "ICP tapi mengandung 'jam', tetap di-verify";
                                }

                                // --- VERIFY STATUS (replika verifyStatus dari BasOnline) ---
                                $model = $parameter['model'];
                                $model2 = $parameter['model2'] ?? null;
                                $model3 = $parameter['model3'] ?? null;
                                $requiredCount = (int) ($parameter['requiredCount'] ?? 1);

                                // --- HARDCODE KHUSUS LINGKUNGAN KERJA & PARTIKULAT METER ---
                                $isLingkunganKerja = false;
                                if (isset($sample) && isset($sample->kategori_3) && stripos($sample->kategori_3, 'Lingkungan Kerja') !== false) {
                                    $isLingkunganKerja = true;
                                }

                                if ($isLingkunganKerja && in_array($paramName, ['PM 10 (24 Jam)', 'PM 2.5 (24 Jam)'])) {
                                    $requiredCount = 4;
                                    $detail['verify_detail'][] = "Hardcode requiredCount = 4 khusus untuk sampel dengan kategori Lingkungan Kerja";
                                }

                                if (empty($model)) {
                                    $detail['verify_path'] = 'EMPTY_MODEL';
                                    $detail['verified'] = false;
                                    $detail['verify_detail'][] = 'model kosong → return null → BELUM SELESAI';
                                    $detail['final_status'] = 'BELUM SELESAI';
                                    $status = 'belum selesai';
                                    $parameterDetails[] = $detail;
                                    break;
                                }

                                // Cek apakah environment model
                                $isEnvironment = in_array($model, $environmentModels, true);
                                $detail['verify_detail'][] = "model='{$model}', isEnvironmentModel=" . ($isEnvironment ? 'true' : 'false');
                                $detail['verify_detail'][] = "strict_match_check: in_array('{$model}', ['" . implode("','", $environmentModels) . "'], true) = " . ($isEnvironment ? 'TRUE' : 'FALSE');

                                if ($isEnvironment) {
                                    // --- handleEnvironmentModel ---
                                    $detail['verify_path'] = 'ENVIRONMENT_MODEL';

                                    $hasPMParameter = in_array($paramName, ['PM 10 (24 Jam)', 'PM 2.5 (24 Jam)', 'PM 10 (8 Jam)', 'PM 2.5 (8 Jam)', 'Kelembaban', 'Suhu'], true);
                                    if (!$hasPMParameter) {
                                        $model3 = null;
                                    }

                                    if ($model3 === null || $model3 === 'App\Models\DetailMicrobiologi') {
                                        // --- handleTemperatureHumidity ---
                                        $detail['verify_detail'][] = "Path: handleTemperatureHumidity (model3=" . ($model3 ?? 'null') . ")";

                                        if (in_array($paramName, ['Suhu', 'Kelembaban', 'Laju Ventilasi', 'Laju Ventilasi (8 Jam)'], true)) {
                                            // Mapping nama kolom
                                            if ($paramName === 'Kelembaban') {
                                                $searchColumn = 'Kelembapan';
                                            } elseif ($paramName === 'Laju Ventilasi' || $paramName === 'Laju Ventilasi (8 Jam)') {
                                                $searchColumn = 'laju_ventilasi';
                                            } else {
                                                $searchColumn = $paramName;
                                            }

                                            $detail['verify_detail'][] = "Cari via whereNotNull('{$searchColumn}')";

                                            $foundAny = false;

                                            if ($paramName === 'Laju Ventilasi' || $paramName === 'Laju Ventilasi (8 Jam)') {
                                                if ($model == DetailLingkunganKerja::class) {
                                                    $c = $model::where('no_sampel', $noSampel)->whereNotNull($searchColumn)->count();
                                                    $detail['verify_detail'][] = "LajuVentilasi: model({$model})::whereNotNull('{$searchColumn}') count={$c}";
                                                    if ($c > 0) $foundAny = true;
                                                }
                                                if (!$foundAny && $model2 == DetailLingkunganKerja::class) {
                                                    $c = $model2::where('no_sampel', $noSampel)->whereNotNull($searchColumn)->count();
                                                    $detail['verify_detail'][] = "LajuVentilasi: model2({$model2})::whereNotNull('{$searchColumn}') count={$c}";
                                                    if ($c > 0) $foundAny = true;
                                                }
                                            } else {
                                                // Suhu / Kelembaban
                                                $c1 = $model::where('no_sampel', $noSampel)->whereNotNull($searchColumn)->count();
                                                $detail['verify_detail'][] = "model({$model})::whereNotNull('{$searchColumn}') count={$c1}";
                                                if ($c1 > 0) $foundAny = true;

                                                if (!$foundAny && $model2) {
                                                    $c2 = $model2::where('no_sampel', $noSampel)->whereNotNull($searchColumn)->count();
                                                    $detail['verify_detail'][] = "model2({$model2})::whereNotNull('{$searchColumn}') count={$c2}";
                                                    if ($c2 > 0) $foundAny = true;
                                                }

                                                if (!$foundAny && $model3) {
                                                    $c3 = $model3::where('no_sampel', $noSampel)->whereNotNull($searchColumn)->count();
                                                    $detail['verify_detail'][] = "model3({$model3})::whereNotNull('{$searchColumn}') count={$c3}";
                                                    if ($c3 > 0) $foundAny = true;
                                                }
                                            }

                                            $detail['verified'] = $foundAny;
                                            $detail['final_status'] = $foundAny ? 'SELESAI' : 'BELUM SELESAI';

                                        } else {
                                            // Default: where('parameter', $paramName) + count >= requiredCount
                                            $count1 = $model::where('no_sampel', $noSampel)->where('parameter', $paramName)->count();
                                            $detail['verify_detail'][] = "Default env: model({$model})::where('parameter','{$paramName}') count={$count1}, required={$requiredCount}";

                                            if ($count1 >= $requiredCount) {
                                                $detail['verified'] = true;
                                                $detail['final_status'] = 'SELESAI';
                                            } else if ($model2) {
                                                $count2 = $model2::where('no_sampel', $noSampel)->where('parameter', $paramName)->count();
                                                $detail['verify_detail'][] = "Default env: model2({$model2})::where('parameter','{$paramName}') count={$count2}, required={$requiredCount}";

                                                if ($count2 >= $requiredCount) {
                                                    $detail['verified'] = true;
                                                    $detail['final_status'] = 'SELESAI';
                                                } else {
                                                    $detail['verified'] = false;
                                                    $detail['final_status'] = 'BELUM SELESAI';
                                                }
                                            } else {
                                                $detail['verified'] = false;
                                                $detail['final_status'] = 'BELUM SELESAI';
                                            }
                                        }
                                    } else {
                                        // --- handlePMParameters ---
                                        $detail['verify_detail'][] = "Path: handlePMParameters (model3={$model3})";

                                        $count1 = $model::where('no_sampel', $noSampel)->where('parameter', $paramName)->count();
                                        $detail['verify_detail'][] = "PM: model({$model}) count={$count1}, required={$requiredCount}";

                                        if ($count1 >= $requiredCount) {
                                            $detail['verified'] = true;
                                            $detail['final_status'] = 'SELESAI';
                                        } else if ($model2) {
                                            $count2 = $model2::where('no_sampel', $noSampel)->where('parameter', $paramName)->count();
                                            $detail['verify_detail'][] = "PM: model2({$model2}) count={$count2}, required={$requiredCount}";

                                            if ($count2 >= $requiredCount) {
                                                $detail['verified'] = true;
                                                $detail['final_status'] = 'SELESAI';
                                            } else {
                                                $count3 = $model3::where('no_sampel', $noSampel)->where('parameter', $paramName)->count();
                                                $detail['verify_detail'][] = "PM: model3({$model3}) count={$count3}, required={$requiredCount}";

                                                $detail['verified'] = $count3 >= $requiredCount;
                                                $detail['final_status'] = $count3 >= $requiredCount ? 'SELESAI' : 'BELUM SELESAI';
                                            }
                                        } else {
                                            $count3 = $model3::where('no_sampel', $noSampel)->where('parameter', $paramName)->count();
                                            $detail['verify_detail'][] = "PM: model3({$model3}) count={$count3}, required={$requiredCount}";

                                            $detail['verified'] = $count3 >= $requiredCount;
                                            $detail['final_status'] = $count3 >= $requiredCount ? 'SELESAI' : 'BELUM SELESAI';
                                        }
                                    }

                                } else {
                                    // --- NON-ENVIRONMENT (verifyStatus default path) ---
                                    $detail['verify_path'] = 'NON_ENVIRONMENT';

                                    $query = $model::where('no_sampel', $noSampel);
                                    $addedParamFilter = false;

                                    if (in_array($model, $modelsWithParameter, true) && $paramName !== null) {
                                        $query->where('parameter', $paramName);
                                        $addedParamFilter = true;
                                    }

                                    $count = $query->count();
                                    $detail['verify_detail'][] = "NonEnv: model({$model}), paramFilter=" . ($addedParamFilter ? 'YES' : 'NO') . ", count={$count}, required={$requiredCount}";

                                    if ($count >= $requiredCount) {
                                        $detail['verified'] = true;
                                        $detail['final_status'] = 'SELESAI';
                                    } else {
                                        $detail['verified'] = false;
                                        $detail['final_status'] = 'BELUM SELESAI';
                                    }
                                }

                                $parameterDetails[] = $detail;

                                if (!$detail['verified'] && $detail['final_status'] === 'BELUM SELESAI') {
                                    $status = 'belum selesai';
                                    // Di BasOnline ada break di sini, tapi kita LANJUTKAN supaya lihat semua
                                    // break;
                                }
                            }
                        } else {
                            $status = 'belum selesai';
                        }

                        $totalSelesai = collect($parameterDetails)->where('final_status', 'SELESAI')->count();
                        $totalBelum = collect($parameterDetails)->where('final_status', 'BELUM SELESAI')->count();
                        $totalBypass = collect($parameterDetails)->where('final_status', 'BYPASS')->count();

                        // Juga hitung versi TestingController (jumlahkan model+model2)
                        $testingComparison = [];
                        foreach ($parametersFiltered as $parameter) {
                            $paramName = $parameter['parameter'];
                            $modelClass = $parameter['model'];
                            $model2Class = $parameter['model2'] ?? null;
                            $requiredCount = (int) ($parameter['requiredCount'] ?? 1);

                            $actualCount = 0;
                            if ($modelClass) {
                                try {
                                    $actualCount += $modelClass::where('no_sampel', $noSampel)
                                        ->where('parameter', $paramName)->count();
                                } catch (\Exception $e) {}
                            }
                            if ($model2Class) {
                                try {
                                    $actualCount += $model2Class::where('no_sampel', $noSampel)
                                        ->where('parameter', $paramName)->count();
                                } catch (\Exception $e) {}
                            }

                            $testingComparison[] = [
                                'parameter' => $paramName,
                                'actual_count_combined' => $actualCount,
                                'required_count' => $requiredCount,
                                'testing_status' => $actualCount >= $requiredCount ? 'SELESAI' : 'BELUM SELESAI',
                            ];
                        }

                        $debugResult['final_status_basonline_logic'] = $status;
                        $debugResult['summary'] = [
                            'total_parameter_dicek' => count($parameterDetails),
                            'total_selesai' => $totalSelesai,
                            'total_belum_selesai' => $totalBelum,
                            'total_bypass' => $totalBypass,
                        ];
                        $debugResult['parameter_details_basonline'] = $parameterDetails;
                        $debugResult['parameter_details_testing_logic'] = $testingComparison;

                        // Highlight perbedaan
                        $differences = [];
                        foreach ($parameterDetails as $basDetail) {
                            if ($basDetail['final_status'] === 'BYPASS') continue;
                            $testMatch = collect($testingComparison)->where('parameter', $basDetail['parameter'])->first();
                            if ($testMatch && $basDetail['final_status'] !== $testMatch['testing_status']) {
                                $differences[] = [
                                    'parameter' => $basDetail['parameter'],
                                    'basonline_status' => $basDetail['final_status'],
                                    'testing_status' => $testMatch['testing_status'],
                                    'reason' => 'Logika berbeda → cek verify_detail di parameter_details_basonline',
                                ];
                            }
                        }
                        $debugResult['differences'] = $differences;

                    } catch (\Exception $e) {
                        $debugResult['error'] = $e->getMessage();
                        $debugResult['error_line'] = $e->getLine();
                    }

                    return response()->json($debugResult);

                case 'missing-qrcode':
                    try {
                        // 1. Input Array
                        $listSamples = $request->input('no_sampel', []);

                        if (empty($listSamples) || !is_array($listSamples)) {
                            throw new \Exception("Input 'samples' harus array.");
                        }

                        // 2. Setup MPDF
                        $pdf = new Mpdf([
                            'mode' => 'utf-8',
                            'format' => [50, 15],
                            'margin_left' => 1,
                            'margin_right' => 1,
                            'margin_top' => 0.5,
                            'margin_header' => 0,
                            'margin_bottom' => 0,
                            'margin_footer' => 0,
                        ]);

                        $filename = 'MISSING_QR_' . time() . '.pdf';

                        // --- CSS untuk membuat kotak rounded (Sticker Style) ---
                        $style = '';

                        $pdf->WriteHTML($style . '<body><table width="100%" class="main-table">');

                        $counter = 0;

                        foreach ($listSamples as $noSampel) {

                            $orderDetail = OrderDetail::where('no_sampel', $noSampel)->first();
                            if (!$orderDetail) continue;

                            $qrImageFile = $this->generateQRCoding($noSampel);
                            $pathQR = '/qrcode/sample/';

                            // Decode JSON Persiapan
                            $listPersiapan = json_decode($orderDetail->persiapan, true);
                            if (empty($listPersiapan)) {
                                $listPersiapan = [['type_botol' => 'SAMPEL']];
                            }

                            foreach ($listPersiapan as $item) {

                                $labelParameter = $item['type_botol'] ?? $item['parameter'];

                                // Buka baris baru jika counter genap
                                if ($counter % 2 == 0) {
                                    $pdf->WriteHTML("<tr>");
                                }
                                // $padding = ($counter % 2 == 0) ? '2% 40% 0% 0%' : '2% 0% 0% 0%';
                                $styleContainer = ($counter % 2 == 0)
                                    ? 'padding: 10px 20px 10px 10px;'  // Kolom Kiri
                                    : 'padding: 10px 10px 10px 20px;'; // Kolom Kanan

                                // Render SATU KOTAK STIKER
                                // Kita gunakan <div> dengan border-radius di dalam <td>
                                // $pdf->WriteHTML('
                                //     <th style="padding: ' . $styleContainer . ';">
                                //         <table width="100%">
                                //             <tr>
                                //                 <td style="text-align: left; width: 40%; padding-left: 10px;">
                                //                 <img src="' . public_path() . $pathQR . $qrImageFile . '" style="width: 25mm;"> </td>
                                //                 <td style="text-align: center !important;">' . $labelParameter . '</td>
                                //             </tr>
                                //             <tr>
                                //                 <td colspan="2" style="font-size: 12px; text-align: left; padding-left: 10px; padding-top: 5px;">
                                //                     ' . $noSampel . '
                                //                 </td>
                                //             </tr>
                                //         </table>
                                //     </th>
                                // ');
                                $pdf->WriteHTML('
                                    <th style="' . $styleContainer . '"> 
                                            <table width="100%">
                                            <tr>
                                                <td style="text-align: left; width: 40%; padding-left: 10px;">
                                                    <img src="' . public_path() . $pathQR . $qrImageFile . '" style="width: 25mm;"> </td>
                                                <td style="text-align: center !important; vertical-align: middle;">
                                                    <span style="font-size: 14px; font-weight: bold;">' . $labelParameter . '</span>
                                                </td>
                                            </tr>
                                            <tr>
                                                <td colspan="2" style="font-size: 12px; text-align: left; padding-left: 10px; padding-top: 5px;">
                                                    ' . $noSampel . '
                                                </td>
                                            </tr>
                                        </table>
                                    </th>
                                ');

                                // Tutup baris jika counter ganjil
                                if ($counter % 2 == 1) {
                                    $pdf->WriteHTML("</tr>");
                                }

                                $counter++;
                            }
                        }

                        // Tutup row jika ganjil (sisa 1 kolom kosong)
                        if ($counter % 2 != 0) {
                            $pdf->WriteHTML('<td style="width: 50%;"></td></tr>');
                        }

                        $pdf->WriteHTML('</table></body>');

                        // Output File
                        $dir = public_path("cs");
                        if (!file_exists($dir)) mkdir($dir, 0755, true);
                        $pdf->Output(public_path() . '/cs/' . $filename, 'I');

                        return response()->json([
                            'status' => true,
                            'data' => $filename
                        ], 200);
                    } catch (\Exception $e) {
                        return response()->json(['status' => false, 'message' => $e->getMessage()], 500);
                    }
                    break;
                case 'missing-label':
                    try {
                        // 1. Input Array dari Request
                        // Contoh: { "samples": ["CS/123/LOGAM", "CS/124/BOD"] }
                        $listSamples = $request->input('no_sampel', []);

                        if (empty($listSamples) || !is_array($listSamples)) {
                            throw new \Exception("Input 'samples' harus array.");
                        }

                        // 2. Setup MPDF (Tetap sesuai settingan awal Anda)
                        $pdf = new Mpdf([
                            'mode' => 'utf-8',
                            'format' => [50, 15],
                            'margin_left' => 1,
                            'margin_right' => 1,
                            'margin_top' => 0.5,
                            'margin_header' => 0,
                            'margin_bottom' => 0,
                            'margin_footer' => 0,
                        ]);

                        $filename = 'MISSING_LABEL_' . time() . '.pdf';

                        $pdf->WriteHTML('
                            <!DOCTYPE html>
                            <html>
                                <head>
                                    <style>
                                        .colom1 { text-align: center; padding-right: 40px; }
                                        .line { border-width: 10; color: black; }
                                    </style>
                                </head>
                                <body>
                        ');

                        $pdf->WriteHTML('<table width="100%">');

                        $counter = 0;

                        // 3. Loop Utama berdasarkan input samples
                        foreach ($listSamples as $noSampel) {

                            // Ambil data OrderDetail berdasarkan no_sampel
                            $orderDetail = OrderDetail::where('no_sampel', $noSampel)->first();

                            if (!$orderDetail) {
                                continue;
                            }

                            // Ambil kolom 'label' dan decode JSON-nya
                            // Asumsi isi kolom label: ["Botol 1", "Botol 2", "Botol 3"]
                            $listLabels = json_decode($orderDetail->parameter, true);

                            if (empty($listLabels) || !is_array($listLabels)) {
                                // Fallback jika kosong, setidaknya print 1 dengan nama default
                                $listLabels = ['SAMPEL'];
                            }

                            // Format Tanggal Sampling
                            $tglSampling = \Carbon\Carbon::parse($orderDetail->tanggal_sampling)->translatedFormat('d F Y');

                            // 4. Loop Label (Print sebanyak jumlah label yang ada)
                            foreach ($listLabels as $labelText) {

                                // Buka baris baru jika counter genap
                                if ($counter % 2 == 0) {
                                    $pdf->WriteHTML("<tr>");
                                }

                                // Padding logic (Ganjil/Genap) - Sesuai kode asli Anda
                                $padding = ($counter % 2 == 0) ? '8% 40% 0% 0%;' : '8% 0% 0% 0%;';

                                // Render HTML Label
                                $pdf->WriteHTML('
                                    <td style="text-align: center; padding: ' . $padding . '">
                                        <span style="font-size: 18px; font-weight: bold;">' . $noSampel . '.</span><br>
                                        <span style="font-size: 14px; font-weight: bold;">' . $text = explode('-', $orderDetail->kategori_3)[1] . '</span><br>
                                        <hr>
                                        <span style="font-size: 16px; font-weight: bold;">' . $tglSampling . '</span>
                                    </td>
                                ');

                                // Tutup baris jika counter ganjil
                                if ($counter % 2 == 1) {
                                    $pdf->WriteHTML("</tr>");
                                }

                                $counter++;
                            }
                        }

                        // Tutup row jika sisa ganjil
                        if ($counter % 2 != 0) {
                            $pdf->WriteHTML('<td></td></tr>');
                        }

                        $pdf->WriteHTML('</table></body></html>');

                        // 5. Output File
                        $dir = public_path("cs");
                        if (!file_exists($dir)) {
                            mkdir($dir, 0755, true);
                        }

                        // Mode 'F' untuk simpan ke file agar bisa direturn nama filenya ke JSON response
                        $pdf->Output(public_path() . '/cs/' . $filename, 'I');

                        return response()->json([
                            'status' => true,
                            'message' => 'Label generated successfully',
                            'data' => $filename
                        ], 200);
                    } catch (\Throwable $th) {
                        return response()->json(['status' => false, 'message' => $th->getMessage()], 500);
                    }
                    break;
                case 'capture data':
                    $log = new SnapshotPersiapanService();
                    $log->SnapShot();
                    return response()->json(["message" => "tercatar di log"], 200);
                case 'compare':
                    $quotationsA = QuotationKontrakD::where('id_request_quotation_kontrak_h', $request->idcompareOld)->get();
                    $quotationsB = QuotationKontrakD::where('id_request_quotation_kontrak_h', $request->idcompareNew)->get();

                    // Merge semua data_pendukung_sampling dari multiple records
                    $oldData = $this->mergeDataPendukung($quotationsA);
                    $newData = $this->mergeDataPendukung($quotationsB);

                    $result = $this->compare($oldData, $newData);

                    return response()->json([
                        'diff_summary' => $result
                    ]);
                case 'getOrderWithSalesIDNull':
                    try {
                        DB::beginTransaction();

                        // 1. Ambil order yang perlu diupdate
                        $orders = OrderHeader::whereNull('sales_id')
                            ->where('is_active', 1)
                            ->get(['id', 'no_document']);

                        if ($orders->isEmpty()) {
                            DB::commit();

                            return response()->json([
                                'message' => 'Tidak ada order yang perlu diupdate'
                            ], 200);
                        }

                        // 2. Ambil daftar no_document
                        $docNumbers = $orders->pluck('no_document');

                        // 3. Ambil mapping sales_id
                        $kontrakMap = QuotationKontrakH::whereIn('no_document', $docNumbers)
                            ->pluck('sales_id', 'no_document');

                        $nonKontrakMap = QuotationNonKontrak::whereIn('no_document', $docNumbers)
                            ->pluck('sales_id', 'no_document');

                        // 4. Proses update
                        $updated = 0;

                        foreach ($orders as $order) {

                            if (str_contains($order->no_document, 'QTC')) {

                                if (isset($kontrakMap[$order->no_document])) {
                                    $order->sales_id = $kontrakMap[$order->no_document];
                                    $order->save();
                                    $updated++;
                                }
                            } else {

                                if (isset($nonKontrakMap[$order->no_document])) {
                                    $order->sales_id = $nonKontrakMap[$order->no_document];
                                    $order->save();
                                    $updated++;
                                }
                            }
                        }

                        DB::commit();

                        return response()->json([
                            'documents_processed' => $docNumbers,
                            'total_diproses' => $orders->count(),
                            'total_berhasil_update' => $updated
                        ], 200);
                    } catch (\Exception $e) {

                        DB::rollBack();

                        return response()->json([
                            'message' => 'Terjadi kesalahan saat update sales_id',
                            'error' => $e->getMessage()
                        ], 500);
                    }
                case 'updateVolumeQuotation':
                case 'generatelink':
                    $generate = new GenerateToken();
                    $getData = QuotationKontrakH::where('no_document', $request->no_document)->first();
                    $resultToken = $generate->save('kontrak', $getData, $this->karyawan, 'quotation');
                    return response()->json(["data" => $resultToken], 200);

                    DB::beginTransaction();

                    try {

                        $startDate = $request->start_date . ' 00:00:00';
                        $endDate   = $request->end_date . ' 23:59:59';

                        $quotations = QuotationNonKontrak::whereBetween('created_at', [
                            $startDate,
                            $endDate
                        ])->get();

                        foreach ($quotations as $quotation) {

                            $data_sampling = [];
                            $dataPendukungSampling = json_decode($quotation->data_pendukung_sampling, true);

                            $isVolumeEmptyExist = array_filter($dataPendukungSampling, function ($item) {
                                return $item['volume'] == 0;
                            });
                            if (!$dataPendukungSampling || empty($isVolumeEmptyExist) || count($isVolumeEmptyExist) == 0) {
                                continue;
                            }

                            foreach ($dataPendukungSampling as $i => $item) {

                                $param = $item['parameter'];
                                $exp = explode("-", $item['kategori_1']);
                                $kategori = $exp[0];
                                $vol = 0;

                                if ($item['volume'] > 0) {
                                    continue;
                                }

                                $parameter = [];

                                foreach ($param as $par) {
                                    $cek_par = Parameter::where('id', explode(';', $par)[0])->first();
                                    if ($cek_par) {
                                        $parameter[] = $cek_par->nama_lab;
                                    }
                                }

                                $volume_db = [];

                                foreach ($parameter as $param_) {

                                    $ambil_data = HargaParameter::where('id_kategori', $kategori)
                                        ->where('nama_parameter', $param_)
                                        ->orderBy('id', 'ASC')
                                        ->get();

                                    $cek_harga_parameter = $ambil_data->first(function ($itemHarga) use ($quotation) {
                                        return explode(' ', $itemHarga->created_at)[0] > $quotation->tgl_penawaran;
                                    }) ?? $ambil_data->first();

                                    $volume_db[] = $cek_harga_parameter->volume ?? 0;
                                }

                                $vol = array_sum($volume_db);

                                $data_sampling[$i] = $item;
                                $data_sampling[$i]['volume'] = $vol;
                            }

                            $quotation->data_pendukung_sampling = json_encode(array_values($data_sampling), JSON_UNESCAPED_UNICODE);
                            $quotation->save();
                        }

                        DB::commit();

                        return response()->json([
                            'status' => true,
                            'message' => 'Volume quotation berhasil dihitung ulang',
                            'total_updated' => $quotations->count(),
                            'start_date' => $request->start_date,
                            'end_date' => $request->end_date
                        ], 200);
                    } catch (\Exception $th) {

                        DB::rollBack();

                        return response()->json([
                            'status' => false,
                            'message' => $th->getMessage(),
                            'file' => $th->getFile(),
                            'line' => $th->getLine()
                        ], 500);
                    }
                default:
                    return response()->json("Menu tidak ditemukanXw", 404);
            }
        } catch (\Throwable $th) {
            //throw $th;
            return response()->json(["message" => $th->getMessage(), "line" => $th->getLine()], 500);
        }
    }

    private function processDetails($quotationHeaders)
    {
        $bulan = [
            'january' => 0,
            'february' => 0,
            'march' => 0,
            'april' => 0,
            'may' => 0,
            'june' => 0,
            'july' => 0,
            'august' => 0,
            'september' => 0,
            'october' => 0,
            'november' => 0,
            'december' => 0,
        ];

        foreach ($quotationHeaders as $value) {
            if (!$value->detail->isEmpty()) {
                foreach ($value->detail as $detail) {
                    $bulanStr = explode('-', $detail->periode_kontrak)[1] ?? null;
                    switch ($bulanStr) {
                        case '01':
                            $bulan['january'] += $detail->total_dpp;
                            break;
                        case '02':
                            $bulan['february'] += $detail->total_dpp;
                            break;
                        case '03':
                            $bulan['march'] += $detail->total_dpp;
                            break;
                        case '04':
                            $bulan['april'] += $detail->total_dpp;
                            break;
                        case '05':
                            $bulan['may'] += $detail->total_dpp;
                            break;
                        case '06':
                            $bulan['june'] += $detail->total_dpp;
                            break;
                        case '07':
                            $bulan['july'] += $detail->total_dpp;
                            break;
                        case '08':
                            $bulan['august'] += $detail->total_dpp;
                            break;
                        case '09':
                            $bulan['september'] += $detail->total_dpp;
                            break;
                        case '10':
                            $bulan['october'] += $detail->total_dpp;
                            break;
                        case '11':
                            $bulan['november'] += $detail->total_dpp;
                            break;
                        case '12':
                            $bulan['december'] += $detail->total_dpp;
                            break;
                    }
                }
            }
        }

        return $bulan;
    }
    /*=== logic compare === */
    // CONTROLLER CODE - Ambil semua records, bukan first()

    // Helper: Merge data_pendukung_sampling dari multiple records
    private function mergeDataPendukung($quotations)
    {
        $merged = [];

        foreach ($quotations as $quotation) {
            $data = is_string($quotation->data_pendukung_sampling)
                ? json_decode($quotation->data_pendukung_sampling, true)
                : $quotation->data_pendukung_sampling;

            if ($data) {
                $merged = array_merge($merged, $data);
            }
        }

        return $merged;
    }

    private function compare($oldDataJson, $newDataJson)
    {
        // 1. Decode JSON menjadi Array (jika masih string)
        $oldRaw = is_string($oldDataJson) ? json_decode($oldDataJson, true) : $oldDataJson;
        $newRaw = is_string($newDataJson) ? json_decode($newDataJson, true) : $newDataJson;

        $oldData = $this->rekeyByPeriod($oldRaw);
        $newData = $this->rekeyByPeriod($newRaw);

        $diffs = [];

        // Gabungkan semua key periode
        $allPeriods = array_unique(array_merge(array_keys($oldData), array_keys($newData)));
        sort($allPeriods);

        foreach ($allPeriods as $period) {
            $oldItem = $oldData[$period] ?? null;
            $newItem = $newData[$period] ?? null;

            // Deteksi Periode BARU (Added)
            if (!$oldItem && $newItem) {
                $diffs[$period] = [
                    'status' => 'ADDED',
                    'data' => $newItem
                ];
                continue;
            }

            // Deteksi Periode DIHAPUS (Removed)
            if ($oldItem && !$newItem) {
                $diffs[$period] = [
                    'status' => 'REMOVED',
                    'data' => $oldItem
                ];
                continue;
            }

            // Bandingkan Detail jika kedua ada
            $changes = $this->compareItemDetails($oldItem, $newItem);

            if (!empty($changes)) {
                $diffs[$period] = [
                    'status' => 'MODIFIED',
                    'changes' => $changes
                ];
            }
        }

        // TAMBAHAN: Summary perubahan jumlah periode
        $periodSummary = [
            'old_period_count' => count($oldData),
            'new_period_count' => count($newData),
            'period_changed' => count($oldData) !== count($newData)
        ];

        return [
            'period_summary' => $periodSummary,
            'details' => $diffs
        ];
    }

    private function rekeyByPeriod($data)
    {
        $result = [];
        if (!$data) return $result;

        foreach ($data as $item) {
            $periode = isset($item['periode_kontrak']) ? trim($item['periode_kontrak']) : null;
            if ($periode) {
                $result[$periode] = $item;
            }
        }
        return $result;
    }

    private function compareItemDetails($old, $new)
    {
        if (!$old || !$new) {
            return ['error' => 'Data tidak valid'];
        }

        $changes = [];

        // Ambil data sampling pertama (index 0)
        $oldSamp = $old['data_sampling'][0] ?? [];
        $newSamp = $new['data_sampling'][0] ?? [];

        // === 1. CEK KATEGORI ===
        $oldKat1 = trim($oldSamp['kategori_1'] ?? '');
        $newKat1 = trim($newSamp['kategori_1'] ?? '');
        $oldKat2 = trim($oldSamp['kategori_2'] ?? '');
        $newKat2 = trim($newSamp['kategori_2'] ?? '');

        if ($oldKat1 !== $newKat1 || $oldKat2 !== $newKat2) {
            $changes['kategori'] = [
                'kategori_1' => [
                    'from' => $oldKat1,
                    'to' => $newKat1,
                    'changed' => $oldKat1 !== $newKat1
                ],
                'kategori_2' => [
                    'from' => $oldKat2,
                    'to' => $newKat2,
                    'changed' => $oldKat2 !== $newKat2
                ]
            ];
        }

        // === 2. CEK REGULASI ===
        $oldReg = array_map('trim', $oldSamp['regulasi'] ?? []);
        $newReg = array_map('trim', $newSamp['regulasi'] ?? []);

        sort($oldReg);
        sort($newReg);

        if ($oldReg !== $newReg) {
            $addedReg = array_values(array_diff($newReg, $oldReg));
            $removedReg = array_values(array_diff($oldReg, $newReg));

            $changes['regulasi'] = [
                'added' => $addedReg,
                'removed' => $removedReg,
                'old_count' => count($oldReg),
                'new_count' => count($newReg),
                'snapshot_old' => $oldReg,
                'snapshot_new' => $newReg
            ];
        }

        // === 3. CEK PARAMETER ===
        $oldParams = array_map('trim', array_values($oldSamp['parameter'] ?? []));
        $newParams = array_map('trim', array_values($newSamp['parameter'] ?? []));

        sort($oldParams);
        sort($newParams);

        if ($oldParams !== $newParams) {
            $addedParams = array_values(array_diff($newParams, $oldParams));
            $removedParams = array_values(array_diff($oldParams, $newParams));

            $changes['parameter'] = [
                'added' => $addedParams,
                'removed' => $removedParams,
                'old_count' => count($oldParams),
                'new_count' => count($newParams),
                'snapshot_old' => $oldParams,
                'snapshot_new' => $newParams
            ];
        }

        // === 4. CEK JUMLAH TITIK ===
        $oldTitik = intval($oldSamp['jumlah_titik'] ?? 0);
        $newTitik = intval($newSamp['jumlah_titik'] ?? 0);

        if ($oldTitik !== $newTitik) {
            $changes['jumlah_titik'] = [
                'from' => $oldTitik,
                'to' => $newTitik,
                'diff' => $newTitik - $oldTitik
            ];
        }

        // === 5. CEK PENAMAAN TITIK ===
        $oldNames = $oldSamp['penamaan_titik'] ?? [];
        $newNames = $newSamp['penamaan_titik'] ?? [];

        // Sort untuk memastikan urutan tidak mempengaruhi
        ksort($oldNames);
        ksort($newNames);

        if (json_encode($oldNames) !== json_encode($newNames)) {
            $changes['penamaan_titik'] = [
                'old' => $oldNames,
                'new' => $newNames,
                'changed_points' => $this->detectChangedPoints($oldNames, $newNames)
            ];
        }

        // === 6. CEK HARGA ===
        $oldHarga = intval($oldSamp['harga_total'] ?? 0);
        $newHarga = intval($newSamp['harga_total'] ?? 0);

        if ($oldHarga !== $newHarga) {
            $changes['harga'] = [
                'from' => $oldHarga,
                'to' => $newHarga,
                'diff' => $newHarga - $oldHarga,
                'diff_percentage' => $oldHarga > 0 ? round((($newHarga - $oldHarga) / $oldHarga) * 100, 2) : 0
            ];
        }

        // === 7. CEK TOTAL PARAMETER ===
        $oldTotal = intval($oldSamp['total_parameter'] ?? 0);
        $newTotal = intval($newSamp['total_parameter'] ?? 0);

        if ($oldTotal !== $newTotal) {
            $changes['total_parameter'] = [
                'from' => $oldTotal,
                'to' => $newTotal,
                'diff' => $newTotal - $oldTotal
            ];
        }

        return $changes;
    }

    private function detectChangedPoints($oldPoints, $newPoints)
    {
        $changed = [];

        // Deteksi titik yang ditambah atau diubah
        foreach ($newPoints as $key => $newPoint) {
            if (!isset($oldPoints[$key])) {
                $changed[] = [
                    'type' => 'added',
                    'key' => $key,
                    'value' => $newPoint
                ];
            } elseif ($oldPoints[$key] !== $newPoint) {
                $changed[] = [
                    'type' => 'modified',
                    'key' => $key,
                    'from' => $oldPoints[$key],
                    'to' => $newPoint
                ];
            }
        }

        // Deteksi titik yang dihapus
        foreach ($oldPoints as $key => $oldPoint) {
            if (!isset($newPoints[$key])) {
                $changed[] = [
                    'type' => 'removed',
                    'key' => $key,
                    'value' => $oldPoint
                ];
            }
        }

        return $changed;
    }
    /* compare close */

    public function bulkRenderInvoice(Request $request)
    {
        if ($request->mode == 'copy') {
            foreach ($request->no_invoice as $item) {
                $render = new RenderInvoiceTitik();
                $render->renderInvoice($item);
            }
        } else {
            foreach ($request->no_invoice as $item) {
                $render = new RenderInvoice();
                $render->renderInvoice($item);
            }
        }
    }

    public function renderDraftAir(Request $request)
    {
        DB::beginTransaction();
        try {
            $header = LhpsAirHeader::where('no_sampel', $request->no_sampel)->where('is_active', true)->first();
            $detail = LhpsAirDetail::where('id_header', $header->id)->get();
            $custom = LhpsAirCustom::where('id_header', $header->id)->get();

            if ($header != null) {
                if ($header->file_qr == null) {
                    $file_qr = new GenerateQrDocumentLhp();
                    $file_qr_path = $file_qr->insert('LHP_AIR', $header, 'Abidah Walfathiyyah');
                    if ($file_qr_path) {
                        $header->file_qr = $file_qr_path;
                        $header->save();
                    }
                }

                $groupedByPage = [];
                if (!empty($custom)) {
                    foreach ($custom->toArray() as $item) {
                        $page = $item['page'];
                        if (!isset($groupedByPage[$page])) {
                            $groupedByPage[$page] = [];
                        }
                        $groupedByPage[$page][] = $item;
                    }
                }

                $fileName = LhpTemplate::setDataDetail($detail)
                    ->setDataHeader($header)
                    ->setDataCustom($groupedByPage)
                    ->whereView('DraftAir')
                    ->render('downloadLHP');

                $header->file_lhp = $fileName;
                $header->save();
                DB::commit();
                return response()->json([
                    'message' => 'Draft lhp air no sampel ' . $request->no_sampel . ' berhasil dirender',
                    'status' => true
                ], 201);
            } else {
                DB::rollBack();
                return response()->json([
                    'message' => 'Draft lhp air no sampel ' . $request->no_sampel . ' tidak ditemukan',
                    'status' => false
                ], 404);
            }
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Error: ' . $e->getMessage() . ', Line: ' . $e->getLine(), ', File: ' => $e->getFile()], 500);
        }
    }

    public function generatePraSampling(Request $request)
    {
        if (str_contains($request->no_document, '/QTC/')) {
            $data = QuotationKontrakH::where('no_document', $request->no_document)->first();
            $type = 'QTC';
        } else if (str_contains($request->no_document, '/QT/')) {
            $data = QuotationNonKontrak::where('no_document', $request->no_document)->first();
            $type = 'QT';
        } else {
            return response()->json(['message' => 'No document tidak valid'], 404);
        }

        $data_lama = null;
        if ($data->data_lama != null)
            $data_lama = json_decode($data->data_lama);
        if ($data_lama != null) {
            if (isset($data_lama->id_order) && $data_lama->id_order != null) {
                $cek_order = OrderHeader::where('id', $data_lama->id_order)->where('is_active', true)->first();
                $no_qt_lama = $cek_order->no_document;
                $no_qt_baru = $data->no_document;
                $id_order = $data_lama->id_order;

                $parse = new GeneratePraSampling;
                $type == 'QT' ? $parse->type('QT') : $parse->type('QTC');
                $parse->where('no_qt_lama', $no_qt_lama);
                $parse->where('no_qt_baru', $no_qt_baru);
                $parse->where('id_order', $id_order);
                $parse->save();
            } else {
                $parse = new GeneratePraSampling;
                $type == 'QT' ? $parse->type('QT') : $parse->type('QTC');
                $parse->where('no_qt_baru', $data->no_document);
                $parse->where('generate', 'new');
                $parse->save();
            }
        } else {
            $parse = new GeneratePraSampling;
            $type == 'QT' ? $parse->type('QT') : $parse->type('QTC');
            $parse->where('no_qt_baru', $data->no_document);
            $parse->where('generate', 'new');
            $parse->save();
        }

        return response()->json(['message' => 'Pra sampling ' . $data->no_document . ' berhasil di generate'], 201);
    }

    public function changeInvoice(Request $request)
    {
        DB::beginTransaction();
        try {
            $kontrak = Invoice::whereHas('quotationKontrak', function ($q) {
                $q->where('flag_status', 'ordered');
            })
                ->where('is_generate', false)
                ->where('is_emailed', false)
                ->update([
                    'is_generate' => true,
                    'is_emailed' => true
                ]);

            $nonKontrak = Invoice::whereHas('quotationNonKontrak', function ($q) {
                $q->where('flag_status', 'ordered');
            })
                ->where('is_generate', false)
                ->where('is_emailed', false)
                ->update([
                    'is_generate' => true,
                    'is_emailed' => true
                ]);

            if ($kontrak && $nonKontrak) {
                DB::commit();
                return response()->json([
                    'message' => 'Success'
                ], 200);
            }
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error : ' . $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'trace' => $e->getTraceAsString()
            ], 500);
        }
    }

    public function changeDataPendukungSamplingNonKontrak(Request $request)
    {
        try {
            $dataList = QuotationNonKontrak::with('orderDetail')
                ->whereNotIn('flag_status', ['void', 'rejected'])
                ->where('is_active', true);

            if ($request->has('no_document')) {
                $dataList = $dataList->whereIn('no_document', $request->no_document);
            }
            $dataList = $dataList->orderByDesc('id')
                ->get();


            $processedCount = 0;
            $errorCount = 0;

            foreach ($dataList as $data) {
                DB::beginTransaction();

                try {
                    $pendukung_sampling = json_decode($data->data_pendukung_sampling, true);

                    if (empty($pendukung_sampling) || !is_array($pendukung_sampling)) {
                        DB::rollBack();
                        continue;
                    }

                    $sortedOrderDetail = null;
                    $hasOrderDetail = $data->orderDetail->isNotEmpty();
                    if ($hasOrderDetail) {
                        $sortedOrderDetail = $data->orderDetail->map(function ($item) {
                            // Sort regulasi
                            if (!empty($item->regulasi)) {
                                $regulasi = json_decode($item->regulasi, true);
                                if (is_array($regulasi)) {
                                    $regulasi = array_values(array_filter($regulasi));
                                    sort($regulasi);
                                    $item->regulasi = json_encode($regulasi, JSON_UNESCAPED_UNICODE);
                                }
                            }

                            // Sort parameter
                            if (!empty($item->parameter)) {
                                $parameter = json_decode($item->parameter, true);
                                if (is_array($parameter)) {
                                    sort($parameter);
                                    $item->parameter = str_replace('\\', '', str_replace(',', ', ', json_encode($parameter, JSON_UNESCAPED_UNICODE)));
                                }
                            }

                            return $item;
                        });
                    } else if (!empty($data->data_lama) && !$hasOrderDetail) {
                        $dataLama = json_decode($data->data_lama);
                        if (isset($dataLama->no_order)) {
                            $orderLama = OrderDetail::where('no_order', $dataLama->no_order)->where('is_active', true)->get();
                            $sortedOrderDetail = $orderLama->map(function ($item) {
                                // Sort regulasi
                                if (!empty($item->regulasi)) {
                                    $regulasi = json_decode($item->regulasi, true);
                                    if (is_array($regulasi)) {
                                        $regulasi = array_values(array_filter($regulasi));
                                        sort($regulasi);
                                        $item->regulasi = json_encode($regulasi, JSON_UNESCAPED_UNICODE);
                                    }
                                }

                                // Sort parameter
                                if (!empty($item->parameter)) {
                                    $parameter = json_decode($item->parameter, true);
                                    if (is_array($parameter)) {
                                        sort($parameter);
                                        $item->parameter = str_replace('\\', '', str_replace(',', ', ', json_encode($parameter, JSON_UNESCAPED_UNICODE)));
                                    }
                                }

                                return $item;
                            });
                        }
                    }

                    $lastSampel = 0;
                    if ($sortedOrderDetail) {
                        // Proses dengan order detail
                        $highestSampel = (int) substr($sortedOrderDetail->max('no_sampel'), -3) ?: 0;
                        $lastSampel = max($lastSampel, $highestSampel);
                        $substract = [];
                        foreach ($pendukung_sampling as &$detail) {

                            if (!isset($detail['kategori_1'], $detail['kategori_2'], $detail['parameter'], $detail['jumlah_titik'])) {
                                continue;
                            }

                            // Sort regulasi dan parameter
                            $regulasi = $detail['regulasi'] ?? [];
                            $parameter = $detail['parameter'] ?? [];

                            if (is_array($regulasi)) {
                                $regulasi = array_values(array_filter($regulasi));
                                sort($regulasi);
                            }

                            if (is_array($parameter)) {
                                $parameter = array_values($parameter);
                                sort($parameter);
                            }

                            $regulasiJson = json_encode($regulasi, JSON_UNESCAPED_UNICODE);
                            $parameterJson = str_replace('\\', '', str_replace(',', ', ', json_encode($parameter, JSON_UNESCAPED_UNICODE)));

                            // Filter order detail
                            // $order_detail = $sortedOrderDetail
                            //     ->whereNotIn('no_sampel', $substract)
                            //     ->where('regulasi', $regulasiJson)
                            //     ->where('kategori_2', $detail['kategori_1'])
                            //     ->where('kategori_3', $detail['kategori_2'])
                            //     ->where('parameter', $parameterJson)
                            //     ->where('is_active', true)
                            //     ->values();

                            // Filter order detail sesuai criteria
                            $order_detail = $sortedOrderDetail
                                ->whereNotIn('no_sampel', $substract)
                                ->where('is_active', true)
                                // ->where('regulasi', $regulasiJson)
                                ->where('kategori_2', $detail['kategori_1'])
                                ->where('kategori_3', $detail['kategori_2'])
                                // ->where('parameter', $parameterJson)
                                ->values();

                            // Filter regulasi
                            $order_detail = $order_detail->filter(function ($item) use ($regulasi) {
                                $item_regulasi = json_decode($item->regulasi, true) ?? [];
                                return count(array_intersect($item_regulasi, $regulasi)) > 0;
                            });

                            // Filter parameter
                            $order_detail = $order_detail->filter(function ($item) use ($parameter) {
                                $item_parameter = json_decode($item->parameter, true) ?? [];
                                return count(array_intersect($item_parameter, $parameter)) > 0;
                            });

                            // Reset key index
                            $order_detail = $order_detail->values();

                            $penamaan_titik = [];
                            $jumlah_titik = (int) $detail['jumlah_titik'];
                            $defaultNaming = is_string($detail['penamaan_titik']) ? $detail['penamaan_titik'] : "";

                            // Penamaan titik sebanyak jumlah titik
                            for ($i = 0; $i < $jumlah_titik; $i++) {
                                $order = $order_detail[$i] ?? null;
                                if ($order && !empty($order->no_sampel)) {
                                    $parts = explode('/', $order->no_sampel);
                                    if (count($parts) >= 2) {
                                        $no_sample = $parts[1];
                                        $keterangan = !empty($order->keterangan_1) ? $order->keterangan_1 : $defaultNaming;
                                        $penamaan_titik[] = (object) [$no_sample => $keterangan];
                                        $substract[] = $order->no_sampel;
                                    }

                                    $lastSampel = max($lastSampel, (int) $parts[1]);
                                } else {
                                    $lastSampel++;
                                    $no_sample = str_pad($lastSampel, 3, '0', STR_PAD_LEFT);
                                    $penamaan_titik[] = (object) [$no_sample => $defaultNaming];
                                }
                            }

                            $detail['penamaan_titik'] = $penamaan_titik;
                        }
                    } else {
                        // Proses tanpa order detail
                        foreach ($pendukung_sampling as &$detail) {
                            if (!isset($detail['jumlah_titik'])) {
                                continue;
                            }

                            $jumlah_titik = (int) $detail['jumlah_titik'];
                            $defaultNaming = is_string($detail['penamaan_titik']) ? $detail['penamaan_titik'] : "";

                            // Penamaan titik sebanyak jumlah titik
                            $penamaan_titik = array_map(function ($i) use ($lastSampel, $defaultNaming) {
                                $no_sample = str_pad(($lastSampel + $i), 3, '0', STR_PAD_LEFT);
                                return (object) [$no_sample => $defaultNaming];
                            }, range(1, $jumlah_titik));

                            $detail['penamaan_titik'] = $penamaan_titik;
                            $lastSampel += $jumlah_titik;
                        }
                    }

                    // Update data
                    $data->data_pendukung_sampling = json_encode($pendukung_sampling, JSON_UNESCAPED_UNICODE);
                    $data->save();

                    DB::commit();
                    $processedCount++;
                } catch (Exception $e) {
                    DB::rollBack();
                    $errorCount++;

                    FacadesLog::error('Error processing document: ' . $data->no_document, [
                        'error' => $e->getMessage(),
                        'line' => $e->getLine(),
                        'file' => $e->getFile()
                    ]);

                    continue;
                }
            }

            return response()->json([
                'message' => 'Proses selesai',
                'processed' => $processedCount,
                'errors' => $errorCount,
                'total' => $dataList->count()
            ], 200);
        } catch (Exception $e) {
            FacadesLog::error('Critical error in changeDataPendukungSamplingNonKontrak: ' . $e->getMessage(), [
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'message' => 'Terjadi kesalahan sistem',
                'error' => app()->environment('local') ? $e->getMessage() : 'Internal Server Error'
            ], 500);
        }
    }

    public function changeDataPendukungSamplingKontrak(Request $request)
    {
        // dd($request->all());
        try {
            $dataList = QuotationKontrakH::with('orderDetail', 'quotationKontrakD')
                ->whereNotIn('flag_status', ['void', 'rejected'])
                ->where('is_active', true);

            if ($request->has('no_document')) {
                $dataList = $dataList->whereIn('no_document', $request->no_document);
            }

            $dataList = $dataList->orderByDesc('id')
                ->get();

            $processedCount = 0;
            $errorCount = 0;

            foreach ($dataList as $data) {
                DB::beginTransaction();
                try {
                    // Cek basic data
                    if (!$data->data_pendukung_sampling || !$data->quotationKontrakD) {
                        DB::rollBack();
                        $errorCount++;
                        continue;
                    }

                    $pendukung_sampling_header = json_decode($data->data_pendukung_sampling, true);
                    if (!$pendukung_sampling_header) {
                        DB::rollBack();
                        $errorCount++;
                        continue;
                    }

                    $detailList = $data->quotationKontrakD;
                    $hasOrderDetail = $data->orderDetail && $data->orderDetail->isNotEmpty();

                    // Order Detail
                    $sortedOrderDetail = null;
                    if ($hasOrderDetail) {
                        $sortedOrderDetail = $data->orderDetail->map(function ($item) {
                            // Sort regulasi
                            if ($item->regulasi) {
                                $regulasi = json_decode($item->regulasi, true);
                                if (is_array($regulasi)) {
                                    $regulasi = array_values(array_filter($regulasi));
                                    sort($regulasi);
                                    $item->regulasi = json_encode($regulasi, JSON_UNESCAPED_UNICODE);
                                }
                            }

                            // Sort parameter
                            if ($item->parameter) {
                                $parameter = json_decode($item->parameter, true);
                                if (is_array($parameter)) {
                                    sort($parameter);
                                    $item->parameter = str_replace('\\', '', str_replace(',', ', ', json_encode($parameter, JSON_UNESCAPED_UNICODE)));
                                }
                            }

                            return $item;
                        });
                    } else if (!empty($data->data_lama) && !$hasOrderDetail) {
                        $dataLama = json_decode($data->data_lama, true);
                        if ($dataLama && isset($dataLama['no_order'])) {
                            $orderLama = OrderDetail::where('no_order', $dataLama['no_order'])->get();
                            if ($orderLama->isNotEmpty()) {
                                $sortedOrderDetail = $orderLama->map(function ($item) {
                                    // Sort regulasi
                                    if ($item->regulasi) {
                                        $regulasi = json_decode($item->regulasi, true);
                                        if (is_array($regulasi)) {
                                            $regulasi = array_values(array_filter($regulasi));
                                            sort($regulasi);
                                            $item->regulasi = json_encode($regulasi, JSON_UNESCAPED_UNICODE);
                                        }
                                    }

                                    // Sort parameter
                                    if ($item->parameter) {
                                        $parameter = json_decode($item->parameter, true);
                                        if (is_array($parameter)) {
                                            sort($parameter);
                                            $item->parameter = str_replace('\\', '', str_replace(',', ', ', json_encode($parameter, JSON_UNESCAPED_UNICODE)));
                                        }
                                    }

                                    return $item;
                                });
                            }
                        }
                    }
                    // dd($detailList);
                    // Proses quotation kontrak detail
                    $lastSampel = 0;
                    foreach ($detailList as $detail) {
                        if (!$detail->data_pendukung_sampling)
                            continue;

                        $pendukung_sampling_detail = json_decode($detail->data_pendukung_sampling, true);
                        if (!$pendukung_sampling_detail)
                            continue;

                        $key = array_key_first($pendukung_sampling_detail);
                        if (!$key || !isset($pendukung_sampling_detail[$key]['data_sampling']))
                            continue;

                        $periode = $pendukung_sampling_detail[$key]['periode_kontrak'];
                        $dataSampling = &$pendukung_sampling_detail[$key]['data_sampling'];

                        if ($sortedOrderDetail && $sortedOrderDetail->isNotEmpty()) {
                            $highestSampel = 0;
                            foreach ($sortedOrderDetail as $order) {
                                if ($order->no_sampel) {
                                    $parts = explode('/', $order->no_sampel);
                                    if (count($parts) >= 2 && is_numeric($parts[1])) {
                                        $highestSampel = max($highestSampel, (int) $parts[1]);
                                    }
                                }
                            }
                            $lastSampel = max($lastSampel, $highestSampel);

                            $substract = [];
                            foreach ($dataSampling as &$detailSampling) {
                                if (
                                    !isset(
                                        $detailSampling['kategori_1'],
                                        $detailSampling['kategori_2'],
                                        $detailSampling['parameter'],
                                        $detailSampling['jumlah_titik']
                                    )
                                ) {
                                    continue;
                                }

                                // Sort regulasi dan parameter
                                $regulasi = $detailSampling['regulasi'] ?? [];
                                $parameter = $detailSampling['parameter'] ?? [];

                                if (is_array($regulasi)) {
                                    $regulasi = array_values(array_filter($regulasi));
                                    sort($regulasi);
                                } else {
                                    $regulasi = [$regulasi];
                                }

                                if (is_array($parameter)) {
                                    $parameter = array_values($parameter);
                                    sort($parameter);
                                } else {
                                    $parameter = [$parameter];
                                }

                                $regulasiJson = json_encode($regulasi, JSON_UNESCAPED_UNICODE);
                                $parameterJson = str_replace('\\', '', str_replace(',', ', ', json_encode($parameter, JSON_UNESCAPED_UNICODE)));

                                // Filter order detail sesuai criteria
                                $order_detail = $sortedOrderDetail
                                    ->whereNotIn('no_sampel', $substract)
                                    ->where('periode', $periode)
                                    ->where('is_active', true)
                                    // ->where('regulasi', $regulasiJson)
                                    ->where('kategori_2', $detailSampling['kategori_1'])
                                    ->where('kategori_3', $detailSampling['kategori_2'])
                                    // ->where('parameter', $parameterJson)
                                    ->values();

                                // Filter regulasi
                                // dump($regulasi);
                                $order_detail = $order_detail->filter(function ($item) use ($regulasi) {
                                    $item_regulasi = json_decode($item->regulasi, true) ?? [];
                                    return count(array_intersect($item_regulasi, $regulasi)) > 0;
                                });

                                // Filter parameter
                                $order_detail = $order_detail->filter(function ($item) use ($parameter) {
                                    $item_parameter = json_decode($item->parameter, true) ?? [];
                                    return count(array_intersect($item_parameter, $parameter)) > 0;
                                });

                                // Reset key index
                                $order_detail = $order_detail->values();

                                $penamaan_titik = [];
                                $jumlah_titik = (int) $detailSampling['jumlah_titik'];
                                $defaultNaming = is_string($detailSampling['penamaan_titik']) ? $detailSampling['penamaan_titik'] : "";

                                // Penamaan titik sebanyak jumlah titik detail
                                for ($i = 0; $i < $jumlah_titik; $i++) {
                                    $order = $order_detail[$i] ?? null;
                                    if ($order && $order->no_sampel) {
                                        $parts = explode('/', $order->no_sampel);
                                        if (count($parts) >= 2 && is_numeric($parts[1])) {
                                            $no_sample = str_pad((int) $parts[1], 3, '0', STR_PAD_LEFT);
                                            $keterangan = $order->keterangan_1 ?: $defaultNaming;
                                            $penamaan_titik[] = (object) [$no_sample => $keterangan];
                                            $substract[] = $order->no_sampel;
                                            $lastSampel = max($lastSampel, (int) $parts[1]);
                                        }
                                    } else {
                                        $lastSampel++;
                                        $no_sample = str_pad($lastSampel, 3, '0', STR_PAD_LEFT);
                                        $penamaan_titik[] = (object) [$no_sample => $defaultNaming];
                                    }
                                }

                                $detailSampling['penamaan_titik'] = $penamaan_titik;
                            }
                        } else {
                            // Proses tanpa order detail
                            foreach ($dataSampling as &$detailSampling) {
                                if (!isset($detailSampling['jumlah_titik']))
                                    continue;

                                $jumlah_titik = (int) $detailSampling['jumlah_titik'];
                                $defaultNaming = is_string($detailSampling['penamaan_titik']) ? $detailSampling['penamaan_titik'] : "";

                                // Penamaan titik sebanyak jumlah titik detail
                                $penamaan_titik = [];
                                for ($j = 0; $j < $jumlah_titik; $j++) {
                                    $lastSampel++;
                                    $no_sample = str_pad($lastSampel, 3, '0', STR_PAD_LEFT);
                                    $penamaan_titik[] = (object) [$no_sample => $defaultNaming];
                                }
                                $detailSampling['penamaan_titik'] = $penamaan_titik;
                            }
                        }
                        // dump($penamaan_titik);
                        // Update data detail
                        $detail->data_pendukung_sampling = json_encode($pendukung_sampling_detail, JSON_UNESCAPED_UNICODE);
                        // dump($detail->data_pendukung_sampling);
                        $detail->save();
                    }

                    // Proses Header
                    foreach ($pendukung_sampling_header as &$header) {
                        if (!isset($header['periode'], $header['jumlah_titik']))
                            continue;

                        $penamaan_sampling_all = [];

                        foreach ($header['periode'] as $periode) {
                            $kontrakDetail = $detailList->where('periode_kontrak', $periode)->first();
                            if (!$kontrakDetail)
                                continue;

                            $data_sampling_detail = json_decode($kontrakDetail->data_pendukung_sampling, true);
                            if (!$data_sampling_detail)
                                continue;

                            $data_sampling_detail = reset($data_sampling_detail)['data_sampling'] ?? [];

                            // Pencarian matched record dengan early break
                            foreach ($data_sampling_detail as $item) {
                                if (
                                    !isset($item['kategori_1'], $item['kategori_2']) ||
                                    !isset($header['kategori_1'], $header['kategori_2'])
                                ) {
                                    continue;
                                }

                                // Normalisasi array
                                $itemRegulasi = $item['regulasi'] ?? [];
                                $itemParameter = $item['parameter'] ?? [];
                                $headerRegulasi = $header['regulasi'] ?? [];
                                $headerParameter = $header['parameter'] ?? [];

                                if (is_array($itemRegulasi)) {
                                    $itemRegulasi = array_values(array_filter($itemRegulasi));
                                    sort($itemRegulasi);
                                }
                                if (is_array($itemParameter))
                                    sort($itemParameter);
                                if (is_array($headerRegulasi)) {
                                    $headerRegulasi = array_values(array_filter($headerRegulasi));
                                    sort($headerRegulasi);
                                }
                                if (is_array($headerParameter))
                                    sort($headerParameter);

                                if (
                                    $item['kategori_1'] === $header['kategori_1'] &&
                                    $item['kategori_2'] === $header['kategori_2'] &&
                                    $itemRegulasi === $headerRegulasi &&
                                    $itemParameter === $headerParameter
                                ) {

                                    $penamaan_sampling_all[] = $item['penamaan_titik'];
                                    break; // Early break
                                }
                            }
                        }

                        // Filter penamaan titik
                        $penamaan_sampling_all = array_filter($penamaan_sampling_all, function ($group) {
                            if (!is_array($group))
                                return false;
                            foreach ($group as $item) {
                                if (is_array($item) || is_object($item)) {
                                    foreach ($item as $value) {
                                        if (!empty($value))
                                            return true;
                                    }
                                }
                            }
                            return false;
                        });

                        // Proses penamaan titik Header
                        if ($penamaan_sampling_all) {
                            $penamaan_sampling = array_map(function ($item) {
                                return array_values($item)[0] ?? "";
                            }, reset($penamaan_sampling_all));
                        } else {
                            $penamaan_sampling = array_fill(0, $header['jumlah_titik'], "");
                        }

                        $header['penamaan_titik'] = $penamaan_sampling;
                    }

                    // Update data utama
                    $data->data_pendukung_sampling = json_encode($pendukung_sampling_header, JSON_UNESCAPED_UNICODE);
                    $data->save();
                    // dd('stop');
                    $processedCount++;
                    DB::commit();
                } catch (Throwable $e) {
                    dd($e);
                    DB::rollBack();
                    $errorCount++;
                    Log::error('Error processing document: ' . $data->no_document, [
                        'error' => $e->getMessage(),
                        'line' => $e->getLine()
                    ]);
                    continue;
                }
            }

            return response()->json([
                'message' => 'Process completed',
                'processed' => $processedCount,
                'errors' => $errorCount,
                'total' => $dataList->count()
            ], 200);
        } catch (Exception $e) {
            Log::error('Critical error in changeDataPendukungSamplingKontrak: ' . $e->getMessage(), [
                'line' => $e->getLine(),
                'file' => $e->getFile()
            ]);

            return response()->json([
                'message' => 'Terjadi kesalahan sistem',
                'error' => app()->environment('local') ? $e->getMessage() : 'Internal Server Error'
            ], 500);
        }
    }

    public function fillPersiapanHeaderSample()
    {
        DB::beginTransaction();
        try {
            $dataList = PersiapanSampelHeader::with('psDetail')
                // ->whereNull('no_sampel')
                // ->whereRaw('CAST(tanggal_sampling AS DATE) < CURDATE()')
                // ->limit(5)
                ->get();

            foreach ($dataList as &$data) {
                if (!empty(json_decode($data->no_sampel, true)))
                    continue;
                $psDetail = $data->psDetail->pluck('no_sampel')->toArray();
                $data->no_sampel = !empty($psDetail) ? json_encode($psDetail, JSON_UNESCAPED_SLASHES) : null;
                $data->save();
            }
            // dd($dataList);
            DB::commit();
            return response()->json([
                'message' => 'Success',
            ], 200);
        } catch (Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error : ' . $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'trace' => $e->getTraceAsString()
            ], 500);
        }
    }

    public function rollbackOrderDetailNonKontrak(Request $request)
    {
        DB::beginTransaction();
        try {
            $dataQuotation = QuotationNonKontrak::where('no_document', $request->no_document)->where('is_active', false)->first();
            $no_order = json_decode($dataQuotation->data_lama)->no_order ?? null;
            // dd($no_order);
            if (!$dataQuotation) {
                return response()->json(['message' => 'Data not found'], 404);
            }

            $dataPendukungSampling = json_decode($dataQuotation->data_pendukung_sampling);
            foreach ($dataPendukungSampling as $dps) {
                foreach ($dps->penamaan_titik as $pt) {
                    $props = get_object_vars($pt);
                    $noUrutSampel = key($props);
                    $namaTitik = $props[$noUrutSampel];
                    $noSampel = "$no_order/$noUrutSampel";

                    $orderDetail = OrderDetail::where('no_sampel', $noSampel)->first();
                    // dd($orderDetail);
                    // UPDATE ORDER DETAIL
                    if ($orderDetail) {
                        // $search_kategori = '%' . \explode('-', $dps->kategori_2)[1] . ' - ' . substr($orderDetail->no_sampel, -3) . '%';
                        // $cek_jadwal = Jadwal::where('no_quotation', $dataQuotation->no_document)
                        //     ->where('is_active', 1)
                        //     ->where('kategori', 'like', $search_kategori)
                        //     ->select('tanggal', 'kategori')
                        //     ->groupBy('tanggal', 'kategori')
                        //     ->first();

                        $orderDetail->keterangan_1 = $namaTitik;
                        $orderDetail->kategori_2 = $dps->kategori_1;
                        $orderDetail->kategori_3 = $dps->kategori_2;
                        $orderDetail->parameter = json_encode($dps->parameter);
                        $orderDetail->regulasi = json_encode($dps->regulasi);
                        $orderDetail->updated_at = Carbon::now()->format('Y-m-d H:i:s');
                        $orderDetail->save();
                    }
                }
            }

            DB::commit();
            return response()->json([
                'message' => 'Success',
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            dd($e);
            return response()->json([
                'message' => 'Error : ' . $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'trace' => $e->getTraceAsString()
            ], 500);
        }
    }

    public function generatePersiapanHeader(Request $request)
    {
        try {
            $periode_awal = Carbon::parse($request->periode_awal); // format dari frontend YYYY-MM
            $periode_akhir = Carbon::parse($request->periode_akhir)->endOfMonth(); // mengambil tanggal terakhir dari bulan terpilih
            // $interval = $periode_awal->diff($periode_akhir);
            // // dd($periode_awal, $periode_akhir, $interval->days);
            // if ($interval->days > 31)
            //     return response()->json(['message' => 'Periode tidak boleh lebih dari 1 bulan'], 403);

            $data = OrderDetail::with([
                'orderHeader:id,tanggal_order,nama_perusahaan,konsultan,no_document,alamat_sampling,nama_pic_order,nama_pic_sampling,no_tlp_pic_sampling,jabatan_pic_sampling,jabatan_pic_order,is_revisi',
                'orderHeader.persiapanHeader',
                'orderHeader.samplingPlan',
                'orderHeader.samplingPlan.jadwal' => function ($q) {
                    $q->select(['id_sampling', 'kategori', 'tanggal', 'durasi', 'jam_mulai', 'jam_selesai', 'id_cabang', DB::raw('GROUP_CONCAT(DISTINCT sampler SEPARATOR ",") AS sampler')])
                        ->where('is_active', true)
                        ->groupBy(['id_sampling', 'kategori', 'tanggal', 'durasi', 'jam_mulai', 'jam_selesai', 'id_cabang']);
                }
            ])
                ->select(['id_order_header', 'no_order', 'kategori_2', 'kategori_3', 'periode', 'tanggal_sampling'])
                ->where('is_active', true)
                // ->where('order_detail.no_order', 'DTPE012501')
                // ->where('order_detail.tanggal_sampling', '2025-08-11')
                ->whereHas('orderHeader', function ($q) {
                    $q->where('is_revisi', false);
                })
                ->whereBetween('tanggal_sampling', [
                    $periode_awal->format('Y-m-01'),
                    $periode_akhir->format('Y-m-t')
                ])
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('persiapan_sampel_header')
                        ->whereColumn('persiapan_sampel_header.no_order', 'order_detail.no_order')
                        ->whereColumn('persiapan_sampel_header.tanggal_sampling', 'order_detail.tanggal_sampling')
                        ->where('persiapan_sampel_header.is_active', true);
                })
                ->groupBy(['id_order_header', 'no_order', 'kategori_2', 'kategori_3', 'periode', 'tanggal_sampling']);

            $data = $data->get()->toArray();

            $formattedData = array_reduce($data, function ($carry, $item) {

                if (empty($item['order_header']) || empty($item['order_header']['sampling']))
                    return $carry;

                $samplingPlan = $item['order_header']['sampling'];
                $periode = $item['periode'] ?? '';

                $targetPlan = $periode ?
                    current(array_filter(
                        $samplingPlan,
                        fn($plan) =>
                        isset($plan['periode_kontrak']) && $plan['periode_kontrak'] == $periode
                    )) :

                    current($samplingPlan);

                if (!$targetPlan)
                    return $carry;

                $jadwal = $targetPlan['jadwal'] ?? [];
                $results = [];

                foreach ($jadwal as $schedule) {
                    if ($schedule['tanggal'] == $item['tanggal_sampling']) {
                        $results[] = [
                            'nomor_quotation' => $item['order_header']['no_document'] ?? '',
                            'nama_perusahaan' => $item['order_header']['nama_perusahaan'] ?? '',
                            'status_sampling' => $item['kategori_1'] ?? '',
                            'periode' => $periode,
                            'jadwal' => $schedule['tanggal'],
                            'jadwal_jam_mulai' => $schedule['jam_mulai'],
                            'jadwal_jam_selesai' => $schedule['jam_selesai'],
                            'kategori' => implode(',', json_decode($schedule['kategori'], true) ?? []),
                            'sampler' => $schedule['sampler'] ?? '',
                            'no_order' => $item['no_order'] ?? '',
                            'alamat_sampling' => $item['order_header']['alamat_sampling'] ?? '',
                            'konsultan' => $item['order_header']['konsultan'] ?? '',
                            'info_pendukung' => json_encode([
                                'nama_pic_order' => $item['order_header']['nama_pic_order'],
                                'nama_pic_sampling' => $item['order_header']['nama_pic_sampling'],
                                'no_tlp_pic_sampling' => $item['order_header']['no_tlp_pic_sampling'],
                                'jabatan_pic_sampling' => $item['order_header']['jabatan_pic_sampling'],
                                'jabatan_pic_order' => $item['order_header']['jabatan_pic_order']
                            ]),
                            'info_sampling' => json_encode([
                                'id_request' => $targetPlan['quotation_id'],
                                'status_quotation' => $targetPlan['status_quotation']
                            ]),
                            'is_revisi' => $item['order_header']['is_revisi'],
                            'id_cabang' => $schedule['id_cabang'] ?? null,
                            'nama_cabang' => isset($schedule['id_cabang']) ? (
                                $schedule['id_cabang'] == 4 ? 'RO-KARAWANG' : ($schedule['id_cabang'] == 5 ? 'RO-PEMALANG' : ($schedule['id_cabang'] == 1 ? 'HEAD OFFICE' : 'UNKNOWN'))
                            ) : 'HEAD OFFICE (Default)',
                        ];
                    }
                }

                return array_merge($carry, $results);
            }, []);

            $groupedData = [];
            foreach ($formattedData as $item) {
                $key = implode('|', [
                    $item['nomor_quotation'],
                    $item['nama_perusahaan'],
                    $item['status_sampling'],
                    $item['periode'],
                    $item['jadwal'],
                    $item['no_order'],
                    $item['alamat_sampling'],
                    $item['konsultan'],
                    $item['kategori'],
                    $item['info_pendukung'],
                    $item['jadwal_jam_mulai'],
                    $item['jadwal_jam_selesai'],
                    $item['info_sampling'],
                    $item['nama_cabang'] ?? '',
                ]);

                if (!isset($groupedData[$key])) {
                    $groupedData[$key] = [
                        'nomor_quotation' => $item['nomor_quotation'],
                        'nama_perusahaan' => $item['nama_perusahaan'],
                        'status_sampling' => $item['status_sampling'],
                        'periode' => $item['periode'],
                        'jadwal' => $item['jadwal'],
                        'kategori' => $item['kategori'],
                        'sampler' => $item['sampler'],
                        'no_order' => $item['no_order'],
                        'alamat_sampling' => $item['alamat_sampling'],
                        'konsultan' => $item['konsultan'],
                        'info_pendukung' => $item['info_pendukung'],
                        'jadwal_jam_mulai' => $item['jadwal_jam_mulai'],
                        'jadwal_jam_selesai' => $item['jadwal_jam_selesai'],
                        'info_sampling' => $item['info_sampling'],
                        'is_revisi' => $item['is_revisi'],
                        'nama_cabang' => $item['nama_cabang'] ?? '',
                    ];
                } else {
                    $groupedData[$key]['sampler'] .= ',' . $item['sampler'];
                }

                $uniqueSampler = explode(',', $groupedData[$key]['sampler']);
                $uniqueSampler = array_unique($uniqueSampler);
                $groupedData[$key]['sampler'] = implode(',', $uniqueSampler);
            }

            $finalResult = array_values($groupedData);
            // dd(count($finalResult)); // 461 total di produksi saat ini running

            function flattenUnique(array $arr, $defaultValue = "2"): array
            {
                $flattened = array_values(array_unique(
                    array_reduce($arr, function ($carry, $item) {
                        return array_merge($carry, $item);
                    }, [])
                ));

                return array_fill_keys($flattened, $defaultValue);
            }

            $processedCount = 0;
            $errorCount = 0;
            foreach ($finalResult as $data) {
                // try {
                $parsed = array_map(function ($value) {
                    return explode(' - ', $value);
                }, explode(',', $data['kategori']));

                $no_sampel = array_map(function ($item) use ($data) {
                    return $data['no_order'] . "/" . $item;
                }, array_column($parsed, 1));

                $psController = new PersiapanSampleController($request);
                $requestPreview = new Request([
                    "no_document" => $data['nomor_quotation'],
                    "no_order" => $data['no_order'],
                    "periode" => $data['periode'] ?: null,
                    "no_sampel" => $no_sampel,
                ]);

                $previewResp = $psController->preview($requestPreview);
                $previews = json_decode($previewResp->getContent(), true);

                $detail = [];
                $tambahan_parameters = [];
                foreach ($previews as $keys => $values) {
                    if ($keys == 'masker') {
                        continue;
                    }
                    if (empty($values)) {
                        continue;
                    }

                    foreach ($values as $value) {
                        if (empty($value['parameters'])) {
                            continue;
                        }

                        $tambahan_parameters[$keys][] = array_keys($value['parameters']);

                        $parameters = array_map(function ($item) {
                            return array_diff_key($item, ['buffer' => '']);
                        }, $value['parameters']);

                        $detail[$value['no_sampel']][$keys] = $parameters;
                    }
                }

                if (isset($tambahan_parameters['air'])) {
                    $tambahan_parameters['air'] = flattenUnique($tambahan_parameters['air']);
                }
                if (isset($tambahan_parameters['udara'])) {
                    $tambahan_parameters['udara'] = flattenUnique($tambahan_parameters['udara']);
                }

                $requestSave = new Request([
                    "no_order" => $data['no_order'],
                    "no_quotation" => $data['nomor_quotation'],
                    "tanggal_sampling" => $data['jadwal'],
                    "nama_perusahaan" => $data['nama_perusahaan'],
                    "periode" => $data['periode'] ?: null,
                    "detail" => !empty($detail) ? $detail : null,
                    "tambahan" => !empty($tambahan_parameters) ? $tambahan_parameters : null,
                    "plastik_benthos" => [
                        "disiapkan" => "",
                        "tambahan" => ""
                    ],
                    "media_petri_dish" => [
                        "disiapkan" => "",
                        "tambahan" => ""
                    ],
                    "media_tabung" => [
                        "disiapkan" => "",
                        "tambahan" => ""
                    ],
                    "masker" => [
                        "disiapkan" => "2",
                        "tambahan" => ""
                    ],
                    "sarung_tangan_karet" => [
                        "disiapkan" => "2",
                        "tambahan" => ""
                    ],
                    "sarung_tangan_bintik" => [
                        "disiapkan" => "2",
                        "tambahan" => ""
                    ],
                    "analis_berangkat" => "",
                    "sampler_berangkat" => "",
                    "analis_pulang" => "",
                    "sampler_pulang" => ""
                ]);

                // dd($requestSave->all());
                $saveResp = $psController->save($requestSave);
                if ($saveResp->getStatusCode() == 200) {
                    $processedCount++;
                } else {
                    $errorCount++;
                }
                // } catch (Throwable $th) {
                //     $errorCount++;
                //     continue;
                // }
            }

            return response()->json([
                'message' => 'Process completed',
                'processed' => $processedCount,
                'errors' => $errorCount,
                'total' => count($finalResult)
            ], 200);
        } catch (Throwable $th) {
            dd($th);
            return response()->json([
                'message' => 'Terjadi kesalahan sistem',
                'error' => app()->environment('local') ? $th->getMessage() : 'Internal Server Error'
            ], 500);
        }
    }

    public function changeParameter(Request $request)
    {
        try {
            $kontrak = QuotationKontrakH::with('orderDetail', 'quotationKontrakD')
                ->whereHas('orderDetail', function ($q) {
                    $q->where('kategori_2', '1-Air')
                        ->where('tanggal_sampling', '>=', '2025-07-09')
                        ->where('is_active', true);
                })
                ->whereIn('no_document', $request->no_document)
                ->where('is_active', true)
                ->get();

            $nonKontrak = QuotationNonKontrak::with('orderDetail')
                ->whereHas('orderDetail', function ($q) {
                    $q->where('kategori_2', '1-Air')
                        ->where('tanggal_sampling', '>=', '2025-07-09')
                        ->where('is_active', true);
                })
                ->whereIn('no_document', $request->no_document)
                ->where('is_active', true)
                ->get();

            $dataList = $kontrak->merge($nonKontrak);
            // $dataList = $nonKontrak;

            // dd($dataList);
            $masterBakumutu = MasterBakumutu::where('is_active', true);

            $processedCount = 0;
            $errorCount = 0;
            $errorDetails = [];

            foreach ($dataList as $data) {
                DB::beginTransaction();
                try {
                    $cache = [];
                    $updated = false;

                    if (str_contains($data->no_document, '/QTC/')) {
                        // 1. PROSES HEADER
                        $dpsHeader = json_decode($data->data_pendukung_sampling);
                        if ($dpsHeader) {
                            foreach ($dpsHeader as $header) {
                                if ($header->kategori_1 === '1-Air') {
                                    $regulasiId = explode('-', reset($header->regulasi))[0];

                                    if ($masterBakumutu->where('id_regulasi', $regulasiId)->doesntExist()) {
                                        continue; // Skip jika regulasi tidak ditemukan
                                    }

                                    $bakumutu = $masterBakumutu->where('id_regulasi', $regulasiId)->get()->toArray();

                                    $parameter_new = array_map(function ($item) {
                                        return $item['id_parameter'] . ';' . $item['parameter'];
                                    }, $bakumutu);

                                    $parameter_old = $header->parameter ?? [];
                                    // dd($parameter_new, $parameter_old);

                                    if (array_diff($parameter_old, $parameter_new) || array_diff($parameter_new, $parameter_old)) {
                                        $still = array_values(array_intersect($parameter_new, $parameter_old));
                                        $replace = array_values(array_diff($parameter_old, $still));
                                        $newParams = array_values(array_diff($parameter_new, $parameter_old));

                                        $replacement = $this->getReplacement($newParams, $replace);
                                        // dd($still, $replace, $newParams, $replacement);

                                        // $temp = $this->getSimilarParameter($newParams, $replace);
                                        // $mirip = $temp['mirip'];
                                        // $tidakAda = $temp['tidakAda'];

                                        // $replacement = array_merge(array_column($mirip, 'baru'), $tidakAda);

                                        $header->parameter = array_merge($still, $replacement);
                                        $updated = true;
                                    }

                                    // Cache untuk periode
                                    if (isset($header->periode)) {
                                        foreach ($header->periode as $periode) {
                                            $cache[$header->kategori_2][reset($header->regulasi)][$periode] = $header->parameter;
                                        }
                                    }
                                }
                            }

                            if ($updated) {
                                // Hanya save jika ada perubahan, struktur data tetap sama
                                $data->data_pendukung_sampling = json_encode($dpsHeader, JSON_UNESCAPED_UNICODE);
                                $data->save();
                            }
                        }

                        // 2. PROSES DETAIL
                        $dataDetail = $data->quotationKontrakD;
                        foreach ($dataDetail as $detail) {
                            $dsDetail = json_decode($detail->data_pendukung_sampling);
                            if (!$dsDetail || empty($dsDetail))
                                continue;

                            $detailUpdated = false;
                            $firstDetail = reset($dsDetail);
                            $dsPeriode = $firstDetail->periode_kontrak ?? null;
                            $dsData = $firstDetail->data_sampling ?? [];

                            foreach ($dsData as $ds) {
                                if ($ds->kategori_1 === '1-Air') {
                                    $regulasiKey = reset($ds->regulasi);

                                    // Cek cache terlebih dahulu
                                    if (isset($cache[$ds->kategori_2][$regulasiKey][$dsPeriode])) {
                                        $ds->parameter = $cache[$ds->kategori_2][$regulasiKey][$dsPeriode];
                                        $detailUpdated = true;
                                    } else {
                                        $regulasiId = explode('-', $regulasiKey)[0];

                                        if ($masterBakumutu->where('id_regulasi', $regulasiId)->exists()) {
                                            $bakumutu = $masterBakumutu->where('id_regulasi', $regulasiId)->get()->toArray();

                                            $parameter_new = array_map(function ($item) {
                                                return $item['id_parameter'] . ';' . $item['parameter'];
                                            }, $bakumutu);

                                            $parameter_old = $ds->parameter ?? [];

                                            // Cek apakah ada perubahan
                                            if (array_diff($parameter_old, $parameter_new) || array_diff($parameter_new, $parameter_old)) {
                                                $still = array_values(array_intersect($parameter_new, $parameter_old));
                                                $replace = array_values(array_diff($parameter_old, $still));
                                                $newParams = array_values(array_diff($parameter_new, $parameter_old));

                                                $replacement = $this->getReplacement($newParams, $replace);

                                                // $temp = $this->getSimilarParameter($newParams, $replace);
                                                // $mirip = $temp['mirip'];
                                                // $tidakAda = $temp['tidakAda'];

                                                // $replacement = array_merge(array_column($mirip, 'baru'), $tidakAda);
                                                $ds->parameter = array_merge($still, $replacement);

                                                // Update cache
                                                $cache[$ds->kategori_2][$regulasiKey][$dsPeriode] = $ds->parameter;
                                                $detailUpdated = true;
                                            }
                                        }
                                    }
                                }
                            }

                            if ($detailUpdated) {
                                // Hanya save jika ada perubahan, struktur data tetap sama
                                $detail->data_pendukung_sampling = json_encode($dsDetail, JSON_UNESCAPED_UNICODE);
                                $detail->save();
                            }
                        }

                        // 3. PROSES ORDER
                        $dataOrder = $data->orderDetail->where('is_active', true)->where('kategori_2', '1-Air');
                        foreach ($dataOrder as $order) {
                            $regulasiDecoded = json_decode($order->regulasi, true);
                            if (!$regulasiDecoded)
                                continue;

                            $regulasiKey = reset($regulasiDecoded);
                            $kategori2 = $order->kategori_3;
                            $periode = $order->periode;

                            // Cek apakah ada parameter di cache
                            if (isset($cache[$kategori2][$regulasiKey][$periode])) {
                                $newParameter = $cache[$kategori2][$regulasiKey][$periode];

                                // Cek apakah parameter berbeda
                                $currentParameter = json_decode($order->parameter, true) ?? [];
                                if ($currentParameter !== $newParameter) {
                                    $order->parameter = json_encode($newParameter, JSON_UNESCAPED_UNICODE);
                                    $order->save();
                                }
                            }
                        }
                    } else {
                        $dpsHeader = json_decode($data->data_pendukung_sampling);
                        if ($dpsHeader) {
                            foreach ($dpsHeader as $header) {
                                if ($header->kategori_1 === '1-Air') {
                                    $regulasiId = explode('-', reset($header->regulasi))[0];

                                    if ($masterBakumutu->where('id_regulasi', $regulasiId)->doesntExist()) {
                                        continue;
                                    }

                                    $bakumutu = $masterBakumutu->where('id_regulasi', $regulasiId)->get()->toArray();

                                    $parameter_new = array_map(function ($item) {
                                        return $item['id_parameter'] . ';' . $item['parameter'];
                                    }, $bakumutu);

                                    $parameter_old = $header->parameter ?? [];
                                    // dd($parameter_new, $parameter_old);

                                    if (array_diff($parameter_old, $parameter_new) || array_diff($parameter_new, $parameter_old)) {
                                        $still = array_values(array_intersect($parameter_new, $parameter_old));
                                        $replace = array_values(array_diff($parameter_old, $still));
                                        $newParams = array_values(array_diff($parameter_new, $parameter_old));
                                        $replacement = $this->getReplacement($newParams, $replace);
                                        // dd($still, $replace, $newParams, $replacement);

                                        $header->parameter = array_merge($still, $replacement);
                                        $cache[$header->kategori_2][reset($header->regulasi)] = $header->parameter;
                                        $updated = true;
                                    }
                                }
                            }

                            if ($updated) {
                                // Hanya save jika ada perubahan, struktur data tetap sama
                                $data->data_pendukung_sampling = json_encode($dpsHeader, JSON_UNESCAPED_UNICODE);
                                $data->save();
                            }
                        }
                        // dd($cache);

                        $dataOrder = $data->orderDetail->where('is_active', true)->where('kategori_2', '1-Air');
                        foreach ($dataOrder as $order) {
                            $regulasiDecoded = json_decode($order->regulasi, true);
                            if (!$regulasiDecoded)
                                continue;

                            $regulasiKey = reset($regulasiDecoded);
                            $kategori2 = $order->kategori_3;
                            // $periode = $order->periode;

                            // Cek apakah ada parameter di cache
                            if (isset($cache[$kategori2][$regulasiKey])) {
                                $newParameter = $cache[$kategori2][$regulasiKey];

                                // Cek apakah parameter berbeda
                                $currentParameter = json_decode($order->parameter, true) ?? [];
                                // dd(json_decode($order->parameter, true), $newParameter);
                                if ($currentParameter !== $newParameter) {
                                    $order->parameter = json_encode($newParameter, JSON_UNESCAPED_UNICODE);
                                    $order->save();
                                }
                            }
                        }
                    }

                    // dd('stop');
                    DB::commit();
                    $processedCount++;
                } catch (Throwable $th) {
                    DB::rollback();
                    $errorCount++;
                    $errorDetails[] = [
                        'document' => $data->no_document,
                        'error' => $th->getMessage()
                    ];
                    \Log::error('Error processing document: ' . $data->no_document, [
                        'error' => $th->getMessage(),
                        'trace' => $th->getTraceAsString()
                    ]);
                }
            }

            return response()->json([
                'message' => 'Process completed',
                'processed' => $processedCount,
                'errors' => $errorCount,
                'total' => count($dataList),
                'error_details' => $errorDetails
            ], 200);
        } catch (Throwable $th) {
            DB::rollback();
            \Log::error('System error in changeParameter', [
                'error' => $th->getMessage(),
                'trace' => $th->getTraceAsString()
            ]);

            return response()->json([
                'message' => 'Terjadi kesalahan sistem',
                'error' => app()->environment('local') ? $th->getMessage() : 'Internal Server Error'
            ], 500);
        }
    }

    private function parseParam($arr)
    {
        return array_map(function ($item) {
            $parts = explode(';', $item, 2);
            return count($parts) === 2 ? $parts : [$item, ''];
        }, $arr);
    }

    private function getReplacement($paramNew, $paramOld)
    {
        $baru = $this->parseParam($paramNew);
        $lama = $this->parseParam($paramOld);

        $idBaru = array_column($baru, 0);
        $idLama = array_column($lama, 0);

        $oldParam = Parameter::whereIn('id', $idLama)->get();
        $newParam = Parameter::whereIn('id', $idBaru)->get();

        $temp = array_intersect(
            $oldParam->pluck('nama_regulasi')->toArray(),
            $newParam->pluck('nama_regulasi')->toArray()
        );

        $diff = array_diff($oldParam->pluck('nama_regulasi')->toArray(), $newParam->pluck('nama_regulasi')->toArray());

        $new = $newParam->filter(function ($item) use ($temp) {
            return in_array($item->nama_regulasi, $temp);
        });

        $old = $oldParam->filter(function ($item) use ($diff) {
            return in_array($item->nama_regulasi, $diff);
        });

        $new = $new->map(function ($item) {
            return $item->id . ';' . $item->nama_lab;
        })->values()->toArray();

        $old = $old->map(function ($item) {
            return $item->id . ';' . $item->nama_lab;
        })->values()->toArray();

        $replacement = array_merge($old, $new);

        return $replacement;
    }

    private function cleanName($name)
    {
        return trim(preg_replace('/\s*\(.*?\)/', '', $name));
    }

    private function isMatch($old, $new)
    {
        $old = $this->cleanName($old);
        $new = $this->cleanName($new);

        $oldLower = strtolower($old);
        $newLower = strtolower($new);

        // Mapping manual (1 arah)
        $manualMap = [
            'h2s' => 's²⁻',
            'th' => 'kesadahan total',
            'nh3' => 'nh3-n',
            'f' => 'fluorida',
            'total coliform' => 'total coliform'
        ];
        if (isset($manualMap[$oldLower]) && $manualMap[$oldLower] === $newLower) {
            return 'manual';
        }

        // Exact match
        if ($oldLower === $newLower) {
            return 'exact';
        }

        // Contains match
        if (str_contains($newLower, $oldLower) || str_contains($oldLower, $newLower)) {
            return 'fuzzy';
        }

        // Initials match
        $words = explode(' ', $newLower);
        if (count($words) > 1) {
            $initials = implode('', array_map(fn($w) => $w[0] ?? '', $words));
            if ($oldLower === $initials) {
                return 'fuzzy';
            }
        }

        // Similarity match
        similar_text($oldLower, $newLower, $percent);
        return $percent >= 50 ? 'fuzzy' : 'none';
    }

    public function getSimilarParameter($paramNew, $paramOld)
    {
        $baru = $this->parseParam($paramNew);
        $lama = $this->parseParam($paramOld);

        $mirip = [];
        $tidakAda = [];
        $usedNew = [];

        foreach ($lama as $old) {
            [$oldId, $oldName] = $old;

            $bestMatch = null;
            $bestScore = 0;
            $bestIndex = -1;
            $bestType = 'none';

            foreach ($baru as $index => $new) {
                if (in_array($index, $usedNew))
                    continue;

                [$newId, $newName] = $new;

                $matchType = $this->isMatch($oldName, $newName);

                if ($matchType !== 'none') {
                    // Hitung score hanya untuk fuzzy/exact
                    $score = 0;
                    if ($matchType !== 'manual') {
                        similar_text(
                            strtolower($this->cleanName($oldName)),
                            strtolower($this->cleanName($newName)),
                            $score
                        );
                    } else {
                        $score = 100; // Manual selalu prioritas tertinggi
                    }

                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $bestMatch = "$newId;$newName";
                        $bestIndex = $index;
                        $bestType = $matchType;
                    }
                }
            }

            // Kalau manual → langsung masuk mirip
            // Kalau fuzzy/exact → cek score minimal 50
            if ($bestMatch && ($bestType === 'manual' || $bestScore >= 50)) {
                $mirip[] = [
                    'lama' => "$oldId;$oldName",
                    'baru' => $bestMatch,
                    'score' => round($bestScore, 2),
                    'type' => $bestType
                ];
                $usedNew[] = $bestIndex;
            } else {
                $tidakAda[] = "$oldId;$oldName";
            }
        }

        return [
            'mirip' => $mirip,
            'tidakAda' => $tidakAda
        ];
    }

    public function fixDetailStructure(Request $request)
    {

        try {
            // Ambil data yang mungkin struktur detailnya berubah
            $dataList = QuotationKontrakH::with('quotationKontrakD')
                ->whereIn('no_document', $request->no_document)
                ->where('is_active', true)
                ->get();

            $fixedCount = 0;
            $errorCount = 0;
            $errorDetails = [];

            foreach ($dataList as $data) {
                DB::beginTransaction();
                try {
                    $dataDetail = $data->quotationKontrakD;

                    $index = 1;
                    foreach ($dataDetail as $detail) {
                        $dsDetail = json_decode($detail->data_pendukung_sampling, true);
                        // $dsDetail = reset($dsDetail);
                        // dd($dsDetail);
                        // $dsDetail = $dsDetail['data_sampling'][0]['data_sampling'];
                        $originalStructure = (object) [
                            $index => (object) [
                                "periode_kontrak" => $detail->periode_kontrak,
                                "data_sampling" => $dsDetail
                            ]
                        ];
                        // dd($dsDetail, $originalStructure);

                        $detail->data_pendukung_sampling = json_encode($originalStructure);
                        $detail->save();
                        $index++;
                        $fixedCount++;
                    }

                    // dd($dataDetail);

                    DB::commit();
                } catch (Throwable $th) {
                    DB::rollback();
                    $errorCount++;
                    $errorDetails[] = [
                        'document' => $data->no_document,
                        'error' => $th->getMessage()
                    ];
                    Log::error('Error fixing detail structure: ' . $data->no_document, [
                        'error' => $th->getMessage(),
                        'trace' => $th->getTraceAsString()
                    ]);
                }
            }

            return response()->json([
                'message' => 'Fix detail structure completed',
                'fixed' => $fixedCount,
                'errors' => $errorCount,
                'total_documents' => count($dataList),
                'error_details' => $errorDetails
            ], 200);
        } catch (Throwable $th) {
            DB::rollback();
            Log::error('System error in fixDetailStructure', [
                'error' => $th->getMessage(),
                'trace' => $th->getTraceAsString()
            ]);

            return response()->json([
                'message' => 'Terjadi kesalahan sistem',
                'error' => app()->environment('local') ? $th->getMessage() : 'Internal Server Error'
            ], 500);
        }
    }

    public function generatePersiapan(Request $request)
    {

        DB::beginTransaction();
        try {
            // dd($request->all());
            $data = OrderDetail::where('is_active', 1)
                ->where('no_order', $request->no_order)
                ->where(function ($query) {
                    $query->whereJsonDoesntContain('parameter', '309;Pencahayaan')
                        ->whereJsonDoesntContain('parameter', '268;Kebisingan')
                        ->whereJsonDoesntContain('parameter', '318;Psikologi')
                        ->whereJsonDoesntContain('parameter', '230;Ergonomi');
                })
                ->where('persiapan', '[]');

            if (isset($request->periode) && $request->periode != null) {
                $data->where('periode', $request->periode);
            }

            $data = $data->get();
            // dd($data);
            if ($data->isEmpty()) {
                return response()->json(['message' => 'Data not found'], 404);
            }

            foreach ($data as $item => $value) {

                if (explode("-", $value->kategori_2)[1] == 'Air') {
                    $parameter_names = array_map(function ($p) {
                        return explode(';', $p)[1];
                    }, json_decode($value->parameter) ?? []);

                    $id_kategori = explode("-", $value->kategori_2)[0];
                    $params = HargaParameter::where('id_kategori', $id_kategori)
                        ->where('is_active', true)
                        ->whereIn('nama_parameter', $parameter_names)
                        ->get();

                    $param_map = [];
                    foreach ($params as $param) {
                        $param_map[$param->nama_parameter] = $param;
                    }

                    $botol_volumes = [];
                    foreach (json_decode($value->parameter) ?? [] as $parameter) {
                        $param_name = explode(';', $parameter)[1];
                        if (isset($param_map[$param_name])) {
                            $param = $param_map[$param_name];
                            if (!isset($botol_volumes[$param->regen])) {
                                $botol_volumes[$param->regen] = 0;
                            }
                            $botol_volumes[$param->regen] += ($param->volume != "" && $param->volume != "-" && $param->volume != null) ? (float) $param->volume : 0;
                        }
                    }

                    // Generate botol dan barcode
                    $botol = [];

                    $ketentuan_botol = [
                        'ORI' => 1000,
                        'H2SO4' => 1000,
                        'M100' => 100,
                        'HNO3' => 500,
                        'M1000' => 1000,
                        'BENTHOS' => 100
                    ];

                    foreach ($botol_volumes as $type => $volume) {
                        dump($value);
                        $koding = $value->koding_sampling . strtoupper(Str::random(5));

                        // Hitung jumlah botol yang dibutuhkan
                        $jumlah_botol = ceil($volume / $ketentuan_botol[$type]);

                        $botol[] = (object) [
                            'koding' => $koding,
                            'type_botol' => $type,
                            'volume' => $volume,
                            'file' => $koding . '.png',
                            'disiapkan' => (int) $jumlah_botol
                        ];

                        if (!file_exists(public_path() . '/barcode/botol')) {
                            mkdir(public_path() . '/barcode/botol', 0777, true);
                        }

                        // file_put_contents(public_path() . '/barcode/botol/' . $koding . '.png', $generator->getBarcode($koding, $generator::TYPE_CODE_128, 3, 100));
                        self::generateQR($koding, '/barcode/botol');
                    }

                    $value->persiapan = json_encode($botol);
                    $value->save();
                } else {
                    /*
                     * Jika kategori bukan air maka tidak perlu membuat botol
                     * cek jika udara dan emisi maka harus di siapkan kertas penjerap
                     */

                    if ($value->kategori_2 == '4-Udara' || $value->kategori_2 == '5-Emisi') {

                        $cek_ketentuan_parameter = DB::table('konfigurasi_pra_sampling')
                            ->whereIn('parameter', json_decode($value->parameter) ?? [])
                            ->where('is_active', 1)
                            ->get();

                        $persiapan = []; // Pastikan inisialisasi array sebelum digunakan
                        foreach ($cek_ketentuan_parameter as $ketentuan) {
                            $koding = $value->koding_sampling . strtoupper(Str::random(5));
                            $persiapan[] = [
                                'parameter' => \explode(';', $ketentuan->parameter)[1],
                                'disiapkan' => $ketentuan->ketentuan,
                                'koding' => $koding,
                                'file' => $koding . '.png'
                            ];

                            if (!file_exists(public_path() . '/barcode/penjerap')) {
                                mkdir(public_path() . '/barcode/penjerap', 0777, true);
                            }

                            // file_put_contents(public_path() . '/barcode/penjerap/' . $koding . '.png', $generator->getBarcode($koding, $generator::TYPE_CODE_128, 3, 100));
                            self::generateQR($koding, '/barcode/penjerap');
                        }
                        // dd($persiapan, 'persiapan');
                        $value->persiapan = json_encode($persiapan ?? []);
                        $value->save();
                    }
                }
            }
            DB::commit();

            return response()->json(['message' => 'Success'], 200);
        } catch (Exception $e) {
            DB::rollback();
            dd($e);
            return response()->json(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 400);
        }
    }

    private function generateQR($no_sampel, $directory)
    {
        $filename = \str_replace("/", "_", $no_sampel) . '.png';
        $path = public_path() . "$directory/$filename";
        // if (!file_exists($directory)) {
        //     mkdir($directory, 0777, true);
        // }
        QrCode::format('png')->size(200)->generate($no_sampel, $path);

        return $filename;
    }

    private function generateQRCoding($no_sampel, $directory = null)
    {
        try {
            // Validasi input
            if (empty($no_sampel)) {
                throw new \Exception("No sampel tidak boleh kosong");
            }

            if ($directory !== null) {
                $filename = \str_replace("/", "_", $no_sampel) . '.png';
                $path = public_path() . "$directory/$filename";
            } else {
                $filename = \str_replace("/", "_", $no_sampel) . '.png';
                $path = public_path() . "/qrcode/sample/$filename";
            }

            // Pastikan direktori ada
            $dir = dirname($path);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }

            QrCode::format('png')->size(200)->generate($no_sampel, $path);

            return $filename;
        } catch (\Exception $th) {
            // Log error untuk debugging
            \Log::error("Error generating QR: " . $th->getMessage(), [
                'no_sampel' => $no_sampel,
                'directory' => $directory
            ]);
            throw $th;
        }
    }

    public function updateQTKelengkapan(Request $request)
    {
        try {
            $dataList = KelengkapanKonfirmasiQs::select('id', 'no_quotation', 'id_quotation')
                ->orderByDesc('id')
                ->get();

            $quotationKontrakLookup = QuotationKontrakH::where('is_active', true)
                ->select('id', 'no_document')
                ->get()
                ->keyBy('no_document');

            $quotationNonKontrakLookup = QuotationNonKontrak::where('is_active', true)
                ->select('id', 'no_document')
                ->get()
                ->keyBy('no_document');

            $processedCount = 0;
            $errorCount = 0;

            foreach ($dataList as $kelengkapan) {
                DB::beginTransaction();
                try {
                    $no_document = preg_replace('/R\d+$/', '', $kelengkapan->no_quotation);

                    $matchedData = null;

                    if (str_contains($no_document, 'QTC')) {
                        foreach ($quotationKontrakLookup as $docNo => $item) {
                            if (str_contains($docNo, $no_document)) {
                                $matchedData = $item;
                                break;
                            }
                        }
                    } else {
                        foreach ($quotationNonKontrakLookup as $docNo => $item) {
                            if (str_contains($docNo, $no_document)) {
                                $matchedData = $item;
                                break;
                            }
                        }
                    }

                    if (!$matchedData || $kelengkapan->no_quotation === $matchedData->no_document) {
                        DB::rollBack();
                        continue;
                    }

                    $kelengkapan->id_quotation = $matchedData->id;
                    $kelengkapan->no_quotation = $matchedData->no_document;
                    $kelengkapan->save();

                    $processedCount++;
                    DB::commit();
                } catch (Throwable $th) {
                    $errorCount++;
                    DB::rollBack();
                    Log::error('Error processing kelengkapan ID: ' . $kelengkapan->id, [
                        'error' => $th->getMessage(),
                        'trace' => $th->getTraceAsString()
                    ]);
                    continue;
                }
            }

            return response()->json([
                'message' => 'success',
                'total' => count($dataList),
                'processed' => $processedCount,
                'errors' => $errorCount
            ], 200);
        } catch (Throwable $e) {
            Log::error('Error in updateQTKelengkapan', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'message' => 'error',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    public function numberingLhpOrder(Request $request)
    {
        DB::beginTransaction();
        try {
            $order_detail = OrderDetail::where('no_order', $request->no_order)->get();

            if ($order_detail->isEmpty()) {
                return response()->json([
                    'message' => 'No Order Tidak Ditemukan'
                ], 404);
            }

            $num = "001";

            // variabel penyimpan kondisi sebelumnya
            $lastPeriode   = null;
            $lastRegulasi  = [];
            $lastKategori3 = null;

            $changes = []; // ✅ simpan perubahan detail

            foreach ($order_detail as $od) {
                $needIncrement = false;

                if ($od->kategori_2 == '1-Air' || in_array($od->kategori_3, ['11-Udara Ambient', '27-Udara Lingkungan Kerja', '34-Emisi Sumber Tidak Bergerak'])) {
                    // ✅ Aturan 1: Air -> selalu increment
                    $needIncrement = true;
                } else {
                    $od_regulasi = json_decode($od->regulasi, true) ?: [];

                    // if($od->no_sampel == 'KPJD022504/002'){
                    //     dd([$od_regulasi, $lastRegulasi, count(array_diff($od_regulasi, $lastRegulasi)), $od->periode, $lastPeriode, $od->kategori_3, $lastKategori3]);
                    // }
                    if ($od->periode) {
                        // ✅ Aturan 2: Non-Air + ada periode
                        if (
                            $od->periode !== $lastPeriode ||
                            $od->kategori_3 !== $lastKategori3 ||
                            count(array_diff($od_regulasi, $lastRegulasi)) > 0
                        ) {
                            $needIncrement = true;
                        }
                    } else {
                        // ✅ Aturan 3: Non-Air + tanpa periode
                        if (
                            $od->kategori_3 !== $lastKategori3 ||
                            count(array_diff($od_regulasi, $lastRegulasi)) > 0
                        ) {
                            $needIncrement = true;
                        }
                    }

                    // update kondisi terakhir
                    $lastPeriode   = $od->periode;
                    $lastKategori3 = $od->kategori_3;
                    $lastRegulasi  = $od_regulasi;
                }

                if (!$needIncrement) {
                    $oldCfr = $od->cfr;
                    $newCfr = $request->no_order . "/" . str_pad(((int)$num - 1), 3, "0", STR_PAD_LEFT);

                    $od->cfr = $newCfr;
                    $od->save();

                    if ($od->status > 1) {
                        $lhpsH = LhpsAirHeader::where('no_sampel', $od->no_sampel)->first();
                        if ($lhpsH) {
                            $lhpsH->no_lhp = $newCfr;
                            $lhpsH->save();
                        }
                    }

                    $changes[] = [
                        'no_sampel' => $od->no_sampel,
                        'old_cfr'   => $oldCfr,
                        'new_cfr'   => $newCfr,
                    ];
                } else {
                    $oldCfr = $od->cfr;
                    $newCfr = $request->no_order . "/" . $num;

                    $od->cfr = $newCfr;
                    $od->save();

                    if ($od->status > 1) {
                        $lhpsH = LhpsAirHeader::where('no_sampel', $od->no_sampel)->first();
                        if ($lhpsH) {
                            $lhpsH->no_lhp = $newCfr;
                            $lhpsH->save();
                        }
                    }

                    $changes[] = [
                        'no_sampel' => $od->no_sampel,
                        'old_cfr'   => $oldCfr,
                        'new_cfr'   => $newCfr,
                    ];

                    $num = str_pad((int)$num + 1, 3, "0", STR_PAD_LEFT);
                }
            }

            FacadesLog::info('Re-numbering LHP Order Berhasil', [
                'no_order' => $request->no_order,
                'changes'  => $changes, // ✅ detail perubahan per sampel
            ]);

            DB::commit();
            return response()->json([
                'message' => 'Re-numbering LHP Order Berhasil',
                'changes' => $changes, // ✅ juga bisa dikembalikan ke response
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            FacadesLog::error('Re-numbering LHP Order Gagal', [
                'error' => $e->getMessage(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
                'file'  => $e->getFile()
            ]);
            return response()->json([
                'message' => $e->getMessage(),
                'line'    => $e->getLine(),
                'trace'   => $e->getTraceAsString(),
                'file'    => $e->getFile()
            ], 500);
        }
    }

    private function detectFileType($fileContent)
    {
        // Signature file untuk berbagai format
        $signatures = [
            'png' => "\x89PNG\x0D\x0A\x1A\x0A",
            'jpg' => "\xFF\xD8\xFF",
            'gif' => "GIF87a",
            'webp' => "RIFF",
            'svg' => '<?xml'
        ];

        foreach ($signatures as $type => $signature) {
            if (strpos($fileContent, $signature) === 0) {
                return $type;
            }
        }

        return 'bin';
    }

    /* decode */
    private  function encryptSlice(string $data): string
    {
        if (empty($data)) {
            return $data;
        }

        return array_reduce(str_split($data), function ($carry, $char) {
            $value = ($char === ' ') ? 's_PPX1' : $char;
            return $carry . self::getEncryptionMap($value);
        }, '');
    }

    private  function decryptSlice(string $data)
    {
        if (empty($data)) {
            return $data;
        }

        return array_reduce(explode('8', $data), function ($carry, $value) {
            if ($value === '') {
                return $carry;
            }
            $decrypted = $this->getEncryptionMap($value . '8', true);
            return $carry . ($decrypted === 's_PPX1' ? ' ' : $decrypted);
        }, '');
    }

    private  function getEncryptionMap(string $char, bool $decode = false): string
    {
        $map = [
            'a' => 'ssp8',
            'b' => 's21s48',
            'c' => 'xopA8',
            'd' => 'poxik8',
            'e' => 'Tak8',
            'f' => 'MkNixy8',
            'g' => 'IdPN8',
            'h' => 'OtuYx8',
            'i' => 'OtiX8',
            'j' => 'Z23x8',
            'k' => 'Zaee8',
            'l' => 'Rx38',
            'm' => 'R418',
            'n' => 'CapR8',
            'o' => 'Mui8',
            'p' => 'DtBy8',
            'q' => 'YxBi8',
            'r' => 'BiBG8',
            's' => 'muxYb8',
            't' => 'MZx8',
            'u' => 'mnz8',
            'v' => 'mzn8',
            'w' => 'MnCC8',
            'x' => 'BnM8',
            'y' => 'BVc8',
            'z' => 'BBc8',
            'A' => 'AAxY8',
            'B' => 'IojX8',
            'C' => 'XFhG8',
            'D' => 'XH8',
            'E' => 'xG8',
            'F' => 'GGJj8',
            'G' => 'Dx8',
            'H' => 'PR8',
            'I' => 'ER8',
            'J' => 'losp8',
            'K' => 'Hgk8',
            'L' => 'Jh8',
            'M' => 'Oxlao8',
            'N' => 'OOyx8',
            'O' => 'o00xY8',
            'P' => '0xP18',
            'Q' => '0xP8',
            'R' => 'sd208',
            'S' => 'JS08',
            'T' => 'KC8',
            'U' => 'qYkW8',
            'V' => 'qqQw8',
            'W' => 'Yuxq8',
            'X' => 'UUixYY8',
            'Y' => 'WWppxY8',
            'Z' => 'pxWW8',
            '0' => 'iiiY8',
            '1' => 'dxUYY8',
            '2' => 'SxTy8',
            '3' => 'G98',
            '4' => 'YuuI8',
            '5' => 'xITY8',
            '6' => 'DSYC8',
            '7' => 'CS28',
            '8' => 'PCSR8',
            '9' => 'OOS8',
            's_PPX1' => 'S8',
            ',' => 'sadP8',
            '.' => 'xpsd198',
            '[' => 'DTxDTp8',
            ']' => 'OPOP18',
            '(' => 'PlIcq8',
            ')' => 'FPOSx8',
            '\'' => '4PxxX8',
            '"' => 'DSTe8',
            '\\' => 'KaMP8',
            '?' => 'XPOS8',
            ':' => 'DPs8',
            ';' => 'TE38',
            '{' => 'xYaD8',
            '}' => 'xXDD918',
            // ... (rest of your encryption map)
        ];

        if ($decode) {
            $result = array_search($char, $map);
            return $result !== false ? $result : $char;
        }

        return $map[$char] ?? $char;
    }

    private function makeDecrypt(string $data)
    {
        return $this->decryptSlice($data);
    }

    public function checkFormulas(Request $request)
    {
        $invalid = [];

        try {
            foreach ($request->data as $value) {
                $is_exist = AnalystFormula::where('parameter', trim($value))
                    ->whereHas('param', function ($q) {
                        $q->where('id_kategori', 4);
                    })
                    ->with('param:id,id_kategori')
                    ->first();

                // kalau gak ada, atau id_kategori-nya bukan 4
                if (!$is_exist) {
                    $invalid[] = $value;
                }
            }

            return response()->json([
                'status' => 'success',
                'invalid_data' => $invalid,
            ]);
        } catch (\Exception $th) {
            dd($th);
        }
    }

    public function rollbackLhp()
    {
        try {
            DB::beginTransaction();
            DB::statement("SET SESSION sql_mode = ''");
            $data = OrderDetail::with([
                'dataPsikologi',
                'lhp_psikologi',
            ])
                ->selectRaw('order_detail.*, GROUP_CONCAT(no_sampel SEPARATOR ", ") as no_sampel')
                ->where('is_active', true)
                ->whereJsonContains('parameter', [
                    "318;Psikologi"
                ])
                ->selectRaw('order_detail.*, GROUP_CONCAT(no_sampel SEPARATOR ", ") as no_sampel')
                ->whereNotNull('tanggal_terima')
                ->where('kategori_2', '4-Udara')
                ->whereIn('kategori_3', ["118-Psikologi", "27-Udara Lingkungan Kerja"])
                ->groupBy('cfr')
                ->where('status', 3)
                ->get();

            foreach ($data as $item) {
                $lhp = LhpUdaraPsikologiHeader::where('no_cfr', $item->cfr)->where('is_active', true)->first();

                if ($lhp) {
                    $lhp->is_approve = 0;
                    $lhp->save();
                }
                $no_sampel = explode(',', $item->no_sampel);
                foreach ($no_sampel as $no) {
                    $orderDetail = OrderDetail::where('no_sampel', $no)->first();
                    if ($orderDetail) {
                        $orderDetail->status = 2;
                        $orderDetail->is_approve = 0;
                        $orderDetail->save();
                    }
                }
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Data berhasil di rollback'
            ]);
        } catch (\Exception $th) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => $th->getMessage(),
                'detail' => $th->getLine()
            ], 500);
        }
    }

    public function recalculateTotalColiformAutomated(Request $request)
    {
        DB::beginTransaction();
        try {
            // Ambil semua no_sampel yang perlu direkalkulasi
            $noSampelList = Colorimetri::where('parameter', 'like', '%Total Coliform%')
                ->where('created_by', 'SYSTEM')
                ->whereDate('created_at', $request->tanggal)
                ->where('is_active', true)
                ->pluck('no_sampel')
                ->unique()
                ->toArray();

            if (empty($noSampelList)) {
                return response()->json([
                    'message' => 'Tidak ada data untuk direkalkulasi pada tanggal tersebut.'
                ], 404);
            }

            // Load semua data sekaligus untuk mengurangi query
            $orderDetails = OrderDetail::whereIn('no_sampel', $noSampelList)
                ->get()
                ->keyBy('no_sampel');

            $titrimetriData = Titrimetri::where('parameter', 'like', '%BOD%')
                ->whereIn('no_sampel', $noSampelList)
                ->where('is_active', true)
                ->get()
                ->keyBy('no_sampel');

            $colorimetriData = Colorimetri::where('parameter', 'like', '%NH3%')
                ->whereIn('no_sampel', $noSampelList)
                ->where('is_active', true)
                ->get()
                ->keyBy('no_sampel');

            $gravimetriData = Gravimetri::where('parameter', 'like', '%TSS%')
                ->whereIn('no_sampel', $noSampelList)
                ->where('is_active', true)
                ->get()
                ->keyBy('no_sampel');

            // Load WsValueAir data
            $titrimetriIds = $titrimetriData->pluck('id')->toArray();
            $colorimetriIds = $colorimetriData->pluck('id')->toArray();
            $gravimetriIds = $gravimetriData->pluck('id')->toArray();

            $wsValueTitri = WsValueAir::whereIn('id_titrimetri', $titrimetriIds)
                ->get()
                ->keyBy('id_titrimetri');

            $wsValueColori = WsValueAir::whereIn('id_colorimetri', $colorimetriIds)
                ->get()
                ->keyBy('id_colorimetri');

            $wsValueGravi = WsValueAir::whereIn('id_gravimetri', $gravimetriIds)
                ->get()
                ->keyBy('id_gravimetri');

            // Load Total Coliform data
            $totalColiformData = Colorimetri::where('parameter', 'like', '%Total Coliform%')
                ->whereIn('no_sampel', $noSampelList)
                ->get()
                ->keyBy('no_sampel');

            // Definisi parameter sekali saja
            $parameterDefs = [
                'bod' => ["BOD", "BOD (B-23-NA)", "BOD (B-23)"],
                'tss' => ["TSS", "TSS (APHA-D-23-NA)", "TSS (APHA-D-23)", "TSS (IKM-SP-NA)", "TSS (IKM-SP)"],
                'nh3' => ["NH3", "NH3-N", "NH3-N Bebas", "NH3-N (3-03-NA)", "NH3-N (3-03)", "NH3-N (30-25-NA)", "NH3-N (30-25)", "NH3-N (T)", "NH3-N (T-NA)"]
            ];

            $successCount = 0;
            $colorimetriUpdates = [];
            $wsValueUpdates = [];

            // Proses setiap sampel
            foreach ($noSampelList as $no_sampel) {
                $orderDetail = $orderDetails->get($no_sampel);
                if (!$orderDetail) continue;

                $dataTitri = $titrimetriData->get($no_sampel);
                $dataColori = $colorimetriData->get($no_sampel);
                $dataGravi = $gravimetriData->get($no_sampel);

                if (!$dataTitri || !$dataColori || !$dataGravi) continue;

                $hasilTitri = $wsValueTitri->get($dataTitri->id);
                $hasilColori = $wsValueColori->get($dataColori->id);
                $hasilGravi = $wsValueGravi->get($dataGravi->id);

                if (!$hasilTitri || !$hasilColori || !$hasilGravi) continue;

                // Hitung acuan berdasarkan kategori
                $acuan = $this->calculateAcuan(
                    $orderDetail,
                    $dataTitri,
                    $dataColori,
                    $dataGravi,
                    $hasilTitri,
                    $hasilColori,
                    $hasilGravi,
                    $parameterDefs
                );

                if (empty($acuan)) continue;

                // Hitung hasil Total Coliform
                $hasil = $this->calculateTotalColiform($acuan, $orderDetail->kategori_3);

                // Simpan untuk bulk update
                $insert = $totalColiformData->get($no_sampel);
                if ($insert) {
                    $colorimetriUpdates[] = [
                        'id' => $insert->id,
                        'hp' => $hasil['value'],
                        'note' => $hasil['note']
                    ];

                    $wsValueUpdates[] = [
                        'id_colorimetri' => $insert->id,
                        'no_sampel' => $no_sampel,
                        'hasil' => $hasil['value']
                    ];

                    $successCount++;
                }
            }

            // Bulk update Colorimetri
            foreach ($colorimetriUpdates as $update) {
                Colorimetri::where('id', $update['id'])
                    ->update([
                        'hp' => $update['hp'],
                        'note' => $update['note']
                    ]);
            }

            // Bulk upsert WsValueAir
            foreach ($wsValueUpdates as $wsUpdate) {
                WsValueAir::updateOrCreate(
                    ['id_colorimetri' => $wsUpdate['id_colorimetri']],
                    [
                        'no_sampel' => $wsUpdate['no_sampel'],
                        'hasil' => $wsUpdate['hasil']
                    ]
                );
            }

            DB::commit();
            return response()->json([
                'message' => "Rekalkulasi Total Coliform Berhasil untuk tanggal {$request->tanggal}",
                'total_processed' => $successCount
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ], 500);
        }
    }

    /**
     * Hitung acuan berdasarkan kategori dan parameter
     */
    private function calculateAcuan($orderDetail, $dataTitri, $dataColori, $dataGravi, $hasilTitri, $hasilColori, $hasilGravi, $parameterDefs)
    {
        $acuan = [];
        $isDomestik = $orderDetail->kategori_3 == '2-Air Limbah Domestik';

        // BOD
        if (in_array($dataTitri->parameter, $parameterDefs['bod'])) {
            $acuanValue = $isDomestik ? 30 : 50;
            $acuan['BOD'] = [
                'hasil' => $hasilTitri->hasil,
                'acuan' => $acuanValue,
                'greater' => is_numeric($hasilTitri->hasil) ? $hasilTitri->hasil > $acuanValue : false,
                'turun_naik' => is_numeric($hasilTitri->hasil)
                    ? (($acuanValue - $hasilTitri->hasil) / $acuanValue) * 100
                    : 100
            ];
        }

        // TSS
        if (in_array($dataGravi->parameter, $parameterDefs['tss'])) {
            $acuanValue = $isDomestik ? 30 : 200;
            $acuan['TSS'] = [
                'hasil' => $hasilGravi->hasil,
                'acuan' => $acuanValue,
                'greater' => is_numeric($hasilGravi->hasil) ? $hasilGravi->hasil > $acuanValue : false,
                'turun_naik' => is_numeric($hasilGravi->hasil)
                    ? (($acuanValue - $hasilGravi->hasil) / $acuanValue) * 100
                    : 100
            ];
        }

        // NH3
        if (in_array($dataColori->parameter, $parameterDefs['nh3'])) {
            $acuanValue = $isDomestik ? 10 : 5;
            $acuan['NH3'] = [
                'hasil' => $hasilColori->hasil,
                'acuan' => $acuanValue,
                'greater' => is_numeric($hasilColori->hasil) ? $hasilColori->hasil > $acuanValue : false,
                'turun_naik' => is_numeric($hasilColori->hasil)
                    ? (($acuanValue - $hasilColori->hasil) / $acuanValue) * 100
                    : 100
            ];
        }

        return $acuan;
    }

    /**
     * Hitung Total Coliform berdasarkan acuan
     */
    private function calculateTotalColiform($acuan, $kategori)
    {
        // Hitung average turun naik + 25
        $average_turun_naik = (array_sum(array_column($acuan, 'turun_naik')) / count($acuan)) + 25;

        // Tentukan acuan total coliform
        $acuanTotalColi = $kategori == '3-Air Limbah Industri' ? 1000 : 3000;

        // Hitung temp result
        $temp_result = $average_turun_naik > 0
            ? $acuanTotalColi - (abs(($average_turun_naik / 100) * $acuanTotalColi))
            : $acuanTotalColi + (abs(($average_turun_naik / 100) * $acuanTotalColi));

        $temp_result = $this->mround($temp_result, 10);

        // Cari closest key
        $isGreater = $temp_result >= 1600;
        $closest = $this->searchClosestKey(abs($temp_result) / 10, $isGreater);
        $hasil = $closest['key'];

        if ($hasil < 1) {
            $hasil = '<1';
        }

        // Generate note
        $split_note = str_split((string) $closest['value']);
        $note = implode('-', $split_note);

        return [
            'value' => $hasil,
            'note' => $note
        ];
    }

    private function getRequiredCount($parameter)
    {
        $map = [
            'Debu (P8J)' => 2,
            'Dustfall' => 2,
            'Dustfall (S)' => 2,
            'Kebisingan (P8J)' => 2,
            'PM 10 (Personil)' => 2,
            'PM 2.5 (Personil)' => 2,

            'CO (6 Jam)' => 3,
            'CO (8 Jam)' => 3,
            'CO2 (8 Jam)' => 3,
            'H2S (3 Jam)' => 3,
            'H2S (8 Jam)' => 3,
            'HC (3 Jam)' => 3,
            'HC (6 Jam)' => 3,
            'HC (8 Jam)' => 3,
            'HCHO (8 Jam)' => 3,
            'HCNM (3 Jam)' => 3,
            'HCNM (6 Jam)' => 3,
            'HCNM (8 Jam)' => 3,
            'ISBB (8 Jam)' => 3,
            'Metil Merkaptan (8 Jam)' => 3,
            'Metil Sulfida (8 Jam)' => 3,
            'NH3 (8 Jam)' => 3,
            'NO2 (6 Jam)' => 3,
            'NO2 (8 Jam)' => 3,
            'O3 (8 Jam)' => 3,
            'Pb (6 Jam)' => 3,
            'Pb (8 Jam)' => 3,
            'PM 10 (8 Jam)' => 3,
            'PM 2.5 (8 Jam)' => 3,
            'SO2 (6 Jam)' => 3,
            'SO2 (8 Jam)' => 3,
            'Stirena (8 Jam)' => 3,
            'Toluene (8 Jam)' => 3,
            'TSP (6 Jam)' => 3,
            'TSP (8 Jam)' => 3,
            'VOC (8 Jam)' => 3,
            'Xylene (8 Jam)' => 3,
            'HCl (8 Jam)' => 3,
            'Fe (8 Jam)' => 3,
            'T.Bakteri (8 Jam)' => 3,
            'T. Jamur (8 Jam)' => 3,
            'Laju Ventilasi (8 Jam)' => 3,
            'Iklim Kerja Dingin (Cold Stress) - 8 Jam' => 3,
            'Al. Hidrokarbon (8 Jam)' => 3,
            'T. Bakteri (KUDR - 8 Jam)' => 3,
            'T. Jamur (KUDR - 8 Jam)' => 3,
            'Karbon Hitam (8 jam)' => 3,
            'N-Hexane Personil (8 Jam)' => 3,
            'Siklohexane - 8 Jam' => 3,
            'Silica Crystaline 8 Jam' => 3,

            'CH4 (24 Jam)' => 4,
            'CO (24 Jam)' => 4,
            'CO2 (24 Jam)' => 4,
            'Get. Bangunan (24J)' => 4,
            'H2S (24 Jam)' => 4,
            'NH3 (24 Jam)' => 4,
            'NO2 (24 Jam)' => 4,
            'SO2 (24 Jam)' => 4,
            'Cl2 (24 Jam)' => 4,

            'Pb (24 Jam)' => 5,
            'PM 10 (24 Jam)' => 5,
            'PM 2.5 (24 Jam)' => 5,
            'TSP (24 Jam)' => 5,

            'Kebisingan (24 Jam)' => 7,

            'Kebisingan (8 Jam)' => 8,
        ];

        return $map[$parameter] ?? 1;
    }

    public function checkLengthData($category2, $category3, $parameters, $no_sampel)
    {
        $parameters = array_reduce($parameters, function ($carry, $item) {
            $parameterName = explode(";", $item)[1];
            $carry[$parameterName] = $this->getRequiredCount($parameterName);
            return $carry;
        }, []);
        // dd($parameters);

        if ($category2 == "4-Udara") {
            foreach ($parameters as $parameter => $requiredCount) {
                if (in_array($category3, ["11-Udara Ambient", "27-Udara Lingkungan Kerja", "12-Udara Angka Kuman"])) {
                    $partikulatMeter = DataLapanganPartikulatMeter::where('no_sampel', $no_sampel)->count();
                    if ($partikulatMeter < $requiredCount) {
                        if ($category3 == "11-Udara Ambient") {
                            if ($parameter == "C O") {
                                if (DataLapanganDirectLain::where('no_sampel', $no_sampel)->where('parameter', $parameter)->count() < $requiredCount) return 0;
                            } else if ($parameter == "HCNM (3 Jam)" || $parameter == "HC (3 Jam)") {
                                if (DetailSenyawaVolatile::where('no_sampel', $no_sampel)->where('parameter', $parameter)->count() < $requiredCount) return 0;
                            } else {
                                if (DetailLingkunganHidup::where('no_sampel', $no_sampel)->where('parameter', $parameter)->count() < $requiredCount) return 0;
                            }
                        }

                        if ($category3 == "27-Udara Lingkungan Kerja") {
                            if ($parameter == "C O") {
                                if (DataLapanganDirectLain::where('no_sampel', $no_sampel)->where('parameter', $parameter)->count() < $requiredCount) return 0;
                            } else {
                                if (DetailLingkunganKerja::where('no_sampel', $no_sampel)->where('parameter', $parameter)->count() < $requiredCount) return 0;
                            }
                        }

                        if ($category3 == "12-Udara Angka Kuman") {
                            if (DetailMicrobiologi::where('no_sampel', $no_sampel)->where('parameter', $parameter)->count() < $requiredCount) return 0;
                        }
                    } else {
                        return 0;
                    }
                } else if ($category3 == "23-Kebisingan") {
                    if ($parameter == "Kebisingan (8 Jam)") {
                        if (DataLapanganKebisinganPersonal::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                    } else {
                        if (DataLapanganKebisingan::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                    }
                } else if ($category3 == "24-Kebisingan (24 Jam)") {
                    if (DataLapanganKebisingan::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                } else if ($category3 == "28-Pencahayaan") {
                    $jumlah = DataLapanganCahaya::where('no_sampel', $no_sampel)->count();

                    if ($jumlah < $requiredCount) return 0;
                } else if (in_array($category3, ["19-Getaran (Mesin)", "15-Getaran (Kejut Bangunan)", "13-Getaran", "14-Getaran (Bangunan)", "18-Getaran (Lingkungan)"])) {
                    if (DataLapanganGetaran::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                } else if (in_array($category3, ["17-Getaran (Lengan & Tangan)", "20-Getaran (Seluruh Tubuh)"])) {
                    if (DataLapanganGetaranPersonal::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                } else if ($category3 == "21-Iklim Kerja") {
                    if ($parameter == "ISBB") {
                        if (DataLapanganIklimPanas::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                    } elseif ($parameter == "IKD (CS)") {
                        if (DataLapanganIklimDingin::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                    }
                } else if ($category3 == "46-Udara Swab Test") {
                    if (DataLapanganSwab::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                } else if ($category3 == "53-Ergonomi") {
                    if (DataLapanganErgonomi::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                } else if ($category3 == "53-Ergonomi") {
                    if (DataLapanganErgonomi::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                } else {
                    if (in_array($parameter, ["Debu (P8J)", "PM 10 (Personil)", "PM 2.5 (Personil)", "Karbon Hitam (8 jam)"])) {
                        if (DataLapanganDebuPersonal::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                    } else if (in_array($parameter, ["Medan Magnit Statis", "Power Density", "Medan Listrik", "Gelombang Elektro"])) {
                        if (DataLapanganMedanLM::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                    } else if ($parameter == "Sinar UV") {
                        if (DataLapanganSinarUV::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                    } else if ($parameter == "Psikologi") {
                        if (DataLapanganPsikologi::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                    } else {
                        return 0;
                    }
                }
            }
        } else if ($category2 == "5-Emisi") {
            foreach ($parameters as $parameter => $requiredCount) {
                if (in_array($category3, ["32-Emisi Kendaraan (Solar)", "31-Emisi Kendaraan (Bensin)", "116-Emisi Kendaraan (Gas)"])) {
                    if (DataLapanganEmisiKendaraan::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                }
                if ($category3 == "34-Emisi Sumber Tidak Bergerak") {
                    $emisiCerobong = DataLapanganEmisiCerobong::where('no_sampel', $no_sampel)->count();
                    if ($emisiCerobong < $requiredCount) {
                        if (DataLapanganIsokinetikHasil::where('no_sampel', $no_sampel)->count() < $requiredCount) return 0;
                    }
                }

                // return 1;
            }
        } else if ($category2 == "1-Air") {
            if (DataLapanganAir::where('no_sampel', $no_sampel)->exists()) {
                return  1;
            } else {
                return 0;
            }
        } else {
            return 0;
        }

        return 1;
    }

    public function decodeImageToBase64($filename)
    {
        // Path penyimpanan
        $path = public_path('dokumen/cs/signatures');

        // Path file lengkap
        $filePath = $path . '/' . $filename;

        // Periksa apakah file ada
        if (!file_exists($filePath)) {
            return (object) [
                'status' => 'error',
                'message' => 'File tidak ditemukan'
            ];
        }

        // Baca konten file
        $imageContent = file_get_contents($filePath);
        if ($imageContent === false) {
            return (object) [
                'status' => 'error',
                'message' => 'Gagal membaca file'
            ];
        }

        // Konversi ke base64
        $base64Image = base64_encode($imageContent);

        // Deteksi tipe file
        $fileType = $this->detectFileType($imageContent);

        // Tambahkan data URI header sesuai tipe file
        $base64WithHeader = 'data:image/' . $fileType . ';base64,' . $base64Image;

        // Kembalikan respons
        return (object) [
            'status' => 'success',
            'base64' => $base64WithHeader,
            'file_type' => $fileType
        ];
    }

    public function recoverInvoice(Request $request)
    {
        $invoices = Invoice::where(function ($query) {
            $query->where('updated_at', '>=', Carbon::now()->startOfDay());
        })->get()->pluck('no_invoice')->toArray();

        return response()->json($invoices);
    }

    private function searchClosestKey($temp_result, $isLoop = false)
    {
        $rows = $this->tableReversedMPN;
        $closest = null;
        $closestDiff = PHP_FLOAT_MAX;

        do {
            foreach ($rows as $r) {
                $diff = abs($r["key"] - $temp_result);

                if ($diff < $closestDiff) {
                    $closestDiff = $diff;
                    $closest = $r;
                }
            }

            if ($closest !== null) {
                return [
                    "value" => $closest["value"],
                    "key"   => $closest["key"]
                ];
            }

            $temp_result /= 10;

            if (!$isLoop) {
                break;
            }
        } while ($temp_result > 0.000001);

        return [
            "value" => "000",
            "key"   => null
        ];
    }

    private function mround($number, $multiple)
    {
        return round($number / $multiple) * $multiple;
    }

    private $tableReversedMPN = [
        ["key" => 1.8, "value" => "001"],
        ["key" => 3.6, "value" => "011"],
        ["key" => 3.7, "value" => "020"],
        ["key" => 5.5, "value" => "021"],
        ["key" => 5.6, "value" => "030"],
        ["key" => 2, "value" => "100"],
        ["key" => 4, "value" => "101"],
        ["key" => 6, "value" => "102"],
        ["key" => 4, "value" => "110"],
        ["key" => 6.1, "value" => "111"],
        ["key" => 8.1, "value" => "112"],
        ["key" => 6.1, "value" => "120"],
        ["key" => 8.2, "value" => "121"],
        ["key" => 8.3, "value" => "130"],
        ["key" => 10, "value" => "131"],
        ["key" => 11, "value" => "140"],
        ["key" => 4.5, "value" => "200"],
        ["key" => 6.8, "value" => "201"],
        ["key" => 9.1, "value" => "202"],
        ["key" => 6.8, "value" => "210"],
        ["key" => 9.2, "value" => "211"],
        ["key" => 12, "value" => "212"],
        ["key" => 8.3, "value" => "220"],
        ["key" => 12, "value" => "221"],
        ["key" => 14, "value" => "222"],
        ["key" => 12, "value" => "230"],
        ["key" => 14, "value" => "231"],
        ["key" => 15, "value" => "240"],
        ["key" => 7.8, "value" => "300"],
        ["key" => 11, "value" => "301"],
        ["key" => 13, "value" => "302"],
        ["key" => 11, "value" => "310"],
        ["key" => 14, "value" => "311"],
        ["key" => 17, "value" => "312"],
        ["key" => 14, "value" => "320"],
        ["key" => 17, "value" => "321"],
        ["key" => 20, "value" => "322"],
        ["key" => 17, "value" => "330"],
        ["key" => 21, "value" => "331"],
        ["key" => 24, "value" => "332"],
        ["key" => 21, "value" => "340"],
        ["key" => 24, "value" => "341"],
        ["key" => 25, "value" => "350"],
        ["key" => 13, "value" => "400"],
        ["key" => 17, "value" => "401"],
        ["key" => 21, "value" => "402"],
        ["key" => 25, "value" => "403"],
        ["key" => 17, "value" => "410"],
        ["key" => 21, "value" => "411"],
        ["key" => 26, "value" => "412"],
        ["key" => 31, "value" => "413"],
        ["key" => 22, "value" => "420"],
        ["key" => 26, "value" => "421"],
        ["key" => 32, "value" => "422"],
        ["key" => 38, "value" => "423"],
        ["key" => 27, "value" => "430"],
        ["key" => 33, "value" => "431"],
        ["key" => 39, "value" => "432"],
        ["key" => 34, "value" => "440"],
        ["key" => 40, "value" => "441"],
        ["key" => 47, "value" => "442"],
        ["key" => 41, "value" => "450"],
        ["key" => 48, "value" => "451"],
        ["key" => 23, "value" => "500"],
        ["key" => 31, "value" => "501"],
        ["key" => 43, "value" => "502"],
        ["key" => 58, "value" => "503"],
        ["key" => 33, "value" => "510"],
        ["key" => 46, "value" => "511"],
        ["key" => 63, "value" => "512"],
        ["key" => 84, "value" => "513"],
        ["key" => 49, "value" => "520"],
        ["key" => 70, "value" => "521"],
        ["key" => 94, "value" => "522"],
        ["key" => 120, "value" => "523"],
        ["key" => 150, "value" => "524"],
        ["key" => 79, "value" => "530"],
        ["key" => 110, "value" => "531"],
        ["key" => 140, "value" => "532"],
        ["key" => 170, "value" => "533"],
        ["key" => 210, "value" => "534"],
        ["key" => 130, "value" => "540"],
        ["key" => 170, "value" => "541"],
        ["key" => 220, "value" => "542"],
        ["key" => 280, "value" => "543"],
        ["key" => 350, "value" => "544"],
        ["key" => 430, "value" => "545"],
        ["key" => 240, "value" => "550"],
        ["key" => 350, "value" => "551"],
        ["key" => 540, "value" => "552"],
        ["key" => 920, "value" => "553"],
        ["key" => 1600, "value" => "554"]
    ];

    private function hitungRisiko($posisi, $berat)
    {
        $poin = 0;

        if ($posisi == 'Pengangkatan dengan jarak dekat') {
            if ($berat == 'Berat benda >23Kg') $poin = 5;
            elseif ($berat == 'Berat benda Sekitar 7 - 23 Kg') $poin = 3;
        } elseif ($posisi == 'Pengangkatan dengan jarak sedang') {
            if ($berat == 'Berat benda >16Kg') $poin = 6;
            elseif ($berat == 'Berat benda Sekitar 5 - 16 Kg') $poin = 3;
        } elseif ($posisi == 'Pengangkatan dengan jarak jauh') {
            if ($berat == 'Berat benda >13Kg') $poin = 6;
            elseif ($berat == 'Berat benda Sekitar 4.5 - 13 Kg') $poin = 3;
        }

        return $poin;
    }

    private function hitungDurasiDanPerbaiki($data, $durasiConfig, $no_sampel)
    {
        $total = 0;

        // PENGAMAN UTAMA
        if (!is_array($data)) {
            return [
                'total' => 0,
                'data'  => $data // kembalikan apa adanya
            ];
        }

        foreach ($data as $kategoriKey => $kategori) {

            if (!is_array($kategori)) {
                continue;
            }

            foreach ($kategori as $key => $value) {

                // ================================
                // ✅ KHUSUS FAKTOR KONTROL
                // ================================
                if ($key === 'Faktor Kontrol' && is_string($value)) {

                    // Skip jika "Tidak"
                    if (stripos($value, 'Tidak') !== false) {
                        continue;
                    }

                    // Ambil angka dari string (1 atau 2)
                    if (preg_match('/(\d+)/', $value, $match)) {
                        $nilai = (int) $match[1];
                    } else {
                        continue; // tidak ada angka → skip
                    }

                    $total += $nilai;

                    continue;
                }

                // ================================
                // ✅ JIKA ADA "Durasi Gerakan"
                // ================================
                if (is_array($value) && isset($value['Durasi Gerakan'])) {

                    if (strpos($value['Durasi Gerakan'], ';') === false) {
                        continue;
                    }

                    [$index, $range] = explode(';', $value['Durasi Gerakan']);
                    $range = trim($range);

                    if (!isset($durasiConfig[$key])) {
                        continue;
                    }

                    $configList = $durasiConfig[$key];

                    if (!isset($configList[$range])) {
                        continue;
                    }

                    $nilai = $configList[$range];

                    $data[$kategoriKey][$key]['Durasi Gerakan'] = $nilai . ';' . $range;

                    $total += $nilai;
                } elseif ($value !== 'Tidak') {

                    if (!isset($durasiConfig[$key][1])) {
                        continue;
                    }

                    $nilai = $durasiConfig[$key][1];
                    $total += $nilai;
                }
                if (
                    isset($value['Overtime'])
                ) {
                    $total += (float) $value['Overtime'];
                }
            }
        }


        return [
            'total' => $total,
            'data'  => $data
        ];
    }

    public function testReassign()
    {
        $randomSales = new RandomSalesAssign;
        $result = $randomSales->run('reassign');

        foreach ($result['new_sales'] as $key => $sales) {
            $result['new_sales'][$key]['total_customer'] = MasterPelanggan::where('sales_id', $sales['id'])->where('is_active', true)->count();
        }

        return response()->json([$result], 200);
    }

    public function testGenerateSertifWebinar(Request $request)
    {
        $bg_img_path = public_path('background-sertifikat/' . $request->bg_img_path) ?? public_path('background-template/certificate-bg.jpg.');
        // dd($request->all());
        // (new GenerateWebinarSertificate(
        //     $request->fullname, 
        //     $request->id_sertifikat, 
        //     $request->no_sertifikat, 
        //     $request->folder_name, 
        //     $bg_img_path, 
        //     $request->prefix_filename, 
        //     $request->webinar_title, 
        //     $request->webinar_topic, 
        //     $request->webinar_date, 
        //     $request->pemateri, 
        //     $request->template, 
        //     $request->font
        // ))->generate();

        (new GenerateWebinarSertificate($request->fullname))
            ->setFullName($request->fullname)
            ->setIdSertifikat($request->id_sertifikat)
            ->setNoSertifikat($request->no_sertifikat)
            ->setFolderName($request->folder_name)
            ->setBackgroundImage($bg_img_path)
            ->setPrefixFilename($request->prefix_filename)
            ->setWebinarTitle($request->webinar_title)
            ->setWebinarTopic($request->webinar_topic)
            ->setWebinarDate($request->webinar_date)
            ->setPemateri($request->pemateri)
            ->setTemplate($request->template)
            ->setFont($request->font)
            ->generate();
    }

    public function getDataCustomerQuery()
    {

        $collectData = [];

        MasterPelanggan::with([
            'pic_pelanggan',
            'kontak_pelanggan',
            'latestOrder:id,no_order,tanggal_order,id_pelanggan',
            'latestNonKontrakQuotation:id,pelanggan_ID,no_document,created_at,updated_at',
            'latestKontrakQuotation:id,pelanggan_ID,no_document,created_at,updated_at,periode_kontrak_akhir',
            'latestDFUS:id,id_pelanggan,sales_penanggung_jawab,tanggal',
        ])
            ->select(
                'id',
                'id_pelanggan',
                'nama_pelanggan',
                'sales_id',
                'sales_penanggung_jawab',
                'is_active'
            )
            ->where('is_active', true)
            ->where('sales_id', '<>', 127)
            ->whereNotNull('sales_id')
            ->chunk(2000, function ($customers) use (&$collectData) {

                foreach ($customers as $customer) {

                    // ❌ Kalau pernah order → skip
                    if ($customer->latestOrder) {
                        continue;
                    }

                    // ❌ Kalau tidak punya quotation → skip
                    if (!$customer->latestKontrakQuotation && !$customer->latestNonKontrakQuotation) {
                        continue;
                    }

                    $dfus = $customer->latestDFUS;
                    if (!$dfus || !$dfus->tanggal) {
                        continue;
                    }

                    $tanggal = Carbon::parse($dfus->tanggal);

                    $cutOffDate = Carbon::create(2026, 2, 1)->startOfDay();

                    if ($tanggal->lt($cutOffDate)) {
                        $pic = optional($customer->pic_pelanggan->first());
                        $collectData[] = [
                            'ID Pelanggan' => $customer->id_pelanggan,
                            'Nama Perusahaan' => $customer->nama_pelanggan,
                            'No Telepon Perusahaan' =>
                            $customer->kontak_pelanggan
                                ->pluck('no_tlp_perusahaan')
                                ->filter()
                                ->implode(', ') ?: '-',
                            'Nama PIC' => $pic->nama_pic ?? '-',
                            'Nomor PIC' => $pic->no_tlp_pic ?? '-',
                            'Jabatan PIC' => $pic->jabatan_pic ?? '-',
                        ];
                    }
                }
            });

        $fileName = 'customer_reassign_januari_2026.xlsx';
        $directory = public_path('export-excel');
        $filePath = $directory . '/' . $fileName;

        // pastikan folder ada
        if (!file_exists($directory)) {
            mkdir($directory, 0777, true);
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        // ====== HEADER ======
        $headers = [
            'ID Pelanggan',
            'Nama Perusahaan',
            'No Telepon Perusahaan',
            'Nama PIC',
            'Nomor PIC',
            'Jabatan PIC',
        ];

        $col = 'A';
        foreach ($headers as $header) {
            $sheet->setCellValue($col . '1', $header);
            $col++;
        }

        // ====== DATA ======
        $row = 2;
        foreach ($collectData as $data) {
            $col = 'A';
            foreach ($data as $value) {
                $sheet->setCellValue($col . $row, $value);
                $col++;
            }
            $row++;
        }

        // Save file
        $writer = new Xlsx($spreadsheet);
        $writer->save($filePath);

        return response()->json([
            'message' => 'Excel berhasil dibuat',
            'path' => url('export-excel/' . $fileName)
        ]);
    }

    public function generateQrInvoice(Request $request)
    {
        DB::beginTransaction();
        try {
            $filename = \str_replace("/", "_", $request->no_invoice);
            $path = public_path() . "/qr_documents/" . $filename . '.svg';
            $inv = Invoice::where('no_invoice', $request->no_invoice)->first();
            if (!file_exists($path)) {
                $link = 'https://www.intilab.com/validation/';
                $unique = 'isldc' . (int) floor(microtime(true) * 1000);

                QrCode::size(200)->generate($link . $unique, $path);
                $dataQr = [
                    'type_document' => 'invoice',
                    'kode_qr' => $unique,
                    'file' => $filename,
                    'data' => json_encode([
                        'no_document' => $request->no_invoice,
                        'nama_customer' => $inv->nama_perusahaan,
                        'type_document' => 'invoice',
                        'Tanggal_Pengesahan' => Carbon::parse($inv->tgl_invoice)->locale('id')->isoFormat('DD MMMM YYYY'),
                        'Disahkan_Oleh' => $inv->nama_pj,
                        'Jabatan' => $inv->jabatan_pj
                    ]),
                    'created_at' => Carbon::now(),
                    'created_by' => 'System',
                ];

                DB::table('qr_documents')->insert($dataQr);

                DB::commit();
                return response()->json([
                    'message' => "QR Invoice $request->no_invoice berhasil digenerate"
                ], 200);
            } else {
                $cekdata = QrDocument::where('file', $filename)->first();
                if ($cekdata == null) {
                    $unique = 'isldc' . (int) floor(microtime(true) * 1000);
                    $dataQr = [
                        'type_document' => 'invoice',
                        'kode_qr' => $unique,
                        'file' => $filename,
                        'data' => json_encode([
                            'no_document' => $request->no_invoice,
                            'nama_customer' => $inv->nama_perusahaan,
                            'type_document' => 'invoice',
                            'Tanggal_Pengesahan' => Carbon::parse($inv->tgl_invoice)
                                ->locale('id')
                                ->isoFormat('DD MMMM YYYY'),
                            'Disahkan_Oleh' => $inv->nama_pj,
                            'Jabatan' => $inv->jabatan_pj
                        ]),
                        'created_at' => Carbon::now(),
                        'created_by' => 'System',
                    ];

                    QrDocument::create($dataQr);

                    DB::commit();
                    return response()->json([
                        'message' => "QR Invoice $request->no_invoice berhasil digenerate"
                    ], 200);
                } else {
                    DB::rollback();
                    return response()->json([
                        'message' => "QR Invoice $request->no_invoice sudah ada pada server"
                    ], 401);
                }
            }
        } catch (Exception $e) {
            DB::rollback();
            return response()->json([
                'message' => $e->getMessage()
            ], 401);
        }

        // dd($dataQr);
    }

    public function generateQrDocument(Request $request)
    {
        DB::beginTransaction();
        try {
            $order_detail = OrderDetail::where('cfr', $request->cfr)->where('is_active', 1)->first();
            if (!$order_detail) {
                return response()->json([
                    'message' => "Data order dengan CFR $request->cfr tidak ditemukan"
                ], 404);
            }
            $pengesahan = PengesahanLhp::where('berlaku_mulai', '<=', $request->tanggal_lhp)
                ->orderByDesc('berlaku_mulai')
                ->first();
            $filename = 'LHP_' . \str_replace("/", "_", $order_detail->cfr);
            $path = public_path() . "/qr_documents/" . $filename . '.svg';
            if (!file_exists($path)) {
                $link = 'https://www.intilab.com/validation/';
                $unique = 'isldc' . (int) floor(microtime(true) * 1000);

                QrCode::size(200)->generate($link . $unique, $path);
                $dataQr = [
                    'type_document' => $request->type_document,
                    'kode_qr' => $unique,
                    'file' => $filename,
                    'data' => json_encode([
                        'Nomor_LHP' => $order_detail->cfr,
                        'Nama_Pelanggan' => $order_detail->nama_perusahaan,
                        'Pelanggan_ID' => substr($order_detail->no_order, 0, 6),
                        'Tanggal_Pengesahan' => Carbon::parse($request->tanggal_lhp)->locale('id')->isoFormat('DD MMMM YYYY'),
                        'Disahkan_Oleh' => $pengesahan->nama_karyawan ?? 'Abidah Walfathiyyah',
                        'Jabatan' => $pengesahan->jabatan_karyawan ?? 'Technical Control Supervisor'
                    ]),
                    'created_at' => Carbon::now(),
                    'created_by' => 'System Manual',
                ];
                DB::table('qr_documents')->insert($dataQr);

                DB::commit();
                return response()->json([
                    'message' => "QR Document $filename berhasil digenerate"
                ], 200);
            } else {
                DB::rollback();
                return response()->json([
                    'message' => "QR Document $filename sudah ada pada server"
                ], 401);
            }
        } catch (Exception $e) {
            DB::rollback();
            return response()->json([
                'message' => $e->getMessage()
            ], 401);
        }
    }

    public function renderInvoice(Request $request)
    {
        if ($request->is_copy) {
            foreach ($request->invoice_numbers as $item) {
                $render = new RenderInvoiceTitik();
                $render->renderInvoice($item);
            }
        } else {
            foreach ($request->invoice_numbers as $item) {
                $render = new RenderInvoice();
                $render->renderInvoice($item);
            }
        }

        return response()->json(['message' => 'Invoice has been rendered successfully'], 200);
    }

    public function generateSkpp(Request $request)
    {
        $skppGenerator = new CombineLHPService();
        $skppGenerator->testRendersuratKeterangan($request->no_order, $request->periode);

        return response()->json(['message' => 'SKPP has been generated successfully'], 200);
    }

    /**
     * Recombine LHP — menjalankan ulang CombineLHPJob / CombineLHPService
     * (sama seperti saat approve di DraftUdaraAmbientController / DraftAirController).
     *
     * Body:
     * - no_lhp (required)
     * - file_lhp, no_order, periode (optional, auto-resolve dari header/order detail)
     * - sync: true = jalankan langsung (default), false = dispatch queue
     * - karyawan (optional)
     */
    public function recombineLhp(Request $request)
    {
        try {
            $noLhp = trim((string) ($request->no_lhp ?? ''));
            if ($noLhp === '') {
                return response()->json([
                    'message' => 'no_lhp wajib diisi',
                    'status' => false,
                ], 422);
            }

            $cekDetail = OrderDetail::where('cfr', $noLhp)
                ->where('is_active', true)
                ->first();

            $header = $this->resolveLhpHeaderForRecombine($noLhp);

            $noOrder = trim((string) ($request->no_order ?? ''));
            if ($noOrder === '') {
                $noOrder = trim((string) ($header->no_order ?? ($cekDetail->no_order ?? '')));
            }

            $fileLhp = trim((string) ($request->file_lhp ?? ''));
            if ($fileLhp === '') {
                $fileLhp = trim((string) ($header->file_lhp ?? ''));
            }

            $periode = $request->has('periode')
                ? $request->periode
                : ($cekDetail->periode ?? null);

            $karyawan = trim((string) ($request->karyawan ?? $this->karyawan ?? 'TestingController'));

            if ($noOrder === '' || $fileLhp === '') {
                return response()->json([
                    'message' => 'no_order atau file_lhp tidak ditemukan. Lengkapi manual via request body.',
                    'status' => false,
                    'data' => [
                        'no_lhp' => $noLhp,
                        'no_order' => $noOrder ?: null,
                        'file_lhp' => $fileLhp ?: null,
                        'header_found' => $header !== null,
                        'order_detail_found' => $cekDetail !== null,
                    ],
                ], 422);
            }

            $cekLink = LinkLhp::where('no_order', $noOrder);
            if ($periode) {
                $cekLink = $cekLink->where('periode', $periode);
            }
            $cekLink = $cekLink->first();

            if (!$cekLink) {
                return response()->json([
                    'message' => 'Link LHP tidak ditemukan untuk order/periode ini',
                    'status' => false,
                    'data' => [
                        'no_order' => $noOrder,
                        'periode' => $periode,
                    ],
                ], 404);
            }

            $sync = filter_var($request->input('sync', true), FILTER_VALIDATE_BOOLEAN);

            if ($sync) {
                (new CombineLHPService())->combine($noLhp, $fileLhp, $noOrder, $karyawan, $periode);
                $mode = 'sync';
            } else {
                $job = new CombineLHPJob($noLhp, $fileLhp, $noOrder, $karyawan, $periode);
                $this->dispatch($job);
                $mode = 'queue';
            }

            return response()->json([
                'message' => 'Recombine LHP berhasil dijalankan (' . $mode . ')',
                'status' => true,
                'data' => [
                    'no_lhp' => $noLhp,
                    'file_lhp' => $fileLhp,
                    'no_order' => $noOrder,
                    'periode' => $periode,
                    'karyawan' => $karyawan,
                    'mode' => $mode,
                    'link_lhp_id' => $cekLink->id,
                ],
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Error: ' . $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'status' => false,
            ], 500);
        }
    }

    private function resolveLhpHeaderForRecombine(string $noLhp): ?object
    {
        $models = [
            LhpsAirHeader::class,
            LhpsLingHeader::class,
            LhpsPadatanHeader::class,
            LhpsAdverseOdorHeader::class,
            LhpsEmisiHeader::class,
            LhpsEmisiCHeader::class,
            LhpsEmisiIsokinetikHeader::class,
            LhpsErgonomiHeader::class,
            LhpsGetaranHeader::class,
            LhpsHygieneSanitasiHeader::class,
            LhpsIklimHeader::class,
            LhpsKebisinganHeader::class,
            LhpsKebisinganPersonalHeader::class,
            LhpsMedanLMHeader::class,
            LhpsMicrobiologiHeader::class,
            LhpsPencahayaanHeader::class,
            LhpsSinarUVHeader::class,
            LhpsSwabTesHeader::class,
        ];

        foreach ($models as $model) {
            $row = $model::where('no_lhp', $noLhp)->where('is_active', true)->first();
            if ($row && !empty($row->file_lhp) && !empty($row->no_order)) {
                return $row;
            }
        }

        return null;
    }

    public function generateCoc(Request $request)
    {
        $cocGenerator = new GenerateDokumenCocService($request->no_lhp);
        $cocGenerator->generate();

        return response()->json(['message' => 'CoC has been generated successfully'], 200);
    }

    public function generateStrukSar(Request $request)
    {
        $data = SarHeader::with('detail')->where('no_order', $request->no_order)->where('is_active', true)->first();

        $service = new GenerateStrukSarService();
        $service->generate($data);
        
        return response()->json(['message' => 'Struk SAR has been generated successfully'], 200);
    }

    public function testPortalNotification(Request $request)
    {
        $result = app(PortalNotificationService::class)->send(1, 'claim_reward_approved', [
            'order_no' => 'TEST-ORDER-001',
            'customer_name' => 'Testing User',
            'total_points' => (int) 0,
            'data' => [
                'source' => 'TestingController',
                'test' => true,
            ],
        ]);

        return response()->json([
            'message' => 'Portal notification test executed',
            'data' => $result,
        ]);
    }

    /**
     * Tes kirim WhatsApp. Body diambil dari wa_message_templates + variant aktif.
     * Nomor HRD dipilih SendWhatsapp dari wa_sender_numbers.
     *
     * Body:
     * - numbers (wajib): array nomor tujuan
     * - code (wajib): wa_message_templates.code
     * - variables (opsional): objek pengganti {{nama}}, {{posisi}}, dan seterusnya
     */
    public function testWhatsapp(Request $request)
    {
        $numbers = $request->input('numbers', []);
        if (is_string($numbers)) {
            $decodedNumbers = json_decode($numbers, true);
            $numbers = is_array($decodedNumbers) ? $decodedNumbers : [];
        }
        if (!is_array($numbers)) {
            $numbers = [];
        }
        $numbers = array_values(array_filter(array_map(function ($number) {
            return trim((string) $number);
        }, $numbers), function ($number) {
            return $number !== '';
        }));

        $code = trim((string) $request->input('code', ''));
        $variables = $request->input('variables', []);
        if (is_string($variables)) {
            $decoded = json_decode($variables, true);
            $variables = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($variables)) {
            $variables = [];
        }

        if ($numbers === [] || $code === '') {
            return response()->json([
                'status' => false,
                'message' => 'numbers (array) dan code wajib diisi',
            ], 422);
        }

        $message = \App\Services\WaMessageTemplateService::render($code, $variables);
        if ($message === null || trim($message) === '') {
            return response()->json([
                'status' => false,
                'message' => 'Template tidak ditemukan, nonaktif, atau tidak punya variant aktif',
            ], 422);
        }

        $results = [];
        foreach ($numbers as $number) {
            $sent = (new \App\Services\SendWhatsapp($number, $message))->send();
            $results[] = [
                'number' => $number,
                'status' => (bool) $sent,
            ];
        }

        $allSent = !in_array(false, array_column($results, 'status'), true);

        return response()->json([
            'status' => $allSent,
            'message' => $allSent ? 'WhatsApp terkirim' : 'Ada nomor tujuan yang gagal terkirim',
            'code' => $code,
            'body' => $message,
            'results' => $results,
        ], $allSent ? 200 : 422);
    }

    /**
     * Tes payload log_bas tanpa kirim email.
     *
     * Body:
     * - no_order (required)
     * - no_document / no_quotation (required)
     * - tanggal_sampling (required)
     * - filename / attachments (optional; kosong = semua BAS di persiapan hari itu)
     * - save: true = tulis ke log_bas / sampling log sesuai jendela waktu
     * - force: true + save = paksa tulis ke tabel log_bas (abaikan jendela waktu)
     */
    public function testLogBas(Request $request)
    {
        try {
            $noOrder = trim((string) ($request->input('no_order') ?? ''));
            $noDocument = trim((string) ($request->input('no_document') ?? $request->input('no_quotation') ?? ''));
            $tanggalSampling = trim((string) ($request->input('tanggal_sampling') ?? ''));
            $save = filter_var($request->input('save', false), FILTER_VALIDATE_BOOLEAN);
            $force = filter_var($request->input('force', false), FILTER_VALIDATE_BOOLEAN);

            $attachments = $request->input('attachments', []);
            if (!is_array($attachments)) {
                $attachments = array_filter(array_map('trim', explode(',', (string) $attachments)));
            }
            if ($request->filled('filename')) {
                $attachments[] = $request->input('filename');
            }
            $attachments = array_values(array_unique(array_filter($attachments)));

            if ($noOrder === '' || $noDocument === '' || $tanggalSampling === '') {
                return response()->json([
                    'message' => 'no_order, no_document/no_quotation, dan tanggal_sampling wajib diisi',
                    'status' => false,
                ], 422);
            }

            $headers = PersiapanSampelHeader::where('no_quotation', $noDocument)
                ->where('no_order', $noOrder)
                ->where('tanggal_sampling', $tanggalSampling)
                ->where('is_active', true)
                ->whereNotNull('detail_bas_documents')
                ->orderBy('id', 'desc')
                ->get();

            if ($headers->isEmpty()) {
                return response()->json([
                    'message' => 'Persiapan sampel tidak ditemukan',
                    'status' => false,
                    'data' => [
                        'no_order' => $noOrder,
                        'no_document' => $noDocument,
                        'tanggal_sampling' => $tanggalSampling,
                    ],
                ], 404);
            }

            $service = new AppsBasService($this->karyawan, $this->user_id);
            $results = [];

            foreach ($headers as $header) {
                $details = json_decode($header->detail_bas_documents, true);
                if (!is_array($details)) {
                    $details = [];
                }
                $availableFiles = [];
                foreach ($details as $detail) {
                    if (!is_array($detail) || empty($detail['filename'])) {
                        continue;
                    }
                    $availableFiles[] = $detail['filename'];
                }

                $filesToTest = !empty($attachments)
                    ? array_values(array_intersect($availableFiles, $attachments))
                    : $availableFiles;

                if (!empty($attachments) && empty($filesToTest)) {
                    continue;
                }

                if (empty($filesToTest) && empty($attachments)) {
                    $preview = $service->previewLogBas($header, []);
                    if ($save) {
                        if ($force) {
                            $preview['window']['log_message'] = null;
                            $preview['window']['target'] = 'log_bas';
                            $preview['window']['forced'] = true;
                        }
                        $preview['persisted'] = $service->persistLogBas($preview);
                    }
                    $results[] = $preview;
                    continue;
                }

                foreach ($filesToTest as $file) {
                    $preview = $service->previewLogBas($header, [$file]);
                    if ($save) {
                        if ($force) {
                            $preview['window']['log_message'] = null;
                            $preview['window']['target'] = 'log_bas';
                            $preview['window']['forced'] = true;
                        }
                        $preview['persisted'] = $service->persistLogBas($preview);
                    }
                    $results[] = $preview;
                }
            }

            if (empty($results) && !empty($attachments)) {
                $preview = $service->previewLogBas($headers->first(), $attachments);
                if ($save) {
                    if ($force) {
                        $preview['window']['log_message'] = null;
                        $preview['window']['target'] = 'log_bas';
                        $preview['window']['forced'] = true;
                    }
                    $preview['persisted'] = $service->persistLogBas($preview);
                }
                $results[] = $preview;
            }

            return response()->json([
                'message' => $save ? 'Test log_bas dijalankan (dengan persist)' : 'Test log_bas (preview saja, belum tulis DB)',
                'status' => true,
                'save' => $save,
                'force' => $force,
                'count' => count($results),
                'data' => $results,
            ], 200);
        } catch (\Exception $e) {
            
            return response()->json([
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'status' => false,
            ], 500);
        }
    }

    /**
     * Tracing dokumen FDL: sampel & kategori yang terlihat oleh sampler
     * pada tanggal tertentu, mengikuti logika mobile DokumenFdlController@detailsData.
     *
     * Body / query:
     * - tanggal_sampling: "2026-10-15" atau "15 Oktober 2026" (default 2026-10-15)
     * - sampler / samplers: array atau string "Nama A dan Nama B"
     * - no_order, no_quotation: opsional, sempitkan scope
     * - include_inactive: true = ikutkan jadwal is_active=0
     * - include_nearby: true = tampilkan jadwal terdekat sampler (bukan tanggal itu)
     */
    public function traceSamplerFdl(Request $request)
    {
        try {
            $tanggalSampling = $this->parseTraceTanggalSampling(
                $request->input('tanggal_sampling', $request->input('tanggal', '2026-10-15'))
            );
            $samplerNames = $this->parseTraceSamplerNames($request->input('sampler', $request->input('samplers')));
            if (empty($samplerNames)) {
                $samplerNames = ['Dzul Akbar Saifulloh', 'Ilham Ari Mustopa'];
            }

            $noOrderFilter = trim((string) $request->input('no_order', ''));
            $noQuotationFilter = trim((string) ($request->input('no_quotation', $request->input('nomor_quotation', ''))));
            $includeInactive = filter_var($request->input('include_inactive', false), FILTER_VALIDATE_BOOLEAN);
            $includeNearby = filter_var($request->input('include_nearby', true), FILTER_VALIDATE_BOOLEAN);

            $karyawanLookup = [];
            foreach ($samplerNames as $name) {
                $exact = MasterKaryawan::query()
                    ->select(['id', 'nama_lengkap', 'id_jabatan', 'is_active'])
                    ->where('nama_lengkap', $name)
                    ->first();
                $isProgrammer = false;
                if ($exact) {
                    $isProgrammer = in_array((int) $exact->id_jabatan, [41, 42], true);
                }
                $karyawanLookup[] = [
                    'dicari' => $name,
                    'ketemu' => $exact ? true : false,
                    'id' => $exact->id ?? null,
                    'nama_lengkap' => $exact->nama_lengkap ?? null,
                    'id_jabatan' => $exact->id_jabatan ?? null,
                    'is_active' => $exact ? (bool) $exact->is_active : null,
                    'is_programmer' => $isProgrammer,
                    'catatan' => $exact
                        ? ($isProgrammer
                            ? 'Jabatan programmer: detailsData menampilkan SEMUA sampel tanpa cek nama di jadwal'
                            : 'Sampler biasa: detailsData wajib nama persis (case-sensitive) di jadwal.sampler')
                        : 'Nama tidak ada di master_karyawan. Matching tetap memakai string yang dikirim.',
                ];
            }

            $jadwalQuery = Jadwal::query()
                ->where('tanggal', $tanggalSampling);
            if (!$includeInactive) {
                $jadwalQuery->where('is_active', true);
            }
            $jadwalHariItu = $jadwalQuery
                ->orderBy('id')
                ->get([
                    'id', 'id_sampling', 'no_quotation', 'tanggal', 'sampler', 'kategori',
                    'periode', 'nama_perusahaan', 'jam_mulai', 'jam_selesai', 'is_active', 'status',
                ]);

            $decodeKategoriJadwal = function ($raw) {
                $decoded = json_decode(html_entity_decode((string) $raw), true);
                if (!is_array($decoded)) {
                    return $raw === null || $raw === '' ? [] : [(string) $raw];
                }
                return array_values($decoded);
            };
            $parseSamplerField = function ($raw) {
                $list = array_map('trim', explode(',', (string) $raw));
                return array_values(array_filter($list, function ($item) {
                    return $item !== '';
                }));
            };
            $nameInListStrict = function ($name, array $list) {
                return in_array($name, $list, true);
            };
            $nameInListLoose = function ($name, array $list) {
                foreach ($list as $item) {
                    if (strcasecmp($name, $item) === 0) {
                        return true;
                    }
                }
                return false;
            };

            $jadwalKonteks = $jadwalHariItu->map(function ($row) use ($decodeKategoriJadwal, $parseSamplerField, $samplerNames, $nameInListStrict, $nameInListLoose) {
                $samplerList = $parseSamplerField($row->sampler);
                $cocokStrict = [];
                $cocokLoose = [];
                foreach ($samplerNames as $name) {
                    if ($nameInListStrict($name, $samplerList)) {
                        $cocokStrict[] = $name;
                    }
                    if ($nameInListLoose($name, $samplerList)) {
                        $cocokLoose[] = $name;
                    }
                }
                return [
                    'jadwal_id' => $row->id,
                    'id_sampling' => $row->id_sampling,
                    'no_quotation' => $row->no_quotation,
                    'nama_perusahaan' => $row->nama_perusahaan,
                    'tanggal' => $row->tanggal,
                    'periode' => $row->periode,
                    'jam_mulai' => $row->jam_mulai,
                    'jam_selesai' => $row->jam_selesai,
                    'is_active' => (bool) $row->is_active,
                    'status' => $row->status,
                    'sampler_raw' => $row->sampler,
                    'sampler_list' => $samplerList,
                    'kategori_jadwal' => $decodeKategoriJadwal($row->kategori),
                    'cocok_target_strict' => $cocokStrict,
                    'cocok_target_loose' => $cocokLoose,
                ];
            })->values();

            $orderDetailQuery = OrderDetail::with([
                'orderHeader:id,tanggal_order,nama_perusahaan,konsultan,no_document,no_order,alamat_sampling,nama_pic_order,nama_pic_sampling,no_tlp_pic_sampling,jabatan_pic_sampling,jabatan_pic_order,is_revisi',
                'orderHeader.samplingPlan',
                'orderHeader.samplingPlan.jadwal' => function ($query) {
                    $query->where('is_active', true);
                },
            ])
                ->where('is_active', true)
                ->where('tanggal_sampling', $tanggalSampling);

            if ($noOrderFilter !== '') {
                $orderDetailQuery->where('no_order', $noOrderFilter);
            }
            if ($noQuotationFilter !== '') {
                $orderDetailQuery->where('no_quotation', $noQuotationFilter);
            }

            $orderDetails = $orderDetailQuery->get();

            $mapSampelRow = function ($orderDetail, $samplerTerpilih, array $alasan) {
                $crf = explode('-', (string) $orderDetail->kategori_3, 2);
                $namaKategori = explode('/', (string) ($orderDetail->no_sampel ?? ''), 2);
                $kategoriLabel = trim(($crf[1] ?? '') . ' - ' . ($namaKategori[1] ?? ''), ' -');

                return [
                    'sampler' => $samplerTerpilih,
                    'nomor_quotation' => $orderDetail->no_quotation,
                    'no_order' => $orderDetail->no_order,
                    'nama_perusahaan' => optional($orderDetail->orderHeader)->nama_perusahaan,
                    'kategori_2' => $orderDetail->kategori_2,
                    'kategori_3' => $orderDetail->kategori_3,
                    'kategori' => $kategoriLabel,
                    'kategori_nama' => trim($crf[1] ?? ''),
                    'no_sampel' => $orderDetail->no_sampel,
                    'kode_titik' => $namaKategori[1] ?? '',
                    'deskripsi' => $orderDetail->keterangan_1,
                    'tanggal_sampling' => $orderDetail->tanggal_sampling,
                    'periode' => $orderDetail->periode,
                    'alasan_lolos' => $alasan,
                ];
            };

            $extractTitikKategori = function ($raw) use ($decodeKategoriJadwal) {
                $titik = [];
                foreach ($decodeKategoriJadwal($raw) as $item) {
                    if (preg_match('/(\d+)\s*$/', (string) $item, $m)) {
                        $titik[] = str_pad($m[1], 3, '0', STR_PAD_LEFT);
                    }
                }
                return $titik;
            };
            $extractTitikSampel = function ($noSampel) {
                $parts = explode('/', (string) $noSampel);
                $code = trim((string) end($parts));
                if ($code === '' || !preg_match('/^\d+$/', $code)) {
                    return null;
                }
                return str_pad($code, 3, '0', STR_PAD_LEFT);
            };

            $simulateDetailsData = function ($loggedInUser, $isProgrammer) use ($orderDetails, $mapSampelRow, $parseSamplerField, $nameInListStrict, $extractTitikKategori, $extractTitikSampel) {
                $rows = [];
                $ditolak = [];

                foreach ($orderDetails as $orderDetail) {
                    if (!$orderDetail->orderHeader || !$orderDetail->orderHeader->samplingPlan) {
                        $ditolak[] = [
                            'no_sampel' => $orderDetail->no_sampel,
                            'no_order' => $orderDetail->no_order,
                            'alasan' => 'order_header / sampling_plan tidak ada (status sampling_plan harus is_active=1 dan status=1)',
                        ];
                        continue;
                    }

                    $allowPush = false;
                    $samplerTerpilih = $loggedInUser;
                    $alasan = [];
                    $jadwalCocok = [];
                    $titikMilikSampler = [];

                    if ($isProgrammer) {
                        $allowPush = true;
                        $alasan[] = 'programmer: lolos tanpa cek nama sampler';
                        foreach ($orderDetail->orderHeader->samplingPlan as $samplingPlan) {
                            $jadwal = $samplingPlan->jadwal->first();
                            if ($jadwal && !empty($jadwal->sampler)) {
                                $samplerList = $parseSamplerField($jadwal->sampler);
                                $samplerTerpilih = $samplerList[0] ?? $loggedInUser;
                                $alasan[] = 'display sampler diambil dari jadwal pertama: ' . $samplerTerpilih;
                                break;
                            }
                        }
                    } else {
                        foreach ($orderDetail->orderHeader->samplingPlan as $samplingPlan) {
                            foreach ($samplingPlan->jadwal ?? [] as $jadwal) {
                                if ($jadwal->tanggal != $orderDetail->tanggal_sampling) {
                                    continue;
                                }
                                $samplerList = $parseSamplerField($jadwal->sampler);
                                $jadwalCocok[] = [
                                    'jadwal_id' => $jadwal->id,
                                    'id_sampling' => $samplingPlan->id,
                                    'sampler_raw' => $jadwal->sampler,
                                    'sampler_list' => $samplerList,
                                ];
                                if ($nameInListStrict($loggedInUser, $samplerList)) {
                                    $allowPush = true;
                                    $alasan[] = 'nama persis ada di jadwal_id ' . $jadwal->id;
                                    $titikMilikSampler = array_merge(
                                        $titikMilikSampler,
                                        $extractTitikKategori($jadwal->kategori)
                                    );
                                }
                            }
                        }
                        $titikMilikSampler = array_values(array_unique($titikMilikSampler));
                    }

                    if ($allowPush && !$isProgrammer && !empty($titikMilikSampler)) {
                        $titikSampel = $extractTitikSampel($orderDetail->no_sampel);
                        if ($titikSampel === null || !in_array($titikSampel, $titikMilikSampler, true)) {
                            $ditolak[] = [
                                'no_sampel' => $orderDetail->no_sampel,
                                'no_order' => $orderDetail->no_order,
                                'nomor_quotation' => $orderDetail->no_quotation,
                                'alasan' => 'titik tidak ada di jadwal.kategori milik sampler (bukan dari detail_cs_documents)',
                                'titik_sampel' => $titikSampel,
                                'titik_jadwal' => $titikMilikSampler,
                            ];
                            continue;
                        }
                        $alasan[] = 'titik ' . $titikSampel . ' ada di jadwal.kategori';
                    }

                    if ($allowPush) {
                        $rows[] = $mapSampelRow($orderDetail, $samplerTerpilih, $alasan);
                    } else {
                        $ditolak[] = [
                            'no_sampel' => $orderDetail->no_sampel,
                            'no_order' => $orderDetail->no_order,
                            'nomor_quotation' => $orderDetail->no_quotation,
                            'alasan' => 'nama tidak ada di jadwal.sampler pada tanggal yang sama (in_array case-sensitive)',
                            'jadwal_dicek' => $jadwalCocok,
                        ];
                    }
                }

                return [$rows, $ditolak];
            };

            $groupByKategori = function (array $rows) {
                $grouped = [];
                foreach ($rows as $row) {
                    $key = $row['kategori_nama'] !== '' ? $row['kategori_nama'] : ($row['kategori_3'] ?: 'TANPA_KATEGORI');
                    if (!isset($grouped[$key])) {
                        $grouped[$key] = [
                            'kategori' => $key,
                            'jumlah' => 0,
                            'no_sampel' => [],
                        ];
                    }
                    $grouped[$key]['jumlah']++;
                    $grouped[$key]['no_sampel'][] = $row['no_sampel'];
                }
                ksort($grouped);
                return array_values($grouped);
            };

            $perSampler = [];
            $allVisible = [];
            foreach ($karyawanLookup as $karyawan) {
                $nama = $karyawan['nama_lengkap'] ?: $karyawan['dicari'];
                list($visibleRows, $ditolak) = $simulateDetailsData($nama, (bool) $karyawan['is_programmer']);

                $jadwalMilik = $jadwalKonteks->filter(function ($row) use ($nama, $nameInListLoose) {
                    return $nameInListLoose($nama, $row['sampler_list']);
                })->values();

                $kategori = $groupByKategori($visibleRows);
                $perSampler[$nama] = [
                    'karyawan' => $karyawan,
                    'jumlah_jadwal_tanggal_ini' => $jadwalMilik->count(),
                    'jadwal' => $jadwalMilik,
                    'jumlah_sampel_terlihat' => count($visibleRows),
                    'kategori' => $kategori,
                    'sampel' => $visibleRows,
                    'sampel_tidak_terlihat' => $ditolak,
                ];

                foreach ($visibleRows as $row) {
                    $allVisible[$row['no_sampel'] . '|' . $row['no_order']] = $row;
                }
            }

            $gabunganRows = array_values($allVisible);
            usort($gabunganRows, function ($a, $b) {
                return strcmp((string) $a['no_sampel'], (string) $b['no_sampel']);
            });

            $nearby = [];
            if ($includeNearby) {
                foreach ($karyawanLookup as $karyawan) {
                    $nama = $karyawan['nama_lengkap'] ?: $karyawan['dicari'];
                    $nearbyRows = Jadwal::query()
                        ->where('sampler', 'like', '%' . $nama . '%')
                        ->where('is_active', true)
                        ->where('tanggal', '!=', $tanggalSampling)
                        ->orderByDesc('tanggal')
                        ->limit(8)
                        ->get(['id', 'tanggal', 'no_quotation', 'nama_perusahaan', 'sampler', 'kategori', 'periode', 'is_active']);
                    $nearby[$nama] = $nearbyRows->map(function ($row) use ($decodeKategoriJadwal) {
                        return [
                            'jadwal_id' => $row->id,
                            'tanggal' => $row->tanggal,
                            'no_quotation' => $row->no_quotation,
                            'nama_perusahaan' => $row->nama_perusahaan,
                            'sampler' => $row->sampler,
                            'periode' => $row->periode,
                            'kategori_jadwal' => $decodeKategoriJadwal($row->kategori),
                        ];
                    })->values();
                }
            }

            $orderKonteks = $orderDetails->groupBy('no_order')->map(function ($items, $noOrder) {
                $first = $items->first();
                return [
                    'no_order' => $noOrder,
                    'no_quotation' => $first->no_quotation,
                    'nama_perusahaan' => optional($first->orderHeader)->nama_perusahaan,
                    'jumlah_sampel' => $items->count(),
                    'kategori' => $items->pluck('kategori_3')->unique()->values(),
                    'no_sampel' => $items->pluck('no_sampel')->values(),
                ];
            })->values();

            $ringkasan = [];
            foreach ($perSampler as $nama => $data) {
                $ringkasan[] = [
                    'sampler' => $nama,
                    'ada_di_master_karyawan' => $data['karyawan']['ketemu'],
                    'jumlah_jadwal' => $data['jumlah_jadwal_tanggal_ini'],
                    'jumlah_sampel' => $data['jumlah_sampel_terlihat'],
                    'kategori' => array_map(function ($item) {
                        return $item['kategori'] . ' (' . $item['jumlah'] . ')';
                    }, $data['kategori']),
                    'no_sampel' => array_column($data['sampel'], 'no_sampel'),
                ];
            }

            return response()->json([
                'status' => true,
                'message' => 'Tracing sampler FDL mengikuti logika DokumenFdlController@detailsData',
                'filter' => [
                    'tanggal_sampling' => $tanggalSampling,
                    'sampler' => $samplerNames,
                    'no_order' => $noOrderFilter !== '' ? $noOrderFilter : null,
                    'no_quotation' => $noQuotationFilter !== '' ? $noQuotationFilter : null,
                    'include_inactive' => $includeInactive,
                ],
                'logika' => [
                    'sumber_assignment' => 'jadwal.sampler (varchar, pecah koma) pada tanggal yang sama dengan order_detail.tanggal_sampling',
                    'sumber_sampel' => 'order_detail.is_active=1 + tanggal_sampling',
                    'sampling_plan' => 'order_header.samplingPlan: is_active=1 AND status=1, jadwal is_active=1',
                    'detailsData_sampler_biasa' => 'Nama harus ada di jadwal.sampler, lalu no_sampel hanya lolos jika kodenya ada di jadwal.kategori milik sampler itu. detail_cs_documents tidak dipakai untuk menentukan titik.',
                    'detailsData_programmer' => 'id_jabatan 41/42 lolos semua, display sampler = nama pertama di jadwal',
                    'index_beda' => 'list order memakai strcasecmp (case-insensitive), detailsData memakai in_array ketat',
                ],
                'ringkasan' => $ringkasan,
                'per_sampler' => $perSampler,
                'gabungan' => [
                    'jumlah_sampel' => count($gabunganRows),
                    'kategori' => $groupByKategori($gabunganRows),
                    'sampel' => $gabunganRows,
                ],
                'konteks_tanggal' => [
                    'jumlah_jadwal' => $jadwalKonteks->count(),
                    'sampler_yang_benar_benar_terjadwal' => $jadwalKonteks->pluck('sampler_list')->flatten()->unique()->values(),
                    'jadwal' => $jadwalKonteks,
                    'jumlah_order_detail' => $orderDetails->count(),
                    'order' => $orderKonteks,
                ],
                'jadwal_terdekat_sampler' => $includeNearby ? $nearby : null,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => false,
                'message' => 'Gagal tracing sampler FDL',
                'error' => $th->getMessage(),
                'line' => $th->getLine(),
                'file' => $th->getFile(),
            ], 500);
        }
    }

    private function parseTraceTanggalSampling($value)
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '2026-10-15';
        }

        $bulan = [
            'januari' => '01', 'februari' => '02', 'maret' => '03', 'april' => '04',
            'mei' => '05', 'juni' => '06', 'juli' => '07', 'agustus' => '08',
            'september' => '09', 'oktober' => '10', 'november' => '11', 'desember' => '12',
        ];

        if (preg_match('/^(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})$/u', $value, $m)) {
            $kodeBulan = $bulan[strtolower($m[2])] ?? null;
            if ($kodeBulan) {
                return sprintf('%04d-%s-%02d', (int) $m[3], $kodeBulan, (int) $m[1]);
            }
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable $e) {
            return $value;
        }
    }

    private function parseTraceSamplerNames($raw)
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (is_array($raw)) {
            $list = $raw;
        } else {
            $list = preg_split('/\s*(?:,|;|&|\/|\bdan\b)\s*/iu', (string) $raw);
        }

        $out = [];
        foreach ($list as $item) {
            $name = trim((string) $item);
            if ($name !== '') {
                $out[] = $name;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Dry-run Blok 3: mirror ChangeJadwalJob::perubahanJadwalKontrakRevisi
     * (status_sp=false / retain jadwal) — TIDAK menulis DB.
     *
     * Body contoh:
     * {
     *   "mode": "virtual",
     *   "no_quotation_lama": "ISL/QTC/.../R3",
     *   "no_quotation_baru": "ISL/QTC/.../R4",
     *   "strict_qt_check": false,
     *   "new_periodes": ["2026-12","2027-01","2027-05"],
     *   "sampling_plans": [
     *     {"id":1,"no_document":".../6-12","periode_kontrak":"2027-04","is_active":true},
     *     {"id":2,"no_document":".../7-12","periode_kontrak":"2027-05","is_active":true}
     *   ],
     *   "perubahan_periode": [{"old":"2027-04","new":"2027-05"}]
     * }
     *
     * mode=db: sampling_plans diisi dari SP aktif no_quotation_lama;
     * new_periodes default dari detail QT no_quotation_baru (bisa override).
     */
    public function simulateBlok3ChangeJadwalRevisi(Request $request)
    {
        try {
            $mode = strtolower((string) ($request->input('mode', 'virtual')));
            $noQtLama = (string) $request->input('no_quotation_lama', 'VIRTUAL/QTC/LAMA');
            $noQtBaru = (string) $request->input('no_quotation_baru', 'VIRTUAL/QTC/BARU');
            $strictQt = filter_var(
                $request->input('strict_qt_check', $mode === 'db'),
                FILTER_VALIDATE_BOOLEAN
            );

            $perubahan = collect($request->input('perubahan_periode', []))
                ->map(function ($item) {
                    $item = (object) $item;
                    return (object) [
                        'old' => (string) ($item->old ?? ''),
                        'new' => (string) ($item->new ?? ''),
                    ];
                })
                ->filter(fn ($item) => $item->old !== '' && $item->new !== '')
                ->values();

            $qtLamaKeys = [];
            $qtBaruKeys = [];
            if ($mode === 'db') {
                $qtLamaKeys = QuotationKontrakD::join(
                    'request_quotation_kontrak_H',
                    'request_quotation_kontrak_D.id_request_quotation_kontrak_h',
                    '=',
                    'request_quotation_kontrak_H.id'
                )
                    ->where('request_quotation_kontrak_H.no_document', $noQtLama)
                    ->pluck('request_quotation_kontrak_D.periode_kontrak')
                    ->map(fn ($p) => (string) $p)
                    ->unique()
                    ->values()
                    ->all();

                $qtBaruKeys = QuotationKontrakD::join(
                    'request_quotation_kontrak_H',
                    'request_quotation_kontrak_D.id_request_quotation_kontrak_h',
                    '=',
                    'request_quotation_kontrak_H.id'
                )
                    ->where('request_quotation_kontrak_H.no_document', $noQtBaru)
                    ->pluck('request_quotation_kontrak_D.periode_kontrak')
                    ->map(fn ($p) => (string) $p)
                    ->unique()
                    ->values()
                    ->all();
            } else {
                $qtLamaKeys = array_map('strval', (array) $request->input('old_periodes', []));
                $qtBaruKeys = array_map('strval', (array) $request->input('new_periodes', []));
            }

            if ($mode === 'db') {
                $rows = SamplingPlan::where('no_quotation', $noQtLama)
                    ->where('is_active', true)
                    ->get(['id', 'no_document', 'no_quotation', 'periode_kontrak', 'is_active', 'status', 'status_jadwal'])
                    ->map(function ($sp) {
                        return [
                            'id' => $sp->id,
                            'no_document' => $sp->no_document,
                            'no_quotation' => $sp->no_quotation,
                            'periode_kontrak' => (string) $sp->periode_kontrak,
                            'is_active' => (bool) $sp->is_active,
                            'status' => $sp->status,
                            'status_jadwal' => $sp->status_jadwal,
                            'source' => 'db',
                        ];
                    })
                    ->values()
                    ->all();
            } else {
                $rows = collect($request->input('sampling_plans', []))
                    ->values()
                    ->map(function ($sp, $idx) use ($noQtLama) {
                        $sp = (array) $sp;
                        return [
                            'id' => $sp['id'] ?? ('V' . ($idx + 1)),
                            'no_document' => $sp['no_document'] ?? ('VIRTUAL/' . ($idx + 1) . '-N'),
                            'no_quotation' => $sp['no_quotation'] ?? $noQtLama,
                            'periode_kontrak' => (string) ($sp['periode_kontrak'] ?? ''),
                            'is_active' => array_key_exists('is_active', $sp) ? (bool) $sp['is_active'] : true,
                            'status' => $sp['status'] ?? 1,
                            'status_jadwal' => $sp['status_jadwal'] ?? null,
                            'source' => 'virtual',
                        ];
                    })
                    ->filter(fn ($sp) => $sp['periode_kontrak'] !== '')
                    ->values()
                    ->all();

                if (empty($qtLamaKeys)) {
                    $qtLamaKeys = collect($rows)->pluck('periode_kontrak')->unique()->values()->all();
                }
            }

            if (empty($rows)) {
                return response()->json([
                    'dry_run' => true,
                    'message' => 'Tidak ada sampling_plan aktif untuk disimulasikan.',
                    'mode' => $mode,
                    'no_quotation_lama' => $noQtLama,
                    'no_quotation_baru' => $noQtBaru,
                ], 422);
            }

            $newPeriodes = $request->input('new_periodes');
            if ($newPeriodes === null || $newPeriodes === []) {
                $newPeriodes = !empty($qtBaruKeys) ? $qtBaruKeys : collect($rows)->pluck('periode_kontrak')->unique()->values()->all();
            }
            $newPeriodes = array_values(array_unique(array_map('strval', (array) $newPeriodes)));
            if (empty($qtBaruKeys)) {
                $qtBaruKeys = $newPeriodes;
            }

            $state = array_map(function ($sp) {
                $sp['sim_periode'] = $sp['periode_kontrak'];
                $sp['sim_no_quotation'] = $sp['no_quotation'];
                $sp['sim_is_active'] = (bool) $sp['is_active'];
                $sp['sim_events'] = [];
                return $sp;
            }, $rows);

            $beforeDup = $this->blok3CountActiveByPeriode($state);
            $steps = [];
            $skipped = [];

            foreach ($perubahan as $i => $item) {
                $lamaOk = !$strictQt || in_array($item->old, $qtLamaKeys, true);
                $baruOk = !$strictQt || in_array($item->new, $qtBaruKeys, true);

                if (!$lamaOk || !$baruOk) {
                    $skipped[] = [
                        'step' => $i + 1,
                        'old' => $item->old,
                        'new' => $item->new,
                        'reason' => !$lamaOk
                            ? 'skip seperti job: periode old tidak ada di detail QT lama'
                            : 'skip seperti job: periode new tidak ada di detail QT baru',
                    ];
                    continue;
                }

                $affectedIds = [];
                $collisionBefore = [];
                foreach ($state as $sp) {
                    if ($sp['sim_is_active'] && $sp['sim_periode'] === $item->new && $sp['sim_no_quotation'] === $noQtLama) {
                        $collisionBefore[] = $sp['id'];
                    }
                }

                // Mirror ChangeJadwalJob::remapSamplingPlanPeriodeIfSafe
                $remapped = false;
                if (empty($collisionBefore)) {
                    foreach ($state as &$sp) {
                        if (
                            $sp['sim_is_active']
                            && $sp['sim_no_quotation'] === $noQtLama
                            && $sp['sim_periode'] === $item->old
                        ) {
                            $sp['sim_periode'] = $item->new;
                            $sp['sim_events'][] = "remap {$item->old} -> {$item->new}";
                            $affectedIds[] = $sp['id'];
                            $remapped = true;
                        }
                    }
                    unset($sp);
                } else {
                    foreach ($state as &$sp) {
                        if (
                            $sp['sim_is_active']
                            && $sp['sim_no_quotation'] === $noQtLama
                            && $sp['sim_periode'] === $item->old
                        ) {
                            $sp['sim_events'][] = "SKIP remap {$item->old} -> {$item->new}: target occupied by SP " . implode(',', $collisionBefore);
                            $affectedIds[] = $sp['id'];
                        }
                    }
                    unset($sp);
                }

                $steps[] = [
                    'step' => $i + 1,
                    'action' => $remapped ? 'remap_periode' : 'skip_remap_periode_collision',
                    'old' => $item->old,
                    'new' => $item->new,
                    'affected_sp_ids' => $affectedIds,
                    'target_periode_already_had_active_sp' => !empty($collisionBefore),
                    'existing_sp_ids_on_target_before_remap' => $collisionBefore,
                    'remapped' => $remapped,
                    'creates_duplicate_risk' => false,
                    'note' => !$remapped && !empty($collisionBefore)
                        ? 'Guard aktif: remap di-skip; SP sumber tetap di old lalu biasanya orphan-deactivate jika old tidak ada di new_periodes. SP target dipertahankan.'
                        : null,
                ];
            }

            // Global rename no_quotation (semua row masih no_qt_lama, aktif/nonaktif — job update semua)
            foreach ($state as &$sp) {
                if ($sp['sim_no_quotation'] === $noQtLama) {
                    $sp['sim_no_quotation'] = $noQtBaru;
                    $sp['sim_events'][] = "rename no_quotation {$noQtLama} -> {$noQtBaru}";
                }
            }
            unset($sp);

            $steps[] = [
                'step' => count($steps) + 1,
                'action' => 'rename_no_quotation',
                'old' => $noQtLama,
                'new' => $noQtBaru,
                'affected_sp_ids' => array_column($state, 'id'),
            ];

            // Deactivate periode yang tidak ada di newPeriodes
            $wouldDeactivate = [];
            foreach ($state as &$sp) {
                if (
                    $sp['sim_is_active']
                    && $sp['sim_no_quotation'] === $noQtBaru
                    && !in_array($sp['sim_periode'], $newPeriodes, true)
                ) {
                    $sp['sim_is_active'] = false;
                    $sp['sim_events'][] = 'deactivate: periode tidak ada di new_periodes';
                    $wouldDeactivate[] = [
                        'id' => $sp['id'],
                        'no_document' => $sp['no_document'],
                        'periode_kontrak' => $sp['sim_periode'],
                    ];
                }
            }
            unset($sp);

            $steps[] = [
                'step' => count($steps) + 1,
                'action' => 'deactivate_orphan_periodes',
                'new_periodes' => $newPeriodes,
                'deactivated' => $wouldDeactivate,
            ];

            // Mirror resolveDuplicateActiveSamplingPlans (keep id terkecil)
            $safetyKilled = [];
            $byPeriode = [];
            foreach ($state as $idx => $sp) {
                if (!$sp['sim_is_active'] || $sp['sim_no_quotation'] !== $noQtBaru) {
                    continue;
                }
                $byPeriode[$sp['sim_periode']][] = $idx;
            }
            foreach ($byPeriode as $periode => $indexes) {
                if (count($indexes) <= 1) {
                    continue;
                }
                usort($indexes, function ($a, $b) use ($state) {
                    return ((int) $state[$a]['id']) <=> ((int) $state[$b]['id']);
                });
                $keepIdx = array_shift($indexes);
                foreach ($indexes as $killIdx) {
                    $state[$killIdx]['sim_is_active'] = false;
                    $state[$killIdx]['sim_events'][] = "safety deactivate duplicate periode {$periode} (keep id {$state[$keepIdx]['id']})";
                    $safetyKilled[] = [
                        'id' => $state[$killIdx]['id'],
                        'periode_kontrak' => $periode,
                        'kept_id' => $state[$keepIdx]['id'],
                    ];
                }
            }
            $steps[] = [
                'step' => count($steps) + 1,
                'action' => 'resolve_duplicate_active_sampling_plans',
                'deactivated' => $safetyKilled,
            ];

            $afterDup = $this->blok3CountActiveByPeriode($state);
            $duplicates = array_filter($afterDup, fn ($c) => $c > 1);
            $canDuplicate = !empty($duplicates);

            $claraLike = false;
            $activeAfter = array_values(array_filter($state, fn ($sp) => $sp['sim_is_active']));
            if (count($duplicates) === 1) {
                $dupPeriode = array_key_first($duplicates);
                $dupRows = array_values(array_filter(
                    $activeAfter,
                    fn ($sp) => $sp['sim_periode'] === $dupPeriode
                ));
                if (count($dupRows) === 2) {
                    $docs = array_column($dupRows, 'no_document');
                    $claraLike = (bool) preg_match('/\/(\d+)-\d+$/', $docs[0] ?? '')
                        && (bool) preg_match('/\/(\d+)-\d+$/', $docs[1] ?? '');
                }
            }

            return response()->json([
                'dry_run' => true,
                'persisted' => false,
                'mirror' => 'ChangeJadwalJob::perubahanJadwalKontrakRevisi (status_sp=false) + guard remapSamplingPlanPeriodeIfSafe + resolveDuplicateActiveSamplingPlans',
                'mode' => $mode,
                'strict_qt_check' => $strictQt,
                'no_quotation_lama' => $noQtLama,
                'no_quotation_baru' => $noQtBaru,
                'qt_detail_periodes' => [
                    'lama' => $qtLamaKeys,
                    'baru' => $qtBaruKeys,
                ],
                'perubahan_periode' => $perubahan,
                'skipped_remaps' => $skipped,
                'steps' => $steps,
                'before' => [
                    'active_by_periode' => $beforeDup,
                    'rows' => array_map(fn ($sp) => [
                        'id' => $sp['id'],
                        'no_document' => $sp['no_document'],
                        'no_quotation' => $sp['no_quotation'],
                        'periode_kontrak' => $sp['periode_kontrak'],
                        'is_active' => $sp['is_active'],
                    ], $rows),
                ],
                'after' => [
                    'active_by_periode' => $afterDup,
                    'duplicates' => (object) $duplicates,
                    'would_deactivate' => $wouldDeactivate,
                    'rows' => array_map(fn ($sp) => [
                        'id' => $sp['id'],
                        'no_document' => $sp['no_document'],
                        'no_quotation' => $sp['sim_no_quotation'],
                        'periode_kontrak' => $sp['sim_periode'],
                        'is_active' => $sp['sim_is_active'],
                        'events' => $sp['sim_events'],
                    ], $state),
                ],
                'verdict' => [
                    'can_duplicate' => $canDuplicate,
                    'duplicate_periodes' => array_keys($duplicates),
                    'clara_like_pattern' => $claraLike,
                    'summary' => $canDuplicate
                        ? 'SIMULASI: setelah remap retain, ada periode_kontrak dobel pada SP aktif (job asli akan menulis kondisi ini ke DB).'
                        : 'SIMULASI: tidak ada duplicate periode pada SP aktif setelah alur retain.',
                ],
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'dry_run' => true,
                'persisted' => false,
                'message' => $th->getMessage(),
                'line' => $th->getLine(),
                'file' => $th->getFile(),
            ], 500);
        }
    }

    private function blok3CountActiveByPeriode(array $state): array
    {
        $counts = [];
        foreach ($state as $sp) {
            $active = array_key_exists('sim_is_active', $sp) ? $sp['sim_is_active'] : $sp['is_active'];
            $periode = array_key_exists('sim_periode', $sp) ? $sp['sim_periode'] : $sp['periode_kontrak'];
            if (!$active) {
                continue;
            }
            $counts[$periode] = ($counts[$periode] ?? 0) + 1;
        }
        ksort($counts);
        return $counts;
    }
}
