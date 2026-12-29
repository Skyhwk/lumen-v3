<?php

namespace App\Console;

use App\Services\Hr\AbsensiPeriodeService;
use Illuminate\Console\Scheduling\Schedule;
use Laravel\Lumen\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        Commands\GeneratePayrollHeaders::class,
        Commands\SyncSamplerTracking::class,
        Commands\SeedSamplerTrackingPicTestCommand::class,
        Commands\SeedSamplerTracking24hTrialCommand::class,
        Commands\CollectSamplerTrackingTroubles::class,
        Commands\BackfillSamplerTrackingHistory::class,
        Commands\CleanOldRequestLogs::class,
        Commands\ScheduleEverySecond::class,
        Commands\CacheCommand::class,
        Commands\ScheduleUpdateForecastSP::class,
        Commands\SchaduleUpdateQsd::class,
        Commands\SchaduleUpdateSummaryQsd::class,
        Commands\ScheduleQtTransaction::class,
        Commands\AssignSales::class,
        Commands\BillingComand::class,
        Commands\CalculateFeeSales::class,
        Commands\RollbackFeeSalesAfterPeriod::class,
        Commands\RecalculateFeeSalesMaster::class,
        Commands\ResyncAllFeeSales::class,
        Commands\SummaryFeeSales::class,
        Commands\KalkulasiTargetPenjadwalan::class,
        Commands\CheckOrderActive::class,
        Commands\GenerateMissingLhpLinks::class,
        Commands\SummaryInvoice::class,
        Commands\CalculatePoinCustomer::class,
        Commands\CalculateParameter::class,
        Commands\DeactivateExpiredBookings::class,
        // Commands\FixJadwalBookingStatus::class,
        Commands\FixJadwalSystemDeactivated::class,
        Commands\FixNomorKontakPelangganCommand::class,
        Commands\ScheduleLogTransactionQsd::class,
        Commands\SyncQsdRevenue::class,
        Commands\SyncQsdForecast::class,
        Commands\MonitorQsdRevenue::class,
        Commands\MonitorQsdForecast::class,
        Commands\RecalculateQsdLogs::class,
        Commands\UpdateJatuhTempo::class,
        Commands\UpdateOrderDetailKonsultan::class,
        Commands\SyncLimsData::class,
        Commands\SyncSpecificLimsData::class,
        Commands\TruncateLimsTesting::class,
        Commands\SyncShioElemen::class,
        Commands\SyncNoTelponPerusahaanSalesCommand::class,
        Commands\BackfillPersiapanSampel::class,
        Commands\GenerateWsFinalApproval::class,
        Commands\SyncOrderDetaolFromJadwal::class,
        Commands\SyncOrderDetail::class,
        Commands\UpdateFtcVerifierFromScanTc::class,
        Commands\CollectMonitorKeterlambatanAnalisa::class,
        Commands\TestCsTicketGeneratorCommand::class,
        Commands\SendKeptManagementDecisionReminders::class,
        Commands\SendCandidateActionReminders::class,
        Commands\AutoApproveCandidateOffering::class,
        Commands\SendPendingAssessmentInvitations::class,
        Commands\SendInternalAssessmentNalarLogikaPdfCommand::class,
        Commands\RejectOverdueAssessment::class,
        Commands\RollbackOverdueAssessment::class,
        Commands\RollbackDirectorManagementDecision::class,
        Commands\RollbackDirectorSalaryDecision::class,
        Commands\ApplyScheduledEmployeeAdjustments::class,
        Commands\CustomerServiceAutoCloseCommand::class,
        Commands\CustomerServiceAutoArchiveCommand::class,
        Commands\DeactivateTrialCustomersCommand::class,
        Commands\CompletePayrollDisbursementCommand::class,
        Commands\MigrateHrRequestsFromAppsCommand::class,
        Commands\VerifyHrMigrationCommand::class,
        Commands\VerifyHrStatusParityCommand::class,
        Commands\SmokeHrWorkflowCommand::class,
        Commands\HrSamplerBranchApprovalDiscoverCommand::class,
        Commands\SendGreatdayTestNotificationCommand::class,
        // Commands\DetectGreatdayAttendanceRemindersCommand::class,
        Commands\SendGreatdayAttendanceRemindersCommand::class,
        Commands\MigrateGdAuthFromAppsCommand::class,
        Commands\MigrateGdAppDataFromAppsCommand::class,
        Commands\VerifyGdAuthParityCommand::class,
        Commands\MigrateHrExtendedFormsFromAppsCommand::class,
        Commands\ImportHrLeaveOpeningBalanceCommand::class,
        Commands\SyncHrSpecialLeaveTypesCommand::class,
        Commands\SyncLeaveAlpaLedgerCommand::class,
        Commands\SyncGreatdayFormAttachmentFilesCommand::class,
        Commands\SyncGreatdayMobileAbsensiCommand::class,
        Commands\ReapplyApprovedAttendanceCorrectionsCommand::class,
        Commands\ImportGreatdayAssetsFromInternalCommand::class,
        Commands\GaAssetImportFinancialCommand::class,
        Commands\GaAssetReconcileExcelCommand::class,
        Commands\GaAssetSmokeMenusCommand::class,
        Commands\QuotationDiscoverCommand::class,
        Commands\QuotationCreateCommand::class,
        Commands\QuotationDispatchCommand::class,
        Commands\QuotationGenerateCommand::class,
        Commands\GenerateJanToJuneCommand::class,
        Commands\GenerateAutoQtCommand::class,
        Commands\RenderAutoQtCommand::class,
        Commands\EmailAutoQtCommand::class,
        Commands\RemailAutoQtCommand::class,
        Commands\NotifySamplingH14Command::class,
        Commands\UpdateQuotationStatusFromExcelCommand::class,
        Commands\GenerateMonthlyAbsensiCommand::class,
        Commands\BackfillRekapHariKerjaCommand::class,
        Commands\ImportNearHo::class,
        Commands\BackupMasterPelangganDediWibowoCommand::class,
        Commands\AssignBankDataOrderedCommand::class,
        Commands\ImportFollowUpCustomerAccountCommand::class,
        Commands\VoidFollowUpInactiveSalesCommand::class,
        Commands\VoidNeverOrderedQuotationsCommand::class,
        Commands\SyncPrinterStatusCommand::class,
        Commands\InspectSkK3RefsCommand::class,
        Commands\PrgProjectSmokeCommand::class,
        Commands\PrgProjectAnnualExportCommand::class,
        Commands\MigrateHasilAnalisaAirCommand::class,
        // Commands\LhpBackfillCommand::class,
        // Commands\LhpRefreshKpgiDetailCommand::class,
        // Commands\LhpRefreshLingHeaderCommand::class,
        // Commands\LhpRefreshIsokinetikCustomCommand::class,
    ];

    protected function schedule(Schedule $schedule)
    {
        // $schedule->command('sampler-tracking:collect-troubles --sync-today')
        //     ->dailyAt('00:00')->timezone('Asia/Jakarta')->withoutOverlapping(60);
        // $schedule->command('recruitment:send-pending-assessment-invitations')
        //     ->everyFiveMinutes()
        //     ->timezone('Asia/Jakarta')
        //     ->withoutOverlapping();
        // Belum diaktifkan. Nyalakan hanya setelah command assessmentrejection dicek manual.
        // $schedule->command('assessmentrejection')
        //     ->dailyAt('17:00')
        //     ->timezone('Asia/Jakarta')
        //     ->withoutOverlapping();
        // Manual dulu per kategori. Nanti aktifkan jika sudah siap otomatis jam 11 malam:
        // $schedule->command('collect:monitor-keterlambatan-analisa')
        //     ->dailyAt('23:00')
        //     ->timezone('Asia/Jakarta')
        //     ->withoutOverlapping();
        $schedule->command('employee-adjustment:apply-scheduled')
            ->dailyAt('07:00')
            ->timezone('Asia/Jakarta')
            ->withoutOverlapping(30);
        $schedule->command('recruitment:auto-approve-candidate-offering')
            ->dailyAt('23:30')
            ->timezone('Asia/Jakarta')
            ->withoutOverlapping(30);
        $schedule->command('printers:sync-status')
            ->everyFiveMinutes()
            ->timezone('Asia/Jakarta')
            ->between('7:00', '21:00')
            ->days([Schedule::MONDAY, Schedule::TUESDAY, Schedule::WEDNESDAY, Schedule::THURSDAY, Schedule::FRIDAY, Schedule::SATURDAY])
            ->withoutOverlapping(8);
        // $schedule->command('customers:deactivate-trial')
        //     ->dailyAt('23:30')
        //     ->timezone('Asia/Jakarta')
        //     ->withoutOverlapping(15);
        // $schedule->command('qsd:monitor-revenue')
        //     ->everyFiveMinutes()
        //     ->timezone('Asia/Jakarta')
        //     ->withoutOverlapping(10);
        // $schedule->command('qsd:monitor-forecast')
        //     ->everyFiveMinutes()
        //     ->timezone('Asia/Jakarta')
        //     ->withoutOverlapping(10);
        // Tanggal 15 periode SPV masih dianggap berjalan oleh resolver manual.
        // Kedua jadwal memakai kunci bulan sebelumnya, termasuk saat pergantian tahun.
        $period = AbsensiPeriodeService::resolveTargetBulanYmStaff();
        foreach (['STAFF' => [1, '10:00'], 'SUPERVISOR' => [15, '23:59']] as $grade => [$day, $time]) {
            $attendance = $schedule->command("absensi:generate-monthly --grade=$grade --bulan=$period")
                ->monthlyOn($day, $time)
                ->timezone('Asia/Jakarta')
                ->withoutOverlapping(180);

            if (env('PAYROLL_HEADER_AUTO_GENERATE', false)) {
                $attendance->onSuccess(function () use ($period, $grade) {
                    if ($this->call('payroll:generate-headers', ['--period' => $period, '--grade' => $grade]) !== 0) {
                        throw new \RuntimeException("Generate payroll header $grade periode $period gagal.");
                    }
                });
            }
        }

        // Reminder absensi Greatday — aktifkan setelah ops tim infra (bukan bagian dev feature).
        // $schedule->command('greatday:attendance-reminder-send')
        //     ->dailyAt('09:00')
        //     ->timezone('Asia/Jakarta')
        //     ->withoutOverlapping(45);
        // $schedule->command('greatday:attendance-reminder-send')
        //     ->dailyAt('21:00')
        //     ->timezone('Asia/Jakarta')
        //     ->withoutOverlapping(45);
    }

    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
