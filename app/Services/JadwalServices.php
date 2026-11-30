<?php
namespace App\Services;

use App\Models\Jadwal;
use App\Models\SamplingPlan;
use App\Models\OrderHeader;
use App\Models\OrderDetail;
use App\Models\MasterKaryawan;
use App\Models\MasterSubKategori;
use App\Models\PersiapanSampelHeader;
use App\Models\PersiapanSampelDetail;
use App\Models\QuotationKontrakH;
use App\Models\QuotationKontrakD;
use App\Models\QuotationNonKontrak;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Exception;
use App\Services\SendEmail;
use App\Services\JadwalMobilisasiService;
use App\Services\IoPeralatanTimService;
use App\Jobs\SendNotifPerubahanJadwalJob;
use App\Jobs\SyncSamplerTrackingScheduleJob;


class JadwalServices
{
    private $rejectJadwalKontrak;
    private $rejectJadwalNon;
    private $updateJadwalKategori;
    private $updateJadwal;
    private $addJadwal;
    private $no_quotation;
    private $quotation_id;
    private $insertParsialKontrak;
    private $insertParsial;
    private $timestamp;
    private static $instance;

    /*
        Cara Pemanggilan:
        JadwalServices::on('addJadwal', $ObjectData)->addJadwalSP();
        JadwalServices::on('updateJadwal', $ObjectData)->updateJadwalSP();
        JadwalServices::on('updateJadwalSPKategori', $ObjectData)->updateJadwalSPKategori();
        JadwalServices::on('rejectJadwalNon', $ObjectData)->rejectJadwalSP();
        JadwalServices::on('rejectJadwalKontrak', $ObjectData)->rejectJadwalSPKontrak();
        JadwalServices::on('insertParsial', $ObjectData)->insertParsial();
        JadwalServices::on('insertParsialKontrak', $ObjectData)->insertParsialKontrak();
        JadwalServices::on('no_quotation', $no_quotation)->reverseJadwalSP();
     */
    public function __construct()
    {
        $this->timestamp = Carbon::now()->format('Y-m-d H:i:s');
    }

    /**
     * Normalisasi kendaraan untuk disimpan — selalu plat bersih.
     * Info tebeng disimpan di kolom terpisah `tebeng_dengan` (jangan sentuh note).
     */
    public static function normalizeKendaraan($kendaraan)
    {
        if (is_array($kendaraan)) {
            $normalized = [];
            foreach ($kendaraan as $key => $value) {
                $normalized[$key] = self::normalizeKendaraan($value);
            }
            return $normalized;
        }

        $value = trim((string) ($kendaraan ?? ''));
        if ($value === '') {
            return $kendaraan === null ? null : '';
        }

        return self::basePlatKendaraan($value);
    }

    /** Plat dasar tanpa suffix Tebeng (untuk match ketersediaan / konflik). */
    public static function basePlatKendaraan($kendaraan)
    {
        $value = trim((string) ($kendaraan ?? ''));
        if ($value === '') {
            return '';
        }

        return trim((string) preg_replace(
            '/\s*\(Tebeng Transportasi(?:\s*[-:]\s*(?:Tim\s+)?[^)]*)?\)\s*$/i',
            '',
            $value
        ));
    }

    /** Key konsisten untuk map konflik (huruf besar + spasi dirapikan). */
    public static function normalizePlatKey($kendaraan)
    {
        $base = self::basePlatKendaraan($kendaraan);
        if ($base === '') {
            return '';
        }

        $base = preg_replace('/\s+/', ' ', $base);

        return strtoupper(trim((string) $base));
    }

