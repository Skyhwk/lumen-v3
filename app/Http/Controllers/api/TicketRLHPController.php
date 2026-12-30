<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\DraftAir;
// use App\Models\User;
use App\Models\ErgonomiHeader;
use App\Models\LhpsAirHeader;
use App\Models\LhpsGetaranHeader;
use App\Models\LhpsHygieneSanitasiHeader;
use App\Models\LhpsIklimHeader;
use App\Models\LhpsKebisinganHeader;
use App\Models\LhpsLingHeader;
use App\Models\LhpsMedanLMHeader;
use App\Models\LhpsMicrobiologiHeader;
use App\Models\LhpsSwabTesHeader;
use App\Models\LhpUdaraPsikologiHeader;
use App\Models\LhpsPadatanHeader;
use App\Models\MasterKaryawan;
use App\Models\OrderDetail;
use App\Models\ParameterFdl;
use App\Models\TicketRLHP;
use App\Models\TicketRLHPConversation;
use App\Services\GetAtasan;
use App\Services\GetBawahan;
use App\Services\Notification;
use App\Services\TicketRLHPConversationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\Datatables\Datatables;

class TicketRLHPController extends Controller
{
    // public function index(Request $request)
    // {
    //     try {
    //         $department = $request->attributes->get('user')->karyawan->id_department;
    //         if ($department == 17 && !in_array($this->user_id, [10, 15, 93, 123])) {
    //             $data = TicketRLHP::where('is_active', true)
    //                 ->orderBy('id', 'desc');
    //             return Datatables::of($data)
    //                 ->addColumn('reff', function ($row) {
    //                     $filePath = public_path('ticket_programming/' . $row->filename);
    //                     if (file_exists($filePath) && is_file($filePath)) {
    //                         return file_get_contents($filePath);
    //                     } else {
    //                         return 'File not found';
    //                     }
    //                 })
    //                 ->make(true);
    //         } else {
    //             $grade =$this->grade;
    //             if($grade == 'MANAGER') {
    //                 $getBawahan = GetBawahan::where('id', $this->user_id)->get()->pluck('nama_lengkap')->toArray();
    //             } else {
    //                 $getBawahan = [];
    //             }
    //             $data = TicketRLHP::whereIn('request_by', $getBawahan)
    //                 ->where('is_active', true)
    //                 ->orderBy('id', 'desc');

    //             return Datatables::of($data)
    //                 ->addColumn('reff', function ($row) {
    //                     $filePath = public_path('ticket_programming/' . $row->filename);
    //                     if (file_exists($filePath) && is_file($filePath)) {
    //                         return file_get_contents($filePath);
    //                     } else {
    //                         return 'File not found';
    //                     }
    //                 })
    //                 ->addColumn('can_approve', function ($row) use ($getBawahan) {
    //                     // comment
    //                     return in_array($row->created_by, $getBawahan) && $this->karyawan != $row->created_by;
    //                 })
    //                 ->make(true);
    //         }
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'data' => [],
    //             'message' => $e->getMessage(),
    //         ], 201);
    //     }
    // }
    private function isTeamView(Request $request): bool
    {
        $department = $request->attributes->get('user')->karyawan->id_department;

        // Akses penuh: dept TC 22, dept 7, user 13.
        // Pengecualian user [10, 15, 93, 123] tetap berlaku.
        return ($department == 22 || $department == 7 || in_array($this->user_id, [13]))
            && ! in_array($this->user_id, [10, 15, 93, 123]);
    }

    private function isManagerGrade(): bool
    {
        return in_array($this->grade, ['MANAGER', 'SENIOR MANAGER'], true);
    }

    private function canShowManagerApproveFlag(TicketRLHP $row, array $getBawahan): bool
    {
        if ($this->karyawan === $row->created_by) {
            return false;
        }

        return in_array($row->created_by, $getBawahan, true);
    }

    private function isSalesTeam(Request $request): bool
    {
        $karyawan = $request->attributes->get('user')->karyawan;
        $departmentId = (int) ($karyawan->id_department ?? 0);
        if ($departmentId === 9) {
            return true;
        }

        $deptName = strtoupper(trim((string) ($karyawan->department ?? '')));

        return $deptName !== '' && str_contains($deptName, 'SALES');
    }

    /**
     * Non TC/IT: Manager/Senior Manager boleh akses.
     * Selain itu wajib dari tim Sales.
     */
    private function canAccessRequesterView(Request $request): bool
    {
        return $this->isManagerGrade() || $this->isSalesTeam($request);
    }

    private const PENDING_SOLVE_LIMIT = 10;

    private function canCreateTicketRlhp(Request $request): bool
    {
        return $this->isSalesTeam($request);
    }

    private function countPendingSolveTicketsForUser(): int
    {
        return TicketRLHP::where('created_by', $this->karyawan)
            ->where('status', 'SOLVE')
            ->where('is_active', true)
            ->count();
    }

    private function pendingSolveBlockedMessage(): string
    {
        return 'Terdapat lebih dari 10 ticket belum diselesaikan. '
            . 'Silahkan update terlebih dahulu, pastikan kondisi sudah Solve dan klik Done '
            . 'maka ticket akan dianggap selesai.';
    }

