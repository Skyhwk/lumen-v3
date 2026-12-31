<?php

namespace App\Http\Controllers\api;


use App\Models\{MasterKaryawan,MasterRegulasi,MasterKategori,Parameter,MasterBakumutu,AksesMenu,TicketTechnicalControl,TicketTechnicalControlConversation};
use App\Services\{GetAtasan,Notification,GetBawahan,TicketTechnicalControlConversationService};
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Yajra\Datatables\Datatables;
use Carbon\Carbon;

class TicketTechnicalControlController extends Controller
{
    private const TECHNICAL_DEPT_ID = 22;
    private const REGULASI_CATEGORIES = ['Minta Regulasi', 'Tanya regulasi'];
    private const WORK_CATEGORIES = ['Isu Teknis', 'Meeting', 'Audit', 'Percepatan'];
    /** Hanya Isu Teknis yang langsung Belum Diproses tanpa approval atasan. */
    private const DIRECT_PROCESS_CATEGORIES = ['Isu Teknis'];
    private const CONTENT_DIR = 'ticket_technical_control';
    private const ATTACHMENT_DIR = 'ticket';

    // =========================================================================
    // HELPERS
    // =========================================================================

    private function isTechnicalDivision(): bool
    {
        return (int) $this->department === self::TECHNICAL_DEPT_ID;
    }

    private function isWorkCategory($kategori): bool
    {
        return in_array($kategori, self::WORK_CATEGORIES, true);
    }

    private function isRegulasiCategory($kategori): bool
    {
        return in_array($kategori, self::REGULASI_CATEGORIES, true);
    }

    private function requireKategoriRegulasi($value): MasterKategori
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            throw new \DomainException('Kategori regulasi wajib dipilih', 422);
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $kategori = $id ? MasterKategori::where('is_active', true)->find($id) : null;
        if (!$kategori) {
            throw new \DomainException('Pilih kategori regulasi yang aktif', 422);
        }