    /**
     * Nama tim yang ditumpangi (Tebeng Transportasi). Null/empty = tidak tebeng.
     * Simpan nama saja, mis. "Farhan Fauzi" (UI: "Sama dengan Tim Farhan Fauzi").
     */
    public static function normalizeTebengDengan($value)
    {
        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $key => $item) {
                $normalized[$key] = self::normalizeTebengDengan($item);
            }
            return $normalized;
        }

        $text = trim((string) ($value ?? ''));
        if ($text === '') {
            return null;
        }

        // Buang prefix UI jika ikut terkirim
        $text = preg_replace('/^Sama dengan Tim\s+/i', '', $text);
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, 255);
    }

    public function __call($method, $arguments)
    {
        throw new Exception("Method $method does not exist on JadwalServices. Arguments: " . implode(", ", $arguments) . "\n", 404);
    }

    /**
     * Queue the scoped reconciliation only after the schedule transaction has
     * committed. The job never performs the old full-date sync.
     */
    private function syncSamplerTrackingChange($before, $quotation, $isCreation = false): void
    {
        if (!app(SamplerTrackingService::class)->quotationHasActivePersiapan($quotation)) {
            return;
        }

        dispatch(new SyncSamplerTrackingScheduleJob(
            $quotation,
            collect($before)->map(function ($row) {
                return $row->getAttributes();
            })->values()->all(),
            $isCreation
        ));
    }

    public static function __callStatic($method, $arguments)
    {
        echo "Static method $method does not exist on JadwalServices. Arguments: " . implode(", ", $arguments) . "\n";
    }

    public static function getSnapshotData($no_quotation, $tanggal, $parsial,$batch_id = null)
    {
        return Jadwal::with([
                'samplingPlan:id,created_at,filename,is_active',
                'samplingPlan' => function ($query) {
                    $query->WithTypeModelSub(); 
                },
            ])
            ->select(
                'id_sampling', 'parsial', 'no_quotation', 'nama_perusahaan', 'isokinetic', 'pendampingan_k3', 
                'tanggal', 'periode', 'jam_mulai', 'jam_selesai', 'kategori', 'durasi', 'status', 'warna', 
                'note', 'urutan', 'driver', 'id_cabang', 'wilayah', 
                DB::raw('group_concat(sampler) as sampler'), 
                DB::raw('group_concat(id) as batch_id'), 
                DB::raw('group_concat(userid) as batch_user')
            )
            ->where('no_quotation', $no_quotation)
            ->where('tanggal', $tanggal)
            ->when($batch_id, function ($q, $batch_id) {
                $arrayBatchId = is_array($batch_id) ? $batch_id : explode(',', $batch_id);
                $q->whereIn('id', $arrayBatchId);
            })
            ->where('is_active', 1)
            ->groupBy(
                'id_sampling', 'parsial', 'no_quotation', 'tanggal', 'periode', 'nama_perusahaan', 
                'isokinetic', 'pendampingan_k3', 'durasi', 'driver', 'kategori', 'status', 'jam_mulai', 
                'jam_selesai', 'warna', 'note', 'urutan', 'wilayah', 'id_cabang'
            )
            ->first();
    }

    public static function notifperubahan($dataBefore, $dataAfter,$notify_sales)
    {
        if (!$dataBefore && !$dataAfter) return;

        // Fungsi bantuan (Helper) untuk merapikan format satu baris
        $formatData = function($data) {
            if (!$data) return 'Data Tidak Ditemukan';
            
            return [
                'Wilayah'         => $data->wilayah ?? '-',
                'No Quotation'    => $data->no_quotation ?? '-',
                'Nama Perusahaan' => $data->nama_perusahaan ?? '-',
                'Tanggal'         => $data->tanggal ?? '-',
                'Waktu'           => ($data->jam_mulai ?? '-') . ' s/d ' . ($data->jam_selesai ?? '-'),
                'Kategori'        => $data->kategori ?? '-', 
                // 'Status'          => $data->status ?? '-',
                
                // INI ADALAH HASIL GROUP_CONCAT DARI QUERY
                'Sampler'         => $data->sampler ?? 'Belum ada sampler', 
                
                // 'Kendaraan/Driver'=> ($data->kendaraan ?? '-') . ' / ' . ($data->driver ?? '-'),
            ];
        };

        // Simpan hasil format ke dalam variabel array yang rapi
        $formattedBefore = $formatData($dataBefore);
        $formattedAfter  = $formatData($dataAfter);
        $noQuotation     = $dataAfter ? $dataAfter->no_quotation : ($dataBefore->no_quotation ?? 'UNKNOWN');

        $logData = [
            'WAKTU_UPDATE' => \Carbon\Carbon::now()->format('Y-m-d H:i:s'),
            'QUOTATION'    => $noQuotation,
            '--- BEFORE ---' => $formattedBefore,
            '--- AFTER ---'  => $formattedAfter,
        ];

       
        Log::channel('sampling')->info("=== NOTIFIKASI PERUBAHAN JADWAL ===", $logData);
        if ($notify_sales) {
            Log::channel('sampling')->info('Email akan dikirim untuk no_quotation: ' . $noQuotation);
            // self::emailNotifPerubahanJadwal($noQuotation, $formattedBefore, $formattedAfter);
            dispatch(new SendNotifPerubahanJadwalJob(
            $noQuotation,
            is_array($formattedBefore) ? $formattedBefore : [],
            is_array($formattedAfter) ? $formattedAfter : []
        ));
        } else {
            Log::channel('sampling')->info('Email di-skip (user pilih tidak kirim) untuk no_quotation: ' . $noQuotation);
        }
    }

    public static function on($field, $value)
    {
        if (!self::$instance) {
            self::$instance = new self();
        }

        switch ($field) {
            case 'insertParsialKontrak':
                self::$instance->insertParsialKontrak = $value;
                break;
            case 'insertParsial':
                self::$instance->insertParsial = $value;
                break;
            case 'rejectJadwalKontrak':
                self::$instance->rejectJadwalKontrak = $value;
                break;
            case 'rejectJadwalNon':
                self::$instance->rejectJadwalNon = $value;
                break;
            case 'updateJadwalKategori':
                self::$instance->updateJadwalKategori = $value;
                break;
            case 'updateJadwal':
                self::$instance->updateJadwal = $value;
                break;
            case 'addJadwal':
                self::$instance->addJadwal = $value;
                break;
            case 'no_quotation':
                self::$instance->no_quotation = $value;
                break;
            case 'quotation_id':
                self::$instance->quotation_id = $value;
                break;
        }

        return self::$instance;
    }

    public function getQuotation()
    {
        $path = explode('/', $this->no_quotation);
        if ($path[1] == 'QTC') {
            try {
                $getRaw = QuotationKontrakH::where('no_document', $this->no_quotation)->first();
                return $getRaw;
            } catch (Exception $e) {
                throw new Exception($e->getMessage(), 401);
            }
        } else {
            try {
                $getRaw = QuotationNonKontrak::where('no_document', $this->no_quotation)->first();
                return $getRaw;
            } catch (Exception $e) {
                throw new Exception($e->getMessage(), 401);
            }
        }
    }

    public function countJadwalApproved()
    {
        if ($this->no_quotation == null) {
            throw new Exception("No Quotation is required", 400);
        }

        try {
            $type = explode('/', $this->no_quotation)[1];

            $query = SamplingPlan::query()
                ->select('id', 'periode_kontrak')
                ->where('no_quotation', $this->no_quotation)
                ->where('is_active', true)
                ->where('status', 1)
                ->where('is_approved', 1);

            if ($type != 'QTC') {
                $query->whereHas('jadwal', function ($q) {
                    $q->whereNull('parsial')
                        ->where('is_active', 1);
                });
            }

            $result = $query->with([
                'jadwal' => function ($q) {
                    $q->whereNull('parsial')
                        ->where('is_active', 1)
                        ->select('id_sampling')
                        ->groupBy('id_sampling');
                }
            ])
                ->groupBy('id', 'periode_kontrak')
                ->get();

            return $result->count();

        } catch (Exception $e) {
            throw new Exception($e->getMessage(), 401);
        }
    }

    public function countQuotation()
    {
        if ($this->no_quotation == null || $this->quotation_id == null) {
            throw new Exception("No Quotation is required", 400);
        }

        try {
            $type = explode('/', $this->no_quotation)[1];
            if ($type == 'QTC') {
                $getRaw = QuotationKontrakD::where('id_request_quotation_kontrak_h', $this->quotation_id);
            } else if ($type == 'QT') {
                $getRaw = QuotationNonKontrak::where('id', $this->quotation_id);
            }

            return $getRaw->where('status_sampling', '!=', 'SD')
                ->count();
        } catch (Exception $e) {
            throw new Exception($e->getMessage(), 401);
        }
    }

    // tinggal di test
    public function rejectJadwalSPKontrak()
    {
        $dataReject = $this->rejectJadwalKontrak;

        if ($dataReject->no_quotation == null || $dataReject->id_sampling == null || $dataReject->karyawan == null) {
            throw new Exception('No Quotation, Sample Id, Karyawan is required', 401);
        }

        DB::beginTransaction();
        try {
            $cek = Jadwal::where('id_sampling', $dataReject->id_sampling)->where('is_active', true)->count();
            if ($cek > 1) {
                throw new Exception('Ada jadwal yang belum di reject.!', 401);
            }

            $cek_qtc = QuotationKontrakH::where('no_document', $dataReject->no_quotation)->where('is_active', true)->first();
            if ($cek_qtc->flag_status == 'ordered') {
                throw new Exception('Jadwal tidak dapat di cancel, karena status sudah ordered, mohon hubungi sales untuk reschedule.!', 401);
            }

            SamplingPlan::where('id', $dataReject->id_sampling)->update([
                'is_active' => false,
                'deleted_by' => $dataReject->karyawan,
                'deleted_at' => $this->timestamp,
            ]);

            $sales = $cek_qtc->sales_id;
            $admsales = MasterKaryawan::where('nama_lengkap', $cek_qtc->updated_by)->pluck('id')->first();

            $cek_qtc->update([
                'keterangan_reject_sp' => $dataReject->rejection_reason
            ]);

            if ($sales == $admsales) {
                $message = "Permintaan SP telah di reject oleh admin jadwal, silahkan melakukan request ulang dengan no QT " . $dataReject->no_quotation;
                Notification::where('id', $sales)->title('Reject SP')->message($message)->url('/sales/quotation/follow-up-qt')->send();

            } else {
                $message = "Permintaan SP telah di reject oleh admin jadwal, silahkan melakukan request ulang dengan no QT " . $dataReject->no_quotation;
                Notification::where('id', $sales)->title('Reject SP')->message($message)->url('/sales/quotation/follow-up-qt')->send();
                Notification::where('id', $admsales)->title('Reject SP')->message($message)->url('/sales/quotation/follow-up-qt')->send();
            }

            DB::commit();
            return true;
        } catch (Exception $ex) {
            DB::rollBack();
            $code = $ex->getCode() ?: 500; 
            throw new Exception($ex->getMessage(), $code);
        }
    }

    // tinggal di test
    public function rejectJadwalSP()
    {
        $dataReject = $this->rejectJadwalNon;

        if ($dataReject->no_quotation == null || $dataReject->id_sampling == null || $dataReject->karyawan == null) {
            throw new Exception('No Quotation, Sample Id, Karyawan is required', 401);
        }
        DB::beginTransaction();
        try {
            $cek = Jadwal::where('id_sampling', $dataReject->id_sampling)->where('is_active', true)->count();
            if ($cek > 1) {
                throw new Exception('Ada jadwal yang belum di reject.!', 401);
            }

            $cek_qt = QuotationNonKontrak::where('no_document', $dataReject->no_quotation)->where('is_active', true)->first();
            if ($cek_qt->flag_status == 'ordered') {
                throw new Exception('Jadwal tidak dapat di cancel, karena status sudah ordered, mohon hubungi sales untuk reschedule.!', 401);
            }

            SamplingPlan::where('id', $dataReject->id_sampling)->update([
                'is_active' => false,
                'deleted_by' => $dataReject->karyawan,
                'deleted_at' => $this->timestamp,
            ]);

            $sales = $cek_qt->sales_id;
            $admsales = MasterKaryawan::where('nama_lengkap', $cek_qt->updated_by)->pluck('id')->first();

            $cek_qt->update([
                'keterangan_reject_sp' => $dataReject->rejection_reason
            ]);

            if ($sales == $admsales) {
                $message = "Permintaan SP telah di reject oleh admin jadwal, silahkan melakukan request ulang dengan no QT " . $dataReject->no_quotation;
                Notification::where('id', $sales)->title('Reject SP')->message($message)->url('/sales/quotation/follow-up-qt')->send();
            } else {
                $message = "Permintaan SP telah di reject oleh admin jadwal, silahkan melakukan request ulang dengan no QT " . $dataReject->no_quotation;
                Notification::where('id', $sales)->title('Reject SP')->message($message)->url('/sales/quotation/follow-up-qt')->send();
                Notification::where('id', $admsales)->title('Reject SP')->message($message)->url('/sales/quotation/follow-up-qt')->send();
            }

            DB::commit();
            return true;
        } catch (Exception $ex) {
            DB::rollBack();
            throw new Exception($ex->getMessage(), 401);
        }
    }

    // tingga di test
    public function reverseJadwalSP()
    {
        if ($this->no_quotation == null) {
            throw new Exception('No Quotation is required', 401);
        }

        DB::beginTransaction();
        try {
            SamplingPlan::where('no_quotation', $this->no_quotation)->update(['is_active' => false]); // rubah ke delete()
            DB::commit();
            return true;
        } catch (Exception $ex) {
            DB::rollBack();
            throw new Exception($ex->getMessage(), 401);
        }
    }

    // tinggal di test
    public function updateJadwalSP()
    {
        
        $dataUpdate = $this->updateJadwal;
        
        if ($dataUpdate->no_quotation == null) {
            throw new Exception('No Quotation is required', 401);
        }
        if ($dataUpdate->nama_perusahaan == null) {
            throw new Exception('Nama Perusahaan is required', 401);
        }
        if ($dataUpdate->jam_mulai == null) {
            throw new Exception('Jam Mulai is required', 401);
        }
        if ($dataUpdate->jam_selesai == null) {
            throw new Exception('Jam Selesai is required', 401);
        }
        if ($dataUpdate->kategori == null) {
            throw new Exception('Kategori is required', 401);
        }
        if ($dataUpdate->warna == null) {
            throw new Exception('Warna is required', 401);
        }
        if ($dataUpdate->durasi == null) {
            throw new Exception('Durasi is required', 401);
        }
        if ($dataUpdate->status == null) {
            throw new Exception('Status is required', 401);
        }
        if ($dataUpdate->batch_id == null) {
            throw new Exception('Batch Id is required', 401);
        }
        if ($dataUpdate->kendaraan == null) {
            throw new Exception('Kendaraan is required', 401);
        }
        if ($dataUpdate->sampling == null) {
            throw new Exception('Sampling is required', 401);
        }
        if ($dataUpdate->karyawan == null) {
            throw new Exception('Karyawan is required', 401);
        }
        if ($dataUpdate->jadwal_id == null) {
            throw new Exception('Jadwal Id is required', 401);
        }
        if ($dataUpdate->tanggal == null) {
            throw new Exception('Tanggal is required', 401);
        }
        if ($dataUpdate->sampler == null) {
            throw new Exception('Sampler is required', 401);
        }
        // if ($dataUpdate->driver == null) {
        //     throw new Exception('Driver is required', 401);
        // }
        // if ($dataUpdate->pendampingan_k3 == null) {
        //     throw new Exception('Pendampingan K3 is required', 401);
        // }
        // if ($dataUpdate->isokinetic == null) {
        //     throw new Exception('Isokinetic is required', 401);
        // }
        // if ($dataUpdate->durasi_lama == null) {
        //     throw new Exception('Durasi Lama is required', 401);
        // }
        if ($dataUpdate->tanggal_lama == null) {
            throw new Exception('Tanggal Lama is required', 401);
        }
        // if ($dataUpdate->periode == null) {
        //     throw new Exception('Periode is required', 401);
        // }

        self::$instance->no_quotation = $dataUpdate->no_quotation;

        $oldDate = $dataUpdate->tanggal_lama;
        // ===============================SEARCH DATA======================
        // Harus ambil baris jadwal yang SEDANG DIEDIT (batch_id / tanggal_lama),
        // bukan tanggal baru — kalau pakai tanggal baru, pindah 27→26 akan
        // mengenai jadwal tujuan (004-006) dan OD sampel pindahan tidak ikut.
        $data = $this->resolveJadwalRowsForUpdate($dataUpdate);
        // =================================================================

        $dir = $dataUpdate->sampler;
        $i = 0;
        $lama = COUNT($data);
        $baru = COUNT($dir);
        DB::beginTransaction();
        try {
            $tracking = app(SamplerTrackingService::class);
            $trackingBefore = $tracking->snapshotSchedules($dataUpdate->no_quotation);
            $jadw = Jadwal::where('id', $dataUpdate->jadwal_id)->whereNull('parsial')->where('is_active', true)->first();
            $jadw2 = Jadwal::where('parsial', $dataUpdate->jadwal_id)->where('id', '!=', $dataUpdate->jadwal_id)->where('is_active', true)->get();
            if (!$jadw2->isEmpty()) {
                if (!empty($jadw)) {
                    foreach ($jadw2 as $key => $val) {
                        foreach (json_decode($val->kategori) as $x => $y) {
                            if (in_array($y, $dataUpdate->kategori)) {
                                throw new Exception('Ada input kategori yang sama.! ' . $y, 401);
                            }
                        }
                    }
                } else {
                    foreach ($jadw2 as $key => $val) {
                        $jadw3 = Jadwal::where('id', $val->id)->whereNull('parsial')->where('is_active', true)->first();
                        if ($jadw3) {
                            foreach (json_decode($jadw3->kategori) as $x => $y) {
                                if (in_array($y, $dataUpdate->kategori)) {
                                    throw new Exception('Ada input kategori yang sama.! ' . $y, 401);
                                }
                            }
                        }
                        foreach (json_decode($val->kategori) as $x => $y) {
                            if (in_array($y, $dataUpdate->kategori)) {
                                throw new Exception('Ada input kategori yang sama.! ' . $y, 401);
                            }
                        }
                    }
                }
            } else {
                $jadw4 = Jadwal::where('parsial', $dataUpdate->jadwal_id)->where('is_active', true)->get();
                if (!$jadw4->isEmpty()) {
                    foreach ($jadw as $key => $val) {
                        foreach (json_decode($val->kategori) as $x => $y) {
                            if (in_array($y, $dataUpdate->kategori)) {
                                throw new Exception('Ada input kategori yang sama.! ' . $y, 401);
                            }
                        }
                    }
                }
            }

            $tipe_qt = explode("/", $dataUpdate->no_quotation)[1];

            $wilayah = null;
            if (explode('/', $dataUpdate->no_quotation)[1] == 'QTC') {
                $cek = QuotationKontrakH::where('no_document', $dataUpdate->no_quotation)->select('wilayah')->first();
                $wilayah = explode('-', $cek->wilayah)[1];
            } else if (explode('/', $dataUpdate->no_quotation)[1] == 'QT') {
                $cek = QuotationNonKontrak::where('no_document', $dataUpdate->no_quotation)->select('wilayah')->first();
                $wilayah = explode('-', $cek->wilayah)[1];
            }

            $newBatchIds = [];
            if ($lama == $baru) { //tidak ada perubhan jumlah sampler
                $dbInsertLastId = null;
                Jadwal::whereIn('id', $dataUpdate->batch_id)
                    ->update([
                        'is_active' => false,
                        'updated_at' => $this->timestamp,
                        'updated_by' => $dataUpdate->karyawan,
                    ]);

                foreach ($data as $key => $val) {
                    $sampler = explode(',', $dir[$key]);
                    $nama_sampler = $sampler[1];
                    $idSampler = $sampler[0];

                    $datajad = [
                        'no_quotation' => $dataUpdate->no_quotation,
                        'nama_perusahaan' => $dataUpdate->nama_perusahaan,
                        'wilayah' => $wilayah,
                        'alamat' => $dataUpdate->alamat,
                        'tanggal' => $dataUpdate->tanggal,
                        'periode' => $dataUpdate->periode ?? null,
                        'jam' => $dataUpdate->jam_mulai,
                        'jam_mulai' => $dataUpdate->jam_mulai,
                        'jam_selesai' => $dataUpdate->jam_selesai,
                        'kategori' => json_encode($dataUpdate->kategori),
                        'sampler' => $nama_sampler,
                        'driver' => $dataUpdate->driver ?? null,
                        'pendampingan_k3' => $dataUpdate->pendampingan_k3 ?? 0,
                        'isokinetic' => $dataUpdate->isokinetic ?? 0,
                        'userid' => $idSampler,
                        'warna' => $dataUpdate->warna,
                        'note' => $dataUpdate->note,
                        'durasi' => $dataUpdate->durasi,
                        'status' => $dataUpdate->status,
                        'notif' => 0,
                        'urutan' => $dataUpdate->urutan,
                        'kendaraan' => self::normalizeKendaraan($dataUpdate->kendaraan),
                        'tebeng_dengan' => self::normalizeTebengDengan($dataUpdate->tebeng_dengan ?? null),
                        'parsial' => !empty($dataUpdate->tipe_parsial) ? $dataUpdate->tipe_parsial : null,
                        'updated_at' => $this->timestamp,
                        'updated_by' => $dataUpdate->karyawan,
                        'id_sampling' => $dataUpdate->sampling,
                        'id_cabang' => $dataUpdate->id_cabang,
                        'durasi_personal' => $dataUpdate->durasi_personal[$key] ?? null,
                    ];
                    $dbInsertLastId = Jadwal::insertGetId($datajad);
                    $newBatchIds[] = $dbInsertLastId;
                    $noqt = $val->no_quotation;
                }
                // perindahan indukMainJadwal
                /* casenya:
                 * jika yang dirubah adalah main jadwal,semantara jadwal itu  memiliki parsial,maka yang terjadi harusnya adalah data column parisal yang memiliki idInduk yang mati di Update dengan IdInduk Baru terrecord,guna menjaga konsistensi relasi induk dan parsialnya.   
                 */

                Jadwal::whereIn('parsial', $dataUpdate->batch_id)->update(['parsial' => $dbInsertLastId]);
            } else {// tempat update status jadwal lama
                $dbInsertLastId = null;
                Jadwal::whereIn('id', $dataUpdate->batch_id)
                    ->where('no_quotation', $dataUpdate->no_quotation)
                    ->where('tanggal', $oldDate)
                    ->update([
                        'is_active' => false,
                        'updated_by' => $dataUpdate->karyawan,
                        'updated_at' => $this->timestamp
                    ]);

                foreach ($dir as $key => $value) {
                    $sampler = explode(',', $value);
                    $nama_sampler = $sampler[1];
                    $idSampler = $sampler[0];
                    $samplers[] = $idSampler;
                    $body = [
                        'no_quotation' => $dataUpdate->no_quotation,
                        'nama_perusahaan' => $dataUpdate->nama_perusahaan,
                        'wilayah' => $wilayah,
                        'alamat' => $dataUpdate->alamat,
                        'id_sampling' => $dataUpdate->sampling,
                        'id_cabang' => $dataUpdate->id_cabang,
                        'tanggal' => $dataUpdate->tanggal,
                        'periode' => $dataUpdate->periode ?? null,
                        'jam' => $dataUpdate->jam_mulai,
                        'jam_mulai' => $dataUpdate->jam_mulai,
                        'jam_selesai' => $dataUpdate->jam_selesai,
                        'kategori' => json_encode($dataUpdate->kategori),
                        'sampler' => $nama_sampler,
                        'driver' => $dataUpdate->driver ?? null,
                        'pendampingan_k3' => $dataUpdate->pendampingan_k3 ?? 0,
                        'isokinetic' => $dataUpdate->isokinetic ?? 0,
                        'userid' => $idSampler,
                        'warna' => $dataUpdate->warna,
                        'note' => $dataUpdate->note,
                        'durasi' => $dataUpdate->durasi,
                        'status' => $dataUpdate->status,
                        'notif' => 0,
                        'urutan' => $dataUpdate->urutan,
                        'updated_by' => $dataUpdate->karyawan,
                        'updated_at' => $this->timestamp,
                        'kendaraan' => self::normalizeKendaraan($dataUpdate->kendaraan),
                        'tebeng_dengan' => self::normalizeTebengDengan($dataUpdate->tebeng_dengan ?? null),
                        'parsial' => !empty($dataUpdate->tipe_parsial) ? $dataUpdate->tipe_parsial : null,
                        'durasi_personal' => $dataUpdate->durasi_personal[$key] ?? null,
                    ];
                    $dbInsertLastId = Jadwal::insertGetId($body);
                    $newBatchIds[] = $dbInsertLastId;
                }
                // perindahan indukMainJadwal
                /* casenya:
                 * jika yang dirubah adalah main jadwal,semantara jadwal itu  memiliki parsial,maka yang terjadi harusnya adalah data column parisal yang memiliki idInduk yang mati di Update dengan IdInduk Baru terrecord,guna menjaga konsistensi relasi induk dan parsialnya.   
                 */
                Jadwal::whereIn('parsial', $dataUpdate->batch_id)->update(['parsial' => $dbInsertLastId]);
                /* step notifications */
                $sales = JadwalServices::on('no_quotation', $dataUpdate->no_quotation)->getQuotation()->sales_id;
                $salesAtasan = GetAtasan::where('id', $sales)->get()->pluck('id');
                $message = "Perubahan Jadwal No Quotation $dataUpdate->no_quotation telah dirubah dari tanggal $oldDate menjadi $dataUpdate->tanggal";
                Notification::whereIn('id', $salesAtasan)->title('Jadwal Parsial')->message($message)->url('/sampling/jadwal/sampling-plan')->send();

                $noqt = $dataUpdate->no_quotation;
            }

            JadwalMobilisasiService::saveForBatch(
                $newBatchIds,
                [
                    'id_sampling' => $dataUpdate->sampling ?? null,
                    'no_quotation' => $dataUpdate->no_quotation ?? null,
                    'tanggal' => $dataUpdate->tanggal ?? null,
                    'warna' => $dataUpdate->warna ?? null,
                    'tujuan_sampling' => $dataUpdate->tujuan_sampling ?? null,
                    'estimasi_perjalanan' => $dataUpdate->estimasi_perjalanan ?? null,
                    'waktu_berangkat_estimasi' => $dataUpdate->waktu_berangkat_estimasi ?? null,
                    'keterangan_akomodasi' => $dataUpdate->keterangan_akomodasi ?? null,
                    'rute_perjalanan' => $dataUpdate->rute_perjalanan ?? null,
                    'keterangan_operasional' => $dataUpdate->keterangan_operasional ?? null,
                    'peralatan_sampling' => $dataUpdate->peralatan_sampling ?? [],
                ],
                $dataUpdate->karyawan ?? null,
                $dataUpdate->batch_id ?? null
            );

            /* untuk notif 
            if ($tanggal == $tglNow || $tanggal <= $tglBesok) {
                foreach ($samplers as $num => $noc) {
                    $jadwals = Jadwal::where('no_quotation', $noqt)
                        ->where('tanggal', $tanggal)
                        ->where('userid', $noc)
                        ->where('is_active', true)
                        ->where('notif', 0)
                        ->get();

                    if (!$jadwals->isEmpty()) {
                        $txt = "Jadwal anda tanggal <b>$tanggal</b> berubah menjadi : \n \n";
                        foreach ($jadwals as $key => $val) {
                            $val->notif = 1;
                            $val->save();

                            $tes = $val->no_quotation;
                            $users = Jadwal::where('no_quotation', $tes)
                                ->where('kategori', $val->kategori)
                                ->where('durasi', $val->durasi)
                                ->where('tanggal', $val->tanggal)
                                ->where('is_active', true)
                                ->get();

                            foreach ($users as $keys => $var) {
                                $user[$keys] = $var->sampler;
                            }

                            $status = 'Sesaat';
                            if ($val->durasi == 1)
                                $status = '8 Jam';
                            if ($val->durasi == 2)
                                $status = '1 x 24 Jam';
                            if ($val->durasi == 3)
                                $status = '2 x 24 Jam';
                            if ($val->durasi == 4)
                                $status = '3 x 24 Jam';

                            $no_qt = $val->no_quotation;
                            $pt = $val->nama_perusahaan;
                            $alamat = $val->alamat;
                            $kat = str_replace("[", "", $val->kategori);
                            $kat = str_replace("]", "", $kat);
                            $kat = str_replace('"', "", $kat);
                            $usr = str_replace('[', "", json_encode($user));
                            $usr = str_replace(']', "", $usr);
                            $usr = str_replace('"', "", $usr);


                            $txt .= "\n Nomor QT : <b>$no_qt</b>";
                            $txt .= "\n Nama Client : <b>$pt</b>";
                            $txt .= "\n Alamat : <b>$alamat</b>";
                            $txt .= "\n Kategori : <b>$kat</b>";
                            $txt .= "\n Sampler : <b>$usr</b>";
                            $txt .= "\n Durasi : <b>$status</b>";

                        }
                        $u = MasterKaryawan::where('id', $noc)->first();
                        //debug on
                        // if($u->pin_user!=null){
                        //     $telegram = new Telegram();
                        //     $telegram->send($u->pin_user, $txt);
                        // } 
                    }
                }
            }
            */
            // Hanya sampel di payload request → tanggal jadwal ini.
            // Jangan sweep semua jadwal aktif QT (risiko geser OD tim/hari lain).
            if ($dataUpdate->kategori != null) {
                self::syncTanggalSamplingOrderDetail(
                    $dataUpdate->no_quotation,
                    $dataUpdate->kategori,
                    $dataUpdate->tanggal,
                    $dataUpdate->periode ?? null
                );
            }

            try {
                $this->updatePersiapanHeaderFromSchedule($dataUpdate);
            } catch (\Throwable $th) {
                throw new Exception('Gagal update Persiapan Sampel: ' . $th->getMessage(), 500);
            }

            try {
                IoPeralatanTimService::reconcileAfterSamplerScheduleChange(
                    (string) $dataUpdate->tanggal,
                    $dataUpdate->batch_id ?? [],
                    !empty($newBatchIds) ? $newBatchIds : ($dataUpdate->batch_id ?? []),
                    implode(',', $this->parseScheduleSamplerNames($dataUpdate->sampler)),
                    $dataUpdate->karyawan ?? null,
                    isset($dataUpdate->tanggal_lama) ? (string) $dataUpdate->tanggal_lama : null
                );
            } catch (\Throwable $th) {
                throw new Exception('Gagal rekonsiliasi peralatan tim: ' . $th->getMessage(), 500);
            }

            // Reconcile existing activity after all schedule branches and PSHEADER,
            // without changing the legacy selection/count used by lama == baru.
            DB::commit();
            $this->syncSamplerTrackingChange($trackingBefore, $dataUpdate->no_quotation);
            return true;
        } catch (Exception $ex) {
            DB::rollBack();
            throw new Exception($ex->getMessage(), 401);
        }
    }

    // tinggal di test
    public function updateJadwalSPKategori()
    {
        
        $dataUpdate = $this->updateJadwalKategori;

        $requiredFields = [
            'no_quotation'    => 'No Quotation',
            'nama_perusahaan' => 'Nama Perusahaan',
            'jam_mulai'       => 'Jam Mulai',
            'jam_selesai'     => 'Jam Selesai',
            'kategori'        => 'Kategori',
            'warna'           => 'Warna',
            'durasi'          => 'Durasi',
            'status'          => 'Status',
            'batch_id'        => 'Batch Id',
            'kendaraan'       => 'Kendaraan',
            'sampling'        => 'Sampling',
            'karyawan'        => 'Karyawan',
            'jadwal_id'       => 'Jadwal Id',
            'tanggal'         => 'Tanggal',
            'sampler'         => 'Sampler',
            'durasi_lama'     => 'Durasi Lama',
            'tanggal_lama'    => 'Tanggal Lama'
        ];

        foreach ($requiredFields as $field => $fieldName) {
            if ($dataUpdate->$field == null) {
                throw new Exception($fieldName . ' is required', 401);
            }
        }


        // ===============================SEARCH DATA======================
        // Sama seperti updateJadwalSP: edit harus kena baris sumber (batch_id /
        // tanggal_lama), bukan jadwal di tanggal tujuan.
        $data = $this->resolveJadwalRowsForUpdate($dataUpdate);
        // =================================================================

        $dir = $dataUpdate->sampler;
        $i = 0;
        $lama = COUNT($data);
        $baru = COUNT($dir);
        DB::beginTransaction();
        try {
            $tracking = app(SamplerTrackingService::class);
            $trackingBefore = $tracking->snapshotSchedules($dataUpdate->no_quotation);
            try {
                $jadw = Jadwal::where('id', $dataUpdate->jadwal_id)->whereNull('parsial')->where('is_active', true)->first();
                $jadw2 = Jadwal::where('parsial', $dataUpdate->jadwal_id)->where('id', '!=', $dataUpdate->jadwal_id)->where('is_active', true)->get();
                if (!$jadw2->isEmpty()) {
                    if (!empty($jadw)) {
                        foreach ($jadw2 as $key => $val) {
                            foreach (json_decode($val->kategori) as $x => $y) {
                                if (in_array($y, $dataUpdate->kategori)) {
                                    throw new Exception('Ada input kategori yang sama.! ' . $y, 401);
                                }
                            }
                        }
                    } else {
                        foreach ($jadw2 as $key => $val) {
                            $jadw3 = Jadwal::where('id', $val->id)->whereNull('parsial')->where('is_active', true)->first();
                            if ($jadw3) {
                                foreach (json_decode($jadw3->kategori) as $x => $y) {
                                    if (in_array($y, $dataUpdate->kategori)) {
                                        throw new Exception('Ada input kategori yang sama.! ' . $y, 401);
                                    }
                                }
                            }
                            foreach (json_decode($val->kategori) as $x => $y) {
                                if (in_array($y, $dataUpdate->kategori)) {
                                    throw new Exception('Ada input kategori yang sama.! ' . $y, 401);
                                }
                            }
                        }
                    }
                } else {
                    $jadw4 = Jadwal::where('parsial', $dataUpdate->jadwal_id)->where('is_active', true)->get();
                    if (!$jadw4->isEmpty()) {
                        foreach ($jadw as $key => $val) {
                            foreach (json_decode($val->kategori) as $x => $y) {
                                if (in_array($y, $dataUpdate->kategori)) {
                                    throw new Exception('Ada input kategori yang sama.! ' . $y, 401);
                                }
                            }
                        }
                    }
                }
            } catch (Exception $ex) {
                throw new Exception($ex->getMessage(), 401);
            }

            $tipe_qt = explode("/", $dataUpdate->no_quotation)[1];

            $wilayah = null;
            if (explode('/', $dataUpdate->no_quotation)[1] == 'QTC') {
                $cek = QuotationKontrakH::where('no_document', $dataUpdate->no_quotation)->select('wilayah')->first();
                $wilayah = explode('-', $cek->wilayah)[1];
            } else if (explode('/', $dataUpdate->no_quotation)[1] == 'QT') {
                $cek = QuotationNonKontrak::where('no_document', $dataUpdate->no_quotation)->select('wilayah')->first();
                $wilayah = explode('-', $cek->wilayah)[1];
            }

            $newBatchIds = [];
            if ($lama == $baru) { // tidak ada perubahan jumlah sampler
                foreach ($data as $key => $val) {
                    $sampler = explode(',', $dir[$i]);
                    $nama_sampler = $sampler[1];
                    $idSampler = $sampler[0];
                    $samplers[$i] = $idSampler;
                    $i++;
                    $val->no_quotation = $dataUpdate->no_quotation;
                    $val->nama_perusahaan = $dataUpdate->nama_perusahaan;
                    $val->wilayah = $wilayah;
                    $val->alamat = $dataUpdate->alamat;
                    $val->periode = $dataUpdate->periode ?? null;
                    $val->tanggal = $dataUpdate->tanggal;
                    $val->jam = $dataUpdate->jam_mulai;
                    $val->jam_mulai = $dataUpdate->jam_mulai;
                    $val->jam_selesai = $dataUpdate->jam_selesai;
                    $val->kategori = json_encode($dataUpdate->kategori);
                    $val->sampler = $nama_sampler;
                    $val->userid = $idSampler;
                    $val->warna = $dataUpdate->warna;
                    $val->note = $dataUpdate->note;
                    $val->durasi = $dataUpdate->durasi;
                    $val->status = $dataUpdate->status;
                    $val->id_sampling = $dataUpdate->sampling;
                    $val->notif = 0;
                    $val->urutan = $dataUpdate->urutan;
                    $val->kendaraan = $dataUpdate->kendaraan;
                    $val->tebeng_dengan = self::normalizeTebengDengan($dataUpdate->tebeng_dengan ?? null);
                    $val->parsial = !empty($dataUpdate->tipe_parsial) ? $dataUpdate->tipe_parsial : NULL;
                    $val->updated_at = $this->timestamp;
                    $val->updated_by = $dataUpdate->karyawan;
                    $val->id_cabang = $dataUpdate->id_cabang;
                    $val->durasi_personal = $dataUpdate->durasi_personal[$key] ?? null;
                    $val->save();
                    $newBatchIds[] = $val->id;

                    $noqt = $val->no_quotation;
                }
            } else { // ada perubahan jumlah sampler
                $dbInsertLastId = null;
                if ($dataUpdate->tipe_parsial == null) {
                    Jadwal::whereIn('id', $dataUpdate->batch_id)
                        ->update([
                            'is_active' => false,
                            'updated_at' => $this->timestamp,
                            'updated_by' => $dataUpdate->karyawan,
                        ]);
                } else {
                    Jadwal::whereIn('id', $dataUpdate->batch_id)
                        ->update([
                            'is_active' => false,
                            'updated_at' => $this->timestamp,
                            'updated_by' => $dataUpdate->karyawan,
                        ]);
                }

                foreach ($dir as $key => $value) {
                    $sampler = explode(',', $value);
                    $nama_sampler = $sampler[1];
                    $idSampler = $sampler[0];
                    $samplers[] = $idSampler;
                    $body = [
                        'no_quotation' => $dataUpdate->no_quotation,
                        'nama_perusahaan' => $dataUpdate->nama_perusahaan,
                        'id_sampling' => $dataUpdate->sampling,
                        'id_cabang' => $dataUpdate->id_cabang,
                        'wilayah' => $wilayah,
                        'alamat' => $dataUpdate->alamat,
                        'tanggal' => $dataUpdate->tanggal,
                        'periode' => $dataUpdate->periode ?? null,
                        'jam' => $dataUpdate->jam_mulai,
                        'jam_mulai' => $dataUpdate->jam_mulai,
                        'jam_selesai' => $dataUpdate->jam_selesai,
                        'kategori' => json_encode($dataUpdate->kategori),
                        'sampler' => $nama_sampler,
                        'userid' => $idSampler,
                        'warna' => $dataUpdate->warna,
                        'note' => $dataUpdate->note,
                        'durasi' => $dataUpdate->durasi,
                        'status' => $dataUpdate->status,
                        'notif' => 0,
                        'urutan' => $dataUpdate->urutan,
                        'updated_by' => $dataUpdate->karyawan,
                        'updated_at' => $this->timestamp,
                        'kendaraan' => self::normalizeKendaraan($dataUpdate->kendaraan),
                        'tebeng_dengan' => self::normalizeTebengDengan($dataUpdate->tebeng_dengan ?? null),
                        'parsial' => !empty($dataUpdate->tipe_parsial) ? $dataUpdate->tipe_parsial : NULL,
                        'durasi_personal' => $dataUpdate->durasi_personal[$key] ?? null,
                    ];
                    $dbInsertLastId = Jadwal::insertGetId($body);
                    $newBatchIds[] = $dbInsertLastId;
                }
                // perindahan indukMainJadwal
                /* casenya:
                 * jika yang dirubah adalah main jadwal,semantara jadwal itu  memiliki parsial,maka yang terjadi harusnya adalah data column parisal yang memiliki idInduk yang mati di Update dengan IdInduk Baru terrecord,guna menjaga konsistensi relasi induk dan parsialnya.   
                 */
                Jadwal::whereIn('parsial', $dataUpdate->batch_id)->update(['parsial' => $dbInsertLastId]);
                $noqt = $dataUpdate->no_quotation;
            }

            // Hanya sampel di payload request → tanggal jadwal ini.
            if ($dataUpdate->kategori != null) {
                try {
                    self::syncTanggalSamplingOrderDetail(
                        $dataUpdate->no_quotation,
                        $dataUpdate->kategori,
                        $dataUpdate->tanggal,
                        $dataUpdate->periode ?? null
                    );
                } catch (Exception $ex) {
                    throw new Exception($ex->getMessage(), 401);
                }
            }

            try {
                $this->updatePersiapanHeaderFromSchedule($dataUpdate);
            } catch (\Throwable $th) {
                throw new Exception('Gagal update Persiapan Sampel: ' . $th->getMessage(), 500);
            }

            try {
                IoPeralatanTimService::reconcileAfterSamplerScheduleChange(
                    (string) $dataUpdate->tanggal,
                    $dataUpdate->batch_id ?? [],
                    !empty($newBatchIds) ? $newBatchIds : ($dataUpdate->batch_id ?? []),
                    implode(',', $this->parseScheduleSamplerNames($dataUpdate->sampler)),
                    $dataUpdate->karyawan ?? null,
                    isset($dataUpdate->tanggal_lama) ? (string) $dataUpdate->tanggal_lama : null
                );
            } catch (\Throwable $th) {
                throw new Exception('Gagal rekonsiliasi peralatan tim: ' . $th->getMessage(), 500);
            }

            // Run for both lama == baru and changed team size, even when PSHEADER
            // itself has no dirty fields. Do not create a new tracking session here.
            DB::commit();
            $this->syncSamplerTrackingChange($trackingBefore, $dataUpdate->no_quotation);
            return true;
        } catch (Exception $ex) {
            DB::rollback();
            throw new Exception($ex->getMessage(), 401);
        }
    }

    public function addJadwalSP()
    { // add jadwal baru
        $dataAdd = $this->addJadwal;
       
        if ($dataAdd->id_sampling == null) {
            throw new Exception("Id Sampling is required when add jadwal", 401);
        }
        if ($dataAdd->no_quotation == null) {
            throw new Exception("No Quotation is required when add jadwal", 401);
        }
        if ($dataAdd->karyawan == null) {
            throw new Exception("Karyawan is required when add jadwal", 401);
        }
        if ($dataAdd->no_document == null) {
            throw new Exception("No Document is required when add jadwal", 401);
        }
        if ($dataAdd->tanggal == null) {
            throw new Exception("Tanggal is required when add jadwal", 401);
        }
        if ($dataAdd->sampler == null) {
            throw new Exception("Sampler is required when add jadwal", 401);
        }
        if ($dataAdd->kategori == null) {
            throw new Exception("Kategori is required when add jadwal", 401);
        }
        if ($dataAdd->warna == null) {
            throw new Exception("Warna is required when add jadwal", 401);
        }
        if ($dataAdd->durasi == null) {
            throw new Exception("Durasi is required when add jadwal", 401);
        }
        if ($dataAdd->status == null) {
            throw new Exception("Status is required when add jadwal", 401);
        }
        if ($dataAdd->nama_perusahaan == null) {
            throw new Exception("Nama Perusahaan is required when add jadwal", 401);
        }
        if ($dataAdd->alamat == null) {
            throw new Exception("Alamat is required when add jadwal", 401);
        }

        DB::beginTransaction();
        try {
            $tracking = app(SamplerTrackingService::class);
            $trackingBefore = $tracking->snapshotSchedules($dataAdd->no_quotation);
            /* 
             *step non aktif jadwal sebelumnya jika ada
             *berlaku jika no dokumen sampling plan sudah naik menjadi R
             *berlaku jika no dokumen sampling plan sudah di jadwalkan
             */

            $no_document = $dataAdd->no_document;
            
            if (preg_match('/R[0-9]+$/', $no_document, $matches, PREG_OFFSET_CAPTURE)) {
                $originalNoDocument = substr($no_document, 0, $matches[0][1]);
                // Hanya cari dokumen ORI saja (tanpa suffix R), bukan semua revisi sebelumnya
                $documentsQuery = SamplingPlan::where('no_quotation', $dataAdd->no_quotation)
                    ->where('no_document', 'like', "{$originalNoDocument}%") // ← EXACT MATCH, bukan LIKE
                    ->where('no_document', '<>', $no_document);

                $noQt = explode('/', $dataAdd->no_quotation);

                if (isset($noQt[1]) && $noQt[1] === 'QTC') {
                    // Kontrak: pastikan periode sama — hanya matikan ori di bulan yang sama
                    if (empty($dataAdd->periode)) {
                        throw new Exception("Periode wajib diisi untuk QTC saat revisi dokumen.", 401);
                    }
                    $documentsQuery->where('periode_kontrak', $dataAdd->periode);
                }
                // QT: tidak perlu filter periode karena memang null semua

                $documents = $documentsQuery->pluck('id');

                if ($documents->isNotEmpty()) {
                    $updateQuery = Jadwal::whereIn('id_sampling', $documents);

                    if (isset($noQt[1]) && $noQt[1] === 'QT') {
                        $updateQuery->where('no_quotation', $dataAdd->no_quotation);
                    }

                    // $trackingDates = $trackingDates->merge(
                    //     (clone $updateQuery)->where('is_active', true)->pluck('tanggal')
                    // );
                    $updateQuery->update(['is_active' => false]);
                }
            }
            
            $wilayah = null;
            if (explode('/', $dataAdd->no_quotation)[1] == 'QTC') {
                $cek = QuotationKontrakH::where('no_document', $dataAdd->no_quotation)->select('wilayah')->first();
                $wilayah = explode('-', $cek->wilayah)[1];
            } else if (explode('/', $dataAdd->no_quotation)[1] == 'QT') {
                $cek = QuotationNonKontrak::where('no_document', $dataAdd->no_quotation)->select('wilayah')->first();
                $wilayah = explode('-', $cek->wilayah)[1];
            }
            // bentuk data — reindex agar index selaras dengan tanggal[] (hindari gap form.id)
            $tanggalList = array_values(is_array($dataAdd->tanggal) ? $dataAdd->tanggal : []);
            $samplerList = is_array($dataAdd->sampler) ? $dataAdd->sampler : [];
            // sampler[n][] bisa punya key loncat (legacy form.id-1); rapikan ke 0..n-1
            ksort($samplerList);
            $samplerList = array_values($samplerList);

            $slotCount = count($tanggalList);
            if ($slotCount === 0) {
                throw new Exception("Tanggal is required when add jadwal", 401);
            }
            if (count($samplerList) < $slotCount) {
                throw new Exception(
                    "Sampler wajib diisi untuk setiap tanggal/parsial (tanggal: {$slotCount}, sampler: " . count($samplerList) . ").",
                    401
                );
            }

            $arrAt = static function ($source, int $i, $default = null) {
                if (!is_array($source)) {
                    return $i === 0 ? $source : $default;
                }
                return array_key_exists($i, $source) ? $source[$i] : $default;
            };

            $jamMulai = array_values(is_array($dataAdd->jam_mulai ?? null) ? $dataAdd->jam_mulai : []);
            $jamSelesai = array_values(is_array($dataAdd->jam_selesai ?? null) ? $dataAdd->jam_selesai : []);
            // Jangan array_values kategori: lubang indeks boleh menggeser kategori ke tanggal lain.
            $kategoriRaw = is_array($dataAdd->kategori ?? null) ? $dataAdd->kategori : [];
            ksort($kategoriRaw);
            $warnaList = array_values(is_array($dataAdd->warna ?? null) ? $dataAdd->warna : []);
            $durasiList = array_values(is_array($dataAdd->durasi ?? null) ? $dataAdd->durasi : []);
            $statusList = array_values(is_array($dataAdd->status ?? null) ? $dataAdd->status : []);
            $noteList = array_values(is_array($dataAdd->note ?? null) ? $dataAdd->note : []);
            // driver per slot (nested) — pertahankan posisi kosong eksplisit []
            $driverRaw = is_array($dataAdd->driver ?? null) ? $dataAdd->driver : [];
            ksort($driverRaw);
            $kendaraanList = array_values(is_array($dataAdd->kendaraan ?? null) ? $dataAdd->kendaraan : []);
            $idCabangList = array_values(is_array($dataAdd->id_cabang ?? null) ? $dataAdd->id_cabang : (array) ($dataAdd->id_cabang ?? []));

            $kategoriList = [];
            foreach ($tanggalList as $i => $_tanggal) {
                if (!array_key_exists($i, $kategoriRaw)) {
                    throw new Exception("Kategori wajib diisi untuk tanggal ke-" . ($i + 1) . ".", 401);
                }
                $katSlot = $kategoriRaw[$i];
                if (!is_array($katSlot)) {
                    $katSlot = ($katSlot !== null && $katSlot !== '') ? [$katSlot] : [];
                }
                $katSlot = array_values(array_filter($katSlot, static function ($v) {
                    return $v !== null && $v !== '';
                }));
                if ($katSlot === []) {
                    throw new Exception("Kategori wajib diisi untuk tanggal ke-" . ($i + 1) . ".", 401);
                }
                $kategoriList[$i] = $katSlot;
            }

            // Induk (index 0) + parsial (index 1..n) dari Request Sampling Plan / Revisi
            $temBody = [];
            foreach ($tanggalList as $i => $tanggal) {
                $samplerSlot = $samplerList[$i] ?? null;
                if ($samplerSlot === null || $samplerSlot === '' || (is_array($samplerSlot) && count(array_filter((array) $samplerSlot)) === 0)) {
                    throw new Exception("Sampler wajib diisi untuk tanggal ke-" . ($i + 1) . ".", 401);
                }
                if (!is_array($samplerSlot)) {
                    $samplerSlot = [$samplerSlot];
                }

                $driverSlot = array_key_exists($i, $driverRaw) ? $driverRaw[$i] : null;
                if (is_array($driverSlot)) {
                    $driverSlot = array_values(array_filter($driverSlot, static function ($v) {
                        return $v !== null && $v !== '';
                    }));
                    // Kolom jadwal.driver varchar — ambil driver pertama di slot (kosong = null).
                    $driverSlot = $driverSlot[0] ?? null;
                } elseif ($driverSlot === '' || $driverSlot === null) {
                    $driverSlot = null;
                }

                $temBody[] = [
                    "no_quotation" => $dataAdd->no_quotation,
                    "quotation_id" => $dataAdd->quotation_id,
                    "no_document" => $dataAdd->no_document,
                    "nama_perusahaan" => $dataAdd->nama_perusahaan,
                    "id_sampling" => $dataAdd->id_sampling,
                    "id_cabang" => $idCabangList,
                    "alamat" => $dataAdd->alamat,
                    "tanggal" => Carbon::parse($tanggal)->format("Y-m-d"),
                    "periode" => $dataAdd->periode != "" ? $dataAdd->periode : null,
                    "jam" => $arrAt($jamMulai, $i),
                    "jam_mulai" => $arrAt($jamMulai, $i),
                    "jam_selesai" => $arrAt($jamSelesai, $i),
                    "kategori" => json_encode($kategoriList[$i]),
                    "sampler" => array_values($samplerSlot),
                    "warna" => $arrAt($warnaList, $i),
                    "driver" => $driverSlot,

                    "note" => $arrAt($noteList, $i),
                    "durasi" => $arrAt($durasiList, $i),
                    "status" => $arrAt($statusList, $i),
                    "created_by" => $dataAdd->karyawan,
                    "created_at" => $this->timestamp,
                    "kendaraan" => self::normalizeKendaraan($arrAt($kendaraanList, $i)),
                    "tebeng_dengan" => self::normalizeTebengDengan(
                        is_array($dataAdd->tebeng_dengan ?? null)
                            ? ($dataAdd->tebeng_dengan[$i] ?? null)
                            : ($dataAdd->tebeng_dengan ?? null)
                    ),
                    "wilayah" => $wilayah,
                    "isokinetic" => is_array($dataAdd->isokinetic ?? null)
                        ? ($dataAdd->isokinetic[$i] ?? 0)
                        : ($dataAdd->isokinetic ?? 0),
                    "pendampingan_k3" => is_array($dataAdd->pendampingan_k3 ?? null)
                        ? ($dataAdd->pendampingan_k3[$i] ?? 0)
                        : ($dataAdd->pendampingan_k3 ?? 0),
                    "durasi_personal" => is_array($dataAdd->durasi_personal ?? null)
                        ? ($dataAdd->durasi_personal[$i] ?? null)
                        : ($dataAdd->durasi_personal ?? null),
                    "tujuan_sampling" => is_array($dataAdd->tujuan_sampling ?? null) ? ($dataAdd->tujuan_sampling[$i] ?? null) : ($dataAdd->tujuan_sampling ?? null),
                    "estimasi_perjalanan" => is_array($dataAdd->estimasi_perjalanan ?? null) ? ($dataAdd->estimasi_perjalanan[$i] ?? null) : ($dataAdd->estimasi_perjalanan ?? null),
                    "waktu_berangkat_estimasi" => is_array($dataAdd->waktu_berangkat_estimasi ?? null) ? ($dataAdd->waktu_berangkat_estimasi[$i] ?? null) : ($dataAdd->waktu_berangkat_estimasi ?? null),
                    "keterangan_akomodasi" => is_array($dataAdd->keterangan_akomodasi ?? null) ? ($dataAdd->keterangan_akomodasi[$i] ?? null) : ($dataAdd->keterangan_akomodasi ?? null),
                    "rute_perjalanan" => is_array($dataAdd->rute_perjalanan ?? null) ? ($dataAdd->rute_perjalanan[$i] ?? null) : ($dataAdd->rute_perjalanan ?? null),
                    "keterangan_operasional" => is_array($dataAdd->keterangan_operasional ?? null) ? ($dataAdd->keterangan_operasional[$i] ?? null) : ($dataAdd->keterangan_operasional ?? null),
                    "peralatan_sampling" => is_array($dataAdd->peralatan_sampling ?? null) ? ($dataAdd->peralatan_sampling[$i] ?? []) : ($dataAdd->peralatan_sampling ?? []),
                ];
            }
            
            
            // pengolahan data
            $firstJadwalId = null; // Menyimpan ID untuk referensi parsial jika diperlukan
            foreach ($temBody as $key => $val) {
                $keys = $key;
                $formBatchIds = [];
                if ($key == 0) { // Jika data pertama
                    
                    foreach ($val['sampler'] as $key => $value) {
                        $commonData = [
                            'nama_perusahaan' => $val['nama_perusahaan'],
                            'no_quotation' => $val['no_quotation'],
                            'alamat' => $val['alamat'],
                            'tanggal' => $val['tanggal'],
                            'periode' => $val['periode'],
                            'jam' => $val['jam_mulai'],
                            'jam_mulai' => $val['jam_mulai'],
                            'jam_selesai' => $val['jam_selesai'],
                            'kategori' => $val['kategori'],
                            'warna' => $val['warna'],
                            'durasi' => $val['durasi'],
                            'driver' => $val['driver'],
                            'status' => $val['status'],
                            'created_by' => $val['created_by'],
                            'created_at' => $val['created_at'],
                            'note' => $val['note'],
                            'kendaraan' => self::normalizeKendaraan($val['kendaraan'] ?? null),
                            'tebeng_dengan' => self::normalizeTebengDengan($val['tebeng_dengan'] ?? null),
                            'id_sampling' => $val['id_sampling'],
                            'id_cabang' => $val['id_cabang'][$keys],
                            'wilayah' => $val['wilayah'],
                            'isokinetic' => $val['isokinetic'][0] ?? 0,
                            'pendampingan_k3' => $val['pendampingan_k3'][$keys] ?? 0,
                            'sampler' => explode(',', $value)[1],
                            'userid' => explode(',', $value)[0],
                            'durasi_personal' => $val['durasi_personal'][$key] ?? null
                        ];
                        
                        // Menyimpan data pertama langsung ke database
                        $firstJadwalId = Jadwal::insertGetId($commonData);
                        $formBatchIds[] = $firstJadwalId;
                    }
                } else { //jika memiliki parsial
                    
                    foreach ($val['sampler'] as $key => $value) {

                        $commonData = [
                            'nama_perusahaan' => $val['nama_perusahaan'],
                            'no_quotation' => $val['no_quotation'],
                            'alamat' => $val['alamat'],
                            'tanggal' => $val['tanggal'],
                            'periode' => $val['periode'],
                            'jam' => $val['jam_mulai'],
                            'jam_mulai' => $val['jam_mulai'],
                            'jam_selesai' => $val['jam_selesai'],
                            'kategori' => $val['kategori'],
                            'warna' => $val['warna'],
                            'durasi' => $val['durasi'],
                            'driver' => $val['driver'],
                            'status' => $val['status'],
                            'created_by' => $val['created_by'],
                            'created_at' => $val['created_at'],
                            'note' => $val['note'],
                            'kendaraan' => self::normalizeKendaraan($val['kendaraan'] ?? null),
                            'tebeng_dengan' => self::normalizeTebengDengan($val['tebeng_dengan'] ?? null),
                            'id_sampling' => $val['id_sampling'],
                            'id_cabang' => $val['id_cabang'][$keys],
                            'wilayah' => $val['wilayah'],
                            'isokinetic' => $val['isokinetic'][0] ?? 0,
                            'pendampingan_k3' => $val['pendampingan_k3'][0] ?? 0,
                            'sampler' => explode(',', $value)[1],
                            'userid' => explode(',', $value)[0],
                            'parsial' => $firstJadwalId,
                            'durasi_personal' => $val['durasi_personal'][$key] ?? null
                        ];
                        
                        $parsialJadwalId = Jadwal::insertGetId($commonData);
                        $formBatchIds[] = $parsialJadwalId;
                    }
                }

                JadwalMobilisasiService::saveForBatch(
                    $formBatchIds,
                    [
                        'id_sampling' => $val['id_sampling'],
                        'no_quotation' => $val['no_quotation'],
                        'tanggal' => $val['tanggal'],
                        'warna' => $val['warna'],
                        'tujuan_sampling' => $val['tujuan_sampling'] ?? null,
                        'estimasi_perjalanan' => $val['estimasi_perjalanan'] ?? null,
                        'waktu_berangkat_estimasi' => $val['waktu_berangkat_estimasi'] ?? null,
                        'keterangan_akomodasi' => $val['keterangan_akomodasi'] ?? null,
                        'rute_perjalanan' => $val['rute_perjalanan'] ?? null,
                        'keterangan_operasional' => $val['keterangan_operasional'] ?? null,
                        'peralatan_sampling' => $val['peralatan_sampling'] ?? [],
                    ],
                    $val['created_by']
                );
            }

            //update request sampling
            $cek = SamplingPlan::where('id', $dataAdd->id_sampling)->first();
            if (!is_null($cek)) {
                $cek->status = 1;
                $cek->status_jadwal = 'jadwal';
                $cek->timestamp_jadwal = Carbon::now();
                $cek->petugas_jadwal = $dataAdd->karyawan;
                $cek->save();
            }

            /* step notifications */
            $sales = JadwalServices::on('no_quotation', $dataAdd->no_quotation)->getQuotation()->sales_id;
            $salesAtasan = GetAtasan::where('id', $sales)->get()->pluck('id');
            $message = "Jadwal No Quotation $dataAdd->no_quotation Sudah Melakukan Jadwal Parsial Di Tanggal " . implode(', ', $dataAdd->tanggal);
            DB::commit();
            $this->syncSamplerTrackingChange($trackingBefore, $dataAdd->no_quotation, true);
            return true;
        } catch (Exception $ex) {
            DB::rollback();
            throw new Exception($ex->getMessage() . ' Line: ' . $ex->getLine() . ' File: ' . $ex->getFile(), 401);
        }
    }

    public function insertParsialKontrak()
    {
        $dataParsial = $this->insertParsialKontrak;
        if (
            $dataParsial->id == null ||
            $dataParsial->id_sampling == null ||
            $dataParsial->totkateg == null ||
            $dataParsial->kategori == null ||
            $dataParsial->no_quotation == null ||
            $dataParsial->nama_perusahaan == null ||
            $dataParsial->wilayah == null ||
            $dataParsial->alamat == null ||
            $dataParsial->tanggal == null ||
            $dataParsial->durasi == null ||
            $dataParsial->status == null ||
            $dataParsial->karyawan == null ||
            $dataParsial->kendaraan == null ||
            $dataParsial->pendampingan_k3 == null ||
            $dataParsial->isokinetic == null 
            
        ) {
            throw new Exception("id, id_sampling, totkateg, kategori, no_quotation, nama_perusahaan, wilayah, alamat, tanggal, note, durasi, status, urutan, karyawan, kendaraan is required", 401);
        }

        DB::beginTransaction();
        try {
            $tracking = app(SamplerTrackingService::class);
            $trackingBefore = $tracking->snapshotSchedules($dataParsial->no_quotation);
            $jadw = Jadwal::where('id', $dataParsial->id)->whereNull('parsial')->where('is_active', true)->first();
            $jadw2 = Jadwal::where('parsial', $dataParsial->id)->where('id', '!=', $dataParsial->id)->where('is_active', true)->get();
            $jadw4 = Jadwal::where('parsial', $dataParsial->id)->where('is_active', true)->get();
            $jadw5 = Jadwal::where('id', $dataParsial->id)->whereNotNull('parsial')->where('is_active', true)->first();
            if ($jadw) {
                if (!$jadw4->isEmpty()) {
                    // $datcek = count($jadw4) + 1;
                    // if ((int) $dataParsial->totkateg == $datcek) {
                    //     DB::rollBack();
                        
                    //     throw new Exception("Kategori sudah terinput semua.!", 401);
                    // }
                    $kategoriTerpakai =[];
                    // step 1 ambil dari induk
                    if (!empty($jadw->kategori)) {
                        $catIndukDB = is_string($jadw->kategori) ? json_decode($jadw->kategori, true) : $jadw->kategori;
                        if (is_array($catIndukDB)) {
                            $kategoriTerpakai = array_merge($kategoriTerpakai, $catIndukDB);
                        }
                        
                    }
                    //step2 Ambil kategori dari Anak-anak yang sudah ada
                    foreach ($jadw4 as $anak) {
                        if (!empty($anak->kategori)) {
                            $catAnak = is_string($anak->kategori) ? json_decode($anak->kategori, true) : $anak->kategori;
                            if(is_array($catAnak)) {
                                $kategoriTerpakai = array_merge($kategoriTerpakai, $catAnak);
                            }
                        }
                    }
                    // Hitung jumlah kategori unik yang sudah tercover
                    $jumlahTerpakai = count(array_unique($kategoriTerpakai));
                    $totalHarus = (int) $dataParsial->totkateg;
                    if ($jumlahTerpakai === $totalHarus) {
                        DB::rollBack();
                        throw new Exception("Kategori sudah terinput semua.!", 401);
                    }
                }
            } else if ($jadw5) {
                $jadw6 = Jadwal::where('parsial', $jadw5->parsial)->where('is_active', true)->get();
                $datcek = count($jadw6) + 1;
                if ((int) $dataParsial->totkateg == $datcek) {
                    DB::rollBack();
                    
                    throw new Exception("Kategori sudah terinput semua.!", 401);
                }
            }
            
            if (!$jadw2->isEmpty()) {
                if (!empty($jadw)) {
                    foreach ($jadw2 as $key => $val) {
                        foreach (json_decode($val->kategori) as $x => $y) {
                            if (in_array($y, $dataParsial->kategori)) {
                                DB::rollBack();
                                throw new Exception('Ada input kategori yang sama.! 1', 401);
                            }
                        }
                    }
                } else {
                    foreach ($jadw2 as $key => $val) {
                        $jadw3 = Jadwal::where('id', $val->id)->whereNull('parsial')->where('is_active', true)->first();
                        if ($jadw3) {
                            foreach (json_decode($jadw3->kategori) as $x => $y) {
                                if (in_array($y, $dataParsial->kategori)) {
                                    DB::rollBack();
                                    throw new Exception('Ada input kategori yang sama.! 2', 401);
                                }
                            }
                        }
                        foreach (json_decode($val->kategori) as $x => $y) {
                            if (in_array($y, $dataParsial->kategori)) {
                                DB::rollBack();
                                throw new Exception('Ada input kategori yang sama.! 3', 401);
                            }
                        }
                    }
                }
            } else {
                if (!empty($jadw)) {
                    foreach (json_decode($jadw->kategori) as $x => $y) {
                        if (in_array($y, $dataParsial->kategori)) {
                            DB::rollBack();
                            throw new Exception('Ada input kategori yang sama.! 4', 401);
                        }
                    }
                } else {
                    $jadw2 = Jadwal::where('parsial', $dataParsial->id)->where('is_active', true)->get();
                    foreach ($jadw2 as $key => $val) {
                        foreach (json_decode($val->kategori) as $x => $y) {
                            if (in_array($y, $dataParsial->kategori)) {
                                DB::rollBack();
                                throw new Exception('Ada input kategori yang sama.! 5', 401);
                            }
                        }
                    }
                }
            }
            $samplers = $dataParsial->sampler;
            $insertedBatchIds = [];

            foreach ($samplers as $key => $value) {
                $sampler = explode(',', $value);
                $nama_sampler = $sampler[1];
                $idSampler = $sampler[0];

                $body = [
                    'no_quotation' => $dataParsial->no_quotation,
                    'nama_perusahaan' => $dataParsial->nama_perusahaan,
                    'wilayah' => strpos($dataParsial->wilayah, '-') ? explode('-', $dataParsial->wilayah)[1] : $dataParsial->wilayah,
                    'alamat' => $dataParsial->alamat,
                    'tanggal' => $dataParsial->tanggal,
                    'jam' => $dataParsial->jam_mulai,
                    'periode' => $dataParsial->periode ?? null,
                    'jam_mulai' => $dataParsial->jam_mulai,
                    'jam_selesai' => $dataParsial->jam_selesai,
                    'kategori' => json_encode($dataParsial->kategori),
                    'sampler' => $nama_sampler,
                    'userid' => $idSampler,
                    'warna' => $dataParsial->warna,
                    'note' => $dataParsial->note,
                    'durasi' => $dataParsial->durasi,
                    'status' => $dataParsial->status,
                    'notif' => 0,
                    'urutan' => $dataParsial->urutan,
                    'kendaraan' => self::normalizeKendaraan($dataParsial->kendaraan),
                    'tebeng_dengan' => self::normalizeTebengDengan($dataParsial->tebeng_dengan ?? null),
                    'pendampingan_k3' => $dataParsial->pendampingan_k3,
                    'isokinetic' => $dataParsial->isokinetic,
                    'parsial' => $dataParsial->id,
                    'id_sampling' => $dataParsial->id_sampling,
                    'id_cabang' => $dataParsial->id_cabang,
                    'created_by' => $dataParsial->karyawan,
                    'created_at' => Carbon::now()->format('Y-m-d H:i:s'),
                    'durasi_personal' => $dataParsial->durasi_personal[$key] ?? null,
                ];

                $insertedBatchIds[] = Jadwal::insertGetId($body);
            }

            JadwalMobilisasiService::saveForBatch(
                $insertedBatchIds,
                [
                    'id_sampling' => $dataParsial->id_sampling ?? null,
                    'no_quotation' => $dataParsial->no_quotation ?? null,
                    'tanggal' => $dataParsial->tanggal ?? null,
                    'warna' => $dataParsial->warna ?? null,
                    'tujuan_sampling' => $dataParsial->tujuan_sampling ?? null,
                    'estimasi_perjalanan' => $dataParsial->estimasi_perjalanan ?? null,
                    'waktu_berangkat_estimasi' => $dataParsial->waktu_berangkat_estimasi ?? null,
                    'keterangan_akomodasi' => $dataParsial->keterangan_akomodasi ?? null,
                    'rute_perjalanan' => $dataParsial->rute_perjalanan ?? null,
                    'keterangan_operasional' => $dataParsial->keterangan_operasional ?? null,
                    'peralatan_sampling' => $dataParsial->peralatan_sampling ?? [],
                ],
                $dataParsial->karyawan ?? null
            );
            if ($dataParsial->kategori != null) {
                self::syncTanggalSamplingOrderDetail(
                    $dataParsial->no_quotation,
                    $dataParsial->kategori,
                    $dataParsial->tanggal,
                    $dataParsial->periode ?? null
                );
            }

            $sales = JadwalServices::on('no_quotation', $dataParsial->no_quotation)->getQuotation()->sales_id;
            $salesAtasan = GetAtasan::where('id', $sales)->get()->pluck('id');
            $message = "Jadwal No Quotation $dataParsial->no_quotation Sudah dilakukan Jadwal Parsial Di Tanggal $dataParsial->tanggal";
            Notification::whereIn('id', $salesAtasan)->title('Jadwal Parsial')->message($message)->url('/sampling/jadwal/sampling-plan')->send();
            DB::commit();
            $this->syncSamplerTrackingChange($trackingBefore, $dataParsial->no_quotation, true);
            return true;
        } catch (Exception $e) {
            DB::rollBack();
            throw new Exception($e->getMessage(), 401);
        }
    }

    public function insertParsial()
    {
        $dataParsial = $this->insertParsial;
        if (
            $dataParsial->id == null ||
            $dataParsial->id_sampling == null ||
            $dataParsial->totkateg == null ||
            $dataParsial->kategori == null ||
            $dataParsial->no_quotation == null ||
            $dataParsial->nama_perusahaan == null ||
            $dataParsial->wilayah == null ||
            $dataParsial->alamat == null ||
            $dataParsial->tanggal == null ||
            $dataParsial->durasi == null ||
            $dataParsial->status == null ||
            $dataParsial->karyawan == null ||
            $dataParsial->pendampingan_k3 == null ||
            $dataParsial->isokinetic == null ||
            $dataParsial->kendaraan == null
        ) {
            throw new Exception("id, id_sampling, totkateg, kategori, no_quotation, nama_perusahaan, wilayah, alamat, tanggal, durasi, status, karyawan, kendaraan is required", 401);
        }

        DB::beginTransaction();
        try {
            $tracking = app(SamplerTrackingService::class);
            $trackingBefore = $tracking->snapshotSchedules($dataParsial->no_quotation);
            $jadw = Jadwal::where('id', $dataParsial->id)->whereNull('parsial')->where('is_active', true)->first();
            $jadw2 = Jadwal::where('parsial', $dataParsial->id)->where('id', '!=', $dataParsial->id)->where('is_active', true)->get();
            $jadw4 = Jadwal::where('parsial', $dataParsial->id)->where('is_active', true)->get();
            $jadw5 = Jadwal::where('id', $dataParsial->id)->whereNotNull('parsial')->where('is_active', true)->first();

            $kategori_terinput = [];

            // Helper kecil untuk normalisasi kategori
            $normalizeKategori = function ($raw) {
                $kategori = json_decode($raw, true);

                if (is_null($kategori)) {
                    return [];
                }

                if (!is_array($kategori)) {
                    return [$kategori];
                }

                return $kategori;
            };

            // ========== KASUS 1: ini jadwal induk ==========
            if ($jadw) {
                // Ambil semua anak2 dari induk ini
                $jadwalAnak = Jadwal::where('parsial', $dataParsial->id)
                    ->where('is_active', true)
                    ->get();

                foreach ($jadwalAnak as $item) {
                    $kategori_terinput = array_merge(
                        $kategori_terinput,
                        $normalizeKategori($item->kategori)
                    );
                }

            // ========== KASUS 2: ini jadwal anak ==========
            } elseif ($jadw5) {
                // Ambil induknya
                $induk = Jadwal::where('id', $jadw5->parsial)
                    ->where('is_active', true)
                    ->first();

                if ($induk) {
                    $kategori_terinput = array_merge(
                        $kategori_terinput,
                        $normalizeKategori($induk->kategori)
                    );
                }

                // Ambil saudara anak lain
                $saudara = Jadwal::where('parsial', $jadw5->parsial)
                    ->where('id', '!=', $dataParsial->id)
                    ->where('is_active', true)
                    ->get();

                foreach ($saudara as $item) {
                    $kategori_terinput = array_merge(
                        $kategori_terinput,
                        $normalizeKategori($item->kategori)
                    );
                }
            }

            // Hapus duplikat
            $kategori_terinput = array_unique($kategori_terinput);


            // Normalisasi kategori yang mau diinput
            $kategoriBaru = $dataParsial->kategori;
            if (!is_array($kategoriBaru)) {
                $kategoriBaru = [$kategoriBaru];
            }

            // Cek duplikasi
            foreach ($kategoriBaru as $kat) {
                if (in_array($kat, $kategori_terinput)) {
                    DB::rollBack();
                    throw new Exception("Kategori {$kat} sudah pernah diinput sebelumnya!", 401);
                }
            }

            $samplers = $dataParsial->sampler;
            $insertedBatchIds = [];
            foreach ($samplers as $key => $value) {
                $sampler = explode(',', $value);
                $nama_sampler = $sampler[1];
                $idSampler = $sampler[0];
                $body = [
                    'no_quotation' => $dataParsial->no_quotation,
                    'nama_perusahaan' => $dataParsial->nama_perusahaan,
                    'wilayah' => strpos($dataParsial->wilayah, '-') ? explode('-', $dataParsial->wilayah)[1] : $dataParsial->wilayah,
                    'alamat' => $dataParsial->alamat,
                    'tanggal' => $dataParsial->tanggal,
                    'jam' => $dataParsial->jam_mulai,
                    'periode' => $dataParsial->periode ?? null,
                    'jam_mulai' => $dataParsial->jam_mulai,
                    'jam_selesai' => $dataParsial->jam_selesai,
                    'kategori' => json_encode($dataParsial->kategori),
                    'sampler' => $nama_sampler,
                    'userid' => $idSampler,
                    'warna' => $dataParsial->warna,
                    'note' => $dataParsial->note,
                    'durasi' => $dataParsial->durasi,
                    'status' => $dataParsial->status,
                    'pendampingan_k3' => $dataParsial->pendampingan_k3,
                    'isokinetic' => $dataParsial->isokinetic,
                    'notif' => 0,
                    'urutan' => $dataParsial->urutan,
                    'created_by' => $dataParsial->karyawan,
                    'created_at' => Carbon::now()->format('Y-m-d H:i:s'),
                    'kendaraan' => self::normalizeKendaraan($dataParsial->kendaraan),
                    'tebeng_dengan' => self::normalizeTebengDengan($dataParsial->tebeng_dengan ?? null),
                    'parsial' => $dataParsial->id,
                    'id_sampling' => $dataParsial->id_sampling,
                    'id_cabang' => $dataParsial->id_cabang,
                    'durasi_personal' => $dataParsial->durasi_personal[$key] ?? null,
                ];
                $insertedBatchIds[] = Jadwal::insertGetId($body);
            }

            JadwalMobilisasiService::saveForBatch(
                $insertedBatchIds,
                [
                    'id_sampling' => $dataParsial->id_sampling ?? null,
                    'no_quotation' => $dataParsial->no_quotation ?? null,
                    'tanggal' => $dataParsial->tanggal ?? null,
                    'warna' => $dataParsial->warna ?? null,
                    'tujuan_sampling' => $dataParsial->tujuan_sampling ?? null,
                    'estimasi_perjalanan' => $dataParsial->estimasi_perjalanan ?? null,
                    'waktu_berangkat_estimasi' => $dataParsial->waktu_berangkat_estimasi ?? null,
                    'keterangan_akomodasi' => $dataParsial->keterangan_akomodasi ?? null,
                    'rute_perjalanan' => $dataParsial->rute_perjalanan ?? null,
                    'keterangan_operasional' => $dataParsial->keterangan_operasional ?? null,
                    'peralatan_sampling' => $dataParsial->peralatan_sampling ?? [],
                ],
                $dataParsial->karyawan ?? null
            );

            if ($dataParsial->kategori != null) {
                self::syncTanggalSamplingOrderDetail(
                    $dataParsial->no_quotation,
                    $dataParsial->kategori,
                    $dataParsial->tanggal,
                    $dataParsial->periode ?? null
                );
            }

            $sales = JadwalServices::on('no_quotation', $dataParsial->no_quotation)->getQuotation()->sales_id;
            $salesAtasan = GetAtasan::where('id', $sales)->get()->pluck('id');
            $message = "Jadwal No Quotation $dataParsial->no_quotation Sudah dilakukan Jadwal Parsial Di Tanggal $dataParsial->tanggal";
            Notification::whereIn('id', $salesAtasan)->title('Jadwal Parsial')->message($message)->url('/sampling/jadwal/sampling-plan')->send();
            DB::commit();
            $this->syncSamplerTrackingChange($trackingBefore, $dataParsial->no_quotation, true);
            return true;
        } catch (Exception $e) {
            DB::rollBack();
            throw new Exception($e->getMessage(), 401);
        }
    }

    private function updatePersiapanHeaderFromSchedule($dataUpdate): void
    {
        if (empty($dataUpdate->kategori)) {
            throw new Exception('Kategori is required', 422);
        }

        $noOrder = $this->resolveNoOrderForPersiapanSync($dataUpdate->no_quotation);
        if (!$noOrder) {
            Log::channel('sampling')->info('updatePersiapanHeaderFromSchedule skip: order not found', [
                'no_quotation' => $dataUpdate->no_quotation,
            ]);
            return;
        }

        $arrayNoSamples = [];
        foreach ((array) $dataUpdate->kategori as $kategori) {
            $parts = explode(' - ', (string) $kategori);
            if (isset($parts[1]) && trim($parts[1]) !== '') {
                $arrayNoSamples[] = $noOrder . '/' . trim($parts[1]);
            }
        }
        if (!$arrayNoSamples) {
            return;
        }

        $wantedSamples = $this->normalizeTokenList($arrayNoSamples);
        $candidates = PersiapanSampelHeader::where('is_active', 1)
            ->whereDate('tanggal_sampling', $dataUpdate->tanggal_lama)
            ->where(function ($query) use ($dataUpdate, $noOrder) {
                $query->where('no_quotation', $dataUpdate->no_quotation)
                    ->orWhere('no_order', $noOrder);
            })
            ->whereNotNull('no_sampel')
            ->orderBy('id')
            ->get();

        $bySample = $candidates->filter(function ($header) use ($wantedSamples) {
            $stored = $this->normalizeTokenList($this->decodePersiapanNoSampel($header->no_sampel));
            return count(array_intersect($stored, $wantedSamples)) > 0;
        })->values();
        if ($bySample->isEmpty()) {
            Log::channel('sampling')->info('updatePersiapanHeaderFromSchedule skip: no matching header', [
                'no_quotation' => $dataUpdate->no_quotation,
                'tanggal_lama' => $dataUpdate->tanggal_lama,
                'no_sampel' => $arrayNoSamples,
            ]);
            return;
        }

        $sampleIds = $bySample->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();

        $actor = $dataUpdate->karyawan . '(sampling)';
        $groups = $candidates->groupBy(function ($header) {
            return $this->persiapanIdentityKey($header);
        });
        $keepers = [];
        $removeIds = [];
        foreach ($groups as $key => $group) {
            $touchesSchedule = $group->contains(function ($header) use ($sampleIds) {
                return in_array((int) $header->id, $sampleIds, true);
            });
            if (!$touchesSchedule) {
                continue;
            }
            $keeper = $group->first(function ($header) {
                return !$this->persiapanBasKosong($header);
            }) ?: $group->sortByDesc('id')->first();
            $keepers[$key] = $keeper;
            foreach ($group as $header) {
                if ((int) $header->id !== (int) $keeper->id) {
                    $removeIds[] = $header->id;
                }
            }
        }
        if ($removeIds) {
            PersiapanSampelHeader::whereIn('id', $removeIds)->update([
                'is_active' => 0,
                'updated_by' => $actor,
            ]);
            PersiapanSampelDetail::whereIn('id_persiapan_sampel_header', $removeIds)->update([
                'is_active' => 0,
                'updated_by' => $actor,
            ]);
        }

        $targetKey = $this->persiapanIdentityKey($bySample->first());
        if (!isset($keepers[$targetKey])) {
            Log::channel('sampling')->info('updatePersiapanHeaderFromSchedule skip: keeper not found', [
                'no_quotation' => $dataUpdate->no_quotation,
                'target_key' => $targetKey,
            ]);
            return;
        }

        $psh = PersiapanSampelHeader::find($keepers[$targetKey]->id);
        if (!$psh || !$psh->is_active) {
            return;
        }

        $newSamplerString = implode(',', $this->parseScheduleSamplerNames($dataUpdate->sampler));
        $samplesSame = $this->normalizeTokenList($this->decodePersiapanNoSampel($psh->no_sampel)) === $wantedSamples;
        $samplersSame = $this->normalizeTokenList($psh->sampler_jadwal) === $this->normalizeTokenList($newSamplerString);
        $tanggalSame = $this->persiapanDateString($psh->tanggal_sampling) === $this->persiapanDateString($dataUpdate->tanggal);
        $basKosong = $this->persiapanBasKosong($psh);
        $changed = [];

        if (!$basKosong) {
            if ($samplesSame && $samplersSame && !$tanggalSame) {
                $psh->is_active = false;
                $changed[] = 'is_active';
                PersiapanSampelDetail::where('id_persiapan_sampel_header', $psh->id)
                    ->update(['is_active' => false, 'updated_by' => $actor]);
            }
        } else {
            if (!$tanggalSame) {
                $psh->tanggal_sampling = $dataUpdate->tanggal;
                $changed[] = 'tanggal_sampling';
            }
            if (!$samplesSame) {
                $psh->no_sampel = json_encode(array_values($arrayNoSamples), JSON_UNESCAPED_SLASHES);
                $changed[] = 'no_sampel';
            }
            if (!$samplersSame) {
                $psh->sampler_jadwal = $newSamplerString;
                $changed[] = 'sampler_jadwal';
            }
        }

        Log::channel('sampling')->info('updatePersiapanHeaderFromSchedule', [
            'no_quotation' => $dataUpdate->no_quotation,
            'header_id' => $psh->id,
            'bas_kosong' => $basKosong,
            'tanggal_same' => $tanggalSame,
            'samples_same' => $samplesSame,
            'samplers_same' => $samplersSame,
            'changed' => $changed,
            'sampler_old' => $psh->getOriginal('sampler_jadwal'),
            'sampler_new' => $psh->sampler_jadwal,
        ]);

        if ($changed) {
            $psh->updated_by = $actor;
            $psh->save();
        }
    }

    private function persiapanIdentityKey($header): string
    {
        return json_encode($this->normalizeTokenList($header->sampler_jadwal))
            . '|' . trim((string) $header->periode);
    }

    private function normalizeTokenList($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : explode(',', $value);
        }
        $names = array_map(function ($name) {
            return strtolower(trim(preg_replace('/\s+/', ' ', (string) $name)));
        }, is_array($value) ? $value : []);
        $names = array_values(array_filter($names, function ($name) {
            return $name !== '';
        }));
        sort($names);

        return $names;
    }

    private function resolveNoOrderForPersiapanSync($noQuotation): ?string
    {
        $order = OrderHeader::where('no_document', $noQuotation)
            ->where('is_active', true)
            ->first();
        if ($order && !empty($order->no_order)) {
            return $order->no_order;
        }

        return PersiapanSampelHeader::where('is_active', 1)
            ->where('no_quotation', $noQuotation)
            ->whereNotNull('no_order')
            ->orderByDesc('id')
            ->value('no_order');
    }

    private function decodePersiapanNoSampel($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function parseScheduleSamplerNames($sampler): array
    {
        if (is_string($sampler)) {
            $decoded = json_decode($sampler, true);
            $sampler = is_array($decoded) ? $decoded : [$sampler];
        }

        $names = [];
        foreach ((array) $sampler as $item) {
            $name = trim(explode(',', (string) $item)[1] ?? (string) $item);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    private function persiapanBasKosong($header): bool
    {
        $bas = $header->detail_bas_documents ?? null;

        return $bas === null || $bas === '' || $bas === 'null' || $bas === '[]';
    }

    private function persiapanDateString($value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return Carbon::parse($value)->toDateString();
    }

    private static function emailNotifPerubahanJadwal($noQuotation, $before, $after)
    {
        try {
            $quotation = QuotationKontrakH::where('no_document', $noQuotation)->first()
                    ?: QuotationNonKontrak::where('no_document', $noQuotation)->first();

            if (!$quotation) {
                \Log::channel('sampling')->warning('emailNotifPerubahanJadwal: quotation tidak ditemukan', ['no_quotation' => $noQuotation]);
                return;
            }

            if (empty($quotation->sales_id)) {
                \Log::channel('sampling')->warning('emailNotifPerubahanJadwal: sales_id kosong', ['no_quotation' => $noQuotation]);
                return;
            }

            $sales = MasterKaryawan::where('id', $quotation->sales_id)->first();
            
            $admSales = null;
            if (! empty($quotation->updated_by)) {
                $admSales = MasterKaryawan::where('nama_lengkap', $quotation->updated_by)->first();
            }

            $atasanSales = GetAtasan::where('id', $quotation->sales_id)->get();
            $emailAtasanSales = [];
            if ($atasanSales->count() > 0) {
                $emailAtasanSales = $atasanSales->pluck('email')->toArray();
            }
            $emailSales = $sales->email;
            $emailAtasanSales = array_values(array_filter($emailAtasanSales, function ($email) use ($emailSales) {
                return $email && $email !== $emailSales;
            }));
            if (!$sales || empty($sales->email)) {
                \Log::channel('sampling')->warning('emailNotifPerubahanJadwal: sales/email tidak ditemukan', [
                    'no_quotation' => $noQuotation,
                    'sales_id'     => $quotation->sales_id,
                ]);
                return;
            }
            $emailAdmSales = ($admSales && ! empty($admSales->email)) ? $admSales->email : null;
            $emailBcc      = array_merge($emailAtasanSales, array_filter([$emailAdmSales]));
            $emailTo       = $emailSales;
            $cc = ['admsales03@intilab.com', 'admsales04@intilab.com'];
            $konsultan = !empty($quotation->konsultan) ? $quotation->konsultan : null;
            $subject = 'Pemberitahuan Perubahan Jadwal dengan no QT ' . $noQuotation;
            if ($konsultan) {
                $subject .= ' (' . $konsultan . ')';
            }else {
                $subject .= ' - ' . $quotation->nama_perusahaan;
            }

            $htmlBody = self::renderPerubahanJadwalEmailHtml(
                $noQuotation, $before, $after, $sales->nama_lengkap
            );

            \Log::channel('sampling')->info('emailNotifPerubahanJadwal: mencoba kirim', [
                'to'      => $emailTo,
                'subject' => $subject,
            ]);
            
            SendEmail::where('to', $emailTo)
                ->where('subject', $subject)
                ->where('bcc', $emailBcc)
                ->where('cc', $cc)
                ->where('body', $htmlBody)
                ->noReply()
                ->send();

            \Log::channel('sampling')->info('emailNotifPerubahanJadwal: berhasil dikirim', ['no_quotation' => $noQuotation]);

        } catch (\Throwable $e) {
            \Log::channel('sampling')->error('emailNotifPerubahanJadwal gagal: ' . $e->getMessage()
                . ' — ' . $e->getFile() . ':' . $e->getLine());
        }
    }

    private static function renderPerubahanJadwalEmailHtml($noQuotation, $before, $after, $namaSales)
    {
        // Helper: format value supaya rapi untuk user non-teknis
        $formatValue = function ($key, $value) {
            if ($key === 'Kategori' && is_string($value)) {
                $decoded = json_decode($value, true);
                if (is_array($decoded) && !empty($decoded)) {
                    $lastIdx = count($decoded) - 1;
                    $lines = [];
                    foreach ($decoded as $i => $item) {
                        $lines[] = htmlspecialchars($item) . ($i < $lastIdx ? ',' : '');
                    }
                    return implode('<br>', $lines);
                }
            }
            return htmlspecialchars((string) $value);
        };

        $rows = '';
        foreach ($before as $key => $valBefore) {
            $valAfter = isset($after[$key]) ? $after[$key] : '-';
            $changed  = ((string) $valBefore !== (string) $valAfter);

            $bgBefore = $changed ? 'background-color:#fff3cd;' : '';
            $bgAfter  = $changed ? 'background-color:#d4edda;' : '';

            $rows .= '<tr>'
                . '<td style="padding:6px 10px;border:1px solid #ddd;vertical-align:top;"><strong>'
                .   htmlspecialchars($key) . '</strong></td>'
                . '<td style="padding:6px 10px;border:1px solid #ddd;vertical-align:top;' . $bgBefore . '">'
                .   $formatValue($key, $valBefore) . '</td>'
                . '<td style="padding:6px 10px;border:1px solid #ddd;vertical-align:top;' . $bgAfter . '">'
                .   $formatValue($key, $valAfter) . '</td>'
                . '</tr>';
        }

        return '<html><body style="font-family:Arial,sans-serif;font-size:14px;color:#333;">'
            . '<p>Yth. ' . htmlspecialchars($namaSales) . ',</p>'
            . '<p>Berikut pemberitahuan perubahan jadwal sampling untuk No. Quotation '
            .   '<strong>' . htmlspecialchars($noQuotation) . '</strong>:</p>'
            . '<table style="border-collapse:collapse;width:100%;max-width:720px;">'
            . '<thead><tr style="background-color:#f0f0f0;">'
            . '<th style="padding:8px 10px;border:1px solid #ddd;text-align:left;">Field</th>'
            . '<th style="padding:8px 10px;border:1px solid #ddd;text-align:left;">Sebelum</th>'
            . '<th style="padding:8px 10px;border:1px solid #ddd;text-align:left;">Sesudah</th>'
            . '</tr></thead>'
            . '<tbody>' . $rows . '</tbody>'
            . '</table>'
            . '</body></html>';
    }

    /**
     * Ambil baris jadwal yang sedang diedit.
     * Prioritas: batch_id (ID pasti dari UI) → fallback tanggal_lama + durasi + parsial.
     * Jangan pakai tanggal baru: pindah 27→26 akan mengenai jadwal tujuan.
     */
    private function resolveJadwalRowsForUpdate($dataUpdate)
    {
        $batchIds = is_array($dataUpdate->batch_id ?? null)
            ? $dataUpdate->batch_id
            : explode(',', (string) ($dataUpdate->batch_id ?? ''));
        $batchIds = array_values(array_filter(array_map('intval', $batchIds)));

        if (!empty($batchIds)) {
            $rows = Jadwal::whereIn('id', $batchIds)->where('is_active', true)->get();
            if ($rows->isNotEmpty()) {
                return $rows;
            }
        }

        $query = Jadwal::where('no_quotation', $dataUpdate->no_quotation)
            ->where('tanggal', $dataUpdate->tanggal_lama)
            ->where('durasi', $dataUpdate->durasi_lama)
            ->where('is_active', true);

        if (!empty($dataUpdate->tipe_parsial)) {
            $query->where('parsial', $dataUpdate->tipe_parsial);
        } else {
            $query->whereNull('parsial');
        }

        return $query->get();
    }

    /**
     * Sync OD hanya untuk kategori di payload → tanggal jadwal request.
     * Skip jika tanggal_terima sudah terisi (dikunci).
     */
    public static function syncTanggalSamplingOrderDetail($no_quotation, $kategori_array, $tanggal_baru, $periode = null)
    {
        \Log::channel('sampling')->info("[START] Sync OrderDetail untuk No QT: {$no_quotation}");

        $orderh = OrderHeader::where('no_document', $no_quotation)->where('is_active', true)->first();
        if (!$orderh) {
            \Log::channel('sampling')->warning("[SKIP] OrderHeader tidak ditemukan — tidak ada yang di-sync.");
            return;
        }

        \Log::channel('sampling')->info("[CHECK] OrderHeader DITEMUKAN (ID: {$orderh->id}).");

        $tanggal_format = date('Y-m-d', strtotime($tanggal_baru));
        $periodeNorm = $periode !== null ? trim((string) $periode) : '';
        $success_count = 0;
        $missing_samples = [];

        foreach ($kategori_array as $kategori_raw) {
            \Log::channel('sampling')->info("[LOOP] Memproses Kategori: {$kategori_raw}");

            $parts = explode(" - ", $kategori_raw);
            if (!isset($parts[1])) {
                \Log::channel('sampling')->error("[FORMAT ERROR] Gagal parse kategori: {$kategori_raw}");
                $missing_samples[] = $kategori_raw;
                continue;
            }

            $pra_no_sample = trim($parts[1]);
            $no_sampel_full = $orderh->no_order . '/' . $pra_no_sample;

            $query = OrderDetail::where('id_order_header', $orderh->id)
                ->where('is_active', true)
                ->where('no_sampel', $no_sampel_full);
            if ($periodeNorm !== '') {
                $query->whereRaw('TRIM(periode) = ?', [$periodeNorm]);
            }
            $order_detail = $query->first();

            if (!$order_detail) {
                $kateg = MasterSubKategori::where('nama_sub_kategori', trim($parts[0]))->where('is_active', true)->first();
                if ($kateg) {
                    $kateg1 = $kateg->id . '-' . $kateg->nama_sub_kategori;
                    $alt = OrderDetail::where('id_order_header', $orderh->id)
                        ->where('is_active', true)
                        ->where('kategori_3', $kateg1)
                        ->where(DB::raw('RIGHT(no_sampel, 3)'), '=', $pra_no_sample);
                    if ($periodeNorm !== '') {
                        $alt->whereRaw('TRIM(periode) = ?', [$periodeNorm]);
                    }
                    $order_detail = $alt->first();
                }
            }

            if ($order_detail) {
                if (self::orderDetailSudahDiterima($order_detail)) {
                    \Log::channel('sampling')->info("[SKIP] OD#{$order_detail->id} {$no_sampel_full} sudah tanggal_terima={$order_detail->tanggal_terima} — tanggal_sampling dikunci.");
                    continue;
                }
                $old_date = $order_detail->tanggal_sampling;
                $order_detail->tanggal_sampling = $tanggal_format;
                $order_detail->save();
                \Log::channel('sampling')->info("[SUCCESS] OrderDetail terupdate. ID: {$order_detail->id} | {$old_date} -> {$tanggal_format}");
                $success_count++;
            } else {
                \Log::channel('sampling')->error("[FAILED] OrderDetail TIDAK DITEMUKAN untuk: {$no_sampel_full}");
                $missing_samples[] = $no_sampel_full;
            }
        }

        \Log::channel('sampling')->info("[SUMMARY] Berhasil mengupdate {$success_count} dari " . count($kategori_array) . " sampel.");

        if (count($missing_samples) > 0) {
            $msg = "Ada " . count($missing_samples) . " nomor sampel yang tidak ditemukan di Order Detail (" . implode(', ', $missing_samples) . "). Silakan hubungi IT.";
            \Log::channel('sampling')->error("[ROLLBACK] " . $msg);
            throw new \Exception($msg);
        }
    }

    /** OD sudah diterima lab → tanggal_sampling dikunci dari perubahan jadwal. */
    private static function orderDetailSudahDiterima($orderDetail): bool
    {
        $val = $orderDetail->tanggal_terima ?? null;
        return $val !== null && trim((string) $val) !== '';
    }
}