    public function checkPendingSolveTickets(Request $request)
    {
        try {
            $count = $this->countPendingSolveTicketsForUser();

            return response()->json([
                'success' => true,
                'count' => $count,
                'limit' => self::PENDING_SOLVE_LIMIT,
                'is_blocked' => $count > self::PENDING_SOLVE_LIMIT,
                'can_create' => $this->canCreateTicketRlhp($request),
                'message' => $count > self::PENDING_SOLVE_LIMIT
                    ? $this->pendingSolveBlockedMessage()
                    : null,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    private function resolveBawahanNames(): array
    {
        if ($this->grade == 'MANAGER' || $this->grade == 'SENIOR MANAGER') {
            return GetBawahan::where('id', $this->user_id)->get()
                ->pluck('nama_lengkap')
                ->toArray();
        }

        return [$this->karyawan];
    }

    private function baseTicketListQuery(Request $request)
    {
        if ($this->isTeamView($request)) {
            return TicketRLHP::where('is_active', true)
                ->orderByDesc('id');
        }

        if (! $this->canAccessRequesterView($request)) {
            return TicketRLHP::whereRaw('0 = 1');
        }

        return TicketRLHP::whereIn('request_by', $this->resolveBawahanNames())
            ->where('is_active', true)
            ->orderByDesc('id');
    }

    private function applyStatusTabFilter($query, ?string $statusTab)
    {
        if (!$statusTab) {
            return $query;
        }

        switch ($statusTab) {
            case 'waiting_approval':
                return $query
                    ->where('kategori', 'DATA')
                    ->whereNull('approved_by')
                    ->where('status', 'WAITING PROCESS');
            case 'waiting_process':
                return $query->where(function ($builder) {
                    $builder->where('status', 'REOPEN')
                        ->orWhere(function ($waiting) {
                            $waiting->where('status', 'WAITING PROCESS')
                                ->where(function ($approvalScope) {
                                    $approvalScope->where('kategori', '!=', 'DATA')
                                        ->orWhereNotNull('approved_by');
                                });
                        });
                });
            case 'process':
                return $query->whereIn('status', ['PROCESS', 'PENDING']);
            case 'solve':
                return $query->where('status', 'SOLVE');
            case 'done':
                return $query->where('status', 'DONE');
            case 'reject':
                return $query->where('status', 'REJECT');
            default:
                return $query;
        }
    }

    private function makeTicketRlhpDatatable($data, bool $includeCanApprove = false, array $getBawahan = [])
    {
        $datatable = DataTables::of($data)
            ->editColumn('data_perusahaan', function ($row) {
                return $row->data_perusahaan
                    ? json_decode($row->data_perusahaan, true)
                    : [];
            })
            ->editColumn('perubahan_data', function ($row) {
                return $row->perubahan_data
                    ? json_decode($row->perubahan_data, true)
                    : [];
            })
            ->editColumn('perubahan_tanggal', function ($row) {
                return $row->perubahan_tanggal
                    ? json_decode($row->perubahan_tanggal, true)
                    : [];
            })
            ->addColumn('reff', function ($row) {
                $filePath = public_path('ticket_rlhp/' . $row->filename);
                return file_exists($filePath) ? file_get_contents($filePath) : 'File not found';
            })
            ->addColumn('unread_count', function ($row) {
                return TicketRLHPConversationService::getUnreadCount($row->id, $this->user_id);
            })
            ->filterColumn('data_perusahaan.nama_perusahaan', function ($query, $keyword) {
                $uppercaseKeyword = strtoupper($keyword);
                $query->whereRaw(
                    "JSON_UNQUOTE(JSON_EXTRACT(data_perusahaan, '$.nama_perusahaan')) LIKE ?",
                    ["%{$uppercaseKeyword}%"]
                );
            });

        if ($includeCanApprove) {
            $datatable->addColumn('can_approve', function ($row) use ($getBawahan) {
                return $this->canShowManagerApproveFlag($row, $getBawahan);
            });
        }

        return $datatable->make(true);
    }

    public function tabCounts(Request $request)
    {
        try {
            $tabs = [
                'waiting_approval',
                'waiting_process',
                'process',
                'solve',
                'done',
                'reject',
            ];
            $counts = [];

            foreach ($tabs as $tab) {
                $query = $this->baseTicketListQuery($request);
                $counts[$tab] = $this->applyStatusTabFilter($query, $tab)->count();
            }

            return response()->json([
                'success' => true,
                'data' => $counts,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'data' => [],
            ], 500);
        }
    }

    public function index(Request $request)
    {
        try {
            $data = $this->applyStatusTabFilter(
                $this->baseTicketListQuery($request),
                $request->status_tab
            );

            if ($this->isTeamView($request)) {
                return $this->makeTicketRlhpDatatable($data);
            }

            $getBawahan = $this->resolveBawahanNames();

            return $this->makeTicketRlhpDatatable($data, true, $getBawahan);
        } catch (\Exception $e) {
            return response()->json([
                'data'    => [],
                'message' => $e->getMessage(),
            ], 201);
        }
    }

    public function searchLhp(Request $request)
    {
        $data = OrderDetail::with(['orderHeader', 'lhps_air', 'lhps_ling', 'lhps_emisi_c', 'lhps_emisi_isokinetik', 'lhps_padatan'])
            ->where('is_active', true)
            ->where('cfr', $request->no_lhp)
            ->where(function ($q) {
                $q->whereHas('lhps_air')
                    ->orWhereHas('lhps_ling')
                    ->orWhereHas('lhps_emisi_c')
                    ->orWhereHas('lhps_emisi_isokinetik')
                    ->orWhereHas('lhps_padatan');
            })
            ->first();

        if ($data) { // NON DIRECT
            $hasAir    = $data->relationLoaded('lhps_air') && $data->lhps_air;
            $hasLing   = $data->relationLoaded('lhps_ling') && $data->lhps_ling;
            $hasEmisiC = $data->relationLoaded('lhps_emisi_c') && $data->lhps_emisi_c;
            $hasEmisiI = $data->relationLoaded('lhps_emisi_isokinetik') && $data->lhps_emisi_isokinetik;
            $hasPadatan = $data->relationLoaded('lhps_padatan') && $data->lhps_padatan;

            /**
             * Kalau cuma punya lhps_ling saja
             */
            if ($hasLing) {

                $parameter = json_decode($data->parameter, true) ?? [];

                if (count($parameter) < 2) {
                    return response()->json([
                        'message' => 'No LHP ini Tidak dapat melakukan revisi LHP',
                    ], 404);
                }
            }

            $param = OrderDetail::where('is_active', true)
                ->where('cfr', $request->no_lhp)
                ->pluck('parameter') // ambil kolom parameter saja
                ->flatMap(fn($p) => json_decode($p, true) ?? [])
                ->unique()
                ->map(function ($item) {
                    [$id, $name] = explode(';', $item);
                    return (object) [
                        'id'   => $id,
                        'name' => $name,
                    ];
                })
                ->values();

            $data->parameter = $param;

            if ($hasAir) {
                $data->detailParameter = $data->lhps_air->lhpsAirDetail;
            }
            if ($hasLing) {
                $data->detailParameter = $data->lhps_ling->lhpsLingDetail;
            }
            if ($hasEmisiC) {
                $data->detailParameter = $data->lhps_emisi_c->lhpsEmisiCDetail;
            }

            if ($hasEmisiI) {
                $data->detailParameter = $data->lhps_emisi_isokinetik->lhpsEmisiIsokinetikDetail;
            }

            if ($hasPadatan) {
                $data->detailParameter = $data->lhps_padatan->lhpsPadatanDetail;
            }

            // $arrayModels = [
            //     LhpsLingHeader::class,
            //     LhpsAirHeader::class,
            //     lhps_emisi_c::class
            // ]

            return response()->json([
                'type'    => 'NON DIRECT',
                'data'    => $data,
                'message' => 'Data found',
            ], 200);
        } else { // DIRECT
            $orderDetails = OrderDetail::with(['orderHeader', 'lhps_emisi', 'lhps_getaran', 'lhps_kebisingan', 'lhps_kebisingan_personal', 'lhps_medanlm', 'lhps_pencahayaan', 'lhps_sinaruv', 'lhps_iklim', 'lhps_swab_udara', 'lhps_microbiologi'])
                ->where('cfr', $request->no_lhp)
                ->where('is_active', true)
                ->where(function ($q) {
                    $q->whereHas('lhps_emisi')
                        ->orWhereHas('lhps_getaran')
                        ->orWhereHas('lhps_kebisingan')
                        ->orWhereHas('lhps_kebisingan_personal')
                        ->orWhereHas('lhps_medanlm')
                        ->orWhereHas('lhps_pencahayaan')
                        ->orWhereHas('lhps_sinaruv')
                        ->orWhereHas('lhps_iklim')
                        ->orWhereHas('lhps_swab_udara')
                        ->orWhereHas('lhps_microbiologi');
                })
                ->get();

            if ($orderDetails->isEmpty()) {
                return response()->json(['message' => 'Data not found'], 404);
            }

            return response()->json([
                'type'    => 'DIRECT',
                'data'    => $orderDetails,
                'message' => 'Data retrieved successfully',
            ], 200);
        }
    }

    public function searchLhpByNoSampel(Request $request)
    {
        $data = OrderDetail::with(['orderHeader', 'lhps_emisi', 'lhps_getaran', 'lhps_kebisingan', 'lhps_kebisingan_personal', 'lhps_medanlm', 'lhps_pencahayaan', 'lhps_sinaruv', 'lhps_iklim', 'lhps_swab_udara', 'lhps_microbiologi'])
            ->where('no_sampel', $request->no_sampel)
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereHas('lhps_emisi')
                    ->orWhereHas('lhps_getaran')
                    ->orWhereHas('lhps_kebisingan')
                    ->orWhereHas('lhps_kebisingan_personal')
                    ->orWhereHas('lhps_medanlm')
                    ->orWhereHas('lhps_pencahayaan')
                    ->orWhereHas('lhps_sinaruv')
                    ->orWhereHas('lhps_iklim')
                    ->orWhereHas('lhps_swab_udara')
                    ->orWhereHas('lhps_microbiologi');
            })
            ->first();

        if ($data) {
            $hasEmisi = $data->relationLoaded('lhps_emisi') && $data->lhps_emisi;
            $hasGetaran = $data->relationLoaded('lhps_getaran') && $data->lhps_getaran;
            $hasKebisingan = $data->relationLoaded('lhps_kebisingan') && $data->lhps_kebisingan;
            $hasKebisinganPersonal = $data->relationLoaded('lhps_kebisingan_personal') && $data->lhps_kebisingan_personal;
            $hasMedanLm = $data->relationLoaded('lhps_medanlm') && $data->lhps_medanlm;
            $hasPencahayaan = $data->relationLoaded('lhps_pencahayaan') && $data->lhps_pencahayaan;
            $hasSinarUv = $data->relationLoaded('lhps_sinaruv') && $data->lhps_sinaruv;
            $hasIklim = $data->relationLoaded('lhps_iklim') && $data->lhps_iklim;
            $hasSwabUdara = $data->relationLoaded('lhps_swab_udara') && $data->lhps_swab_udara;
            $hasMicrobiologi = $data->relationLoaded('lhps_microbiologi') && $data->lhps_microbiologi;

            $param = OrderDetail::where('is_active', true)
                ->where('no_sampel', $request->no_sampel)
                ->pluck('parameter') // ambil kolom parameter saja
                ->flatMap(fn($p) => json_decode($p, true) ?? [])
                ->unique()
                ->map(function ($item) {
                    [$id, $name] = explode(';', $item);
                    return (object) [
                        'id'   => $id,
                        'name' => $name,
                    ];
                })
                ->values();

            $data->parameter = $param;

            if ($hasEmisi) {
                $detailParameter = [];
                foreach (json_decode($data->lhps_emisi->lhpsEmisiDetail->firstWhere('no_sampel', $request->no_sampel)->hasil_uji, true) as $key => $val) {
                    $detailParameter[] = [
                        'parameter' => $key,
                        'hasil_uji' => $val,
                    ];
                }
                $data->detailParameter = $detailParameter;
            }

            if ($hasGetaran) {
                $lhpsGetaranDetail = $data->lhps_getaran->lhpsGetaranDetail->firstWhere('no_sampel', $request->no_sampel);
                $data->detailParameter = [[
                    'parameter' => $lhpsGetaranDetail->param,
                    'hasil_uji' => $lhpsGetaranDetail->hasil,
                ]];
            }

            if ($hasKebisingan) {
                $lhpsKebisinganDetail = $data->lhps_kebisingan->lhpsKebisinganDetail->firstWhere('no_sampel', $request->no_sampel);
                $data->detailParameter = [[
                    'parameter' => $lhpsKebisinganDetail->param,
                    'hasil_uji' => $lhpsKebisinganDetail->hasil_uji,
                ]];
            }

            if ($hasKebisinganPersonal) {
                $lhpsKebisinganPersonalDetail = $data->lhps_kebisingan_personal->lhpsKebisinganPersonalDetail->firstWhere('no_sampel', $request->no_sampel);
                $data->detailParameter = [[
                    'parameter' => $lhpsKebisinganPersonalDetail->param,
                    'hasil_uji' => $lhpsKebisinganPersonalDetail->hasil_uji,
                ]];
            }

            if ($hasMedanLm) {
                $lhpsMedanLMDetail = $data->lhps_getaran->lhpsMedanLMDetail->firstWhere('no_sampel', $request->no_sampel);
                $data->detailParameter = [[
                    'parameter' => $lhpsMedanLMDetail->parameter,
                    'hasil_uji' => $lhpsMedanLMDetail->hasil,
                ]];
            }

            if ($hasPencahayaan) {
                $lhpsPencahayaanDetail = $data->lhps_pencahayaan->lhpsPencahayaanDetail->firstWhere('no_sampel', $request->no_sampel);
                $data->detailParameter = [[
                    'parameter' => $lhpsPencahayaanDetail->parameter,
                    'hasil_uji' => $lhpsPencahayaanDetail->hasil_uji,
                ]];
            }

            if ($hasSinarUv) {
                $lhpsSinarUvDetail = $data->lhps_sinaruv->lhpsSinarUvDetail->firstWhere('no_sampel', $request->no_sampel);
                $data->detailParameter = [
                    [
                        'parameter' => 'Mata',
                        'hasil_uji' => $lhpsSinarUvDetail->mata,
                    ],
                    [
                        'parameter' => 'Siku',
                        'hasil_uji' => $lhpsSinarUvDetail->siku,
                    ],
                    [
                        'parameter' => 'Betis',
                        'hasil_uji' => $lhpsSinarUvDetail->betis,
                    ],
                ];
            }

            if ($hasIklim) {
                $lhpsIklimDetail = $data->lhps_iklim->lhpsIklimDetail->firstWhere('no_sampel', $request->no_sampel);
                $data->detailParameter = [[
                    'parameter' => $lhpsIklimDetail->param,
                    'hasil_uji' => $lhpsIklimDetail->hasil_uji,
                ]];
            }

            if ($hasSwabUdara) {
                $lhpsSwabTesDetail = $data->lhps_swab_udara->lhpsSwabTesDetail->firstWhere('no_sampel', $request->no_sampel);
                $data->detailParameter = [[
                    'parameter' => $lhpsSwabTesDetail->parameter,
                    'hasil_uji' => $lhpsSwabTesDetail->hasil_uji,
                ]];
            }

            if ($hasMicrobiologi) {
                $lhpsMicrobiologiDetailSampel = $data->lhps_microbiologi->lhpsMicrobiologiDetailSampel->firstWhere('no_sampel', $request->no_sampel);
                $parameter = $lhpsMicrobiologiDetailSampel->parameter !== $lhpsMicrobiologiDetailSampel->parameter_lab ? $lhpsMicrobiologiDetailSampel->parameter . ' (' . $lhpsMicrobiologiDetailSampel->parameter_lab . ')' : $lhpsMicrobiologiDetailSampel->parameter;
                $data->detailParameter = [[
                    'parameter' => $parameter,
                    'hasil_uji' => $lhpsMicrobiologiDetailSampel->hasil_uji,
                ]];
            }

            return response()->json([
                'data'    => $data,
                'message' => 'Data found',
            ], 200);
        } else {
            return response()->json(['message' => 'Data not found'], 404);
        }
    }

    private function getTypeLHP($kategori2, $kategori3, $parameter)
    {
        $parameter = json_decode($parameter, true);
        if ($kategori2 == '1-Air') {
            return LhpsAirHeader::class;
        }

        if ($kategori2 == '4-Udara') {
            $ulk        = ["27-Udara Lingkungan Kerja"];
            $ulh        = ['11-Udara Ambient'];
            $ergonomi   = ["53-Ergonomi"];
            $getaran    = ["13-Getaran", "14-Getaran (Bangunan)", "15-Getaran (Kejut Bangunan)", "16-Getaran (Kejut Bangunan)", "18-Getaran (Lingkungan)", "19-Getaran (Mesin)", "17-Getaran (Lengan & Tangan)", "20-Getaran (Seluruh Tubuh)"];
            $iklimKerja = ["21-Iklim Kerja"];
            $kebauan    = ["22-Kebauan"];
            $kebisingan = ["23-Kebisingan", '24-Kebisingan (24 Jam)', '25-Kebisingan (Indoor)', '26-Kualitas Udara Dalam Ruang'];
            $bakteri    = ["12-Udara Angka Kuman", '33-Mikrobiologi Udara', '27-Udara Lingkungan Kerja', '26-Kualitas Udara Dalam Ruang'];
            $swabTest   = ['46-Udara Swab Test'];
            $udaraUmum  = ["29-Udara Umum"];

            $paramPsikologi      = ["318;Psikologi"];
            $paramGelombangMikro = [
                "563;Medan Magnit Statis",
                "316;Power Density",
                "277;Medan Listrik",
                "236;Gelombang Elektro",
            ];
            $paramHygiene = [
                'K3-KB',
                'K3-KFK',
                'K3-KFS',
                'K3-KFPBP',
                'K3-KRU',
                'K3-KTRTHK',
            ];
            $paramKebisingan = [
                '271;Kebisingan (P8J)',
            ];
            $paramMicro     = ParameterFdl::where('nama_fdl', 'microbiologi')->first();
            $paramMicro     = json_decode($paramMicro->parameters, true);
            $paramExceptUlk = array_merge($paramMicro, ['Sinar UV', 'Ergonomi', 'Gelombang Elektro', 'Medan Listrik', 'Medan Magnit Statis', 'Power Density']);

            if (in_array($kategori3, $udaraUmum)) {
                return LhpsLingHeader::class;
            }
            if (! empty(array_intersect($paramPsikologi, $parameter))) {
                return LhpUdaraPsikologiHeader::class;
            }
            if (in_array($kategori3, $swabTest)) {
                return LhpsSwabTesHeader::class;
            }
            if (in_array($kategori3, $ulh)) {
                return LhpsLingHeader::class;
            }
            if (in_array($kategori3, $ulk)) {
                if (! empty(array_intersect($paramGelombangMikro, $parameter))) {
                    return LhpsMedanLMHeader::class;
                }
                if (! empty(array_intersect($paramHygiene, $parameter))) {
                    return LhpsHygieneSanitasiHeader::class;
                }
                if (empty(array_intersect($paramExceptUlk, $parameter))) {
                    return LhpsLingHeader::class;
                }
            }

            if (in_array($kategori3, array_merge($ulk, $ergonomi))) {
                if (in_array('230;Ergonomi', $parameter)) {
                    return ErgonomiHeader::class;
                }
            }

            if (in_array($kategori3, $getaran)) {
                return LhpsGetaranHeader::class;
            }

            if (in_array($kategori3, $iklimKerja)) {
                return LhpsIklimHeader::class;
            }

            // if (in_array($kategori3, $kebauan)) {
            //     return LhpsKebauanHeader::class;
            // }

            if (in_array($kategori3, $kebisingan)) {
                if (! empty(array_intersect($paramKebisingan, $parameter))) {
                    return LhpsKebisinganHeader::class;
                }
            }

            if (in_array($kategori3, $bakteri)) {
                if (! empty(array_intersect($paramMicro, $parameter))) {
                    return LhpsMicrobiologiHeader::class;
                }
            }
        }
    }

    private function ticketModificationError(?TicketRLHP $ticket)
    {
        if (! $ticket) {
            return response()->json([
                'success' => false,
                'message' => 'Ticket R-LHP tidak ditemukan',
            ], 404);
        }

        $isTechnical = (int) $this->department === 22 || (int) $this->user_id === 13;
        if ($isTechnical || ! $this->user_id || ! $this->karyawan || $ticket->created_by !== $this->karyawan) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya pembuat ticket yang dapat mengubah atau menghapus Ticket R-LHP.',
            ], 403);
        }

