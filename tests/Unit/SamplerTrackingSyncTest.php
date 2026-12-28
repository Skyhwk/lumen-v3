<?php

namespace Tests\Unit;

use App\Models\Jadwal;
use App\Models\PersiapanSampelHeader;
use App\Models\SamplerTrackingMember;
use App\Models\SamplerTrackingSession;
use App\Services\IoPeralatanTimService;
use App\Services\SamplerTrackingService;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

class SamplerTrackingSyncTest extends TestCase
{
    private $db;
    private $service;
    private $previousContainer;
    private $previousFacade;
    private $previousResolver;

    protected function setUp(): void
    {
        \App\Services\SamplerTrackingJourney::clearCache();
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('Run PHP with -d extension=pdo_sqlite for isolated tracking tests.');
        }
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $this->previousResolver = Jadwal::getConnectionResolver();
        $container = new Container();
        Container::setInstance($container);
        $container->instance('config', new Repository(['database.default' => 'mysql']));
        $this->db = new Manager($container);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'mysql');
        $this->db->getDatabaseManager()->setDefaultConnection('mysql');
        $this->db->bootEloquent();
        $connection = $this->db->getConnection('mysql');
        $connection->getPdo();
        // Production models qualify source tables with the database name.
        $connection->setDatabaseName('main');
        $container->instance('db', $this->db->getDatabaseManager());
        $container->bind('db.schema', function () use ($connection) { return $connection->getSchemaBuilder(); });
        $container->instance('validator', new Factory(new Translator(new ArrayLoader(), 'en'), $container));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        if (!class_exists('DB')) {
            class_alias(\Illuminate\Support\Facades\DB::class, 'DB');
        }
        $schema = $connection->getSchemaBuilder();
        $schema->create('jadwal', function (Blueprint $table) {
            $table->increments('id');
            foreach (['id_sampling', 'parsial', 'no_quotation', 'tanggal', 'jam_mulai', 'jam_selesai',
                'kendaraan', 'id_cabang', 'durasi', 'durasi_personal', 'driver', 'nama_perusahaan',
                'alamat', 'kategori', 'userid', 'sampler'] as $name) {
                $table->string($name)->nullable();
            }
            $table->boolean('is_active')->default(true);
        });
        $schema->create('sampling_plan', function (Blueprint $table) {
            $table->increments('id');
            $table->string('no_quotation');
            $table->string('google_maps_url')->nullable();
        });
        $schema->create('order_header', function (Blueprint $table) {
            $table->increments('id');
            $table->string('no_document');
            $table->string('no_order');
            $table->string('alamat_sampling')->nullable();
            $table->boolean('is_active')->default(true);
        });
        $schema->create('persiapan_sampel_header', function (Blueprint $table) {
            $table->increments('id');
            $table->string('no_quotation')->nullable();
            $table->string('tanggal_sampling')->nullable();
            $table->string('sampler_jadwal')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_emailed_bas')->default(false);
            $table->text('detail_bas_documents')->nullable();
            $table->timestamps();
        });
        require_once __DIR__ . '/../../database/migrations/2026_06_29_100000_create_sampler_tracking_tables.php';
        (new \CreateSamplerTrackingTables())->up();
        $schema->table('sampler_tracking_events', function (Blueprint $table) {
            $table->string('vehicle_plate', 150)->nullable();
        });
        $schema->table('sampler_tracking_sessions', function (Blueprint $table) {
            $table->longText('meta_history')->nullable();
        });
        require_once __DIR__ . '/../../database/migrations/2026_09_15_100000_create_sampler_tracking_troubles.php';
        (new \CreateSamplerTrackingTroubles())->up();
        require_once __DIR__ . '/../../database/migrations/2026_09_18_120000_add_unblock_detail_to_sampler_tracking_troubles.php';
        (new \AddUnblockDetailToSamplerTrackingTroubles())->up();
        require_once __DIR__ . '/../../database/migrations/2026_09_22_100000_add_session_to_sampler_tracking_troubles.php';
        (new \AddSessionToSamplerTrackingTroubles())->up();
        require_once __DIR__ . '/../../database/migrations/2026_09_23_100000_add_lampiran_to_sampler_tracking_troubles.php';
        (new \AddLampiranToSamplerTrackingTroubles())->up();
        require_once __DIR__ . '/../../database/migrations/2026_11_10_120000_create_sampler_tracking_activity_opens.php';
        (new \CreateSamplerTrackingActivityOpens())->up();
        $connection->table('sampling_plan')->insert(['id' => 1, 'no_quotation' => 'Q1']);
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-17 10:00:00', 'Asia/Jakarta'));
        $this->service = new SamplerTrackingService();
    }

    protected function tearDown(): void
    {
        \App\Services\SamplerTrackingJourney::clearCache();
        \Carbon\Carbon::setTestNow();
        if ($this->db) {
            $this->db->getDatabaseManager()->purge('mysql');
            if ($this->previousResolver) {
                Jadwal::setConnectionResolver($this->previousResolver);
            } else {
                Jadwal::unsetConnectionResolver();
            }
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->previousFacade);
            Container::setInstance($this->previousContainer);
        }
        parent::tearDown();
    }

    public function testDepartureVehiclesUseTeamThenBatchWithoutChangingScheduledTransport(): void
    {
        $db = $this->db->getConnection('mysql');
        $db->getSchemaBuilder()->create('io_peralatan_tim', function (Blueprint $table) {
            $table->increments('id');
            $table->date('tanggal');
            $table->string('petugas_key');
            $table->text('batch_ids');
            $table->string('kendaraan')->nullable();
            $table->boolean('is_active')->default(true);
        });
        $date = '2026-09-17';
        $first = $this->schedule(['driver' => 'Driver A']);
        $this->schedule(['driver' => 'Driver A', 'sampler' => 'B', 'userid' => 11]);
        $second = $this->schedule(['kendaraan' => 'B 2', 'sampler' => 'C', 'userid' => 12]);
        $this->schedule(['kendaraan' => 'B 3', 'sampler' => 'D', 'userid' => 13]);
        $this->schedule(['kendaraan' => null, 'sampler' => 'E', 'userid' => 14]);
        foreach ([['B, A', [], 'IO 1'], ['C, F', [$first->id, $second->id], 'IO 2'], ['D', [], '  ']] as [$team, $ids, $plate]) {
            $db->table('io_peralatan_tim')->insert([
                'tanggal' => $date, 'petugas_key' => IoPeralatanTimService::normalizePetugasKey($team),
                'batch_ids' => json_encode($ids), 'kendaraan' => $plate,
            ]);
        }
        $this->prepare($date);
        $sessions = $this->service->listByDate($date);
        $this->assertCount(4, $sessions);
        $byPlate = $sessions->keyBy('kendaraan');
        $db->enableQueryLog();
        $this->service->attachJourneyVehicles($sessions);
        $this->assertLessThanOrEqual(3, count($db->getQueryLog()));
        $db->disableQueryLog();
        $this->assertSame('IO 1', $byPlate['B 1']->kendaraan);
        $this->assertSame('IO 2', $byPlate['B 2']->kendaraan);
        $this->assertSame('B 3', $byPlate['B 3']->kendaraan);
        $this->assertNull($byPlate['']->kendaraan);
        $saved = $byPlate['B 1']->fresh();
        $this->assertSame('B 1', $saved->kendaraan);
        $this->assertSame('Driver A', $saved->driver);

        foreach (['departure', 'checkin'] as $event) {
            $ongoing = $this->service->listByDate($date, 10);
            $ongoing->first()->activeMembers->first()->setRelation('events', collect([(object) ['event_type' => $event]]));
            $this->service->attachJourneyVehicles($ongoing);
            $this->assertSame('IO 1', $ongoing->first()->kendaraan);
        }

        $db->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $saved->id,
            'sampler_tracking_member_id' => $saved->activeMembers->firstWhere('sampler_id', 10)->id,
            'event_type' => 'departure', 'event_at' => '2026-09-17 08:00:00', 'vehicle_plate' => 'B MANUAL',
        ]);
        $db->table('io_peralatan_tim')->update(['kendaraan' => 'IO BARU']);
        $ongoing = $this->service->listByDate($date, 10);
        $ongoing->each(fn ($session) => $session->setRelation('activeMembers', $session->activeMembers->where('sampler_id', 10)));
        $this->service->attachJourneyVehicles($ongoing);
        $this->assertSame('B MANUAL', $ongoing->first()->kendaraan);
        $this->assertSame('B 1', $saved->fresh()->kendaraan);
    }

    public function testReturnUsesDepartureFromPreviousDayAtAnotherStop(): void
    {
        [$first, $member] = $this->troubleAssignment('first', '2026-09-16');
        [$last, $person] = $this->troubleAssignment('last', '2026-09-17');
        $this->recordTroubleJourneyEvent($first, $member, 'departure', '2026-09-16 08:00:00');
        $this->db->getConnection('mysql')->table('sampler_tracking_events')->update(['vehicle_plate' => 'B 1234']);
        $this->recordTroubleJourneyEvent($last, $person, 'checkin', '2026-09-17 08:00:00');
        $this->recordTroubleJourneyEvent($last, $person, 'checkout', '2026-09-17 09:00:00');
        $sessions = $this->service->listByDate('2026-09-17', 10);
        $this->service->attachJourneyVehicles($sessions);
        $this->assertSame('B 1234', $sessions->firstWhere('id', $last->id)->kendaraan);
    }

    /** @dataProvider checkoutDurationChanges */
    public function testScheduleEditReopensLongerCheckoutEvenForOriginalActor(array $after, int $triggerIndex): void
    {
        $rows = [];
        foreach ($after as $index => $duration) {
            $rows[] = $this->schedule(['userid' => 10 + $index, 'sampler' => 'Sampler ' . $index, 'durasi' => 0]);
        }
        $session = $this->prepare('2026-09-17')->first();
        $members = $session->activeMembers()->orderBy('id')->get();
        $trigger = $members[$triggerIndex];
        $db = $this->db->getConnection('mysql');
        $proofs = [];
        foreach ($members as $member) {
            foreach (['departure', 'checkin', 'checkout', 'return'] as $offset => $type) {
                $id = $db->table('sampler_tracking_events')->insertGetId([
                    'sampler_tracking_session_id' => $session->id,
                    'sampler_tracking_member_id' => $member->id,
                    'triggered_by_member_id' => $trigger->id,
                    'movement_group' => 'CYCLE-1', 'event_type' => $type,
                    'event_at' => '2026-09-17 ' . (8 + $offset) . ':00:00',
                    'is_auto' => $member->id !== $trigger->id, 'photo' => 'proof.jpg', 'note' => 'Original proof',
                ]);
                $proofs[$member->id][$type] = $id;
            }
        }
        $before = $this->service->snapshotSchedules('Q1');
        foreach ($rows as $index => $row) {
            $row->durasi_personal = $after[$index];
            $row->save();
        }
        $this->service->syncScheduleEdit($before, 'Q1');
        foreach ($members as $index => $member) {
            $retained = $after[$index] === min($after);
            $this->assertSame($retained ? 1 : 0, $member->events()->where('event_type', 'checkout')->count());
            $this->assertSame($retained ? 1 : 0, $member->events()->where('event_type', 'return')->count());
            $this->assertSame(2, $member->events()->whereIn('event_type', ['departure', 'checkin'])->count());
        }
        $history = collect(json_decode($session->fresh()->meta_history, true));
        $audit = $history->firstWhere('type', 'checkout_schedule_evaluated');
        $this->assertCount(count($after), $audit['affected']);
        $this->assertCount(count(array_filter($after, function ($value) use ($after) { return $value > min($after); })) * 2, $audit['removed_events']);
        $this->assertSame('Tidak diketahui', $audit['actor']);
        foreach ($audit['removed_events'] as $event) {
            $this->assertSame('proof.jpg', $event['photo']);
            $this->assertSame('Original proof', $event['note']);
            $this->assertEquals($trigger->id, $event['triggered_by_member_id']);
        }
        // A new checkout and return after the evaluation must survive job retries and normal sync.
        foreach ($members as $index => $member) {
            if ($after[$index] === min($after)) continue;
            foreach (['checkout', 'return'] as $offset => $type) {
                $db->table('sampler_tracking_events')->insert([
                    'sampler_tracking_session_id' => $session->id, 'sampler_tracking_member_id' => $member->id,
                    'triggered_by_member_id' => $member->id, 'movement_group' => 'CYCLE-1',
                    'event_type' => $type, 'event_at' => '2026-09-18 ' . (10 + $offset) . ':00:00',
                ]);
            }
        }
        $ids = $db->table('sampler_tracking_events')->orderBy('id')->pluck('id')->all();
        $this->service->syncScheduleEdit($before, 'Q1');
        $this->service->syncQuotation('Q1');
        $this->assertSame($ids, $db->table('sampler_tracking_events')->orderBy('id')->pluck('id')->all());
        $this->assertCount(1, collect(json_decode($session->fresh()->meta_history, true))->where('type', 'checkout_schedule_evaluated'));
    }

    public function checkoutDurationChanges(): array
    {
        return [
            'actor extended' => [[2, 0], 0],
            'automatic member extended' => [[0, 2], 0],
            'three durations' => [[2, 3, 4], 2],
            'shortest tied' => [[2, 2, 4], 2],
        ];
    }

    public function testCheckoutReconciliationPreservesIndependentCheckoutAndOtherCycles(): void
    {
        [$session, $members, $before, $after] = $this->checkoutReconciliationFixture();
        $db = $this->db->getConnection('mysql');
        // A later checkout by the extended member is independent of the original team action.
        $db->table('sampler_tracking_events')->where('sampler_tracking_member_id', $members[0]->id)
            ->where('event_type', 'checkout')->update(['event_at' => '2026-09-18 10:00:00']);
        $ids = $db->table('sampler_tracking_events')->orderBy('id')->pluck('id')->all();
        (new \App\Services\SamplerTrackingCheckoutReconciliation())->reconcile($session, $before, $after);
        $this->assertSame($ids, $db->table('sampler_tracking_events')->orderBy('id')->pluck('id')->all());
        $this->assertEmpty(collect(json_decode($session->fresh()->meta_history, true))->last()['removed_events']);
    }

    public function testCheckoutReconciliationDoesNotTouchDifferentMovementGroups(): void
    {
        [$session, $members, $before, $after] = $this->checkoutReconciliationFixture();
        $db = $this->db->getConnection('mysql');
        $db->table('sampler_tracking_events')->where('sampler_tracking_member_id', $members[1]->id)
            ->update(['movement_group' => 'OTHER-CYCLE']);
        (new \App\Services\SamplerTrackingCheckoutReconciliation())->reconcile($session, $before, $after);
        $this->assertSame(4, $db->table('sampler_tracking_events')->count());
    }

    public function testCheckoutReconciliationDoesNotReopenReturnAfterNewDeparture(): void
    {
        [$session, $members, $before, $after] = $this->checkoutReconciliationFixture();
        $db = $this->db->getConnection('mysql');
        $db->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $session->id, 'sampler_tracking_member_id' => $members[0]->id,
            'triggered_by_member_id' => $members[0]->id, 'event_type' => 'departure',
            'movement_group' => 'CYCLE-1', 'event_at' => '2026-09-17 10:30:00',
        ]);
        (new \App\Services\SamplerTrackingCheckoutReconciliation())->reconcile($session, $before, $after);
        $this->assertSame(0, $members[0]->events()->where('event_type', 'checkout')->count());
        $this->assertSame(1, $members[0]->events()->where('event_type', 'return')->count());
        $this->assertSame(1, $members[1]->events()->where('event_type', 'checkout')->count());
    }

    public function testCheckoutReconciliationRollsBackAuditIfEventDeletionFails(): void
    {
        [$session, $members, $before, $after] = $this->checkoutReconciliationFixture();
        $db = $this->db->getConnection('mysql');
        $originalHistory = $session->fresh()->meta_history;
        $db->unprepared("CREATE TRIGGER reject_event_delete BEFORE DELETE ON sampler_tracking_events BEGIN SELECT RAISE(ABORT, 'test delete failure'); END");
        try {
            (new \App\Services\SamplerTrackingCheckoutReconciliation())->reconcile($session, $before, $after);
            $this->fail('Deletion must fail in this fixture.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('test delete failure', $exception->getMessage());
        }
        $this->assertSame(4, $db->table('sampler_tracking_events')->count());
        $this->assertSame($originalHistory, $session->fresh()->meta_history);
    }

    public function testCheckoutReconciliationDoesNothingWithoutDurationChange(): void
    {
        [$session, $members, $before, $after] = $this->checkoutReconciliationFixture();
        $originalHistory = $session->fresh()->meta_history;
        (new \App\Services\SamplerTrackingCheckoutReconciliation())->reconcile($session, $after, $after);
        $this->assertSame($originalHistory, $session->fresh()->meta_history);
        $this->assertSame(4, $this->db->getConnection('mysql')->table('sampler_tracking_events')->count());
    }

    public function testExtendedActorCanCheckoutAgainThroughNormalEventValidation(): void
    {
        $this->schedule(['durasi' => 0, 'sampler' => 'Extended actor']);
        $this->schedule(['userid' => 20, 'durasi' => 0, 'sampler' => 'Goni']);
        $session = $this->prepare('2026-09-17')->first();
        $actor = $session->activeMembers()->orderBy('id')->firstOrFail();
        $goni = $session->activeMembers()->where('sampler_id', 20)->firstOrFail();
        $this->db->getConnection('mysql')->table('persiapan_sampel_header')->update(['is_emailed_bas' => 1]);
        foreach (['departure', 'checkin', 'checkout', 'return'] as $type) {
            $this->service->storeEvent(['member_id' => $actor->id, 'event_type' => $type]);
        }
        $originalGoniIds = $goni->events()->orderBy('id')->pluck('id')->all();
        $before = $this->service->snapshotSchedules('Q1');
        $this->db->getConnection('mysql')->table('jadwal')->where('userid', 10)->update(['durasi_personal' => 2]);
        $this->service->syncScheduleEdit($before, 'Q1');
        $this->assertSame(0, $actor->events()->where('event_type', 'checkout')->count());
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-18 10:00:00', 'Asia/Jakarta'));
        $this->service->storeEvent(['member_id' => $actor->id, 'event_type' => 'checkout']);
        $this->service->storeEvent(['member_id' => $actor->id, 'event_type' => 'return']);
        $this->assertSame(1, $actor->events()->where('event_type', 'checkout')->count());
        $this->assertSame(1, $actor->events()->where('event_type', 'return')->count());
        $this->assertSame($originalGoniIds, $goni->events()->orderBy('id')->pluck('id')->all());
    }

    private function checkoutReconciliationFixture(): array
    {
        $row = $this->schedule(['durasi' => 0, 'sampler' => 'Extended actor']);
        $this->schedule(['userid' => 20, 'durasi' => 0, 'sampler' => 'Goni']);
        $session = $this->prepare('2026-09-17')->first();
        $members = $session->activeMembers()->orderBy('id')->get();
        foreach ($members as $member) {
            foreach (['checkout', 'return'] as $index => $type) {
                $this->db->getConnection('mysql')->table('sampler_tracking_events')->insert([
                    'sampler_tracking_session_id' => $session->id, 'sampler_tracking_member_id' => $member->id,
                    'triggered_by_member_id' => $members[0]->id, 'is_auto' => $member->id !== $members[0]->id,
                    'movement_group' => 'CYCLE-1', 'event_type' => $type,
                    'event_at' => '2026-09-17 ' . (10 + $index) . ':00:00',
                ]);
            }
        }
        $before = $this->service->snapshotSchedules('Q1');
        $row->durasi_personal = 2;
        $row->save();
        $members[0]->effective_duration = 2;
        $members[0]->save();
        return [$session, $members, $before, $this->service->snapshotSchedules('Q1')];
    }

    public function testCheckoutRequiresEmailedBasEvenWhenDraftExists(): void
    {
        $this->schedule();
        $session = $this->prepare('2026-09-17')->first();
        $member = $session->activeMembers()->firstOrFail();
        $connection = $this->db->getConnection('mysql');
        $connection->table('persiapan_sampel_header')->where('no_quotation', 'Q1')->update([
            'detail_bas_documents' => '[{"filename":"draft.pdf"}]',
            'is_emailed_bas' => 0,
        ]);
        $this->assertNotNull($this->service->checkoutBasWarning($member->id));
        $connection->table('persiapan_sampel_header')->update(['is_emailed_bas' => 1]);
        $this->assertNull($this->service->checkoutBasWarning($member->id));
    }

    public function testCheckoutIsRejectedUntilBasEmailIsSentEvenWhenForced(): void
    {
        $this->schedule();
        $session = $this->prepare('2026-09-17')->first();
        $member = $session->activeMembers()->firstOrFail();
        $connection = $this->db->getConnection('mysql');
        $connection->table('persiapan_sampel_header')->where('no_quotation', 'Q1')->update([
            'is_emailed_bas' => 0,
        ]);

        $this->service->storeEvent(['member_id' => $member->id, 'event_type' => 'departure']);
        $this->service->storeEvent(['member_id' => $member->id, 'event_type' => 'checkin']);
        try {
            $this->service->storeEvent([
                'member_id' => $member->id,
                'event_type' => 'checkout',
                'force_bas_checkout' => true,
            ]);
            $this->fail('Checkout must require emailed BAS.');
        } catch (ValidationException $exception) {
            $this->assertSame('Anda tidak dapat checkout dikarenakan BAS belum disubmit.', $exception->errors()['event_type'][0]);
        }
        $this->assertSame(0, $member->events()->where('event_type', 'checkout')->count());

        $connection->table('persiapan_sampel_header')->update(['is_emailed_bas' => 1]);
        $this->service->storeEvent(['member_id' => $member->id, 'event_type' => 'checkout']);
        $this->assertSame(1, $member->events()->where('event_type', 'checkout')->count());
    }

    public function testCheckoutBasWarningBypassedWhenTeammateHasLongerDuration(): void
    {
        // Sampler A: sesaat (durasi 0)
        $this->schedule(['userid' => 10, 'sampler' => 'Asep', 'durasi' => 0]);
        // Sampler B: 1x24 Jam (durasi 2)
        $this->schedule(['userid' => 20, 'sampler' => 'Budi', 'durasi' => 2]);

        $session = $this->prepare('2026-09-17')->first();
        $memberA = $session->activeMembers()->where('sampler_name', 'Asep')->firstOrFail();
        $memberB = $session->activeMembers()->where('sampler_name', 'Budi')->firstOrFail();

        $connection = $this->db->getConnection('mysql');
        $connection->table('persiapan_sampel_header')->where('no_quotation', 'Q1')->update([
            'is_emailed_bas' => 0,
        ]);

        // Sampler A (sesaat) harus di-bypass karena rekan timnya (Budi) memiliki durasi 24 jam (> 0)
        $this->assertNull($this->service->checkoutBasWarning($memberA->id));

        // Sampler B (24 jam) tetap wajib BAS karena durasinya yang terpanjang
        $warningB = $this->service->checkoutBasWarning($memberB->id);
        $this->assertNotNull($warningB);
        $this->assertSame('Anda tidak dapat checkout dikarenakan BAS belum disubmit.', $warningB['message']);

        // Sampler A dapat melakukan checkout tanpa error
        $this->service->storeEvent(['member_id' => $memberA->id, 'event_type' => 'departure']);
        $this->service->storeEvent(['member_id' => $memberA->id, 'event_type' => 'checkin']);
        $this->service->storeEvent(['member_id' => $memberA->id, 'event_type' => 'checkout']);
        $this->assertSame(1, $memberA->events()->where('event_type', 'checkout')->count());

        // Sampler B tetap ditolak checkout sebelum BAS di-email (departure & checkin sudah di-inherit dari tim)
        try {
            $this->service->storeEvent(['member_id' => $memberB->id, 'event_type' => 'checkout']);
            $this->fail('Checkout must require emailed BAS for the 24-hour teammate.');
        } catch (ValidationException $exception) {
            $this->assertSame('Anda tidak dapat checkout dikarenakan BAS belum disubmit.', $exception->errors()['event_type'][0]);
        }
        $this->assertSame(0, $memberB->events()->where('event_type', 'checkout')->count());

        // Setelah BAS di-email, Sampler B dapat checkout
        $connection->table('persiapan_sampel_header')->where('no_quotation', 'Q1')->update(['is_emailed_bas' => 1]);
        $this->service->storeEvent(['member_id' => $memberB->id, 'event_type' => 'checkout']);
        $this->assertSame(1, $memberB->events()->where('event_type', 'checkout')->count());
    }

    public function testCheckoutBasWarningEnforcedWhenAllTeammatesHaveSameDuration(): void
    {
        $this->schedule(['userid' => 10, 'sampler' => 'Asep', 'durasi' => 0]);
        $this->schedule(['userid' => 20, 'sampler' => 'Budi', 'durasi' => 0]);

        $session = $this->prepare('2026-09-17')->first();
        $memberA = $session->activeMembers()->where('sampler_name', 'Asep')->firstOrFail();
        $memberB = $session->activeMembers()->where('sampler_name', 'Budi')->firstOrFail();

        $connection = $this->db->getConnection('mysql');
        $connection->table('persiapan_sampel_header')->where('no_quotation', 'Q1')->update([
            'is_emailed_bas' => 0,
        ]);

        // Keduanya tetap wajib validasi BAS karena durasinya sama-sama sesaat
        $this->assertNotNull($this->service->checkoutBasWarning($memberA->id));
        $this->assertNotNull($this->service->checkoutBasWarning($memberB->id));
    }

    public function testCheckoutBasWarningBypassedWhenSeparateSessionsForSameCompanyHave24Jam(): void
    {
        $connection = $this->db->getConnection('mysql');
        $session24h = SamplerTrackingSession::create([
            'team_key' => 'shk-24h',
            'tanggal_sampling' => '2026-09-17',
            'nama_perusahaan' => 'SHK KEVA INDONESIA, PT',
            'no_order' => 'IPSD012602',
            'durasi' => '1 x 24 Jam',
            'is_active' => true,
        ]);
        $member24h = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $session24h->id,
            'sampler_id' => 101,
            'sampler_name' => 'Ali Fahmi Amrullah',
            'durasi' => '1 x 24 Jam',
            'is_active' => true,
        ]);

        $sessionSesaat = SamplerTrackingSession::create([
            'team_key' => 'shk-sesaat',
            'tanggal_sampling' => '2026-09-17',
            'nama_perusahaan' => 'SHK KEVA INDONESIA, PT',
            'no_order' => 'IPSD012602',
            'durasi' => 'Sesaat',
            'is_active' => true,
        ]);
        $memberSesaat = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $sessionSesaat->id,
            'sampler_id' => 102,
            'sampler_name' => 'Marcellius Raka Hardi Aditya',
            'durasi' => 'Sesaat',
            'is_active' => true,
        ]);

        if (!$connection->getSchemaBuilder()->hasColumn('persiapan_sampel_header', 'no_order')) {
            $connection->getSchemaBuilder()->table('persiapan_sampel_header', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->string('no_order')->nullable();
            });
        }

        $connection->table('persiapan_sampel_header')->insert([
            'no_order' => 'IPSD012602',
            'no_quotation' => 'Q-SHK',
            'tanggal_sampling' => '2026-09-17',
            'is_active' => true,
            'is_emailed_bas' => 0,
        ]);

        // Marcellius (Sesaat) di PT SHK KEVA INDONESIA di-bypass dari validasi BAS
        $this->assertNull($this->service->checkoutBasWarning($memberSesaat->id));

        // Ali Fahmi (1 x 24 Jam) tetap wajib validasi BAS
        $warning24h = $this->service->checkoutBasWarning($member24h->id);
        $this->assertNotNull($warning24h);
        $this->assertSame('Anda tidak dapat checkout dikarenakan BAS belum disubmit.', $warning24h['message']);
    }

    public function testRouteCannotChangeAfterDeparture(): void
    {
        $today = \Carbon\Carbon::now('Asia/Jakarta')->toDateString();
        $this->schedule(['tanggal' => $today]);
        $session = $this->prepare($today)->first();
        $member = $session->activeMembers()->firstOrFail();
        $connection = $this->db->getConnection('mysql');
        $connection->getSchemaBuilder()->create('sampler_tracking_route_overrides', function (Blueprint $table) {
            $table->increments('id');
            $table->string('tanggal_sampling');
            $table->string('sampler_key');
            $table->integer('sampler_tracking_session_id');
            $table->integer('route_order');
            $table->boolean('is_active')->default(true);
        });
        $connection->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $session->id,
            'sampler_tracking_member_id' => $member->id,
            'event_type' => 'departure', 'event_at' => $today . ' 08:00:00',
        ]);
        $this->expectException(ValidationException::class);
        $this->service->updateRouteOrder([
            'sampler_id' => 10, 'sampler_name' => 'A', 'reason' => 'Change route',
            'items' => [['session_id' => $session->id, 'route_order' => 1]],
        ], 'A');
    }

    public function testTroubleCollectionCatchesMissedDeadlinesWithinImplementationWindow(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-25 10:00:00', 'Asia/Jakarta'));
        $connection = $this->db->getConnection('mysql');
        // Previous implementation date, missed one-day deadline, due multi-day,
        // ongoing multi-day, completed activity, and another sampler.
        $cases = [
            ['2026-09-20', 3, 10, false],
            ['2026-09-21', 1, 10, false],
            ['2026-09-22', 3, 10, false],
            ['2026-09-23', 3, 10, false],
            ['2026-09-24', 1, 10, true],
            ['2026-09-21', 1, 20, false],
        ];
        foreach ($cases as $index => [$date, $duration, $samplerId, $complete]) {
            $session = SamplerTrackingSession::create([
                'team_key' => 'collect-' . $index, 'tanggal_sampling' => $date, 'is_active' => true,
                'no_quotation' => 'Q-COLLECT-' . $index,
            ]);
            $member = SamplerTrackingMember::create([
                'sampler_tracking_session_id' => $session->id, 'sampler_id' => $samplerId,
                'effective_duration' => $duration, 'is_active' => true,
            ]);
            if ($complete) {
                foreach (['departure', 'checkin', 'checkout', 'return'] as $type) {
                    $connection->table('sampler_tracking_events')->insert([
                        'sampler_tracking_session_id' => $session->id,
                        'sampler_tracking_member_id' => $member->id,
                        'event_type' => $type, 'event_at' => $date . ' 10:00:00',
                    ]);
                }
            }
        }
        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame(0, $service->collect('2026-09-20', [10]));
        $this->assertSame(2, $service->collect('2026-09-24', [10]));
        $this->assertSame(['2026-09-21', '2026-09-22'], $connection->table('sampler_tracking_troubles')
            ->orderBy('activity_date')->pluck('activity_date')->all());
        $this->assertSame(0, $service->collect('2026-09-24', [10]));
        $this->assertSame(2, $connection->table('sampler_tracking_troubles')->count());
    }

    public function testCutiDoesNotCreateTroubleAndExistingLeaveOnlyBlockIsCleared(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        $connection = $this->db->getConnection('mysql');
        foreach (['CUTI', ' cuti ', 'CuTi'] as $index => $name) {
            $session = SamplerTrackingSession::create([
                'team_key' => 'leave-' . $index, 'tanggal_sampling' => '2026-09-21',
                'nama_perusahaan' => $name, 'is_active' => true,
            ]);
            SamplerTrackingMember::create([
                'sampler_tracking_session_id' => $session->id, 'sampler_id' => 10 + $index,
                'effective_duration' => 1, 'is_active' => true,
            ]);
        }
        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame(0, $service->collect('2026-09-22'));
        $connection->table('sampler_tracking_troubles')->insert([
            'sampler_id' => 10, 'activity_date' => '2026-09-21', 'is_clear' => 0,
            'tracking_session_id' => SamplerTrackingSession::where('team_key', 'leave-0')->value('id'),
        ]);
        $this->assertCount(0, $service->unresolved(10));
        $this->assertEquals(1, $connection->table('sampler_tracking_troubles')->where('sampler_id', 10)->value('is_clear'));
        $service->assertAllowed(10, '2026-09-23');
    }

    public function testCutiDoesNotHideOrPostponeRealUnfinishedWork(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        foreach ([['CUTI', 10], ['Client', 1]] as $index => [$name, $duration]) {
            $session = SamplerTrackingSession::create([
                'team_key' => 'mixed-leave-' . $index, 'tanggal_sampling' => '2026-09-21',
                'nama_perusahaan' => $name, 'is_active' => true,
                'no_quotation' => $name === 'Client' ? 'Q-MIXED-CLIENT' : null,
            ]);
            SamplerTrackingMember::create([
                'sampler_tracking_session_id' => $session->id, 'sampler_id' => 10,
                'effective_duration' => $duration, 'is_active' => true,
            ]);
        }
        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame(1, $service->collect('2026-09-22', [10]));
        $this->assertCount(1, $service->unresolved(10));
    }

    private function troubleAssignment($key, $date = '2026-09-21', $duration = 1)
    {
        $session = SamplerTrackingSession::create([
            'team_key' => $key, 'tanggal_sampling' => $date, 'nama_perusahaan' => 'Client ' . $key,
            'no_quotation' => 'Q-' . $key, 'is_active' => true,
        ]);
        $member = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $session->id, 'sampler_id' => 10,
            'sampler_name' => 'Asep', 'effective_duration' => $duration, 'is_active' => true,
        ]);
        return [$session, $member];
    }

    public function testTroubleCollectionUsesFifteenDatesWithoutDroppingExistingOlderTrouble(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-10-29 10:00:00', 'Asia/Jakarta'));
        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame('2026-10-14', $service::startDate());
        $this->assertSame('2026-12-27', $service::startDate('2027-01-10'));
        [$old] = $this->troubleAssignment('old-unresolved', '2026-09-21');
        $this->db->getConnection('mysql')->table('sampler_tracking_troubles')->insert([
            'sampler_id' => 10, 'tracking_session_id' => $old->id,
            'activity_date' => '2026-09-21', 'is_active' => 1, 'is_clear' => 0,
        ]);
        $this->troubleAssignment('outside-window', '2026-10-13');
        $this->troubleAssignment('first-in-window', '2026-10-14');
        $this->troubleAssignment('last-in-window', '2026-10-28');
        $this->troubleAssignment('today-excluded', '2026-10-29');
        $this->assertSame(2, $service->collect(null, [10]));
        $dates = $this->db->getConnection('mysql')->table('sampler_tracking_troubles')
            ->orderBy('activity_date')->pluck('activity_date')->all();
        $this->assertSame(['2026-09-21', '2026-10-14', '2026-10-28'], $dates);
        $this->assertTrue($service->unresolved(10)->contains('tracking_session_id', $old->id));
    }

    private function recordTroubleJourneyEvent($session, $member, $type, $at): void
    {
        $this->db->getConnection('mysql')->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $session->id, 'sampler_tracking_member_id' => $member->id,
            'event_type' => $type, 'event_at' => $at,
        ]);
    }

    public function testContinuousJourneyExtendsReturnDeadlineAcrossDifferentOrders(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-10-30 08:00:00', 'Asia/Jakarta'));
        [$first, $person] = $this->troubleAssignment('first-order', '2026-10-28', 2);
        [$next, $nextPerson] = $this->troubleAssignment('different-order', '2026-10-29', 2);
        foreach ([['departure', '2026-10-28 06:18:12'], ['checkin', '2026-10-28 08:19:01'], ['checkout', '2026-10-29 08:52:08']] as [$type, $at]) {
            $this->recordTroubleJourneyEvent($first, $person, $type, $at);
        }
        $this->recordTroubleJourneyEvent($next, $nextPerson, 'checkin', '2026-10-29 09:29:05');
        $progress = $this->troubleProgress($first);
        $this->assertSame('2026-10-30', $progress['due_date']);
        $this->assertFalse($progress['complete']);
        $this->assertTrue($progress['stops_complete']);
        $this->assertSame($next->id, $progress['journey_extension']['assignments'][0]['session_id']);
        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame(0, $service->collect('2026-10-29', [10]));
        $this->assertSame(0, $service->collect('2026-10-29', [10]));
        $logs = collect(json_decode($first->fresh()->meta_history, true))->where('type', 'journey_deadline_extended');
        $this->assertCount(1, $logs);
        // Existing false trouble is ignored while the extended deadline has not passed.
        $this->db->getConnection('mysql')->table('sampler_tracking_troubles')->insert([
            'sampler_id' => 10, 'tracking_session_id' => $first->id, 'activity_date' => '2026-10-28', 'is_active' => 1, 'is_clear' => 0,
        ]);
        $this->assertCount(0, $service->unresolved(10));
        $service->assertAllowed(10, '2026-10-29', $next->id);
        // A final return on the continuing assignment completes the first order's journey too.
        $this->recordTroubleJourneyEvent($next, $nextPerson, 'checkout', '2026-10-30 07:00:00');
        $this->recordTroubleJourneyEvent($next, $nextPerson, 'return', '2026-10-30 07:30:00');
        $this->assertTrue($this->troubleProgress($first)['complete']);
        $this->assertTrue($this->troubleProgress($next)['complete']);
    }

    /** @dataProvider continuationBoundaries */
    public function testContinuousJourneyCannotUseUnrelatedOrLateWork(string $boundary): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-10-31 08:00:00', 'Asia/Jakarta'));
        [$first, $person] = $this->troubleAssignment('original-order', '2026-10-28', 2);
        [$next, $nextPerson] = $this->troubleAssignment('next-order', '2026-10-29', 2);
        foreach ([['departure', '2026-10-28 06:00:00'], ['checkin', '2026-10-28 08:00:00'], ['checkout', '2026-10-29 07:00:00']] as [$type, $at]) {
            $this->recordTroubleJourneyEvent($first, $person, $type, $at);
        }
        if (in_array($boundary, ['return', 'departure'], true)) {
            $this->recordTroubleJourneyEvent($first, $person, $boundary, '2026-10-29 08:00:00');
        }
        if ($boundary === 'other_sampler') { $nextPerson->sampler_id = 20; $nextPerson->save(); }
        if ($boundary === 'inactive') { $next->is_active = false; $next->save(); }
        if ($boundary !== 'schedule_only') {
            $this->recordTroubleJourneyEvent($next, $nextPerson, 'checkin', $boundary === 'late' ? '2026-10-30 09:00:00' : '2026-10-29 09:00:00');
        }
        $progress = $this->troubleProgress($first);
        $this->assertSame('2026-10-29', $progress['due_date']);
        $this->assertNull($progress['journey_extension']);
    }

    public function continuationBoundaries(): array
    {
        return array_map(function ($value) { return [$value]; }, ['return', 'departure', 'late', 'other_sampler', 'inactive', 'schedule_only']);
    }

    public function testContinuousJourneyDoesNotHideMissingCheckoutAndEventuallyBecomesDue(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-10-31 08:00:00', 'Asia/Jakarta'));
        [$first, $person] = $this->troubleAssignment('missing-first-checkout', '2026-10-28', 2);
        [$next, $nextPerson] = $this->troubleAssignment('continuing-work', '2026-10-29', 2);
        $this->recordTroubleJourneyEvent($first, $person, 'departure', '2026-10-28 06:00:00');
        $this->recordTroubleJourneyEvent($first, $person, 'checkin', '2026-10-28 08:00:00');
        $this->recordTroubleJourneyEvent($next, $nextPerson, 'checkin', '2026-10-29 09:00:00');
        $this->assertSame('2026-10-29', $this->troubleProgress($first)['due_date']);
        $this->assertFalse($this->troubleProgress($first)['stops_complete']);
        $this->recordTroubleJourneyEvent($first, $person, 'checkout', '2026-10-29 08:00:00');
        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame(0, $service->collect('2026-10-29', [10]));
        $this->assertSame(2, $service->collect('2026-10-30', [10]));
    }

    public function testContinuousJourneySupportsChainedExtensionsAndHistoricalCutoff(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-10-31 08:00:00', 'Asia/Jakarta'));
        [$first, $person] = $this->troubleAssignment('chain-first', '2026-10-28', 2);
        foreach ([['departure', '2026-10-28 06:00:00'], ['checkin', '2026-10-28 08:00:00'], ['checkout', '2026-10-29 07:00:00']] as [$type, $at]) {
            $this->recordTroubleJourneyEvent($first, $person, $type, $at);
        }
        foreach (['2026-10-29', '2026-10-30'] as $date) {
            [$next, $nextPerson] = $this->troubleAssignment('chain-' . $date, $date, 2);
            $this->recordTroubleJourneyEvent($next, $nextPerson, 'checkin', $date . ' 09:00:00');
        }
        $this->assertSame('2026-10-31', $this->troubleProgress($first)['due_date']);
        $method = new \ReflectionMethod(\App\Services\SamplerTrackingTroubleService::class, 'progress');
        $method->setAccessible(true);
        $historical = $method->invoke(new \App\Services\SamplerTrackingTroubleService(), 10, '2026-10-28', $first->id, '2026-10-29 23:59:59');
        $this->assertSame('2026-10-30', $historical['due_date']);
        $this->assertCount(1, $historical['journey_extension']['assignments']);
    }

    private function troubleProgress($session): array
    {
        $service = new \App\Services\SamplerTrackingTroubleService();
        // Each assessment simulates a fresh request after fixture events may have changed.
        $service->clearCaches();
        $method = new \ReflectionMethod($service, 'progress');
        $method->setAccessible(true);
        return $method->invoke($service, 10, $session->tanggal_sampling, $session->id);
    }

    public function testTroubleJourneyAcceptsReturnOnNextDatesSessionAndClearsFalseTrouble(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-10-29 10:00:00', 'Asia/Jakarta'));
        [$night, $person] = $this->troubleAssignment('night-journey', '2026-10-20', 2);
        [$day, $nextPerson] = $this->troubleAssignment('next-day-stop', '2026-10-21', 0);
        foreach ([['departure', '2026-10-20 06:00:00'], ['checkin', '2026-10-20 08:00:00'], ['checkout', '2026-10-21 05:00:00']] as [$type, $at]) {
            $this->recordTroubleJourneyEvent($night, $person, $type, $at);
        }
        foreach ([['checkin', '2026-10-21 08:00:00'], ['checkout', '2026-10-21 12:00:00'], ['return', '2026-10-21 13:00:00']] as [$type, $at]) {
            $this->recordTroubleJourneyEvent($day, $nextPerson, $type, $at);
        }
        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertTrue($this->troubleProgress($night)['complete']);
        $this->assertTrue($this->troubleProgress($day)['complete']);
        $this->assertSame(0, $service->collect(null, [10]));
        $this->db->getConnection('mysql')->table('sampler_tracking_troubles')->insert([
            'sampler_id' => 10, 'tracking_session_id' => $night->id,
            'activity_date' => '2026-10-20', 'is_active' => 1, 'is_clear' => 0,
        ]);
        $this->assertCount(0, $service->unresolved(10));
        $this->assertEquals(1, $this->db->getConnection('mysql')->table('sampler_tracking_troubles')->value('is_clear'));
    }

    public function testTroubleJourneyIgnoresLateReturnFromOlderAssignment(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-10-29 10:00:00', 'Asia/Jakarta'));
        [$old, $oldPerson] = $this->troubleAssignment('late-old-return', '2026-10-19');
        [$morning, $morningPerson] = $this->troubleAssignment('current-departure', '2026-10-20');
        [$stop, $person] = $this->troubleAssignment('current-afternoon', '2026-10-20');
        $this->recordTroubleJourneyEvent($morning, $morningPerson, 'departure', '2026-10-20 06:00:00');
        $this->recordTroubleJourneyEvent($old, $oldPerson, 'return', '2026-10-20 12:00:00');
        foreach ([['checkin', '2026-10-20 13:00:00'], ['checkout', '2026-10-20 15:00:00'], ['return', '2026-10-20 16:00:00']] as [$type, $at]) {
            $this->recordTroubleJourneyEvent($stop, $person, $type, $at);
        }
        $this->assertTrue($this->troubleProgress($stop)['complete']);
        // Removing the real journey's return must not let the older return complete this stop.
        $this->db->getConnection('mysql')->table('sampler_tracking_events')
            ->where('sampler_tracking_member_id', $person->id)->where('event_type', 'return')->delete();
        $this->assertFalse($this->troubleProgress($stop)['complete']);
    }

    public function testTroubleJourneyDoesNotBorrowReturnAfterANewDeparture(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-10-29 10:00:00', 'Asia/Jakarta'));
        [$old, $person] = $this->troubleAssignment('unreturned-night', '2026-10-20', 2);
        [$new, $nextPerson] = $this->troubleAssignment('new-journey', '2026-10-21');
        foreach ([['departure', '2026-10-20 06:00:00'], ['checkin', '2026-10-20 08:00:00'], ['checkout', '2026-10-21 05:00:00']] as [$type, $at]) {
            $this->recordTroubleJourneyEvent($old, $person, $type, $at);
        }
        $this->recordTroubleJourneyEvent($new, $nextPerson, 'departure', '2026-10-21 06:00:00');
        $this->recordTroubleJourneyEvent($new, $nextPerson, 'return', '2026-10-21 15:00:00');
        $this->assertFalse($this->troubleProgress($old)['complete']);
    }

    public function testOwnReturnIsNotSplitByCopiedDepartureOnAnotherSameDaySession(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-11-05 08:00:00', 'Asia/Jakarta'));
        [$eritta, $morning] = $this->troubleAssignment('eritta-pharma', '2026-11-04', 0);
        [$menara, $afternoon] = $this->troubleAssignment('menara-kadin', '2026-11-04', 0);
        foreach ([
            ['departure', '2026-11-04 05:53:04'],
            ['checkin', '2026-11-04 08:29:57'],
            ['checkout', '2026-11-04 09:12:56'],
            ['return', '2026-11-04 11:14:27'],
        ] as [$type, $at]) {
            $this->recordTroubleJourneyEvent($eritta, $morning, $type, $at);
        }
        foreach ([
            ['departure', '2026-11-04 06:01:17'],
            ['checkin', '2026-11-04 07:52:45'],
            ['checkout', '2026-11-04 16:13:43'],
            ['return', '2026-11-04 18:20:39'],
        ] as [$type, $at]) {
            $this->recordTroubleJourneyEvent($menara, $afternoon, $type, $at);
        }

        $this->assertTrue($this->troubleProgress($eritta)['complete']);
        $this->assertTrue($this->troubleProgress($menara)['complete']);

        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame(0, $service->collect('2026-11-04', [10]));
        $this->db->getConnection('mysql')->table('sampler_tracking_troubles')->insert([
            'sampler_id' => 10, 'tracking_session_id' => $eritta->id,
            'activity_date' => '2026-11-04', 'is_active' => 1, 'is_clear' => 0,
        ]);
        $this->assertCount(0, $service->unresolved(10));
        $this->assertEquals(1, $this->db->getConnection('mysql')->table('sampler_tracking_troubles')->value('is_clear'));
    }

    public function testTroubleJourneyStillRequiresCheckoutAndReturnAfterCheckout(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-10-29 10:00:00', 'Asia/Jakarta'));
        [$stop, $person] = $this->troubleAssignment('missing-checkout-journey', '2026-10-20');
        foreach ([['departure', '2026-10-20 06:00:00'], ['checkin', '2026-10-20 08:00:00'], ['return', '2026-10-20 12:00:00']] as [$type, $at]) {
            $this->recordTroubleJourneyEvent($stop, $person, $type, $at);
        }
        $this->assertFalse($this->troubleProgress($stop)['complete']);
        $this->recordTroubleJourneyEvent($stop, $person, 'checkout', '2026-10-20 13:00:00');
        $this->assertFalse($this->troubleProgress($stop)['complete']);
    }

    private function finishTroubleAssignment($session, $member)
    {
        foreach (['departure', 'checkin', 'checkout', 'return'] as $type) {
            $this->db->getConnection('mysql')->table('sampler_tracking_events')->insert([
                'sampler_tracking_session_id' => $session->id,
                'sampler_tracking_member_id' => $member->id,
                'event_type' => $type, 'event_at' => '2026-09-21 10:00:00',
            ]);
        }
    }

    public function testMissingReturnFixRecordsNoteWithoutPhotoAndRejectsDuplicate(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        [$session, $member] = $this->troubleAssignment('missing-return');
        $this->db->getConnection('mysql')->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $session->id,
            'sampler_tracking_member_id' => $member->id,
            'event_type' => 'checkout',
            'event_at' => '2026-09-21 10:00:00',
        ]);

        $event = $this->service->createMissingReturn(
            $session->id, 10, '2026-09-21 11:00:00', 'Lupa menekan Pulang', 601, 'Programmer'
        );
        $this->assertSame('return', $event->event_type);
        $this->assertNull($event->photo);
        $this->assertStringContainsString('Lupa menekan Pulang', $event->note);
        $this->assertStringContainsString('ID 601', $event->note);
        $this->assertSame(1, $member->events()->where('event_type', 'return')->count());

        $this->expectException(ValidationException::class);
        $this->service->createMissingReturn(
            $session->id, 10, '2026-09-21 11:00:00', 'Duplikat', 601, 'Programmer'
        );
    }

    public function testMissingReturnFixRejectsTimeBeforeCheckout(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        [$session, $member] = $this->troubleAssignment('early-return');
        $this->db->getConnection('mysql')->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $session->id,
            'sampler_tracking_member_id' => $member->id,
            'event_type' => 'checkout',
            'event_at' => '2026-09-21 10:00:00',
        ]);

        try {
            $this->service->createMissingReturn(
                $session->id, 10, '2026-09-21 09:00:00', 'Waktu salah', 601, 'Programmer'
            );
            $this->fail('Pulang sebelum check out harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertSame(0, $member->events()->where('event_type', 'return')->count());
        }
    }

    public function testMissingActivityEventFixCanRecordCheckinBeforePicAndStartSampling(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        [$session, $member] = $this->troubleAssignment('missing-checkin-fix');
        $this->db->getConnection('mysql')->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $session->id,
            'sampler_tracking_member_id' => $member->id,
            'event_type' => 'departure',
            'event_at' => '2026-09-21 06:00:00',
        ]);

        $checkin = $this->service->createMissingActivityEvent(
            $session->id, 10, 'checkin', '2026-09-21 08:00:00', 'Check-in hilang', 601, 'Programmer'
        );
        $pic = $this->service->createMissingActivityEvent(
            $session->id, 10, 'meet_pic', '2026-09-21 08:10:00', 'PIC hilang', 601, 'Programmer',
            [['nama' => 'Siti', 'jabatan' => 'PIC', 'telepon' => '0812']]
        );
        $start = $this->service->createMissingActivityEvent(
            $session->id, 10, 'start_sampling', '2026-09-21 08:15:00', 'Start hilang', 601, 'Programmer'
        );

        $this->assertSame('checkin', $checkin->event_type);
        $this->assertSame('meet_pic', $pic->event_type);
        $this->assertSame('start_sampling', $start->event_type);
        $this->assertFalse((bool) $checkin->is_auto);
        $picContacts = is_string($pic->pic_contacts) ? json_decode($pic->pic_contacts, true) : $pic->pic_contacts;
        $this->assertIsArray($picContacts);
        $this->assertSame('Siti', $picContacts['pic'][0]['nama'] ?? null);
        $this->assertArrayHasKey('dokumentasi', $picContacts);
        $this->assertSame(3, $member->events()->whereIn('event_type', ['checkin', 'meet_pic', 'start_sampling'])->count());
    }

    public function testMissingActivityEventFixFansOutToTeammateOnSameSession(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        $session = SamplerTrackingSession::create([
            'team_key' => 'fix-team-fanout',
            'tanggal_sampling' => '2026-09-21',
            'nama_perusahaan' => 'Client Fix Team',
            'no_quotation' => 'Q-FIX-TEAM',
            'is_active' => true,
        ]);
        $memberA = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $session->id,
            'sampler_id' => 10,
            'sampler_name' => 'Sampler A',
            'effective_duration' => 1,
            'is_active' => true,
        ]);
        $memberB = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $session->id,
            'sampler_id' => 11,
            'sampler_name' => 'Sampler B',
            'effective_duration' => 1,
            'is_active' => true,
        ]);

        $connection = $this->db->getConnection('mysql');
        foreach ([$memberA, $memberB] as $member) {
            $connection->table('sampler_tracking_events')->insert([
                'sampler_tracking_session_id' => $session->id,
                'sampler_tracking_member_id' => $member->id,
                'event_type' => 'departure',
                'event_at' => '2026-09-21 06:00:00',
            ]);
        }

        $checkin = $this->service->createMissingActivityEvent(
            $session->id,
            10,
            'checkin',
            '2026-09-21 08:00:00',
            'Check-in hilang untuk A',
            601,
            'Programmer'
        );

        $this->assertSame('checkin', $checkin->event_type);
        $this->assertFalse((bool) $checkin->is_auto);
        $this->assertCount(1, $checkin->synced_teammates ?? []);
        $this->assertSame(11, (int) ($checkin->synced_teammates[0]['sampler_id'] ?? 0));

        $this->assertSame(1, $memberA->events()->where('event_type', 'checkin')->count());
        $this->assertSame(1, $memberB->events()->where('event_type', 'checkin')->count());

        $autoForB = $memberB->events()->where('event_type', 'checkin')->first();
        $this->assertTrue((bool) $autoForB->is_auto);
        $this->assertSame((int) $memberA->id, (int) $autoForB->triggered_by_member_id);
        $this->assertSame('2026-09-21 08:00:00', (string) $autoForB->event_at);
    }

    public function testMissingActivityEventFixAllowsOutOfOrderButRejectsDuplicateAndBadTime(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        [$session, $member] = $this->troubleAssignment('missing-checkin-order-fix');

        // Fixing boleh isi tanpa Berangkat/Check In dulu.
        $pic = $this->service->createMissingActivityEvent(
            $session->id, 10, 'meet_pic', '2026-09-21 08:10:00', 'PIC hilang', 601, 'Programmer',
            [['nama' => 'Siti', 'jabatan' => 'PIC']]
        );
        $this->assertSame('meet_pic', $pic->event_type);
        $this->assertSame(1, $member->events()->where('event_type', 'meet_pic')->count());

        $this->db->getConnection('mysql')->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $session->id,
            'sampler_tracking_member_id' => $member->id,
            'event_type' => 'departure',
            'event_at' => '2026-09-21 06:00:00',
        ]);
        $this->service->createMissingActivityEvent(
            $session->id, 10, 'checkin', '2026-09-21 08:00:00', 'Check-in hilang', 601, 'Programmer'
        );
        $this->expectException(ValidationException::class);
        $this->service->createMissingActivityEvent(
            $session->id, 10, 'checkin', '2026-09-21 08:00:00', 'Duplikat', 601, 'Programmer'
        );
    }

    public function testTwoAssignmentsSameSamplerAndDateCreateIndependentTroublesIdempotently(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        [$first] = $this->troubleAssignment('first-team');
        [$second] = $this->troubleAssignment('second-team');
        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame(2, $service->collect('2026-09-22', [10]));
        $this->assertSame(0, $service->collect('2026-09-22', [10]));
        $rows = $service->unresolved(10);
        $this->assertCount(2, $rows);
        $this->assertEquals([$first->id, $second->id], $rows->pluck('tracking_session_id')->all());
        $this->assertSame(['2026-09-21'], $rows->pluck('activity_date')->unique()->values()->all());
    }

    public function testFinishedAssignmentCannotCompleteAnotherTeamsAssignment(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        [$first, $firstMember] = $this->troubleAssignment('finished-team');
        [$second] = $this->troubleAssignment('unfinished-team');
        $this->finishTroubleAssignment($first, $firstMember);
        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame(1, $service->collect('2026-09-22', [10]));
        $this->assertEquals($second->id, $service->unresolved(10)->first()->tracking_session_id);
    }

    public function testReopenedAssignmentWaitsForOwnReturnAfterCheckout(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        [$first, $firstMember] = $this->troubleAssignment('returned-team');
        [$second, $secondMember] = $this->troubleAssignment('recovery-team');
        $this->finishTroubleAssignment($first, $firstMember);
        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame(1, $service->collect('2026-09-22', [10]));
        $trouble = $service->unresolved(10)->first();
        $service->reopen($trouble->id, 601, ['note' => 'Finish second team']);
        $connection = $this->db->getConnection('mysql');
        foreach (['departure', 'checkin', 'checkout', 'return'] as $type) {
            $service->assertAllowed(10, '2026-09-21', $second->id);
            $connection->table('sampler_tracking_events')->insert([
                'sampler_tracking_session_id' => $second->id,
                'sampler_tracking_member_id' => $secondMember->id,
                'event_type' => $type, 'event_at' => '2026-09-23 10:00:00',
            ]);
            if ($type !== 'return') {
                $remaining = $service->unresolved(10);
                $this->assertCount(1, $remaining);
                $this->assertEquals($second->id, $remaining->first()->tracking_session_id);
                $this->assertTrue($service->isReopened(10, $second->id));
            }
        }
        $this->assertCount(0, $service->unresolved(10));
        $this->assertEquals(1, $connection->table('sampler_tracking_troubles')->find($trouble->id)->is_clear);
    }

    public function testPrematurelyClearedRecoveryReappearsUntilOwnReturn(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        [$first, $firstMember] = $this->troubleAssignment('returned-team');
        [$second, $member] = $this->troubleAssignment('prematurely-cleared-team');
        $this->finishTroubleAssignment($first, $firstMember);
        $service = new \App\Services\SamplerTrackingTroubleService();
        $service->collect('2026-09-22', [10]);
        $trouble = $service->unresolved(10)->first();
        $service->reopen($trouble->id, 601, ['note' => 'Recover second team']);
        $connection = $this->db->getConnection('mysql');
        foreach (['departure', 'checkin', 'checkout'] as $type) {
            $connection->table('sampler_tracking_events')->insert([
                'sampler_tracking_session_id' => $second->id,
                'sampler_tracking_member_id' => $member->id,
                'event_type' => $type, 'event_at' => '2026-09-23 09:00:00',
            ]);
        }
        $connection->table('sampler_tracking_troubles')->where('id', $trouble->id)->update([
            'is_clear' => 1, 'cleared_at' => '2026-09-23 09:00:00',
        ]);
        $remaining = $service->unresolved(10);
        $this->assertCount(1, $remaining);
        $this->assertEquals($second->id, $remaining->first()->tracking_session_id);
        $this->assertNull($remaining->first()->cleared_at);
        $this->assertTrue($service->isReopened(10, $second->id));
        $service->assertAllowed(10, '2026-09-21', $second->id);
        $this->assertCount(1, $this->service->listByDate('2026-09-21', 10, null, [$second->id]));
        $connection->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $second->id,
            'sampler_tracking_member_id' => $member->id,
            'event_type' => 'return', 'event_at' => '2026-09-23 10:00:00',
        ]);
        $this->assertCount(0, $service->unresolved(10));
        $this->assertCount(0, $service->unresolved(10));
        $this->assertEquals(1, $connection->table('sampler_tracking_troubles')->find($trouble->id)->is_clear);
    }

    public function testSameDayOvernightAssignmentDoesNotBlockSesaatUntilOvernightIsDue(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        $this->troubleAssignment('sesaat-pt', '2026-09-21', 0);
        $this->troubleAssignment('overnight-pt', '2026-09-21', 2);
        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame(0, $service->collect('2026-09-21', [10]));
        $this->assertCount(0, $service->unresolved(10));
        $service->assertAllowed(10, '2026-09-23');
        $this->assertSame(2, $service->collect('2026-09-22', [10]));
        $this->assertCount(2, $service->unresolved(10));
    }

    public function testReopenedShorterStopShowsTodayAfterCheckout(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-22 10:00:00', 'Asia/Jakarta'));
        [$sesaatSession, $sesaatMember] = $this->troubleAssignment('sesaat-recovery', '2026-09-21', 0);
        [$overnightSession] = $this->troubleAssignment('overnight-recovery', '2026-09-21', 2);
        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame(2, $service->collect('2026-09-21', [10]));
        $trouble = $service->unresolved(10)->firstWhere('tracking_session_id', $sesaatSession->id);
        $service->reopen($trouble->id, 601, ['note' => 'Recover sesaat stop']);
        $this->assertNotNull($service->activeMobileRecovery(10));
        $connection = $this->db->getConnection('mysql');
        foreach (['departure', 'checkin', 'checkout'] as $type) {
            $connection->table('sampler_tracking_events')->insert([
                'sampler_tracking_session_id' => $sesaatSession->id,
                'sampler_tracking_member_id' => $sesaatMember->id,
                'event_type' => $type,
                'event_at' => '2026-09-22 09:00:00',
            ]);
        }
        $this->assertNull($service->activeMobileRecovery(10));
        $service->assertAllowed(10, '2026-09-22');
        $this->assertTrue($this->service->listByDate('2026-09-22', 10)->contains('id', $overnightSession->id));
        $this->assertCount(1, $service->unresolved(10));
    }

    public function testMultidayCheckoutAllowedWhileNonBlockingReopenedTroubleExists(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        [$multidaySession, $multidayMember] = $this->troubleAssignment('multiday-5339', '2026-09-21', 3);
        [$recoverySession, $recoveryMember] = $this->troubleAssignment('recovery-8h', '2026-09-22', 1);
        $connection = $this->db->getConnection('mysql');
        foreach (['departure', 'checkin'] as $type) {
            $connection->table('sampler_tracking_events')->insert([
                'sampler_tracking_session_id' => $multidaySession->id,
                'sampler_tracking_member_id' => $multidayMember->id,
                'event_type' => $type,
                'event_at' => '2026-09-23 09:00:00',
            ]);
        }
        $service = new \App\Services\SamplerTrackingTroubleService();
        $service->collect('2026-09-22', [10]);
        $trouble = $service->unresolved(10)->firstWhere('tracking_session_id', $recoverySession->id);
        $service->reopen($trouble->id, 601, ['note' => 'Recover 8h']);
        foreach (['departure', 'checkin', 'checkout'] as $type) {
            $connection->table('sampler_tracking_events')->insert([
                'sampler_tracking_session_id' => $recoverySession->id,
                'sampler_tracking_member_id' => $recoveryMember->id,
                'event_type' => $type,
                'event_at' => '2026-09-23 09:30:00',
            ]);
        }
        $service->assertAllowed(10, '2026-09-21', $multidaySession->id);
    }

    public function testAllUnfinishedAssignmentsAreCollectedAfterLongestDeadline(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-25 10:00:00', 'Asia/Jakarta'));
        $this->troubleAssignment('short-team', '2026-09-21', 1);
        $this->troubleAssignment('long-team', '2026-09-21', 4);
        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame(0, $service->collect('2026-09-22', [10]));
        $this->assertCount(0, $service->unresolved(10));
        $service->assertAllowed(10, '2026-09-25');
        $this->assertSame(2, $service->collect('2026-09-24', [10]));
        $this->assertCount(2, $service->unresolved(10));
    }

    public function testUnblockingAndFinishingOneAssignmentDoesNotUnlockOrClearTheOther(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        [$first, $firstMember] = $this->troubleAssignment('unblocked-team');
        [$second] = $this->troubleAssignment('still-blocked-team');
        $service = new \App\Services\SamplerTrackingTroubleService();
        $service->collect('2026-09-22', [10]);
        $troubles = $service->unresolved(10);
        $firstTrouble = $troubles->firstWhere('tracking_session_id', $first->id);
        $service->reopen($firstTrouble->id, 601, ['note' => 'Only first assignment', 'reopen_reason' => 'technical_issue']);
        $service->assertAllowed(10, '2026-09-21', $first->id);
        try {
            $service->assertAllowed(10, '2026-09-21', $second->id);
            $this->fail('Another assignment must remain locked.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(423, $exception->getStatusCode());
        }
        $this->finishTroubleAssignment($first, $firstMember);
        $remaining = $service->unresolved(10);
        $this->assertCount(1, $remaining);
        $this->assertEquals($second->id, $remaining->first()->tracking_session_id);
        $this->assertNull($remaining->first()->reopened_at);
        try {
            $service->assertAllowed(10, '2026-09-23');
            $this->fail('Unfinished second assignment must still block new work.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(423, $exception->getStatusCode());
        }
    }

    public function testLegacyTroubleIsLeftUntouchedAndDoesNotGrantSessionAccess(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        [$session] = $this->troubleAssignment('new-session');
        $connection = $this->db->getConnection('mysql');
        $legacyId = $connection->table('sampler_tracking_troubles')->insertGetId([
            'sampler_id' => 10, 'activity_date' => '2026-09-21', 'is_clear' => 0,
            'reopened_by' => 601, 'reopened_at' => '2026-09-22 08:00:00',
        ]);
        $original = $connection->table('sampler_tracking_troubles')->find($legacyId);
        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame(1, $service->collect('2026-09-22', [10]));
        $this->assertCount(1, $service->unresolved(10));
        $this->assertEquals($original, $connection->table('sampler_tracking_troubles')->find($legacyId));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->assertAllowed(10, '2026-09-21', $session->id);
    }

    public function testRecoveryAndAdminRowsAreScopedBeforeSessionConsolidation(): void
    {
        [$first] = $this->troubleAssignment('first-team', '2026-09-17');
        [$second] = $this->troubleAssignment('second-team', '2026-09-17');
        $sessions = $this->service->listByDate('2026-09-17', 10, null, [$first->id]);
        $this->assertCount(1, $sessions);
        $this->assertEquals([$first->id], $sessions->first()->activity_session_ids);
        $rows = $this->service->listTrackingRows('2026-09-17', 10, null, null, [$second->id])['data'];
        $this->assertCount(1, $rows);
        $this->assertEquals($second->id, $rows->first()['sessions']->first()->id);
    }

    public function testRecoveryEventCannotPropagateToAnotherBlockedSourceSession(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        $connection = $this->db->getConnection('mysql');
        $connection->getSchemaBuilder()->table('order_header', function (Blueprint $table) {
            $table->integer('id_pelanggan')->nullable();
        });
        $connection->table('order_header')->insert([
            'no_document' => 'Q1', 'no_order' => 'O1', 'id_pelanggan' => 100, 'is_active' => true,
        ]);
        $this->schedule(['tanggal' => '2026-09-21']);
        $this->schedule(['tanggal' => '2026-09-21', 'jam_mulai' => '13:00:00']);
        $this->prepare('2026-09-21');
        $sessions = SamplerTrackingSession::orderBy('id')->get();
        $first = $sessions->first();
        $second = $sessions->last();
        // Normal display consolidates this customer's stops. Recovery must filter
        // the source session first, not accidentally write to both source rows.
        $this->assertCount(1, $this->service->listByDate('2026-09-21', 10));
        $troubleService = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame(2, $troubleService->collect('2026-09-22', [10]));
        $trouble = $troubleService->unresolved(10)->firstWhere('tracking_session_id', $first->id);
        $troubleService->reopen($trouble->id, 601, ['note' => 'First only']);
        $member = $first->activeMembers()->firstOrFail();
        $this->service->storeEvent(['member_id' => $member->id, 'event_type' => 'departure']);
        $this->service->storeEvent(['member_id' => $member->id, 'event_type' => 'checkin']);
        $this->assertSame(2, $first->events()->count());
        $this->assertSame(0, $second->events()->count());
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->service->storeEvent(['member_id' => $second->activeMembers()->firstOrFail()->id, 'event_type' => 'departure']);
    }


    public function testCompletedSesaatSharesReturnButMissingCheckoutGetsItsOwnTrouble(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-22 10:00:00', 'Asia/Jakarta'));
        [$short, $member] = $this->troubleAssignment('sesaat', '2026-09-21', 0);
        [$long] = $this->troubleAssignment('overnight', '2026-09-21', 2);
        $this->attendance($short);
        $service = new \App\Services\SamplerTrackingTroubleService();
        $this->assertSame(0, $service->collect('2026-09-21', [10]));
        $service->assertAllowed(10, '2026-09-21', $long->id);
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 10:00:00', 'Asia/Jakarta'));
        $this->assertSame(1, $service->collect('2026-09-22', [10]));
        $this->assertEquals($long->id, $service->unresolved(10)->first()->tracking_session_id);
        $this->assertSame(0, $service->collect('2026-09-22', [10]));
        $member->events()->where('event_type', 'checkout')->delete();
        $this->assertSame(1, $service->collect('2026-09-22', [10]));
        $this->assertCount(2, $service->unresolved(10));
        $this->assertSame(0, $service->collect('2026-09-22', [10]));
    }


    public function testTrackingSummaryGroupsDailyMemberSetsAndRetainsVisits(): void
    {
        [$first] = $this->troubleAssignment('first', '2026-09-21');
        [$second] = $this->troubleAssignment('second', '2026-09-21');
        [$third] = $this->troubleAssignment('third', '2026-09-21');
        $sessions = SamplerTrackingSession::with('activeMembers.events')->get();
        $rows = $this->service->buildTrackingRows($sessions);
        $this->assertCount(1, $rows);
        $this->assertSame('Asep', $rows->first()['sampler']);
        $this->assertEquals([$first->id, $second->id, $third->id], $rows->first()['sessions']->pluck('id')->all());
        $this->assertCount(3, $rows->first()['perusahaan_list']);
        foreach ([$first, $second] as $session) {
            SamplerTrackingMember::create([
                'sampler_tracking_session_id' => $session->id, 'sampler_id' => 20,
                'sampler_name' => 'Andik', 'effective_duration' => 1, 'is_active' => true,
            ]);
        }
        $this->troubleAssignment('tomorrow', '2026-09-22');
        $sessions = SamplerTrackingSession::with('activeMembers.events')->get();
        $secondSession = $sessions->firstWhere('id', $second->id);
        $secondSession->setRelation('activeMembers', $secondSession->activeMembers->reverse()->values());
        $rows = $this->service->buildTrackingRows($sessions);
        $this->assertCount(3, $rows);
        $team = $rows->firstWhere('sampler', 'Asep, Andik');
        $this->assertNotNull($team);
        $this->assertEquals([$first->id, $second->id], $team['sessions']->pluck('id')->all());
        $this->assertCount(4, $team['members']);
        $this->assertSame(3, $rows->pluck('row_id')->unique()->count());
        $this->assertSame(4, SamplerTrackingSession::count());
    }

    public function testTrackingSummarySeparatesTeamMembersByEffectiveDuration(): void
    {
        $this->schedule(['sampler' => 'Satrio', 'userid' => 10, 'durasi' => 1]);
        $this->schedule(['sampler' => 'Hafizh', 'userid' => 20, 'durasi' => 2]);
        $this->schedule(['sampler' => 'Marcellius', 'userid' => 30, 'durasi' => 2]);
        $session = $this->prepare('2026-09-17')->first();
        $satrio = $session->activeMembers()->where('sampler_name', 'Satrio')->firstOrFail();

        $this->db->getConnection('mysql')->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $session->id,
            'sampler_tracking_member_id' => $satrio->id,
            'event_type' => 'return',
            'event_at' => '2026-09-17 18:00:00',
        ]);

        $rows = $this->service->buildTrackingRows(
            SamplerTrackingSession::with('activeMembers.events')->where('id', $session->id)->get()
        );

        $this->assertCount(2, $rows);
        $short = $rows->firstWhere('sampler', 'Satrio');
        $long = $rows->firstWhere('sampler', 'Hafizh, Marcellius');
        $this->assertSame('8 Jam', $short['durasi']);
        $this->assertSame('completed', $short['tracking_status']);
        $this->assertSame('1 x 24 Jam', $long['durasi']);
        $this->assertSame('ongoing', $long['tracking_status']);
        $this->assertCount(1, $short['members']);
        $this->assertCount(2, $long['members']);
    }

    public function testMonitorMergesSameSamplerDailyJourneyAcrossDurations(): void
    {
        $connection = $this->db->getConnection('mysql');
        $session24h = SamplerTrackingSession::create([
            'team_key' => 'monitor-24h',
            'tanggal_sampling' => '2026-09-17',
            'nama_perusahaan' => 'PT Alpha',
            'no_order' => 'ORD-24H',
            'durasi' => '1 x 24 Jam',
            'is_active' => true,
        ]);
        $member24h = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $session24h->id,
            'sampler_id' => 10,
            'sampler_name' => 'Asep',
            'effective_duration' => 2,
            'is_active' => true,
        ]);

        $sessionSesaat = SamplerTrackingSession::create([
            'team_key' => 'monitor-sesaat',
            'tanggal_sampling' => '2026-09-17',
            'nama_perusahaan' => 'PT Beta',
            'no_order' => 'ORD-SES',
            'durasi' => 'Sesaat',
            'is_active' => true,
        ]);
        $memberSesaat = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $sessionSesaat->id,
            'sampler_id' => 10,
            'sampler_name' => 'Asep',
            'effective_duration' => 0,
            'is_active' => true,
        ]);

        foreach ([
            [$session24h, $member24h, 'departure', '2026-09-17 06:00:00'],
            [$session24h, $member24h, 'checkin', '2026-09-17 07:00:00'],
            [$session24h, $member24h, 'checkout', '2026-09-17 08:00:00'],
            [$sessionSesaat, $memberSesaat, 'checkin', '2026-09-17 09:00:00'],
            [$sessionSesaat, $memberSesaat, 'checkout', '2026-09-17 10:00:00'],
            [$sessionSesaat, $memberSesaat, 'return', '2026-09-17 11:00:00'],
        ] as [$session, $member, $type, $at]) {
            $connection->table('sampler_tracking_events')->insert([
                'sampler_tracking_session_id' => $session->id,
                'sampler_tracking_member_id' => $member->id,
                'event_type' => $type,
                'event_at' => $at,
            ]);
        }

        $sessions = SamplerTrackingSession::with('activeMembers.events')
            ->whereIn('id', [$session24h->id, $sessionSesaat->id])
            ->get();
        $this->assertCount(2, $this->service->buildTrackingRows($sessions));

        $monitor = $this->service->listTrackingRows('2026-09-17', 10)['data'];
        $this->assertCount(1, $monitor);
        $this->assertSame('completed', $monitor->first()['tracking_status']);
        $this->assertStringContainsString('Sesaat', $monitor->first()['durasi']);
        $this->assertStringContainsString('24 Jam', $monitor->first()['durasi']);

        $this->assertGreaterThanOrEqual(2, $this->service->listByDate('2026-09-17', 10)->count());
    }

    public function testMonitorCompletes24HourAssignmentAfterReturnOnNextDayContinuation(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-11-13 10:00:00', 'Asia/Jakarta'));
        $connection = $this->db->getConnection('mysql');

        $sessionFirst = SamplerTrackingSession::create([
            'team_key' => 'alur-24h',
            'tanggal_sampling' => '2026-11-11',
            'nama_perusahaan' => 'RS ISLAM JAKARTA SUKAPURA',
            'no_order' => 'ALUR012602',
            'durasi' => '1 x 24 Jam',
            'is_active' => true,
        ]);
        $memberFirst = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $sessionFirst->id,
            'sampler_id' => 10,
            'sampler_name' => 'Asep',
            'effective_duration' => 2,
            'is_active' => true,
        ]);

        $sessionNext = SamplerTrackingSession::create([
            'team_key' => 'aaap-sesaat',
            'tanggal_sampling' => '2026-11-12',
            'nama_perusahaan' => 'HARAPAN GRAHA NIAGA, PT',
            'no_order' => 'AAAP012601',
            'durasi' => 'Sesaat',
            'is_active' => true,
        ]);
        $memberNext = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $sessionNext->id,
            'sampler_id' => 10,
            'sampler_name' => 'Asep',
            'effective_duration' => 0,
            'is_active' => true,
        ]);

        foreach ([
            [$sessionFirst, $memberFirst, 'departure', '2026-11-11 06:00:00'],
            [$sessionFirst, $memberFirst, 'checkin', '2026-11-11 07:00:00'],
            [$sessionFirst, $memberFirst, 'checkout', '2026-11-11 20:00:00'],
            [$sessionNext, $memberNext, 'checkin', '2026-11-12 08:00:00'],
            [$sessionNext, $memberNext, 'checkout', '2026-11-12 15:00:00'],
            [$sessionNext, $memberNext, 'return', '2026-11-12 16:00:00'],
        ] as [$session, $member, $type, $at]) {
            $connection->table('sampler_tracking_events')->insert([
                'sampler_tracking_session_id' => $session->id,
                'sampler_tracking_member_id' => $member->id,
                'event_type' => $type,
                'event_at' => $at,
            ]);
        }

        $rowsDay12 = $this->service->listTrackingRows('2026-11-12', 10)['data'];
        $this->assertCount(1, $rowsDay12);
        $this->assertSame('completed', $rowsDay12->first()['tracking_status']);
        $this->assertStringContainsString('ALUR012602', $rowsDay12->first()['no_order']);
        $this->assertStringContainsString('AAAP012601', $rowsDay12->first()['no_order']);

        $rowsDay11 = $this->service->listTrackingRows('2026-11-11', 10)['data'];
        $alur = $rowsDay11->firstWhere('no_order', 'ALUR012602');
        $this->assertNotNull($alur);
        $this->assertSame('completed', $alur['tracking_status']);
        $this->assertTrue(collect($alur['events'])->contains(function ($event) {
            return ($event->event_type ?? null) === 'return';
        }));
    }

    public function testMonitorStillSeparatesTeamMembersByEffectiveDuration(): void
    {
        $this->schedule(['sampler' => 'Satrio', 'userid' => 10, 'durasi' => 1]);
        $this->schedule(['sampler' => 'Hafizh', 'userid' => 20, 'durasi' => 2]);
        $this->schedule(['sampler' => 'Marcellius', 'userid' => 30, 'durasi' => 2]);
        $session = $this->prepare('2026-09-17')->first();
        $satrio = $session->activeMembers()->where('sampler_name', 'Satrio')->firstOrFail();

        $this->db->getConnection('mysql')->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $session->id,
            'sampler_tracking_member_id' => $satrio->id,
            'event_type' => 'return',
            'event_at' => '2026-09-17 18:00:00',
        ]);

        $rows = $this->service->listTrackingRows('2026-09-17')['data'];
        $this->assertCount(2, $rows);
        $short = $rows->firstWhere('sampler', 'Satrio');
        $long = $rows->firstWhere('sampler', 'Hafizh, Marcellius');
        $this->assertSame('completed', $short['tracking_status']);
        $this->assertSame('ongoing', $long['tracking_status']);
    }


    public function testExpiredTakeOutDepartureDoesNotStartOrBlockNewAssignment(): void
    {
        $date = '2026-12-21';
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse($date . ' 08:00:00', 'Asia/Jakarta'));
        [$old, $person] = $this->troubleAssignment('old', '2026-12-09', 0);
        $this->recordTroubleJourneyEvent($old, $person, 'departure', '2026-12-09 07:30:00');
        $person->update(['is_active' => false]);
        $old->update(['is_active' => false]);
        $this->schedule(['tanggal' => $date, 'durasi' => 0]);
        $this->prepare($date);
        $today = $this->service->listByDate($date, 10)->first();
        $member = $today->activeMembers->first();
        $this->assertFalse($member->events->contains('event_type', 'departure'));
        $this->service->storeEvent(['member_id' => $member->id, 'event_type' => 'departure', 'vehicle_plate' => 'B NEW']);
        $this->assertSame('B NEW', $member->events()->where('event_type', 'departure')->value('vehicle_plate'));
        $this->assertSame(1, $person->events()->count());
    }

    public function testOnlyTimelyCheckinsExtendDepartureToAnotherAssignment(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-24 12:00:00', 'Asia/Jakarta'));
        [$start, $a] = $this->troubleAssignment('start', '2026-12-20', 2);
        [$stop, $b] = $this->troubleAssignment('stop', '2026-12-21', 3);
        [$next, $c] = $this->troubleAssignment('next', '2026-12-23', 2);
        $this->recordTroubleJourneyEvent($start, $a, 'departure', '2026-12-20 07:30:00');
        $this->assertNotNull($this->service->departureForMember($b->fresh(), '2026-12-21'));
        $this->assertNull($this->service->departureForMember($c->fresh(), '2026-12-23'));
        $this->recordTroubleJourneyEvent($stop, $b, 'checkin', '2026-12-21 08:00:00');
        $this->assertNotNull($this->service->departureForMember($c->fresh(), '2026-12-23'));
        $b->events()->update(['event_at' => '2026-12-22 08:00:00']);
        $this->assertNull($this->service->departureForMember($c->fresh(), '2026-12-23'));
    }

    public function testJourneyDepartureReferenceRespectsSamplerReturnAndCheckinTime(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-21 12:00:00', 'Asia/Jakarta'));
        [$first, $a] = $this->troubleAssignment('first-team');
        [$second, $b] = $this->troubleAssignment('second-team');
        $other = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $second->id, 'sampler_id' => 20,
            'sampler_name' => 'Eko', 'is_active' => true,
        ]);
        $events = $this->db->getConnection('mysql')->table('sampler_tracking_events');
        $departureId = $events->insertGetId([
            'sampler_tracking_session_id' => $first->id, 'sampler_tracking_member_id' => $a->id,
            'event_type' => 'departure', 'event_at' => '2026-09-21 08:00:00',
        ]);
        $this->assertEquals($departureId, $this->service->departureForMember($b->fresh(), '2026-09-21')->id);
        $this->assertNull($this->service->departureForMember($other->fresh(), '2026-09-21'));
        $visible = $this->service->listByDate('2026-09-21', 10, null, [$second->id]);
        $reference = $visible->first()->activeMembers->firstWhere('sampler_id', 10)->events->first();
        $this->assertTrue($reference->is_journey_reference);
        $this->assertEquals($first->id, $reference->sampler_tracking_session_id);
        $this->assertSame(1, $events->count());
        $events->insert([
            'sampler_tracking_session_id' => $first->id, 'sampler_tracking_member_id' => $a->id,
            'event_type' => 'return', 'event_at' => '2026-09-21 10:00:00',
        ]);
        $this->assertNull($this->service->departureForMember($b->fresh(), '2026-09-21'));
        $events->insert([
            'sampler_tracking_session_id' => $second->id, 'sampler_tracking_member_id' => $b->id,
            'event_type' => 'checkin', 'event_at' => '2026-09-21 09:00:00',
        ]);
        $this->assertEquals($departureId, $this->service->departureForMember($b->fresh(), '2026-09-21')->id);
    }

    public function testTakeOutFirstPtKeepsJourneyDepartureAndReturnActive(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-21 14:00:00', 'Asia/Jakarta'));
        [$first, $a] = $this->troubleAssignment('takeout-pt1');
        [$second, $b] = $this->troubleAssignment('takeout-pt2');
        $events = $this->db->getConnection('mysql')->table('sampler_tracking_events');
        $departureId = $events->insertGetId([
            'sampler_tracking_session_id' => $first->id,
            'sampler_tracking_member_id' => $a->id,
            'event_type' => 'departure',
            'event_at' => '2026-09-21 08:00:00',
        ]);
        $events->insert([
            'sampler_tracking_session_id' => $first->id,
            'sampler_tracking_member_id' => $a->id,
            'event_type' => 'checkin',
            'event_at' => '2026-09-21 09:00:00',
        ]);

        // Take-out PT pertama: member + session nonaktif, event tetap di DB.
        $a->is_active = false;
        $a->save();
        $first->is_active = false;
        $first->save();

        $this->assertEquals($departureId, $this->service->departureForMember($b->fresh(), '2026-09-21')->id);

        $visible = $this->service->listByDate('2026-09-21', 10, null, [$second->id]);
        $pt2Member = $visible->first()->activeMembers->firstWhere('sampler_id', 10);
        $this->assertTrue((bool) optional($pt2Member->events->firstWhere('event_type', 'departure'))->is_journey_reference);

        $returnId = $events->insertGetId([
            'sampler_tracking_session_id' => $first->id,
            'sampler_tracking_member_id' => $a->id,
            'event_type' => 'return',
            'event_at' => '2026-09-21 13:00:00',
        ]);
        $this->assertNull($this->service->departureForMember($b->fresh(), '2026-09-21'));
        $this->assertEquals($returnId, $this->service->returnForMember($b->fresh(), '2026-09-21')->id);

        $visibleAfterReturn = $this->service->listByDate('2026-09-21', 10, null, [$second->id]);
        $pt2After = $visibleAfterReturn->first()->activeMembers->firstWhere('sampler_id', 10);
        $returnRef = $pt2After->events->firstWhere('event_type', 'return');
        $this->assertTrue((bool) optional($returnRef)->is_journey_reference);
        $this->assertEquals($first->id, $returnRef->sampler_tracking_session_id);
    }

    public function testRecoveryClearsWithReferencedDepartureAndOwnReturn(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-23 12:00:00', 'Asia/Jakarta'));
        [$first, $a] = $this->troubleAssignment('first');
        [$second, $b] = $this->troubleAssignment('second');
        $events = $this->db->getConnection('mysql')->table('sampler_tracking_events');
        $events->insert([
            'sampler_tracking_session_id' => $first->id, 'sampler_tracking_member_id' => $a->id,
            'event_type' => 'departure', 'event_at' => '2026-09-21 08:00:00',
        ]);
        foreach (['checkin', 'checkout'] as $type) {
            foreach ([[$first, $a], [$second, $b]] as [$session, $member]) {
                $events->insert([
                    'sampler_tracking_session_id' => $session->id, 'sampler_tracking_member_id' => $member->id,
                    'event_type' => $type, 'event_at' => '2026-09-21 09:00:00',
                ]);
            }
        }
        $service = new \App\Services\SamplerTrackingTroubleService();
        $service->collect('2026-09-22', [10]);
        $trouble = $service->unresolved(10)->firstWhere('tracking_session_id', $second->id);
        $service->reopen($trouble->id, 601, ['note' => 'Second team recovery']);
        $events->insert([
            'sampler_tracking_session_id' => $first->id, 'sampler_tracking_member_id' => $a->id,
            'event_type' => 'return', 'event_at' => '2026-09-23 10:00:00',
        ]);
        $this->assertTrue($service->unresolved(10)->contains('tracking_session_id', $second->id));
        $events->insert([
            'sampler_tracking_session_id' => $second->id, 'sampler_tracking_member_id' => $b->id,
            'event_type' => 'return', 'event_at' => '2026-09-23 11:00:00',
        ]);
        $this->assertCount(0, $service->unresolved(10));
        $this->assertSame(0, $b->events()->where('event_type', 'departure')->count());
    }


    public function testCrossTeamMultidayCheckoutAndReturnUseOriginalDeparture(): void
    {
        foreach ([2, 3] as $duration) {
            $date = $duration === 2 ? '2026-09-21' : '2026-09-25';
            \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse($date . ' 08:00:00', 'Asia/Jakarta'));
            foreach ([[10, 'A'], [20, 'Andik']] as [$id, $name]) {
                $this->schedule(['tanggal' => $date, 'userid' => $id, 'sampler' => $name, 'durasi' => 0]);
            }
            foreach ([[10, 'A'], [30, 'Eko']] as [$id, $name]) {
                $this->schedule(['tanggal' => $date, 'no_quotation' => 'Q2', 'jam_mulai' => '11:00:00', 'userid' => $id, 'sampler' => $name, 'durasi' => $duration]);
            }
            $this->prepare($date);
            PersiapanSampelHeader::whereIn('no_quotation', ['Q1', 'Q2'])
                ->where('tanggal_sampling', $date)
                ->update(['is_emailed_bas' => 1]);
            $first = SamplerTrackingSession::where('tanggal_sampling', $date)->where('no_quotation', 'Q1')->firstOrFail();
            $second = SamplerTrackingSession::where('tanggal_sampling', $date)->where('no_quotation', 'Q2')->firstOrFail();
            $a = $first->activeMembers()->where('sampler_id', 10)->firstOrFail();
            $b = $second->activeMembers()->where('sampler_id', 10)->firstOrFail();
            foreach (['departure', 'checkin', 'checkout'] as $type) {
                $this->service->storeEvent(['member_id' => $a->id, 'event_type' => $type]);
            }
            \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse($date . ' 11:00:00', 'Asia/Jakarta'));
            $this->service->storeEvent(['member_id' => $b->id, 'event_type' => 'checkin']);
            $due = \Carbon\Carbon::parse($date)->addDays($duration - 1);
            \Carbon\Carbon::setTestNow($due->copy()->setTime(10, 0));
            $troubles = new \App\Services\SamplerTrackingTroubleService();
            $this->assertSame(0, $troubles->collect($due->copy()->subDay()->toDateString(), [10]));
            $this->assertCount(0, $troubles->unresolved(10));
            $visible = $this->service->listByDate($due->toDateString(), 10);
            $this->assertTrue($visible->contains('id', $second->id));
            $member = $visible->firstWhere('id', $second->id)->activeMembers->firstWhere('sampler_id', 10);
            $this->assertTrue(\App\Services\SamplerTrackingActivity::hasEvent($member, 'departure'));
            $this->assertTrue(\App\Services\SamplerTrackingActivity::hasEvent($member, 'checkin'));
            $this->service->storeEvent(['member_id' => $b->id, 'event_type' => 'checkout']);
            $this->service->storeEvent(['member_id' => $b->id, 'event_type' => 'return']);
            $this->assertSame(1, $b->events()->where('event_type', 'checkout')->count());
            $this->assertSame(1, $b->events()->where('event_type', 'return')->count());
            $this->assertSame(0, $b->events()->where('event_type', 'departure')->count());
            $this->assertCount(0, $troubles->unresolved(10));
        }
    }


    public function testBlockedTabRowIgnoresTeammateReturnWhenPinningTroubleSampler(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-24 10:00:00', 'Asia/Jakarta'));
        $session = SamplerTrackingSession::create([
            'team_key' => 'enseval-team',
            'tanggal_sampling' => '2026-09-23',
            'nama_perusahaan' => 'ENSEVAL PUTERA MEGATRADING, PT',
            'jam_mulai' => '08:00:00',
            'jam_selesai' => '10:00:00',
            'is_active' => true,
        ]);
        $erik = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $session->id,
            'sampler_id' => 10,
            'sampler_name' => 'Erik Suhendar',
            'effective_duration' => 1,
            'is_active' => true,
        ]);
        $dhanu = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $session->id,
            'sampler_id' => 20,
            'sampler_name' => 'Dhanuarta Dwika Apriansyah',
            'effective_duration' => 1,
            'is_active' => true,
        ]);
        $connection = $this->db->getConnection('mysql');
        foreach (['departure', 'checkin', 'checkout'] as $type) {
            $connection->table('sampler_tracking_events')->insert([
                'sampler_tracking_session_id' => $session->id,
                'sampler_tracking_member_id' => $erik->id,
                'event_type' => $type,
                'event_at' => '2026-09-23 09:00:00',
            ]);
            $connection->table('sampler_tracking_events')->insert([
                'sampler_tracking_session_id' => $session->id,
                'sampler_tracking_member_id' => $dhanu->id,
                'event_type' => $type,
                'event_at' => '2026-09-23 09:30:00',
            ]);
        }
        $connection->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $session->id,
            'sampler_tracking_member_id' => $erik->id,
            'event_type' => 'return',
            'event_at' => '2026-09-24 10:54:00',
        ]);
        $troubleId = $connection->table('sampler_tracking_troubles')->insertGetId([
            'tracking_session_id' => $session->id,
            'sampler_id' => 20,
            'activity_date' => '2026-09-23',
            'is_clear' => 0,
        ]);
        $trouble = $connection->table('sampler_tracking_troubles')->find($troubleId);
        $reflection = new \ReflectionClass(\App\Http\Controllers\api\SamplerTrackingController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $serviceProperty = $reflection->getProperty('service');
        $serviceProperty->setAccessible(true);
        $serviceProperty->setValue($controller, $this->service);
        $attach = $reflection->getMethod('attachTroubleToTrackingRows');
        $attach->setAccessible(true);
        $sampler = (object) ['id' => 20, 'nama_lengkap' => 'Dhanuarta Dwika Apriansyah'];
        $attached = $attach->invoke($controller, $trouble, $sampler, []);
        $consolidate = $reflection->getMethod('consolidateBlockedTeamRows');
        $consolidate->setAccessible(true);
        $rows = $consolidate->invoke($controller, $attached);
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('Dhanuarta Dwika Apriansyah', $row['sampler']);
        $this->assertSame('overdue', $row['tracking_status']);
        $this->assertStringNotContainsString('return', strtolower($row['last_event']));
    }


    public function testBlockedTabMergesSameSessionWhileWholeTeamStillOut(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-24 10:00:00', 'Asia/Jakarta'));
        $session = SamplerTrackingSession::create([
            'team_key' => 'sesaat-duo',
            'tanggal_sampling' => '2026-09-23',
            'nama_perusahaan' => 'PT Contoh Tim',
            'is_active' => true,
        ]);
        $first = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $session->id,
            'sampler_id' => 10,
            'sampler_name' => 'Erik Suhendar',
            'effective_duration' => 0,
            'is_active' => true,
        ]);
        $second = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $session->id,
            'sampler_id' => 20,
            'sampler_name' => 'Dhanuarta Dwika Apriansyah',
            'effective_duration' => 0,
            'is_active' => true,
        ]);
        foreach ([$first, $second] as $member) {
            foreach (['departure', 'checkin', 'checkout'] as $type) {
                $this->db->getConnection('mysql')->table('sampler_tracking_events')->insert([
                    'sampler_tracking_session_id' => $session->id,
                    'sampler_tracking_member_id' => $member->id,
                    'event_type' => $type,
                    'event_at' => '2026-09-23 09:00:00',
                ]);
            }
        }
        $connection = $this->db->getConnection('mysql');
        $ids = [];
        foreach ([10, 20] as $samplerId) {
            $ids[] = $connection->table('sampler_tracking_troubles')->insertGetId([
                'tracking_session_id' => $session->id,
                'sampler_id' => $samplerId,
                'activity_date' => '2026-09-23',
                'is_clear' => 0,
            ]);
        }
        $reflection = new \ReflectionClass(\App\Http\Controllers\api\SamplerTrackingController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $serviceProperty = $reflection->getProperty('service');
        $serviceProperty->setAccessible(true);
        $serviceProperty->setValue($controller, $this->service);
        $attach = $reflection->getMethod('attachTroubleToTrackingRows');
        $attach->setAccessible(true);
        $consolidate = $reflection->getMethod('consolidateBlockedTeamRows');
        $consolidate->setAccessible(true);
        $rows = collect();
        foreach ($ids as $troubleId) {
            $trouble = $connection->table('sampler_tracking_troubles')->find($troubleId);
            $samplerId = (int) $trouble->sampler_id;
            $name = $samplerId === 10 ? 'Erik Suhendar' : 'Dhanuarta Dwika Apriansyah';
            $rows = $rows->merge($attach->invoke(
                $controller,
                $trouble,
                (object) ['id' => $samplerId, 'nama_lengkap' => $name],
                []
            ));
        }
        $merged = $consolidate->invoke($controller, $rows);
        $this->assertCount(1, $merged);
        $this->assertSame('Erik Suhendar, Dhanuarta Dwika Apriansyah', $merged->first()['sampler']);
        $this->assertSame('overdue', $merged->first()['tracking_status']);
        $this->assertSame('trouble-session-' . $session->id, $merged->first()['row_id']);
    }


    public function testBlockedTabKeepsActiveTroubleWhenSamplerReturnedWithoutCheckin(): void
    {
        $controller = (new \ReflectionClass(\App\Http\Controllers\api\SamplerTrackingController::class))
            ->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($controller, 'consolidateBlockedTeamRows');
        $method->setAccessible(true);
        $rows = collect([[
            'row_id' => 'trouble-280',
            'tracking_session_id' => 8068,
            'trouble_id' => 280,
            'tanggal_sampling' => '2026-11-20',
            'sampler' => "Bayu Nasta'iin",
            'members' => [['id' => 19018, 'sampler_id' => 1276, 'sampler_name' => "Bayu Nasta'iin"]],
            'events' => [
                ['sampler_tracking_member_id' => 19018, 'event_type' => 'checkout', 'event_at' => '2026-11-20 14:29:26'],
                ['sampler_tracking_member_id' => 19018, 'event_type' => 'return', 'event_at' => '2026-11-20 17:05:03'],
            ],
            'trouble' => ['sampler_id' => 1276, 'sampler_name' => "Bayu Nasta'iin"],
        ]]);

        $blocked = $method->invoke($controller, $rows);

        $this->assertCount(1, $blocked);
        $this->assertSame('trouble-280', $blocked->first()['row_id']);
        $this->assertSame("Bayu Nasta'iin", $blocked->first()['sampler']);
    }

    public function testTroubleMessageDoesNotClaimMissingReturnWhenCheckinIsMissing(): void
    {
        $member = new SamplerTrackingMember();
        $member->sampler_id = 1276;
        $member->setRelation('events', collect([
            new \App\Models\SamplerTrackingEvent(['event_type' => 'checkout']),
            new \App\Models\SamplerTrackingEvent(['event_type' => 'return']),
        ]));
        $session = new SamplerTrackingSession();
        $session->setRelation('activeMembers', collect([$member]));
        $trouble = (object) ['sampler_id' => 1276];
        $method = new \ReflectionMethod(\App\Services\SamplerTrackingTroubleService::class, 'unfinishedProblemLabel');
        $method->setAccessible(true);

        $label = $method->invoke(new \App\Services\SamplerTrackingTroubleService(), $trouble, ['complete' => false], $session);

        $this->assertSame('belum check-in di lokasi', $label);
    }

    public function testBlockedRowsAndUnblockAreScopedToSession(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-22 10:00:00', 'Asia/Jakarta'));
        [$first] = $this->troubleAssignment('Agung-Amru');
        [$second] = $this->troubleAssignment('other-team');
        $connection = $this->db->getConnection('mysql');
        $ids = [];
        foreach ([[$first->id, 10], [$first->id, 20], [$second->id, 10]] as [$sessionId, $samplerId]) {
            $ids[] = $connection->table('sampler_tracking_troubles')->insertGetId([
                'tracking_session_id' => $sessionId, 'sampler_id' => $samplerId,
                'activity_date' => '2026-09-21', 'is_clear' => 0,
            ]);
        }
        $reflection = new \ReflectionClass(\App\Http\Controllers\api\SamplerTrackingController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('uniqueTrackingRows');
        $method->setAccessible(true);
        $rows = collect([
            [
                'row_id' => 'trouble-' . $ids[0],
                'tracking_session_id' => $first->id,
                'trouble_id' => $ids[0],
                'tanggal_sampling' => '2026-09-21',
                'sampler' => 'Agung',
                'members' => [],
                'events' => [],
                'trouble' => ['sampler_id' => 10, 'sampler_name' => 'Agung'],
            ],
            [
                'row_id' => 'trouble-' . $ids[1],
                'tracking_session_id' => $first->id,
                'trouble_id' => $ids[1],
                'tanggal_sampling' => '2026-09-21',
                'sampler' => 'Amru',
                'members' => [],
                'events' => [],
                'trouble' => ['sampler_id' => 20, 'sampler_name' => 'Amru'],
            ],
            [
                'row_id' => 'trouble-' . $ids[2],
                'tracking_session_id' => $second->id,
                'trouble_id' => $ids[2],
                'tanggal_sampling' => '2026-09-21',
                'sampler' => 'Agung',
                'members' => [],
                'events' => [],
                'trouble' => ['sampler_id' => 10, 'sampler_name' => 'Agung'],
            ],
        ]);
        $consolidate = $reflection->getMethod('consolidateBlockedTeamRows');
        $consolidate->setAccessible(true);
        $rows = $consolidate->invoke($controller, $rows);
        $grouped = $method->invoke($controller, $rows);
        $this->assertCount(2, $grouped);
        $this->assertSame('Agung, Amru', $grouped->first()['sampler']);
        (new \App\Services\SamplerTrackingTroubleService())->reopen($grouped->first()['trouble_id'], 601, [
            'session_id' => $first->id, 'note' => 'Open team',
        ]);
        $this->assertSame(2, $connection->table('sampler_tracking_troubles')->where('tracking_session_id', $first->id)->whereNotNull('reopened_at')->count());
        $this->assertNull($connection->table('sampler_tracking_troubles')->find($ids[2])->reopened_at);
    }


    public function testQuotationRevisionPreservesSessionEvidenceAndUpdatedCategories(): void
    {
        foreach (['old-header', 'new-header', 'manual'] as $index => $mode) {
            $old = 'ISL/QT/26-IX/01854' . $index . 'R1';
            $new = 'ISL/QT/26-IX/01854' . $index . 'R2';
            $schedule = $this->schedule(['no_quotation' => $old, 'id_sampling' => 100 + $index, 'kategori' => '["Air - 001","Udara - 002"]']);
            $session = $this->prepare('2026-09-17')->firstWhere('no_quotation', $old);
            $member = $this->attendance($session);
            $eventIds = $member->events()->pluck('id')->all();
            // Simulate quotation job: the original schedule row is retained.
            Jadwal::where('id', $schedule->id)->update(['no_quotation' => $new, 'kategori' => '["Udara - 002","Kebisingan - 003"]', 'durasi' => 2]);
            if ($mode !== 'old-header') {
                PersiapanSampelHeader::where('no_quotation', $old)->update(['no_quotation' => $new]);
            }
            if ($mode === 'manual') {
                $this->service->sync('2026-09-17');
            } else {
                $header = new PersiapanSampelHeader();
                $header->no_quotation = $mode === 'old-header' ? $old : $new;
                $header->tanggal_sampling = '2026-09-17';
                $this->service->syncByPersiapanHeader($header);
            }
            $current = $session->fresh();
            $this->assertSame($new, $current->no_quotation);
            $this->assertTrue((bool) $current->is_active);
            $this->assertEquals(['Udara - 002', 'Kebisingan - 003'], json_decode($current->kategori, true));
            $this->assertSame($eventIds, $member->fresh()->events()->pluck('id')->all());
            $this->assertEquals(2, $member->fresh()->effective_duration);
            $this->service->syncQuotation($new);
            $this->assertSame(1, SamplerTrackingSession::where('no_quotation', $new)->count());
            // A later schedule edit must still preserve the migrated identity.
            $before = $this->service->snapshotSchedules($new);
            Jadwal::where('id', $schedule->id)->update(['jam_mulai' => '09:00:00', 'kategori' => '["Udara - 002"]']);
            $this->service->syncScheduleEdit($before, $new);
            $this->assertSame('09:00:00', $session->fresh()->jam_mulai);
            $this->assertEquals(['Udara - 002'], json_decode($session->fresh()->kategori, true));
        }
    }

    public function testRevisionWithoutPreparationCannotCreateActivity(): void
    {
        $row = $this->schedule(['no_quotation' => 'ISL/QT/26-IX/123R1']);
        Jadwal::where('id', $row->id)->update(['no_quotation' => 'ISL/QT/26-IX/123R2']);
        $this->service->syncQuotation('ISL/QT/26-IX/123R2');
        $this->assertSame(0, SamplerTrackingSession::count());
    }

    public function testInactiveOlderRevisionsDoNotBlockCurrentRevisionMigration(): void
    {
        $old = 'ISL/QT/26-IX/157R10';
        $new = 'ISL/QT/26-IX/157R11';
        $row = $this->schedule(['no_quotation' => $old, 'id_sampling' => 41396, 'parsial' => 201033]);
        $session = $this->prepare('2026-09-17')->firstWhere('no_quotation', $old);
        $this->attendance($session);

        // These are old, superseded visits from the same sampling plan. They
        // have evidence/history but are inactive, so a current QT revision
        // must leave them untouched rather than attempting to migrate them.
        $archived = SamplerTrackingSession::create([
            'team_key' => 'archived-r9-session', 'no_quotation' => 'ISL/QT/26-IX/157R9',
            'id_sampling' => 41396, 'parsial' => 199165, 'tanggal_sampling' => '2026-09-17',
            'is_active' => false,
        ]);
        $archivedKey = $archived->team_key;

        Jadwal::where('id', $row->id)->update(['no_quotation' => $new]);
        $this->service->syncQuotation($new);

        $this->assertSame($new, $session->fresh()->no_quotation);
        $this->assertTrue((bool) $session->fresh()->is_active);
        $this->assertSame('ISL/QT/26-IX/157R9', $archived->fresh()->no_quotation);
        $this->assertSame($archivedKey, $archived->fresh()->team_key);
        $this->assertFalse((bool) $archived->fresh()->is_active);
    }

    public function testRescheduleSamplingPlanOnSameOrderDatePromotesSessionWithEvidence(): void
    {
        $this->db->getConnection('mysql')->table('order_header')->insert([
            'no_document' => 'Q1',
            'no_order' => 'ORD-RESCHEDULE',
            'is_active' => 1,
        ]);
        $this->db->getConnection('mysql')->table('sampling_plan')->insert([
            ['id' => 100, 'no_quotation' => 'Q1'],
            ['id' => 200, 'no_quotation' => 'Q1'],
        ]);

        $row = $this->schedule([
            'id_sampling' => 100,
            'tanggal' => '2026-09-23',
            'kendaraan' => 'B 1963 NZK',
        ]);
        $session = $this->prepare('2026-09-23')->first();
        $member = $this->attendance($session);
        $eventIds = $member->events()->pluck('id')->all();

        Jadwal::where('id', $row->id)->update(['is_active' => false]);
        $this->schedule([
            'id_sampling' => 200,
            'parsial' => 203540,
            'tanggal' => '2026-09-23',
            'kendaraan' => 'B 9030 JMV',
        ]);

        $header = new PersiapanSampelHeader();
        $header->no_quotation = 'Q1';
        $header->tanggal_sampling = '2026-09-23';
        $this->service->syncByPersiapanHeader($header);

        $active = SamplerTrackingSession::where('no_quotation', 'Q1')
            ->where('tanggal_sampling', '2026-09-23')
            ->where('is_active', true)
            ->get();

        $this->assertCount(1, $active);
        $keeper = $active->first();
        $this->assertSame((int) $session->id, (int) $keeper->id);
        $this->assertSame(200, (int) $keeper->id_sampling);
        $this->assertSame(203540, (int) $keeper->parsial);
        $this->assertSame('B 9030 JMV', $keeper->kendaraan);
        $this->assertSame($eventIds, $member->fresh()->events()->pluck('id')->all());
    }

    public function testRevisionDoesNotMoveEvidenceToDifferentVisit(): void
    {
        $old = 'ISL/QT/26-IX/456R1';
        $new = 'ISL/QT/26-IX/456R2';
        $row = $this->schedule(['no_quotation' => $old]);
        $session = $this->prepare('2026-09-17')->first();
        $member = $this->attendance($session);
        Jadwal::where('id', $row->id)->update(['is_active' => false]);
        $this->schedule(['no_quotation' => $new, 'id_sampling' => 999]);
        $this->service->syncQuotation($old);
        $this->assertSame($old, $session->fresh()->no_quotation);
        $this->assertFalse((bool) $session->fresh()->is_active);
        $this->assertSame(2, $member->events()->count());
        $this->assertSame(0, SamplerTrackingSession::where('no_quotation', $new)->count());
    }


    public function testMultipleTeamsInOneQuotationKeepTheirOwnHistoryAcrossRevisions(): void
    {
        $old = 'ISL/QT/26-IX/777R1';
        $new = 'ISL/QT/26-IX/777R2';
        foreach ([['08:00:00', 10, 'Asep'], ['13:00:00', 20, 'Andik']] as [$time, $id, $name]) {
            $this->schedule(['no_quotation' => $old, 'jam_mulai' => $time, 'userid' => $id, 'sampler' => $name]);
        }
        $this->schedule(['no_quotation' => $old, 'tanggal' => '2026-09-18', 'userid' => 30, 'sampler' => 'Eko']);
        $this->prepare('2026-09-17');
        $this->prepare('2026-09-18');
        $sessions = SamplerTrackingSession::orderBy('id')->get();
        $this->assertCount(3, $sessions);
        $evidence = [];
        foreach ($sessions as $session) {
            $member = $this->attendance($session);
            $evidence[$session->id] = [$member->id, $member->sampler_id, $member->events()->pluck('id')->all()];
        }
        Jadwal::where('no_quotation', $old)->update(['no_quotation' => $new]);
        Jadwal::where('no_quotation', $new)->where('userid', 20)->update(['kategori' => '["Udara - 002","Kebisingan - 003"]', 'durasi' => 2]);
        $this->service->syncQuotation($old);
        $this->service->syncQuotation($new);
        $this->assertSame(3, SamplerTrackingSession::count());
        foreach ($sessions as $session) {
            $current = $session->fresh();
            $member = $current->activeMembers()->firstOrFail();
            $this->assertTrue((bool) $current->is_active);
            $this->assertSame($new, $current->no_quotation);
            $this->assertEquals($evidence[$session->id], [$member->id, $member->sampler_id, $member->events()->pluck('id')->all()]);
            $this->assertEquals($member->sampler_id == 20 ? ['Udara - 002', 'Kebisingan - 003'] : ['Air - 001'], json_decode($current->kategori, true));
        }
        Jadwal::where('no_quotation', $new)->update(['no_quotation' => 'ISL/QT/26-IX/777R3']);
        $this->service->syncQuotation('ISL/QT/26-IX/777R3');
        $this->assertSame(3, SamplerTrackingSession::where('no_quotation', 'ISL/QT/26-IX/777R3')->where('is_active', true)->count());
        $this->assertSame(6, $this->db->getConnection('mysql')->table('sampler_tracking_events')->count());
    }

    public function testRevisionCollisionRollsBackAllTeamsWithoutMovingEvidence(): void
    {
        $old = 'ISL/QT/26-IX/888R1';
        $new = 'ISL/QT/26-IX/888R2';
        $this->schedule(['no_quotation' => $old]);
        $second = $this->schedule(['no_quotation' => $old, 'jam_mulai' => '13:00:00']);
        $sessions = $this->prepare('2026-09-17');
        foreach ($sessions as $session) $this->attendance($session);
        Jadwal::where('no_quotation', $old)->update(['no_quotation' => $new]);
        $method = new \ReflectionMethod($this->service, 'makeTeamKey');
        $method->setAccessible(true);
        SamplerTrackingSession::create([
            'team_key' => $method->invoke($this->service, $second->fresh()),
            'no_quotation' => $new, 'tanggal_sampling' => '2026-09-17', 'is_active' => true,
        ]);
        try {
            $this->service->syncQuotation($old);
            $this->fail('Conflicting destination session must reject revision reconciliation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('jadwal', $exception->errors());
        }
        foreach ($sessions as $session) {
            $this->assertSame($old, $session->fresh()->no_quotation);
            $this->assertSame($session->team_key, $session->fresh()->team_key);
            $this->assertTrue((bool) $session->fresh()->is_active);
            $this->assertSame(2, $session->events()->count());
        }
    }

    private function schedule(array $values = [])
    {
        $id = $this->db->getConnection('mysql')->table('jadwal')->insertGetId(array_merge([
            'id_sampling' => 1, 'no_quotation' => 'Q1', 'tanggal' => '2026-09-17',
            'jam_mulai' => '08:00:00', 'jam_selesai' => '10:00:00', 'kendaraan' => 'B 1',
            'id_cabang' => 1, 'durasi' => 1, 'userid' => 10, 'sampler' => 'A',
            'kategori' => '["Air - 001"]', 'nama_perusahaan' => 'Client',
        ], $values));
        return Jadwal::findOrFail($id);
    }

    private function prepare($date, $samplerJadwal = null)
    {
        $sessions = collect();
        foreach (Jadwal::where('is_active', true)->where('tanggal', $date)->pluck('no_quotation')->unique() as $quotation) {
            $header = PersiapanSampelHeader::where('no_quotation', $quotation)
                ->where('tanggal_sampling', $date)
                ->where('is_active', true)
                ->first();
            if (!$header) {
                $header = new PersiapanSampelHeader();
                $header->no_quotation = $quotation;
                $header->tanggal_sampling = $date;
                $header->is_active = true;
            }
            if ($samplerJadwal !== null) {
                $header->sampler_jadwal = $samplerJadwal;
            }
            $header->save();
            $sessions = $sessions->merge($this->service->syncByPersiapanHeader($header));
        }
        return $sessions;
    }

    private function attendance($session)
    {
        $member = $session->activeMembers()->firstOrFail();
        foreach (['checkin', 'checkout'] as $type) {
            $this->db->getConnection('mysql')->table('sampler_tracking_events')->insert([
                'sampler_tracking_session_id' => $session->id,
                'sampler_tracking_member_id' => $member->id,
                'triggered_by_member_id' => $member->id,
                'event_type' => $type, 'event_at' => '2026-09-17 08:30:00',
                'photo' => 'existing-proof.jpg',
            ]);
        }
        return $member;
    }

    public function testCancellingLastScheduleDeactivatesSessionAndPreservesProof(): void
    {
        $row = $this->schedule();
        $session = $this->prepare('2026-09-17')->first();
        $member = $this->attendance($session);
        $before = $this->service->snapshotSchedules('Q1');
        $row->is_active = false;
        $row->save();
        $this->service->syncAfterScheduleVoid('Q1', $before);
        $this->assertFalse((bool) $session->fresh()->is_active);
        $this->assertCount(2, $member->events);
        $this->assertCount(0, $this->service->listByDate('2026-09-17'));
    }

    public function testEditSameDayTimeAndVehicleKeepsSessionMemberAndAttendanceIds(): void
    {
        $row = $this->schedule();
        $session = $this->prepare('2026-09-17')->first();
        $member = $this->attendance($session);
        $eventIds = $member->events()->pluck('id')->all();
        $before = $this->service->snapshotSchedules('Q1');
        $row->jam_mulai = '09:00:00';
        $row->kendaraan = 'B 2';
        $row->save();
        $this->service->syncScheduleEdit($before, 'Q1');
        $this->assertSame(1, SamplerTrackingSession::where('is_active', true)->count());
        $this->assertSame('2026-09-17', $session->fresh()->tanggal_sampling);
        $this->assertSame('B 2', $session->fresh()->kendaraan);
        $this->assertSame($member->id, $session->activeMembers()->first()->id);
        $this->assertSame($eventIds, $member->events()->pluck('id')->all());
        $this->assertSame('existing-proof.jpg', $member->events()->first()->photo);
        $this->assertCount(1, $this->service->listByDate('2026-09-17'));
    }

    public function testAddingTeammateOnSameDayStillCopiesDeparture(): void
    {
        $this->schedule(['userid' => 166, 'sampler' => 'Hafizh']);
        $session = $this->prepare('2026-09-17')->first();
        $hafizh = $session->activeMembers()->firstOrFail();
        $this->db->getConnection('mysql')->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $session->id,
            'sampler_tracking_member_id' => $hafizh->id,
            'triggered_by_member_id' => $hafizh->id,
            'event_type' => 'departure',
            'event_at' => '2026-09-17 05:58:56',
            'is_auto' => 0,
        ]);
        $before = $this->service->snapshotSchedules('Q1');
        $this->schedule(['userid' => 1064, 'sampler' => 'Muhamad Rizky']);
        $this->service->syncScheduleEdit($before, 'Q1');
        $rizky = $session->fresh()->activeMembers()->where('sampler_name', 'Muhamad Rizky')->firstOrFail();
        $copied = $rizky->events()->firstOrFail();
        $this->assertTrue((bool) $session->fresh()->is_active);
        $this->assertEquals($session->id, $rizky->sampler_tracking_session_id);
        $this->assertSame('departure', $copied->event_type);
        $this->assertSame('2026-09-17 05:58:56', $copied->event_at);
        $this->assertEquals(1, $copied->is_auto);
        $this->assertEquals($hafizh->id, $copied->triggered_by_member_id);
    }

    public function testRescheduleToAnotherDateDoesNotCopyOldDepartureToNewTeam(): void
    {
        $this->schedule(['userid' => 166, 'sampler' => 'Hafizh']);
        $session = $this->prepare('2026-09-17')->first();
        $hafizh = $session->activeMembers()->firstOrFail();
        $this->db->getConnection('mysql')->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $session->id,
            'sampler_tracking_member_id' => $hafizh->id,
            'triggered_by_member_id' => $hafizh->id,
            'event_type' => 'departure',
            'event_at' => '2026-09-17 05:58:56',
            'is_auto' => 0,
        ]);
        $before = $this->service->snapshotSchedules('Q1');
        Jadwal::query()->update(['is_active' => false]);
        $this->schedule(['tanggal' => '2026-09-19', 'userid' => 166, 'sampler' => 'Hafizh']);
        $this->schedule(['tanggal' => '2026-09-19', 'userid' => 1064, 'sampler' => 'Muhamad Rizky']);
        $this->prepare('2026-09-19');
        $this->service->syncScheduleEdit($before, 'Q1');

        $this->assertFalse((bool) $session->fresh()->is_active);
        $this->assertSame('2026-09-17', $session->fresh()->tanggal_sampling);
        $this->assertSame(1, $hafizh->events()->where('event_type', 'departure')->count());

        $newSession = SamplerTrackingSession::where('is_active', true)
            ->whereDate('tanggal_sampling', '2026-09-19')
            ->firstOrFail();
        $this->assertNotEquals($session->id, $newSession->id);
        $rizky = $newSession->activeMembers()->where('sampler_name', 'Muhamad Rizky')->firstOrFail();
        $this->assertSame(0, $rizky->events()->count());
        $this->assertSame(0, $newSession->events()->count());
    }

    public function testEditSamplingDateCreatesNewActivityAndDeactivatesOldSession(): void
    {
        $this->schedule();
        $session = $this->prepare('2026-09-17')->first();
        $member = $this->attendance($session);
        $eventIds = $member->events()->pluck('id')->all();
        $this->db->getConnection('mysql')->transaction(function () {
            $before = $this->service->snapshotSchedules('Q1');
            Jadwal::query()->update(['is_active' => false]);
            $this->schedule(['tanggal' => '2026-09-18', 'jam_mulai' => '09:00:00', 'kendaraan' => 'B 2']);
            $this->service->syncScheduleEdit($before, 'Q1');
        });
        $this->assertSame(2, SamplerTrackingSession::count());
        $this->assertFalse((bool) $session->fresh()->is_active);
        $this->assertSame('2026-09-17', $session->fresh()->tanggal_sampling);
        $this->assertSame($eventIds, $member->events()->pluck('id')->all());
        $newSession = SamplerTrackingSession::where('is_active', true)
            ->whereDate('tanggal_sampling', '2026-09-18')->firstOrFail();
        $this->assertNotEquals($session->id, $newSession->id);
        $this->assertSame('B 2', $newSession->kendaraan);
        $this->assertSame(0, $newSession->events()->count());
        $this->assertCount(1, $this->service->listByDate('2026-09-18'));
        $this->assertCount(0, $this->service->listByDate('2026-09-17'));
    }

    public function testSavingPreparationForOneSamplerDoesNotRemoveOtherTeamMembers(): void
    {
        $this->schedule();
        $this->schedule(['userid' => 20, 'sampler' => 'B']);
        $session = $this->prepare('2026-09-17')->first();
        $memberA = $this->attendance($session);
        $originalEventIds = $memberA->events()->pluck('id')->all();
        $header = new PersiapanSampelHeader();
        $header->no_quotation = 'Q1';
        $header->tanggal_sampling = '2026-09-17';
        $header->sampler_jadwal = 'A';
        $this->service->syncByPersiapanHeader($header);
        $memberB = $session->activeMembers()->where('sampler_name', 'B')->firstOrFail();
        $this->assertSame(2, $session->activeMembers()->count());
        $this->assertSame($originalEventIds, $memberA->fresh()->events()->pluck('id')->all());
        $this->assertSame(['checkin', 'checkout'], $memberA->events()->orderBy('event_type')->pluck('event_type')->all());
        $this->assertSame(2, $memberB->events()->count());
        $this->assertEquals(1, $memberB->events()->first()->is_auto);
        $this->assertStringContainsString('sumber event #', (string) $memberB->events()->first()->note);
        $this->assertSame(4, $session->events()->count());
        $this->service->syncByPersiapanHeader($header);
        $this->assertSame(4, $session->events()->count());
    }

    public function testCorrectingOriginalSamplerCopiesTeamAttendanceWithoutDeletingOriginal(): void
    {
        $this->schedule();
        $session = $this->prepare('2026-09-17')->first();
        $oldMember = $this->attendance($session);
        $before = $this->service->snapshotSchedules('Q1');
        Jadwal::query()->update(['is_active' => false]);
        $this->schedule(['userid' => 20, 'sampler' => 'B']);
        $this->service->syncScheduleEdit($before, 'Q1');
        $this->assertFalse((bool) $oldMember->fresh()->is_active);
        $this->assertSame(2, $oldMember->events()->count());
        $newMember = $session->activeMembers()->firstOrFail();
        $this->assertSame('B', $newMember->sampler_name);
        $this->assertSame(2, $newMember->events()->count());
        $this->assertEquals(1, $newMember->events()->first()->is_auto);
        $this->assertEquals($oldMember->id, $newMember->events()->first()->triggered_by_member_id);
    }

    public function testQuotationSyncDoesNotDeactivateOtherQuotations(): void
    {
        $row = $this->schedule();
        $this->schedule(['no_quotation' => 'Q2', 'userid' => 20, 'sampler' => 'B']);
        $this->prepare('2026-09-17');
        $row->is_active = false;
        $row->save();
        $this->service->syncQuotation('Q1');
        $this->assertEquals(0, SamplerTrackingSession::where('no_quotation', 'Q1')->first()->is_active);
        $this->assertEquals(1, SamplerTrackingSession::where('no_quotation', 'Q2')->first()->is_active);
    }

    public function testInactiveSessionRejectsAnEventFromAnAlreadyOpenPage(): void
    {
        $this->schedule();
        $session = $this->prepare('2026-09-17')->first();
        $member = $session->activeMembers()->first();
        $session->is_active = false;
        $session->save();
        $this->expectException(ValidationException::class);
        $this->service->storeEvent(['member_id' => $member->id, 'event_type' => 'departure']);
    }

    public function testInactiveSourceScheduleRejectsEventEvenBeforeReconciliation(): void
    {
        $row = $this->schedule();
        $session = $this->prepare('2026-09-17')->first();
        $member = $session->activeMembers()->first();
        $row->is_active = false;
        $row->save();
        $this->expectException(ValidationException::class);
        $this->service->storeEvent(['member_id' => $member->id, 'event_type' => 'departure']);
    }

    public function testConflictingEditRollsBackWithoutLosingAttendance(): void
    {
        $first = $this->schedule();
        $this->schedule(['jam_mulai' => '13:00:00']);
        $sessions = $this->prepare('2026-09-17');
        $member = $this->attendance($sessions->first());
        try {
            $this->db->getConnection('mysql')->transaction(function () use ($first) {
                $before = $this->service->snapshotSchedules('Q1');
                $first->jam_mulai = '13:00:00';
                $first->save();
                $this->service->syncScheduleEdit($before, 'Q1');
            });
            $this->fail('A different visit must not absorb existing attendance.');
        } catch (ValidationException $exception) {
            $this->assertSame('08:00:00', $first->fresh()->jam_mulai);
            $this->assertSame(2, SamplerTrackingSession::where('is_active', true)->count());
            $this->assertSame(2, $member->events()->count());
        }
    }

    public function testParentReplacementRetainsPartialVisitAttendance(): void
    {
        $parent = $this->schedule();
        $partial = $this->schedule(['parsial' => $parent->id, 'tanggal' => '2026-09-18']);
        $this->prepare('2026-09-17');
        $this->prepare('2026-09-18');
        $partialSession = SamplerTrackingSession::where('tanggal_sampling', '2026-09-18')->firstOrFail();
        $member = $this->attendance($partialSession);
        $before = $this->service->snapshotSchedules('Q1');
        $parent->is_active = false;
        $parent->save();
        $newParent = $this->schedule(['kendaraan' => 'B 2']);
        $partial->parsial = $newParent->id;
        $partial->save();
        $this->service->syncScheduleEdit($before, 'Q1');
        $this->assertSame(2, SamplerTrackingSession::count());
        $this->assertEquals($newParent->id, $partialSession->fresh()->parsial);
        $this->assertSame(2, $member->events()->count());
    }

    public function testNewVisitAtCancelledTimeDoesNotInheritOldAttendance(): void
    {
        $row = $this->schedule();
        $oldSession = $this->prepare('2026-09-17')->first();
        $oldMember = $this->attendance($oldSession);
        $row->is_active = false;
        $row->save();
        $this->service->syncQuotation('Q1');
        $before = $this->service->snapshotSchedules('Q1');
        $this->schedule();
        $this->service->syncScheduleCreation($before, 'Q1');
        $this->assertSame(0, SamplerTrackingSession::where('is_active', true)->count());
        $this->prepare('2026-09-17');
        $newSession = SamplerTrackingSession::where('is_active', true)->firstOrFail();
        $this->assertNotEquals($oldSession->id, $newSession->id);
        $this->assertSame(0, $newSession->events()->count());
        $this->assertFalse((bool) $oldSession->fresh()->is_active);
        $this->assertSame(2, $oldMember->events()->count());
    }

    public function testAddingAPartialVisitDoesNotResetExistingVisitOrMovementGroup(): void
    {
        $parent = $this->schedule();
        $session = $this->prepare('2026-09-17')->first();
        $member = $this->attendance($session);
        $member->current_movement_group = 'MANUAL-GROUP';
        $member->save();
        $before = $this->service->snapshotSchedules('Q1');
        $this->schedule(['parsial' => $parent->id, 'tanggal' => '2026-09-18']);
        $this->service->syncScheduleCreation($before, 'Q1');
        $this->assertSame(1, SamplerTrackingSession::where('is_active', true)->count());
        $this->prepare('2026-09-18');
        $this->assertSame(2, SamplerTrackingSession::where('is_active', true)->count());
        $this->assertSame(2, $member->events()->count());
        $this->assertSame('MANUAL-GROUP', $member->fresh()->current_movement_group);
        $this->assertTrue((bool) $session->fresh()->is_active);
        $this->assertSame(0, SamplerTrackingSession::where('tanggal_sampling', '2026-09-18')->first()->events()->count());
    }

    public function testPreparationAfterScheduleChangeReconcilesPreviousDateWithoutTouchingOtherQuotation(): void
    {
        $row = $this->schedule();
        $this->schedule(['no_quotation' => 'Q2']);
        $this->prepare('2026-09-17');
        $before = $this->service->snapshotSchedules('Q1');
        $row->tanggal = '2026-09-18';
        $row->save();
        $this->service->syncScheduleEdit($before, 'Q1');
        $header = new PersiapanSampelHeader();
        $header->no_quotation = 'Q1';
        $header->tanggal_sampling = '2026-09-17';
        $header->sampler_jadwal = 'Old sampler name';
        $this->service->syncByPersiapanHeader($header);
        $this->assertSame(2, SamplerTrackingSession::where('is_active', true)->count());
        $this->assertSame('2026-09-18', SamplerTrackingSession::where('no_quotation', 'Q1')->where('is_active', true)->value('tanggal_sampling'));
        $this->assertSame('2026-09-17', SamplerTrackingSession::where('no_quotation', 'Q2')->where('is_active', true)->value('tanggal_sampling'));
    }

    public function testActiveScheduleStillAcceptsDepartureAfterSynchronization(): void
    {
        $this->schedule();
        $session = $this->prepare('2026-09-17')->first();
        $member = $session->activeMembers()->firstOrFail();
        $events = $this->service->storeEvent(['member_id' => $member->id, 'event_type' => 'departure']);
        $this->assertCount(1, $events);
        $this->assertSame('departure', $member->events()->first()->event_type);
        $this->assertEquals($member->id, $events->first()->triggered_by_member_id);
    }

    public function testScheduleCreationEditAndManualSyncCannotCreateTrackingBeforePreparation(): void
    {
        $before = $this->service->snapshotSchedules('Q1');
        $row = $this->schedule();
        $this->service->syncScheduleCreation($before, 'Q1');
        $this->service->sync('2026-09-17');
        $this->service->syncQuotation('Q1');
        $before = $this->service->snapshotSchedules('Q1');
        $row->jam_mulai = '09:00:00';
        $row->save();
        $this->service->syncScheduleEdit($before, 'Q1');
        $this->assertSame(0, SamplerTrackingSession::count());
        $this->assertSame(0, SamplerTrackingMember::count());
        $this->prepare('2026-09-17');
        $this->assertSame(1, SamplerTrackingSession::count());
        $this->assertSame(1, SamplerTrackingMember::count());
    }

    public function testPreparationOnlyCreatesItsTeamAndDateButIncludesAllTeamMembers(): void
    {
        $this->schedule(['sampler' => 'Asep']);
        $this->schedule(['userid' => 20, 'sampler' => 'Andik']);
        $this->schedule(['userid' => 30, 'sampler' => 'Other', 'jam_mulai' => '13:00:00']);
        $this->schedule(['tanggal' => '2026-09-18', 'sampler' => 'Asep']);
        $this->prepare('2026-09-17', 'Asep');
        $this->assertSame(1, SamplerTrackingSession::count());
        $this->assertSame(['Andik', 'Asep'], SamplerTrackingMember::orderBy('sampler_name')->pluck('sampler_name')->all());
        $this->service->sync('2026-09-18');
        $this->assertSame(1, SamplerTrackingSession::count());
    }

    public function testMultiDayParsialScheduleCreatesOneActiveSessionPerDate(): void
    {
        $parent = $this->schedule(['tanggal' => '2026-09-28', 'kategori' => '["Air - 001","Air - 002"]']);
        $this->schedule([
            'parsial' => $parent->id,
            'tanggal' => '2026-09-29',
            'kategori' => '["Air - 004","Air - 006"]',
        ]);
        $this->schedule([
            'parsial' => $parent->id,
            'tanggal' => '2026-09-30',
            'kategori' => '["Air - 007","Air - 008"]',
        ]);
        $this->assertSame(0, SamplerTrackingSession::count());
        $this->prepare('2026-09-28');
        $this->prepare('2026-09-29');
        $this->prepare('2026-09-30');
        $this->assertSame(3, SamplerTrackingSession::where('is_active', true)->count());
        $this->assertSame(
            ['2026-09-28', '2026-09-29', '2026-09-30'],
            SamplerTrackingSession::where('is_active', true)->orderBy('tanggal_sampling')->pluck('tanggal_sampling')->all()
        );
    }

    public function testRevisedQuotationWithoutReOrderSyncsDocumentOnExistingSession(): void
    {
        $old = 'ISL/QT/26-IX/011551';
        $new = 'ISL/QT/26-IX/011551R1';
        $row = $this->schedule(['no_quotation' => $old, 'tanggal' => '2026-09-30', 'id_sampling' => 38103]);
        $this->db->getConnection('mysql')->table('order_header')->insert([
            'no_document' => $old,
            'no_order' => 'ESTX012619',
            'is_active' => 1,
        ]);
        $this->prepare('2026-09-30');
        $keeper = SamplerTrackingSession::where('no_quotation', $old)->firstOrFail();
        Jadwal::where('id', $row->id)->update([
            'no_quotation' => $new,
            'kategori' => '["Air Limbah Domestik - 007","Air Limbah Domestik - 008","Air Limbah Domestik - 009"]',
        ]);
        PersiapanSampelHeader::where('no_quotation', $old)->update(['no_quotation' => $new]);
        $before = $this->service->snapshotSchedules($new);
        $this->service->syncScheduleEdit($before, $new);
        $keeper->refresh();
        $this->assertSame($new, $keeper->no_quotation);
        $this->assertSame('ESTX012619', $keeper->no_order);
        $this->assertSame(1, SamplerTrackingSession::where('is_active', true)->count());
        $this->assertSame(0, SamplerTrackingSession::where('is_active', true)->where('no_quotation', $old)->count());
    }

    public function testRepeatedSyncKeepsAttendanceAndDoesNotDuplicateSessionOrMembers(): void
    {
        $this->schedule();
        $session = $this->prepare('2026-09-17')->first();
        $member = $this->attendance($session);
        $ids = $member->events()->pluck('id')->all();
        $this->service->syncQuotation('Q1');
        $this->service->sync('2026-09-17');
        $this->assertSame(1, SamplerTrackingSession::count());
        $this->assertSame(1, SamplerTrackingMember::count());
        $this->assertSame($ids, $member->events()->pluck('id')->all());
    }

    public function testAsepAndAndikCorrectedToAsepAndEkoInheritsAsepsCheckinOnce(): void
    {
        $this->schedule(['sampler' => 'Asep']);
        $andikSchedule = $this->schedule(['userid' => 20, 'sampler' => 'Andik']);
        $session = $this->prepare('2026-09-17')->first();
        $asep = $this->attendance($session);
        $asep->events()->where('event_type', 'checkout')->delete();
        $source = $asep->events()->firstOrFail();
        $before = $this->service->snapshotSchedules('Q1');
        $andikSchedule->userid = 30;
        $andikSchedule->sampler = 'Eko';
        $andikSchedule->save();
        $this->service->syncScheduleEdit($before, 'Q1');
        $eko = $session->activeMembers()->where('sampler_name', 'Eko')->firstOrFail();
        $event = $eko->events()->firstOrFail();
        $this->assertSame('checkin', $event->event_type);
        $this->assertEquals($source->event_at, $event->event_at);
        $this->assertSame($source->photo, $event->photo);
        $this->assertEquals($asep->id, $event->triggered_by_member_id);
        $this->assertEquals(1, $event->is_auto);
        $this->assertStringContainsString('sumber event #' . $source->id, $event->note);
        $this->assertSame(0, $session->activeMembers()->where('sampler_name', 'Andik')->count());
        $before = $this->service->snapshotSchedules('Q1');
        $andikSchedule->durasi = 2;
        $andikSchedule->save();
        $this->service->syncScheduleEdit($before, 'Q1');
        $this->service->syncQuotation('Q1');
        $this->assertSame(1, $eko->events()->count());
        $this->assertSame(1, $asep->events()->count());
    }

    public function testCorrectedMemberWithLongerDurationDoesNotInheritEarlyCheckout(): void
    {
        $this->schedule(['sampler' => 'Asep']);
        $row = $this->schedule(['userid' => 20, 'sampler' => 'Andik']);
        $session = $this->prepare('2026-09-17')->first();
        $this->attendance($session);
        $before = $this->service->snapshotSchedules('Q1');
        $row->userid = 30;
        $row->sampler = 'Eko';
        $row->durasi_personal = 2;
        $row->save();
        $this->service->syncScheduleEdit($before, 'Q1');
        $eko = $session->activeMembers()->where('sampler_name', 'Eko')->firstOrFail();
        $this->assertSame(['checkin'], $eko->events()->pluck('event_type')->all());
    }

    public function testBlockedTeammateStillReceivesAutoEventAndTeamLockNotice(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-09-27 08:00:00', 'Asia/Jakarta'));
        $this->schedule(['tanggal' => '2026-09-27', 'userid' => 10, 'sampler' => 'Geo']);
        $this->schedule(['tanggal' => '2026-09-27', 'userid' => 20, 'sampler' => 'Rizki']);
        $session = $this->prepare('2026-09-27')->firstOrFail();
        $geo = $session->activeMembers()->where('sampler_id', 10)->firstOrFail();
        $rizki = $session->activeMembers()->where('sampler_id', 20)->firstOrFail();
        $this->db->getConnection('mysql')->table('sampler_tracking_troubles')->insert([
            'sampler_id' => 20,
            'tracking_session_id' => $session->id,
            'activity_date' => '2026-09-21',
            'is_clear' => 0,
            'created_at' => '2026-09-27 07:00:00',
            'updated_at' => '2026-09-27 07:00:00',
        ]);
        Container::getInstance()->instance(\App\Services\NotificationFdlService::class, new class {
            public function sendToUserId($userId, $title, $message)
            {
            }
        });

        $events = $this->service->storeEvent(['member_id' => $geo->id, 'event_type' => 'departure']);
        $this->assertSame(2, $events->count());
        $auto = $rizki->events()->where('event_type', 'departure')->firstOrFail();
        $this->assertEquals(1, $auto->is_auto);
        $this->assertEquals($geo->id, $auto->triggered_by_member_id);
        $notice = $this->service->consumeTeamLockNotice();
        $this->assertNotNull($notice);
        $this->assertStringContainsString('Rizki', $notice);
        $this->assertStringContainsString('terkunci', $notice);
    }

    public function testTeammateOpenCheckinElsewhereDoesNotBlockActorCheckin(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-11-16 09:00:00', 'Asia/Jakarta'));
        $connection = $this->db->getConnection('mysql');
        if (!$connection->getSchemaBuilder()->hasColumn('order_header', 'id_pelanggan')) {
            $connection->getSchemaBuilder()->table('order_header', function (Blueprint $table) {
                $table->integer('id_pelanggan')->nullable();
            });
        }

        $connection->table('sampling_plan')->insert(['id' => 2, 'no_quotation' => 'Q2']);
        $connection->table('order_header')->insert([
            ['no_document' => 'Q1', 'no_order' => 'O1', 'id_pelanggan' => 801, 'is_active' => true],
            ['no_document' => 'Q2', 'no_order' => 'O2', 'id_pelanggan' => 802, 'is_active' => true],
        ]);
        $this->schedule([
            'tanggal' => '2026-11-16',
            'userid' => 1237,
            'sampler' => 'Fath Ramadany Budiono',
            'nama_perusahaan' => 'AICHI TEX INDONESIA, PT',
            'durasi' => 2,
            'durasi_personal' => 2,
        ]);
        $this->schedule([
            'tanggal' => '2026-11-16',
            'no_quotation' => 'Q2',
            'id_sampling' => 2,
            'userid' => 44,
            'sampler' => 'Agung Widianto',
            'nama_perusahaan' => 'INDO SUKSES SENTRA USAHA, PT',
            'durasi' => 2,
            'durasi_personal' => 2,
        ]);
        $this->schedule([
            'tanggal' => '2026-11-16',
            'no_quotation' => 'Q2',
            'id_sampling' => 2,
            'userid' => 1237,
            'sampler' => 'Fath Ramadany Budiono',
            'nama_perusahaan' => 'INDO SUKSES SENTRA USAHA, PT',
            'durasi' => 2,
            'durasi_personal' => 2,
        ]);

        $sessions = $this->prepare('2026-11-16');
        $aichi = $sessions->firstWhere('nama_perusahaan', 'AICHI TEX INDONESIA, PT');
        $indo = $sessions->firstWhere('nama_perusahaan', 'INDO SUKSES SENTRA USAHA, PT');
        $this->assertNotNull($aichi);
        $this->assertNotNull($indo);

        $fathAichi = $aichi->activeMembers()->where('sampler_id', 1237)->firstOrFail();
        $agung = $indo->activeMembers()->where('sampler_id', 44)->firstOrFail();
        $fathIndo = $indo->activeMembers()->where('sampler_id', 1237)->firstOrFail();

        foreach (['departure', 'checkin'] as $type) {
            $this->service->storeEvent(['member_id' => $fathAichi->id, 'event_type' => $type]);
        }
        $this->service->storeEvent(['member_id' => $agung->id, 'event_type' => 'departure']);

        $events = $this->service->storeEvent([
            'member_id' => $agung->id,
            'event_type' => 'checkin',
        ]);
        $this->assertTrue($events->contains(function ($event) use ($agung) {
            return (int) $event->sampler_tracking_member_id === (int) $agung->id
                && $event->event_type === 'checkin';
        }));
        $this->assertSame(0, $fathIndo->events()->where('event_type', 'checkin')->count());
        $this->assertSame(1, $fathAichi->events()->where('event_type', 'checkin')->count());
    }

    public function testManagerOpenActivityAllowsCheckinWhileLongerShiftStillCheckedIn(): void
    {
        $connection = $this->db->getConnection('mysql');
        if (!$connection->getSchemaBuilder()->hasColumn('order_header', 'id_pelanggan')) {
            $connection->getSchemaBuilder()->table('order_header', function (Blueprint $table) {
                $table->integer('id_pelanggan')->nullable();
            });
        }

        $session24h = SamplerTrackingSession::create([
            'team_key' => 'open-24h',
            'tanggal_sampling' => '2026-09-17',
            'nama_perusahaan' => 'PT Alpha',
            'no_order' => 'ORD-A',
            'durasi' => '1 x 24 Jam',
            'is_active' => true,
        ]);
        $member24h = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $session24h->id,
            'sampler_id' => 10,
            'sampler_name' => 'A',
            'effective_duration' => 2,
            'is_active' => true,
        ]);

        $sessionSesaat = SamplerTrackingSession::create([
            'team_key' => 'open-sesaat',
            'tanggal_sampling' => '2026-09-17',
            'nama_perusahaan' => 'PT Beta',
            'no_order' => 'ORD-B',
            'durasi' => 'Sesaat',
            'is_active' => true,
        ]);
        $memberSesaat = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $sessionSesaat->id,
            'sampler_id' => 10,
            'sampler_name' => 'A',
            'effective_duration' => 0,
            'is_active' => true,
        ]);

        $connection->table('order_header')->insert([
            ['no_document' => 'Q-A', 'no_order' => 'ORD-A', 'id_pelanggan' => 101, 'is_active' => true],
            ['no_document' => 'Q-B', 'no_order' => 'ORD-B', 'id_pelanggan' => 202, 'is_active' => true],
        ]);

        foreach (['departure', 'checkin'] as $type) {
            $connection->table('sampler_tracking_events')->insert([
                'sampler_tracking_session_id' => $session24h->id,
                'sampler_tracking_member_id' => $member24h->id,
                'event_type' => $type,
                'event_at' => '2026-09-17 07:00:00',
            ]);
        }

        $openService = new \App\Services\SamplerTrackingActivityOpenService();
        $state = $openService->parallelCheckinState($memberSesaat, $sessionSesaat, $this->service->listByDate('2026-09-17', 10));
        $this->assertTrue($state['blocked']);

        $connection->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $sessionSesaat->id,
            'sampler_tracking_member_id' => $memberSesaat->id,
            'event_type' => 'departure',
            'event_at' => '2026-09-17 07:30:00',
        ]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        try {
            $this->service->storeEvent([
                'member_id' => $memberSesaat->id,
                'event_type' => 'checkin',
                'event_at' => '2026-09-17 08:00:00',
            ]);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first();
            $this->assertStringContainsString('check out', strtolower((string) $message));
            throw $exception;
        }
    }

    public function testOpenActivityGrantBypassesParallelCheckinLock(): void
    {
        $connection = $this->db->getConnection('mysql');
        if (!$connection->getSchemaBuilder()->hasColumn('order_header', 'id_pelanggan')) {
            $connection->getSchemaBuilder()->table('order_header', function (Blueprint $table) {
                $table->integer('id_pelanggan')->nullable();
            });
        }

        $session24h = SamplerTrackingSession::create([
            'team_key' => 'grant-24h',
            'tanggal_sampling' => '2026-09-17',
            'nama_perusahaan' => 'PT Alpha',
            'no_order' => 'ORD-A2',
            'is_active' => true,
        ]);
        $member24h = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $session24h->id,
            'sampler_id' => 10,
            'sampler_name' => 'A',
            'effective_duration' => 2,
            'is_active' => true,
        ]);

        $sessionSesaat = SamplerTrackingSession::create([
            'team_key' => 'grant-sesaat',
            'tanggal_sampling' => '2026-09-17',
            'nama_perusahaan' => 'PT Beta',
            'no_order' => 'ORD-B2',
            'is_active' => true,
        ]);
        $memberSesaat = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $sessionSesaat->id,
            'sampler_id' => 10,
            'sampler_name' => 'A',
            'effective_duration' => 0,
            'is_active' => true,
        ]);

        $connection->table('order_header')->insert([
            ['no_document' => 'Q-A2', 'no_order' => 'ORD-A2', 'id_pelanggan' => 301, 'is_active' => true],
            ['no_document' => 'Q-B2', 'no_order' => 'ORD-B2', 'id_pelanggan' => 302, 'is_active' => true],
        ]);

        foreach (['departure', 'checkin'] as $type) {
            $connection->table('sampler_tracking_events')->insert([
                'sampler_tracking_session_id' => $session24h->id,
                'sampler_tracking_member_id' => $member24h->id,
                'event_type' => $type,
                'event_at' => '2026-09-17 07:00:00',
            ]);
        }

        $connection->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $sessionSesaat->id,
            'sampler_tracking_member_id' => $memberSesaat->id,
            'event_type' => 'departure',
            'event_at' => '2026-09-17 07:30:00',
        ]);

        $openService = new \App\Services\SamplerTrackingActivityOpenService();
        $openService->open($memberSesaat->id, 601, 'Buka sesaat di pagi hari');

        $events = $this->service->storeEvent([
            'member_id' => $memberSesaat->id,
            'event_type' => 'checkin',
            'event_at' => '2026-09-17 08:00:00',
        ]);
        $this->assertTrue($events->contains(function ($event) {
            return $event->event_type === 'checkin';
        }));
    }

    public function testGroupedMonitorOffersOnlyBlockedSesaatMembers(): void
    {
        $connection = $this->db->getConnection('mysql');
        $schema = $connection->getSchemaBuilder();
        if (!$schema->hasColumn('order_header', 'id_pelanggan')) {
            $schema->table('order_header', function (Blueprint $table) {
                $table->integer('id_pelanggan')->nullable();
            });
        }
        $schema->dropIfExists('sampler_tracking_activity_opens');
        (new \CreateSamplerTrackingActivityOpens())->up();
        $schema->create('master_karyawan', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nama_lengkap');
        });

        $date = '2026-09-19';
        $pending = [];
        foreach ([['ORD-LONG', 2, 501], ['ORD-SAME', 0, 501], ['ORD-TARGET', 0, 502]] as [$order, $duration, $customer]) {
            $session = SamplerTrackingSession::create([
                'team_key' => $order,
                'tanggal_sampling' => $date,
                'nama_perusahaan' => 'Pelanggan ' . $customer,
                'no_order' => $order,
                'is_active' => true,
            ]);
            $connection->table('order_header')->insert([
                'no_document' => 'QT-' . $order,
                'no_order' => $order,
                'id_pelanggan' => $customer,
                'is_active' => true,
            ]);
            foreach ([10 => 'A', 20 => 'B'] as $samplerId => $name) {
                $member = SamplerTrackingMember::create([
                    'sampler_tracking_session_id' => $session->id,
                    'sampler_id' => $samplerId,
                    'sampler_name' => $name,
                    'effective_duration' => $duration,
                    'is_active' => true,
                ]);
                if ($order === 'ORD-TARGET') {
                    $pending[] = $member;
                    continue;
                }
                $connection->table('sampler_tracking_events')->insert([
                    'sampler_tracking_session_id' => $session->id,
                    'sampler_tracking_member_id' => $member->id,
                    'event_type' => 'checkin',
                    'event_at' => $date . ' 08:00:00',
                ]);
            }
        }

        $rows = $this->service->listTrackingRows($date)['data'];
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('ORD-LONG', $row['session']->no_order);
        $this->assertSame(array_map(fn ($member) => $member->id, $pending), array_column($row['open_activity_targets'], 'member_id'));
        $this->assertSame(['ORD-TARGET', 'ORD-TARGET'], array_column($row['open_activity_targets'], 'no_order'));

        $openService = new \App\Services\SamplerTrackingActivityOpenService();
        $openService->open($pending[0]->id, 601, 'Buka penugasan sesaat');
        $targets = $this->service->listTrackingRows($date)['data']->first()['open_activity_targets'];
        $this->assertSame([$pending[1]->id], array_column($targets, 'member_id'));

        $connection->table('sampler_tracking_events')->insert([
            'sampler_tracking_session_id' => $pending[1]->sampler_tracking_session_id,
            'sampler_tracking_member_id' => $pending[1]->id,
            'event_type' => 'checkin',
            'event_at' => $date . ' 09:00:00',
        ]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->expectExceptionMessage('Sampler sudah check-in pada penugasan ini.');
        $openService->open($pending[1]->id, 601, 'Permintaan dari daftar lama');
    }

    public function testOpenActivityIconHiddenWhenAllAssignmentsAreSesaat(): void
    {
        $connection = $this->db->getConnection('mysql');
        if (!$connection->getSchemaBuilder()->hasColumn('order_header', 'id_pelanggan')) {
            $connection->getSchemaBuilder()->table('order_header', function (Blueprint $table) {
                $table->integer('id_pelanggan')->nullable();
            });
        }

        foreach (['ORD-S1', 'ORD-S2'] as $index => $order) {
            $session = SamplerTrackingSession::create([
                'team_key' => 'all-sesaat-' . $index,
                'tanggal_sampling' => '2026-09-19',
                'nama_perusahaan' => 'PT Sesaat ' . ($index + 1),
                'no_order' => $order,
                'is_active' => true,
            ]);
            SamplerTrackingMember::create([
                'sampler_tracking_session_id' => $session->id,
                'sampler_id' => 10,
                'sampler_name' => 'A',
                'effective_duration' => 0,
                'is_active' => true,
            ]);
        }

        $connection->table('order_header')->insert([
            ['no_document' => 'Q-S1', 'no_order' => 'ORD-S1', 'id_pelanggan' => 501, 'is_active' => true],
            ['no_document' => 'Q-S2', 'no_order' => 'ORD-S2', 'id_pelanggan' => 502, 'is_active' => true],
        ]);

        $rows = $this->service->listTrackingRows('2026-09-19', 10)['data'];
        foreach ($rows as $row) {
            $this->assertNotTrue($row['can_open_parallel_activity'] ?? false);
            $this->assertSame([], $row['open_activity_targets']);
        }
    }

    public function testOpenActivityRejectedForNonSesaatTarget(): void
    {
        $connection = $this->db->getConnection('mysql');
        $connection->getSchemaBuilder()->dropIfExists('sampler_tracking_activity_opens');
        (new \CreateSamplerTrackingActivityOpens())->up();

        $session8h = SamplerTrackingSession::create([
            'team_key' => 'open-8h',
            'tanggal_sampling' => '2026-09-18',
            'nama_perusahaan' => 'PT Gamma',
            'no_order' => 'ORD-8H',
            'is_active' => true,
        ]);
        $member8h = SamplerTrackingMember::create([
            'sampler_tracking_session_id' => $session8h->id,
            'sampler_id' => 10,
            'sampler_name' => 'A',
            'effective_duration' => 1,
            'is_active' => true,
        ]);

        $openService = new \App\Services\SamplerTrackingActivityOpenService();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->expectExceptionMessage('Open activity hanya untuk penugasan sesaat.');

        try {
            $openService->open($member8h->id, 601, 'Coba buka 8 jam');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
            throw $exception;
        }
    }

    public function testSharedParsialSameVisitSlotKeepsSeparateTeamSessions(): void
    {
        $parent = $this->schedule([
            'parsial' => null,
            'userid' => 1204,
            'sampler' => 'Parent',
            'jam_selesai' => '17:00:00',
            'kendaraan' => 'B 1115 JFZ',
        ]);

        $this->schedule([
            'parsial' => $parent->id,
            'id_cabang' => '4',
            'kendaraan' => 'B 1115 JFZ',
            'userid' => 244,
            'sampler' => 'Bambang',
            'jam_selesai' => '17:00:00',
            'kategori' => '["Psikologi - 040"]',
        ]);
        $this->schedule([
            'parsial' => $parent->id,
            'id_cabang' => '4',
            'kendaraan' => 'B 1115 JFZ',
            'userid' => 77,
            'sampler' => 'Malik',
            'jam_selesai' => '17:00:00',
            'kategori' => '["Psikologi - 040"]',
        ]);
        $this->schedule([
            'parsial' => $parent->id,
            'id_cabang' => '1',
            'kendaraan' => 'B 1256 JFM',
            'userid' => 74,
            'sampler' => 'Ahmad',
            'jam_selesai' => '17:00:00',
            'driver' => 'Ahmad',
            'kategori' => '["Udara Lingkungan Kerja - 155"]',
        ]);
        $this->schedule([
            'parsial' => $parent->id,
            'id_cabang' => '1',
            'kendaraan' => 'B 1256 JFM',
            'userid' => 1047,
            'sampler' => 'Sayup',
            'jam_selesai' => '17:00:00',
            'driver' => 'Ahmad',
            'kategori' => '["Udara Lingkungan Kerja - 155"]',
        ]);

        $psyHeader = new PersiapanSampelHeader();
        $psyHeader->no_quotation = 'Q1';
        $psyHeader->tanggal_sampling = '2026-09-17';
        $psyHeader->sampler_jadwal = 'Bambang,Malik';
        $psyHeader->is_active = true;
        $psyHeader->save();
        $this->service->syncByPersiapanHeader($psyHeader);

        $ulkHeader = new PersiapanSampelHeader();
        $ulkHeader->no_quotation = 'Q1';
        $ulkHeader->tanggal_sampling = '2026-09-17';
        $ulkHeader->sampler_jadwal = 'Ahmad,Sayup';
        $ulkHeader->is_active = true;
        $ulkHeader->save();
        $this->service->syncByPersiapanHeader($ulkHeader);

        $active = SamplerTrackingSession::where('no_quotation', 'Q1')
            ->where('tanggal_sampling', '2026-09-17')
            ->where('is_active', true)
            ->get();

        $this->assertCount(2, $active);
        $this->assertTrue($active->contains(function ($session) {
            return $session->activeMembers()->where('sampler_name', 'Bambang')->exists()
                && $session->activeMembers()->where('sampler_name', 'Malik')->exists()
                && $session->kendaraan === 'B 1115 JFZ';
        }));
        $this->assertTrue($active->contains(function ($session) {
            return $session->activeMembers()->where('sampler_name', 'Ahmad')->exists()
                && $session->activeMembers()->where('sampler_name', 'Sayup')->exists()
                && $session->kendaraan === 'B 1256 JFM';
        }));

        $this->service->syncByPersiapanHeader($psyHeader);

        $this->assertCount(2, SamplerTrackingSession::where('no_quotation', 'Q1')
            ->where('tanggal_sampling', '2026-09-17')
            ->where('is_active', true)
            ->get());
        $this->assertTrue(SamplerTrackingMember::where('sampler_name', 'Bambang')->where('is_active', true)->exists());
        $this->assertTrue(SamplerTrackingMember::where('sampler_name', 'Malik')->where('is_active', true)->exists());
        $this->assertTrue(SamplerTrackingMember::where('sampler_name', 'Ahmad')->where('is_active', true)->exists());
        $this->assertTrue(SamplerTrackingMember::where('sampler_name', 'Sayup')->where('is_active', true)->exists());
    }
}