        return $kategori;
    }

    private function isDirectProcessCategory($kategori): bool
    {
        return in_array($kategori, self::DIRECT_PROCESS_CATEGORIES, true);
    }

    /** Semua kategori kecuali Isu Teknis wajib approval atasan dulu. */
    private function needsApproval($kategori): bool
    {
        return !$this->isDirectProcessCategory($kategori);
    }

    /**
     * Hanya Divisi Teknis / Teknis Data (id_department 22) yang boleh process/pending/reject/solve/forward.
     */
    private function assertTechnicalDivision(): void
    {
        if (!$this->isTechnicalDivision()) {
            throw new \DomainException('Hanya Divisi Teknis Data yang dapat memproses Ticket Technical Control', 403);
        }
    }

    /**
     * Validasi divisi + kategori + status untuk aksi tim teknis.
     * $action: process|pending|reject|solve|forward
     */
    private function assertCanProcess($ticket, string $action = 'process'): void
    {
        $this->assertTechnicalDivision();

        if (!$ticket) {
            throw new \DomainException('Ticket Technical Control tidak ditemukan', 404);
        }

        $isWork = $this->isWorkCategory($ticket->kategori);
        $isRegulasi = $this->isRegulasiCategory($ticket->kategori);

        if (!$isWork && !$isRegulasi) {
            throw new \DomainException('Kategori ticket tidak valid', 422);
        }

        if ($this->needsApproval($ticket->kategori) && empty($ticket->approved_by)) {
            throw new \DomainException('Ticket harus disetujui atasan terlebih dahulu', 422);
        }

        if ($action === 'forward' && !$isRegulasi) {
            throw new \DomainException('Forward hanya untuk ticket Minta Regulasi / Tanya regulasi', 422);
        }

        $allowedStatuses = [
            'process' => ['WAITING PROCESS', 'REOPEN', 'PENDING'],
            'pending' => ['WAITING PROCESS', 'REOPEN', 'PENDING'],
            'reject'  => ['WAITING PROCESS', 'REOPEN', 'PENDING', 'PROCESS'],
            'solve'   => ['PROCESS'],
            'forward' => ['PROCESS'],
        ];

        if (!in_array($ticket->status, $allowedStatuses[$action] ?? [], true)) {
            throw new \DomainException('Ticket dengan status ' . $ticket->status . ' tidak dapat di-' . $action, 422);
        }
    }

    private function assertIsCreator($ticket, string $message = 'Hanya pembuat ticket yang dapat melakukan aksi ini'): void
    {
        if (!$ticket) {
            throw new \DomainException('Ticket Technical Control tidak ditemukan', 404);
        }

        if ($ticket->created_by !== $this->karyawan) {
            throw new \DomainException($message, 403);
        }
    }

    private function errorResponse(\Throwable $th, string $prefix)
    {
        if ($th instanceof \DomainException) {
            $code = in_array($th->getCode(), [403, 404, 422], true) ? $th->getCode() : 422;

            return response()->json([
                'success' => false,
                'message' => $th->getMessage(),
            ], $code);
        }

        return response()->json([
            'success' => false,
            'message' => $prefix . $th->getMessage(),
        ], 500);
    }

    private function getTechnicalUserIds(): array
    {
        return MasterKaryawan::where('id_department', self::TECHNICAL_DEPT_ID)
            ->where('is_active', true)
            ->pluck('id')
            ->toArray();
    }

    private function readTicketDetailHtml($row): string
    {
        $dokumentasi = is_array($row->dokumentasi) ? $row->dokumentasi : [];
        $candidates = [];

        if (!empty($row->filename)) {
            $candidates[] = self::CONTENT_DIR . '/' . $row->filename;
        }
        if (!empty($dokumentasi['file_path'])) {
            $candidates[] = $dokumentasi['file_path'];
        }

        foreach ($candidates as $relativePath) {
            $filePath = public_path($relativePath);
            if (file_exists($filePath) && is_file($filePath)) {
                return file_get_contents($filePath);
            }
        }

        return '';
    }

    /**
     * Simpan HTML detail ke public/{dir}/{filename}; gambar base64 dipisah menjadi file.
     */
    private function saveHtmlContent($content, string $contentDir, string $filename): void
    {
        if (!file_exists(public_path($contentDir))) {
            mkdir(public_path($contentDir), 0777, true);
        }

        $cleanContent = '';
        if (!empty($content)) {
            $dom = new \DOMDocument();
            libxml_use_internal_errors(true);
            $dom->loadHtml('<?xml encoding="utf-8" ?>' . $content, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
            libxml_clear_errors();

            foreach ($dom->childNodes as $node) {
                if ($node->nodeType === XML_PI_NODE) {
                    $dom->removeChild($node);
                    break;
                }
            }
            $dom->encoding = 'UTF-8';

            foreach ($dom->getElementsByTagName('img') as $k => $img) {
                $src = $img->getAttribute('src');
                if (preg_match('/^data:image\/(\w+);base64,/', $src, $matches)) {
                    $ext = strtolower($matches[1]) === 'jpeg' ? 'jpg' : strtolower($matches[1]);
                    $binary = base64_decode(substr($src, strpos($src, ',') + 1));
                    $imageName = str_replace('.', '', microtime(true)) . '_' . $k . '.' . $ext;
                    file_put_contents(public_path($contentDir . '/' . $imageName), $binary);
                    $img->setAttribute('src', \URL::asset($contentDir . '/' . $imageName));
                }
            }

            $cleanContent = trim($dom->saveHTML());
        }

        file_put_contents(public_path($contentDir . '/' . $filename), $cleanContent);
    }

    private function baseTicketListQuery(Request $request)
    {
        if ($this->isTechnicalDivision()) {
            return TicketTechnicalControl::where('is_active', true)
                ->orderBy('id', 'desc');
        }

        $getBawahan = GetBawahan::where('id', $this->user_id)->get()->pluck('nama_lengkap')->toArray();

        return TicketTechnicalControl::whereIn('request_by', $getBawahan)
            ->where('is_active', true)
            ->orderBy('id', 'desc');
    }

    private function applyStatusTabFilter($query, ?string $statusTab)
    {
        if (!$statusTab) {
            return $query;
        }

        switch ($statusTab) {
            case 'waiting_approval':
                // Semua kategori kecuali Isu Teknis, belum di-approve atasan.
                return $query
                    ->whereNotIn('kategori', self::DIRECT_PROCESS_CATEGORIES)
                    ->whereNull('approved_by')
                    ->where('status', 'WAITING PROCESS');
            case 'waiting_process':
                return $query->where(function ($builder) {
                    $builder->where('status', 'REOPEN')
                        ->orWhere(function ($waiting) {
                            $waiting->where('status', 'WAITING PROCESS')
                                ->where(function ($approvalScope) {
                                    $approvalScope->whereIn('kategori', self::DIRECT_PROCESS_CATEGORIES)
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

    private function makeTicketDatatable($data, bool $includeCanApprove = false, array $getBawahan = [])
    {
        $datatable = Datatables::of($data)
            ->addColumn('reff', function ($row) {
                return $this->readTicketDetailHtml($row);
            })
            ->addColumn('unread_count', function ($row) {
                return TicketTechnicalControlConversationService::getUnreadCount($row->id, $this->user_id);
            })
            // Pastikan dokumentasi (JSON/array + attachment) tidak ter-escape jadi string rusak.
            ->editColumn('dokumentasi', function ($row) {
                $dokumentasi = $row->dokumentasi;
                if (is_string($dokumentasi)) {
                    $decoded = json_decode($dokumentasi, true);
                    return is_array($decoded) ? $decoded : $dokumentasi;
                }
                return is_array($dokumentasi) ? $dokumentasi : null;
            });

        if ($includeCanApprove) {
            $datatable->addColumn('can_approve', function ($row) use ($getBawahan) {
                return in_array($row->created_by, $getBawahan) && $this->karyawan != $row->created_by;
            });
        }

        return $datatable->make(true);
    }

    // =========================================================================
    // LIST / DETAIL
    // =========================================================================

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

            if ($this->isTechnicalDivision()) {
                return $this->makeTicketDatatable($data);
            }

            $getBawahan = GetBawahan::where('id', $this->user_id)->get()->pluck('nama_lengkap')->toArray();

            return $this->makeTicketDatatable($data, true, $getBawahan);
        } catch (\Exception $e) {
            return response()->json([
                'data' => [],
                'message' => $e->getMessage(),
            ], 201);
        }
    }

    public function show(Request $request)
    {
        try {
            $id = (int) $request->input('id');
            if ($id < 1) {
                return response()->json(['message' => 'id wajib'], 422);
            }

            $ticket = $this->baseTicketListQuery($request)->where('id', $id)->first();
            if (!$ticket) {
                return response()->json(['message' => 'Ticket tidak ditemukan'], 404);
            }

            $ticket->reff = $this->readTicketDetailHtml($ticket);
            $ticket->unread_count = TicketTechnicalControlConversationService::getUnreadCount($ticket->id, $this->user_id);

            if (!$this->isTechnicalDivision()) {
                $getBawahan = GetBawahan::where('id', $this->user_id)->get()->pluck('nama_lengkap')->toArray();
                $ticket->can_approve = in_array($ticket->created_by, $getBawahan) && $this->karyawan != $ticket->created_by;
            }

            return response()->json(['success' => true, 'data' => $ticket]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function getAllMenu(Request $request)
    {
        try {
            $masterKaryawan = MasterKaryawan::where('id', $this->user_id)->first();
            $menu = AksesMenu::select('akses')->where('user_id', $masterKaryawan->user_id)->first();
            if ($menu && is_string($menu->akses)) {
                $menus = json_decode($menu->akses, true);
            } else if ($menu && is_array($menu->akses)) {
                $menus = $menu->akses;
            } else {
                return response()->json([
                    'data' => [],
                    'message' => 'Invalid format for akses data.',
                ], 400);
            }
            if (is_array($menus)) {
                $allMenu = array_map(function ($item) {
                    return ['name' => $item['name']];
                }, $menus);

                return response()->json([
                    'success' => true,
                    'data' => $allMenu,
                    'message' => 'Available Menu data retrieved successfully',
                ], 200);
            } else {
                return response()->json([
                    'data' => [],
                    'message' => 'Data tidak sesuai format array.',
                ], 400);
            }
        } catch (\Exception $e) {
            return response()->json([
                'data' => [],
                'message' => $e->getMessage(),
            ], 500);
        }
    }



    public function void(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = TicketTechnicalControl::find($request->id);
            if (!$data) {
                throw new \DomainException('Ticket Technical Control tidak ditemukan', 404);
            }
            if (in_array($data->status, ['DONE', 'VOID'], true)) {
                throw new \DomainException('Ticket dengan status ' . $data->status . ' tidak dapat di-void', 422);
            }

            $data->status = 'VOID';
            $data->void_by = $this->karyawan;
            $data->void_time = Carbon::now();
            $data->void_notes = $request->notes ?: $request->reason;
            $message = 'Ticket Technical Control telah di void';

            $data->save();

            if ($this->karyawan == $data->created_by) {
                Notification::whereIn('id', $this->getTechnicalUserIds())
                    ->title('Ticket Technical Control Update')
                    ->message($message . ' Oleh ' . $this->karyawan)
                    ->url('/request/ticket-technical-control')
                    ->send();
            } else {
                Notification::where('nama_lengkap', $data->created_by)
                    ->title('Ticket Technical Control Update')
                    ->message($message . ' Oleh ' . $this->karyawan)
                    ->url('/request/ticket-technical-control')
                    ->send();
            }

            TicketTechnicalControlConversationService::notifyConversationClosed($data, $this->karyawan);

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return $this->errorResponse($th, 'Gagal Proses void Ticket Technical Control: ');
        }
    }

    public function delete(Request $request)
    {
        try {
            $data = TicketTechnicalControl::find($request->id);
            $this->assertIsCreator($data, 'Hanya pembuat ticket yang dapat menghapus ticket ini');

            if ($data->status !== 'WAITING PROCESS') {
                throw new \DomainException('Ticket tidak dapat dihapus karena sudah diproses', 422);
            }

            $data->is_active = false;
            $data->save();

            return response()->json([
                'success' => true,
                'message' => 'Ticket Technical Control telah dihapus',
            ], 200);
        } catch (\Throwable $th) {
            return $this->errorResponse($th, 'Gagal menghapus Ticket Technical Control: ');
        }
    }

    // Done By Client (pembuat ticket)
    public function approve(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = TicketTechnicalControl::find($request->id);
            $this->assertIsCreator($data, 'Hanya pembuat ticket yang dapat menyatakan ticket selesai (Done)');

            if ($data->status !== 'SOLVE') {
                throw new \DomainException('Ticket hanya dapat di-Done setelah berstatus SOLVE', 422);
            }

            $data->status = 'DONE';
            $data->done_by = $this->karyawan;
            $data->done_time = Carbon::now();
            $message = 'Ticket Technical Control telah dinyatakan selesai';

            $data->save();

            Notification::whereIn('id', $this->getTechnicalUserIds())
                ->title('Ticket Technical Control Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-technical-control')
                ->send();

            TicketTechnicalControlConversationService::notifyConversationClosed($data, $this->karyawan);

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return $this->errorResponse($th, 'Gagal Proses menyelesaikan Ticket Technical Control: ');
        }
    }

    // Done by Worker
    public function solve(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = TicketTechnicalControl::find($request->id);
            $this->assertCanProcess($data, 'solve');

            $data->status = 'SOLVE';
            $data->solve_by = $this->karyawan;
            $data->solve_time = Carbon::now();
            $message = 'Ticket Technical Control dinyatakan selesai';

            $data->save();

            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket Technical Control Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-technical-control')
                ->send();

            TicketTechnicalControlConversationService::notifyConversationClosed($data, $this->karyawan);

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return $this->errorResponse($th, 'Gagal Proses solve Ticket Technical Control: ');
        }
    }

    // Reject by Worker
    public function reject(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = TicketTechnicalControl::find($request->id);
            $this->assertCanProcess($data, 'reject');

            $data->status = 'REJECT';
            $data->rejected_by = $this->karyawan;
            $data->rejected_time = Carbon::now();
            $data->rejected_notes = $request->notes;
            $message = 'Ticket Technical Control telah di reject';

            $data->save();

            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket Technical Control Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-technical-control')
                ->send();

            TicketTechnicalControlConversationService::notifyConversationClosed($data, $this->karyawan);

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return $this->errorResponse($th, 'Gagal Proses reject Ticket Technical Control: ');
        }
    }

    public function reOpen(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = TicketTechnicalControl::find($request->id);
            if (!$data) {
                throw new \DomainException('Ticket Technical Control tidak ditemukan', 404);
            }

            if ($data->status !== 'SOLVE') {
                throw new \DomainException('Ticket hanya dapat di-reopen setelah berstatus SOLVE', 422);
            }

            // Pembuat ticket, atau atasan pembuat (non Divisi Teknis) yang melihat ticket tersebut
            $canReopen = $data->created_by === $this->karyawan;
            if (!$canReopen && !$this->isTechnicalDivision()) {
                $getBawahan = GetBawahan::where('id', $this->user_id)->get()->pluck('nama_lengkap')->toArray();
                $canReopen = in_array($data->request_by, $getBawahan);
            }
            if (!$canReopen) {
                throw new \DomainException('Anda tidak memiliki hak untuk re-open ticket ini', 403);
            }

            $data->status = 'REOPEN';
            $data->reopened_by = $this->karyawan;
            $data->reopened_time = Carbon::now();
            $data->reopened_notes = $request->notes;
            $message = 'Ticket Technical Control telah di re-open';

            $data->save();

            if (!empty($data->solve_by)) {
                Notification::where('nama_lengkap', $data->solve_by)
                    ->title('Ticket Technical Control Update')
                    ->message($message . ' Oleh ' . $this->karyawan)
                    ->url('/request/ticket-technical-control')
                    ->send();
            }

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return $this->errorResponse($th, 'Gagal Proses re-open Ticket Technical Control: ');
        }
    }

    // Pending by Worker
    public function pending(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = TicketTechnicalControl::find($request->id);
            $this->assertCanProcess($data, 'pending');

            $data->status = 'PENDING';
            $data->pending_by = $this->karyawan;
            $data->pending_time = Carbon::now();
            $data->pending_notes = $request->notes;
            $message = 'Ticket Technical Control telah di pending';

            $data->save();

            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket Technical Control Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-technical-control')
                ->send();

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return $this->errorResponse($th, 'Gagal Proses pending Ticket Technical Control: ');
        }
    }

    // Process by Worker
    public function process(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = TicketTechnicalControl::find($request->id);
            $this->assertCanProcess($data, 'process');

            $data->status = 'PROCESS';
            $data->process_by = $this->karyawan;
            $data->process_time = Carbon::now();
            $message = 'Ticket Technical Control sedang di process';

            $data->save();

            DB::commit();

            if ($this->karyawan == $data->created_by) {
                Notification::whereIn('id', $this->getTechnicalUserIds())
                    ->title('Ticket Technical Control Update')
                    ->message($message . ' Oleh ' . $this->karyawan)
                    ->url('/request/ticket-technical-control')
                    ->send();
            } else {
                Notification::where('nama_lengkap', $data->created_by)
                    ->title('Ticket Technical Control Update')
                    ->message($message . ' Oleh ' . $this->karyawan)
                    ->url('/request/ticket-technical-control')
                    ->send();
            }

            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return $this->errorResponse($th, 'Gagal Proses process Ticket Technical Control: ');
        }
    }

    /**
     * Susun dokumentasi untuk kategori "Tanya regulasi" (detail HTML disimpan sebagai file .txt).
     */
    private function buildTanyaRegulasiDokumentasi(Request $request, string $microtime): array
    {
        $filename = $microtime . '.txt';
        // Ini HTML mentah dari Summernote
        $content = $request->details;
        $contentDir = self::CONTENT_DIR;

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);

        // Cek apakah content kosong untuk menghindari error DOMDocument
        if (!empty($content)) {
            $dom->loadHtml($content, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
            $images = $dom->getElementsByTagName('img');

            if (!file_exists(public_path($contentDir))) {
                mkdir(public_path($contentDir), 0777, true);
            }

            foreach ($images as $k => $img) {
                $data_img = $img->getAttribute('src');

                // Cek apakah src mengandung base64
                if (preg_match('/data:image/', $data_img)) {
                    list($type, $data_img) = explode(';', $data_img);
                    list(, $data_img)      = explode(',', $data_img);
                    $data_img = base64_decode($data_img);

                    // Buat nama file unik untuk gambar
                    $imageName = time() . '_' . $k . '.png';
                    $path = public_path($contentDir . '/' . $imageName);

                    // Simpan file gambar fisik
                    file_put_contents($path, $data_img);

                    // Ganti atribut src dari base64 menjadi URL gambar
                    $img->removeAttribute('src');
                    $img->setAttribute('src', \URL::asset($contentDir . '/' . $imageName));
                }
            }
            // Ambil HTML yang sudah bersih dari base64
            $cleanContent = $dom->saveHTML();
        } else {
            $cleanContent = '';
            if (!file_exists(public_path($contentDir))) {
                mkdir(public_path($contentDir), 0777, true);
            }
        }

        // Simpan $cleanContent ke dalam file .txt, BUKAN $content
        file_put_contents(public_path($contentDir . '/' . $filename), $cleanContent);

        // Array disimpan ke kolom JSON 'dokumentasi' (cast 'array' di model)
        return [
            'kategori'  => $request->kategori,
            'regulasi'  => $request->regulasi,
            'file_path' => $contentDir . '/' . $filename, // Path file .txt yang berisi HTML bersih
        ];
    }

    /**
     * Lampiran opsional. Mengembalikan nama file di folder ticket, atau lampiran lama bila tidak diganti.
     */
    private function storeOptionalAttachment(Request $request, array $previousDokumentasi, string $microtime, ?string &$oldAttachment): ?string
    {
        if ($request->hasFile('dokumentasi')) {
            $file = $request->file('dokumentasi');
            $ext = strtolower($file->getClientOriginalExtension());
            $allowedExt = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'zip', 'rar'];
            if (!in_array($ext, $allowedExt, true)) {
                throw new \DomainException('Format lampiran tidak didukung', 422);
            }

            if (!file_exists(public_path(self::ATTACHMENT_DIR))) {
                mkdir(public_path(self::ATTACHMENT_DIR), 0777, true);
            }

            $attachmentName = 'TECHNICAL_' . $microtime . '_' . substr(md5(uniqid('', true)), 0, 6) . '.' . $ext;
            $file->move(public_path(self::ATTACHMENT_DIR), $attachmentName);

            if (!empty($previousDokumentasi['attachment']) && is_string($previousDokumentasi['attachment'])) {
                $oldAttachment = self::ATTACHMENT_DIR . '/' . basename($previousDokumentasi['attachment']);
            }

            return $attachmentName;
        }

        if (!empty($previousDokumentasi['attachment']) && is_string($previousDokumentasi['attachment'])) {
            return $previousDokumentasi['attachment'];
        }

        return null;
    }

    private function removePublicFile(?string $relativePath): void
    {
        if (empty($relativePath)) {
            return;
        }

        $fullPath = public_path($relativePath);
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }

    public function store(Request $request)
    {
        DB::beginTransaction();
        try {
            $kategori = $request->kategori;
            $isWork = $this->isWorkCategory($kategori);

            if (!$isWork && !$this->isRegulasiCategory($kategori)) {
                throw new \DomainException('Kategori ticket tidak valid', 422);
            }

            $microtime = str_replace(".", "", microtime(true));
            $isCreate = empty($request->id);
            $previousDokumentasi = [];

            if ($isCreate) { //insert
                $data = new TicketTechnicalControl();
                $data->request_by = $this->karyawan;
                $data->created_by = $this->karyawan;
                $data->created_at = Carbon::now();
                $data->request_time = Carbon::now();
                $data->nomor_ticket = $microtime;
                $message = 'Ticket Technical Control Telah Ditambahkan';
            } else { //update
                $data = TicketTechnicalControl::where('id', $request->id)->first();
                $this->assertIsCreator($data, 'Hanya pembuat ticket yang dapat mengubah ticket ini');

                if ($data->status !== 'WAITING PROCESS') {
                    throw new \DomainException('Ticket tidak dapat diubah karena sudah diproses', 422);
                }

                $previousDokumentasi = is_array($data->dokumentasi) ? $data->dokumentasi : [];
                $data->updated_by = $this->karyawan;
                $data->updated_at = Carbon::now();
                $message = 'Ticket Technical Control Telah Diupdate';
            }

            $oldContentPath = null;
            $oldAttachment = null;

            if ($isWork) {
                // Kategori kerja: detail wajib, lampiran opsional, TANPA approval
                $details = (string) $request->details;
                if (trim(strip_tags($details)) === '' && stripos($details, '<img') === false) {
                    throw new \DomainException('Detail permasalahan wajib diisi', 422);
                }

                $attachmentName = $this->storeOptionalAttachment($request, $previousDokumentasi, $microtime, $oldAttachment);

                $filename = $microtime . '.txt';
                $this->saveHtmlContent($details, self::CONTENT_DIR, $filename);

                if (!empty($previousDokumentasi['file_path'])) {
                    $oldContentPath = $previousDokumentasi['file_path'];
                }
                if (!$isCreate && !empty($data->filename)) {
                    $oldContentPath = self::CONTENT_DIR . '/' . $data->filename;
                }

                // filename dipakai sebagai referensi utama; file_path di dokumentasi sebagai fallback
                if (Schema::hasColumn('ticket_technical_control', 'filename')) {
                    $data->filename = $filename;
                }
                $data->dokumentasi = [
                    'kategori'  => $kategori,
                    'file_path' => self::CONTENT_DIR . '/' . $filename,
                    'attachment' => $attachmentName,
                ];
                $data->approved_by = null;
                $data->approved_at = null;
            } elseif ($kategori === 'Tanya regulasi') {
                $dokumentasi = $this->buildTanyaRegulasiDokumentasi($request, $microtime);
                $attachmentName = $this->storeOptionalAttachment($request, $previousDokumentasi, $microtime, $oldAttachment);
                if ($attachmentName) {
                    $dokumentasi['attachment'] = $attachmentName;
                }
                $data->dokumentasi = $dokumentasi;
            } else {
                // Minta Regulasi (yang sudah berjalan)
                if (trim((string) $request->regulasi) === '') {
                    throw new \DomainException('Regulasi wajib diisi', 422);
                }

                if ($isCreate) {
                    $this->requireKategoriRegulasi($request->input('kategori_regulasi'));
                }

                $dokumentasi = [
                    'regulasi'          => $request->regulasi,
                    'kategori_regulasi' => $request->kategori_regulasi,
                    'parameter'         => $request->parameter,
                    'deskripsi'         => $request->deskripsi,
                ];
                $attachmentName = $this->storeOptionalAttachment($request, $previousDokumentasi, $microtime, $oldAttachment);
                if ($attachmentName) {
                    $dokumentasi['attachment'] = $attachmentName;
                }
                $data->dokumentasi = $dokumentasi;
            }

            $data->status = 'WAITING PROCESS';
            $data->kategori = $kategori;

            if ($this->grade == 'MANAGER' && $this->needsApproval($data->kategori)) {
                $data->approved_by = $this->karyawan;
                $data->approved_at = Carbon::now()->format('Y-m-d H:i:s');
            }

            $data->save();

            // Hapus file lama setelah data baru tersimpan
            $newContentPath = is_array($data->dokumentasi) ? ($data->dokumentasi['file_path'] ?? null) : null;
            if ($oldContentPath && $oldContentPath !== $newContentPath) {
                $this->removePublicFile($oldContentPath);
            }
            $this->removePublicFile($oldAttachment);

            Notification::whereIn('id', $this->getTechnicalUserIds())
                ->title('Ticket Technical Control !')
                ->message($message . ' Oleh ' . $this->karyawan . ' Tingkat Masalah ' . str_replace('_', ' ', $data->kategori))
                ->url('/request/ticket-technical-control')
                ->send();

            if ($this->needsApproval($data->kategori) && empty($data->approved_by)) {
                $getAtasan = GetAtasan::where('nama_lengkap', $this->karyawan)->get()->pluck('id');

                Notification::whereIn('id', $getAtasan)
                    ->title('Ticket Technical Control !')
                    ->message($message . ' Oleh ' . $this->karyawan . ' Tingkat Masalah ' . str_replace('_', ' ', $data->kategori) . ' Yang Harus Disetujui Oleh Atasan')
                    ->url('/request/ticket-technical-control')
                    ->send();
            }

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $e) {
            DB::rollback();
            return $this->errorResponse($e, 'Gagal Proses Ticket Technical Control: ');
        }
    }

    public function approveTicket(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = TicketTechnicalControl::find($request->id);
            if (!$data) {
                throw new \DomainException('Ticket Technical Control tidak ditemukan', 404);
            }

            if (!$this->needsApproval($data->kategori)) {
                throw new \DomainException('Ticket Isu Teknis tidak memerlukan approval atasan', 422);
            }

            if ($data->status !== 'WAITING PROCESS' || !empty($data->approved_by)) {
                throw new \DomainException('Ticket tidak dapat di-approve', 422);
            }

            $getBawahan = GetBawahan::where('id', $this->user_id)->get()->pluck('nama_lengkap')->toArray();
            if (!in_array($data->created_by, $getBawahan) || $this->karyawan == $data->created_by) {
                throw new \DomainException('Anda tidak memiliki hak untuk meng-approve ticket ini', 403);
            }

            $data->approved_by = $this->karyawan;
            $data->approved_at = Carbon::now()->format('Y-m-d H:i:s');

            $data->save();

            $message = 'Ticket Technical Control telah diapprove oleh ' . $this->karyawan .' dan siap untuk diproses oleh tim TECHNICAL CONTROL';

            Notification::whereIn('id', $this->getTechnicalUserIds())
                ->title('Ticket Technical Control Siap Diproses!')
                ->message($message)
                ->url('/request/ticket-technical-control')
                ->send();

            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket Technical Control Update')
                ->message($message)
                ->url('/request/ticket-technical-control')
                ->send();

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $e) {
            DB::rollback();
            return $this->errorResponse($e, 'Gagal Proses Ticket Technical Control: ');
        }
    }

    public function getParameter(Request $request){
        try {
            // 1. Ambil Master Parameter
            $data = Parameter::with('hargaParameter')
                ->whereHas('hargaParameter')
                ->where('is_active', true)
                ->where('id_kategori', $request->id_kategori)
                ->select('id', 'nama_lab', 'nama_regulasi', 'nama_lhp', 'method', 'satuan', 'id_kategori')
                ->get();

            // 2. Ambil Data Bakumutu yang sudah ada
            // PENTING: Tambahkan 'id_parameter' di select agar bisa dijodohkan
            $existingBakumutu = MasterBakumutu::where('id_regulasi', $request->regulasi)
                ->whereIn('id_parameter', (array)$request->parameter)
                ->where('is_active', 1)
                ->select('id_parameter', 'satuan', 'method', 'baku_mutu', 'nama_header', 'durasi_pengukuran', 'akreditasi')
                ->get()
                ->keyBy('id_parameter'); // Kita kunci berdasarkan ID parameter

            // 3. Proses Combine menggunakan map
            $combinedData = $data->map(function ($item) use ($existingBakumutu) {
                // Cek apakah parameter ini punya data di tabel bakumutu
                $bakumutu = $existingBakumutu->get($item->id);

                if ($bakumutu) {
                    // LOGIKA: Jika di bakumutu ada isinya, timpa (override) data aslinya
                    // Jika bakumutu->method kosong/null, dia akan tetap pakai item->method (aslinya)
                    $item->method = $bakumutu->method ?? $item->method;
                    $item->satuan = $bakumutu->satuan ?? $item->satuan;
                    
                    // Tambahkan field tambahan dari bakumutu agar frontend bisa baca (baku_mutu, dsb)
                    $item->baku_mutu = $bakumutu->baku_mutu;
                    $item->nama_header = $bakumutu->nama_header;
                    $item->durasi_pengukuran = $bakumutu->durasi_pengukuran;
                    $item->akreditasi = $bakumutu->akreditasi;
                    $item->is_existing = true; // Flag tambahan (opsional) buat pembeda di UI
                } else {
                    // Jika tidak ada di bakumutu, set default field tambahan jadi null
                    $item->baku_mutu = null;
                    $item->nama_header = null;
                    $item->is_existing = false;
                }

                return $item;
            });

            return response()->json([
                'message' => 'Data Parameter berhasil ditampilkan',
                'data' => $combinedData // Namanya tetap 'data' sesuai permintaan Anda
            ], 200);

        } catch (\Throwable $th) {
            return response()->json([
                'line' => $th->getLine(),
                'file' => $th->getFile(),
                'message' => $th->getMessage()
            ], 500);
        }
    }

    public function getKategoriRegulasi(Request $request)
    {
        try {
            $data = MasterKategori::where('is_active', true)->select('id', 'nama_kategori')->get();
            return response()->json([
                'message' => 'Data Kategori berhasil ditampilkan',
                'data' => $data
            ], 200);
        } catch (\Throwable $th) {
            //throw $th;
            return response()->json(['line'=>$th->getLine(),'file'=>$th->getFile,'message'=>$th->getMessage()],500);
        }
    }
    public function getRegulasi(Request $request)
    {
        try {
            $data = MasterRegulasi::with(['bakumutu'])->where('is_active', true)->get();
            
            return response()->json(['message'=>'Data Regulasi Berhasil Di tampilkan','data'=>$data],200);
        } catch (\Throwable $th) {
            //throw $th;
            return response()->json(['line'=>$th->getLine(),'file'=>$th->getFile,'message'=>$th->getMessage()],500);
        }
    }

    public function forward(Request $request)
    {
        try {
            $guardTicket = TicketTechnicalControl::find($request->id);
            $this->assertCanProcess($guardTicket, 'forward');
            $forwardKategori = $guardTicket->kategori;

            DB::transaction(function () use ($request, $forwardKategori) {
                $timestamp = DATE('Y-m-d H:i:s');
                if ($forwardKategori === 'Minta Regulasi') {
                    // Ambil data ticket untuk mendapatkan info regulasi & parameter yang di-request
                    $ticket = TicketTechnicalControl::find($request->id);
    
                    if (!$ticket) {
                        throw new \Exception('Ticket tidak ditemukan');
                    }
    
                    // Parse dokumentasi/deskripsi ticket untuk ambil id regulasi & parameter
                    $ticketDetails    = $ticket->dokumentasi;
                    $deskripsiRegulasi = $ticketDetails['deskripsi'] ?? null;
                    $inputRegulasi = $request->input('regulasi', $ticketDetails['regulasi'] ?? '');
                    if (!is_string($inputRegulasi) || trim($inputRegulasi) === '') {
                        throw new \DomainException('Regulasi wajib diisi', 422);
                    }
                    $inputRegulasi = trim($inputRegulasi);
                    $kategori = $this->requireKategoriRegulasi(
                        $request->input('kategori_regulasi', $request->id_kategori_regulasi)
                    );
                    $kategoriId = (int) $kategori->id;

                    // Setiap kartu parameter mengirim forward_satuan, termasuk saat satuan kosong.
                    $parameterIds = array_keys((array) $request->input('forward_satuan', []));
                    $kategoriLama = $ticketDetails['kategori_regulasi'] ?? $ticketDetails['id_kategori'] ?? null;
                    if ((int) $kategoriLama !== $kategoriId) {
                        if (!empty($ticketDetails['parameter']) && !$parameterIds) {
                            throw new \DomainException('Pilih ulang parameter sesuai kategori regulasi', 422);
                        }
                        $ticketDetails['parameter'] = array_map('strval', $parameterIds);
                    }
                    if ($parameterIds && Parameter::where('id_kategori', $kategoriId)
                        ->where('is_active', true)->whereHas('hargaParameter')
                        ->whereIn('id', $parameterIds)->count() !== count($parameterIds)) {
                        throw new \DomainException('Parameter tidak sesuai dengan kategori regulasi', 422);
                    }
    
                    $finalIdRegulasi = null;
                    // 1. Cari regulasi di database yang namanya sama persis dan is_active = 1
                    $existingRegulasi = MasterRegulasi::where('peraturan', $inputRegulasi)
                                                    ->where('id_kategori', $kategoriId)
                                                    ->where('is_active', 1)
                                                    ->first();
                    // CEK LOGIKA: Apakah value berupa angka (termasuk string angka "001") atau bukan?
                    if ($existingRegulasi) {
                        // 2a. Jika ADA: Langsung gunakan ID-nya, tidak perlu insert baru
                        $finalIdRegulasi = $existingRegulasi->id;
                        if($existingRegulasi->deskripsi == null){
                            $existingRegulasi->deskripsi = $deskripsiRegulasi;
                            $existingRegulasi->save();
                        }
                    } else {
                        // Jika bukan angka (berarti teks nama regulasi baru), Insert Regulasi Baru dulu
                        // Note: Sesuaikan 'MasterRegulasi' dan nama kolomnya dengan model di project Anda
                        $newRegulasi = MasterRegulasi::create([
                            'peraturan'     => $inputRegulasi, // Value teks tadi dijadikan nama regulasi
                            'nama_kategori' => $kategori->nama_kategori,
                            'id_kategori' => $kategoriId,
                            'deskripsi' => $request->deskripsi,
                            'created_by'        => $this->karyawan,
                            'created_at'        => $timestamp,
                        ]);
                        
                        // Dapatkan ID regulasi yang baru saja di-insert
                        $finalIdRegulasi = $newRegulasi->id; 
                    }
    
                    // --- Dari titik ini ke bawah, gunakan $finalIdRegulasi ---
    
                    // Ambil existing bakumutu berdasarkan regulasi ini
                    $existingBakumutuIds = MasterBakumutu::where('id_regulasi', $finalIdRegulasi)
                        ->pluck('id')
                        ->toArray();
    
                    // Loop parameter yang dikirim dari forward form
                    if ($request->has('forward_satuan') && is_array($request->forward_satuan)) {
                            foreach ($request->forward_satuan as $idParameter => $satuan) {
                                
                                // Data yang digunakan untuk MENCARI (Unique Key)
                                $searchKey = [
                                    'id_regulasi'  => $finalIdRegulasi,
                                    'id_parameter' => $idParameter,
                                    'is_active'    => 1
                                ];

                                // Data yang akan di-INSERT atau di-UPDATE
                                $data = [
                                    'satuan'            => $satuan,
                                    'method'            => $request->forward_method[$idParameter] ?? null,
                                    'baku_mutu'         => ($request->forward_baku_mutu[$idParameter] ?? '') !== '' 
                                                        ? $request->forward_baku_mutu[$idParameter] : null,
                                    'nama_header'       => $request->forward_nama_header[$idParameter] ?? null,
                                    'durasi_pengukuran' => $request->forward_durasi_pengukuran[$idParameter] ?? null,
                                    'akreditasi'        => $request->forward_akreditasi[$idParameter] ?? null,
                                    'updated_by'        => $this->karyawan,
                                    'updated_at'        => $timestamp,
                                ];

                                // Fungsi ini otomatis Cek: Jika ada maka Update, Jika tidak ada maka Create
                                $bakumutu = MasterBakumutu::updateOrCreate($searchKey, $data);

                                // Jika ternyata baru dibuat (bukan update), tambahkan info created_by
                                if ($bakumutu->wasRecentlyCreated) {
                                    $bakumutu->update([
                                        'created_by' => $this->karyawan,
                                        'created_at' => $timestamp
                                    ]);
                                }
                            }
                        }
    
                    // Update status ticket menjadi PROCESS/DONE setelah forward berhasil
                    $ticketDetails['regulasi'] = $inputRegulasi;
                    $ticketDetails['kategori_regulasi'] = (string) $kategoriId;
                    $ticketDetails['nama_kategori_regulasi'] = $kategori->nama_kategori;
                    $ticketDetails['id_regulasi'] = $finalIdRegulasi;
                    $ticket->dokumentasi = $ticketDetails;
                    $ticket->status     = 'SOLVE';
                    $ticket->updated_by = $this->karyawan;
                    $ticket->updated_at = $timestamp;
                    $ticket->solve_by  = $this->karyawan;
                    $ticket->solve_time  = $timestamp;
                    $ticket->save();
                    
                }else{
                    $microtime = str_replace(".", "", microtime(true));
                    $uniq_id = $microtime;
                    $filename = $microtime . '.txt';
    
                    // Ini HTML mentah dari Summernote
                    $content = $request->jawab; 
                    $contentDir = 'ticket_technical_control_jawab';
    
                    $dom = new \DOMDocument();
                    libxml_use_internal_errors(true);
                    
                    // Cek apakah content kosong untuk menghindari error DOMDocument
                    if (!empty($content)) {
                        $dom->loadHtml($content, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
                        $images = $dom->getElementsByTagName('img');
                        
                        if (!file_exists(public_path($contentDir))) {
                            mkdir(public_path($contentDir), 0777, true);
                        }
                        
                        foreach($images as $k => $img){
                            $data_img = $img->getAttribute('src');
                            
                            // Cek apakah src mengandung base64
                            if(preg_match('/data:image/', $data_img)){
                                list($type, $data_img) = explode(';', $data_img);
                                list(, $data_img)      = explode(',', $data_img);
                                $data_img = base64_decode($data_img);
    
                                // Buat nama file unik untuk gambar
                                $imageName = time() . '_' . $k . '.png';
                                $path = public_path($contentDir . '/' . $imageName);
    
                                // Simpan file gambar fisik
                                file_put_contents($path, $data_img);
                                
                                // Ganti atribut src dari base64 menjadi URL gambar
                                $img->removeAttribute('src');
                                $img->setAttribute('src', \URL::asset($contentDir . '/' . $imageName));
                            }
                        }
                        // Ambil HTML yang sudah bersih dari base64
                        $cleanContent = $dom->saveHTML();
                    } else {
                        $cleanContent = '';
                    }
    
                    // KOREKSI: Simpan $cleanContent ke dalam file .txt, BUKAN $content
                    file_put_contents(public_path($contentDir . '/' . $filename), $cleanContent);
    
                    // JAWABAN: Susun array untuk disimpan ke dalam kolom JSON 'dokumentasi'
                    $ticket = TicketTechnicalControl::find($request->id);
                    $dokumentasiPush = $ticket->dokumentasi;
                    $dokumentasiPush['jawab_path'] = $contentDir . '/' . $filename;
                    $ticket->dokumentasi = $dokumentasiPush;
                    $ticket->status      = 'SOLVE';
                    $ticket->solve_by  = $this->karyawan;
                    $ticket->solve_time  = $timestamp;
                    $ticket->save();
                }
            });
            // return response()->json(['message' => 'Ticket Technical Control berhasil di simpan']);
            $message = 'Ticket Technical Control dinyatakan selesai';
            $data = TicketTechnicalControl::find($request->id);
            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket Technical Control Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-technical-control')
                ->send();

            TicketTechnicalControlConversationService::notifyConversationClosed($data, $this->karyawan);

            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
            if ($th instanceof \DomainException) {
                return $this->errorResponse($th, 'Gagal memproses ticket: ');
            }
            return response()->json([
                'status'  => 'error',
                'line'  => $th->getLine(),
                'file'  => $th->getFile(),
                'message' => 'Gagal memproses ticket: ' . $th->getMessage()
            ], 500);
        }
    }

    // =========================================================================
    // CONVERSATION
    // =========================================================================

    public function getConversations(Request $request)
    {
        try {
            $ticket = $this->baseTicketListQuery($request)->where('id', (int) $request->ticket_id)->first();
            if (!$ticket) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket tidak ditemukan',
                ], 404);
            }

            $conversations = TicketTechnicalControlConversation::where('ticket_technical_control_id', $ticket->id)
                ->orderBy('id', 'asc')
                ->get()
                ->map(function ($item) {
                    return TicketTechnicalControlConversationService::formatConversation($item, $this->user_id);
                });

            return response()->json([
                'success' => true,
                'data' => $conversations,
                'is_closed' => TicketTechnicalControlConversationService::isConversationClosed($ticket->status),
                'is_open' => TicketTechnicalControlConversationService::isConversationOpen($ticket->status),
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

            if (empty($request->ticket_id) || (empty($message) && !$hasAttachment)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket ID dan pesan atau lampiran wajib diisi',
                ], 422);
            }

            $ticket = $this->baseTicketListQuery($request)->where('id', (int) $request->ticket_id)->first();
            if (!$ticket) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket tidak ditemukan',
                ], 404);
            }

            if (TicketTechnicalControlConversationService::isConversationClosed($ticket->status)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket sudah ditutup, tidak dapat mengirim pesan',
                ], 422);
            }

            if (!TicketTechnicalControlConversationService::isConversationOpen($ticket->status)) {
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

                if (!in_array($ext, $allowedExt)) {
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

                $dir = self::CONTENT_DIR . '/conversation';
                if (!file_exists(public_path($dir))) {
                    mkdir(public_path($dir), 0777, true);
                }

                $attachmentFilename = 'CONV_' . $ticket->nomor_ticket . '_' . str_replace('.', '', microtime(true)) . '.' . $ext;
                $file->move(public_path($dir), $attachmentFilename);
            }

            $conversation = TicketTechnicalControlConversationService::createMessage(
                $ticket,
                $this->user_id,
                $this->karyawan,
                TicketTechnicalControlConversationService::resolveSenderRole($this->department),
                $message ?: '[Lampiran gambar]',
                $attachmentFilename
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'data' => TicketTechnicalControlConversationService::formatConversation($conversation, $this->user_id),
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

            $ticket = $this->baseTicketListQuery($request)->where('id', (int) $request->ticket_id)->first();
            if (!$ticket) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket tidak ditemukan',
                ], 404);
            }

            TicketTechnicalControlConversationService::markAsRead($ticket->id, $this->user_id);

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
}