        if ($ticket->status !== 'WAITING PROCESS') {
            return response()->json([
                'success' => false,
                'message' => 'Ticket R-LHP hanya dapat diubah atau dihapus saat berstatus WAITING PROCESS.',
            ], 422);
        }

        return null;
    }

    public function void(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = TicketRLHP::where('is_active', true)->lockForUpdate()->find($request->id);
            if ($error = $this->ticketModificationError($data)) {
                DB::rollBack();
                return $error;
            }

            $data->status     = 'VOID';
            $data->void_by    = $this->karyawan;
            $data->void_time  = Carbon::now();
            $data->void_notes = $request->notes;
            // $data->is_active = false;
            $message = 'Ticket R-LHP telah di void';

            $data->save();

            $user_tc = MasterKaryawan::where('id_department', 22)
                ->whereNotIn('id', [10, 15, 93, 123])
                ->where('is_active', true)
                ->pluck('id')
                ->toArray();

            Notification::whereIn('id', $user_tc)
                ->title('Ticket R-LHP Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-rlhp')
                ->send();

            TicketRLHPConversationService::notifyConversationClosed($data, $this->karyawan);

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message,
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses void Ticket R-LHP: ' . $th->getMessage(),
            ], 500);
        }
    }

    // Done By Client
    public function approve(Request $request)
    {
        // dd($request->all());
        DB::beginTransaction();
        try {
            $data            = TicketRLHP::find($request->id);
            $data->status    = 'DONE';
            $data->done_by   = $this->karyawan;
            $data->done_time = Carbon::now();
            // $data->is_active = false;
            $message = 'Ticket R-LHP telah dinyatakan selesai';

            $data->save();

            $user_tc = MasterKaryawan::where('id_department', 22)
                ->whereNotIn('id', [10, 15, 93, 123])
                ->where('is_active', true)
                ->pluck('id')
                ->toArray();

            Notification::whereIn('id', $user_tc)
                ->title('Ticket R-LHP Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-rlhp')
                ->send();

            TicketRLHPConversationService::notifyConversationClosed($data, $this->karyawan);

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses menyelesaikan Ticket R-LHP: ' . $th->getMessage(),
            ], 500);
        }
    }

    // Done by Worker
    public function solve(Request $request)
    {
        // dd($request->all());
        DB::beginTransaction();
        try {
            $data = TicketRLHP::find($request->id);
            if (! $data) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket R-LHP tidak ditemukan',
                ], 404);
            }

            if ($data->kategori === 'DATA' && empty($data->approved_by)) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket ini belum diapprove oleh atasan.',
                ], 422);
            }

            $data->status     = 'SOLVE';
            $data->solve_by   = $this->karyawan;
            $data->solve_time = Carbon::now();
            // $data->is_active = false;
            $message = 'Ticket R-LHP dinyatakan selesai';

            $data->save();

            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket R-LHP Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-rlhp')
                ->send();

            TicketRLHPConversationService::notifyConversationClosed($data, $this->karyawan);

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message,
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses solve Ticket R-LHP: ' . $th->getMessage(),
            ], 500);
        }
    }

    // Reject by Worker
    public function reject(Request $request)
    {
        // dd($request->all());
        DB::beginTransaction();
        try {
            $data = TicketRLHP::where('is_active', true)->lockForUpdate()->find($request->id);
            if (! $data) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket R-LHP tidak ditemukan',
                ], 404);
            }

            if ($data->kategori === 'DATA'
                && $data->status === 'WAITING PROCESS'
                && empty($data->approved_by)) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket DATA belum diapprove atasan. Penolakan pada tahap ini hanya dapat dilakukan oleh atasan pembuat ticket.',
                ], 422);
            }

            $notes = trim((string) ($request->notes ?? ''));
            if ($notes === '') {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Alasan penolakan wajib diisi.',
                ], 422);
            }

            $data->status         = 'REJECT';
            $data->rejected_by    = $this->karyawan;
            $data->rejected_time  = Carbon::now();
            $data->rejected_notes = $notes;

            // Ticket DATA yang di-reject wajib approval ulang saat diajukan kembali.
            if ($data->kategori === 'DATA') {
                $data->approved_by = null;
                $data->approved_at = null;
            }
            // $data->is_active = false;
            $message = 'Ticket R-LHP telah di reject';

            $data->save();

            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket R-LHP Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-rlhp')
                ->send();

            TicketRLHPConversationService::notifyConversationClosed($data, $this->karyawan);

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message,
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses reject Ticket R-LHP: ' . $th->getMessage(),
            ], 500);
        }
    }

    public function reOpen(Request $request)
    {
        // dd($request->all());
        DB::beginTransaction();
        try {
            $data                 = TicketRLHP::find($request->id);
            $data->status         = 'REOPEN';
            $data->reopened_by    = $this->karyawan;
            $data->reopened_time  = Carbon::now();
            $data->reopened_notes = $request->notes;
            // $data->is_active = false;
            $message = 'Ticket R-LHP telah di re-open';

            $data->save();

            Notification::where('nama_lengkap', $data->solve_by)
                ->title('Ticket R-LHP Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-rlhp')
                ->send();

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses reject Ticket R-LHP: ' . $th->getMessage(),
            ], 500);
        }
    }

    // Pending by Worker
    public function pending(Request $request)
    {
        // dd($request->all());
        DB::beginTransaction();
        try {
            $data                = TicketRLHP::find($request->id);
            $data->status        = 'PENDING';
            $data->pending_by    = $this->karyawan;
            $data->pending_time  = Carbon::now();
            $data->pending_notes = $request->notes;
            // $data->is_active = false;
            $message = 'Ticket R-LHP telah di pending';

            $data->save();

            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket R-LHP Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-rlhp')
                ->send();

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses pending Ticket R-LHP: ' . $th->getMessage(),
            ], 500);
        }
    }

    // Process by Worker
    public function process(Request $request)
    {
        // dd($request->all());
        DB::beginTransaction();
        try {
            $data = TicketRLHP::find($request->id);
            if (! $data) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket R-LHP tidak ditemukan',
                ], 404);
            }

            if ($data->kategori === 'DATA' && empty($data->approved_by)) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket kategori DATA belum diapprove. Process tidak dapat dilakukan sebelum approved_by terisi.',
                ], 422);
            }

            $data->status       = 'PROCESS';
            $data->process_by   = $this->karyawan;
            $data->process_time = Carbon::now();
            // $data->is_active = false;
            $message = 'Ticket R-LHP sedang di process';

            $data->save();

            DB::commit();

            if ($this->karyawan == $data->created_by) {
                $user_tc = MasterKaryawan::where('id_department', 22)
                    ->whereNotIn('id', [10, 15, 93, 123])
                    ->where('is_active', true)
                    ->pluck('id')
                    ->toArray();

                Notification::whereIn('id', $user_tc)
                    ->title('Ticket R-LHP Update')
                    ->message($message . ' Oleh ' . $this->karyawan)
                    ->url('/request/ticket-rlhp')
                    ->send();
            } else {
                Notification::where('nama_lengkap', $data->created_by)
                    ->title('Ticket R-LHP Update')
                    ->message($message . ' Oleh ' . $this->karyawan)
                    ->url('/request/ticket-rlhp')
                    ->send();
            }

            return response()->json([
                'success' => true,
                'message' => $message,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses process Ticket R-LHP: ' . $th->getMessage(),
                'line'    => $th->getLine(),
                'file'    => $th->getFile(),
            ], 500);
        }
    }

    public function store(Request $request)
    {
        DB::beginTransaction();
        try {
            if (empty($request->id)) {
                if (! $this->canCreateTicketRlhp($request)) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'message' => 'Hanya tim Sales yang dapat membuat request Ticket R-LHP.',
                    ], 403);
                }

                $pendingSolveCount = $this->countPendingSolveTicketsForUser();
                if ($pendingSolveCount > self::PENDING_SOLVE_LIMIT) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'message' => $this->pendingSolveBlockedMessage(),
                        'count' => $pendingSolveCount,
                        'limit' => self::PENDING_SOLVE_LIMIT,
                    ], 422);
                }

                $data               = new TicketRLHP();
                $data->request_by   = $this->karyawan;
                $data->created_by   = $this->karyawan;
                $data->created_at   = Carbon::now();
                $data->request_time = Carbon::now();

                $microtime  = str_replace(".", "", microtime(true));
                $uniq_id    = $microtime;
                $filename   = $microtime . '.txt';
                $content    = $request->details;
                $contentDir = 'ticket_rlhp';

                if (! file_exists(public_path($contentDir))) {
                    mkdir(public_path($contentDir), 0777, true);
                }

                file_put_contents(public_path($contentDir . '/' . $filename), $content);

                if ($request->hasFile('dokumentasi')) {
                    $dir_dokumentasi = "ticket";

                    if (! file_exists(public_path($dir_dokumentasi))) {
                        mkdir(public_path($dir_dokumentasi), 0777, true);
                    }

                    $file        = $request->file('dokumentasi');
                    $extTicket   = $file->getClientOriginalExtension();
                    $filenameDok = "RLHP_" . $uniq_id . '.' . $extTicket;

                    // simpan ke folder public/ticket
                    $file->move(public_path($dir_dokumentasi), $filenameDok);

                    $data->dokumentasi = $filenameDok;
                } else {
                    $data->dokumentasi = null;
                }
                $data->no_lhp            = $request->no_lhp;
                if ($request->no_sampel) $data->no_sampel = $request->no_sampel;
                $data->data_perusahaan   = $request->data_perusahaan ? json_encode($request->data_perusahaan) : null;

                $data->nama_menu    = $request->nama_menu;
                $data->nomor_ticket = $uniq_id;
                $data->filename     = $filename;
                $message            = 'Ticket R-LHP Telah Ditambahkan';
            } else {
                $data = TicketRLHP::where('is_active', true)->lockForUpdate()->find($request->id);
                if ($error = $this->ticketModificationError($data)) {
                    DB::rollBack();
                    return $error;
                }

                if ($request->hasFile('dokumentasi')) {
                    $dir_dokumentasi = "ticket";

                    if (! file_exists(public_path($dir_dokumentasi))) {
                        mkdir(public_path($dir_dokumentasi), 0777, true);
                    }

                    $file        = $request->file('dokumentasi');
                    $extTicket   = $file->getClientOriginalExtension();
                    $filenameDok = "RLHP_" . $data->nomor_ticket . '.' . $extTicket;

                    // simpan ke folder public/ticket
                    $file->move(public_path($dir_dokumentasi), $filenameDok);
                } else {
                    $data->dokumentasi = null;
                }
                if ($request->hasFile('perubahan_tanggal')) {
                    $data->perubahan_tanggal = json_encode($request->perubahan_tanggal);
                }
                if ($request->hasFile('perubahan_data')) {
                    $data->perubahan_data = json_encode($request->perubahan_data);
                }

                $data->updated_by = $this->karyawan;
                $data->updated_at = Carbon::now();

                $contentDir = 'ticket_rlhp';
                if (! file_exists(public_path($contentDir))) {
                    mkdir(public_path($contentDir), 0777, true);
                }

                $content = $request->details;
                file_put_contents(public_path($contentDir . '/' . $data->filename), $content);
                $message = 'Ticket R-LHP Telah Diperbarui';
            }
            $data->perubahan_tanggal = $request->perubahan_tanggal ? json_encode($request->perubahan_tanggal) : null;

            $perubahanData = $request->perubahan_data;
            if (is_string($perubahanData)) {
                $decoded = json_decode($perubahanData, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $perubahanData = $decoded;
                }
            }
            $data->perubahan_data = !empty($perubahanData) ? json_encode($perubahanData) : null;

            $data->status   = 'WAITING PROCESS';
            $data->kategori = $request->kategori;

            if (($this->grade == 'MANAGER'  || $this->grade == 'SENIOR MANAGER') && $data->kategori == 'DATA') {
                $data->approved_by   = $this->karyawan;
                $data->approved_at = Carbon::now()->format('Y-m-d H:i:s');
            }

            $data->save();

            $user_tc = MasterKaryawan::where('id_department', 22)
                ->whereNotIn('id', [10, 15, 93, 123])
                ->where('is_active', true)
                ->pluck('id')
                ->toArray();

            Notification::whereIn('id', $user_tc)
                ->title('Ticket R-LHP !')
                ->message($message . ' Oleh ' . $this->karyawan . ' Perubahan ' . str_replace('_', ' ', $data->kategori))
                ->url('/request/ticket-rlhp')
                ->send();

            $getAtasan = GetAtasan::where('nama_lengkap', $this->karyawan)->get()->pluck('id');

            $isPerubahanData = $data->kategori == 'DATA';
            $isAlreadyApproved = ! empty($data->approved_by);
            Notification::whereIn('id', $getAtasan)
                ->title('Ticket R-LHP !')
                ->message($message . ' Oleh ' . $this->karyawan . ' Perubahan ' . str_replace('_', ' ', $data->kategori) . ($isPerubahanData && ! $isAlreadyApproved ? ' Yang Harus Disetujui Oleh Atasan' : ''))
                ->url('/request/ticket-rlhp')
                ->send();

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message,
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses Ticket R-LHP: ' . $e->getMessage(),
            ], 500);
        }
    }

    private function canApproveTicketRlhp(TicketRLHP $ticket): bool
    {
        if (! $this->isManagerGrade()) {
            return false;
        }

        if ($ticket->created_by === $this->karyawan) {
            return false;
        }

        $bawahanNames = GetBawahan::where('id', $this->user_id)->get()
            ->pluck('nama_lengkap')
            ->toArray();

        return in_array($ticket->created_by, $bawahanNames, true);
    }

    private function managerDataTicketApprovalPhaseError(?TicketRLHP $data)
    {
        if (! $data) {
            return response()->json([
                'success' => false,
                'message' => 'Ticket R-LHP tidak ditemukan',
            ], 404);
        }

        if (! $data->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Ticket R-LHP tidak aktif.',
            ], 422);
        }

        if ($data->kategori !== 'DATA') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya ticket kategori DATA yang memerlukan approve atasan.',
            ], 422);
        }

        if ($data->status !== 'WAITING PROCESS') {
            return response()->json([
                'success' => false,
                'message' => 'Ticket hanya dapat diproses saat berstatus WAITING PROCESS.',
            ], 422);
        }

        if (! empty($data->approved_by)) {
            return response()->json([
                'success' => false,
                'message' => 'Ticket ini sudah diapprove oleh ' . $data->approved_by . '.',
            ], 422);
        }

        if (! $this->canApproveTicketRlhp($data)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak berwenang memproses ticket ini. Hanya MANAGER/SENIOR MANAGER atasan dari pembuat ticket yang berwenang.',
            ], 403);
        }

        return null;
    }

    public function approveTicket(Request $request)
    {
        // dd($request->all());
        DB::beginTransaction();
        try {
            $data = TicketRLHP::where('is_active', true)->lockForUpdate()->find($request->id);
            if ($error = $this->managerDataTicketApprovalPhaseError($data)) {
                DB::rollBack();
                return $error;
            }

            $data->approved_by = $this->karyawan;
            $data->approved_at = Carbon::now()->format('Y-m-d H:i:s');

            $data->save();

            $message = 'Ticket R-LHP telah diapprove oleh ' . $this->karyawan . ' dan siap untuk diproses oleh tim Teknis';

            $user_tc = MasterKaryawan::where('id_department', 22)
                ->whereNotIn('id', [10, 15, 93, 123])
                ->where('is_active', true)
                ->pluck('id')
                ->toArray();

            Notification::whereIn('id', $user_tc)
                ->title('Ticket R-LHP Siap Diproses!')
                ->message($message)
                ->url('/request/ticket-rlhp')
                ->send();

            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket R-LHP Update')
                ->message($message)
                ->url('/request/ticket-rlhp')
                ->send();

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message,
            ], 200);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses Ticket R-LHP: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function rejectTicket(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = TicketRLHP::where('is_active', true)->lockForUpdate()->find($request->id);
            if ($error = $this->managerDataTicketApprovalPhaseError($data)) {
                DB::rollBack();
                return $error;
            }

            $notes = trim((string) ($request->notes ?? ''));
            if ($notes === '') {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Alasan penolakan wajib diisi.',
                ], 422);
            }

            $data->status         = 'REJECT';
            $data->rejected_by    = $this->karyawan;
            $data->rejected_time  = Carbon::now();
            $data->rejected_notes = $notes;
            $data->approved_by    = null;
            $data->approved_at    = null;

            $data->save();

            $message = 'Ticket R-LHP telah ditolak oleh ' . $this->karyawan;

            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket R-LHP Update')
                ->message($message)
                ->url('/request/ticket-rlhp')
                ->send();

            TicketRLHPConversationService::notifyConversationClosed($data, $this->karyawan);

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message,
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses Ticket R-LHP: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function getConversations(Request $request)
    {
        try {
            $ticket = TicketRLHP::find($request->ticket_id);
            if (! $ticket) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket tidak ditemukan',
                ], 404);
            }

            $conversations = TicketRLHPConversation::where('ticket_r_lhp_id', $ticket->id)
                ->orderBy('id', 'asc')
                ->get()
                ->map(function ($item) {
                    return TicketRLHPConversationService::formatConversation($item, $this->user_id);
                });

            return response()->json([
                'success' => true,
                'data' => $conversations,
                'is_closed' => TicketRLHPConversationService::isConversationClosed($ticket->status),
                'is_open' => TicketRLHPConversationService::isConversationOpen($ticket->status),
                'message' => 'Conversation berhasil diambil',
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function sendConversation(Request $request)
    {
        DB::beginTransaction();
        try {
            $message = trim($request->message ?? '');
            $hasAttachment = $request->hasFile('attachment');

            if (empty($request->ticket_id) || (empty($message) && ! $hasAttachment)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket ID dan pesan atau lampiran wajib diisi',
                ], 422);
            }

            $ticket = TicketRLHP::find($request->ticket_id);
            if (! $ticket) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket tidak ditemukan',
                ], 404);
            }

            if (TicketRLHPConversationService::isConversationClosed($ticket->status)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket sudah ditutup, tidak dapat mengirim pesan',
                ], 422);
            }

            if (! TicketRLHPConversationService::isConversationOpen($ticket->status)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Conversation belum dibuka. Ticket harus diproses terlebih dahulu',
                ], 422);
            }

            $attachmentFilename = null;
            if ($hasAttachment) {
                $file = $request->file('attachment');
                $allowedExt = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
                $ext = strtolower($file->getClientOriginalExtension());

                if (! in_array($ext, $allowedExt)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Format lampiran harus jpg, jpeg, png, gif, atau webp',
                    ], 422);
                }

                if ($file->getSize() > 2097152) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Ukuran lampiran maksimal 2MB',
                    ], 422);
                }

                $dir = 'ticket_rlhp/conversation';
                if (! file_exists(public_path($dir))) {
                    mkdir(public_path($dir), 0777, true);
                }

                $attachmentFilename = 'CONV_' . $ticket->nomor_ticket . '_' . time() . '.' . $ext;
                $file->move(public_path($dir), $attachmentFilename);
            }

            $conversation = TicketRLHPConversationService::createMessage(
                $ticket,
                $this->user_id,
                $this->karyawan,
                TicketRLHPConversationService::resolveSenderRole($this->department),
                $message ?: '[Lampiran gambar]',
                $attachmentFilename
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'data' => TicketRLHPConversationService::formatConversation($conversation, $this->user_id),
                'message' => 'Pesan berhasil dikirim',
            ], 200);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengirim pesan: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function markConversationRead(Request $request)
    {
        try {
            if (empty($request->ticket_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket ID wajib diisi',
                ], 422);
            }

            $ticket = TicketRLHP::find($request->ticket_id);
            if (! $ticket) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket tidak ditemukan',
                ], 404);
            }

            TicketRLHPConversationService::markAsRead($request->ticket_id, $this->user_id);

            return response()->json([
                'success' => true,
                'message' => 'Conversation ditandai sudah dibaca',
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function isProgrammingTeamView(Request $request): bool
    {
        $department = $request->attributes->get('user')->karyawan->id_department;

        return $department == 7 && !in_array($this->user_id, [10, 15, 93, 123]);
    }

    public function isTechnicalControlTeamView(Request $request): bool
    {
        $department = $request->attributes->get('user')->karyawan->id_department;

        return $department == 22 && !in_array($this->user_id, [10, 15, 93, 123]);
    }
}
