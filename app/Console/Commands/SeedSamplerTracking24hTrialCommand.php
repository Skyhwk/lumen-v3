<?php

namespace App\Console\Commands;

use App\Models\PersiapanSampelHeader;
use App\Models\SamplerTrackingEvent;
use App\Models\SamplerTrackingMember;
use App\Models\SamplerTrackingSession;
use App\Services\SamplerTrackingCheckpoint;
use App\Services\SamplerTrackingService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SeedSamplerTracking24hTrialCommand extends Command
{
    protected $signature = 'sampler-tracking:seed-24h-trial
                            {--user=601}
                            {--now=}
                            {--clear-clock : Hapus jam palsu dan kembali ke waktu asli}';

    protected $description = 'Seed jadwal 24 jam hari ini untuk trial checkpoint, plus jam palsu lokal';

    public function handle(SamplerTrackingService $service)
    {
        if ($this->option('clear-clock')) {
            $this->clearClock();
            $this->info('Jam palsu tracking sudah dihapus.');
            return 0;
        }

        $userId = (int) $this->option('user');
        $karyawan = DB::table('master_karyawan')->where('id', $userId)->first();
        if (!$karyawan) {
            $this->error("Karyawan #{$userId} tidak ditemukan.");
            return 1;
        }

        $today = Carbon::now('Asia/Jakarta')->toDateString();
        $realNow = Carbon::now('Asia/Jakarta')->toDateTimeString();
        $fakeNow = trim((string) $this->option('now'));
        if ($fakeNow === '') {
            $fakeNow = $today . ' 20:45:00';
        }
        $fakeNow = Carbon::parse($fakeNow, 'Asia/Jakarta')->toDateTimeString();

        $name = $karyawan->nama_lengkap;
        $cabang = $karyawan->id_cabang ?: 1;
        $qt = 'ISL/QT/26-XII/TEST601-24H';
        $orderNo = 'TEST60124H-' . Carbon::parse($today)->format('md');
        $sample = 'A' . Carbon::parse($today)->format('dmy') . 'H24';
        $company = 'PT Inti Surya [TEST 601 24 JAM]';

        $clearedTroubles = 0;
        if (Schema::hasTable('sampler_tracking_troubles')) {
            $clearedTroubles = DB::table('sampler_tracking_troubles')
                ->where('sampler_id', $userId)
                ->where('is_active', 1)
                ->where(function ($query) {
                    $query->where('is_clear', 0)->orWhereNull('is_clear');
                })
                ->update([
                    'is_active' => 0,
                    'updated_at' => $realNow,
                ]);
        }

        $templateJadwal = DB::table('jadwal')
            ->where('is_active', 1)
            ->whereNotNull('no_quotation')
            ->whereNotNull('jam_mulai')
            ->whereNotNull('kendaraan')
            ->orderByDesc('id')
            ->first();
        $templateOrder = DB::table('order_header')
            ->where('is_active', 1)
            ->whereNotNull('no_order')
            ->orderByDesc('id')
            ->first();
        $templateDetail = DB::table('order_detail')
            ->where('is_active', 1)
            ->where('no_sampel', 'like', 'A%')
            ->orderByDesc('id')
            ->first();
        $templatePlan = $templateJadwal && $templateJadwal->id_sampling
            ? DB::table('sampling_plan')->where('id', $templateJadwal->id_sampling)->first()
            : DB::table('sampling_plan')->orderByDesc('id')->first();

        $planId = $this->upsert('sampling_plan', ['no_quotation' => $qt], [
            'no_quotation' => $qt,
            'status' => $templatePlan->status ?? 1,
            'is_active' => 1,
            'google_maps_url' => $templatePlan->google_maps_url ?? 'https://maps.google.com/?q=-6.2,106.8',
            'created_by' => $name,
            'created_at' => $realNow,
            'updated_at' => $realNow,
        ]);

        $this->upsert('order_header', ['no_document' => $qt], [
            'no_document' => $qt,
            'no_order' => $orderNo,
            'nama_perusahaan' => $company,
            'id_pelanggan' => $templateOrder->id_pelanggan ?? 999601,
            'id_cabang' => $cabang,
            'alamat_sampling' => $templateOrder->alamat_sampling ?? 'Jl. Test Checkpoint 24 Jam No. 601',
            'is_active' => 1,
            'created_by' => $name,
            'created_at' => $realNow,
            'updated_at' => $realNow,
        ]);

        $headerId = DB::table('order_header')->where('no_document', $qt)->value('id');
        $this->upsert('order_detail', ['no_sampel' => $sample], array_merge(
            $templateDetail ? (array) $templateDetail : [],
            [
                'id' => null,
                'id_order_header' => $headerId,
                'no_order' => $orderNo,
                'no_quotation' => $qt,
                'no_sampel' => $sample,
                'tanggal_sampling' => $today,
                'kategori' => $templateDetail->kategori ?? '1-Air',
                'kategori_2' => $templateDetail->kategori_2 ?? 'Air',
                'kategori_3' => $templateDetail->kategori_3 ?? 'Air Limbah',
                'status' => 0,
                'is_active' => 1,
                'created_by' => $name,
                'created_at' => $realNow,
                'updated_at' => $realNow,
            ]
        ));

        $this->upsert('jadwal', [
            'no_quotation' => $qt,
            'tanggal' => $today,
            'userid' => $userId,
        ], [
            'id_sampling' => $planId,
            'no_quotation' => $qt,
            'tanggal' => $today,
            'jam_mulai' => '08:00:00',
            'jam_selesai' => '08:00:00',
            'kendaraan' => $templateJadwal->kendaraan ?? 'B 1234 TES',
            'id_cabang' => $cabang,
            'durasi' => 2,
            'durasi_personal' => 2,
            'driver' => $templateJadwal->driver ?? $name,
            'nama_perusahaan' => $company,
            'alamat' => $templateOrder->alamat_sampling ?? 'Jl. Test Checkpoint 24 Jam No. 601',
            'kategori' => '["Air - 001"]',
            'userid' => $userId,
            'sampler' => $name,
            'flag' => 0,
            'is_active' => 1,
            'created_by' => $name,
            'created_at' => $realNow,
            'updated_at' => $realNow,
        ]);

        $this->upsert('persiapan_sampel_header', [
            'no_quotation' => $qt,
            'tanggal_sampling' => $today,
        ], [
            'no_order' => $orderNo,
            'no_quotation' => $qt,
            'tanggal_sampling' => $today,
            'nama_perusahaan' => $company,
            'no_sampel' => json_encode([$sample]),
            'sampler_jadwal' => json_encode([$name]),
            'is_emailed_bas' => 1,
            'is_active' => 1,
            'created_by' => $name,
            'created_at' => $realNow,
            'updated_at' => $realNow,
        ]);

        $header = PersiapanSampelHeader::where('no_quotation', $qt)
            ->whereDate('tanggal_sampling', $today)
            ->where('is_active', true)
            ->orderByDesc('id')
            ->firstOrFail();

        $sessions = $service->syncByPersiapanHeader($header);
        $session = SamplerTrackingSession::where('is_active', true)
            ->whereDate('tanggal_sampling', $today)
            ->where('no_quotation', $qt)
            ->whereHas('activeMembers', function ($query) use ($userId) {
                $query->where('sampler_id', $userId);
            })
            ->orderByDesc('id')
            ->first();

        if (!$session) {
            $this->error('Sesi tracking 24 jam tidak terbentuk. Cek persiapan/jadwal TEST601-24H.');
            return 1;
        }

        $member = SamplerTrackingMember::where('sampler_tracking_session_id', $session->id)
            ->where('sampler_id', $userId)
            ->where('is_active', true)
            ->firstOrFail();

        SamplerTrackingEvent::where('sampler_tracking_member_id', $member->id)->delete();
        $this->seedJourney($session, $member, $today);

        // Jam trial sudah dimatikan. Seed hanya menyiapkan data 24 jam.

        $listed = $service->listByDate($today, $userId, $name);
        $visible = $listed->first(function ($item) use ($session) {
            return (int) $item->id === (int) $session->id
                || in_array((int) $session->id, array_map('intval', $item->activity_session_ids ?? []), true);
        }) ?: $listed->first();

        $checkpoints = $visible->checkpoints ?? SamplerTrackingCheckpoint::forSession($visible ?: $session);
        $open = SamplerTrackingCheckpoint::openSlot(is_array($checkpoints) ? $checkpoints : []);

        $this->line(json_encode([
            'user' => ['id' => $userId, 'name' => $name],
            'tanggal' => $today,
            'real_now' => $realNow,
            'fake_now' => $fakeNow,
            'cleared_troubles' => $clearedTroubles,
            'no_quotation' => $qt,
            'no_order' => $orderNo,
            'session_id' => $session->id,
            'member_id' => $member->id,
            'duration' => [
                'duration' => $member->duration,
                'durasi_personal' => $member->durasi_personal,
                'effective_duration' => $member->effective_duration,
            ],
            'events' => SamplerTrackingEvent::where('sampler_tracking_member_id', $member->id)
                ->orderBy('event_at')
                ->pluck('event_type')
                ->all(),
            'checkpoints' => $checkpoints,
            'open_checkpoint' => $open,
            'clock_file' => $this->clockFile(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return 0;
    }

    protected function seedJourney(SamplerTrackingSession $session, SamplerTrackingMember $member, string $today): void
    {
        $pic = [
            'pic' => [[
                'nama' => 'PIC Trial 601',
                'jabatan' => 'Supervisor',
                'telepon' => '081234567890',
            ]],
            'dokumentasi' => [],
        ];

        $rows = [
            ['event_type' => 'departure', 'event_at' => $today . ' 07:20:00', 'sequence_no' => 1],
            ['event_type' => 'checkin', 'event_at' => $today . ' 08:10:00', 'sequence_no' => 2],
            [
                'event_type' => 'meet_pic',
                'event_at' => $today . ' 08:18:00',
                'sequence_no' => 3,
                'pic_contacts' => json_encode($pic, JSON_UNESCAPED_UNICODE),
            ],
            ['event_type' => 'start_sampling', 'event_at' => $today . ' 08:40:00', 'sequence_no' => 4],
        ];

        foreach ($rows as $row) {
            SamplerTrackingEvent::create($this->existingColumns('sampler_tracking_events', array_merge($row, [
                'sampler_tracking_session_id' => $session->id,
                'sampler_tracking_member_id' => $member->id,
                'triggered_by_member_id' => $member->id,
                'is_auto' => 0,
                'note' => 'Trial checkpoint 24 jam ID 601',
            ])));
        }
    }

    protected function writeClock(string $fakeNow): void
    {
        $dir = dirname($this->clockFile());
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($this->clockFile(), $fakeNow . PHP_EOL);
    }

    protected function clearClock(): void
    {
        if (is_file($this->clockFile())) {
            unlink($this->clockFile());
        }
        Carbon::setTestNow();
    }

    protected function clockFile(): string
    {
        return storage_path('app/sampler-tracking-now.txt');
    }

    protected function upsert($table, array $match, array $values)
    {
        $filtered = $this->existingColumns($table, $values);
        $query = DB::table($table);
        foreach ($match as $column => $value) {
            $query->where($column, $value);
        }
        $existing = $query->orderByDesc('id')->first();
        if ($existing) {
            unset($filtered['id'], $filtered['created_at'], $filtered['created_by']);
            DB::table($table)->where('id', $existing->id)->update($filtered);
            return $existing->id;
        }

        unset($filtered['id']);
        return DB::table($table)->insertGetId($filtered);
    }

    protected function existingColumns($table, array $values)
    {
        $columns = Schema::getColumnListing($table);
        $filtered = [];
        foreach ($values as $key => $value) {
            if ($key === 'id' || $value === null) {
                continue;
            }
            if (in_array($key, $columns, true)) {
                $filtered[$key] = $value;
            }
        }
        return $filtered;
    }
}
