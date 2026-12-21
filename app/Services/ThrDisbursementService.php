<?php

namespace App\Services;

use App\Models\MasterKaryawan;
use App\Models\ThrHeader;
use App\Services\Greatday\FirebaseService;
use App\Support\Greatday\NotificationCopy;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ThrDisbursementService
{
    public function dispatch(int $headerId): bool
    {
        $http = Http::timeout((int) config('payroll_disbursement.http_timeout_seconds'))->acceptJson()->asJson();
        $secret = (string) config('payroll_disbursement.invoke_secret');
        if ($secret !== '') {
            $http = $http->withHeaders(['X-Worker-Secret' => $secret]);
        }

        try {
            $response = $http->post((string) config('payroll_disbursement.python_invoke_url'), [
                'controller' => 'PaymentThrKaryawanController',
                'function' => 'completeThrDisbursement',
                'async' => true,
                'payroll_header_id' => $headerId,
            ]);

            if ($response->successful()) {
                return true;
            }

            Log::warning('thr_disbursement.dispatch_failed', ['thr_header_id' => $headerId, 'status' => $response->status()]);
        } catch (\Throwable $error) {
            Log::warning('thr_disbursement.dispatch_failed', ['thr_header_id' => $headerId, 'error' => $error->getMessage()]);
        }

        return false;
    }

    public function complete(int $headerId): ?array
    {
        $completion = DB::transaction(function () use ($headerId) {
            $header = ThrHeader::where('is_active', true)->whereNotNull('approved_at')->lockForUpdate()->find($headerId);
            if (!$header) {
                return null;
            }

            $employeeIds = [];
            if (!$header->transfer_at) {
                $details = $header->details()->where('jumlah_thr', '>', 0)->where('is_paid', false);
                $employeeIds = $details->pluck('id_karyawan')->unique()->all();
                $details->update(['is_paid' => true, 'updated_at' => Carbon::now(), 'updated_by' => 'System THR']);

                $header->transfer_at = Carbon::now();
                $header->transfer_by = $header->approved_by;
                $header->save();
            }

            return [$header, $employeeIds];
        });

        if ($completion === null) {
            return null;
        }

        [$header, $employeeIds] = $completion;
        $this->notifyEmployees($header, $employeeIds);
        return ['thr_header_id' => $headerId, 'updated' => count($employeeIds)];
    }

    private function notifyEmployees(ThrHeader $header, array $employeeIds): void
    {
        if (!$employeeIds) {
            return;
        }

        $period = $header->pilihan . ' ' . $header->tahun;
        $subject = 'Pemberitahuan Pembayaran THR';
        $message = 'THR Anda untuk ' . $period . ' telah diproses. Terima kasih.';
        try {
            app(FirebaseService::class)->sendNotifications($employeeIds, [
                'title' => $subject,
                'body' => $message,
                'url' => NotificationCopy::pathHome(),
                'kind' => 'thr_paid',
            ]);
        } catch (\Throwable $error) {
            Log::warning('thr_disbursement.notification_failed', ['thr_header_id' => $header->id]);
        }

        foreach (MasterKaryawan::whereIn('id', $employeeIds)->get(['id', 'email']) as $employee) {
            $email = trim((string) $employee->email);
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            try {
                SendEmail::where('to', $email)
                    ->where('subject', $subject)
                    ->where('body', '<p>' . e($message) . '</p>')
                    ->noReply('THR ISL')
                    ->send();
            } catch (\Throwable $error) {
                Log::warning('thr_disbursement.email_failed', ['thr_header_id' => $header->id, 'id_karyawan' => $employee->id]);
            }
        }
    }
}
