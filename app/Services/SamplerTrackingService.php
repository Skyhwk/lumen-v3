<?php

namespace App\Services;

use App\Models\Jadwal;
use App\Models\SamplingPlan;
use App\Models\OrderHeader;
use App\Models\PersiapanSampelHeader;
use App\Models\SamplerTrackingEvent;
use App\Models\SamplerTrackingMember;
use App\Models\SamplerTrackingSession;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class SamplerTrackingService
{
    protected $columnsByTable = [];
    protected $orderNumbersByQuotation = [];
    protected $teamLockNotice = null;
    protected $orderQuotationCache = [];
    protected $activeScheduleCheckCache = [];

    protected function now()
    {
        return Carbon::now('Asia/Jakarta');
    }

    protected function today()
    {
        return $this->now()->toDateString();
    }

    public function sync($date = null)
    {
        $date = Carbon::parse($date ?: $this->today())->toDateString();

        return DB::transaction(function () use ($date) {
            foreach (SamplerTrackingSession::whereDate('tanggal_sampling', $date)->pluck('no_quotation')->filter()->unique() as $quotation) {
                $this->reconcileQuotationRevision($quotation);
            }
            $jadwals = Jadwal::where('is_active', true)
                ->whereDate('tanggal', $date)
                ->lockForUpdate()
                ->get()
                ->filter(function ($row) use ($date) {
                    if ($this->revisionQuotationPendingReOrder($row->no_quotation)) {
                        return Carbon::parse($row->tanggal)->toDateString() === $date
                            && $this->quotationHasActivePersiapanOnDate($row->no_quotation, $row->tanggal);
                    }

                    return $this->quotationHasActivePersiapanOnDate($row->no_quotation, $row->tanggal);
                });

            $sessions = $this->syncJadwalRows($jadwals, $date, true);
            $this->pruneEmptyShellSessions($date);

            return $sessions;
        }, 5);
    }

    public function previewSync($date = null)
    {
        $date = $date ?: $this->today();
        $date = Carbon::parse($date)->toDateString();

        $jadwals = Jadwal::where('is_active', true)
            ->whereDate('tanggal', $date)
            ->get();

        $groups = $jadwals->groupBy(function ($row) {
            return $this->makeTeamKey($row);
        });

        $teamKeys = $groups->keys()->values();
        $existingSessions = SamplerTrackingSession::with('activeMembers')->whereDate('tanggal_sampling', $date)->get();
        $activeSessions = $existingSessions->where('is_active', true)->values();
        $existingByTeamKey = $activeSessions->keyBy('team_key');
        $replacementMapping = $this->replacementMapping($activeSessions, $jadwals);
        $reconciledTargetKeys = collect($replacementMapping)->values()->unique();
        $reconciliations = collect($replacementMapping)->map(function ($newKey, $oldKey) use ($existingByTeamKey, $groups) {
            $session = $existingByTeamKey->get($oldKey);
            $rows = $groups->get($newKey, collect());
            $first = $rows->first();
            $replacement = SamplerTrackingSession::where('team_key', $newKey)
                ->where('id', '!=', $session->id)
                ->first();

            return [
                'session_id' => $session->id,
                'replacement_session_id' => $replacement ? $replacement->id : null,
                'team_key' => $newKey,
                'no_quotation' => $first->no_quotation,
                'tanggal_sampling' => $first->tanggal,
                'jam' => trim(($first->jam_mulai ?: '-') . ' - ' . ($first->jam_selesai ?: '-')),
                'nama_perusahaan' => $first->nama_perusahaan,
                'sampler' => $rows->pluck('sampler')->filter()->unique()->values()->implode(', '),
                'perubahan' => 'Session #' . $session->id . ' dipertahankan; event dan trouble tetap di session ini.'
                    . ($replacement ? ' Session #' . $replacement->id . ' akan diarsipkan.' : ''),
            ];
        })->values();
        $missing = collect();
        $existing = collect();
        $changed = collect();

        foreach ($groups as $teamKey => $rows) {
            $first = $rows->first();
            $item = [
                'team_key' => $teamKey,
                'no_quotation' => $first->no_quotation,
                'tanggal_sampling' => $first->tanggal,
                'jam' => trim(($first->jam_mulai ?: '-') . ' - ' . ($first->jam_selesai ?: '-')),
                'nama_perusahaan' => $first->nama_perusahaan,
                'sampler' => $rows->pluck('sampler')->filter()->unique()->values()->implode(', '),
                'jumlah_jadwal' => $rows->count(),
            ];

            if ($existingByTeamKey->has($teamKey)) {
                $session = $existingByTeamKey->get($teamKey);
                $item['session_id'] = $session->id;
                $existing->push($item);
                $reasons = $this->syncDifferences($session, $rows);
                if ($reasons) {
                    $item['sampler_sebelumnya'] = $session->activeMembers->pluck('sampler_name')->implode(', ');
                    $item['perubahan'] = implode('; ', $reasons);
                    $changed->push($item);
                }
            } elseif (!$reconciledTargetKeys->contains($teamKey)) {
                $missing->push($item);
            }
        }

        $willDeactivate = $activeSessions
                ->filter(function ($session) use ($teamKeys, $replacementMapping) {
                    return !$teamKeys->contains($session->team_key)
                        && !array_key_exists($session->team_key, $replacementMapping);
                })
                ->map(function ($session) {
                    return [
                        'session_id' => $session->id,
                        'team_key' => $session->team_key,
                        'no_quotation' => $session->no_quotation,
                        'no_order' => $session->no_order,
                        'tanggal_sampling' => $session->tanggal_sampling,
                        'jam' => trim(($session->jam_mulai ?: '-') . ' - ' . ($session->jam_selesai ?: '-')),
                        'nama_perusahaan' => $session->nama_perusahaan,
                    ];
                })
                ->values();

        return [
            'tanggal' => $date,
            'total_jadwal' => $jadwals->count(),
            'total_team_jadwal' => $groups->count(),
            'total_session_aktif' => $activeSessions->count(),
            'sudah_ada' => $existing->count(),
            'sudah_sesuai' => $existing->count() - $changed->count(),
            'perlu_diperbarui' => $changed->count(),
            'akan_direkonsiliasi' => $reconciliations->count(),
            'belum_kebentuk' => $missing->count(),
            'akan_dinonaktifkan' => $willDeactivate->count(),
            'preview' => [
                'perlu_diperbarui' => $changed->values(),
                'akan_direkonsiliasi' => $reconciliations->take(20)->values(),
                'belum_kebentuk' => $missing->take(20)->values(),
                'akan_dinonaktifkan' => $willDeactivate->take(20)->values(),
            ],
        ];
    }

    protected function syncDifferences($session, $rows)
    {
        $expected = $rows->map(function ($row) {
            return [(string) $row->userid, (string) $row->sampler, (int) $row->durasi,
                (int) $row->durasi_personal, (int) $this->resolveEffectiveDuration($row->durasi_personal, $row->durasi)];
        })->unique()->sort()->values()->all();
        $actual = $session->activeMembers->map(function ($member) {
            return [(string) $member->sampler_id, (string) $member->sampler_name, (int) ($member->duration ?? $member->durasi),
                (int) $member->durasi_personal, (int) $member->effective_duration];
        })->sort()->values()->all();
        $reasons = $expected !== $actual ? ['Anggota atau durasi tim berubah'] : [];
        $first = $rows->first();
        foreach (['nama_perusahaan' => 'nama_perusahaan', 'alamat_sampling' => 'alamat', 'driver' => 'driver', 'durasi' => 'durasi'] as $target => $source) {
            if ((string) $session->$target !== (string) $first->$source) $reasons[] = $target . ' berubah';
        }
        if (json_decode($session->kategori ?: 'null', true) != json_decode($this->normalizeJson($first->kategori) ?: 'null', true)) $reasons[] = 'Kategori berubah';
        return $reasons;
    }

    public function syncByPersiapanHeader(PersiapanSampelHeader $psh)
    {
        if (!$psh->no_quotation || !$psh->tanggal_sampling) {
            return collect();
        }
        if ($psh->is_active === false || $psh->is_active === 0) {
            return collect();
        }
        if ($this->revisionQuotationPendingReOrder($psh->no_quotation)) {
            return $this->syncQuotationDocumentToLatestSchedule($psh->no_quotation);
        }

        // Persiapan sampel is the first trigger for tracking sessions.
        return DB::transaction(function () use ($psh) {
            $samplers = $this->parseSamplerNames($psh->sampler_jadwal ?? null);
            $date = Carbon::parse($psh->tanggal_sampling)->toDateString();
            $creationKeys = $this->persiapanBackedCreationKeys($psh->no_quotation, $date, $samplers);

            return $this->syncQuotation($psh->no_quotation, $creationKeys);
        });
    }

    /** Whether this quotation has any active persiapan header (any sampling date). */
    public function quotationHasActivePersiapan($quotation): bool
    {
        if (!$quotation) {
            return false;
        }

        return PersiapanSampelHeader::where('is_active', true)
            ->where('no_quotation', $quotation)
            ->exists();
    }

    public function quotationIsRevisionDocument($quotation): bool
    {
        return (bool) preg_match('/R\d+$/', (string) $quotation);
    }

    public function quotationHasActiveOrder($quotation): bool
    {
        if (!$quotation) {
            return false;
        }

        return OrderHeader::where('no_document', $quotation)
            ->where('is_active', true)
            ->whereNotNull('no_order')
            ->where('no_order', '!=', '')
            ->exists();
    }

    /**
     * Revisi QT (…R1, R2, …) yang belum di-order ulang: jadwal/persiapan tidak
     * boleh membuat atau mengubah sampler_tracking_sessions.
     */
    public function revisionQuotationPendingReOrder($quotation): bool
    {
        return $this->quotationIsRevisionDocument($quotation)
            && !$this->quotationHasActiveOrder($quotation);
    }

    /** Persiapan must exist on the same calendar date as the jadwal / session. */
    public function quotationHasActivePersiapanOnDate($quotation, $date): bool
    {
        if (!$quotation || !$date) {
            return false;
        }

        $dateStr = Carbon::parse($date)->toDateString();

        return PersiapanSampelHeader::where('is_active', true)
            ->where('no_quotation', $quotation)
            ->whereDate('tanggal_sampling', $dateStr)
            ->exists();
    }

    /**
     * Team keys that may receive a new session: jadwal on dates that already
     * have active persiapan for this quotation.
     */
    protected function persiapanBackedCreationKeys($quotation, $focusDate = null, array $focusSamplers = [])
    {
        $focusDate = $focusDate ? Carbon::parse($focusDate)->toDateString() : null;

        return $this->snapshotSchedules($quotation)
            ->filter(function ($row) use ($quotation, $focusDate, $focusSamplers) {
                $rowDate = Carbon::parse($row->tanggal)->toDateString();
                if (!$this->quotationHasActivePersiapanOnDate($quotation, $rowDate)) {
                    return false;
                }
                if ($focusDate && $rowDate === $focusDate && $focusSamplers !== []) {
                    return in_array($row->sampler, $focusSamplers, true);
                }

                return true;
            })
            ->map(function ($row) {
                return $this->makeTeamKey($row);
            })
            ->unique()
            ->values()
            ->all();
    }

    public function snapshotSchedules($quotation)
    {
        return Jadwal::where('no_quotation', $quotation)
            ->where('is_active', true)->get();
    }

    public function syncQuotation($quotation, array $creationKeys = [])
    {
        if ($this->revisionQuotationPendingReOrder($quotation)) {
            return $this->syncQuotationDocumentToLatestSchedule($quotation);
        }
        if (!$this->quotationHasActivePersiapan($quotation) && $creationKeys === []) {
            return collect();
        }

        return DB::transaction(function () use ($quotation, $creationKeys) {
            $revised = $this->reconcileQuotationRevision($quotation);
            $rows = $this->snapshotSchedules($quotation);
            $dates = $rows->pluck('tanggal')->merge(
                SamplerTrackingSession::where('no_quotation', $quotation)->pluck('tanggal_sampling')
            )->filter()->unique();
            $sessions = collect();
            foreach ($dates as $date) {
                $sessions = $sessions->merge($this->syncJadwalRows(
                    $rows->where('tanggal', $date), $date, true, $quotation, $creationKeys
                ));
            }

            foreach ($revised as $target) {
                if ($target !== $quotation) $sessions = $sessions->merge($this->syncQuotation($target));
            }
            $this->reconcileRescheduledVisitEvidence($quotation);
            $this->reattachMisplacedEvidenceForQuotation($quotation);
            $this->pruneCrossTeamAutoEvents($quotation);

            return $sessions;
        });
    }

    /**
     * Revisi QT belum di-order ulang: perbarui no_quotation (dan field jadwal) pada
     * session yang sudah ada — no_order tetap dari order keluarga QT yang sama.
     * Tidak membuat session baru.
     */
    public function syncQuotationDocumentToLatestSchedule($quotation)
    {
        if (!$quotation) {
            return collect();
        }

        return DB::transaction(function () use ($quotation) {
            $this->reconcileQuotationRevision($quotation);
            $rows = $this->snapshotSchedules($quotation);
            if ($rows->isEmpty()) {
                return collect();
            }

            $sessions = collect();
            foreach ($rows->pluck('tanggal')->unique() as $date) {
                $dateStr = Carbon::parse($date)->toDateString();
                $sessions = $sessions->merge($this->syncJadwalRows(
                    $rows->filter(function ($row) use ($dateStr) {
                        return Carbon::parse($row->tanggal)->toDateString() === $dateStr;
                    }),
                    $dateStr,
                    true,
                    $quotation,
                    []
                ));
            }
            $this->pruneEmptyDuplicateRevisionSessions($quotation);

            return $sessions;
        });
    }

    /** Revision recovery requires the same sampling plan and exact original visit key. */
    protected function reconcileQuotationRevision($quotation)
    {
        $plans = Jadwal::where('no_quotation', $quotation)->where('is_active', true)->pluck('id_sampling')->filter()->unique()->all();
        $sessions = SamplerTrackingSession::where(function ($query) use ($quotation, $plans) {
            $query->where('no_quotation', $quotation);
            if ($plans) $query->orWhereIn('id_sampling', $plans);
        // A superseded revision has already been archived. It must not be
        // reconciled again merely because it shares the sampling-plan ID with
        // the current preparation; doing so can roll back the real active
        // session's revision update.
        })->where('is_active', true)->lockForUpdate()->get();
        $revised = [];
        foreach ($sessions as $session) {
            if (!$session->id_sampling || !$session->no_quotation) continue;
            $root = preg_replace('/R\d+$/', '', $session->no_quotation);
            preg_match('/R(\d+)$/', $session->no_quotation, $oldRevision);
            $candidates = Jadwal::where('id_sampling', $session->id_sampling)->where('is_active', true)
                ->where('no_quotation', '!=', $session->no_quotation)->lockForUpdate()->get()
                ->filter(function ($row) use ($session, $root, $oldRevision) {
                    if (preg_replace('/R\d+$/', '', $row->no_quotation) !== $root) return false;
                    preg_match('/R(\d+)$/', $row->no_quotation, $revision);
                    if ((int) ($revision[1] ?? 0) <= (int) ($oldRevision[1] ?? 0)) return false;
                    $old = clone $row;
                    $old->no_quotation = $session->no_quotation;

                    // Sessions created before order-based identity still have
                    // the quotation-based key. Accept that legacy key here so
                    // a QT revision can be migrated without losing its events.
                    return $this->makeTeamKey($old) === $session->team_key
                        || $this->makeLegacyTeamKey($old) === $session->team_key;
                })->groupBy(function ($row) { return $this->makeTeamKey($row); });
            if ($candidates->isEmpty()) continue;
            if ($candidates->count() !== 1) {
                throw ValidationException::withMessages(['jadwal' => ['Revisi QT memiliki beberapa kandidat activity. Riwayat tidak dipindahkan.']]);
            }
            $target = $candidates->first()->first();
            $beforeHistory = SamplerTrackingHistory::snapshot($session);
            $this->rekeySessions([$session->team_key => $this->makeTeamKey($target)]);
            SamplerTrackingSession::where('id', $session->id)->update([
                'no_quotation' => $target->no_quotation,
                'no_order' => $this->resolveOrderNumber($target),
            ]);
            SamplerTrackingHistory::append((int) $session->id, 'schedule_changed', [
                'reason' => 'quotation_revision', 'before' => $beforeHistory,
                'after' => SamplerTrackingHistory::snapshot($session->fresh()),
            ]);
            $revised[] = $target->no_quotation;
        }
        return array_values(array_unique($revised));
    }

    /** Call after jadwal di-void; snapshot diambil saat baris jadwal masih aktif. */
    public function syncAfterScheduleVoid($quotation, $beforeSnapshot)
    {
        $before = $beforeSnapshot instanceof Collection
            ? $beforeSnapshot
            : collect($beforeSnapshot);

        return $this->syncScheduleEdit($before, $quotation);
    }

    /**
     * Penutup void dari menu jadwal: nonaktifkan session yang tersisa bila visit/tanggal
     * sudah tidak punya jadwal aktif (mis. team_key lama vs baru karena kendaraan null).
     */
    public function finalizeMenuJadwalVoid(Collection $voidedRows): void
    {
        if ($voidedRows->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($voidedRows) {
            foreach ($voidedRows->groupBy(function ($row) {
                $date = $row->tanggal ? Carbon::parse($row->tanggal)->toDateString() : 'date-null';

                return ($row->no_quotation ?? '') . '|' . $date;
            }) as $group) {
                $first = $group->first();
                $quotation = $first->no_quotation ?? null;
                if (!$quotation || !$first->tanggal) {
                    continue;
                }
                $date = Carbon::parse($first->tanggal)->toDateString();

                $stillActiveOnDate = Jadwal::where('no_quotation', $quotation)
                    ->whereDate('tanggal', $date)
                    ->where('is_active', true)
                    ->exists();

                if (!$stillActiveOnDate) {
                    $this->deactivateAllSessionsForQuotationDate($quotation, $date);
                    continue;
                }

                foreach ($group as $row) {
                    $this->deactivateSessionIfNoActiveJadwalForTeamKey($quotation, $row);
                }
            }
        }, 5);
    }

    protected function deactivateAllSessionsForQuotationDate(string $quotation, string $date): void
    {
        $sessionUpdate = $this->onlyExistingColumns((new SamplerTrackingSession())->getTable(), ['is_active' => false]);
        if ($sessionUpdate === []) {
            return;
        }

        $sessionIds = SamplerTrackingSession::where('no_quotation', $quotation)
            ->whereDate('tanggal_sampling', $date)
            ->where('is_active', true)
            ->pluck('id');

        if ($sessionIds->isEmpty()) {
            return;
        }

        foreach (SamplerTrackingSession::whereIn('id', $sessionIds)->get() as $session) {
            SamplerTrackingHistory::append((int) $session->id, 'session_deactivated', [
                'reason' => 'schedule_voided', 'before' => SamplerTrackingHistory::snapshot($session),
            ]);
        }

        SamplerTrackingSession::whereIn('id', $sessionIds)->update($sessionUpdate);

        $memberUpdate = $this->onlyExistingColumns((new SamplerTrackingMember())->getTable(), ['is_active' => false]);
        if ($memberUpdate !== []) {
            SamplerTrackingMember::whereIn('sampler_tracking_session_id', $sessionIds)->update($memberUpdate);
        }
        (new SamplerTrackingTroubleService())->deactivateForSessions($sessionIds->all());
    }

    protected function deactivateSessionIfNoActiveJadwalForTeamKey(string $quotation, $row): void
    {
        $teamKey = $this->makeTeamKey($row);
        $legacyKey = $this->makeLegacyTeamKey($row);
        $visit = $this->visitIdentity($row);
        $date = Carbon::parse($row->tanggal)->toDateString();

        $stillActiveForTeam = Jadwal::where('no_quotation', $quotation)
            ->where('is_active', true)
            ->get()
            ->contains(function ($jadwal) use ($teamKey) {
                return $this->makeTeamKey($jadwal) === $teamKey;
            });

        if ($stillActiveForTeam) {
            return;
        }

        $sessions = SamplerTrackingSession::where('no_quotation', $quotation)
            ->whereDate('tanggal_sampling', $date)
            ->where('is_active', true)
            ->get()
            ->filter(function ($session) use ($teamKey, $legacyKey, $visit) {
                return $session->team_key === $teamKey
                    || $session->team_key === $legacyKey
                    || $this->visitIdentity($session) === $visit;
            });

        foreach ($sessions as $session) {
            SamplerTrackingHistory::append((int) $session->id, 'session_deactivated', [
                'reason' => 'schedule_team_voided', 'before' => SamplerTrackingHistory::snapshot($session),
            ]);
            $session->fill($this->onlyExistingColumns($session->getTable(), ['is_active' => false]));
            $session->save();

            $memberUpdate = $this->onlyExistingColumns((new SamplerTrackingMember())->getTable(), ['is_active' => false]);
            if ($memberUpdate !== []) {
                SamplerTrackingMember::where('sampler_tracking_session_id', $session->id)->update($memberUpdate);
            }
            (new SamplerTrackingTroubleService())->deactivateForSessions([$session->id]);
        }
    }

    /** Call after the schedule transaction commits, using its pre-edit snapshot. */
    public function syncScheduleEdit($before, $quotation)
    {
        if ($this->revisionQuotationPendingReOrder($quotation)) {
            return $this->syncQuotationDocumentToLatestSchedule($quotation);
        }

        $after = $this->snapshotSchedules($quotation);
        $affectedScopes = $this->changedScheduleScopes($before, $after);
        if (empty($affectedScopes)) {
            return collect();
        }
        $affectedDates = array_keys($affectedScopes);

        $historySessions = [];
        foreach ($before as $row) {
            $oldSession = $this->findActiveSessionForScheduleRow($row, $quotation);
            if ($oldSession) $historySessions[(int) $row->id] = (int) $oldSession->id;
        }
        $rescheduledIds = $this->rescheduledJadwalIds($before, $after);
        $this->deactivateRescheduledSessions($before, $rescheduledIds, $quotation);

        $previousMembers = SamplerTrackingSession::with('activeMembers.events')
            ->where('no_quotation', $quotation)
            ->whereIn('tanggal_sampling', $affectedDates)
            ->where('is_active', true)->get()
            ->mapWithKeys(function ($session) { return [$session->id => $session->activeMembers]; });
        $keyFor = function ($row) { return $this->makeTeamKey($row); };
        $rawMapping = SamplerTrackingScheduleIdentity::replacements($before, $after, $keyFor);
        $mapping = $this->continuityMappingForScheduleEdit(
            $rawMapping,
            $before,
            $after,
            $rescheduledIds,
            $keyFor
        );
        $dateMovedOldKeys = array_values(array_diff(array_keys($rawMapping), array_keys($mapping)));
        $dateMovedNewKeys = array_values(array_unique(array_map(function ($oldKey) use ($rawMapping) {
            return $rawMapping[$oldKey];
        }, $dateMovedOldKeys)));
        $this->deactivateSessionsByTeamKeys($dateMovedOldKeys, $quotation);
        $afterById = $after->keyBy('id');
        $editedKeys = $before->filter(function ($row) use ($afterById, $rescheduledIds) {
            if (in_array((int) $row->id, $rescheduledIds, true)) {
                return false;
            }
            $current = $afterById->get($row->id);
            return !$current || $current->getAttributes() !== $row->getAttributes();
        })->map(function ($row) use ($keyFor, $mapping) {
            $key = $keyFor($row);
            return $mapping[$key] ?? $key;
        });
        $this->rekeySessions($mapping);

        $editCreationKeys = array_values(array_intersect(
            collect($affectedScopes)->flatten()->unique()->values()->all(),
            $this->persiapanBackedCreationKeys($quotation)
        ));
        if ($dateMovedNewKeys && $this->quotationHasActivePersiapan($quotation)) {
            $editCreationKeys = array_values(array_unique(array_merge($editCreationKeys, $dateMovedNewKeys)));
        }
        $sessions = $this->syncQuotationDates($quotation, $after, $affectedScopes, $editCreationKeys, $dateMovedNewKeys);
        foreach ($sessions as $session) {
            if ($editedKeys->contains($session->team_key) && $previousMembers->has($session->id)) {
                $this->inheritCorrectedTeamEvents($session, $previousMembers->get($session->id));
            }
            $oldRows = $before->filter(function ($row) use ($mapping, $session, $keyFor) {
                $oldKey = $keyFor($row);
                return ($mapping[$oldKey] ?? $oldKey) === $session->team_key
                    && $this->normalizeScheduleDate($row->tanggal) === $this->normalizeScheduleDate($session->tanggal_sampling);
            });
            $newRows = $after->filter(function ($row) use ($keyFor, $session) {
                return $keyFor($row) === $session->team_key;
            });
            (new SamplerTrackingCheckoutReconciliation())->reconcile($session, $oldRows, $newRows);
        }

        foreach ($before as $oldRow) {
            $newRow = $afterById->get($oldRow->id);
            $oldSessionId = $historySessions[(int) $oldRow->id] ?? null;
            if (!$newRow || !$oldSessionId || $oldRow->getAttributes() === $newRow->getAttributes()) continue;
            $newSession = $sessions->firstWhere('team_key', $this->makeTeamKey($newRow));
            if ($newSession && (int) $newSession->id !== $oldSessionId) {
                SamplerTrackingHistory::link($oldSessionId, (int) $newSession->id, 'same_schedule_row_changed');
            }
            SamplerTrackingHistory::append($newSession ? (int) $newSession->id : $oldSessionId, 'source_schedule_changed', [
                'actor' => $newRow->updated_by ?? null, 'source_updated_at' => $newRow->updated_at ?? null,
                'source_schedule_id' => (int) $newRow->id,
                'before_schedule' => $oldRow->getAttributes(), 'after_schedule' => $newRow->getAttributes(),
            ]);
        }

        return $sessions;
    }

    /** Same jadwal row with a different sampling date is a new activity, not a correction. */
    protected function rescheduledJadwalIds($before, $after)
    {
        $afterById = $after->keyBy('id');

        return $before->filter(function ($row) use ($afterById) {
            $current = $afterById->get($row->id);
            if (!$current) {
                return false;
            }
            $oldDate = $this->normalizeScheduleDate($row->tanggal ?? null);
            $newDate = $this->normalizeScheduleDate($current->tanggal ?? null);

            return $oldDate && $newDate && $oldDate !== $newDate;
        })->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();
    }

    protected function normalizeScheduleDate($value)
    {
        if (!$value) {
            return null;
        }

        return Carbon::parse($value)->toDateString();
    }

    /**
     * Keep session identity only for same-day corrections (time/vehicle/team).
     * A different sampling date is a new activity, including when Jadwal Service
     * replaces rows instead of updating the same ID.
     */
    protected function continuityMappingForScheduleEdit(array $mapping, $before, $after, array $rescheduledIds, callable $keyFor)
    {
        $rescheduledOldKeys = $before->whereIn('id', $rescheduledIds)->map($keyFor)->flip()->all();
        $oldDates = $before->groupBy($keyFor)->map(function ($group) {
            return $this->normalizeScheduleDate($group->first()->tanggal ?? null);
        });
        $newDates = $after->groupBy($keyFor)->map(function ($group) {
            return $this->normalizeScheduleDate($group->first()->tanggal ?? null);
        });
        $continuity = [];
        foreach ($mapping as $oldKey => $newKey) {
            if (isset($rescheduledOldKeys[$oldKey])) {
                continue;
            }
            $oldDate = $oldDates->get($oldKey);
            $newDate = $newDates->get($newKey);
            if ($oldDate && $newDate && $oldDate !== $newDate) {
                continue;
            }
            $continuity[$oldKey] = $newKey;
        }

        return $continuity;
    }

    protected function deactivateRescheduledSessions($before, array $rescheduledIds, $quotation)
    {
        if (empty($rescheduledIds)) {
            return;
        }

        $sessionUpdate = $this->onlyExistingColumns((new SamplerTrackingSession())->getTable(), ['is_active' => false]);
        $memberUpdate = $this->onlyExistingColumns((new SamplerTrackingMember())->getTable(), ['is_active' => false]);
        if ($sessionUpdate === []) {
            return;
        }

        foreach ($before->whereIn('id', $rescheduledIds) as $row) {
            $session = $this->findActiveSessionForScheduleRow($row, $quotation);
            if (!$session) {
                continue;
            }
            SamplerTrackingHistory::append((int) $session->id, 'session_deactivated', [
                'reason' => 'sampling_date_changed', 'before' => SamplerTrackingHistory::snapshot($session),
            ]);
            SamplerTrackingSession::where('id', $session->id)->update($sessionUpdate);
            if ($memberUpdate !== []) {
                SamplerTrackingMember::where('sampler_tracking_session_id', $session->id)->update($memberUpdate);
            }
            (new SamplerTrackingTroubleService())->deactivateForSessions([$session->id]);
        }
    }

    protected function deactivateSessionsByTeamKeys(array $teamKeys, $quotation): void
    {
        $teamKeys = array_values(array_unique(array_filter($teamKeys)));
        if (!$teamKeys) {
            return;
        }

        $sessionUpdate = $this->onlyExistingColumns((new SamplerTrackingSession())->getTable(), ['is_active' => false]);
        $memberUpdate = $this->onlyExistingColumns((new SamplerTrackingMember())->getTable(), ['is_active' => false]);
        if ($sessionUpdate === []) {
            return;
        }

        $sessions = SamplerTrackingSession::whereIn('team_key', $teamKeys)
            ->where('is_active', true)
            ->when($quotation !== null, function ($query) use ($quotation) {
                $query->where('no_quotation', $quotation);
            })
            ->get();

        foreach ($sessions as $session) {
            SamplerTrackingHistory::append((int) $session->id, 'session_deactivated', [
                'reason' => 'sampling_date_changed', 'before' => SamplerTrackingHistory::snapshot($session),
            ]);
            SamplerTrackingSession::where('id', $session->id)->update($sessionUpdate);
            if ($memberUpdate !== []) {
                SamplerTrackingMember::where('sampler_tracking_session_id', $session->id)->update($memberUpdate);
            }
            (new SamplerTrackingTroubleService())->deactivateForSessions([$session->id]);
        }
    }

    protected function findActiveSessionForScheduleRow($row, $quotation)
    {
        foreach ([$this->makeTeamKey($row), $this->makeLegacyTeamKey($row)] as $teamKey) {
            $session = SamplerTrackingSession::where('team_key', $teamKey)
                ->where('is_active', true)
                ->when($quotation !== null, function ($query) use ($quotation) {
                    $query->where('no_quotation', $quotation);
                })
                ->orderByDesc('id')
                ->first();
            if ($session) {
                return $session;
            }
        }

        return null;
    }

    /** A schedule edit corrects the original team; a new visit never uses this path. */
    protected function inheritCorrectedTeamEvents($session, $previousMembers)
    {
        $sessionDate = $this->normalizeScheduleDate($session->tanggal_sampling);
        $members = $session->activeMembers()->with('events')->get();
        $activeIds = $members->pluck('id');
        $donors = $previousMembers->filter(function ($member) use ($activeIds) {
            return $activeIds->contains($member->id) && $member->events->isNotEmpty();
        });
        if ($donors->isEmpty()) {
            $donors = $previousMembers->filter(function ($member) { return $member->events->isNotEmpty(); });
        }

        foreach ($members as $member) {
            $wasActive = $previousMembers->contains('id', $member->id);
            if ($wasActive && $member->events->isNotEmpty()) {
                continue;
            }
            $eligibleDonors = $donors->filter(function ($donor) use ($session, $member) {
                return $this->membersShareSessionJadwalTeam($session, $donor, $member);
            });
            if ($eligibleDonors->isEmpty()) {
                continue;
            }
            $events = $eligibleDonors->flatMap(function ($donor) use ($member, $sessionDate) {
                return $donor->events->filter(function ($event) use ($donor, $member, $sessionDate) {
                    return $this->canInheritTeamEvent(
                        $event->event_type,
                        $donor->effective_duration,
                        $member->effective_duration,
                        $event->event_at ?? null,
                        $sessionDate
                    );
                });
            })->sortBy('id')->sortBy('event_at')->unique(function ($event) {
                return $event->event_type === SamplerTrackingCheckpoint::EVENT_TYPE
                    ? 'checkpoint:' . (string) ($event->checkpoint_key ?: $event->event_at)
                    : $event->event_type;
            });

            foreach ($events as $event) {
                $existingQuery = $member->events()->where('event_type', $event->event_type);
                if ($event->event_type === SamplerTrackingCheckpoint::EVENT_TYPE) {
                    $existingQuery->where('checkpoint_key', $event->checkpoint_key);
                }
                $existing = $existingQuery->first();
                if ($existing) {
                    if ((int) $existing->is_auto === 1
                        && strpos((string) $existing->note, 'sumber event #' . $event->id) === false) {
                        $existing->note = $this->inheritedTeamEventNote($event, 'Koreksi anggota sejak awal');
                        $existing->save();
                    }
                    continue;
                }
                $values = $event->getAttributes();
                unset($values['id'], $values['created_at'], $values['updated_at']);
                $values['sampler_tracking_member_id'] = $member->id;
                $values['triggered_by_member_id'] = $event->triggered_by_member_id ?: $event->sampler_tracking_member_id;
                $values['is_auto'] = true;
                $values['sequence_no'] = $this->nextSequence($member->id);
                $values['note'] = $this->inheritedTeamEventNote($event, 'Koreksi anggota sejak awal');
                $copied = SamplerTrackingEvent::create($this->onlyExistingColumns((new SamplerTrackingEvent())->getTable(), $values));
                SamplerTrackingHistory::append((int) $member->sampler_tracking_session_id, 'activity_inherited', [
                    'event_id' => (int) $copied->id, 'source_event_id' => (int) $event->id,
                    'event_type' => $event->event_type, 'event_at' => $event->event_at,
                    'triggered_by_member_id' => $values['triggered_by_member_id'],
                    'affected' => [['member_id' => (int) $member->id, 'sampler_id' => $member->sampler_id,
                        'name' => $member->sampler_name, 'effective_duration' => $member->effective_duration]],
                ]);
            }
        }
    }

    protected function rekeySessions(array $mapping)
    {
        foreach ($mapping as $oldKey => $newKey) {
            $session = SamplerTrackingSession::where('team_key', $oldKey)->lockForUpdate()->first();
            if (!$session) {
                continue;
            }

            $replacement = SamplerTrackingSession::where('team_key', $newKey)
                ->where('id', '!=', $session->id)
                ->lockForUpdate()
                ->first();

            if ($replacement) {
                // A generic sync may already have created the replacement
                // session. Keep the original session as the canonical record
                // because events and trouble rows reference its ID, then fold
                // the empty/replacement members into it before changing keys.
                $this->mergeDuplicateSession($session, $replacement);

                // is_active does not release the unique team_key. Archive the
                // duplicate key before assigning the replacement identity to
                // the canonical session.
                $replacement->team_key = sha1('archived|' . $replacement->id . '|' . $newKey);
                $replacement->save();
            }

            $session->team_key = $newKey;
            $session->save();
            if ($oldKey !== $newKey) {
                SamplerTrackingHistory::append((int) $session->id, 'session_identity_changed', [
                    'before_team_key' => $oldKey, 'after_team_key' => $newKey,
                ]);
            }
        }
    }

    /** New visits must not inherit events from cancelled visits with the same times. */
    public function syncScheduleCreation($before, $quotation)
    {
        if ($this->revisionQuotationPendingReOrder($quotation)) {
            return $this->syncQuotationDocumentToLatestSchedule($quotation);
        }

        $after = $this->snapshotSchedules($quotation);
        $affectedScopes = $this->changedScheduleScopes($before, $after);
        if (empty($affectedScopes)) {
            return collect();
        }
        $affectedDates = array_keys($affectedScopes);
        $beforeIds = $before->pluck('id');
        $afterIds = $after->pluck('id');
        $creationKeys = [];
        // Adding a partial visit may also change the parent reference of
        // existing rows. Preserve those visits using their unchanged row IDs.
        $this->rekeySessions(SamplerTrackingScheduleIdentity::replacements(
            $before->whereIn('id', $afterIds->all()),
            $after->whereIn('id', $beforeIds->all()),
            function ($row) { return $this->makeTeamKey($row); }
        ));
        foreach ($after->groupBy(function ($row) { return $this->makeTeamKey($row); }) as $key => $rows) {
            if ($rows->pluck('id')->intersect($beforeIds)->isNotEmpty()) {
                continue;
            }
            $creationKeys[] = $key;
            $previous = SamplerTrackingSession::where('team_key', $key)->lockForUpdate()->first();
            if ($previous) {
                $beforeHistory = SamplerTrackingHistory::snapshot($previous);
                $previous->team_key = sha1('archived|' . $previous->id . '|' . $key);
                $previous->is_active = false;
                $previous->save();
                SamplerTrackingHistory::append((int) $previous->id, 'session_archived', [
                    'reason' => 'new_schedule_for_same_identity', 'before' => $beforeHistory,
                    'after' => SamplerTrackingHistory::snapshot($previous),
                ]);
                (new SamplerTrackingTroubleService())->deactivateForSessions([$previous->id]);
            }
        }

        // New sessions from jadwal booking are only created via persiapan (syncByPersiapanHeader).
        return $this->syncQuotationDates(
            $quotation,
            $after,
            $affectedScopes,
            []
        );
    }

    /**
     * Limit a Jadwal Service change to its touched visits. The schedule rows
     * still contain every sampler in those visits, so a team event remains
     * consistent without re-syncing other orders on the same day.
     */
    protected function syncQuotationDates($quotation, $after, array $scopesByDate, array $creationKeys = [], array $dateMovedCreationKeys = [])
    {
        $sessions = collect();
        foreach ($scopesByDate as $date => $scopeKeys) {
            $rows = $after->filter(function ($row) use ($date, $scopeKeys) {
                return Carbon::parse($row->tanggal)->toDateString() === $date
                    && in_array($this->makeTeamKey($row), $scopeKeys, true);
            });
            $sessions = $sessions->merge($this->syncJadwalRows(
                $rows,
                $date,
                true,
                $quotation,
                $creationKeys,
                $scopeKeys,
                $dateMovedCreationKeys
            ));
        }

        return $sessions;
    }

    /** Return only old/new activity keys whose schedule or sampler membership changed. */
    protected function changedScheduleScopes($before, $after)
    {
        $beforeById = collect($before)->keyBy('id');
        $afterById = collect($after)->keyBy('id');
        $scopes = [];

        $addScope = function ($row) use (&$scopes) {
            if (!$row || !$row->tanggal) return;
            $date = Carbon::parse($row->tanggal)->toDateString();
            $scopes[$date] = $scopes[$date] ?? [];
            $scopes[$date][] = $this->makeTeamKey($row);
        };

        $beforeById->each(function ($row, $id) use ($afterById, $addScope) {
            $current = $afterById->get($id);
            if (!$current || $this->scheduleImpactFingerprint($row) !== $this->scheduleImpactFingerprint($current)) {
                $addScope($row);
                $addScope($current);
            }
        });

        $afterById->each(function ($row, $id) use ($beforeById, $addScope) {
            if (!$beforeById->has($id)) {
                $addScope($row);
            }
        });

        return collect($scopes)->map(function ($keys) {
            return array_values(array_unique($keys));
        })->all();
    }

    /** Includes the sampler, so member changes only touch the affected visit. */
    protected function scheduleImpactFingerprint($row)
    {
        return implode('|', [
            $this->makeTeamKey($row),
            $row->userid ?: 'sampler-id-null',
            $row->sampler ?: 'sampler-name-null',
            $row->durasi ?: 'duration-null',
            $row->durasi_personal ?: 'personal-duration-null',
        ]);
    }

    protected function syncJadwalRows($jadwals, $date, $deactivateMissingSessions = false, $quotation = null, array $creationKeys = [], array $scopeTeamKeys = [], array $dateMovedCreationKeys = [])
    {
        $now = $this->now();
        $sessions = [];
        $activeTeamKeys = [];

        DB::transaction(function () use ($jadwals, $now, &$sessions, &$activeTeamKeys, $date, $deactivateMissingSessions, $quotation, $creationKeys, $scopeTeamKeys, $dateMovedCreationKeys) {
            $this->reconcileReplacedSessions($jadwals, $date, $quotation);

            $jadwals->groupBy(function ($row) {
                return $this->makeTeamKey($row);
            })->each(function ($rows, $teamKey) use ($now, &$sessions, &$activeTeamKeys, $creationKeys, $dateMovedCreationKeys, $quotation, $date, $jadwals) {
                $first = $rows->first();
                $replacedSessionId = null;
                $keeper = $this->findRescheduleKeeperSession($first, $quotation, $date, $teamKey, $jadwals);
                if ($keeper) {
                    $emptyAtKey = SamplerTrackingSession::where('team_key', $teamKey)
                        ->where('id', '!=', $keeper->id)
                        ->where('is_active', true)
                        ->first();
                    if ($emptyAtKey && !SamplerTrackingEvent::where('sampler_tracking_session_id', $emptyAtKey->id)->exists()) {
                        $replacedSessionId = (int) $emptyAtKey->id;
                        $this->archiveTrackingSession($emptyAtKey);
                    }
                    $session = $keeper;
                } else {
                    $session = $this->findSession($teamKey);
                    $explicitNewTeam = in_array($teamKey, $creationKeys, true);
                    if (!$session->exists && !$explicitNewTeam) {
                        $sameVisit = $this->findSameVisitSession($first, $quotation, $date, $teamKey, $jadwals);
                        if ($sameVisit) {
                            $session = $sameVisit;
                        } else {
                            $relocated = $this->findRelocatedVisitSession($first, $quotation, $date);
                            if ($relocated) {
                                $session = $relocated;
                            }
                        }
                    }
                }
                $canMaterialize = in_array($teamKey, $creationKeys, true);
                $visitQuotation = $quotation ?: $first->no_quotation;
                $visitDate = Carbon::parse($first->tanggal)->toDateString();
                $dateMovedVisit = in_array($teamKey, $dateMovedCreationKeys, true);
                if ($canMaterialize && !$this->quotationHasActivePersiapanOnDate($visitQuotation, $visitDate) && !$dateMovedVisit) {
                    $canMaterialize = false;
                }
                if ($canMaterialize && $this->revisionQuotationPendingReOrder($visitQuotation)) {
                    $canMaterialize = false;
                }
                if (!$canMaterialize && (!$session->exists || !$session->is_active)) {
                    return;
                }
                if ($canMaterialize && $session->exists && !$session->is_active
                    && SamplerTrackingEvent::where('sampler_tracking_session_id', $session->id)->exists()) {
                    $replacedSessionId = (int) $session->id;
                    $this->archiveTrackingSession($session);
                    $session = new SamplerTrackingSession();
                    $session->team_key = $teamKey;
                }
                $orderHeader = OrderHeader::where('no_document', $first->no_quotation)
                    ->where('is_active', true)
                    ->first();
                $samplingPlan = SamplingPlan::find($first->id_sampling);
                $wasExistingSession = $session->exists;
                $beforeHistory = $wasExistingSession ? SamplerTrackingHistory::snapshot($session) : null;
                if (!$wasExistingSession && !$replacedSessionId) {
                    // Match the exact archived identity, never just a company/date match.
                    $archivedMatches = SamplerTrackingSession::whereDate('tanggal_sampling', $visitDate)
                        ->where('no_quotation', $visitQuotation)->where('is_active', false)->get()
                        ->filter(function ($old) use ($teamKey) {
                            return in_array($old->team_key, [
                                sha1('archived|' . $old->id . '|' . $teamKey),
                                sha1('archived|reschedule|' . $old->id . '|' . $teamKey),
                            ], true);
                        });
                    if ($archivedMatches->count() === 1) {
                        $replacedSessionId = (int) $archivedMatches->first()->id;
                    }
                }

                $session->fill($this->onlyExistingColumns($session->getTable(), [
                    'team_key' => $teamKey,
                    'id_sampling' => $first->id_sampling,
                    'parsial' => $first->parsial,
                    'no_quotation' => $first->no_quotation,
                    'no_order' => $this->resolveOrderNumber($first),
                    'tanggal_sampling' => $first->tanggal,
                    'jam_mulai' => $first->jam_mulai,
                    'jam_selesai' => $first->jam_selesai,
                    'durasi' => $first->durasi,
                    'kendaraan' => $first->kendaraan,
                    'driver' => $first->driver,
                    'nama_perusahaan' => $first->nama_perusahaan,
                    'alamat_sampling' => $first->alamat ?? ($orderHeader->alamat_sampling ?? null),
                    'google_maps_url' => $samplingPlan->google_maps_url ?? null,
                    'id_cabang' => $first->id_cabang,
                    'kategori' => $this->normalizeJson($first->kategori),
                    'status' => $session->status ?: 'scheduled',
                    'is_active' => true,
                    'synced_at' => $now,
                ]));
                $session->save();

                $activeTeamKeys[] = $session->team_key ?: $teamKey;

                $activeMemberIds = [];
                $movementGroup = $this->makeMovementGroupCode($session);

                foreach ($rows as $row) {
                    $member = $this->findMember($session->id, $row);
                    $effectiveDuration = $this->resolveEffectiveDuration($row->durasi_personal, $row->durasi);

                    $memberValues = $this->onlyExistingColumns($member->getTable(), [
                        'sampler_tracking_session_id' => $session->id,
                        'sampler_id' => $row->userid,
                        'sampler_name' => $row->sampler,
                        'duration' => $row->durasi,
                        'durasi' => $row->durasi,
                        'durasi_personal' => $row->durasi_personal,
                        'effective_duration' => $effectiveDuration,
                        'current_movement_group' => $member->current_movement_group ?: $movementGroup,
                        'is_active' => true,
                    ]);

                    if ($member->exists) {
                        $member->fill($memberValues);
                        $member->save();
                    } else {
                        try {
                            $member = SamplerTrackingMember::create($memberValues);
                        } catch (\Illuminate\Database\QueryException $exception) {
                            $member = $this->findMember($session->id, $row);
                            if (!$member->exists) {
                                throw $exception;
                            }

                            $member->fill($memberValues);
                            $member->save();
                        }
                    }

                    $this->reattachSamplerEvidenceFromSiblingSessions($member, $session, $quotation);

                    // A sampler can be assigned after the team has already
                    // departed or checked in. Give the new/current member the
                    // same completed team milestones so their activity starts
                    // from the team's actual progress, not from an empty form.
                    $this->backfillTeamEventsForMember($member);

                    $activeMemberIds[] = $member->id;
                }

                $inactiveUpdate = $this->onlyExistingColumns((new SamplerTrackingMember())->getTable(), ['is_active' => false]);
                if (count($inactiveUpdate) > 0) {
                    $removedMembers = SamplerTrackingMember::where('sampler_tracking_session_id', $session->id)
                        ->where('is_active', true)
                        ->when(count($activeMemberIds) > 0, function ($query) use ($activeMemberIds) {
                            $query->whereNotIn('id', $activeMemberIds);
                        })
                        ->get(['sampler_id']);
                    SamplerTrackingMember::where('sampler_tracking_session_id', $session->id)
                        ->when(count($activeMemberIds) > 0, function ($query) use ($activeMemberIds) {
                            $query->whereNotIn('id', $activeMemberIds);
                        })
                        ->update($inactiveUpdate);
                    foreach ($removedMembers as $removedMember) {
                        if ($removedMember->sampler_id) {
                            (new SamplerTrackingTroubleService())->deactivateForSamplerSession(
                                $removedMember->sampler_id,
                                (int) $session->id
                            );
                        }
                    }
                }

                $afterHistory = SamplerTrackingHistory::snapshot($session);
                if (!$wasExistingSession || $beforeHistory !== $afterHistory) {
                    SamplerTrackingHistory::append((int) $session->id,
                        $wasExistingSession ? 'schedule_changed' : 'session_created', [
                            'actor' => $first->updated_by ?? $first->created_by ?? null,
                            'source_schedule_ids' => $rows->pluck('id')->values()->all(),
                            'source_updated_at' => $rows->max('updated_at'),
                            'before' => $beforeHistory,
                            'after' => $afterHistory,
                        ]);
                }
                if ($replacedSessionId) {
                    SamplerTrackingHistory::link($replacedSessionId, (int) $session->id, 'schedule_replacement');
                }

                $sessions[] = $session;
            });

            if ($deactivateMissingSessions) {
                $sessionInactiveUpdate = $this->onlyExistingColumns((new SamplerTrackingSession())->getTable(), ['is_active' => false]);
                if (count($sessionInactiveUpdate) > 0) {
                    $sessionsToDeactivate = SamplerTrackingSession::where('tanggal_sampling', $date)
                        ->where('is_active', true)
                        ->when($quotation !== null, function ($query) use ($quotation) {
                            $query->where('no_quotation', $quotation);
                        })
                        ->when(count($activeTeamKeys) > 0, function ($query) use ($activeTeamKeys) {
                            $query->whereNotIn('team_key', $activeTeamKeys);
                        })
                        ->when(count($scopeTeamKeys) > 0, function ($query) use ($scopeTeamKeys) {
                            $query->whereIn('team_key', $scopeTeamKeys);
                        })
                        ->get();
                    foreach ($sessionsToDeactivate as $inactiveSession) {
                        $beforeHistory = SamplerTrackingHistory::snapshot($inactiveSession);
                        $inactiveSession->is_active = false;
                        $inactiveSession->save();
                        SamplerTrackingHistory::append((int) $inactiveSession->id, 'session_deactivated', [
                            'reason' => 'removed_from_active_schedule', 'before' => $beforeHistory,
                        ]);
                    }
                    $inactiveSessionIds = SamplerTrackingSession::whereDate('tanggal_sampling', $date)
                        ->where('is_active', false)->pluck('id');
                    SamplerTrackingMember::whereIn('sampler_tracking_session_id', $inactiveSessionIds)
                        ->update(['is_active' => false]);
                    (new SamplerTrackingTroubleService())->deactivateForSessions($inactiveSessionIds->all());
                }
            }
        }, 5);

        return collect($sessions);
    }

    /**
     * Reconcile a previously-created replacement during a manual/date sync.
     * Only a one-to-one match of the same visit may carry history forward;
     * ambiguous same-day visits remain separate instead of sharing events.
     */
    protected function reconcileReplacedSessions($jadwals, $date, $quotation = null)
    {
        if ($jadwals->isEmpty()) {
            return;
        }

        $sessions = SamplerTrackingSession::whereDate('tanggal_sampling', $date)
            ->where('is_active', true)
            ->when($quotation !== null, function ($query) use ($quotation) {
                $query->where('no_quotation', $quotation);
            })
            ->lockForUpdate()
            ->get();

        $mapping = $this->replacementMapping($sessions, $jadwals);
        if ($mapping) {
            $this->rekeySessions($mapping);
        }
    }

    protected function replacementMapping($sessions, $jadwals)
    {
        $currentKeys = $jadwals->map(function ($row) {
            return $this->makeTeamKey($row);
        })->unique();

        $replacementKeysByVisit = $jadwals->groupBy(function ($row) {
            return $this->visitIdentity($row);
        })->map(function ($rows) {
            return $rows->map(function ($row) {
                return $this->makeTeamKey($row);
            })->unique()->values();
        });

        $legacyByVisit = collect($sessions)->filter(function ($session) use ($currentKeys) {
            return !$currentKeys->contains($session->team_key);
        })->groupBy(function ($session) {
            return $this->visitIdentity($session);
        });

        $mapping = [];
        foreach ($legacyByVisit as $visit => $legacySessions) {
            $replacementKeys = $replacementKeysByVisit->get($visit, collect());
            // Do not guess when one visit was split, combined, or duplicated.
            if ($legacySessions->count() !== 1 || $replacementKeys->count() !== 1) {
                continue;
            }

            $mapping[$legacySessions->first()->team_key] = $replacementKeys->first();
        }

        return $mapping;
    }

    protected function visitIdentity($row)
    {
        $date = isset($row->tanggal_sampling) && $row->tanggal_sampling
            ? $row->tanggal_sampling
            : (isset($row->tanggal) && $row->tanggal ? $row->tanggal : 'date-null');

        return implode('|', [
            $row->id_sampling ?: 'sampling-null',
            $row->parsial ?: 'parsial-null',
            $this->resolveOrderNumber($row) ?: ('qt:' . ($row->no_quotation ?: 'null')),
            $date,
            $row->jam_mulai ?: 'start-null',
            $row->jam_selesai ?: 'end-null',
            $row->id_cabang ?: 'branch-null',
            mb_strtolower(trim((string) ($row->nama_perusahaan ?: 'company-null'))),
        ]);
    }

    protected function quotationRoot(?string $quotation): string
    {
        if (!$quotation) {
            return '';
        }

        return preg_replace('/R\d+$/', '', $quotation);
    }

    protected function matchesQuotationFamily(?string $sessionQuotation, ?string $quotation): bool
    {
        if (!$sessionQuotation || !$quotation) {
            return false;
        }

        if ($sessionQuotation === $quotation) {
            return true;
        }

        return $this->quotationRoot($sessionQuotation) === $this->quotationRoot($quotation);
    }

    /**
     * Identitas kunjungan fisik (reschedule SP): order + tanggal + jam + cabang + klien.
     * id_sampling / parsial / kendaraan sengaja tidak ikut.
     * id_cabang ikut supaya pecahan tim beda kantor (HO vs RO) tidak dianggap 1 visit.
     */
    protected function rescheduleVisitKey($row)
    {
        $date = isset($row->tanggal_sampling) && $row->tanggal_sampling
            ? Carbon::parse($row->tanggal_sampling)->toDateString()
            : (isset($row->tanggal) && $row->tanggal
                ? Carbon::parse($row->tanggal)->toDateString()
                : 'date-null');

        $order = null;
        if (isset($row->no_order) && $row->no_order) {
            $order = $row->no_order;
        } else {
            $order = $this->resolveOrderNumber($row) ?: ('qt:' . ($row->no_quotation ?: 'null'));
        }

        return implode('|', [
            $order ?: 'order-null',
            $date,
            $row->jam_mulai ?: 'start-null',
            $row->jam_selesai ?: 'end-null',
            $row->id_cabang ?: 'branch-null',
            mb_strtolower(trim((string) ($row->nama_perusahaan ?: 'company-null'))),
        ]);
    }

    protected function findRescheduleKeeperSession($jadwalFirst, $quotation, $date, $targetTeamKey, $dayJadwals = null)
    {
        if (!$quotation || !$jadwalFirst || !$targetTeamKey) {
            return null;
        }

        $visitKey = $this->rescheduleVisitKey($jadwalFirst);
        $dateStr = Carbon::parse($date)->toDateString();
        $dayJadwals = $dayJadwals ?: collect([$jadwalFirst]);
        $multiTeamVisit = $this->distinctJadwalTeamKeysForVisitKey($dayJadwals, $visitKey) > 1;

        $targetSession = SamplerTrackingSession::where('team_key', $targetTeamKey)->first();
        if ($targetSession && SamplerTrackingEvent::where('sampler_tracking_session_id', $targetSession->id)->exists()) {
            return null;
        }

        $candidates = SamplerTrackingSession::whereDate('tanggal_sampling', $dateStr)
            ->whereHas('events')
            ->get()
            ->filter(function ($session) use ($visitKey, $targetTeamKey, $quotation, $multiTeamVisit, $jadwalFirst) {
                if (!$this->matchesQuotationFamily($session->no_quotation, $quotation)) {
                    return false;
                }
                if ($this->rescheduleVisitKey($session) !== $visitKey) {
                    return false;
                }
                if ($session->team_key === $targetTeamKey && $session->is_active) {
                    return false;
                }
                if ($multiTeamVisit && !$this->sessionMatchesJadwalLineage($session, $jadwalFirst, true)) {
                    return false;
                }

                return true;
            });

        if ($candidates->isEmpty()) {
            return null;
        }

        if ($candidates->count() > 1 && $multiTeamVisit) {
            $lined = $candidates->filter(function ($session) use ($jadwalFirst) {
                return $this->sessionMatchesJadwalLineage($session, $jadwalFirst, true);
            });
            if ($lined->count() !== 1) {
                return null;
            }

            return $lined->first();
        }

        return $candidates->sortByDesc(function ($session) {
            return SamplerTrackingEvent::where('sampler_tracking_session_id', $session->id)->count();
        })->first();
    }

    /**
     * Kunjungan fisik sama (order + tanggal + jam + klien) tetapi identitas jadwal berubah
     * (mis. id_sampling / parsial / kendaraan → team_key baru). Session lama dipakai lagi
     * sehingga event & member tetap pada record yang sama — ini jalur migrasi activity
     * saat SP berubah di tanggal yang sama, bukan pindah tanggal.
     */
    protected function findSameVisitSession($jadwalFirst, $quotation, $date, $targetTeamKey, $dayJadwals = null)
    {
        if (!$quotation || !$jadwalFirst || !$targetTeamKey) {
            return null;
        }

        $visitKey = $this->rescheduleVisitKey($jadwalFirst);
        $dateStr = Carbon::parse($date)->toDateString();
        $dayJadwals = $dayJadwals ?: collect([$jadwalFirst]);
        $multiTeamVisit = $this->distinctJadwalTeamKeysForVisitKey($dayJadwals, $visitKey) > 1;

        $candidates = SamplerTrackingSession::whereDate('tanggal_sampling', $dateStr)
            ->where('is_active', true)
            ->get()
            ->filter(function ($session) use ($visitKey, $targetTeamKey, $quotation) {
                if (!$this->matchesQuotationFamily($session->no_quotation, $quotation)) {
                    return false;
                }
                if ($this->rescheduleVisitKey($session) !== $visitKey) {
                    return false;
                }
                if ($session->team_key === $targetTeamKey) {
                    return false;
                }

                return true;
            });

        if ($candidates->isEmpty()) {
            return null;
        }

        if ($candidates->count() > 1) {
            return null;
        }

        $session = $candidates->first();
        if ($multiTeamVisit && !$this->sessionMatchesJadwalLineage($session, $jadwalFirst, true)) {
            return null;
        }

        return $session;
    }

    /**
     * Relocate lintas tanggal sengaja tidak dipakai. Pindah tanggal = session lama
     * nonaktif + session baru (lihat rescheduledJadwalIds / deactivateRescheduledSessions).
     * Perubahan id_sampling di tanggal yang sama = findSameVisitSession + rekey / revisi QT.
     */
    protected function findRelocatedVisitSession($jadwalFirst, $quotation, $date)
    {
        return null;
    }

    /** Hapus session duplikat kosong setelah nomor QT revisi diselaraskan. */
    protected function pruneEmptyDuplicateRevisionSessions($quotation): void
    {
        SamplerTrackingSession::where('is_active', true)
            ->get()
            ->filter(function ($session) use ($quotation) {
                return $this->matchesQuotationFamily($session->no_quotation, $quotation);
            })
            ->groupBy(function ($session) {
                return Carbon::parse($session->tanggal_sampling)->toDateString()
                    . '|' . $this->rescheduleVisitKey($session);
            })
            ->each(function ($group) {
                if ($group->count() <= 1) {
                    return;
                }
                $keeper = $group->sortByDesc(function ($session) {
                    return SamplerTrackingEvent::where('sampler_tracking_session_id', $session->id)->count();
                })->sortBy('id')->first();
                foreach ($group as $session) {
                    if ((int) $session->id === (int) $keeper->id) {
                        continue;
                    }
                    if (SamplerTrackingEvent::where('sampler_tracking_session_id', $session->id)->exists()) {
                        continue;
                    }
                    $this->archiveTrackingSession($session);
                }
            });
    }

    protected function quotationHasActiveJadwalOnDate($quotation, $dateStr): bool
    {
        if (!$quotation || !$dateStr) {
            return false;
        }

        return Jadwal::where('no_quotation', $quotation)
            ->where('is_active', true)
            ->whereDate('tanggal', $dateStr)
            ->exists();
    }

    protected function distinctJadwalTeamKeysForVisitKey($dayJadwals, $visitKey)
    {
        return $dayJadwals->filter(function ($row) use ($visitKey) {
            return $this->rescheduleVisitKey($row) === $visitKey;
        })->map(function ($row) {
            return $this->makeTeamKey($row);
        })->unique()->count();
    }

    protected function sessionMatchesJadwalLineage(SamplerTrackingSession $session, $jadwalFirst, bool $strict = false): bool
    {
        if ($session->team_key && $session->team_key === $this->makeTeamKey($jadwalFirst)) {
            return true;
        }

        $vehicle = trim((string) $session->kendaraan);
        $jadwalVehicle = trim((string) $jadwalFirst->kendaraan);
        $driver = trim((string) $session->driver);
        $jadwalDriver = trim((string) $jadwalFirst->driver);
        $vehicleMatch = $vehicle !== '' && $jadwalVehicle !== '' && $vehicle === $jadwalVehicle;

        if ($vehicleMatch
            && $driver !== '' && $jadwalDriver !== '' && $driver === $jadwalDriver) {
            return true;
        }

        $sessionCats = json_decode($session->kategori ?: '[]', true) ?: [];
        $jadwalCats = json_decode($this->normalizeJson($jadwalFirst->kategori) ?: '[]', true) ?: [];
        $categoryMatch = $sessionCats !== [] && $jadwalCats !== []
            && count(array_intersect($sessionCats, $jadwalCats)) > 0;

        if ($categoryMatch && (!$strict || $vehicleMatch)) {
            return true;
        }

        if ($strict) {
            $parsialMatch = (string) ($session->parsial ?? '') === (string) ($jadwalFirst->parsial ?? '');

            return $parsialMatch && $vehicleMatch;
        }

        if ((string) ($session->parsial ?? '') === (string) ($jadwalFirst->parsial ?? '')) {
            return true;
        }

        if ((int) $session->id_sampling === (int) $jadwalFirst->id_sampling && (int) $jadwalFirst->id_sampling) {
            return true;
        }

        return false;
    }

    protected function archiveTrackingSession(SamplerTrackingSession $session): void
    {
        if (!$session->exists) {
            return;
        }

        $beforeHistory = SamplerTrackingHistory::snapshot($session);
        $session->team_key = sha1('archived|reschedule|' . $session->id . '|' . ($session->team_key ?: ''));
        $session->is_active = false;
        $session->save();

        $memberUpdate = $this->onlyExistingColumns((new SamplerTrackingMember())->getTable(), ['is_active' => false]);
        if ($memberUpdate !== []) {
            SamplerTrackingMember::where('sampler_tracking_session_id', $session->id)->update($memberUpdate);
        }
        SamplerTrackingHistory::append((int) $session->id, 'session_archived', [
            'before' => $beforeHistory,
            'after' => SamplerTrackingHistory::snapshot($session),
        ]);
        (new SamplerTrackingTroubleService())->deactivateForSessions([$session->id]);
    }

    /** Session kosong aktif diganti session lama yang sudah punya bukti sampling. */
    public function reconcileRescheduledVisitEvidence(string $quotation): void
    {
        DB::transaction(function () use ($quotation) {
            $emptyActives = SamplerTrackingSession::where('no_quotation', $quotation)
                ->where('is_active', true)
                ->get()
                ->filter(function ($session) {
                    return !SamplerTrackingEvent::where('sampler_tracking_session_id', $session->id)->exists();
                });

            foreach ($emptyActives as $empty) {
                $visitKey = $this->rescheduleVisitKey($empty);
                $keeper = SamplerTrackingSession::whereDate('tanggal_sampling', $empty->tanggal_sampling)
                    ->where('id', '!=', $empty->id)
                    ->whereHas('events')
                    ->get()
                    ->filter(function ($session) use ($visitKey, $quotation) {
                        if (!$this->matchesQuotationFamily($session->no_quotation, $quotation)) {
                            return false;
                        }

                        return (int) $session->is_active === 0
                            && $this->rescheduleVisitKey($session) === $visitKey;
                    })
                    ->concat(
                        SamplerTrackingSession::whereDate('tanggal_sampling', $empty->tanggal_sampling)
                            ->where('id', '!=', $empty->id)
                            ->where('is_active', true)
                            ->whereHas('events')
                            ->get()
                            ->filter(function ($session) use ($visitKey, $quotation, $empty) {
                                if ((int) $session->id === (int) $empty->id) {
                                    return false;
                                }
                                if (!$this->matchesQuotationFamily($session->no_quotation, $quotation)) {
                                    return false;
                                }

                                return $this->rescheduleVisitKey($session) === $visitKey
                                    && $session->no_quotation !== $quotation;
                            })
                    )
                    ->sortByDesc(function ($session) {
                        return SamplerTrackingEvent::where('sampler_tracking_session_id', $session->id)->count();
                    })
                    ->first();

                if (!$keeper) {
                    continue;
                }

                $jadwal = Jadwal::where('no_quotation', $quotation)
                    ->where('is_active', true)
                    ->whereDate('tanggal', $empty->tanggal_sampling)
                    ->get()
                    ->first(function ($row) use ($empty) {
                        return $this->makeTeamKey($row) === $empty->team_key;
                    });

                if (!$jadwal) {
                    $jadwal = Jadwal::where('no_quotation', $quotation)
                        ->where('is_active', true)
                        ->whereDate('tanggal', $empty->tanggal_sampling)
                        ->get()
                        ->first(function ($row) use ($visitKey, $empty) {
                            return $this->rescheduleVisitKey($row) === $visitKey
                                && $this->sessionMatchesJadwalLineage($empty, $row, true);
                        });
                }

                if (!$jadwal) {
                    continue;
                }

                $this->promoteRescheduleKeeper($keeper, $jadwal, $empty);
            }
        }, 5);
    }

    protected function promoteRescheduleKeeper(
        SamplerTrackingSession $keeper,
        $jadwalFirst,
        ?SamplerTrackingSession $emptyDuplicate = null
    ): void {
        $teamKey = $this->makeTeamKey($jadwalFirst);
        $beforeHistory = SamplerTrackingHistory::snapshot($keeper);

        if ($emptyDuplicate && (int) $emptyDuplicate->id !== (int) $keeper->id) {
            $this->archiveTrackingSession($emptyDuplicate);
        }

        $conflict = SamplerTrackingSession::where('team_key', $teamKey)
            ->where('id', '!=', $keeper->id)
            ->lockForUpdate()
            ->first();
        if ($conflict && !SamplerTrackingEvent::where('sampler_tracking_session_id', $conflict->id)->exists()) {
            $this->archiveTrackingSession($conflict);
        } elseif ($conflict && (int) $conflict->id !== (int) $keeper->id) {
            return;
        }

        $orderHeader = OrderHeader::where('no_document', $jadwalFirst->no_quotation)
            ->where('is_active', true)
            ->first();
        $samplingPlan = SamplingPlan::find($jadwalFirst->id_sampling);
        $now = $this->now();

        $keeper->fill($this->onlyExistingColumns($keeper->getTable(), [
            'team_key' => $teamKey,
            'id_sampling' => $jadwalFirst->id_sampling,
            'parsial' => $jadwalFirst->parsial,
            'no_quotation' => $jadwalFirst->no_quotation,
            'no_order' => $this->resolveOrderNumber($jadwalFirst),
            'tanggal_sampling' => $jadwalFirst->tanggal,
            'jam_mulai' => $jadwalFirst->jam_mulai,
            'jam_selesai' => $jadwalFirst->jam_selesai,
            'durasi' => $jadwalFirst->durasi,
            'kendaraan' => $jadwalFirst->kendaraan,
            'driver' => $jadwalFirst->driver,
            'nama_perusahaan' => $jadwalFirst->nama_perusahaan,
            'alamat_sampling' => $jadwalFirst->alamat ?? ($orderHeader->alamat_sampling ?? null),
            'google_maps_url' => $samplingPlan->google_maps_url ?? null,
            'kategori' => $this->normalizeJson($jadwalFirst->kategori),
            'is_active' => true,
            'synced_at' => $now,
        ]));
        $keeper->save();

        $memberActive = $this->onlyExistingColumns((new SamplerTrackingMember())->getTable(), ['is_active' => true]);
        if ($memberActive !== []) {
            SamplerTrackingMember::where('sampler_tracking_session_id', $keeper->id)->update($memberActive);
        }
        $afterHistory = SamplerTrackingHistory::snapshot($keeper);
        if ($beforeHistory !== $afterHistory) {
            SamplerTrackingHistory::append((int) $keeper->id, 'schedule_changed', [
                'actor' => $jadwalFirst->updated_by ?? $jadwalFirst->created_by ?? null,
                'source_schedule_ids' => [$jadwalFirst->id],
                'before' => $beforeHistory,
                'after' => $afterHistory,
            ]);
        }
        if ($emptyDuplicate && (int) $emptyDuplicate->id !== (int) $keeper->id) {
            SamplerTrackingHistory::link((int) $emptyDuplicate->id, (int) $keeper->id, 'reschedule_keeper');
        }
    }
    public function listByDate($date = null, $samplerId = null, $samplerName = null, $sessionIds = null)
    {
        $date = !empty($date)
            ? Carbon::parse($date)->toDateString()
            : $this->today();
        $hasSamplerFilter = !empty($samplerId) || !empty($samplerName);
        $memberFilter = function ($query) use ($samplerId, $samplerName) {
            if ($samplerId) {
                $query->where('sampler_id', $samplerId);
            }

            if ($samplerName) {
                $query->where('sampler_name', 'like', '%' . $samplerName . '%');
            }
        };

        $dates = [$date];
        // Read only duration metadata for older work, not its full photo/event history.
        $ongoing = SamplerTrackingMember::with('session')->where('is_active', true)
            ->when($hasSamplerFilter, $memberFilter)
            ->whereHas('session', function ($query) use ($date) {
                $query->where('is_active', true)
                    ->where(function ($q) {
                        $q->whereNull('nama_perusahaan')
                            ->orWhereRaw('LOWER(TRIM(nama_perusahaan)) != ?', ['cuti']);
                    })
                    ->whereDate('tanggal_sampling', '<', $date);
            })->get();
        foreach ($ongoing as $member) {
            if (Carbon::parse($member->session->tanggal_sampling)->addDays(max(0, SamplerTrackingActivity::duration($member) - 1))->toDateString() >= $date) {
                $dates[] = $member->session->tanggal_sampling;
            }
        }

        $sessions = SamplerTrackingSession::with([
            'activeMembers.events' => function ($query) {
                $query->orderBy('event_at')->orderBy('id');
            },
            'activeMembers.events.triggeredBy',
        ])
            ->where('is_active', true)
            ->where(function ($query) {
                $query->whereNull('nama_perusahaan')
                    ->orWhereRaw('LOWER(TRIM(nama_perusahaan)) != ?', ['cuti']);
            })
            ->whereHas('activeMembers', $memberFilter)
            ->whereIn('tanggal_sampling', array_unique($dates))
            ->when($sessionIds !== null, function ($query) use ($sessionIds) { $query->whereIn('id', $sessionIds); })
            ->orderBy('tanggal_sampling')
            ->orderBy('jam_mulai')
            ->orderBy('nama_perusahaan')
            ->orderBy('no_order')
            ->orderBy('id')
            ->get();

        $customerIds = OrderHeader::whereIn('no_order', $sessions->pluck('no_order')->filter()->unique())
            ->where('is_active', true)
            ->orderByDesc('id')
            ->get(['no_order', 'id_pelanggan'])
            ->unique('no_order')
            ->pluck('id_pelanggan', 'no_order');
        foreach ($sessions as $session) {
            $session->id_pelanggan = $customerIds->get($session->no_order);
        }

        foreach ($sessions as $session) {
            foreach ($session->activeMembers as $member) {
                if (!SamplerTrackingActivity::hasEvent($member, 'departure')) {
                    $departure = $this->departureForMember($member, $session->tanggal_sampling);
                    if ($departure) {
                        $reference = clone $departure;
                        $reference->is_journey_reference = true;
                        $member->setRelation('events', $member->events->prepend($reference)->values());
                    }
                }
                // Pulang di PT take-out tetap jadi penutup journey untuk PT aktif.
                if (!SamplerTrackingActivity::hasEvent($member, 'return')) {
                    $return = $this->returnForMember($member, $session->tanggal_sampling);
                    if ($return) {
                        $reference = clone $return;
                        $reference->is_journey_reference = true;
                        $member->setRelation('events', $member->events->push($reference)->values());
                    }
                }
            }
        }

        // Consolidate first so shorter orders at the same stop are not dropped during multi-day work.
        return SamplerTrackingCheckpoint::attachToSessions(
            $this->attachSessionActivityOpenFlags(
                $this->attachSessionStartSampling($this->attachSessionPicContacts(
                    $this->consolidateActivities($this->applyRouteOverrides($sessions, $date, $samplerId, $samplerName))
                        ->filter(function ($session) use ($date, $samplerId, $samplerName, $hasSamplerFilter) {
                            if ($session->tanggal_sampling === $date) return true;
                            return $session->activeMembers->contains(function ($member) use ($session, $date, $samplerId, $samplerName, $hasSamplerFilter) {
                                if ($hasSamplerFilter) {
                                    $own = $samplerId ? (string) $member->sampler_id === (string) $samplerId : $member->sampler_name === $samplerName;
                                    if (!$own) {
                                        return false;
                                    }
                                }
                                return !SamplerTrackingActivity::hasEvent($member, 'return')
                                    && Carbon::parse($session->tanggal_sampling)->addDays(max(0, SamplerTrackingActivity::duration($member) - 1))->toDateString() >= $date;
                            });
                        })->values()
                )),
                $samplerId,
                $samplerName
            )
        );
    }

    public function applyActivityOpenToMember($session, $member, SamplerTrackingActivityOpenService $openService = null): bool
    {
        if (!$member || !$member->sampler_id) {
            return false;
        }

        $openService = $openService ?: new SamplerTrackingActivityOpenService();
        $sessionIds = array_map('intval', $session->activity_session_ids ?? [$session->id]);
        $memberGrant = $openService->activeGrantForMember(
            $member->sampler_id,
            (int) $member->id,
            $sessionIds,
            (int) $member->sampler_tracking_session_id,
            SamplerTrackingActivity::grantMemberIds($member)
        );
        $memberPayload = $openService->payload($memberGrant);
        $memberOpen = $memberPayload !== null;
        $member->setAttribute('activity_parallel_open', $memberOpen);
        $member->setAttribute('activity_open', $memberPayload);

        return $memberOpen;
    }

    public function syncSessionActivityOpenFlags($session, SamplerTrackingActivityOpenService $openService = null): void
    {
        $openService = $openService ?: new SamplerTrackingActivityOpenService();
        $grant = null;
        $sessionOpen = false;

        foreach ($session->activeMembers as $member) {
            if ($this->applyActivityOpenToMember($session, $member, $openService)) {
                $sessionOpen = true;
                $grant = $openService->activeGrantForMember(
                    $member->sampler_id,
                    (int) $member->id,
                    array_map('intval', $session->activity_session_ids ?? [$session->id]),
                    (int) $member->sampler_tracking_session_id,
                    SamplerTrackingActivity::grantMemberIds($member)
                );
            }
        }

        $session->setAttribute('activity_parallel_open', $sessionOpen);
        $session->setAttribute('activity_open', $openService->payload($grant));
    }

    public function attachSessionActivityOpenFlags($sessions, $samplerId = null, $samplerName = null)
    {
        $openService = new SamplerTrackingActivityOpenService();

        return collect($sessions)->map(function ($session) use ($openService, $samplerId, $samplerName) {
            foreach ($session->activeMembers as $member) {
                $own = $samplerId
                    ? (string) $member->sampler_id === (string) $samplerId
                    : ($samplerName === null || $samplerName === ''
                        ? true
                        : mb_strtolower(trim((string) $member->sampler_name)) === mb_strtolower(trim((string) $samplerName)));
                if (!$own || !$member->sampler_id) {
                    continue;
                }

                $this->applyActivityOpenToMember($session, $member, $openService);
            }

            $sessionOpen = $session->activeMembers->contains(function ($member) {
                return $member->getAttribute('activity_parallel_open') === true;
            });
            $session->setAttribute('activity_parallel_open', $sessionOpen);
            if ($sessionOpen) {
                $openMember = $session->activeMembers->first(function ($member) {
                    return $member->getAttribute('activity_parallel_open') === true;
                });
                $session->setAttribute('activity_open', $openMember ? $openMember->getAttribute('activity_open') : null);
            } else {
                $session->setAttribute('activity_open', null);
            }

            return $session;
        });
    }

    public function departureForMember($member, $date)
    {
        $own = $member->events->firstWhere('event_type', 'departure');
        if ($own) return $own;
        if (!$member->sampler_id) return null;
        // A recorded check-in binds this visit to the journey active at arrival.
        // A journey can span dates while its started assignments still cover the target date.
        // Include inactive members/sessions so take-out PT pertama tidak memutus berangkat.
        $checkin = $member->events->where('event_type', 'checkin')->sortBy('event_at')->first();
        $at = $checkin ? $checkin->event_at : $this->now()->toDateTimeString();
        $latest = $this->journeyMilestoneQuery($member->sampler_id, $date)
            ->join('sampler_tracking_members as origin', 'origin.id', '=', 'sampler_tracking_events.sampler_tracking_member_id')
            ->join('sampler_tracking_sessions as trip', 'trip.id', '=', 'origin.sampler_tracking_session_id')
            ->select('sampler_tracking_events.*', 'trip.tanggal_sampling as departure_date', 'origin.effective_duration as departure_duration')
            ->where('event_at', '<=', $at)
            ->when($checkin, function ($query) use ($checkin) {
                $query->where(function ($before) use ($checkin) {
                    $before->where('event_at', '<', $checkin->event_at)
                        ->orWhere(function ($sameTime) use ($checkin) {
                            $sameTime->where('event_at', $checkin->event_at)->where('sampler_tracking_events.id', '<', $checkin->id);
                        });
                });
            })
            ->orderByDesc('event_at')->orderByDesc('sampler_tracking_events.id')->first();
        if (!$latest || $latest->event_type !== 'departure') return null;

        $due = Carbon::parse($latest->departure_date)->addDays(max(0, (int) $latest->departure_duration - 1));
        unset($latest->departure_date, $latest->departure_duration);
        if ($date <= $due->toDateString()) return $latest;

        // Pertahankan bukti kunjungan yang sudah check-in saat perjalanan melewati tengah malam.
        if ($checkin && $date === $due->copy()->addDay()->toDateString()
            && substr($checkin->event_at, 0, 10) === $date) {
            return $latest;
        }

        return $this->journeyCoversDate($member->sampler_id, $latest, $due, $date, $at) ? $latest : null;
    }

    private function journeyCoversDate($samplerId, SamplerTrackingEvent $departure, Carbon $due, $date, $at): bool
    {
        // Hanya check-in selama perjalanan aktif yang bisa menyambung durasi ke PT berikutnya.
        $stops = DB::table('sampler_tracking_events as e')
            ->join('sampler_tracking_members as m', 'm.id', '=', 'e.sampler_tracking_member_id')
            ->join('sampler_tracking_sessions as s', 's.id', '=', 'm.sampler_tracking_session_id')
            ->where('m.sampler_id', $samplerId)
            ->where('m.is_active', true)->where('s.is_active', true)
            ->where('e.event_type', 'checkin')
            ->whereBetween('e.event_at', [$departure->event_at, $at])
            ->where('s.tanggal_sampling', '<', $date)
            ->whereRaw("LOWER(TRIM(COALESCE(s.nama_perusahaan, ''))) != 'cuti'")
            ->orderBy('e.event_at')
            ->get(['s.tanggal_sampling', 'm.effective_duration', 'e.event_at']);

        foreach ($stops as $stop) {
            $arrival = substr($stop->event_at, 0, 10);
            if ($arrival > $due->toDateString()) break;
            if ($stop->tanggal_sampling > $arrival) continue;
            $end = Carbon::parse($stop->tanggal_sampling)->addDays(max(0, (int) $stop->effective_duration - 1));
            if ($end->gt($due)) $due = $end;
            if ($date <= $due->toDateString()) return true;
        }
        return false;
    }

    /**
     * Pulang journey (termasuk dari PT yang sudah take-out) untuk sampler pada tanggal assignment.
     * Hanya berlaku selama tanggal assignment masih di dalam journey yang ditutup return itu.
     */
    public function returnForMember($member, $date)
    {
        $own = $member->events->firstWhere('event_type', 'return');
        if ($own) {
            return $own;
        }
        if (!$member->sampler_id) {
            return null;
        }

        $latest = $this->journeyMilestoneQuery($member->sampler_id, $date)
            ->with('member.session')
            ->orderByDesc('event_at')
            ->orderByDesc('id')
            ->first();

        if (!$latest || $latest->event_type !== 'return') {
            return null;
        }

        $returnDate = optional(optional($latest->member)->session)->tanggal_sampling;
        // Assignment setelah hari pulang = journey baru; jangan inject pulang lama.
        if ($returnDate && (string) $date > (string) $returnDate) {
            return null;
        }

        return $latest;
    }

    /**
     * Milestone berangkat/pulang sampler untuk journey assignment date.
     * Tidak memfilter is_active — bukti di PT take-out tetap jadi anchor.
     */
    protected function journeyMilestoneQuery($samplerId, $date)
    {
        return SamplerTrackingEvent::whereIn('event_type', ['departure', 'return'])
            ->whereHas('member', function ($query) use ($samplerId, $date) {
                $query->where('sampler_id', $samplerId)
                    ->whereHas('session', function ($session) use ($date) {
                        $session->where('tanggal_sampling', '<=', $date)
                            ->where(function ($company) {
                                $company->whereNull('nama_perusahaan')
                                    ->orWhereRaw('LOWER(TRIM(nama_perusahaan)) != ?', ['cuti']);
                            });
                    });
            });
    }

    public function consolidateActivities($sessions)
    {
        return SamplerTrackingActivity::consolidate($sessions);
    }
    public function dataTableByDate($request, $samplerId = null, $samplerName = null)
    {
        $date = $request->input('tanggal') ?: $this->today();
        $this->pruneEmptyShellSessions($date);
        $sessions = $this->listByDate($date, $samplerId, $samplerName);
        $rows = $this->releaseUnblockedOverdueRows(
            $this->attachParallelCheckinMeta(
                $this->finalizeMonitorTrackingRows(
                    $this->buildTrackingRows($sessions)
                ),
                $sessions,
                $date
            )
        );
        $trackingStatusCounts = $this->trackingStatusCounts($rows);

        $rows = $this->filterForMonitorTab($rows, $request->input('tracking_status'));
        $recordsTotal = $rows->count();

        $rows = $this->filterTrackingRows($rows, $request);
        $recordsFiltered = $rows->count();
        $rows = $this->sortTrackingRows($rows, $request)->values();

        $start = (int) ($request->start ?? 0);
        $length = (int) ($request->length ?? 25);
        if ($length > -1) {
            $rows = $rows->slice($start, $length)->values();
        }

        return [
            'draw' => (int) ($request->draw ?? 0),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'tracking_status_counts' => $trackingStatusCounts,
            'data' => $rows->values(),
            'open_activity_access' => null,
        ];
    }

    public function listTrackingRows($date = null, $samplerId = null, $samplerName = null, $trackingStatus = null, $sessionIds = null)
    {
        $sessions = $this->listByDate($date, $samplerId, $samplerName, $sessionIds);
        $rows = $this->attachParallelCheckinMeta(
            $this->finalizeMonitorTrackingRows(
                $this->buildTrackingRows($sessions)
            ),
            $sessions,
            $date
        );
        $trackingStatusCounts = $this->trackingStatusCounts($rows);
        $rows = $this->filterForMonitorTab($rows, $trackingStatus);

        return [
            'data' => $rows->values(),
            'tracking_status_counts' => $trackingStatusCounts,
        ];
    }

    // app/Services/SamplerTrackingService.php

public function buildTrackingRows($sessions)
{
    $sessionsByTeam = collect();

    foreach ($sessions as $session) {
        if (strtolower(trim($session->nama_perusahaan ?? '')) === 'cuti') {
            continue;
        }

        $date = $session->tanggal_sampling ?: '-';

        // A sampler with a different effective duration has an independent
        // checkout/return lifecycle, so it must be a separate monitor row.
        $session->activeMembers->groupBy(function ($member) {
            return (string) $this->firstFilledValue([
                $member->effective_duration,
                $member->durasi_personal,
                $member->duration,
                $member->durasi,
            ]);
        })->each(function ($members) use ($date, $session, $sessionsByTeam) {
            // Retain daily-route consolidation, but only for team members
            // whose effective duration is the same.
            $memberKeys = $members->map(function ($member) {
                return $member->sampler_id
                    ? 'id:' . $member->sampler_id
                    : 'name:' . mb_strtolower(trim((string) $member->sampler_name));
            })->unique()->sort()->values()->all();
            $duration = $this->firstFilledValue([
                optional($members->first())->effective_duration,
                optional($members->first())->durasi_personal,
                optional($members->first())->duration,
                optional($members->first())->durasi,
            ]);
            $teamKey = $memberKeys
                ? json_encode([$date, $memberKeys, 'duration:' . (string) $duration])
                : ($date . '|session-' . $session->id . '|duration:' . (string) $duration);

            if (!$sessionsByTeam->has($teamKey)) {
                $sessionsByTeam->put($teamKey, [
                    'group_key' => $teamKey,
                    'date' => $date,
                    'session' => $session,
                    'sessions' => collect(),
                    'members' => collect(),
                    'samplers' => collect(),
                    'events' => collect(),
                    'no_orders' => collect(),
                    'perusahaan' => collect(),
                    'durations' => collect(),
                    'duration_values' => collect(),
                    'movement_groups' => collect(),
                    'statuses' => collect(),
                    'jam_mulai' => null,
                    'jam_selesai' => null,
                ]);
            }

            $item = $sessionsByTeam->get($teamKey);
            $item['sessions']->push($session);

            foreach ($members as $member) {
                $samplerName = $member->sampler_name ?: ($member->sampler_id ?: '-');
                $item['members']->push($member);
                $item['samplers']->push($samplerName);
                $item['events'] = $item['events']->merge($member->events ?: collect());
                $item['durations']->push($this->durationLabel($this->firstFilledValue([$member->effective_duration, $member->durasi_personal, $member->duration, $member->durasi])));
                $item['duration_values']->push($this->firstFilledValue([$member->effective_duration, $member->durasi_personal, $member->duration, $member->durasi]));
                $item['movement_groups']->push($member->current_movement_group ?: '-');
            }

            $item['no_orders']->push($session->no_order ?: ($session->no_quotation ?: '-'));
            $item['perusahaan']->push($session->nama_perusahaan ?: '-');
            $item['statuses']->push($session->status ?: '-');

            if ($session->jam_mulai && (!$item['jam_mulai'] || $session->jam_mulai < $item['jam_mulai'])) {
                $item['jam_mulai'] = $session->jam_mulai;
            }

            if ($session->jam_selesai && (!$item['jam_selesai'] || $session->jam_selesai > $item['jam_selesai'])) {
                $item['jam_selesai'] = $session->jam_selesai;
            }

            $sessionsByTeam->put($teamKey, $item);
        });
    }

    // Map output per baris
    return $sessionsByTeam->values()->map(function ($row) {
        $row['events'] = $row['events']->unique('id')->values();
        $noOrders = $this->uniqueValues($row['no_orders']);
        $perusahaan = $this->uniqueValues($row['perusahaan']);
        $samplers = $this->uniqueValues($row['samplers']);
        $durations = $this->uniqueValues($row['durations']);
        $statuses = $this->uniqueValues($row['statuses']);
        $movementGroups = $this->uniqueValues($row['movement_groups']);
        $lastEvent = $this->latestEvent($this->meaningfulTrackingEvents($row['events']));
        $meaningfulEvents = $this->meaningfulTrackingEvents($row['events']);

        return [
            'row_id' => $row['date'] . '-' . md5($row['group_key']),
            'group_key' => $row['group_key'],
            'session' => $row['session'],
            'member' => $row['members']->first(),
            'sessions' => $row['sessions']->values(),
            'members' => $row['members']->unique('id')->values(),
            'events' => $row['events']->values(),
            'tanggal_sampling' => $row['date'],
            'jam' => ($row['jam_mulai'] ?: '-') . ' - ' . ($row['jam_selesai'] ?: '-'),
            'jam_mulai' => $row['jam_mulai'],
            'jam_selesai' => $row['jam_selesai'],
            'no_order' => count($noOrders) > 0 ? implode(', ', $noOrders) : '-',
            'perusahaan_list' => $perusahaan,
            'nama_perusahaan' => count($perusahaan) > 0 ? implode(', ', $perusahaan) : '-',
            'sampler_list' => $samplers,
            'samplers' => $samplers,
            'sampler' => count($samplers) > 0 ? implode(', ', $samplers) : '-',
            'durasi' => count($durations) > 0 ? implode(', ', $durations) : '-',
            'movement_group' => $this->teamMovementCode($row['date'], $row['group_key']),
            'internal_movement_groups' => $movementGroups,
            'total_event' => $meaningfulEvents->count(),
            'last_event' => $lastEvent ? (($lastEvent->event_type ?: '-') . ' - ' . ($lastEvent->event_at ?: '-')) : '-',
            'status' => count($statuses) > 0 ? implode(', ', $statuses) : '-',
            'tracking_status' => $this->resolveTrackingStatus(
                $row['events'],
                $row['date'],
                $row['jam_mulai'],
                $row['jam_selesai'],
                $row['duration_values']->max()
            ),
            'checkpoints' => SamplerTrackingCheckpoint::forTrackingRow([
                'tanggal_sampling' => $row['date'],
                'members' => $row['members']->unique('id')->values(),
                'events' => $row['events']->values(),
                'durasi' => $row['duration_values']->max(),
            ]),
        ];
    })->filter(function ($row) {
        if (strtolower(trim($row['nama_perusahaan'] ?? '')) === 'cuti') {
            return false;
        }

        return !$this->isEmptyTrackingShellRow($row);
    })->values();
}

    /**
     * Monitor web: normalisasi baris tabel (gabung perjalanan + status journey).
     * Tidak memengaruhi listByDate / activity Apps FDL.
     */
    public function finalizeMonitorTrackingRows($rows)
    {
        return $this->applyMonitorJourneyTrackingStatus(
            $this->attachMonitorJourneyReturnEvents(
                $this->mergeMonitorRowsByExtendedJourney(
                    $this->mergeMonitorRowsByDailyJourney($rows)
                )
            )
        );
    }

    /**
     * Sertakan event pulang dari PT lanjutan sebagai referensi journey di payload monitor
     * agar detail web tidak menampilkan "Belum pulang" untuk kunjungan yang sudah ditutup.
     */
    protected function attachMonitorJourneyReturnEvents($rows)
    {
        $journey = new SamplerTrackingJourney();

        return collect($rows)->map(function ($row) use ($journey) {
            $events = collect($row['events'] ?? []);
            if ($events->contains(function ($event) {
                return $this->eventValue($event, 'event_type') === 'return'
                    && !$this->eventIsJourneyReference($event);
            })) {
                return $row;
            }

            $return = null;
            foreach (collect($row['members'] ?? []) as $member) {
                if (!($member instanceof SamplerTrackingMember)) {
                    continue;
                }
                $member->loadMissing(['session', 'events']);
                $assignmentDate = optional($member->session)->tanggal_sampling ?: ($row['tanggal_sampling'] ?? null);
                if (!$assignmentDate) {
                    continue;
                }
                $candidate = $journey->returnClosingMember($member, (string) $assignmentDate);
                if ($candidate) {
                    $return = $candidate;
                    break;
                }
            }

            if (!$return) {
                return $row;
            }

            $reference = clone $return;
            $reference->is_journey_reference = true;
            if ($returnSessionId = (int) optional($return->member)->sampler_tracking_session_id) {
                $ownSessionIds = collect($row['sessions'] ?? [])->map(function ($session) {
                    return is_object($session) ? (int) $session->id : (int) ($session['id'] ?? 0);
                })->filter()->values();
                if ($ownSessionIds->isNotEmpty() && !$ownSessionIds->contains($returnSessionId)) {
                    $closingOrder = optional(optional($return->member)->session)->no_order;
                    if ($closingOrder) {
                        $reference->note = trim(($reference->note ? $reference->note . ' ' : '')
                            . '(Pulang dicatat setelah kunjungan lanjutan ' . $closingOrder . ')');
                    }
                }
            }

            $row['events'] = $events->push($reference)->unique('id')->values()->all();

            return $row;
        })->values();
    }

    protected function applyMonitorJourneyTrackingStatus($rows)
    {
        return collect($rows)->map(function ($row) {
            $row['tracking_status'] = $this->resolveMonitorRowTrackingStatus($row);

            return $row;
        })->values();
    }

    /**
     * Status monitor: selain event return di baris, hormati penutupan perjalanan lintas PT/tanggal
     * (return di hari lanjutan menutup kunjungan 1×24 jam hari sebelumnya).
     */
    public function resolveMonitorRowTrackingStatus(array $row): string
    {
        $members = collect($row['members'] ?? []);
        if ($members->isEmpty() && !empty($row['member'])) {
            $members = collect([$row['member']]);
        }

        $durationValues = $members->map(function ($member) {
            return SamplerTrackingActivity::duration($member);
        });

        $status = $this->resolveTrackingStatus(
            $row['events'] ?? [],
            $row['tanggal_sampling'] ?? null,
            $row['jam_mulai'] ?? null,
            $row['jam_selesai'] ?? null,
            $durationValues->max()
        );

        if ($status === 'completed') {
            return 'completed';
        }

        if ($members->isEmpty()) {
            return $status;
        }

        $stopsComplete = $members->every(function ($member) {
            return is_object($member)
                && SamplerTrackingActivity::hasEvent($member, 'checkin')
                && SamplerTrackingActivity::hasEvent($member, 'checkout');
        });

        if (!$stopsComplete) {
            return $status;
        }

        $journey = new SamplerTrackingJourney();
        $journeyComplete = $members->every(function ($member) use ($journey) {
            if (!is_object($member) || !$member->sampler_id) {
                return false;
            }

            if ($member instanceof SamplerTrackingMember) {
                $member->loadMissing('session');
            }

            $memberDate = optional($member->session)->tanggal_sampling;
            if (!$memberDate) {
                return false;
            }

            return $journey->isComplete($member, (string) $memberDate);
        });

        return $journeyComplete ? 'completed' : $status;
    }

    /**
     * Gabung baris tim yang sama (sampler) di tanggal berbeda bila lanjutan satu perjalanan
     * (mis. 1×24 jam 11 Nov + PT lanjutan 12 Nov).
     */
    public function mergeMonitorRowsByExtendedJourney($rows)
    {
        $rows = collect($rows)->values();
        if ($rows->count() < 2) {
            return $rows;
        }

        return $rows->groupBy(function ($row) {
            $keys = $this->rowSamplerIdentityKeys($row);

            return $keys === []
                ? 'row:' . ($row['row_id'] ?? md5(json_encode($row)))
                : json_encode($keys);
        })->flatMap(function ($group) {
            if ($group->count() < 2) {
                return $group;
            }

            $sorted = $group->sortBy('tanggal_sampling')->values()->all();

            return collect($this->buildMonitorJourneyChains($sorted))->map(function ($chain) {
                if (count($chain) === 1) {
                    return $chain[0];
                }

                return $this->mergeMonitorTrackingRows($chain);
            });
        })->values();
    }

    protected function buildMonitorJourneyChains(array $rows): array
    {
        if (count($rows) <= 1) {
            return [$rows];
        }

        $chains = [];
        $current = [$rows[0]];

        for ($index = 1; $index < count($rows); $index++) {
            if ($this->monitorRowsShareExtendedJourney($current[count($current) - 1], $rows[$index])) {
                $current[] = $rows[$index];
                continue;
            }

            $chains[] = $current;
            $current = [$rows[$index]];
        }

        $chains[] = $current;

        return $chains;
    }

    protected function monitorRowsShareExtendedJourney(array $earlier, array $later): bool
    {
        $earlierDate = $earlier['tanggal_sampling'] ?? '';
        $laterDate = $later['tanggal_sampling'] ?? '';
        if (!$earlierDate || !$laterDate || $laterDate <= $earlierDate) {
            return false;
        }

        $laterSessionIds = collect($later['sessions'] ?? [])->map(function ($session) {
            return is_object($session) ? (int) $session->id : (int) ($session['id'] ?? 0);
        })->filter()->values()->all();

        if ($laterSessionIds === []) {
            return false;
        }

        foreach (collect($earlier['members'] ?? []) as $member) {
            if (!($member instanceof SamplerTrackingMember)) {
                continue;
            }
            if (!SamplerTrackingActivity::hasEvent($member, 'checkin')) {
                continue;
            }

            $member->loadMissing('session');
            $assignmentDate = optional($member->session)->tanggal_sampling ?: $earlierDate;
            $due = Carbon::parse($assignmentDate)->addDays(max(0, SamplerTrackingActivity::duration($member) - 1))->toDateString();
            $extension = (new SamplerTrackingJourney())->extension($member, (string) $assignmentDate, $due);
            if (!$extension) {
                continue;
            }

            foreach ($extension['assignments'] ?? [] as $assignment) {
                if (in_array((int) ($assignment['session_id'] ?? 0), $laterSessionIds, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Monitor web: gabung baris tim yang sama (sampler + tanggal) terpisah hanya karena durasi,
     * mis. 1×24 jam + lanjutan sesaat dalam satu perjalanan harian. Tidak memengaruhi listByDate Apps FDL.
     */
    public function mergeMonitorRowsByDailyJourney($rows)
    {
        $rows = collect($rows);
        if ($rows->count() < 2) {
            return $rows->values();
        }

        return $rows->groupBy(function ($row) {
            $keys = $this->rowSamplerIdentityKeys($row);
            if ($keys === []) {
                return 'row:' . ($row['row_id'] ?? md5(json_encode($row)));
            }

            return ($row['tanggal_sampling'] ?? '-') . '|' . json_encode($keys);
        })->map(function ($group, $bucketKey) {
            if (strpos((string) $bucketKey, 'row:') === 0 || $group->count() === 1) {
                return $group->first();
            }

            return $this->mergeMonitorTrackingRows($group->values()->all());
        })->values();
    }

    protected function rowSamplerIdentityKeys(array $row): array
    {
        $members = collect($row['members'] ?? []);
        if ($members->isEmpty() && !empty($row['member'])) {
            $members = collect([$row['member']]);
        }

        return $members->map(function ($member) {
            $samplerId = is_object($member) ? ($member->sampler_id ?? null) : ($member['sampler_id'] ?? null);
            if ($samplerId) {
                return 'id:' . $samplerId;
            }

            $name = is_object($member) ? ($member->sampler_name ?? '') : ($member['sampler_name'] ?? '');

            return 'name:' . mb_strtolower(trim((string) $name));
        })->filter(function ($key) {
            return $key !== 'name:' && $key !== 'id:';
        })->unique()->sort()->values()->all();
    }

    protected function mergeMonitorTrackingRows(array $rows): array
    {
        $rows = collect($rows);
        $date = $rows->pluck('tanggal_sampling')->filter(function ($value) {
            return $value && $value !== '-';
        })->sort()->first() ?: ($rows->first()['tanggal_sampling'] ?? '-');
        $samplerKeys = $this->rowSamplerIdentityKeys($rows->first());

        $sessions = $rows->flatMap(function ($row) {
            return collect($row['sessions'] ?? []);
        })->unique(function ($session) {
            return is_object($session) ? (int) $session->id : (int) ($session['id'] ?? 0);
        })->values();

        $members = $rows->flatMap(function ($row) {
            return collect($row['members'] ?? []);
        })->unique(function ($member) {
            return is_object($member) ? (int) $member->id : (int) ($member['id'] ?? 0);
        })->values();

        $events = $rows->flatMap(function ($row) {
            return collect($row['events'] ?? []);
        })->unique(function ($event) {
            return is_object($event) ? (int) $event->id : (int) ($event['id'] ?? 0);
        })->sortBy(function ($event) {
            return is_object($event) ? ($event->event_at ?? '') : ($event['event_at'] ?? '');
        })->values();

        $noOrders = collect();
        $perusahaan = collect();
        $durations = collect();
        $durationValues = collect();
        $movementGroups = collect();
        $statuses = collect();
        $samplers = collect();
        $jamMulai = null;
        $jamSelesai = null;

        foreach ($members as $member) {
            $samplerName = is_object($member)
                ? ($member->sampler_name ?: ($member->sampler_id ?: '-'))
                : ($member['sampler_name'] ?? ($member['sampler_id'] ?? '-'));
            $samplers->push($samplerName);
            $durationValues->push($this->firstFilledValue([
                is_object($member) ? $member->effective_duration : ($member['effective_duration'] ?? null),
                is_object($member) ? ($member->durasi_personal ?? null) : ($member['durasi_personal'] ?? null),
                is_object($member) ? ($member->duration ?? null) : ($member['duration'] ?? null),
                is_object($member) ? ($member->durasi ?? null) : ($member['durasi'] ?? null),
            ]));
            $durations->push($this->durationLabel($durationValues->last()));
            $movementGroups->push(is_object($member) ? ($member->current_movement_group ?? '-') : ($member['current_movement_group'] ?? '-'));
        }

        foreach ($rows as $row) {
            foreach ($this->splitRowListField($row['no_order'] ?? '-') as $value) {
                $noOrders->push($value);
            }
            $companyList = $row['perusahaan_list'] ?? null;
            if (!is_array($companyList) || count($companyList) === 0) {
                $companyList = $this->splitRowListField($row['nama_perusahaan'] ?? '-');
            }
            foreach ($companyList as $value) {
                $perusahaan->push($value);
            }
            foreach ($this->splitRowListField($row['status'] ?? '-') as $value) {
                $statuses->push($value);
            }
            if (!empty($row['jam_mulai']) && (!$jamMulai || $row['jam_mulai'] < $jamMulai)) {
                $jamMulai = $row['jam_mulai'];
            }
            if (!empty($row['jam_selesai']) && (!$jamSelesai || $row['jam_selesai'] > $jamSelesai)) {
                $jamSelesai = $row['jam_selesai'];
            }
        }

        $noOrders = $this->uniqueValues($noOrders);
        $perusahaan = $this->uniqueValues($perusahaan);
        $samplers = $this->uniqueValues($samplers);
        $durations = $this->uniqueValues($durations);
        $statuses = $this->uniqueValues($statuses);
        $movementGroups = $this->uniqueValues($movementGroups);

        $primaryMember = $members->sortByDesc(function ($member) {
            return SamplerTrackingActivity::duration($member);
        })->first();

        $primarySession = $sessions->first(function ($session) use ($primaryMember) {
            $sessionId = is_object($session) ? (int) $session->id : (int) ($session['id'] ?? 0);
            $memberSessionId = is_object($primaryMember)
                ? (int) $primaryMember->sampler_tracking_session_id
                : (int) ($primaryMember['sampler_tracking_session_id'] ?? 0);

            return $memberSessionId > 0 && $sessionId === $memberSessionId;
        }) ?: $sessions->first();

        $journeyTag = $rows->pluck('tanggal_sampling')->unique()->count() > 1 ? 'journey:extended' : 'journey:daily';
        $groupKey = json_encode([$date, $samplerKeys, $journeyTag]);
        $meaningfulEvents = $this->meaningfulTrackingEvents($events);
        $lastEvent = $this->latestEvent($meaningfulEvents);

        $mergedRow = [
            'row_id' => $date . '-' . md5($groupKey),
            'group_key' => $groupKey,
            'session' => $primarySession,
            'member' => $primaryMember,
            'sessions' => $sessions,
            'members' => $members,
            'events' => $events,
            'tanggal_sampling' => $date,
            'jam' => ($jamMulai ?: '-') . ' - ' . ($jamSelesai ?: '-'),
            'jam_mulai' => $jamMulai,
            'jam_selesai' => $jamSelesai,
            'no_order' => count($noOrders) > 0 ? implode(', ', $noOrders) : '-',
            'perusahaan_list' => $perusahaan,
            'nama_perusahaan' => count($perusahaan) > 0 ? implode(', ', $perusahaan) : '-',
            'sampler_list' => $samplers,
            'samplers' => $samplers,
            'sampler' => count($samplers) > 0 ? implode(', ', $samplers) : '-',
            'durasi' => count($durations) > 0 ? implode(', ', $durations) : '-',
            'movement_group' => $this->teamMovementCode($date, $groupKey),
            'internal_movement_groups' => $movementGroups,
            'total_event' => $meaningfulEvents->count(),
            'last_event' => $lastEvent ? (($lastEvent->event_type ?: '-') . ' - ' . ($lastEvent->event_at ?: '-')) : '-',
            'status' => count($statuses) > 0 ? implode(', ', $statuses) : '-',
        ];

        $mergedRow['tracking_status'] = $this->resolveMonitorRowTrackingStatus($mergedRow);

        return $mergedRow;
    }

    protected function splitRowListField($value): array
    {
        if (is_array($value)) {
            return collect($value)->filter(function ($item) {
                return $this->isFilledTrackingLabel($item);
            })->all();
        }

        $text = trim((string) $value);
        if ($text === '' || $text === '-') {
            return [];
        }

        return array_values(array_filter(preg_split('/\s*,\s*/', $text) ?: [], function ($item) {
            return $this->isFilledTrackingLabel($item);
        }));
    }

    /**
     * Baris session aktif tanpa identitas kunjungan & tanpa event — sisa sync/reschedule.
     * Quotation/order di DB saja (tanpa perusahaan/sampler/event) tetap dianggap shell.
     */
    public function isEmptyTrackingShellRow(array $row): bool
    {
        if ($this->meaningfulTrackingEventCount($row) > 0) {
            return false;
        }

        return !$this->rowHasMonitorIdentity($row);
    }

    /**
     * Baris monitor tanpa perusahaan/order/sampler/durasi yang terisi — tampilan "- - - -".
     */
    public function rowHasMonitorIdentity(array $row): bool
    {
        foreach ([
            $row['nama_perusahaan'] ?? null,
            $row['no_order'] ?? null,
            $row['sampler'] ?? null,
            $row['durasi'] ?? null,
        ] as $value) {
            if ($this->isFilledTrackingLabel($value)) {
                return true;
            }
        }

        $members = collect($row['members'] ?? []);
        if ($members->isEmpty() && !empty($row['member'])) {
            $members = collect([$row['member']]);
        }

        return $members->contains(function ($member) {
            $name = is_array($member)
                ? ($member['sampler_name'] ?? null)
                : ($member->sampler_name ?? null);

            return $this->isFilledTrackingLabel($name);
        });
    }

    public function meaningfulTrackingEventCount(array $row): int
    {
        return $this->meaningfulTrackingEvents($row['events'] ?? [])->count();
    }

    protected function meaningfulTrackingEvents($events)
    {
        return collect($events)->reject(function ($event) {
            return $this->eventIsJourneyReference($event);
        })->values();
    }

    /**
     * Aktivitas yang tampil di kolom, termasuk event referensi perjalanan.
     */
    protected function displayedLastEventType(array $row): string
    {
        $events = collect($row['events'] ?? []);
        if ($events->isNotEmpty()) {
            $latest = $events->sortBy(function ($event) {
                $at = is_array($event) ? ($event['event_at'] ?? '') : ($event->event_at ?? '');
                $id = is_array($event) ? ($event['id'] ?? 0) : ($event->id ?? 0);

                return $at . '|' . str_pad((string) $id, 12, '0', STR_PAD_LEFT);
            })->last();
            $type = is_array($latest) ? ($latest['event_type'] ?? '') : ($latest->event_type ?? '');

            return strtolower(trim((string) $type));
        }

        return strtolower(trim(explode(' - ', (string) ($row['last_event'] ?? ''))[0]));
    }

    protected function eventIsJourneyReference($event): bool
    {
        if (is_object($event)) {
            return !empty($event->is_journey_reference);
        }

        if (is_array($event)) {
            return !empty($event['is_journey_reference']);
        }

        return false;
    }

    protected function isFilledTrackingLabel($value): bool
    {
        $text = trim((string) $value);

        return $text !== '' && $text !== '-';
    }

    public function archiveEmptyActiveSessionsForDate(string $date): void
    {
        $this->pruneEmptyShellSessions($date);
    }

    public function sessionHasMeaningfulTrackingData(SamplerTrackingSession $session): bool
    {
        foreach (['nama_perusahaan', 'no_order'] as $field) {
            if ($this->isFilledTrackingLabel($session->{$field} ?? null)) {
                return true;
            }
        }

        foreach ($session->activeMembers as $member) {
            if ($this->isFilledTrackingLabel($member->sampler_name ?? null)) {
                return true;
            }
        }

        return false;
    }

    public function pruneEmptyShellSessions(?string $date = null): int
    {
        $query = SamplerTrackingSession::with('activeMembers')
            ->where('is_active', true)
            ->whereDoesntHave('events');

        if ($date) {
            $query->whereDate('tanggal_sampling', Carbon::parse($date)->toDateString());
        }

        $archived = 0;
        $query->get()->each(function (SamplerTrackingSession $session) use (&$archived) {
            if ($this->sessionHasMeaningfulTrackingData($session)) {
                return;
            }
            $this->archiveTrackingSession($session);
            $this->clearOpenTroublesForSession((int) $session->id);
            $archived++;
        });

        return $archived;
    }

    protected function clearOpenTroublesForSession(int $sessionId): void
    {
        if (!Schema::hasTable(SamplerTrackingTroubleService::TABLE)
            || !Schema::hasColumn(SamplerTrackingTroubleService::TABLE, 'tracking_session_id')) {
            return;
        }

        $update = [
            'is_clear' => 1,
            'updated_at' => $this->now(),
        ];
        if (Schema::hasColumn(SamplerTrackingTroubleService::TABLE, 'cleared_at')) {
            $update['cleared_at'] = $this->now();
        }
        if (Schema::hasColumn(SamplerTrackingTroubleService::TABLE, 'is_active')) {
            $update['is_active'] = 0;
        }

        DB::table(SamplerTrackingTroubleService::TABLE)
            ->where('tracking_session_id', $sessionId)
            ->where('is_clear', 0)
            ->update($update);
    }

    public function filterTrackingRows($rows, $request)
    {
        $globalSearch = strtolower(trim($request->input('search.value', '')));
        $columns = $request->input('columns', []);

        return $rows->filter(function ($row) use ($globalSearch, $columns) {
            $searchText = strtolower(implode(' ', [
                $row['tanggal_sampling'] ?? '',
                $row['jam'] ?? '',
                $row['no_order'] ?? '',
                $row['nama_perusahaan'] ?? '',
                $row['sampler'] ?? '',
                $row['durasi'] ?? '',
                $row['movement_group'] ?? '',
                $row['last_event'] ?? '',
                $row['status'] ?? '',
                $row['tracking_status'] ?? '',
            ]));

            if ($globalSearch && strpos($searchText, $globalSearch) === false) {
                return false;
            }

            foreach ($columns as $column) {
                $columnSearch = strtolower(trim($column['search']['value'] ?? ''));
                $data = $column['data'] ?? null;

                if (!$columnSearch || !$data || !array_key_exists($data, $row)) {
                    continue;
                }

                if ($data === 'last_event') {
                    if ($this->displayedLastEventType($row) !== $columnSearch) {
                        return false;
                    }
                    continue;
                }

                $value = strtolower(is_array($row[$data]) ? implode(' ', $row[$data]) : (string) $row[$data]);
                if (strpos($value, $columnSearch) === false) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    public function sortTrackingRows($rows, $request)
    {
        $order = $request->input('order.0');
        $columns = $request->input('columns', []);

        if (!$order) {
            return $rows->sortBy(function ($row) {
                return ($row['jam_mulai'] ?: '') . '|' . ($row['nama_perusahaan'] ?: '');
            });
        }

        $columnIndex = (int) ($order['column'] ?? 0);
        $direction = strtolower($order['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $data = $columns[$columnIndex]['data'] ?? 'tanggal_sampling';

        return $direction === 'desc'
            ? $rows->sortByDesc(function ($row) use ($data) {
                return $row[$data] ?? '';
            })
            : $rows->sortBy(function ($row) use ($data) {
                return $row[$data] ?? '';
            });
    }

    protected function uniqueValues($values)
    {
        return collect($values)->filter(function ($value) {
            return $value !== null && $value !== '' && $value !== '-';
        })
            ->unique()
            ->values()
            ->all();
    }

    protected function latestEvent($events)
    {
        return collect($events)->sortByDesc(function ($event) {
            return $event->event_at ? strtotime($event->event_at) : 0;
        })->first();
    }

    protected function parseSamplerNames($value)
    {
        if (!$value) {
            return [];
        }

        if (is_array($value)) {
            $items = $value;
        } else {
            $decoded = json_decode($value, true);
            $items = json_last_error() === JSON_ERROR_NONE && is_array($decoded)
                ? $decoded
                : preg_split('/[,;|]/', $value);
        }

        return collect($items)
            ->map(function ($item) {
                if (is_array($item)) {
                    return $item['sampler'] ?? $item['nama'] ?? $item['name'] ?? null;
                }

                return $item;
            })
            ->filter(function ($item) {
                return $item !== null && trim((string) $item) !== '';
            })
            ->map(function ($item) {
                return trim((string) $item);
            })
            ->unique()
            ->values()
            ->all();
    }

    protected function resolveEffectiveDuration($personalDuration, $defaultDuration)
    {
        // Nilai 0 adalah durasi personal yang sah (sesaat), bukan nilai kosong.
        // Ini yang memungkinkan anggota tim punya durasi berbeda dari durasi tim.
        if ($personalDuration !== null && trim((string) $personalDuration) !== '') {
            return $personalDuration;
        }

        return $defaultDuration;
    }
    protected function firstFilledValue(array $values)
    {
        foreach ($values as $value) {
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }
    protected function durationLabel($value)
    {
        if ($value === null || $value === '') {
            return '-';
        }

        if (!is_numeric($value)) {
            return $value;
        }

        $numberValue = (int) $value;
        if ($numberValue === 0) {
            return 'Sesaat';
        }

        if ($numberValue === 1) {
            return '8 Jam';
        }

        return ($numberValue - 1) . ' x 24 Jam';
    }

    public function resolveTrackingStatus($events, $tanggalSampling = null, $jamMulai = null, $jamSelesai = null, $durationValue = null, $now = null)
    {
        $hasReturn = collect($events)->contains(function ($event) {
            return $this->eventValue($event, 'event_type') === 'return';
        });

        if ($hasReturn) {
            return 'completed';
        }

        $dueAt = $this->resolveTrackingDueAt($events, $tanggalSampling, $jamMulai, $jamSelesai, $durationValue);
        $now = $now instanceof Carbon ? $now->copy() : $this->now();

        if ($dueAt && $now->gt($dueAt)) {
            return 'overdue';
        }

        return 'ongoing';
    }

    protected function normalizeTrackingStatus($value)
    {
        $status = strtolower(trim((string) $value));
        $aliases = [
            'ongoinh' => 'ongoing',
            'on-going' => 'ongoing',
            'on_going' => 'ongoing',
            'selesai' => 'completed',
            'belum_pulang' => 'overdue',
        ];
        $status = $aliases[$status] ?? $status;

        return in_array($status, ['ongoing', 'completed', 'overdue'], true) ? $status : null;
    }

    protected function filterByTrackingStatus($rows, $trackingStatus)
    {
        $status = $this->normalizeTrackingStatus($trackingStatus);
        if (!$status) {
            return $rows;
        }

        return $rows->filter(function ($row) use ($status) {
            return ($row['tracking_status'] ?? null) === $status;
        })->values();
    }

    public function filterForMonitorTab($rows, $trackingStatus)
    {
        $status = $this->normalizeTrackingStatus($trackingStatus);
        if (!$status) {
            return $rows;
        }

        return $rows->filter(function ($row) use ($status) {
            if ($status === 'ongoing') {
                return $this->rowBelongsInOngoingTab($row);
            }
            if ($status === 'completed') {
                return $this->rowBelongsInCompletedTab($row);
            }
            if ($status === 'overdue') {
                return $this->rowBelongsInBlockedTab($row);
            }

            return true;
        })->values();
    }

    public function rowBelongsInOngoingTab(array $row): bool
    {
        if ($this->isEmptyTrackingShellRow($row)) {
            return false;
        }

        if (!$this->rowHasMonitorIdentity($row)) {
            return false;
        }

        if (($row['tracking_status'] ?? null) !== 'ongoing') {
            return false;
        }

        return !$this->rowHasUnresolvedSamplingTrouble($row);
    }

    public function rowBelongsInBlockedTab(array $row): bool
    {
        if ($this->isEmptyTrackingShellRow($row)) {
            return false;
        }

        if ($this->rowHasUnresolvedSamplingTrouble($row)) {
            return true;
        }

        return ($row['tracking_status'] ?? null) === 'overdue';
    }

    public function rowBelongsInCompletedTab(array $row): bool
    {
        if ($this->isEmptyTrackingShellRow($row)) {
            return false;
        }

        return ($row['tracking_status'] ?? null) === 'completed';
    }

    public function rowHasUnresolvedSamplingTrouble(array $row): bool
    {
        if (!empty($row['trouble_id']) && empty($row['trouble']['reopened_at'] ?? null)) {
            return true;
        }

        if (!Schema::hasTable(SamplerTrackingTroubleService::TABLE)) {
            return false;
        }

        $date = $this->rowActivityDate($row);
        $samplerIds = $this->rowSamplerIds($row);
        if (!$date || $samplerIds->isEmpty()) {
            return false;
        }

        $sessionId = $row['tracking_session_id'] ?? null;
        $session = $row['session'] ?? null;
        if (!$sessionId && $session) {
            $sessionId = is_object($session) ? ($session->id ?? null) : ($session['id'] ?? null);
        }

        $query = DB::table(SamplerTrackingTroubleService::TABLE)
            ->whereIn('sampler_id', $samplerIds->all())
            ->whereDate('activity_date', $date)
            ->where('is_active', 1)
            ->where('is_clear', 0)
            ->whereNull('reopened_at');

        if ($sessionId && Schema::hasColumn(SamplerTrackingTroubleService::TABLE, 'tracking_session_id')) {
            $query->where('tracking_session_id', $sessionId);
        }

        return $query->exists();
    }

    /**
     * Activity yang sudah di-unblock atasan tidak boleh tetap berstatus overdue.
     * Pindahkan ke ongoing agar hilang dari tab Data Blocked.
     */
    public function releaseUnblockedOverdueRows($rows)
    {
        $rows = collect($rows);
        if ($rows->isEmpty() || !Schema::hasTable(SamplerTrackingTroubleService::TABLE)) {
            return $rows->values();
        }

        $samplerIds = $rows->flatMap(function ($row) {
            return $this->rowSamplerIds($row);
        })->unique()->values();
        $dates = $rows->map(function ($row) {
            return $this->rowActivityDate($row);
        })->filter()->unique()->values();

        if ($samplerIds->isEmpty() || $dates->isEmpty()) {
            return $rows->values();
        }

        $troubles = DB::table(SamplerTrackingTroubleService::TABLE)
            ->whereIn('sampler_id', $samplerIds)
            ->whereIn('activity_date', $dates)
            ->where('is_active', 1)
            ->where('is_clear', 0)
            ->get(['sampler_id', 'activity_date', 'reopened_at']);

        $blocked = [];
        $unblocked = [];
        foreach ($troubles as $trouble) {
            $date = Carbon::parse($trouble->activity_date)->toDateString();
            $key = (string) $trouble->sampler_id . '|' . $date;
            if (!empty($trouble->reopened_at)) {
                $unblocked[$key] = true;
            } else {
                $blocked[$key] = true;
            }
        }

        if (empty($unblocked)) {
            return $rows->values();
        }

        return $rows->map(function ($row) use ($blocked, $unblocked) {
            if (($row['tracking_status'] ?? null) !== 'overdue') {
                return $row;
            }

            $date = $this->rowActivityDate($row);
            $memberIds = $this->rowSamplerIds($row);
            if (!$date || $memberIds->isEmpty()) {
                return $row;
            }

            $hasBlocked = $memberIds->contains(function ($samplerId) use ($blocked, $date) {
                return isset($blocked[(string) $samplerId . '|' . $date]);
            });
            if ($hasBlocked) {
                return $row;
            }

            $hasUnblocked = $memberIds->contains(function ($samplerId) use ($unblocked, $date) {
                return isset($unblocked[(string) $samplerId . '|' . $date]);
            });
            if ($hasUnblocked) {
                $row['tracking_status'] = 'ongoing';
            }

            return $row;
        })->values();
    }

    protected function rowSamplerIds($row)
    {
        return collect($row['members'] ?? [])
            ->map(function ($member) {
                return is_object($member) ? ($member->sampler_id ?? null) : ($member['sampler_id'] ?? null);
            })
            ->merge([
                is_object($row['member'] ?? null) ? ($row['member']->sampler_id ?? null) : ($row['member']['sampler_id'] ?? null),
            ])
            ->filter()
            ->unique()
            ->values();
    }

    protected function rowActivityDate($row)
    {
        $date = $row['tanggal_sampling'] ?? null;
        if (!$date || $date === '-') {
            return null;
        }

        try {
            return Carbon::parse($date)->toDateString();
        } catch (\Exception $exception) {
            return null;
        }
    }

    protected function trackingStatusCounts($rows)
    {
        $rows = collect($rows);

        return [
            'ongoing' => $rows->filter(fn (array $row) => $this->rowBelongsInOngoingTab($row))->count(),
            'completed' => $rows->filter(fn (array $row) => $this->rowBelongsInCompletedTab($row))->count(),
            'overdue' => $rows->filter(fn (array $row) => $this->rowBelongsInBlockedTab($row))->count(),
            'all' => $rows->reject(fn (array $row) => $this->isEmptyTrackingShellRow($row))->count(),
        ];
    }

    protected function resolveTrackingDueAt($events, $tanggalSampling, $jamMulai, $jamSelesai, $durationValue)
    {
        $date = $this->parseTrackingDate($tanggalSampling);
        if (!$date) {
            return null;
        }

        $duration = is_numeric($durationValue) ? (int) $durationValue : null;

        if ($duration === null || $duration <= 1) {
            $end = $this->combineTrackingDateAndTime($date, '23:59:59');
            if ($end) {
                return $end;
            }
        }

        $endDate = $date->copy()->addDays($duration - 1);
        $end = $this->combineTrackingDateAndTime($endDate, '23:59:59');

        return $end ?: $endDate->copy()->endOfDay();
    }

    protected function parseTrackingDate($value)
    {
        if ($value instanceof Carbon) {
            return $value->copy()->timezone('Asia/Jakarta')->startOfDay();
        }

        if ($value === null || $value === '' || $value === '-') {
            return null;
        }

        try {
            return Carbon::parse($value, 'Asia/Jakarta')->startOfDay();
        } catch (\Exception $exception) {
            return null;
        }
    }

    protected function combineTrackingDateAndTime($date, $time)
    {
        if (!$date || $time === null || $time === '' || $time === '-') {
            return null;
        }

        $time = trim((string) $time);

        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $time)) {
                return Carbon::parse($time, 'Asia/Jakarta');
            }

            return Carbon::parse($date->toDateString() . ' ' . $time, 'Asia/Jakarta');
        } catch (\Exception $exception) {
            return null;
        }
    }

    protected function firstEventAt($events, $eventType)
    {
        $event = collect($events)->first(function ($item) use ($eventType) {
            return $this->eventValue($item, 'event_type') === $eventType;
        });

        $eventAt = $this->eventValue($event, 'event_at');
        if (!$eventAt) {
            return null;
        }

        try {
            return Carbon::parse($eventAt, 'Asia/Jakarta');
        } catch (\Exception $exception) {
            return null;
        }
    }

    protected function eventValue($event, $field)
    {
        if (!$event) {
            return null;
        }

        if (is_array($event)) {
            return $event[$field] ?? null;
        }

        return $event->{$field} ?? null;
    }

    protected function teamRouteKey($date, $sessions)
    {
        $route = collect($sessions)->map(function ($session) {
            return implode('~', [
                $session->jam_mulai ?: '-',
                $session->jam_selesai ?: '-',
                $session->no_order ?: ($session->no_quotation ?: '-'),
                $session->nama_perusahaan ?: '-',
            ]);
        })
            ->sort()
            ->values()
            ->implode('|');

        return ($date ?: '-') . '|' . $route;
    }

    protected function teamMovementCode($date, $groupKey)
    {
        $compactDate = $date ? substr(str_replace('-', '', $date), 2) : $this->now()->format('ymd');

        return 'TRK-' . $compactDate . '-' . strtoupper(substr(sha1($groupKey), 0, 8));
    }
    public function storeEvent(array $payload)
    {
        $source = SamplerTrackingMember::with('session')->where('id', $payload['member_id'])->where('is_active', true)->firstOrFail();
        if (!$source->session || !$source->session->is_active) {
            throw ValidationException::withMessages([
                'member_id' => ['Activity sampling sudah tidak aktif.'],
            ]);
        }
        // Run clearance outside the event transaction: a later validation failure must not undo it.
        (new SamplerTrackingTroubleService())->assertAllowed($source->sampler_id, $source->session->tanggal_sampling, $source->sampler_tracking_session_id);
        $lockedTeammates = collect();
        $events = DB::transaction(function () use ($payload, &$lockedTeammates) {
            $member = SamplerTrackingMember::with('session')
                ->where('id', $payload['member_id'])
                ->where('is_active', true)
                ->lockForUpdate()
                ->firstOrFail();

            // Use the same source -> session -> member lock order as a sync.
            if ($member->session) {
                $this->snapshotSchedules($member->session->no_quotation);
            }
            $session = SamplerTrackingSession::where('id', $member->sampler_tracking_session_id)
                ->lockForUpdate()->first();
            $member = SamplerTrackingMember::where('id', $member->id)->lockForUpdate()->firstOrFail();
            $member->setRelation('session', $session);
            if (!$session || !$session->is_active || !$member->is_active || !$this->hasActiveSchedule($session, $member)) {
                throw ValidationException::withMessages([
                    'member_id' => ['Jadwal activity sudah berubah atau dinonaktifkan. Muat ulang Sampling Activity.'],
                ]);
            }

            $eventType = $payload['event_type'];
            if ($eventType === SamplerTrackingCheckpoint::EVENT_TYPE) {
                return $this->storeCheckpointEvent($member, $session, $payload);
            }
            if ($eventType === 'meet_pic') {
                return collect([$this->storeMeetPicEvent($member, $session, $payload)]);
            }
            if ($eventType === 'start_sampling') {
                return $this->storeStartSamplingEvent($member, $session, $payload);
            }
            $member->setRelation(
                'events',
                SamplerTrackingEvent::where('sampler_tracking_member_id', $member->id)->get()
            );
            // Berangkat di PT take-out / lintas hari tetap menutup slot journey — jangan catat berangkat kedua.
            if ($eventType === 'departure') {
                $journeyDeparture = $this->departureForMember($member, $session->tanggal_sampling);
                if ($journeyDeparture) {
                    throw ValidationException::withMessages([
                        'event_type' => ['Berangkat journey sudah tercatat (' . $journeyDeparture->event_at . ').'],
                    ]);
                }
            }
            $this->ensureEventSequence($member, $eventType);
            $movementGroup = $member->current_movement_group ?: $this->makeMovementGroupCode($member->session);

            $activities = $this->eventActivities($member);
            $activity = $activities->first(function ($item) use ($member) {
                return in_array((int) $member->sampler_tracking_session_id, array_map('intval', $item->activity_session_ids ?? [$item->id]), true);
            });
            $members = SamplerTrackingMember::whereIn('sampler_tracking_session_id', $activity->activity_session_ids ?? [$member->sampler_tracking_session_id])
                ->where('is_active', true)
                // Anggota dengan durasi lebih pendek dapat menyelesaikan
                // aktivitasnya sendiri. Checkout dan Pulang tidak boleh
                // menutup anggota tim yang masih punya durasi lanjutan.
                ->get();
            $ownActivityMember = $activity ? $this->sessionMemberForSampler($activity, $member) : $member;
            $troubleService = new SamplerTrackingTroubleService();
            $members = $members->filter(function ($target) use ($activity, $ownActivityMember, $eventType) {
                $logical = $activity ? $this->sessionMemberForSampler($activity, $target) : $target;
                if (in_array($eventType, ['checkout', 'return'], true) && SamplerTrackingActivity::duration($logical) !== SamplerTrackingActivity::duration($ownActivityMember)) {
                    return false;
                }

                return !$this->memberHasTrackingEvent($target->id, $eventType);
            });

            if ($eventType === 'checkin') {
                $targetSession = $activity ?: $member->session;
                // Teammates who are still checked in elsewhere must not receive
                // an automatic check-in, but they also must not block the actor.
                $members = $members->reject(function ($target) use ($member, $targetSession) {
                    if ((string) $target->id === (string) $member->id) {
                        return false;
                    }

                    return $this->hasOpenCheckin($this->appActivities($target), $target, $targetSession);
                })->values();
            }

            $basWarning = $eventType === 'checkout' ? $this->checkoutBasWarning($member->id) : null;
            if ($basWarning) {
                throw ValidationException::withMessages([
                    'event_type' => [$basWarning['message']],
                ]);
            }

            $events = [];
            $eventModel = new SamplerTrackingEvent();
            $photos = $this->storePhotos($payload['photos'] ?? null);

            if (count($photos) === 0 && !empty($payload['photo'])) {
                $singlePhoto = $this->storePhoto($payload['photo']);
                if ($singlePhoto) {
                    $photos[] = $singlePhoto;
                }
            }

            $photo = $photos[0] ?? null;
            $latitude = $this->normalizeCoordinate($payload['latitude'] ?? $payload['lat'] ?? null);
            $longitude = $this->normalizeCoordinate($payload['longitude'] ?? $payload['longi'] ?? $payload['long'] ?? null);
            $eventAt = $payload['event_at'] ?? $this->now();

            foreach ($members as $targetMember) {
                if ((string) $targetMember->id !== (string) $member->id
                    && $troubleService->isRecordingBlocked(
                        $targetMember->sampler_id,
                        $member->session->tanggal_sampling,
                        $targetMember->sampler_tracking_session_id
                    )) {
                    $lockedTeammates->push($targetMember);
                }

                $events[] = SamplerTrackingEvent::create($this->onlyExistingColumns($eventModel->getTable(), [
                    'sampler_tracking_session_id' => $targetMember->sampler_tracking_session_id,
                    'sampler_tracking_member_id' => $targetMember->id,
                    'triggered_by_member_id' => $member->id,
                    'event_type' => $eventType,
                    'movement_group' => $movementGroup,
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'photo' => $photo,
                    'photos' => count($photos) > 0 ? json_encode($photos) : null,
                    'note' => $payload['note'] ?? null,
                    'vehicle_plate' => $payload['vehicle_plate'] ?? null,
                    'bas_not_completed' => 0,
                    'bas_forced_checkout' => 0,
                    'bas_warning_message' => null,
                    'is_auto' => $targetMember->id !== $member->id,
                    'sequence_no' => $this->nextSequence($targetMember->id),
                    'event_at' => $eventAt,
                ]));
            }

            foreach (collect($events)->groupBy('sampler_tracking_session_id') as $sessionId => $sessionEvents) {
                SamplerTrackingHistory::append((int) $sessionId, 'activity_recorded', [
                    'event_type' => $eventType,
                    'event_at' => (string) ($sessionEvents->first()->event_at ?? $this->now()),
                    'triggered_by' => [
                        'member_id' => (int) $member->id,
                        'sampler_id' => $member->sampler_id,
                        'name' => $member->sampler_name,
                        'effective_duration' => $member->effective_duration,
                    ],
                    'state' => SamplerTrackingHistory::snapshot(SamplerTrackingSession::findOrFail($sessionId)),
                    'affected' => $sessionEvents->map(function ($event) {
                        $target = SamplerTrackingMember::find($event->sampler_tracking_member_id);
                        return [
                            'event_id' => (int) $event->id,
                            'member_id' => (int) $event->sampler_tracking_member_id,
                            'sampler_id' => $target ? $target->sampler_id : null,
                            'name' => $target ? $target->sampler_name : null,
                            'effective_duration' => $target ? $target->effective_duration : null,
                            'automatic' => (bool) $event->is_auto,
                        ];
                    })->values()->all(),
                ]);
            }

            if ($eventType === 'checkout') {
                (new SamplerTrackingActivityOpenService())->clearActiveGrantForMember($member);
            }

            return collect($events);
        });

        $this->notifyTeamLockAfterFanout($source, $lockedTeammates);

        return $events;
    }

    protected function storeCheckpointEvent(SamplerTrackingMember $member, SamplerTrackingSession $session, array $payload)
    {
        $member->setRelation('events', SamplerTrackingEvent::where('sampler_tracking_member_id', $member->id)->get());
        $duration = SamplerTrackingActivity::duration($member);
        if (!SamplerTrackingCheckpoint::requiresCheckpoint($duration)) {
            throw ValidationException::withMessages([
                'event_type' => ['Checkpoint hanya untuk pekerjaan 24 jam atau lebih.'],
            ]);
        }
        if (!SamplerTrackingActivity::hasEvent($member, 'checkin')) {
            throw ValidationException::withMessages([
                'event_type' => ['Check in dulu sebelum isi checkpoint.'],
            ]);
        }
        if (SamplerTrackingActivity::hasEvent($member, 'checkout')) {
            throw ValidationException::withMessages([
                'event_type' => ['Checkpoint tidak bisa diisi setelah check out.'],
            ]);
        }

        $checkpointKey = trim((string) ($payload['checkpoint_key'] ?? ''));
        $slot = SamplerTrackingCheckpoint::slotByKey($session->tanggal_sampling, $duration, $checkpointKey);
        if (!$slot) {
            throw ValidationException::withMessages([
                'checkpoint_key' => ['Slot checkpoint tidak valid untuk pekerjaan ini.'],
            ]);
        }

        $eventAt = $payload['event_at'] ?? $this->now();
        $windowStatus = SamplerTrackingCheckpoint::statusForSlot($slot, null, $eventAt);
        $existing = SamplerTrackingCheckpoint::firstEventForSlot($member->events, $checkpointKey);
        if ($existing && empty($windowStatus['can_submit'])) {
            return collect([$existing]);
        }

        $activities = $this->eventActivities($member);
        $activity = $activities->first(function ($item) use ($member) {
            return in_array((int) $member->sampler_tracking_session_id, array_map('intval', $item->activity_session_ids ?? [$item->id]), true);
        });
        $teamMembers = SamplerTrackingMember::whereIn('sampler_tracking_session_id', $activity->activity_session_ids ?? [$member->sampler_tracking_session_id])
            ->where('is_active', true)
            ->get();
        $teamEvents = SamplerTrackingEvent::whereIn('sampler_tracking_member_id', $teamMembers->pluck('id')->all())->get();
        $teamFirst = SamplerTrackingCheckpoint::firstEventForSlot($teamEvents, $checkpointKey);
        if ($teamFirst && !$existing) {
            return $this->copyTeamCheckpointToMembers($member, $teamMembers, $teamFirst, $slot, $checkpointKey);
        }

        $photos = $this->storePhotos($payload['photos'] ?? null);
        if (count($photos) === 0 && !empty($payload['photo'])) {
            $singlePhoto = $this->storePhoto($payload['photo']);
            if ($singlePhoto) {
                $photos[] = $singlePhoto;
            }
        }
        if (count($photos) === 0) {
            throw ValidationException::withMessages([
                'photo' => ['Selfie checkpoint wajib diambil.'],
            ]);
        }

        $status = $windowStatus;
        if (empty($status['can_submit'])) {
            $open = Carbon::parse($slot['scheduled_at'], 'Asia/Jakarta');
            $close = Carbon::parse($slot['closes_at'], 'Asia/Jakarta');
            $at = Carbon::parse($eventAt, 'Asia/Jakarta');
            $message = 'Isi checkpoint sebelumnya dulu.';
            if ($at->lt($open)) {
                $message = 'Checkpoint ini belum waktunya.';
            } elseif ($at->gte($close)) {
                $message = 'Checkpoint ini sudah lewat waktunya. Slot dibiarkan kosong.';
            }
            throw ValidationException::withMessages([
                'event_type' => [$message],
            ]);
        }

        $members = $teamMembers
            ->filter(function ($target) use ($checkpointKey, $member) {
                $logicalDuration = SamplerTrackingActivity::duration($target);
                if (!SamplerTrackingCheckpoint::requiresCheckpoint($logicalDuration)) {
                    return false;
                }
                $events = SamplerTrackingEvent::where('sampler_tracking_member_id', $target->id)->get();
                if ($events->contains('event_type', 'checkout')) {
                    return false;
                }
                if ((int) $target->id === (int) $member->id) {
                    return true;
                }
                return !SamplerTrackingCheckpoint::firstEventForSlot($events, $checkpointKey);
            })
            ->values();

        $photo = $photos[0] ?? null;
        $latitude = $this->normalizeCoordinate($payload['latitude'] ?? $payload['lat'] ?? null);
        $longitude = $this->normalizeCoordinate($payload['longitude'] ?? $payload['longi'] ?? $payload['long'] ?? null);
        $movementGroup = $member->current_movement_group ?: $this->makeMovementGroupCode($member->session);
        $eventModel = new SamplerTrackingEvent();
        $events = [];

        foreach ($members as $targetMember) {
            $events[] = SamplerTrackingEvent::create($this->onlyExistingColumns($eventModel->getTable(), [
                'sampler_tracking_session_id' => $targetMember->sampler_tracking_session_id,
                'sampler_tracking_member_id' => $targetMember->id,
                'triggered_by_member_id' => $member->id,
                'event_type' => SamplerTrackingCheckpoint::EVENT_TYPE,
                'checkpoint_key' => $checkpointKey,
                'checkpoint_scheduled_at' => $slot['scheduled_at'],
                'movement_group' => $movementGroup,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'photo' => $photo,
                'photos' => count($photos) > 0 ? json_encode($photos) : null,
                'note' => $payload['note'] ?? $slot['label'],
                'is_auto' => $targetMember->id !== $member->id,
                'sequence_no' => $this->nextSequence($targetMember->id),
                'event_at' => $eventAt,
            ]));
        }

        foreach (collect($events)->groupBy('sampler_tracking_session_id') as $sessionId => $sessionEvents) {
            SamplerTrackingHistory::append((int) $sessionId, 'activity_recorded', [
                'event_type' => SamplerTrackingCheckpoint::EVENT_TYPE,
                'checkpoint_key' => $checkpointKey,
                'event_at' => (string) ($sessionEvents->first()->event_at ?? $this->now()),
                'triggered_by' => [
                    'member_id' => (int) $member->id,
                    'sampler_id' => $member->sampler_id,
                    'name' => $member->sampler_name,
                    'effective_duration' => $member->effective_duration,
                ],
                'state' => SamplerTrackingHistory::snapshot(SamplerTrackingSession::findOrFail($sessionId)),
                'affected' => $sessionEvents->map(function ($event) {
                    $target = SamplerTrackingMember::find($event->sampler_tracking_member_id);
                    return [
                        'event_id' => (int) $event->id,
                        'member_id' => (int) $event->sampler_tracking_member_id,
                        'sampler_id' => $target ? $target->sampler_id : null,
                        'name' => $target ? $target->sampler_name : null,
                        'automatic' => (bool) $event->is_auto,
                    ];
                })->values()->all(),
            ]);
        }

        return collect($events);
    }

    protected function storeMeetPicEvent(SamplerTrackingMember $member, SamplerTrackingSession $session, array $payload)
    {
        if (!SamplerTrackingActivity::hasEvent($member, 'checkin')) {
            $sessionCheckin = SamplerTrackingEvent::where('sampler_tracking_session_id', $session->id)
                ->where('event_type', 'checkin')
                ->exists();
            if (!$sessionCheckin) {
                throw ValidationException::withMessages([
                    'event_type' => ['Check in dulu sebelum isi data PIC di lokasi ini.'],
                ]);
            }
        }

        $contacts = SamplerTrackingPicContacts::requireFilled($payload['pic_contacts'] ?? null);
        $contacts['dokumentasi'] = $this->storePhotos($contacts['dokumentasi'] ?? []);
        $existing = SamplerTrackingEvent::where('sampler_tracking_session_id', $session->id)
            ->where('event_type', 'meet_pic')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        $values = $this->onlyExistingColumns((new SamplerTrackingEvent())->getTable(), [
            'sampler_tracking_session_id' => $session->id,
            'sampler_tracking_member_id' => $member->id,
            'triggered_by_member_id' => $member->id,
            'event_type' => 'meet_pic',
            'pic_contacts' => json_encode($contacts, JSON_UNESCAPED_UNICODE),
            'latitude' => $this->normalizeCoordinate($payload['latitude'] ?? $payload['lat'] ?? null),
            'longitude' => $this->normalizeCoordinate($payload['longitude'] ?? $payload['longi'] ?? $payload['long'] ?? null),
            'note' => $payload['note'] ?? null,
            'is_auto' => false,
            'sequence_no' => $existing ? $existing->sequence_no : $this->nextSequence($member->id),
            'event_at' => $existing
                ? $existing->event_at
                : ($payload['event_at'] ?? $this->now()),
        ]);

        if ($existing) {
            $existing->fill($values);
            $existing->save();
            $event = $existing->fresh();
        } else {
            $event = SamplerTrackingEvent::create($values);
        }

        SamplerTrackingHistory::append((int) $session->id, 'activity_recorded', [
            'event_type' => 'meet_pic',
            'event_at' => (string) ($event->event_at ?? $this->now()),
            'triggered_by' => [
                'member_id' => (int) $member->id,
                'sampler_id' => $member->sampler_id,
                'name' => $member->sampler_name,
            ],
            'pic_count' => count($contacts['pic'] ?? []),
            'dokumentasi_count' => count($contacts['dokumentasi'] ?? []),
            'state' => SamplerTrackingHistory::snapshot($session),
        ]);

        return $event;
    }

    protected function storeStartSamplingEvent(SamplerTrackingMember $member, SamplerTrackingSession $session, array $payload)
    {
        $this->assertStartSamplingAllowed($member, $session);

        if ($this->memberHasTrackingEvent($member->id, 'start_sampling')) {
            throw ValidationException::withMessages([
                'event_type' => ['Start sampling sudah tercatat untuk lokasi ini.'],
            ]);
        }

        $latitude = $this->normalizeCoordinate($payload['latitude'] ?? $payload['lat'] ?? null);
        $longitude = $this->normalizeCoordinate($payload['longitude'] ?? $payload['longi'] ?? $payload['long'] ?? null);
        if ($latitude === null || $longitude === null) {
            throw ValidationException::withMessages([
                'latitude' => ['Koordinat GPS wajib tercatat. Aktifkan lokasi perangkat lalu coba lagi.'],
            ]);
        }

        $startedByName = trim((string) ($payload['started_by_name'] ?? $member->sampler_name ?? ''));
        if ($startedByName === '') {
            $startedByName = 'Sampler';
        }

        $eventAt = $payload['event_at'] ?? $this->now();
        $note = trim((string) ($payload['note'] ?? ''));
        if ($note === '') {
            $note = 'Start sampling oleh ' . $startedByName;
        }

        $activities = $this->eventActivities($member);
        $activity = $activities->first(function ($item) use ($member) {
            return in_array((int) $member->sampler_tracking_session_id, array_map('intval', $item->activity_session_ids ?? [$item->id]), true);
        });

        $targets = SamplerTrackingMember::whereIn(
            'sampler_tracking_session_id',
            $activity->activity_session_ids ?? [$session->id]
        )
            ->where('is_active', true)
            ->get()
            ->filter(function ($target) {
                return !$this->memberHasTrackingEvent($target->id, 'start_sampling');
            })
            ->values();

        if ($targets->isEmpty() || !$targets->contains(function ($target) use ($member) {
            return (string) $target->id === (string) $member->id;
        })) {
            throw ValidationException::withMessages([
                'event_type' => ['Start sampling sudah tercatat untuk lokasi ini.'],
            ]);
        }

        $movementGroup = $member->current_movement_group ?: $this->makeMovementGroupCode($session);
        $troubleService = new SamplerTrackingTroubleService();
        $eventModel = new SamplerTrackingEvent();
        $events = [];

        foreach ($targets as $targetMember) {
            if ((string) $targetMember->id !== (string) $member->id
                && $troubleService->isRecordingBlocked(
                    $targetMember->sampler_id,
                    $member->session->tanggal_sampling,
                    $targetMember->sampler_tracking_session_id
                )) {
                continue;
            }

            $events[] = SamplerTrackingEvent::create($this->onlyExistingColumns($eventModel->getTable(), [
                'sampler_tracking_session_id' => $targetMember->sampler_tracking_session_id,
                'sampler_tracking_member_id' => $targetMember->id,
                'triggered_by_member_id' => $member->id,
                'event_type' => 'start_sampling',
                'movement_group' => $movementGroup,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'note' => $note,
                'is_auto' => (string) $targetMember->id !== (string) $member->id,
                'sequence_no' => $this->nextSequence($targetMember->id),
                'event_at' => $eventAt,
            ]));
        }

        if ($events === []) {
            throw ValidationException::withMessages([
                'event_type' => ['Start sampling tidak dapat disimpan. Muat ulang activity lalu coba lagi.'],
            ]);
        }

        foreach (collect($events)->groupBy('sampler_tracking_session_id') as $sessionId => $sessionEvents) {
            SamplerTrackingHistory::append((int) $sessionId, 'activity_recorded', [
                'event_type' => 'start_sampling',
                'event_at' => (string) ($sessionEvents->first()->event_at ?? $this->now()),
                'triggered_by' => [
                    'member_id' => (int) $member->id,
                    'sampler_id' => $member->sampler_id,
                    'name' => $member->sampler_name,
                ],
                'latitude' => $latitude,
                'longitude' => $longitude,
                'state' => SamplerTrackingHistory::snapshot(SamplerTrackingSession::findOrFail($sessionId)),
                'affected' => $sessionEvents->map(function ($event) {
                    $target = SamplerTrackingMember::find($event->sampler_tracking_member_id);
                    return [
                        'event_id' => (int) $event->id,
                        'member_id' => (int) $event->sampler_tracking_member_id,
                        'sampler_id' => $target ? $target->sampler_id : null,
                        'name' => $target ? $target->sampler_name : null,
                        'automatic' => (bool) $event->is_auto,
                    ];
                })->values()->all(),
            ]);
        }

        return collect($events);
    }

    protected function attachSessionPicContacts($sessions)
    {
        $sessionIds = collect($sessions)->flatMap(function ($session) {
            return $session->activity_session_ids ?? [$session->id];
        })->filter()->unique()->values();

        $events = $sessionIds->isEmpty()
            ? collect()
            : SamplerTrackingEvent::whereIn('sampler_tracking_session_id', $sessionIds)
                ->where('event_type', 'meet_pic')
                ->orderByDesc('id')
                ->get()
                ->groupBy('sampler_tracking_session_id');

        foreach ($sessions as $session) {
            $ids = $session->activity_session_ids ?? [$session->id];
            $event = collect($ids)->map(function ($id) use ($events) {
                return optional($events->get($id))->first();
            })->filter()->sortByDesc('id')->first();

            $contacts = SamplerTrackingPicContacts::fromEvent($event);
            $session->setAttribute('pic_contacts', $contacts);
            $session->setAttribute('has_meet_pic', ($contacts['pic'] ?? []) !== []);
            $session->setAttribute('meet_pic_event_id', $event ? $event->id : null);
            $session->setAttribute('meet_pic_at', $event ? (string) $event->event_at : null);
        }

        return $sessions;
    }

    protected function attachSessionStartSampling($sessions)
    {
        $sessionIds = collect($sessions)->flatMap(function ($session) {
            return $session->activity_session_ids ?? [$session->id];
        })->filter()->unique()->values();

        $events = $sessionIds->isEmpty()
            ? collect()
            : SamplerTrackingEvent::with('triggeredBy', 'member')
                ->whereIn('sampler_tracking_session_id', $sessionIds)
                ->where('event_type', 'start_sampling')
                ->orderByDesc('event_at')
                ->orderByDesc('id')
                ->get()
                ->groupBy('sampler_tracking_session_id');

        foreach ($sessions as $session) {
            $ids = $session->activity_session_ids ?? [$session->id];
            $event = collect($ids)->map(function ($id) use ($events) {
                return optional($events->get($id))->first();
            })->filter()->sortByDesc(function ($item) {
                return (string) ($item->event_at ?? '') . ':' . $item->id;
            })->first();

            $starter = null;
            if ($event) {
                $starter = $event->triggeredBy ?: $event->member;
            }

            $session->setAttribute('has_start_sampling', $event !== null);
            $session->setAttribute('start_sampling_event_id', $event ? $event->id : null);
            $session->setAttribute('start_sampling_at', $event ? (string) $event->event_at : null);
            $session->setAttribute('start_sampling_latitude', $event ? $event->latitude : null);
            $session->setAttribute('start_sampling_longitude', $event ? $event->longitude : null);
            $session->setAttribute('start_sampling_by_name', $starter ? $starter->sampler_name : null);
            $session->setAttribute('start_sampling_by_sampler_id', $starter ? $starter->sampler_id : null);
        }

        return $sessions;
    }

    protected function assertStartSamplingAllowed(SamplerTrackingMember $member, SamplerTrackingSession $session): void
    {
        $hasCheckin = SamplerTrackingActivity::hasEvent($member, 'checkin')
            || SamplerTrackingEvent::where('sampler_tracking_session_id', $session->id)
                ->where('event_type', 'checkin')
                ->exists();

        if (!$hasCheckin) {
            throw ValidationException::withMessages([
                'event_type' => ['Check in dulu sebelum start sampling di lokasi ini.'],
            ]);
        }

        $relatedSessionIds = collect([$session->id]);
        if ($session->no_order || !empty($session->no_quotation)) {
            $relatedSessionIds = SamplerTrackingSession::where('is_active', true)
                ->whereDate('tanggal_sampling', $session->tanggal_sampling)
                ->where(function ($query) use ($session) {
                    if ($session->no_order) {
                        $query->where('no_order', $session->no_order);
                    }

                    if (!empty($session->no_quotation)) {
                        $query->orWhere('no_quotation', $session->no_quotation);
                    }
                })
                ->pluck('id');

            if ($relatedSessionIds->isEmpty()) {
                $relatedSessionIds = collect([$session->id]);
            }
        }

        $hasPic = SamplerTrackingEvent::whereIn('sampler_tracking_session_id', $relatedSessionIds)
            ->where('event_type', 'meet_pic')
            ->get()
            ->contains(function ($event) {
                return SamplerTrackingPicContacts::isFilled($event->pic_contacts ?? null);
            });

        if (!$hasPic) {
            throw ValidationException::withMessages([
                'event_type' => ['Isi data PIC dulu sebelum start sampling di lokasi ini.'],
            ]);
        }
    }

    public function createMissingActivityEvent($sessionId, $samplerId, string $eventType, $eventAt, $reason, $actorId, $actorName, array $picContacts = [])
    {
        $allowedTypes = ['departure', 'checkin', 'meet_pic', 'start_sampling', 'checkout', 'return'];
        if (!in_array($eventType, $allowedTypes, true)) {
            throw ValidationException::withMessages(['event_type' => ['Jenis event fixing tidak didukung.']]);
        }

        return DB::transaction(function () use ($sessionId, $samplerId, $eventType, $eventAt, $reason, $actorId, $actorName, $picContacts) {
            $member = SamplerTrackingMember::with('session')
                ->where('sampler_tracking_session_id', $sessionId)
                ->where('sampler_id', $samplerId)
                ->lockForUpdate()
                ->firstOrFail();

            if (!$member->session) {
                throw ValidationException::withMessages(['session_id' => ['Session tracking tidak ditemukan.']]);
            }

            $events = SamplerTrackingEvent::where('sampler_tracking_member_id', $member->id)
                ->lockForUpdate()->get();
            $member->setRelation('events', $events);
            $member->setRelation('session', $member->session);

            if ($events->contains('event_type', $eventType)) {
                throw ValidationException::withMessages(['event_type' => ['Event tersebut sudah tercatat untuk sampler ini.']]);
            }

            // Berangkat/pulang journey: jangan catat ulang meski sumbernya di PT take-out.
            if ($eventType === 'departure') {
                $journeyDeparture = $this->departureForMember($member, $member->session->tanggal_sampling);
                if ($journeyDeparture) {
                    throw ValidationException::withMessages([
                        'event_type' => ['Berangkat journey sudah tercatat (' . $journeyDeparture->event_at . ').'],
                    ]);
                }
            }
            if ($eventType === 'return') {
                $journeyReturn = $this->returnForMember($member, $member->session->tanggal_sampling);
                if ($journeyReturn) {
                    throw ValidationException::withMessages([
                        'event_type' => ['Pulang journey sudah tercatat (' . $journeyReturn->event_at . ').'],
                    ]);
                }
            }

            // Fixing: boleh isi event yang belum ada tanpa wajib prerequisite (termasuk tanpa Berangkat).
            // Kalau event lain sudah ada, waktu tetap harus konsisten dengan urutan milestone.
            $eventOrder = ['departure' => 0, 'checkin' => 1, 'meet_pic' => 2, 'start_sampling' => 3, 'checkout' => 4, 'return' => 5];
            $eventTime = Carbon::createFromFormat('Y-m-d H:i:s', $eventAt, 'Asia/Jakarta');
            if (!$eventTime || $eventTime->gt($this->now())) {
                throw ValidationException::withMessages(['event_at' => ['Waktu event tidak valid atau melebihi waktu sekarang.']]);
            }

            foreach ($events as $existing) {
                if (!isset($eventOrder[$existing->event_type]) || !$existing->event_at) {
                    continue;
                }
                $existingRank = $eventOrder[$existing->event_type];
                $targetRank = $eventOrder[$eventType];
                if ($existingRank < $targetRank && $eventAt < $existing->event_at) {
                    throw ValidationException::withMessages([
                        'event_at' => ['Waktu event harus setelah ' . $existing->event_type . ' yang sudah tercatat (' . $existing->event_at . ').'],
                    ]);
                }
                if ($existingRank > $targetRank && $eventAt > $existing->event_at) {
                    throw ValidationException::withMessages([
                        'event_at' => ['Waktu event harus sebelum ' . $existing->event_type . ' yang sudah tercatat (' . $existing->event_at . ').'],
                    ]);
                }
            }

            $encodedPicContacts = null;
            if ($eventType === 'meet_pic') {
                $picPayload = SamplerTrackingPicContacts::requireFilled($picContacts);
                $encodedPicContacts = json_encode($picPayload, JSON_UNESCAPED_UNICODE);
            }

            $targets = $this->fixingFanoutMembers($member, $eventType);
            $note = 'Tools Fixing oleh ' . $actorName . ' (ID ' . $actorId . '): ' . trim($reason);
            $eventModel = new SamplerTrackingEvent();
            $createdEvents = [];
            $primaryEvent = null;

            foreach ($targets as $targetMember) {
                $isPrimary = (string) $targetMember->id === (string) $member->id;
                $values = [
                    'sampler_tracking_session_id' => $targetMember->sampler_tracking_session_id,
                    'sampler_tracking_member_id' => $targetMember->id,
                    'triggered_by_member_id' => $isPrimary ? null : $member->id,
                    'event_type' => $eventType,
                    'movement_group' => $targetMember->current_movement_group ?: $member->current_movement_group,
                    'latitude' => null,
                    'longitude' => null,
                    'photo' => null,
                    'photos' => null,
                    'note' => $note,
                    'is_auto' => !$isPrimary,
                    'sequence_no' => $this->nextSequence($targetMember->id),
                    'event_at' => $eventTime->toDateTimeString(),
                ];
                if ($encodedPicContacts !== null) {
                    $values['pic_contacts'] = $encodedPicContacts;
                }

                $created = SamplerTrackingEvent::create($this->onlyExistingColumns($eventModel->getTable(), $values));
                $createdEvents[] = $created;
                if ($isPrimary) {
                    $primaryEvent = $created;
                }
            }

            if (!$primaryEvent) {
                throw ValidationException::withMessages(['event_type' => ['Event tersebut sudah tercatat untuk sampler ini.']]);
            }

            foreach (collect($createdEvents)->groupBy('sampler_tracking_session_id') as $historySessionId => $sessionEvents) {
                SamplerTrackingHistory::append((int) $historySessionId, 'activity_corrected', [
                    'event_type' => $eventType,
                    'event_at' => $eventTime->toDateTimeString(),
                    'actor_id' => $actorId,
                    'actor' => $actorName,
                    'reason' => trim($reason),
                    'triggered_by' => [
                        'member_id' => (int) $member->id,
                        'sampler_id' => $member->sampler_id,
                        'name' => $member->sampler_name,
                    ],
                    'affected' => $sessionEvents->map(function ($event) {
                        $target = SamplerTrackingMember::find($event->sampler_tracking_member_id);
                        return [
                            'event_id' => (int) $event->id,
                            'member_id' => (int) $event->sampler_tracking_member_id,
                            'sampler_id' => $target ? $target->sampler_id : null,
                            'name' => $target ? $target->sampler_name : null,
                            'automatic' => (bool) $event->is_auto,
                        ];
                    })->values()->all(),
                ]);
            }

            $primaryEvent->setAttribute('synced_teammates', collect($createdEvents)
                ->filter(function ($event) use ($member) {
                    return (string) $event->sampler_tracking_member_id !== (string) $member->id;
                })
                ->map(function ($event) {
                    $target = SamplerTrackingMember::find($event->sampler_tracking_member_id);
                    return [
                        'event_id' => (int) $event->id,
                        'member_id' => (int) $event->sampler_tracking_member_id,
                        'sampler_id' => $target ? $target->sampler_id : null,
                        'name' => $target ? $target->sampler_name : null,
                    ];
                })
                ->values()
                ->all());

            return $primaryEvent;
        }, 5);
    }

    /**
     * Rekan tim yang ikut menerima event fixing — sama logika fan-out Apps FDL:
     * semua member aktif dalam activity/session yang sama, minus yang sudah punya event.
     * Checkout/Pulang hanya ke rekan dengan durasi yang sama.
     */
    protected function fixingFanoutMembers(SamplerTrackingMember $member, string $eventType)
    {
        $sessionIds = [(int) $member->sampler_tracking_session_id];
        $activity = null;

        try {
            $activities = $this->eventActivities($member);
            $activity = $activities->first(function ($item) use ($member) {
                return in_array(
                    (int) $member->sampler_tracking_session_id,
                    array_map('intval', $item->activity_session_ids ?? [$item->id]),
                    true
                );
            });
            if ($activity) {
                $sessionIds = array_values(array_unique(array_map(
                    'intval',
                    $activity->activity_session_ids ?? [$member->sampler_tracking_session_id]
                )));
            }
        } catch (\Throwable $exception) {
            $activity = null;
        }

        $ownLogical = $activity ? ($this->sessionMemberForSampler($activity, $member) ?: $member) : $member;
        $ownDuration = SamplerTrackingActivity::duration($ownLogical);

        $targets = SamplerTrackingMember::whereIn('sampler_tracking_session_id', $sessionIds)
            ->where('is_active', true)
            ->lockForUpdate()
            ->get()
            ->filter(function ($target) use ($eventType, $activity, $ownDuration) {
                if ($this->memberHasTrackingEvent($target->id, $eventType)) {
                    return false;
                }

                if (!in_array($eventType, ['checkout', 'return'], true)) {
                    return true;
                }

                $logical = $activity ? ($this->sessionMemberForSampler($activity, $target) ?: $target) : $target;
                return SamplerTrackingActivity::duration($logical) === $ownDuration;
            })
            ->values();

        if (!$targets->contains(function ($target) use ($member) {
            return (string) $target->id === (string) $member->id;
        })) {
            $targets = $targets->prepend($member)->values();
        }

        return $targets;
    }

    public function createMissingReturn($sessionId, $samplerId, $eventAt, $reason, $actorId, $actorName)
    {
        return $this->createMissingActivityEvent($sessionId, $samplerId, 'return', $eventAt, $reason, $actorId, $actorName);
    }

    public function consumeTeamLockNotice()
    {
        $notice = $this->teamLockNotice;
        $this->teamLockNotice = null;

        return $notice;
    }

    protected function notifyTeamLockAfterFanout(SamplerTrackingMember $trigger, $lockedTeammates): void
    {
        $lockedTeammates = collect($lockedTeammates)->filter(function ($item) {
            return $item instanceof SamplerTrackingMember;
        })->unique('id')->values();
        if ($lockedTeammates->isEmpty()) {
            return;
        }

        $names = $lockedTeammates->pluck('sampler_name')->filter()->unique()->values()->implode(', ');
        $notice = 'Rekan tim (' . $names . ') memiliki activity terkunci. Event tim tetap tercatat otomatis; rekan tersebut harus menyelesaikan activity yang terkunci (hubungi atasan untuk unblock).';
        $this->teamLockNotice = $notice;

        $notification = app(NotificationFdlService::class);
        if ($trigger->sampler_id) {
            $notification->sendToUserId($trigger->sampler_id, 'Activity rekan tim terkunci', $notice);
        }

        $lockedMessage = 'Activity Anda masih terkunci karena penugasan sebelumnya belum selesai. Event tim hari ini sudah tercatat otomatis; selesaikan activity terkunci setelah atasan membuka unblock.';
        foreach ($lockedTeammates as $lockedMember) {
            if ($lockedMember->sampler_id) {
                $notification->sendToUserId($lockedMember->sampler_id, 'Activity sampling terkunci', $lockedMessage);
            }
        }
    }

    /**
     * Only one sampling stop may be in progress for a sampler. The route
     * sequence follows a saved route override when one exists, otherwise the
     * scheduled order. This is enforced server-side so every Apps FDL screen
     * follows the same rule.
     */
    protected function eventActivities(SamplerTrackingMember $member)
    {
        $recovery = (new SamplerTrackingTroubleService())->isReopened($member->sampler_id, $member->sampler_tracking_session_id);
        return $this->listByDate($member->session->tanggal_sampling, $member->sampler_id, null,
            $recovery ? [$member->sampler_tracking_session_id] : null);
    }

    protected function appActivities(SamplerTrackingMember $member)
    {
        $today = $this->today();
        $troubleService = new SamplerTrackingTroubleService();
        $recovery = $troubleService->activeMobileRecovery($member->sampler_id);

        return $this->listByDate(
            $recovery ? $recovery->activity_date : $today,
            $member->sampler_id,
            $member->sampler_name,
            $recovery ? [$recovery->tracking_session_id] : null
        );
    }

    protected function hasOpenCheckin($sessions, SamplerTrackingMember $member, $targetSession = null): bool
    {
        if (!$this->wouldBlockParallelCheckin($sessions, $member, $targetSession)) {
            return false;
        }

        $activitySessionIds = array_map('intval', $targetSession->activity_session_ids ?? [$targetSession->id]);
        $openService = new SamplerTrackingActivityOpenService();
        if ($openService->hasActiveGrantForMember(
            $member->sampler_id,
            (int) $member->id,
            $activitySessionIds,
            (int) $member->sampler_tracking_session_id,
            SamplerTrackingActivity::grantMemberIds($member)
        )) {
            return false;
        }

        return true;
    }

    public function samplerHasNonSesaatAssignment($sessions, $samplerId = null, $samplerName = null): bool
    {
        return collect($sessions)->contains(function ($session) use ($samplerId, $samplerName) {
            return $session->activeMembers->contains(function ($member) use ($samplerId, $samplerName) {
                if (!$member->sampler_id) {
                    return false;
                }

                $own = $samplerId
                    ? (string) $member->sampler_id === (string) $samplerId
                    : ($samplerName === null || $samplerName === ''
                        ? true
                        : mb_strtolower(trim((string) $member->sampler_name)) === mb_strtolower(trim((string) $samplerName)));

                return $own && !SamplerTrackingActivity::isSesaat($member);
            });
        });
    }

    protected function wouldBlockParallelCheckin($sessions, SamplerTrackingMember $member, $targetSession = null): bool
    {
        return collect($sessions)->contains(function ($session) use ($member, $targetSession) {
            $sessionMember = $this->sessionMemberForSampler($session, $member);
            if (!$sessionMember) {
                return false;
            }

            return SamplerTrackingActivity::hasEvent($sessionMember, 'checkin')
                && !SamplerTrackingActivity::hasEvent($sessionMember, 'checkout')
                && !SamplerTrackingActivity::sameCustomer($session, $targetSession);
        });
    }

    protected function parallelCheckinTargetSessionId($targetSession): ?int
    {
        if (!$targetSession) {
            return null;
        }

        $ids = $targetSession->activity_session_ids ?? [$targetSession->id];

        return (int) (is_array($ids) ? ($ids[0] ?? $targetSession->id) : $targetSession->id);
    }

    protected function attachParallelCheckinMeta($rows, $sessions, $date = null)
    {
        $allSessions = collect($sessions)->values();
        $sessionsById = [];
        foreach ($allSessions as $session) {
            foreach ($session->activity_session_ids ?? [$session->id] as $id) {
                $sessionsById[(int) $id] = $session;
            }
        }

        $openService = new SamplerTrackingActivityOpenService();
        return collect($rows)->map(function ($row) use ($allSessions, $sessionsById, $openService) {
            $targets = [];
            $row['activity_open'] = null;

            foreach ($row['members'] ?? [] as $member) {
                $row['activity_open'] = $row['activity_open'] ?? $member->activity_open;
                if (!$member->sampler_id || !SamplerTrackingActivity::isSesaat($member)
                    || $member->activity_open || SamplerTrackingActivity::hasEvent($member, 'checkin')) {
                    continue;
                }

                $session = $sessionsById[(int) $member->sampler_tracking_session_id] ?? null;
                if (!$session) {
                    continue;
                }

                $state = $openService->parallelCheckinState($member, $session, $allSessions);
                if (!$state['blocked'] || !$this->samplerHasNonSesaatAssignment($allSessions, $member->sampler_id)) {
                    continue;
                }

                $targets[(int) $member->id] = [
                    'member_id' => (int) $member->id,
                    'session_id' => (int) $member->sampler_tracking_session_id,
                    'sampler_name' => $member->sampler_name,
                    'tanggal_sampling' => $session->tanggal_sampling,
                    'nama_perusahaan' => $session->nama_perusahaan,
                    'no_order' => $session->no_order,
                    'no_quotation' => $session->no_quotation,
                    'durasi' => $this->durationLabel(0),
                    'parallel_blocking_session_id' => $state['blocking_session_id'],
                ];
            }

            $row['open_activity_targets'] = array_values($targets);
            $primary = $targets[(int) ($row['member']->id ?? 0)] ?? null;
            $row['parallel_checkin_blocked'] = $primary !== null;
            $row['can_open_parallel_activity'] = $primary !== null;
            $row['parallel_blocking_session_id'] = $primary['parallel_blocking_session_id'] ?? null;

            return $row;
        });
    }

    protected function ensureEventSequence(SamplerTrackingMember $member, string $eventType): void
    {
        if (!$member->session || !in_array($eventType, ['checkin', 'checkout', 'return'], true)) {
            return;
        }

        $sessions = $this->eventActivities($member)->values();
        $currentIndex = $sessions->search(function ($session) use ($member) {
            return in_array((int) $member->sampler_tracking_session_id, array_map('intval', $session->activity_session_ids ?? [$session->id]), true);
        });
        if ($currentIndex === false) {
            return;
        }

        if ($eventType === 'checkout') {
            if (!SamplerTrackingActivity::hasEvent($this->sessionMemberForSampler($sessions->get($currentIndex), $member), 'checkin')) {
                throw ValidationException::withMessages(['event_type' => ['Check in harus dilakukan sebelum check out.']]);
            }
            return;
        }

        if ($eventType === 'checkin') {
            // departureForMember include PT take-out — berangkat di PT1 yang di-keluarin tetap sah.
            if (!$this->departureForMember($this->sessionMemberForSampler($sessions->get($currentIndex), $member), $member->session->tanggal_sampling)) {
                throw ValidationException::withMessages(['event_type' => ['Berangkat sampling harus dilakukan sebelum check in.']]);
            }
            $currentSession = $sessions->get($currentIndex);
            if ($this->hasOpenCheckin($this->appActivities($member), $member, $currentSession)) {
                throw ValidationException::withMessages([
                    'event_type' => ['Selesaikan check out lokasi yang masih terbuka sebelum check in lokasi lain.'],
                ]);
            }
            if ($currentIndex === 0) {
                return;
            }

            $previousSession = $sessions->get($currentIndex - 1);
            $previousMember = $this->sessionMemberForSampler($previousSession, $member);
            $activitySessionIds = array_map('intval', $currentSession->activity_session_ids ?? [$currentSession->id]);
            $parallelOpen = (new SamplerTrackingActivityOpenService())->hasActiveGrantForMember(
                $member->sampler_id,
                (int) $member->id,
                $activitySessionIds,
                (int) $member->sampler_tracking_session_id,
                SamplerTrackingActivity::grantMemberIds($member)
            );
            if (!$parallelOpen
                && !SamplerTrackingActivity::hasEvent($previousMember, 'checkout')
                && !SamplerTrackingActivity::sameCustomer($previousSession, $currentSession)) {
                throw ValidationException::withMessages([
                    'event_type' => ['Selesaikan check out lokasi sebelumnya terlebih dahulu sebelum check in lokasi ini.'],
                ]);
            }
            return;
        }

        // Pulang di PT take-out tetap menutup journey — jangan catat pulang kedua.
        if ($this->returnForMember($member, $member->session->tanggal_sampling)) {
            throw ValidationException::withMessages([
                'event_type' => ['Pulang journey sudah tercatat.'],
            ]);
        }

        $unfinishedSessions = $sessions->filter(function ($session) use ($member) {
            $sessionMember = $this->sessionMemberForSampler($session, $member);
            return !SamplerTrackingActivity::hasEvent($sessionMember, 'checkout');
        });
        if ($unfinishedSessions->isNotEmpty()) {
            throw ValidationException::withMessages([
                'event_type' => ['Semua lokasi sampling harus check out terlebih dahulu sebelum pulang.'],
            ]);
        }
    }

    protected function sessionMemberForSampler($session, SamplerTrackingMember $member)
    {
        if (!$session) {
            return null;
        }

        if ($session->relationLoaded('activeMembers')) {
            return $session->activeMembers->first(function ($item) use ($member) {
                return SamplerTrackingActivity::samplerKey($item) === SamplerTrackingActivity::samplerKey($member);
            });
        }

        return SamplerTrackingMember::where('sampler_tracking_session_id', $session->id)
            ->where('is_active', true)
            ->where(function ($query) use ($member) {
                if ($member->sampler_id) {
                    $query->where('sampler_id', $member->sampler_id);
                    return;
                }
                $query->where('sampler_name', $member->sampler_name);
            })
            ->first();
    }

    protected function memberHasTrackingEvent($memberId, string $eventType): bool
    {
        return SamplerTrackingEvent::where('sampler_tracking_member_id', $memberId)
            ->where('event_type', $eventType)
            ->exists();
    }

    protected function canInheritTeamEvent(
        string $eventType,
        $donorEffectiveDuration,
        $recipientEffectiveDuration,
        $eventAt = null,
        $sessionDate = null
    ): bool {
        if ($eventType !== SamplerTrackingCheckpoint::EVENT_TYPE && !$this->eventMatchesSessionDate($eventAt, $sessionDate)) {
            return false;
        }

        if ($eventType === SamplerTrackingCheckpoint::EVENT_TYPE) {
            return true;
        }

        if (in_array($eventType, ['departure', 'checkin'], true)) {
            return true;
        }

        if (in_array($eventType, ['checkout', 'return'], true)) {
            return (string) $donorEffectiveDuration === (string) $recipientEffectiveDuration;
        }

        return false;
    }

    /** Team copies are same-day only. A moved schedule must not inherit yesterday's departure. */
    protected function eventMatchesSessionDate($eventAt, $sessionDate): bool
    {
        if ($eventAt === null || $eventAt === '' || $sessionDate === null || $sessionDate === '') {
            return true;
        }

        try {
            return Carbon::parse($eventAt, 'Asia/Jakarta')->toDateString()
                === Carbon::parse($sessionDate, 'Asia/Jakarta')->toDateString();
        } catch (\Exception $exception) {
            return false;
        }
    }

    protected function inheritedTeamEventNote($sourceEvent, string $reason): string
    {
        return trim(($sourceEvent->note ?: '') . "\n" . $reason . '; sumber event #' . $sourceEvent->id . '.');
    }

    protected function copyTeamCheckpointToMembers(
        SamplerTrackingMember $member,
        $teamMembers,
        $sourceEvent,
        array $slot,
        string $checkpointKey
    ) {
        $copiedForMember = null;
        $eventModel = new SamplerTrackingEvent();

        foreach ($teamMembers as $target) {
            if (!SamplerTrackingCheckpoint::requiresCheckpoint(SamplerTrackingActivity::duration($target))) {
                continue;
            }
            $events = SamplerTrackingEvent::where('sampler_tracking_member_id', $target->id)->get();
            if ($events->contains('event_type', 'checkout')) {
                continue;
            }
            $existing = SamplerTrackingCheckpoint::firstEventForSlot($events, $checkpointKey);
            if ($existing) {
                if ((int) $target->id === (int) $member->id) {
                    $copiedForMember = $existing;
                }
                continue;
            }

            $copied = SamplerTrackingEvent::create($this->onlyExistingColumns($eventModel->getTable(), [
                'sampler_tracking_session_id' => $target->sampler_tracking_session_id,
                'sampler_tracking_member_id' => $target->id,
                'triggered_by_member_id' => $sourceEvent->triggered_by_member_id ?: $sourceEvent->sampler_tracking_member_id,
                'event_type' => SamplerTrackingCheckpoint::EVENT_TYPE,
                'checkpoint_key' => $checkpointKey,
                'checkpoint_scheduled_at' => $sourceEvent->checkpoint_scheduled_at ?: $slot['scheduled_at'],
                'movement_group' => $target->current_movement_group ?: $sourceEvent->movement_group,
                'latitude' => $sourceEvent->latitude,
                'longitude' => $sourceEvent->longitude,
                'photo' => $sourceEvent->photo,
                'photos' => $sourceEvent->photos,
                'note' => $this->inheritedTeamEventNote($sourceEvent, 'Salinan otomatis tim'),
                'is_auto' => true,
                'sequence_no' => $this->nextSequence($target->id),
                'event_at' => $sourceEvent->event_at,
            ]));
            SamplerTrackingHistory::append((int) $target->sampler_tracking_session_id, 'activity_inherited', [
                'event_id' => (int) $copied->id,
                'source_event_id' => (int) $sourceEvent->id,
                'event_type' => $copied->event_type,
                'event_at' => $copied->event_at,
                'triggered_by_member_id' => $copied->triggered_by_member_id,
                'affected' => [[
                    'member_id' => (int) $target->id,
                    'sampler_id' => $target->sampler_id,
                    'name' => $target->sampler_name,
                    'effective_duration' => $target->effective_duration,
                ]],
            ]);
            if ((int) $target->id === (int) $member->id) {
                $copiedForMember = $copied;
            }
        }

        if (!$copiedForMember) {
            $copiedForMember = SamplerTrackingCheckpoint::firstEventForSlot(
                SamplerTrackingEvent::where('sampler_tracking_member_id', $member->id)->get(),
                $checkpointKey
            );
        }

        return collect($copiedForMember ? [$copiedForMember] : []);
    }

    /**
     * Copy each already-completed milestone in a session to a member who was
     * assigned later. The original event stays untouched and remains the
     * source of its time, photo, coordinates, and actor.
     */
    protected function backfillTeamEventsForMember(SamplerTrackingMember $member): void
    {
        if (!$member->exists || !$member->sampler_tracking_session_id) {
            return;
        }

        $session = SamplerTrackingSession::find($member->sampler_tracking_session_id);
        if (!$session) {
            return;
        }

        $teammateIds = $this->teammateMemberIdsForSession($session, $member);
        if ($teammateIds->isEmpty()) {
            return;
        }

        $existingEvents = SamplerTrackingEvent::where('sampler_tracking_member_id', $member->id)->get();
        $existingTypes = $existingEvents
            ->pluck('event_type')
            ->filter()
            ->unique()
            ->values();
        $existingCheckpointKeys = $existingEvents
            ->where('event_type', SamplerTrackingCheckpoint::EVENT_TYPE)
            ->pluck('checkpoint_key')
            ->filter()
            ->unique()
            ->values();

        $sourceEvents = SamplerTrackingEvent::where('sampler_tracking_session_id', $member->sampler_tracking_session_id)
            ->whereIn('sampler_tracking_member_id', $teammateIds->all())
            ->orderBy('event_type')
            ->orderBy('is_auto')
            ->orderBy('event_at')
            ->orderBy('id')
            ->get()
            ->filter(function ($event) use ($existingTypes, $existingCheckpointKeys) {
                if ($event->event_type === SamplerTrackingCheckpoint::EVENT_TYPE) {
                    return !$existingCheckpointKeys->contains((string) $event->checkpoint_key);
                }

                return !$existingTypes->contains($event->event_type);
            })
            ->groupBy(function ($event) {
                return $event->event_type === SamplerTrackingCheckpoint::EVENT_TYPE
                    ? 'checkpoint:' . (string) ($event->checkpoint_key ?: $event->event_at)
                    : $event->event_type;
            })
            ->map(function ($events) {
                // Prefer the manually recorded event over its automatic team copies.
                return $events->first();
            })
            ->values();

        if ($sourceEvents->isEmpty()) {
            return;
        }

        $donorDurations = SamplerTrackingMember::whereIn(
            'id',
            $sourceEvents->pluck('sampler_tracking_member_id')->filter()->unique()->all()
        )->pluck('effective_duration', 'id');

        $sessionDate = $this->normalizeScheduleDate($session->tanggal_sampling);
        $eventModel = new SamplerTrackingEvent();
        foreach ($sourceEvents as $sourceEvent) {
            $donorDuration = $donorDurations->get($sourceEvent->sampler_tracking_member_id);
            if (!$this->canInheritTeamEvent(
                $sourceEvent->event_type,
                $donorDuration,
                $member->effective_duration,
                $sourceEvent->event_at ?? null,
                $sessionDate
            )) {
                continue;
            }

            $copied = SamplerTrackingEvent::create($this->onlyExistingColumns($eventModel->getTable(), [
                'sampler_tracking_session_id' => $member->sampler_tracking_session_id,
                'sampler_tracking_member_id' => $member->id,
                'triggered_by_member_id' => $sourceEvent->triggered_by_member_id ?: $sourceEvent->sampler_tracking_member_id,
                'event_type' => $sourceEvent->event_type,
                'checkpoint_key' => $sourceEvent->checkpoint_key,
                'checkpoint_scheduled_at' => $sourceEvent->checkpoint_scheduled_at,
                'movement_group' => $member->current_movement_group ?: $sourceEvent->movement_group,
                'latitude' => $sourceEvent->latitude,
                'longitude' => $sourceEvent->longitude,
                'photo' => $sourceEvent->photo,
                'photos' => $sourceEvent->photos,
                'note' => $this->inheritedTeamEventNote($sourceEvent, 'Salinan otomatis tim'),
                'vehicle_plate' => $sourceEvent->vehicle_plate,
                'bas_not_completed' => $sourceEvent->bas_not_completed,
                'bas_forced_checkout' => $sourceEvent->bas_forced_checkout,
                'bas_warning_message' => $sourceEvent->bas_warning_message,
                'is_auto' => true,
                'sequence_no' => $this->nextSequence($member->id),
                'event_at' => $sourceEvent->event_at,
            ]));
            SamplerTrackingHistory::append((int) $member->sampler_tracking_session_id, 'activity_inherited', [
                'event_id' => (int) $copied->id, 'source_event_id' => (int) $sourceEvent->id,
                'event_type' => $sourceEvent->event_type, 'event_at' => $sourceEvent->event_at,
                'triggered_by_member_id' => $copied->triggered_by_member_id,
                'affected' => [['member_id' => (int) $member->id, 'sampler_id' => $member->sampler_id,
                    'name' => $member->sampler_name, 'effective_duration' => $member->effective_duration]],
            ]);
        }
    }

    protected function normalizeCoordinate($value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }

        return is_numeric($value) ? $value : null;
    }

    public function checkoutBasWarning($memberId)
    {
        $member = SamplerTrackingMember::with('session')
            ->where('id', $memberId)
            ->where('is_active', true)
            ->first();

        if (!$member || !$member->session) {
            return null;
        }

        $session = $member->session;
        $memberDuration = $this->resolveMemberDuration($member);

        // Cari sesi-sesi pada hari sampling yang sama untuk order/quotation/perusahaan terkait
        $sessionQuery = SamplerTrackingSession::with(['activeMembers'])
            ->where('is_active', true)
            ->whereDate('tanggal_sampling', $session->tanggal_sampling)
            ->where(function ($query) use ($session) {
                $hasCondition = false;

                if (!empty($session->no_order)) {
                    $query->orWhere('no_order', $session->no_order);
                    $hasCondition = true;
                }

                if (!empty($session->no_quotation)) {
                    $query->orWhere('no_quotation', $session->no_quotation);
                    $hasCondition = true;
                }

                if (!empty($session->id_sampling)) {
                    $query->orWhere('id_sampling', $session->id_sampling);
                    $hasCondition = true;
                }

                if (!empty($session->nama_perusahaan)) {
                    $query->orWhere('nama_perusahaan', $session->nama_perusahaan);
                    $hasCondition = true;
                }

                if (!$hasCondition) {
                    $query->where('id', $session->id);
                }
            });

        $relatedSessions = $sessionQuery->get();
        if ($relatedSessions->isEmpty()) {
            $relatedSessions = collect([$session]);
        }

        $hasLongerTeammate = $relatedSessions->contains(function ($otherSession) use ($session, $member, $memberDuration) {
            $otherSessionDuration = $this->resolveDurationValue($otherSession->durasi);
            $otherMembers = $otherSession->activeMembers ?: collect();

            $hasOtherSampler = $otherMembers->contains(function ($otherMember) use ($member) {
                if ((string) $otherMember->id === (string) $member->id) {
                    return false;
                }
                if ($member->sampler_id && (string) $otherMember->sampler_id === (string) $member->sampler_id) {
                    return false;
                }
                if ($member->sampler_name && strcasecmp(trim((string) $otherMember->sampler_name), trim((string) $member->sampler_name)) === 0) {
                    return false;
                }
                return true;
            });

            // Jika sesi lain di lokasi/order/perusahaan ini memiliki durasi lebih panjang
            if (($hasOtherSampler || (string) $otherSession->id !== (string) $session->id) && $otherSessionDuration > $memberDuration) {
                return true;
            }

            return $otherMembers->contains(function ($otherMember) use ($member, $memberDuration, $otherSession) {
                if ((string) $otherMember->id === (string) $member->id) {
                    return false;
                }
                if ($member->sampler_id && (string) $otherMember->sampler_id === (string) $member->sampler_id) {
                    return false;
                }
                if ($member->sampler_name && strcasecmp(trim((string) $otherMember->sampler_name), trim((string) $member->sampler_name)) === 0) {
                    return false;
                }

                $otherMember->setRelation('session', $otherSession);
                $otherMemberDuration = $this->resolveMemberDuration($otherMember);

                return $otherMemberDuration > $memberDuration;
            });
        });

        // Anggota dengan durasi lebih pendek/sesaat tidak diwajibkan validasi BAS
        // jika ada rekan tim di order/lokasi yang sama yang masih menjalankan durasi lanjutan (misal 24 jam).
        if ($hasLongerTeammate) {
            return null;
        }

        $query = PersiapanSampelHeader::where('is_active', true)
            ->whereDate('tanggal_sampling', $session->tanggal_sampling);

        if ($session->no_order) {
            $query->where('no_order', $session->no_order);
        } elseif ($session->no_quotation) {
            $query->where('no_quotation', $session->no_quotation);
        }

        $table = (new PersiapanSampelHeader())->getTable();
        if ($member->sampler_name && $this->hasColumn($table, 'sampler_jadwal')) {
            $query->where('sampler_jadwal', 'like', '%' . $member->sampler_name . '%');
        }

        $headers = $query->get();
        $hasCompletedBas = $headers->contains(function ($header) {
            return (int) $header->is_emailed_bas === 1;
        });

        if ($hasCompletedBas) {
            return null;
        }

        return [
            'message' => 'Anda tidak dapat checkout dikarenakan BAS belum disubmit.',
            'no_order' => $session->no_order,
            'tanggal_sampling' => $session->tanggal_sampling,
            'sampler' => $member->sampler_name,
        ];
    }

    protected function resolveMemberDuration($member)
    {
        if (!$member) {
            return 0;
        }

        foreach (['effective_duration', 'durasi_personal', 'duration', 'durasi'] as $field) {
            if (isset($member->$field) && $member->$field !== null && trim((string) $member->$field) !== '') {
                return $this->resolveDurationValue($member->$field);
            }
        }

        if ($member->session && $member->session->durasi !== null && trim((string) $member->session->durasi) !== '') {
            return $this->resolveDurationValue($member->session->durasi);
        }

        return 0;
    }

    protected function resolveDurationValue($value)
    {
        if ($value === null || trim((string) $value) === '') {
            return 0;
        }

        if (is_numeric($value)) {
            return max(0, (int) $value);
        }

        $trimmed = strtolower(trim((string) $value));
        if ($trimmed === 'sesaat' || strpos($trimmed, 'sesaat') !== false) {
            return 0;
        }

        if ($trimmed === '8 jam' || strpos($trimmed, '8 jam') !== false) {
            return 1;
        }

        if (preg_match('/(\d+)\s*x\s*24\s*jam/i', $trimmed, $matches)) {
            return max(2, ((int) $matches[1]) + 1);
        }

        if (strpos($trimmed, '24 jam') !== false) {
            return 2;
        }

        return max(0, (int) $value);
    }

    protected function isBasDocumentFilled($value)
    {
        if ($value === null) {
            return false;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || $trimmed === '[]' || strtolower($trimmed) === 'null') {
                return false;
            }

            $decoded = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return count($decoded) > 0;
            }

            return true;
        }

        if (is_array($value)) {
            return count($value) > 0;
        }

        return !empty($value);
    }

    public function updateMovementGroup(array $memberIds, $movementGroup = null)
    {
        $movementGroup = $movementGroup ?: ('TRK-' . $this->now()->format('ymd') . '-GRP-' . mt_rand(100, 999));
        $member = new SamplerTrackingMember();
        $movementUpdate = $this->onlyExistingColumns($member->getTable(), ['current_movement_group' => $movementGroup]);

        if (count($movementUpdate) > 0) {
            SamplerTrackingMember::whereIn('id', $memberIds)
                ->where('is_active', true)
                ->update($movementUpdate);
        }

        return $movementGroup;
    }

    public function updateRouteOrder(array $payload, $actorName = null, $isFixingOverride = false, $dateOverride = null)
    {
        $table = 'sampler_tracking_route_overrides';
        if (!Schema::hasTable($table)) {
            throw new \Exception('Tabel sampler_tracking_route_overrides belum ada.');
        }

        $date = $dateOverride ?: $this->today();
        $samplerId = $payload['sampler_id'] ?? null;
        $samplerName = $payload['sampler_name'] ?? $actorName;
        $samplerKey = $this->samplerRouteKey($samplerId, $samplerName);
        $reason = trim($payload['reason'] ?? '');
        $items = collect($payload['items'] ?? [])->sortBy(function ($item, $index) {
            return (int) ($item['route_order'] ?? ($index + 1));
        })->values();
        $now = $this->now();

        if (!$samplerKey || $items->isEmpty() || $reason === '') {
            throw new \Exception('Urutan tujuan dan keterangan wajib diisi.');
        }

        DB::transaction(function () use ($table, $date, $samplerKey, $samplerId, $samplerName, $reason, $items, $now, $actorName, $isFixingOverride) {
            // Lock the same member rows used by storeEvent before checking the route.
            $sessions = $this->listByDate($date, $samplerId, $samplerName);
            $expectedIds = $sessions->pluck('id')->map(function ($id) { return (int) $id; })->sort()->values()->all();
            $submittedIds = $items->pluck('session_id')->map(function ($id) { return (int) $id; })->values()->all();
            $sortedSubmittedIds = $submittedIds;
            sort($sortedSubmittedIds);
            if ($expectedIds !== $sortedSubmittedIds || count($submittedIds) !== count(array_unique($submittedIds))) {
                throw ValidationException::withMessages([
                    'items' => ['Daftar tujuan sudah berubah. Muat ulang urutan sebelum menyimpan.'],
                ]);
            }

            // One route change applies to samplers who share every stop in this route.
            // A teammate's additional stops keep their existing positions.
            $teamSamplerIds = $sessions->reduce(function ($sharedIds, $session) {
                $sessionIds = $session->activeMembers->pluck('sampler_id')->filter()
                    ->map(function ($id) { return (int) $id; })->unique()->values()->all();
                return $sharedIds === null ? $sessionIds : array_values(array_intersect($sharedIds, $sessionIds));
            }, null);
            $targetSamplerIds = $samplerId && !empty($teamSamplerIds)
                ? array_values(array_unique(array_merge([(int) $samplerId], $teamSamplerIds)))
                : [$samplerId];
            $routes = collect($targetSamplerIds)->map(function ($targetSamplerId) use ($sessions, $samplerId, $samplerName, $samplerKey, $date, $submittedIds) {
                $targetMember = $sessions->flatMap(function ($session) { return $session->activeMembers; })
                    ->first(function ($member) use ($targetSamplerId) {
                        return $targetSamplerId && (int) $member->sampler_id === (int) $targetSamplerId;
                    });
                $targetName = $targetMember ? $targetMember->sampler_name : $samplerName;
                $targetSessions = (string) $targetSamplerId === (string) $samplerId
                    ? $sessions : $this->listByDate($date, $targetSamplerId, $targetName);
                $routeIds = $targetSessions->pluck('id')->map(function ($id) { return (int) $id; })->values();
                if (count(array_intersect($submittedIds, $routeIds->all())) !== count($submittedIds)) {
                    throw ValidationException::withMessages([
                        'items' => ['Rute anggota tim sudah berubah. Muat ulang urutan sebelum menyimpan.'],
                    ]);
                }
                $nextSharedIndex = 0;
                $orderedIds = $routeIds->map(function ($id) use ($submittedIds, &$nextSharedIndex) {
                    if (!in_array($id, $submittedIds, true)) return $id;
                    return $submittedIds[$nextSharedIndex++];
                })->all();

                return [
                    'sampler_id' => $targetSamplerId,
                    'sampler_name' => $targetName,
                    'sampler_key' => $this->samplerRouteKey($targetSamplerId, $targetName) ?: $samplerKey,
                    'sessions' => $targetSessions,
                    'ordered_ids' => $orderedIds,
                ];
            });
            $memberIds = $routes->flatMap(function ($route) {
                return $route['sessions']->flatMap(function ($session) use ($route) {
                    return $session->activeMembers->filter(function ($member) use ($route) {
                        return $route['sampler_id']
                            ? (int) $member->sampler_id === (int) $route['sampler_id']
                            : $member->sampler_name === $route['sampler_name'];
                    })->flatMap(function ($member) {
                        return $member->activity_member_ids ?? [$member->id];
                    });
                });
            })->unique()->values();
            SamplerTrackingMember::whereIn('id', $memberIds)->orderBy('id')->lockForUpdate()->get();
            if (!$isFixingOverride && SamplerTrackingEvent::whereIn('sampler_tracking_member_id', $memberIds)
                ->whereIn('event_type', ['departure', 'checkin'])->exists()) {
                throw ValidationException::withMessages([
                    'items' => ['Urutan tujuan tidak dapat diubah setelah berangkat atau check in.'],
                ]);
            }
            foreach ($routes as $route) {
                $previousOrder = DB::table($table)
                    ->where('tanggal_sampling', $date)
                    ->where('sampler_key', $route['sampler_key'])
                    ->where('is_active', 1)
                    ->orderBy('route_order')
                    ->pluck('sampler_tracking_session_id')->map(function ($id) { return (int) $id; })->all();
                if (!$previousOrder) {
                    $previousOrder = $route['sessions']->pluck('id')->map(function ($id) { return (int) $id; })->all();
                }
                DB::table($table)
                    ->where('tanggal_sampling', $date)
                    ->where('sampler_key', $route['sampler_key'])
                    ->update([
                        'is_active' => 0,
                        'updated_by' => $actorName,
                        'updated_at' => $now,
                    ]);

                foreach ($route['ordered_ids'] as $index => $sessionId) {
                    $keys = [
                        'tanggal_sampling' => $date,
                        'sampler_key' => $route['sampler_key'],
                        'sampler_tracking_session_id' => $sessionId,
                    ];
                    $values = [
                        'sampler_id' => $route['sampler_id'],
                        'sampler_name' => $route['sampler_name'],
                        'route_order' => $index + 1,
                        'reason' => $reason,
                        'is_active' => 1,
                        'updated_by' => $actorName,
                        'updated_at' => $now,
                    ];

                    $existing = DB::table($table)->where($keys)->first();
                    if ($existing) {
                        DB::table($table)->where('id', $existing->id)->update($values);
                        continue;
                    }

                    DB::table($table)->insert(array_merge($keys, $values, [
                        'created_by' => $actorName,
                        'created_at' => $now,
                    ]));
                }
                if ($previousOrder !== $route['ordered_ids']) {
                    foreach (array_unique(array_merge($previousOrder, $route['ordered_ids'])) as $sessionId) {
                        SamplerTrackingHistory::append((int) $sessionId, 'route_changed', [
                            'actor' => $actorName,
                            'sampler_id' => $route['sampler_id'],
                            'sampler_name' => $route['sampler_name'],
                            'reason' => $reason,
                            'before_session_ids' => $previousOrder,
                            'after_session_ids' => $route['ordered_ids'],
                            'stops' => $route['sessions']->map(function ($session) {
                                return ['session_id' => (int) $session->id, 'company' => $session->nama_perusahaan,
                                    'order' => $session->no_order];
                            })->values()->all(),
                        ]);
                    }
                }
            }
        }, 5);

        return $this->listByDate($date, $samplerId, $samplerName);
    }

    protected function applyRouteOverrides($sessions, $date, $samplerId = null, $samplerName = null)
    {
        $table = 'sampler_tracking_route_overrides';
        $samplerKey = $this->samplerRouteKey($samplerId, $samplerName);

        if (!$samplerKey || !Schema::hasTable($table)) {
            return $sessions;
        }

        $orders = DB::table($table)
            ->where('tanggal_sampling', $date)
            ->where('sampler_key', $samplerKey)
            ->where('is_active', 1)
            ->pluck('route_order', 'sampler_tracking_session_id');

        if ($orders->isEmpty()) {
            return $sessions;
        }

        return $sessions->sortBy(function ($session) use ($orders) {
            $order = $orders[$session->id] ?? 999999;

            return str_pad($order, 6, '0', STR_PAD_LEFT)
                . '|' . ($session->jam_mulai ?: '')
                . '|' . ($session->nama_perusahaan ?: '')
                . '|' . ($session->no_order ?: '')
                . '|' . str_pad($session->id, 10, '0', STR_PAD_LEFT);
        })->values();
    }

    protected function samplerRouteKey($samplerId = null, $samplerName = null)
    {
        if ($samplerId) {
            return (string) $samplerId;
        }

        return $samplerName ? trim((string) $samplerName) : null;
    }
    protected function makeMovementGroupCode($session, $suffix = null)
    {
        $date = $session && $session->tanggal_sampling
            ? Carbon::parse($session->tanggal_sampling)->format('ymd')
            : $this->now()->format('ymd');

        $sequence = $session && $session->id
            ? str_pad($session->id, 4, '0', STR_PAD_LEFT)
            : mt_rand(1000, 9999);

        $code = 'TRK-' . $date . '-' . $sequence;

        return $suffix ? $code . '-' . $suffix . '-' . mt_rand(100, 999) : $code;
    }

    protected function makeMovementGroupCodeFromRow($row)
    {
        $date = $row && $row->tanggal
            ? Carbon::parse($row->tanggal)->format('ymd')
            : $this->now()->format('ymd');

        $samplerKey = $row && ($row->userid || $row->sampler)
            ? ($row->userid ?: $row->sampler)
            : 'sampler-null';

        return 'TRK-' . $date . '-' . strtoupper(substr(sha1($date . '|' . $samplerKey), 0, 8));
    }
    protected function storePhotos($photos)
    {
        if (!$photos) {
            return [];
        }

        if (is_string($photos)) {
            $decoded = json_decode($photos, true);
            $photos = json_last_error() === JSON_ERROR_NONE ? $decoded : [$photos];
        }

        if (!is_array($photos)) {
            return [];
        }

        $stored = [];
        foreach ($photos as $photo) {
            $path = $this->storePhoto($photo);
            if ($path) {
                $stored[] = $path;
            }
        }

        return $stored;
    }

    protected function storePhoto($photo)
    {
        if (!$photo || strpos($photo, 'data:image') !== 0) {
            return $photo;
        }

        if (strpos($photo, ',') === false) {
            return null;
        }

        [$meta, $data] = explode(',', $photo, 2);
        $extension = strpos($meta, 'image/png') !== false ? 'png' : 'jpg';
        $directory = public_path('sampler_tracking');

        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $fileName = 'tracking_' . $this->now()->format('YmdHis') . '_' . uniqid() . '.' . $extension;
        $path = $directory . DIRECTORY_SEPARATOR . $fileName;

        file_put_contents($path, base64_decode($data));

        return 'sampler_tracking/' . $fileName;
    }
    protected function onlyExistingColumns($table, array $values)
    {
        if (!isset($this->columnsByTable[$table])) {
            $this->columnsByTable[$table] = Schema::getColumnListing($table);
        }

        return array_intersect_key($values, array_flip($this->columnsByTable[$table]));
    }

    protected function hasColumn($table, $column)
    {
        if (!isset($this->columnsByTable[$table])) {
            $this->columnsByTable[$table] = Schema::getColumnListing($table);
        }

        return in_array($column, $this->columnsByTable[$table], true);
    }

    public function hasActiveSchedule($session, $member)
    {
        $cacheKey = ($session->no_order ?: '') . '|' . ($session->no_quotation ?: '') . '|' . $session->tanggal_sampling . '|' . ($member->sampler_id ?: $member->sampler_name) . '|' . $session->team_key;
        if (isset($this->activeScheduleCheckCache[$cacheKey])) {
            return $this->activeScheduleCheckCache[$cacheKey];
        }

        if ($session->no_order) {
            if (!array_key_exists($session->no_order, $this->orderQuotationCache)) {
                $this->orderQuotationCache[$session->no_order] = OrderHeader::where('no_order', $session->no_order)
                    ->where('is_active', true)
                    ->orderByDesc('id')
                    ->value('no_document');
            }
            $latestQuotation = $this->orderQuotationCache[$session->no_order];
        } else {
            $latestQuotation = $session->no_quotation;
        }

        if (!$latestQuotation) {
            return $this->activeScheduleCheckCache[$cacheKey] = false;
        }

        $has = Jadwal::where('is_active', true)
            ->where('no_quotation', $latestQuotation)
            ->where('tanggal', $session->tanggal_sampling)
            ->when($member->sampler_id, function ($query) use ($member) {
                $query->where('userid', $member->sampler_id);
            }, function ($query) use ($member) {
                $query->where('sampler', $member->sampler_name);
            })->get()->contains(function ($row) use ($session) {
                return $this->makeTeamKey($row) === $session->team_key;
            });

        return $this->activeScheduleCheckCache[$cacheKey] = $has;
    }

    protected function makeTeamKey($row)
    {
        return $this->teamKeyForOrder($row, $this->resolveOrderNumber($row));
    }

    private function teamKeyForOrder($row, $orderNumber)
    {
        $sourceKey = implode('|', [
            $row->id_sampling ?: 'sampling-null',
            $row->parsial ?: 'parsial-null',
            $orderNumber ?: ('qt:' . ($row->no_quotation ?: 'null')),
            $row->tanggal ?: 'date-null',
            $row->jam_mulai ?: 'start-null',
            $row->jam_selesai ?: 'end-null',
            $row->kendaraan ?: 'vehicle-null',
            $row->id_cabang ?: 'branch-null',
        ]);

        return sha1($sourceKey);
    }

    /**
     * Keep tracking continuity across QT revisions. A quotation is mutable,
     * while its order number remains the business identity of the sampling.
     */
    protected function resolveOrderNumber($row)
    {
        if (isset($row->no_order) && $row->no_order) {
            return $row->no_order;
        }

        $quotation = $row->no_quotation ?? null;
        if (!$quotation) {
            return null;
        }

        if (!array_key_exists($quotation, $this->orderNumbersByQuotation)) {
            $order = OrderHeader::where('no_document', $quotation)
                ->orderByDesc('is_active')
                ->value('no_order');
            if (!$order) {
                $root = $this->quotationRoot($quotation);
                $familyHeader = OrderHeader::where('is_active', true)
                    ->whereNotNull('no_order')
                    ->where('no_order', '!=', '')
                    ->orderByDesc('id')
                    ->get()
                    ->first(function ($header) use ($root) {
                        return $this->quotationRoot($header->no_document) === $root;
                    });
                $order = $familyHeader ? $familyHeader->no_order : null;
            }
            $this->orderNumbersByQuotation[$quotation] = $order;
        }

        return $this->orderNumbersByQuotation[$quotation];
    }

    /** The pre-order-identity key, used only to safely upgrade existing sessions. */
    protected function makeLegacyTeamKey($row)
    {
        return sha1(implode('|', [
            $row->id_sampling ?: 'sampling-null',
            $row->parsial ?: 'parsial-null',
            $row->no_quotation ?: 'qt-null',
            $row->tanggal ?: 'date-null',
            $row->jam_mulai ?: 'start-null',
            $row->jam_selesai ?: 'end-null',
            $row->kendaraan ?: 'vehicle-null',
            $row->id_cabang ?: 'branch-null',
        ]));
    }
    protected function findSession($teamKey)
    {
        $sessions = SamplerTrackingSession::withCount('events')
            ->where('team_key', $teamKey)
            ->orderByDesc('events_count')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($sessions->isEmpty()) {
            $session = new SamplerTrackingSession();
            $session->team_key = $teamKey;

            return $session;
        }

        $keeper = $sessions->first();
        $duplicates = $sessions->where('id', '!=', $keeper->id);

        foreach ($duplicates as $duplicate) {
            $this->mergeDuplicateSession($keeper, $duplicate);
        }

        return $keeper;
    }

    /**
     * Bukti sampling yang masih di session tim lain (member inactive, sampler sama).
     */
    /** Hapus salinan otomatis yang sumbernya bukan anggota tim jadwal session ini. */
    public function pruneCrossTeamAutoEvents(string $quotation): void
    {
        DB::transaction(function () use ($quotation) {
            $sessions = SamplerTrackingSession::where('is_active', true)
                ->get()
                ->filter(function ($session) use ($quotation) {
                    return $this->matchesQuotationFamily($session->no_quotation, $quotation);
                });

            foreach ($sessions as $session) {
                $jadwalRows = $this->jadwalRowsForSessionTeam($session);
                if ($jadwalRows->isEmpty()) {
                    continue;
                }

                $members = SamplerTrackingMember::where('sampler_tracking_session_id', $session->id)->get();
                foreach ($members as $member) {
                    if (!$this->memberMatchesJadwalSampler($member, $jadwalRows)) {
                        $removedEvents = SamplerTrackingEvent::where('sampler_tracking_member_id', $member->id)
                            ->where('is_auto', 1)->get();
                        $eventsToDelete = $removedEvents->reject(function ($event) use ($member) {
                            return $this->departureIsUsedByActiveCheckin($event, $member);
                        });
                        if ($eventsToDelete->isNotEmpty()) {
                            SamplerTrackingHistory::append((int) $session->id, 'automatic_events_removed', [
                                'reason' => 'member_no_longer_in_schedule',
                                'member_id' => (int) $member->id, 'sampler_name' => $member->sampler_name,
                                'events' => $eventsToDelete->map(function ($event) {
                                    return ['event_id' => (int) $event->id, 'event_type' => $event->event_type,
                                        'event_at' => $event->event_at, 'triggered_by_member_id' => $event->triggered_by_member_id];
                                })->all(),
                            ]);
                        }
                        if ($eventsToDelete->isNotEmpty()) {
                            SamplerTrackingEvent::whereIn('id', $eventsToDelete->pluck('id'))->delete();
                        }
                        continue;
                    }

                    $autoEvents = SamplerTrackingEvent::where('sampler_tracking_member_id', $member->id)
                        ->where('is_auto', 1)
                        ->get();

                    foreach ($autoEvents as $event) {
                        $triggerId = $event->triggered_by_member_id ?: $event->sampler_tracking_member_id;
                        $triggerMember = $triggerId
                            ? SamplerTrackingMember::find($triggerId)
                            : null;
                        if ($triggerMember
                            && !$this->membersShareSessionJadwalTeam($session, $member, $triggerMember)) {
                            if ($this->departureIsUsedByActiveCheckin($event, $member)) {
                                continue;
                            }
                            SamplerTrackingHistory::append((int) $session->id, 'automatic_events_removed', [
                                'reason' => 'different_schedule_team',
                                'member_id' => (int) $member->id, 'sampler_name' => $member->sampler_name,
                                'events' => [['event_id' => (int) $event->id, 'event_type' => $event->event_type,
                                    'event_at' => $event->event_at, 'triggered_by_member_id' => $event->triggered_by_member_id]],
                            ]);
                            $event->delete();
                        }
                    }
                }
            }
        }, 5);
    }

    /** Hanya untuk respons mobile setelah activeMembers difilter ke sampler yang login. */
    public function attachJourneyVehicles(Collection $sessions): void
    {
        // listByDate juga menyertakan referensi Berangkat dari tujuan lain dalam perjalanan yang sama.
        $fallback = $sessions->filter(function ($session) {
            $member = $session->activeMembers->first();
            if (!$member) {
                return false;
            }
            $departure = $member->events->last(fn ($event) => $event->event_type === 'departure');
            $plate = trim((string) ($departure->vehicle_plate ?? ''));
            if ($plate === '') {
                return true;
            }
            $session->kendaraan = $plate;
            return false;
        });

        foreach ($fallback->groupBy('tanggal_sampling') as $date => $daily) {
            $index = IoPeralatanTimService::indexByTanggal($date, 'kendaraan');
            $orders = $daily->pluck('no_order', 'no_quotation');
            $teams = Jadwal::whereIn('no_quotation', $orders->keys())
                ->where('is_active', true)
                ->whereDate('tanggal', $date)
                ->orderBy('id')
                ->get(['id', 'no_quotation', 'id_sampling', 'parsial', 'tanggal', 'jam_mulai',
                    'jam_selesai', 'kendaraan', 'id_cabang', 'sampler'])
                ->groupBy(function ($row) use ($orders) {
                    return $this->teamKeyForOrder($row, $orders->get($row->no_quotation));
                });

            foreach ($daily as $session) {
                $rows = $teams->get($session->team_key, collect());
                $names = $rows->isEmpty()
                    ? ($session->teamMembers ?? $session->activeMembers)->pluck('sampler_name')
                    : $rows->pluck('sampler');
                $key = IoPeralatanTimService::normalizePetugasKey(
                    $names->map(fn ($name) => mb_strtolower(trim((string) $name)))->filter()->unique()->implode(', ')
                );
                $io = $index['byPetugas'][$key] ?? null;
                if (!$io) {
                    foreach ($rows as $row) {
                        if (isset($index['byBatch'][$row->id])) {
                            $io = $index['byBatch'][$row->id];
                            break;
                        }
                    }
                }

                $scheduled = $rows->isEmpty() ? $session->kendaraan : $rows->first()->kendaraan;
                $session->kendaraan = IoPeralatanTimService::formatTransportDisplay(
                    $io, $scheduled, null
                )['kendaraan_display'];
            }
        }
    }

    protected function departureIsUsedByActiveCheckin(SamplerTrackingEvent $departure, SamplerTrackingMember $member): bool
    {
        if ($departure->event_type !== 'departure' || !$member->sampler_id || !$departure->event_at) {
            return false;
        }

        $checkins = SamplerTrackingEvent::with('member.session')
            ->where('event_type', 'checkin')
            ->where('event_at', '>=', $departure->event_at)
            ->whereHas('member', function ($query) use ($member) {
                $query->where('sampler_id', $member->sampler_id)
                    ->where('is_active', true)
                    ->whereHas('session', function ($sessionQuery) {
                        $sessionQuery->where('is_active', true);
                    });
            })
            ->orderBy('event_at')
            ->orderBy('id')
            ->get();

        foreach ($checkins as $checkin) {
            $checkinMember = $checkin->member;
            $checkinSession = $checkinMember ? $checkinMember->session : null;
            if (!$checkinMember || !$checkinSession) {
                continue;
            }

            $checkinJadwalRows = $this->jadwalRowsForSessionTeam($checkinSession);
            if (!$this->memberMatchesJadwalSampler($checkinMember, $checkinJadwalRows)) {
                continue;
            }

            $checkinMember->setRelation('events', collect([$checkin]));
            $usedDeparture = $this->departureForMember($checkinMember, $checkinSession->tanggal_sampling);
            if ($usedDeparture && (int) $usedDeparture->id === (int) $departure->id) {
                return true;
            }
        }

        return false;
    }

    protected function jadwalRowsForSessionTeam(SamplerTrackingSession $session)
    {
        if (!$session->no_quotation || !$session->tanggal_sampling || !$session->team_key) {
            return collect();
        }

        return Jadwal::where('no_quotation', $session->no_quotation)
            ->where('is_active', true)
            ->whereDate('tanggal', Carbon::parse($session->tanggal_sampling)->toDateString())
            ->get()
            ->filter(function ($row) use ($session) {
                return $this->makeTeamKey($row) === $session->team_key;
            });
    }

    protected function memberMatchesJadwalSampler(SamplerTrackingMember $member, $jadwalRows): bool
    {
        return $jadwalRows->contains(function ($row) use ($member) {
            if ($member->sampler_id && (int) $row->userid === (int) $member->sampler_id) {
                return true;
            }

            return trim((string) $member->sampler_name) === trim((string) $row->sampler);
        });
    }

    protected function membersShareSessionJadwalTeam(
        SamplerTrackingSession $session,
        SamplerTrackingMember $a,
        SamplerTrackingMember $b
    ): bool {
        $jadwalRows = $this->jadwalRowsForSessionTeam($session);
        if ($jadwalRows->isEmpty()) {
            return false;
        }

        return $this->memberMatchesJadwalSampler($a, $jadwalRows)
            && $this->memberMatchesJadwalSampler($b, $jadwalRows);
    }

    protected function teammateMemberIdsForSession(SamplerTrackingSession $session, SamplerTrackingMember $member)
    {
        $jadwalRows = $this->jadwalRowsForSessionTeam($session);
        if ($jadwalRows->isEmpty() || !$this->memberMatchesJadwalSampler($member, $jadwalRows)) {
            return collect();
        }

        return SamplerTrackingMember::where('sampler_tracking_session_id', $session->id)
            ->where('id', '!=', $member->id)
            ->where('is_active', true)
            ->get()
            ->filter(function ($candidate) use ($jadwalRows) {
                return $this->memberMatchesJadwalSampler($candidate, $jadwalRows);
            })
            ->pluck('id');
    }

    public function reattachMisplacedEvidenceForQuotation(string $quotation): void
    {
        DB::transaction(function () use ($quotation) {
            $sessions = SamplerTrackingSession::where('is_active', true)
                ->get()
                ->filter(function ($session) use ($quotation) {
                    return $this->matchesQuotationFamily($session->no_quotation, $quotation);
                });

            foreach ($sessions as $session) {
                $members = SamplerTrackingMember::where('sampler_tracking_session_id', $session->id)
                    ->where('is_active', true)
                    ->get();

                foreach ($members as $member) {
                    $this->reattachSamplerEvidenceFromSiblingSessions($member, $session, $quotation);
                }
            }
        }, 5);
    }

    protected function reattachSamplerEvidenceFromSiblingSessions(
        SamplerTrackingMember $member,
        SamplerTrackingSession $session,
        ?string $quotation = null
    ): void {
        if (!$member->exists || !(int) $member->is_active) {
            return;
        }

        if (SamplerTrackingEvent::where('sampler_tracking_member_id', $member->id)->exists()) {
            return;
        }

        $quotation = $quotation ?: $session->no_quotation;
        if (!$quotation || !$session->tanggal_sampling) {
            return;
        }

        $dateStr = Carbon::parse($session->tanggal_sampling)->toDateString();

        $siblingSessions = SamplerTrackingSession::whereDate('tanggal_sampling', $dateStr)
            ->where('id', '!=', $session->id)
            ->get()
            ->filter(function ($sibling) use ($quotation, $session) {
                return $this->matchesQuotationFamily($sibling->no_quotation, $quotation)
                    && $sibling->team_key !== $session->team_key;
            });

        foreach ($siblingSessions as $sibling) {
            $legacyMember = SamplerTrackingMember::where('sampler_tracking_session_id', $sibling->id)
                ->where('is_active', false)
                ->when($member->sampler_id, function ($query) use ($member) {
                    $query->where('sampler_id', $member->sampler_id);
                }, function ($query) use ($member) {
                    $query->where('sampler_name', $member->sampler_name);
                })
                ->first();

            if (!$legacyMember) {
                continue;
            }

            if (!SamplerTrackingEvent::where('sampler_tracking_member_id', $legacyMember->id)->exists()) {
                continue;
            }

            $movedEventIds = SamplerTrackingEvent::where('sampler_tracking_member_id', $legacyMember->id)->pluck('id')->all();
            SamplerTrackingEvent::where('sampler_tracking_member_id', $legacyMember->id)
                ->update([
                    'sampler_tracking_session_id' => $session->id,
                    'sampler_tracking_member_id' => $member->id,
                ]);
            SamplerTrackingHistory::link((int) $sibling->id, (int) $session->id, 'sampler_evidence_moved');
            SamplerTrackingHistory::append((int) $session->id, 'activity_moved', [
                'from_session_id' => (int) $sibling->id, 'to_session_id' => (int) $session->id,
                'from_member_id' => (int) $legacyMember->id, 'to_member_id' => (int) $member->id,
                'sampler_name' => $member->sampler_name, 'event_ids' => $movedEventIds,
            ]);

            return;
        }
    }

    protected function mergeDuplicateSession($keeper, $duplicate)
    {
        DB::transaction(function () use ($keeper, $duplicate) {
            $movedEventIds = SamplerTrackingEvent::where('sampler_tracking_session_id', $duplicate->id)->pluck('id')->all();
            $beforeHistory = SamplerTrackingHistory::snapshot($keeper);
            $duplicateMembers = SamplerTrackingMember::where('sampler_tracking_session_id', $duplicate->id)->get();

            foreach ($duplicateMembers as $duplicateMember) {
                $targetMember = SamplerTrackingMember::where('sampler_tracking_session_id', $keeper->id)
                    ->when($duplicateMember->sampler_id, function ($query) use ($duplicateMember) {
                        $query->where('sampler_id', $duplicateMember->sampler_id);
                    }, function ($query) use ($duplicateMember) {
                        $query->where('sampler_name', $duplicateMember->sampler_name);
                    })
                    ->first();

                if ($targetMember) {
                    SamplerTrackingEvent::where('sampler_tracking_member_id', $duplicateMember->id)
                        ->update([
                            'sampler_tracking_session_id' => $keeper->id,
                            'sampler_tracking_member_id' => $targetMember->id,
                        ]);

                    $duplicateMember->fill($this->onlyExistingColumns($duplicateMember->getTable(), ['is_active' => false]));
                    $duplicateMember->save();
                } else {
                    $duplicateMember->sampler_tracking_session_id = $keeper->id;
                    $duplicateMember->save();

                    SamplerTrackingEvent::where('sampler_tracking_member_id', $duplicateMember->id)
                        ->update(['sampler_tracking_session_id' => $keeper->id]);
                }
            }

            SamplerTrackingEvent::where('sampler_tracking_session_id', $duplicate->id)
                ->update(['sampler_tracking_session_id' => $keeper->id]);

            $duplicate->fill($this->onlyExistingColumns($duplicate->getTable(), ['is_active' => false]));
            $duplicate->save();
            SamplerTrackingHistory::link((int) $duplicate->id, (int) $keeper->id, 'duplicate_session_merged');
            SamplerTrackingHistory::append((int) $keeper->id, 'session_merged', [
                'from_session_id' => (int) $duplicate->id, 'to_session_id' => (int) $keeper->id,
                'event_ids' => $movedEventIds, 'before' => $beforeHistory,
                'after' => SamplerTrackingHistory::snapshot($keeper),
            ]);
        });
    }
    protected function findMember($sessionId, $row)
    {
        $query = SamplerTrackingMember::where('sampler_tracking_session_id', $sessionId);

        if ($row->userid) {
            return $query->where('sampler_id', $row->userid)->first() ?: new SamplerTrackingMember();
        }

        return $query->where('sampler_name', $row->sampler)->first() ?: new SamplerTrackingMember();
    }

    protected function normalizeJson($value)
    {
        if (!$value) {
            return null;
        }

        json_decode($value);
        return json_last_error() === JSON_ERROR_NONE ? $value : json_encode($value);
    }

    protected function nextSequence($memberId)
    {
        return ((int) SamplerTrackingEvent::where('sampler_tracking_member_id', $memberId)->max('sequence_no')) + 1;
    }
}
