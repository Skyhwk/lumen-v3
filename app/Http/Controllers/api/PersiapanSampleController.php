<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use Carbon\Carbon;

Carbon::setLocale('id');

use Yajra\DataTables\DataTables;
use Exception;
use App\Jobs\RenderPdfPersiapanSample;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

use App\Models\{
    OrderDetail,
    MasterKaryawan,
    QuotationKontrakH,
    QuotationNonKontrak,
    PersiapanSampelHeader,
    PersiapanSampelDetail,
    KonfigurasiPraSampling,
    QrDocument,
    JobTask,
    Jadwal
};

use App\Http\Controllers\api\RekapSampelController;
use App\Services\SyncPersiapanService;
use App\Services\SamplerTrackingService;
use App\Services\JadwalServices;

class PersiapanSampleController extends Controller
{
    
    public function indexRekapan(Request $request)
    {
        try {
            $periode_awal = Carbon::parse($request->periode_awal); // format dari frontend YYYY-MM
            $periode_akhir = Carbon::parse($request->periode_akhir)->endOfMonth(); // mengambil tanggal terakhir dari bulan terpilih
            
            $interval = $periode_awal->diff($periode_akhir);

            if ($interval->days > 31)
                return response()->json(['message' => 'Periode tidak boleh lebih dari 1 bulan'], 403);
            $myPrivileges = $this->privilageCabang;
            $isOrangPusat = in_array("0", $myPrivileges);
            $query = OrderDetail::query();
            if (!$isOrangPusat) {
                $query->whereHas('orderHeader.samplingPlan.jadwal', function ($q) use ($myPrivileges) {
                    $q->whereIn('id_cabang', $myPrivileges);
                });
            }
            $data = $query->with([
                'orderHeader:id,tanggal_order,nama_perusahaan,konsultan,no_document,alamat_sampling,nama_pic_order,nama_pic_sampling,no_tlp_pic_sampling,jabatan_pic_sampling,jabatan_pic_order,is_revisi',
                'orderHeader.samplingPlan',
                'orderHeader.samplingPlan.jadwal' => function ($q) use ($isOrangPusat, $myPrivileges) {
                    $q->select([
                        'id_sampling', 'kategori', 'tanggal', 'durasi', 'jam_mulai', 'jam_selesai', 'id_cabang',
                        DB::raw('GROUP_CONCAT(DISTINCT sampler SEPARATOR ",") AS sampler')
                    ])
                    ->where('is_active', true)
                    ->groupBy(['id_sampling', 'kategori', 'tanggal', 'durasi', 'jam_mulai', 'jam_selesai', 'id_cabang']);
                    if (!$isOrangPusat) {
                        $q->whereIn('id_cabang', $myPrivileges);
                    }
                }
            ])
                ->select(['id_order_header', 'no_order', 'kategori_2', 'kategori_3', 'periode', 'tanggal_sampling'])
                ->where('is_active', true)
                // ->where('order_detail.no_order', 'IAAI012502')
                ->whereBetween('tanggal_sampling', [
                    $request->periode_awal,
                    $request->periode_akhir
                ])
                ->groupBy(['id_order_header', 'no_order', 'kategori_2', 'kategori_3', 'periode', 'tanggal_sampling']);

            $data = $data->get()->toArray();

            $formattedData = array_reduce($data, function ($carry, $item) use($isOrangPusat,$myPrivileges) {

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
                    $cabangId = $schedule['id_cabang'] ?? null;
                    if (!$isOrangPusat && !in_array($cabangId, $myPrivileges)) {
                        continue;
                    }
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
            return DataTables::of(collect($finalResult))
                // Global search
                ->filter(function ($item) use ($request) {
                    $keyword = $request->input('search.value');

                    if (!$keyword)
                        return true;

                    $fieldsToSearch = [
                        'nomor_quotation',
                        'nama_perusahaan',
                        'periode',
                        'jadwal'
                    ];

                    foreach ($fieldsToSearch as $field) {
                        if (!empty($item->$field) && stripos($item->$field, $keyword) !== false) {
                            return true;
                        }
                    }

                    return false;
                })
                // Column search
                ->filter(function ($item) use ($request) {
                    $columns = $request->input('columns', []);

                    foreach ($columns as $column) {
                        $colName = $column['name'] ?? null;
                        $colValue = trim($column['search']['value'] ?? '');

                        if ($colName && $colValue) {
                            $field = $item->$colName ?? '';

                            if ($colName === 'periode') {
                                try {
                                    $parsed = Carbon::parse($field)->translatedFormat('F Y');
                                    if (stripos($parsed, $colValue) === false) {
                                        return false;
                                    }
                                } catch (Exception $e) {
                                    return false;
                                }
                            } elseif ($colName === 'jadwal') {
                                try {
                                    $parsed = Carbon::parse($field)->format('d/m/Y');
                                    if (stripos($parsed, $colValue) === false) {
                                        return false;
                                    }
                                } catch (Exception $e) {
                                    return false;
                                }
                            } else {
                                if (stripos($field, $colValue) === false) {
                                    return false;
                                }
                            }
                        }
                    }

                    return true;
                }, true)
                ->make(true);
        } catch (Exception $ex) {
            return response()->json([
                'message' => $ex->getMessage(),
                'line' => $ex->getLine(),
            ], 500);
        }
    } 
    public function indexV(Request $request)
    {
        try {
            $periode_awal = Carbon::parse($request->periode_awal); // format dari frontend YYYY-MM
            $periode_akhir = Carbon::parse($request->periode_akhir)->endOfMonth(); // mengambil tanggal terakhir dari bulan terpilih
            
            $interval = $periode_awal->diff($periode_akhir);

            if ($interval->days > 31)
                return response()->json(['message' => 'Periode tidak boleh lebih dari 1 bulan'], 403);

            $data = OrderDetail::with([
                'orderHeader:id,tanggal_order,nama_perusahaan,konsultan,no_document,alamat_sampling,nama_pic_order,nama_pic_sampling,no_tlp_pic_sampling,jabatan_pic_sampling,jabatan_pic_order,is_revisi',
                'orderHeader.samplingPlan',
                'orderHeader.samplingPlan.jadwal' => function ($q) {
                    $q->select(['id_sampling', 'kategori', 'tanggal', 'durasi', 'jam_mulai', 'jam_selesai', 'id_cabang', DB::raw('GROUP_CONCAT(DISTINCT sampler SEPARATOR ",") AS sampler')])
                        ->where('is_active', true)
                        ->groupBy(['id_sampling', 'kategori', 'tanggal', 'durasi', 'jam_mulai', 'jam_selesai', 'id_cabang']);
                }
            ])
                ->select(['id_order_header', 'no_order', 'kategori_2', 'kategori_3', 'periode', 'tanggal_sampling'])
                ->where('is_active', true)
                // ->where('order_detail.no_order', 'IAAI012502')
                ->whereBetween('tanggal_sampling', [
                    $request->periode_awal,
                    $request->periode_akhir
                ])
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
            return DataTables::of(collect($finalResult))
                // Global search
                ->filter(function ($item) use ($request) {
                    $keyword = $request->input('search.value');

                    if (!$keyword)
                        return true;

                    $fieldsToSearch = [
                        'nomor_quotation',
                        'nama_perusahaan',
                        'periode',
                        'jadwal'
                    ];

                    foreach ($fieldsToSearch as $field) {
                        if (!empty($item->$field) && stripos($item->$field, $keyword) !== false) {
                            return true;
                        }
                    }

                    return false;
                })
                // Column search
                ->filter(function ($item) use ($request) {
                    $columns = $request->input('columns', []);

                    foreach ($columns as $column) {
                        $colName = $column['name'] ?? null;
                        $colValue = trim($column['search']['value'] ?? '');

                        if ($colName && $colValue) {
                            $field = $item->$colName ?? '';

                            if ($colName === 'periode') {
                                try {
                                    $parsed = Carbon::parse($field)->translatedFormat('F Y');
                                    if (stripos($parsed, $colValue) === false) {
                                        return false;
                                    }
                                } catch (Exception $e) {
                                    return false;
                                }
                            } elseif ($colName === 'jadwal') {
                                try {
                                    $parsed = Carbon::parse($field)->format('d/m/Y');
                                    if (stripos($parsed, $colValue) === false) {
                                        return false;
                                    }
                                } catch (Exception $e) {
                                    return false;
                                }
                            } else {
                                if (stripos($field, $colValue) === false) {
                                    return false;
                                }
                            }
                        }
                    }

                    return true;
                }, true)
                ->make(true);
        } catch (Exception $ex) {
            return response()->json([
                'message' => $ex->getMessage(),
                'line' => $ex->getLine(),
            ], 500);
        }
    }
    public function indexPersiapan(Request $request)
    {
        
        try {
            $existingWork = DB::table('persiapan_sampel_header')
            ->select('no_order', 'tanggal_sampling', 'sampler_jadwal')
            ->where('is_active', true)
            ->whereBetween('tanggal_sampling', [$request->periode_awal, $request->periode_akhir])
            ->get();
            $doneList = [];
            // LOOPING PERTAMA: Membangun Daftar Orang yang Sudah Selesai
            foreach ($existingWork as $row) {
                // PENTING: Pecah nama di sini juga! 
                // Karena di tabel persiapan mungkin tersimpan "Adji, Fajrul" dalam satu baris
                $headerSamplers = explode(',', $row->sampler_jadwal ?? '');

                foreach ($headerSamplers as $name) {
                    $cleanName = strtolower(trim($name));
                    if (empty($cleanName)) continue;

                    // Kuncinya: Order + Tanggal + Nama Orang
                    $key = sprintf('%s|%s|%s', 
                        trim($row->no_order), 
                        trim($row->tanggal_sampling), 
                        $cleanName
                    );
                    $doneList[$key] = true;
                }
            }
            // 1. Ambil Data (Eager Loading Optimized)
            $myPrivileges = $this->privilageCabang; // Contoh: ["1", "4"] atau ["4"]
            $isOrangPusat = in_array("0", $myPrivileges);

            $query =OrderDetail::query();
            /* if (!$isOrangPusat) {
                $query->whereHas('orderHeader.samplingPlan.jadwal', function ($q) use ($myPrivileges) {
                    $q->where('is_active',true);
                    $q->whereIn('id_cabang', $myPrivileges);
                });
            } */
           $query->whereHas('orderHeader.samplingPlan.jadwal', function($q) use ($request, $myPrivileges, $isOrangPusat) {
                $q->where('is_active', true)
                ->whereColumn('tanggal', 'order_detail.tanggal_sampling'); // Match dates at DB level

                if (!$isOrangPusat) {
                    $q->whereIn('id_cabang', $myPrivileges);
                }
            });
            $data = $query->with([
                'orderHeader' => function ($q) {
                    $q->select([
                        'id', 'tanggal_order', 'nama_perusahaan', 'konsultan', 'no_document', 
                        'alamat_sampling', 'nama_pic_order', 'nama_pic_sampling', 
                        'no_tlp_pic_sampling', 'jabatan_pic_sampling', 'jabatan_pic_order', 'is_revisi'
                    ]);
                },
                'orderHeader.samplingPlan' => function ($q) {
                    $q->select(['id', 'periode_kontrak', 'quotation_id', 'status_quotation', 'is_active'])
                    ->where('is_active', true);
                },
                'orderHeader.samplingPlan.jadwal' => function ($q) use ($isOrangPusat, $myPrivileges) {
                    
                    $q->select([
                        'id_sampling', 'kategori', 'tanggal', 'durasi', 'jam_mulai', 'jam_selesai', 'id_cabang',
                        // Teknik GROUP_CONCAT ini sangat bagus untuk performa! Pertahankan.
                        DB::raw('GROUP_CONCAT(DISTINCT sampler SEPARATOR ",") AS sampler')
                    ])
                    ->where('is_active', true)
                    ->groupBy(['id_sampling', 'kategori', 'tanggal', 'durasi', 'jam_mulai', 'jam_selesai', 'id_cabang']);
                    if (!$isOrangPusat) {
                        $q->whereIn('id_cabang', $myPrivileges);
                    }
                    
                    // LOGIC PENYEMPURNAAN DI DALAM EAGER LOAD
                    // Jika Orang Pusat: Biarkan dia melihat semua (atau filter jika ada request spesifik).
                    // Jika Orang Cabang: PAKSA filter di sini juga untuk memastikan konsistensi.
                    
                }
            ])
            ->select(['id_order_header', 'no_order', 'kategori_1', 'kategori_2', 'kategori_3', 'periode', 'tanggal_sampling'])
            ->where('is_active', true)
            ->whereBetween('tanggal_sampling', [$request->periode_awal, $request->periode_akhir])
            ->get();

            // 2. Mapping Manual (High Performance PHP Array)
            $cabangMap = [
                1 => 'HEAD OFFICE',
                4 => 'RO-KARAWANG',
                5 => 'RO-PEMALANG'
            ];

            $groupedData = [];

            foreach ($data as $item) {
                // Early exit jika relasi tidak lengkap
                if (!$item->orderHeader || $item->orderHeader->sampling->isEmpty()) {continue;}
                $orderHeader = $item->orderHeader;
                $periode = $item->periode ?? '';
                $targetPlan = null;
                // Prioritas 1: Cari yang periodenya COCOK
                if ($periode) {
                    $targetPlan = $orderHeader->sampling->firstWhere('periode_kontrak', $periode);
                }
                
                // Prioritas 2: Jika tidak ada periode spesifik, atau tidak ketemu, ambil yang pertama
                if (!$targetPlan) {
                    $targetPlan = $orderHeader->sampling->first();
                }

                // Validasi keberadaan jadwal
                if (!$targetPlan || $targetPlan->jadwal->isEmpty()) {
                    continue;
                }

                // Cache info JSON untuk efisiensi
                $infoPendukung = json_encode([
                    'nama_pic_order'       => $orderHeader->nama_pic_order,
                    'nama_pic_sampling'    => $orderHeader->nama_pic_sampling,
                    'no_tlp_pic_sampling'  => $orderHeader->no_tlp_pic_sampling,
                    'jabatan_pic_sampling' => $orderHeader->jabatan_pic_sampling,
                    'jabatan_pic_order'    => $orderHeader->jabatan_pic_order
                ]);

                $infoSampling = json_encode([
                    'id_request'       => $targetPlan->quotation_id,
                    'status_quotation' => $targetPlan->status_quotation
                ]);

                // Loop Jadwal
                foreach ($targetPlan->jadwal as $schedule) {
                    if (!$isOrangPusat && !in_array($schedule->id_cabang, $this->privilageCabang)) {
                        continue; 
                    }
                    // Strict check: Tanggal jadwal HARUS sama dengan tanggal sampling di OrderDetail
                    if ($schedule->tanggal !== $item->tanggal_sampling) {
                        continue;
                    }
                     // LOGIKA FILTER DETIL (ATOMIC CHECK)
                    // 2. Cek Satu Per Satu (ABSENSI)
                    $currentSamplers = explode(',', $schedule->sampler ?? '');
                    $pendingSamplers = [];
                    foreach ($currentSamplers as $singleSampler) {
                        $cleanTargetName = strtolower(trim($singleSampler));
                        if (empty($cleanTargetName)) continue;

                        $checkKey = sprintf('%s|%s|%s', 
                            trim($item->no_order), 
                            trim($schedule->tanggal), 
                            $cleanTargetName
                        );

                        // Logic: Jika TIDAK ADA di doneList, berarti dia BELUM selesai -> Masukkan ke pending
                        if (!isset($doneList[$checkKey])) {
                            $pendingSamplers[] = trim($singleSampler);
                        }
                    }
                    // 3. Keputusan Akhir untuk Row Ini
                    // Jika pending kosong, berarti SEMUA orang di jadwal ini sudah selesai -> HILANGKAN ROW
                    if (empty($pendingSamplers)) {
                        continue; 
                    }

                    // 4. Update Tampilan Sampler
                    // Jika aslinya 3 orang, tapi "Adji" sudah selesai, maka implode ulang sisa 2 orang saja.
                    // Sehingga nanti pas di Grouping, yang muncul hanya yang belum selesai.
                    $schedule->sampler = implode(',', $pendingSamplers);

                    $kategoriList = json_decode($schedule->kategori, true) ?? [];
                    $kategoriList = array_values(array_filter(array_map('trim', is_array($kategoriList) ? $kategoriList : [])));
                    sort($kategoriList);
                    $kategori = implode(',', $kategoriList);
                    $namaCabang = $cabangMap[$schedule->id_cabang] ?? 'HEAD OFFICE (Default)';

                    // Pecah tim (parsial) = jam sama, kategori berbeda → row terpisah.
                    // Satu tim (beberapa baris jadwal per sampler, kategori sama) → gabung nama sampler.
                    // Jangan pakai nama sampler di kunci grouping.
                    $key = $orderHeader->no_document . '|' .
                        $item->no_order . '|' .
                        $schedule->tanggal . '|' .
                        $schedule->id_cabang . '|' .
                        $schedule->jam_mulai . '|' .
                        $kategori;

                    if (isset($groupedData[$key])) {
                        $existingSamplers = explode(',', $groupedData[$key]['sampler']);
                        $newSamplers = explode(',', $schedule->sampler ?? '');
                        $merged = array_unique(array_merge($existingSamplers, $newSamplers));
                        $groupedData[$key]['sampler'] = implode(',', array_filter($merged));

                        $existingKategori = array_filter(array_map('trim', explode(',', $groupedData[$key]['kategori'] ?? '')));
                        $mergedKategori = array_unique(array_merge($existingKategori, $kategoriList));
                        sort($mergedKategori);
                        $groupedData[$key]['kategori'] = implode(',', $mergedKategori);
                    } else {
                        $groupedData[$key] = [
                            'nomor_quotation'    => $orderHeader->no_document ?? '',
                            'nama_perusahaan'    => $orderHeader->nama_perusahaan ?? '',
                            'status_sampling'    => $item->kategori_1 ?? '',
                            'periode'            => $periode,
                            'jadwal'             => $schedule->tanggal,
                            'kategori'           => $kategori,
                            'sampler'            => $schedule->sampler ?? '',
                            'no_order'           => $item->no_order ?? '',
                            'alamat_sampling'    => $orderHeader->alamat_sampling ?? '',
                            'konsultan'          => $orderHeader->konsultan ?? '',
                            'info_pendukung'     => $infoPendukung,
                            'jadwal_jam_mulai'   => $schedule->jam_mulai,
                            'jadwal_jam_selesai' => $schedule->jam_selesai,
                            'info_sampling'      => $infoSampling,
                            'is_revisi'          => $orderHeader->is_revisi,
                            'nama_cabang'        => $namaCabang,
                        ];
                    }
                }
            }

            // 3. Return ke DataTables (Collection Client Side)
            // Karena data sudah berupa Array, kita bungkus dengan collect()
            return DataTables::of(collect(array_values($groupedData)))
                ->make(true);

        } catch (\Exception $ex) {
            return response()->json([
                'message' => $ex->getMessage(),
                'line' => $ex->getLine()
            ], 500);
        }
    }
    public function preview(Request $request)
    {   
        
        try {
            $tipe = explode("/", $request->no_document)[1] ?? null;
            $jadwal = [];
            $perdiem = null;

            // --- 1. Tentukan sumber data (QT / QTC) ---
            if ($tipe === "QT") {
                $perdiem = QuotationNonKontrak::with(['sampling', 'order'])
                    ->where('no_document', $request->no_document)
                    ->first();
            } elseif ($tipe === "QTC") {
                $perdiem = QuotationKontrakH::with(['sampling', 'order'])
                    ->where('no_document', $request->no_document)
                    ->first();
            }

            if (!$perdiem || !$perdiem->order) {
                return response()->json(['message' => "Order dengan No. Quotation $request->no_document tidak ditemukan"], 401);
            }

            if ($perdiem->order->is_revisi) {
                return response()->json(['message' => "Order dengan No. Quotation $request->no_document sedang dalam proses revisi"], 401);
            }

            // --- 2. Validasi Jadwal ---
            foreach ($perdiem->sampling ?? [] as $sampling) {
                if (!$sampling->jadwal) {
                    return response()->json(['message' => "Jadwal tidak ditemukan di periode " . ($sampling->periode_kontrak ?? '')], 401);
                }
                $jadwal = array_merge($jadwal, $sampling->jadwal->pluck('tanggal')->toArray());
            }
            $jadwal = array_values(array_unique($jadwal));
            sort($jadwal);

            // --- 3. Ambil OrderDetail ---
            $orderD = $perdiem->order->orderDetail()
                ->where('periode', $request->periode ?: null)
                ->when(is_array($request->no_sampel), fn($q) => $q->whereIn('no_sampel', $request->no_sampel),
                    fn($q) => $q->where('no_sampel', $request->no_sampel)
                );

            // Sync Persiapan
            $syncPersiapan = new SyncPersiapanService();
            $syncPersiapan->sync($request->no_sampel);

            // --- 4. Cek jika ada persiapan kosong ---
            // $queryCek = OrderDetail::where('is_active', 1)
            //     ->where('no_order', $request->no_order)
            //     ->when($request->periode, fn($q) => $q->where('periode', $request->periode))
            //     ->whereNotIn('parameter', ['309;Pencahayaan', '268;Kebisingan', '318;Psikologi', '230;Ergonomi'])
            //     ->where('persiapan', '[]');

            // if ($queryCek->exists()) {
            //     $newRequest = new Request([
            //         'no_order' => $request->no_order,
            //         'periode' => $request->periode,
            //         'collectionContain' => $queryCek->get()
            //     ]);
            //     $orderD = RekapSampelController::generatePersiapan($newRequest);
            // }

            $orderD = $orderD->whereIn('no_sampel', (array)$request->no_sampel)->get();

            // --- 5. Mapping kategori botol ---
            $kategoriMapping = [
                '1-Air' => 'air',
                '4-Udara' => 'udara',
                '5-Emisi' => 'emisi',
                '6-Padatan' => 'padatan'
            ];

            $dataBotolGrouped = [];
            foreach ($orderD as $val) {
                $kategori = $val->kategori_2;
                if (!isset($kategoriMapping[$kategori])) continue;

                $no_sampel = $val->no_sampel;
                $dataBotolGrouped[$no_sampel]['no_sampel'] = $no_sampel;
                $dataBotolGrouped[$no_sampel]['kategori'][$kategori] ??= [];

                if ($kategori === '1-Air') {
                    foreach (json_decode($val->persiapan, true) ?? [] as $item) {
                        $type = $item['type_botol'];
                        $rumus = self::rumus($kategori, $item, $type);
                        $dataBotolGrouped[$no_sampel]['kategori'][$kategori][$type]['disiapkan'] = 
                            ($dataBotolGrouped[$no_sampel]['kategori'][$kategori][$type]['disiapkan'] ?? 0) + ($rumus['data_par'][0]['jumlah'] ?? 0);
                        $dataBotolGrouped[$no_sampel]['kategori'][$kategori][$type]['buffer'] = 
                            ($dataBotolGrouped[$no_sampel]['kategori'][$kategori][$type]['buffer'] ?? 0) + ($rumus['jmlh_label'] ?? 0);
                    }
                } else {
                    $cek = KonfigurasiPraSampling::whereIn('parameter', json_decode($val->parameter, true) ?? [])
                        ->where('is_active', 1)->get();
                    foreach ($cek as $conf) {
                        $param = explode(';', $conf->parameter)[1] ?? $conf->parameter;
                        $rumus = self::rumus($kategori, null, $conf->parameter);
                        $dataBotolGrouped[$no_sampel]['kategori'][$kategori][$param]['disiapkan'] =
                            ($dataBotolGrouped[$no_sampel]['kategori'][$kategori][$param]['disiapkan'] ?? 0) + ($rumus['data_par'][0]['jumlah'] ?? 0);
                        $dataBotolGrouped[$no_sampel]['kategori'][$kategori][$param]['buffer'] =
                            ($dataBotolGrouped[$no_sampel]['kategori'][$kategori][$param]['buffer'] ?? 0) + ($rumus['jmlh_label'] ?? 0);
                    }
                }
            }

            // --- 6. Reformating sesuai kategori ---
            $grouped = ['air'=>[], 'udara'=>[], 'emisi'=>[], 'padatan'=>[]];
            foreach ($dataBotolGrouped as $item) {
                foreach ($item['kategori'] as $kategori => $params) {
                    $key = $kategoriMapping[$kategori];
                    $grouped[$key][] = ['no_sampel' => $item['no_sampel'], 'parameters' => $params];
                }
            }

            // --- 7. Ambil data psDetail jika ada ---
            $psHeader = PersiapanSampelHeader::with([
                    'psDetail' => fn($q) => $q->whereIn('no_sampel', (array)$request->no_sampel)
                ])
                ->where('no_quotation', $request->no_document)
                ->where('no_order', $request->no_order)
                ->where('is_active', 1)
                ->whereHas('psDetail', fn($q) =>
                    $q->whereIn('no_sampel', (array)$request->no_sampel)
                    ->where('is_active', 0)
                )
                ->first();
            $psDetail = $psHeader ? $psHeader->psDetail->map(fn($item) => [
                'no_sampel' => $item->no_sampel,
                'parameters' => json_decode($item->parameters, true)
            ])->toArray() : [];
            
            // Gabungkan dengan data baru yang belum ada
            $existing = array_column($psDetail, 'no_sampel');
            $noSampelNew = collect(array_merge(...array_values($grouped)))->pluck('no_sampel')->toArray();

            $noSampelNew = array_diff($noSampelNew, $existing);
            
            foreach ($grouped as $kategori => $value) {
                
                $filteredValue = array_filter($value, function($item) use ($noSampelNew) {
                    return in_array($item['no_sampel'], $noSampelNew);
                });

                if(!empty($filteredValue)){
                    $reformat = array_map(function($item) use ($kategori) {
                        return [
                            'no_sampel' => $item['no_sampel'],
                            'parameters' => [$kategori => $item['parameters']]
                        ];
                    }, $filteredValue);
                    $psDetail = array_merge($psDetail, $reformat);

                }
            }
            
            return response()->json([
                'masker' => $perdiem->perdiem_jumlah_orang,
                'air' => $grouped['air'],
                'udara' => $grouped['udara'],
                'emisi' => $grouped['emisi'],
                'padatan' => $grouped['padatan'],
                'allData' => $psDetail
            ], 200);

        } catch (Exception $e) {
            return response()->json([
                'message' => "Error " . $e->getMessage() . " on " . $e->getFile() . " in Line " . $e->getLine(),
                'line' => $e->getLine()
            ], 500);
        }
    }


    private function rumus($kategori, $botol, $parameter)
    {
        try {
            $dat = explode("-", $kategori);
            $jmlh_label = 0;
            $data_par = []; // Pastikan selalu array

            if ($dat[0] == 1) {
                $volume = floatval($botol['volume']);
                $type_botol = $botol['type_botol'];

                if (str_contains($type_botol, 'M100')) {
                    $kon = ceil($volume / 100);
                } elseif (str_contains($type_botol, 'HNO3')) {
                    if ($volume >= 500) {
                        $kon = 1; // force 1 bcz ketentuan baru maksimal 500ml doang (sebotol)
                    } else {
                        $kon = ceil($volume / 500);
                    }
                } else {
                    $kon = ceil($volume / 1000);
                }

                $jmlh_label = $kon * 2;
                $data_par[] = ['param' => $type_botol, 'jumlah' => $kon]; // Selalu array numerik

            } elseif (in_array($dat[0], [6, 5, 4])) {
                $cek = KonfigurasiPraSampling::where('parameter', $parameter)->first();
                if ($cek) {
                    $jumlah = $cek->ketentuan + 1;
                    $jmlh_label = $jumlah;
                    $data_par[] = ['param' => $parameter, 'jumlah' => $cek->ketentuan]; // Selalu array numerik
                }
            } else {
                $jmlh_label = "-";
                $data_par = []; // Ubah menjadi array kosong agar tetap bisa diakses tanpa error
            }

            return [
                'jmlh_label' => $jmlh_label,
                'data_par' => $data_par,
            ];
        } catch (Exception $ex) {
            throw $ex;
        }
    }

    public function pdf(Request $request)
    {
        $dataList = PersiapanSampelHeader::where('no_order', $request->no_order)
            // ->where('no_quotation', $request->nomor_quotation)
            // ->where('tanggal_sampling', $request->tanggal_sampling)
            ->where('is_active', 1)
            ->get();
        // dd($dataList);
        $psh = $dataList->first(function ($item) use ($request) {
            $noSampelDb = json_decode($item->no_sampel, true) ?? [];
            if (!$noSampelDb) return false;

            return count(array_intersect($noSampelDb, $request->no_sampel)) === count($noSampelDb);
        });

        if (!$psh)
            return response()->json(['message' => 'Sampel belum disiapkan pdf'], 404);

        return response()->json([$psh->filename], 200);
    }

    private function getRomanMonth($month)
    {
        return ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'][$month - 1];
    }

    private function getDocumentNumber()
    {
        $latestPSH = PersiapanSampelHeader::where('is_active', 1)->orderBy('id', 'desc')->latest()->first();

        return 'ISL/PS/' . date('y') . '-' . $this->getRomanMonth(date('m')) . '/' . sprintf('%04d', $latestPSH ? $latestPSH->id + 1 : 1);
    }

    private function findMatchingPersiapanHeaderIds(Request $request): array
    {
        $periode = trim((string) $request->periode);
        $query = PersiapanSampelHeader::where('is_active', 1)
            ->where('tanggal_sampling', $request->tanggal_sampling)
            ->where(function ($quotation) use ($request) {
                $quotation->where('no_quotation', $request->no_quotation);
                if (!empty($request->no_order)) {
                    $quotation->orWhere(function ($sameOrder) use ($request) {
                        $sameOrder->where('no_order', $request->no_order)
                            ->where(function ($emptyQuotation) {
                                $emptyQuotation->whereNull('no_quotation')->orWhere('no_quotation', '');
                            });
                    });
                }
            })
            ->orderBy('id')
            ->lockForUpdate();
        if ($periode === '') {
            $query->where(function ($inner) {
                $inner->whereNull('periode')->orWhere('periode', '')->orWhereRaw("TRIM(periode) = ''");
            });
        } else {
            $query->whereRaw('TRIM(periode) = ?', [$periode]);
        }

        $wantedSampler = $this->normalizeSamplerList($request->sampler_jadwal);
        $wantedNoSampel = $this->resolveRequestNoSampelList($request);

        return $query->get()
            ->filter(function ($header) use ($wantedSampler, $wantedNoSampel) {
                if ($this->normalizeSamplerList($header->sampler_jadwal) !== $wantedSampler) {
                    return false;
                }

                return $this->persiapanNoSampelScopeMatches($header->no_sampel, $wantedNoSampel);
            })
            ->pluck('id')
            ->unique()
            ->values()
            ->all();
    }

    /** Scope persiapan = set no_sampel dari kategori jadwal / detail (Psikologi vs Ergonomi terpisah). */
    private function resolveRequestNoSampelList(Request $request): array
    {
        if (!empty($request->kategori_jadwal)) {
            $konversi = strpos($request->kategori_jadwal, ',') !== false
                ? explode(',', $request->kategori_jadwal)
                : [$request->kategori_jadwal];

            return array_map(function ($item) use ($request) {
                $parts = explode(' - ', trim($item));
                $kode = isset($parts[1]) ? trim($parts[1]) : trim($item);

                return trim((string) $request->no_order) . '/' . $kode;
            }, $konversi);
        }

        if (!empty($request->all_category)) {
            $all = $request->all_category;

            return is_array($all) ? $all : [$all];
        }

        if (!empty($request->detail) && is_array($request->detail)) {
            return array_keys($request->detail);
        }

        return [];
    }

    private function normalizeNoSampelList($samples): array
    {
        if (is_string($samples)) {
            $decoded = json_decode($samples, true);
            $samples = is_array($decoded) ? $decoded : [$samples];
        }

        $samples = array_map(static function ($s) {
            return trim(str_replace('\\/', '/', (string) $s));
        }, (array) $samples);

        $samples = array_values(array_unique(array_filter($samples, static function ($s) {
            return $s !== '';
        })));
        sort($samples);

        return $samples;
    }

    private function persiapanNoSampelScopeMatches($headerNoSampelJson, array $wantedNoSampel): bool
    {
        $wanted = $this->normalizeNoSampelList($wantedNoSampel);
        if ($wanted === []) {
            return false;
        }

        $stored = $this->normalizeNoSampelList(json_decode($headerNoSampelJson ?? 'null', true) ?? []);

        return $stored === $wanted;
    }

    /**
     * True jika dua set no_sampel saling terkait (identik / overlap / subset).
     * False jika disjoint → pecah parsial tim sama, tanggal sama, sampel beda (case 3).
     */
    private function persiapanNoSampelSetsRelated($headerNoSampelJson, array $wantedNoSampel): bool
    {
        $wanted = $this->normalizeNoSampelList($wantedNoSampel);
        $stored = $this->normalizeNoSampelList(json_decode($headerNoSampelJson ?? 'null', true) ?? []);
        if ($wanted === [] || $stored === []) {
            return false;
        }

        return count(array_intersect($stored, $wanted)) > 0;
    }

    private function normalizeSamplerList($sampler): array
    {
        $names = array_map(function ($name) {
            return strtolower(trim(preg_replace('/\s+/', ' ', (string) $name)));
        }, explode(',', (string) $sampler));
        $names = array_values(array_filter($names, function ($name) {
            return $name !== '';
        }));
        sort($names);

        return $names;
    }

    private function collapseDuplicatePersiapanHeaders(Request $request, PersiapanSampelHeader $current): PersiapanSampelHeader
    {
        $ids = $this->findMatchingPersiapanHeaderIds($request);
        if (count($ids) <= 1) {
            return $current;
        }

        $rows = PersiapanSampelHeader::whereIn('id', $ids)->orderBy('id')->get();
        $keeper = $rows->first(function ($header) {
            return !is_null($header->detail_bas_documents);
        }) ?: $rows->firstWhere('id', $current->id) ?: $rows->last();

        if ((int) $keeper->id !== (int) $current->id) {
            $keeper->no_order = $current->no_order;
            $keeper->no_quotation = $current->no_quotation;
            $keeper->tanggal_sampling = $current->tanggal_sampling;
            $keeper->nama_perusahaan = $current->nama_perusahaan;
            $keeper->no_sampel = $current->no_sampel;
            $keeper->periode = $current->periode;
            $keeper->sampler_jadwal = $current->sampler_jadwal;
            foreach (['plastik_benthos', 'media_petri_dish', 'media_tabung', 'masker', 'sarung_tangan_karet', 'sarung_tangan_bintik', 'tambahan', 'analis_berangkat', 'sampler_berangkat', 'analis_pulang', 'sampler_pulang'] as $field) {
                $keeper->$field = $current->$field;
            }
            $keeper->is_active = 1;
            $keeper->updated_by = $this->karyawan;
            $keeper->updated_at = Carbon::now();
            $keeper->save();
        }

        $removeIds = $rows->pluck('id')->filter(function ($id) use ($keeper) {
            return (int) $id !== (int) $keeper->id;
        })->values()->all();
        if ($removeIds) {
            // Tanggal+sampler sama (match set yang sama) → amankan BAS/CS ke keeper sebelum nonaktif.
            foreach ($rows as $row) {
                if ((int) $row->id === (int) $keeper->id) {
                    continue;
                }
                $this->copyBasDocumentsIfSameDayTeam($keeper, $row);
            }

            PersiapanSampelHeader::whereIn('id', $removeIds)->update([
                'is_active' => 0,
                'updated_by' => $this->karyawan,
            ]);
            PersiapanSampelDetail::whereIn('id_persiapan_sampel_header', $removeIds)->update([
                'is_active' => 0,
            ]);
        }

        return $keeper->fresh();
    }

    private function saveHeader(Request $request)
    {
        
        try {
            $psh = null;
            $noSampel = isset($request->all_category) && !empty($request->all_category) ? $request->all_category : (isset($request->detail) && !empty($request->detail) ? array_keys($request->detail) : []);
            $modeUpdate = false;
            $existingPsd = $this->findMatchingPersiapanHeaderIds($request);
            $jumlahHeader = count($existingPsd);
            
           
            if ($jumlahHeader == 1) {
                // Jika hanya ada 1 header aktif, update detail yang tidak ada dalam request
                PersiapanSampelDetail::whereNotIn('no_sampel', $noSampel)
                    ->whereIn('id_persiapan_sampel_header', $existingPsd)
                    ->update([
                        'is_active'  => 0,
                        'deleted_by' => $this->karyawan,
                        'deleted_at' => Carbon::now(),
                    ]);

                $psh = PersiapanSampelHeader::find($existingPsd[0]);
            } else if ($jumlahHeader > 1) {
                 
                // Jika ada banyak header, pilih yang memiliki detail_bas_document
                $getHeaderFix = PersiapanSampelHeader::where('is_active', 1)
                    ->whereIn('id', $existingPsd)
                    ->whereNotNull('detail_bas_documents')
                    ->first();

                if ($getHeaderFix) {
                    $idHeader = $getHeaderFix->id;
                    $arrayToRemove = array_diff($existingPsd, [$idHeader]);
                } else {
                    // Ambil header terakhir jika tidak ada detail_bas_document
                    $idHeader = end($existingPsd);
                    $arrayToRemove = array_slice($existingPsd, 0, -1);
                }

                // Nonaktifkan header & detail yang tidak dipakai
                PersiapanSampelHeader::whereIn('id', $arrayToRemove)->update(['is_active' => 0]);
                PersiapanSampelDetail::whereIn('id_persiapan_sampel_header', $arrayToRemove)
                    ->update(['is_active' => 0]);

                $psh = PersiapanSampelHeader::find($idHeader);
            }
            
            if (!$psh) {
                $psh = new PersiapanSampelHeader(); 
                $psh->no_document = $this->getDocumentNumber(); 
                $psh->sampler_jadwal = $request->sampler_jadwal;
                $psh->created_by = $this->karyawan; 
                $psh->created_at = Carbon::now();
            } else {
                $modeUpdate = true;
            }

            // Data yang diisi langsung
            $fillable = [
                'no_order', 'no_quotation', 'tanggal_sampling', 'nama_perusahaan',
                'analis_berangkat', 'sampler_berangkat', 'analis_pulang', 'sampler_pulang',
            ];
            $psh->fill($request->only($fillable));

            // Field JSON
            $jsonFields = [
                'plastik_benthos', 'media_petri_dish', 'media_tabung',
                'masker', 'sarung_tangan_karet', 'sarung_tangan_bintik', 'tambahan'
            ];

            foreach ($jsonFields as $field) {
                if($modeUpdate){
                    if(isset($request->$field) && !empty($request->$field)){
                        $psh->$field = json_encode($request->$field ?? []);
                    }
                } else {
                    $psh->$field = json_encode($request->$field ?? []);
                }
            }

            // No Sampel di ambil dari jadwal
            if(isset($request->kategori_jadwal) && !empty($request->kategori_jadwal)){
                // Membentuk no_sampel mirip kode JS di prompt, versi PHP
                if (strpos($request->kategori_jadwal, ',') !== false) {
                    $konversi = explode(',', $request->kategori_jadwal);
                } else {
                    $konversi = [$request->kategori_jadwal];
                }
                $noSampel = array_map(function($item) use ($request) {
                    $parts = explode(' - ', $item);
                    $kode = isset($parts[1]) ? trim($parts[1]) : trim($item);
                    return $request->no_order . '/' . $kode;
                }, $konversi);
            }

            $psh->no_sampel = json_encode($noSampel, JSON_UNESCAPED_SLASHES);
            $psh->periode = $request->periode ?? $psh->periode;
            $psh->is_active = 1;
           
            if ($modeUpdate) {
                $incomingSampler = $request->sampler_jadwal ?? $psh->sampler_jadwal;
                if ($this->normalizeSamplerList($incomingSampler) !== $this->normalizeSamplerList($psh->sampler_jadwal)) {
                    $psh->sampler_jadwal = $incomingSampler;
                }
                $psh->updated_by = $this->karyawan;
                $psh->updated_at = Carbon::now();
            }

            $psh->save();

            // Exact no_sampel match bisa miss header lama saat ada ganti/tambah sampel.
            // Matikan sibling aktif (order+periode+tanggal+sampler) supaya hanya 1 yang hidup.
            $this->deactivateSiblingPersiapanHeaders($request, (int) $psh->id);

            return $this->collapseDuplicatePersiapanHeaders($request, $psh);
        } catch (\Throwable $th) {
            new Exception($th);
        }
    }

    private function persiapanDocumentKosong($value): bool
    {
        if ($value === null) {
            return true;
        }
        if (is_string($value)) {
            $trim = trim($value);
            return $trim === '' || $trim === 'null' || $trim === '[]' || $trim === '{}';
        }

        return false;
    }

    /**
     * Copy BAS/CS ke header keeper HANYA jika tanggal + sampler sama
     * dan keeper belum punya dokumen. Dipakai saat sibling di-nonaktifkan.
     */
    private function copyBasDocumentsIfSameDayTeam(PersiapanSampelHeader $keeper, PersiapanSampelHeader $source): bool
    {
        $sameTanggal = $this->normalizePersiapanDate($keeper->tanggal_sampling)
            === $this->normalizePersiapanDate($source->tanggal_sampling);
        $sameSampler = $this->normalizeSamplerList($keeper->sampler_jadwal)
            === $this->normalizeSamplerList($source->sampler_jadwal);

        if (!$sameTanggal || !$sameSampler) {
            return false;
        }

        $copied = false;
        $docFields = [
            'detail_bas_documents',
            'detail_cs_documents',
            'filename_bas',
            'filename_cs',
            'tanda_tangan_bas',
            'nama_sampler_cs',
            'file_ttd_sampler_cs',
            'nama_pic_sampling_cs',
            'file_ttd_pic_sampling_cs',
        ];

        foreach ($docFields as $field) {
            if ($this->persiapanDocumentKosong($keeper->$field) && !$this->persiapanDocumentKosong($source->$field)) {
                $keeper->$field = $source->$field;
                $copied = true;
            }
        }

        if ($copied) {
            $keeper->updated_by = $this->karyawan;
            $keeper->updated_at = Carbon::now();
            $keeper->save();
        }

        return $copied;
    }

    private function normalizePersiapanDate($date): string
    {
        if ($date === null || trim((string) $date) === '') {
            return '';
        }
        try {
            return Carbon::parse($date)->toDateString();
        } catch (\Throwable $e) {
            return trim((string) $date);
        }
    }

    /**
     * Nonaktifkan PS header aktif lain dengan identitas sama
     * (quotation/order + periode + tanggal + sampler) DAN set no_sampel terkait (overlap).
     * Disjoint (parsial tim sama, sampel beda) → biarkan hidup berdampingan, jangan copy BAS.
     */
    private function deactivateSiblingPersiapanHeaders(Request $request, int $keepId): void
    {
        $periode = trim((string) $request->periode);
        $wantedSampler = $this->normalizeSamplerList($request->sampler_jadwal);
        $wantedNoSampel = $this->resolveRequestNoSampelList($request);

        $query = PersiapanSampelHeader::where('is_active', 1)
            ->where('id', '!=', $keepId)
            ->where('tanggal_sampling', $request->tanggal_sampling)
            ->where(function ($quotation) use ($request) {
                $quotation->where('no_quotation', $request->no_quotation);
                if (!empty($request->no_order)) {
                    $quotation->orWhere('no_order', $request->no_order);
                }
            });

        if ($periode === '') {
            $query->where(function ($inner) {
                $inner->whereNull('periode')->orWhere('periode', '')->orWhereRaw("TRIM(periode) = ''");
            });
        } else {
            $query->whereRaw('TRIM(periode) = ?', [$periode]);
        }

        $siblings = $query->get()
            ->filter(function ($header) use ($wantedSampler, $wantedNoSampel) {
                if ($this->normalizeSamplerList($header->sampler_jadwal) !== $wantedSampler) {
                    return false;
                }
                // Case 3: parsial 005-006 vs induk 001-004 → disjoint → jangan nonaktifkan.
                return $this->persiapanNoSampelSetsRelated($header->no_sampel, $wantedNoSampel);
            })
            ->values();

        if ($siblings->isEmpty()) {
            return;
        }

        $keeper = PersiapanSampelHeader::find($keepId);
        if ($keeper) {
            $sourceWithBas = $siblings
                ->filter(function ($header) {
                    return !$this->persiapanDocumentKosong($header->detail_bas_documents);
                })
                ->sortByDesc('id')
                ->first();

            if ($sourceWithBas) {
                $this->copyBasDocumentsIfSameDayTeam($keeper, $sourceWithBas);
            }
        }

        $siblingIds = $siblings->pluck('id')->values()->all();

        PersiapanSampelHeader::whereIn('id', $siblingIds)->update([
            'is_active' => 0,
            'updated_by' => $this->karyawan,
            'updated_at' => Carbon::now(),
        ]);
        PersiapanSampelDetail::whereIn('id_persiapan_sampel_header', $siblingIds)->update([
            'is_active' => 0,
            'updated_by' => $this->karyawan,
            'updated_at' => Carbon::now(),
        ]);
    }


    private function saveDetail(Request $request, $psh)
    {
        try {
            
            if (!$request->detail)
                return false;
    
            $noSampels = array_keys($request->detail);
            $orderDetail = OrderDetail::whereIn('no_sampel', $noSampels)->get();
            // $allSamples = [];
    
            PersiapanSampelDetail::whereNotIn('no_sampel', $noSampels)
                ->where('id_persiapan_sampel_header', $psh->id)
                ->update([
                    'is_active' => 0,
                    'deleted_by' => $this->karyawan,
                    'deleted_at' => Carbon::now()
                ]);
    
            foreach ($request->detail as $sampleNumber => $categories) {
    
                $existingPsd = PersiapanSampelDetail::where([
                    'id_persiapan_sampel_header' => $psh->id,
                    'no_sampel' => $sampleNumber
                ])->first();
    
                foreach ($categories as $category => &$params) {
                    $od = $orderDetail->firstWhere('no_sampel', $sampleNumber);
                    if (!$od)
                        continue;
    
                    $kategori = strtolower(explode('-', $od->kategori_2)[1] ?? '');
                    if ($kategori !== $category)
                        continue;
    
                    foreach ($params as $param => &$info) {
                        $decoded = collect(json_decode($od->persiapan));
                        $target = $kategori === 'air'
                            ? $decoded->firstWhere('type_botol', $param)
                            : $decoded->firstWhere('parameter', $param);
    
                        $info['file'] = $target->file ?? null;
                    }
                }
    
                $psd = $existingPsd ?? new PersiapanSampelDetail();
                // $allSamples[] = $sampleNumber;
    
                $psd->no_sampel = $sampleNumber;
                $psd->id_persiapan_sampel_header = $psh->id;
                $psd->parameters = json_encode($categories);
    
                if ($existingPsd) {
                    $psd->updated_by = $this->karyawan;
                    $psd->updated_at = Carbon::now();
                    $psd->is_active = 1;
                } else {
                    $psd->created_by = $this->karyawan;
                    $psd->created_at = Carbon::now();
                }
    
                $psd->save();
            }
            
            return true;
        } catch (\Throwable $th) {
            throw $th;  
        }
    }

    

    public function save(Request $request)
    {
        try {
            // Validasi dulu sebelum transaksi tulis — cegah simpan jika titik terjadwal ganda.
            $this->assertNoDuplicateTitikAcrossDates($request);

            DB::beginTransaction();

            $psh = $this->saveHeader($request);
            
            $this->saveDetail($request, $psh);
            $this->saveQrDocument($psh);
            app(SamplerTrackingService::class)->syncByPersiapanHeader($psh);

            JobTask::insert([
                'job' => 'RenderPdfPersiapanSample',
                'status' => 'processing',
                'no_document' => $psh->no_document,
                'timestamp' => Carbon::now()->format('Y-m-d H:i:s')
            ]);

            $this->dispatch(new RenderPdfPersiapanSample($psh->id));

            DB::commit();

            return response()->json(['message' => 'Saved successfully','status' => true], 200);
        } catch (\Throwable $th) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $code = (int) $th->getCode();
            if ($code === 422) {
                return response()->json([
                    'message' => $th->getMessage(),
                    'status' => false,
                ], 422);
            }

            return response()->json([
                'message' => 'Failed to save data',
                'error' => $th->getMessage(),
                'line' => $th->getLine(),
                'file' => $th->getFile(),
            ], 500);
        }
    }

    /**
     * Tolak simpan jika satu titik (label utuh, mis. "Kebisingan - 001")
     * muncul di lebih dari satu tanggal pada jadwal aktif order terkait.
     *
     * @throws Exception
     */
    private function assertNoDuplicateTitikAcrossDates(Request $request): void
    {
        $noQuotation = trim((string) ($request->no_quotation ?? ''));
        if ($noQuotation === '') {
            return;
        }

        $query = Jadwal::where('no_quotation', $noQuotation)
            ->where('is_active', true);

        $periode = JadwalServices::normalizePeriodeFilter($request->periode ?? null);
        if ($periode !== null) {
            $query->where('periode', $periode);
        }

        $rows = $query->get(['tanggal', 'kategori']);
        if ($rows->isEmpty()) {
            return;
        }

        /** @var array<string, array<string, true>> $titikDates */
        $titikDates = [];
        foreach ($rows as $row) {
            try {
                $tanggal = Carbon::parse($row->tanggal)->format('Y-m-d');
            } catch (\Throwable $e) {
                continue;
            }

            foreach (JadwalServices::normalizeKategoriList($row->kategori) as $titik) {
                if (!isset($titikDates[$titik])) {
                    $titikDates[$titik] = [];
                }
                $titikDates[$titik][$tanggal] = true;
            }
        }

        $conflicts = [];
        foreach ($titikDates as $titik => $dateMap) {
            $dates = array_keys($dateMap);
            if (count($dates) < 2) {
                continue;
            }
            sort($dates);
            $conflicts[] = [
                'titik' => $titik,
                'dates' => $dates,
            ];
        }

        if ($conflicts === []) {
            return;
        }

        // Utamakan pesan 1 konflik (sesuai contoh notice); sebutkan sisa jika ada.
        $first = $conflicts[0];
        $message = 'Persiapan Sampel tidak dapat disimpan karena titik '
            . $first['titik']
            . ' terjadwal pada '
            . $this->formatTanggalListId($first['dates'])
            . '. Jadwal sampling harus diperbarui. Silakan hubungi admin jadwal.';

        $extra = count($conflicts) - 1;
        if ($extra > 0) {
            $message .= ' Terdapat ' . $extra . ' titik lain yang juga terjadwal ganda.';
        }

        throw new Exception($message, 422);
    }

    /**
     * @param string[] $dates Y-m-d
     */
    private function formatTanggalListId(array $dates): string
    {
        $dates = array_values(array_unique($dates));
        sort($dates);

        $labels = array_map(static function ($d) {
            return Carbon::parse($d)->translatedFormat('j F Y');
        }, $dates);

        $count = count($labels);
        if ($count === 0) {
            return '';
        }
        if ($count === 1) {
            return $labels[0];
        }
        if ($count === 2) {
            return $labels[0] . ' dan ' . $labels[1];
        }

        $last = array_pop($labels);
        return implode(', ', $labels) . ', dan ' . $last;
    }


    private function generateQr($noDocument)
    {
        $filename = str_replace("/", "_", $noDocument);
        $dir = public_path("qr_documents");

        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        $path = $dir . "/$filename.svg";
        $link = 'https://www.intilab.com/validation/';
        $unique = 'isldc' . (int) floor(microtime(true) * 1000);

        QrCode::size(200)->generate($link . $unique, $path);

        return $unique;
    }


    private function saveQrDocument($psh)
    {
        foreach (['persiapan_sampel', 'coding_sample', 'surat_tugas_pengambilan_sampel', 'berita_acara_sampling'] as $item) {
            $noDocument = "";
            $typeDoc = "";
            switch ($item) {
                case 'persiapan_sampel':
                    $noDocument = $psh->no_document;
                    $typeDoc = "Persiapan Sampling";
                    break;
                case 'coding_sample':
                    $noDocument = explode('/', $psh->no_document);
                    $noDocument[1] = 'CS';
                    $noDocument = implode('/', $noDocument);
                    $typeDoc = "Coding Sample";
                    break;
                case 'surat_tugas_pengambilan_sampel':
                    $noDocument = explode('/', $psh->no_document);
                    $noDocument[1] = 'STPS';
                    $noDocument = implode('/', $noDocument);
                    $typeDoc = "Surat Tugas Pengambilan Sampel";
                    break;
                case 'berita_acara_sampling':
                    $noDocument = explode('/', $psh->no_document);
                    $noDocument[1] = 'BAS';
                    $noDocument = implode('/', $noDocument);
                    $typeDoc = "Berita Acara Sampling";
                    break;
            }

            $existingQr = QrDocument::where([
                'id_document' => $psh->id,
                'type_document' => $item
            ])->first();

            $qr = $existingQr ?: new QrDocument();

            $qr->id_document = $psh->id;
            $qr->type_document = $item;
            $qr->kode_qr = $this->generateQr($noDocument);
            $qr->file = str_replace("/", "_", $noDocument);
            // $qr->data = json_encode($psh->only(['no_document', 'no_quotation', 'no_order', 'periode', 'tanggal_sampling', 'nama_perusahaan']));
            $qr->data = json_encode([
                'no_document' => $noDocument,
                'type_document' => $typeDoc,
                'no_quotation' => $psh->no_quotation,
                'no_order' => $psh->no_order,
                'periode' => Carbon::parse($psh->periode)->translatedFormat('F Y'),
                'tanggal_sampling' => Carbon::parse($psh->tanggal_sampling)->translatedFormat('d F Y'),
                'nama_perusahaan' => $psh->nama_perusahaan
            ]);
            $qr->created_by = $this->karyawan;
            $qr->created_at = Carbon::now();

            $qr->save();
        }
    }

    public function injectRenderPdfOld(Request $request)
    {

        $all_psh = PersiapanSampelHeader::where('is_active', true);
        if (!empty($request->id)) {
            if (is_array($request->id)) {
                $all_psh = $all_psh->whereIn('id', $request->id);
            } else {
                $all_psh = $all_psh->where('id', $request->id);
            }
        }
        $all_psh = $all_psh->get();

        foreach ($all_psh as $psh) {
            JobTask::insert([
                'job' => 'RenderPdfPersiapanSample',
                'status' => 'processing',
                'no_document' => $psh->no_document,
                'timestamp' => Carbon::now()->format('Y-m-d H:i:s'),
            ]);

            $job = new RenderPdfPersiapanSample($psh->id);
            $this->dispatch($job);
        }

        return response()->json(['message' => 'Saved successfully'], 200);
    }

    public function getAnalis()
    {
        return response()->json(MasterKaryawan::whereIn('id_jabatan', [60, 61, 62, 63])->orderBy('nama_lengkap')->get(), 200);
    }

    /** @return bool true jika no_sampel request tidak sama persis dengan detail aktif */
    private function compareSampleNumber($psHeader, $request): bool
    {
        $stored = $this->normalizeNoSampelList($psHeader->psDetail->pluck('no_sampel')->all());
        $requested = $this->normalizeNoSampelList(
            is_array($request->no_sampel) ? $request->no_sampel : [$request->no_sampel]
        );

        if ($stored === [] && $requested !== []) {
            $stored = $this->normalizeNoSampelList(json_decode($psHeader->no_sampel ?? 'null', true) ?? []);
        }

        return $stored !== $requested;
    }

    private function compareByPersiapan($orderDetail, $psDetail)
    {
        $toArray = json_decode($psDetail->parameters, true);
        $preparedBottles = isset($toArray['air']) ? array_keys($toArray['air']) : [];
        $requiredBottles = collect(json_decode($orderDetail->persiapan, true))->pluck('type_botol')->toArray();

        $missingBottles = array_diff($requiredBottles, $preparedBottles);
        $extraBottles = array_diff($preparedBottles, $requiredBottles);
        if ($missingBottles || $extraBottles)
            return true;

        return false;
    }

    private function compareByParameter($orderDetail, $psDetail)
    {
        // $kategoriKey = explode('-', strtolower($orderDetail->kategori_2))[1];
        // $toArray = json_decode($psDetail->parameters, true);
        // $preparedParams = isset($toArray[$kategoriKey]) ? array_keys($toArray[$kategoriKey]) : [];
        // $requiredParams = array_map(fn($param) => explode(';', $param)[1], json_decode($orderDetail->parameter, true));

        // $missingParams = array_diff($requiredParams, $preparedParams);
        // $extraParams = array_diff($preparedParams, $requiredParams);

        // if ($missingParams || $extraParams)
        //     return true;

        // return false;

        $kategoriKey = explode('-', strtolower($orderDetail->kategori_2))[1];
        $toArray = json_decode($psDetail->parameters, true) ?: [];
        $preparedParams = isset($toArray[$kategoriKey]) ? array_keys($toArray[$kategoriKey]) : [];
        $requiredParams = array_map(
            fn($param) => explode(';', (string) $param)[1] ?? '',
            json_decode($orderDetail->parameter, true) ?: []
        );
        $requiredParams = array_values(array_filter($requiredParams, fn($p) => $p !== ''));

        $missingParams = array_diff($requiredParams, $preparedParams);
        $extraParams = array_diff($preparedParams, $requiredParams);

        return !empty($missingParams) || !empty($extraParams);
    }

    public function getUpdated(Request $request)
    {
        try {
            $requestedSamples = is_array($request->no_sampel) ? $request->no_sampel : [$request->no_sampel];
            $wantedNoSampel = $this->normalizeNoSampelList($requestedSamples);

            $headerQuery = PersiapanSampelHeader::with([
                'psDetail',
                'orderHeader.orderDetail',
            ])
                ->where('no_quotation', $request->no_document)
                ->where('no_order', $request->no_order)
                ->where('is_active', 1);

            if (!empty($request->tanggal_sampling)) {
                $headerQuery->where('tanggal_sampling', $request->tanggal_sampling);
            }

            $psHeader = $headerQuery->get()->first(function ($header) use ($wantedNoSampel) {
                return $this->persiapanNoSampelScopeMatches($header->no_sampel, $wantedNoSampel);
            });

            if (!$psHeader || $psHeader->psDetail->isEmpty()) {
                return response()->json(['message' => 'Sampel belum disiapkan update'], 404);
            }

            $diffSampleNumbers = $this->compareSampleNumber($psHeader, $request);
            if ($diffSampleNumbers) {
                return response()->json(['message' => 'No Sampel tidak sesuai'], 500);
            }

            $psHeader->setRelation(
                'psDetail',
                $psHeader->psDetail->whereIn('no_sampel', $requestedSamples)->values()
            );

            foreach ($psHeader->psDetail as $psd) {
                $orderDetail = $psHeader->orderHeader->orderDetail
                    ->where('no_sampel', $psd->no_sampel)
                    ->first();

                if (!$orderDetail) {
                    continue;
                }

                $diffParams = $orderDetail->kategori_2 == '1-Air'
                    ? $this->compareByPersiapan($orderDetail, $psd)
                    : $this->compareByParameter($orderDetail, $psd);

                if ($diffParams) {
                    return response()->json(['message' => 'Parameter tidak sesuai'], 500);
                }
            }

            return response()->json($psHeader, 200);
        } catch (\Throwable $th) {
            dd($th);
        }
    }
}