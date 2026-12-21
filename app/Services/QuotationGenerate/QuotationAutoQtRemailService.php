<?php

namespace App\Services\QuotationGenerate;

use App\Models\QuotationNonKontrak;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class QuotationAutoQtRemailService
{
    public const PROMO_CODE = 'Auto_November_2026';
    public const DEFAULT_TEST_LIMIT = 2;
    private const EMAILED_BY = 'Auto QT Re-email November 2026';

    private $email;

    public function __construct(QuotationGenerateEmailService $email)
    {
        $this->email = $email;
    }

    public function run(
        int $promoId,
        bool $execute = false,
        ?string $customer = null,
        ?int $limit = null,
        ?callable $output = null,
        ?string $testEmail = null
    ): array {
        if ($testEmail !== null) {
            if ($execute || !filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException('Gunakan satu alamat tes yang valid tanpa --execute.');
            }
            $limit = $limit ?? self::DEFAULT_TEST_LIMIT;
        }
        $dryRun = !$execute && $testEmail === null;
        if (!in_array($promoId, [72, 74], true) || strcasecmp(
            (string) DB::table('promo_pengujian')->where('id', $promoId)->value('kode_promo'),
            self::PROMO_CODE
        ) !== 0) {
            throw new \InvalidArgumentException('ID promo tidak sesuai dengan ' . self::PROMO_CODE . ' di database ini.');
        }
        if ($execute && config('quotation_auto.generate.email_test_mode')) {
            throw new \InvalidArgumentException('Mode email tes aktif. Gunakan --dry-run agar QT pelanggan tidak ditandai terkirim.');
        }
        if ($limit !== null && $limit < 1) {
            throw new \InvalidArgumentException('Limit minimal 1.');
        }

        $base = QuotationNonKontrak::query()
            ->where('request_quotation.is_active', 1)
            ->where('request_quotation.promo_id', $promoId)
            ->whereRaw('UPPER(request_quotation.kode_promo) = ?', [strtoupper(self::PROMO_CODE)]);
        if ($customer !== null) {
            $base->where('request_quotation.pelanggan_ID', $customer);
        }

        $stats = [
            'followed' => (clone $base)->whereNotNull('status_quotation')->count(),
            'pending' => 0, 'ordered' => 0, 'already_sent' => 0, 'blocked' => 0,
            'missing_documents' => 0, 'never_sent' => 0, 'invalid_contact' => 0,
            'ready' => 0, 'selected' => 0, 'changed' => 0, 'sent' => 0, 'failed' => 0,
        ];
        $base->whereNull('request_quotation.status_quotation');
        $today = Carbon::today(config('quotation_auto.timezone'));
        $candidates = $this->withOrderAndLink(clone $base, $today)
            ->addSelect([
                'request_quotation.id', 'request_quotation.no_document', 'request_quotation.pelanggan_ID',
                'request_quotation.expired', 'request_quotation.emailed_by', 'request_quotation.is_emailed',
                'request_quotation.is_approved', 'request_quotation.is_rejected', 'request_quotation.flag_status',
                'request_quotation.filename', 'request_quotation.email_pic_order', 'request_quotation.sales_id',
            ])->orderBy('request_quotation.id')->toBase();
        // Tutup cursor sebelum pengiriman menggunakan koneksi yang sama.
        $rows = $dryRun ? $candidates->cursor() : $candidates->get();

        $pause = max(0, (int) config('quotation_auto.generate.email_item_pause_seconds', 1));
        foreach ($rows as $row) {
            $stats['pending']++;
            $reason = $this->skipReason($row);
            if ($reason !== null) {
                $stats[$reason]++;
                if ($output) {
                    $output($row->no_document, $reason, null);
                }
                continue;
            }
            $stats['ready']++;
            if ($limit !== null && $stats['selected'] >= $limit) {
                continue;
            }
            $stats['selected']++;
            if ($dryRun) {
                if ($output) {
                    $output($row->no_document, 'ready', $this->newExpiry($row, $today));
                }
                continue;
            }
            if ($stats['selected'] > 1 && $pause > 0) {
                sleep($pause);
            }
            try {
                if ($testEmail !== null) {
                    $expiry = null;
                    $quotation = $this->recheck(clone $base, $row, Carbon::today(config('quotation_auto.timezone')), false);
                    if ($quotation) {
                        $this->email->sendTestNonKontrakPenawaran($quotation, $testEmail);
                    }
                    $result = $quotation ? 'sent' : 'changed';
                } else {
                    $expiry = $this->sendOne(clone $base, $row);
                    $result = $expiry === null ? 'changed' : 'sent';
                }
            } catch (\Throwable $error) {
                $result = 'failed';
                $expiry = null;
                // Jangan mencetak alamat PIC, token atau kredensial SMTP.
                app('log')->error('Re-email Auto QT gagal', [
                    'quotation_id' => $row->id, 'exception' => get_class($error), 'code' => $error->getCode(),
                ]);
            }
            $stats[$result]++;
            if ($output) {
                $output($row->no_document, $result, $expiry);
            }
        }

        return $stats;
    }

    private function withOrderAndLink(Builder $query, Carbon $today, ?object $row = null): Builder
    {
        $since = Carbon::parse(config('quotation_auto.campaigns.auto_qt.inactivity_since'), $today->timezone);
        $orders = (new QuotationGenerateDiscoveryService())->autoQtOrderCustomers($since, $today);
        $documents = DB::table('order_header')->select('no_document')->distinct()->where('is_active', 1);
        // Redirect portal selalu memakai link quotation nonkontrak terakhir.
        $links = DB::table('generate_link_quotation')
            ->selectRaw('id_quotation, MAX(id) AS link_id')
            ->where('quotation_status', 'non_kontrak')->where('type', 'quotation')
            ->groupBy('id_quotation');
        if ($row !== null) {
            $orders->where('oh.id_pelanggan', $row->pelanggan_ID);
            $documents->where('no_document', $row->no_document);
            $links->where('id_quotation', $row->id);
        }

        return $query
            ->leftJoinSub($orders, 'o', 'o.id_pelanggan', '=', 'request_quotation.pelanggan_ID')
            ->leftJoinSub($documents, 'd', 'd.no_document', '=', 'request_quotation.no_document')
            ->leftJoinSub($links, 'latest', 'latest.id_quotation', '=', 'request_quotation.id')
            ->leftJoin('generate_link_quotation as link', function ($join) {
                $join->on('link.id', '=', 'latest.link_id')
                    ->on('link.id', '=', 'request_quotation.id_token');
            })
            ->selectRaw('o.id_pelanggan IS NOT NULL OR d.no_document IS NOT NULL AS has_order')
            ->selectRaw("CASE WHEN TRIM(link.token) <> '' AND link.fileName_pdf = request_quotation.filename
                         THEN link.id END AS link_id, link.expired AS link_expired");
    }

    private function skipReason(object $row): ?string
    {
        if ($row->has_order || $row->flag_status === 'ordered') {
            return 'ordered';
        }
        if ($row->emailed_by === self::EMAILED_BY) {
            return 'already_sent';
        }
        if ((int) $row->is_approved !== 1 || $row->is_rejected || in_array($row->flag_status, ['void', 'rejected', 'reject_sp'], true)
            || empty($row->no_document) || trim((string) $row->pelanggan_ID) === '') {
            return 'blocked';
        }
        $file = (string) $row->filename;
        if (!$row->link_id || !preg_match('~^[^/\\\\]+\.pdf$~iD', $file)
            || !is_file(public_path('quotation/' . $file)) || !is_readable(public_path('quotation/' . $file))) {
            return 'missing_documents';
        }
        if ((int) $row->is_emailed !== 1) {
            return 'never_sent';
        }
        if (empty($row->sales_id) || !QuotationGenerateEmailService::isValidPicEmail($row->email_pic_order)) {
            return 'invalid_contact';
        }

        return null;
    }

    private function newExpiry(object $row, Carbon $today): string
    {
        $start = max($today->toDateString(), (string) $row->expired, (string) $row->link_expired);

        return Carbon::parse($start, $today->timezone)->addDays(30)->toDateString();
    }

    private function recheck(Builder $base, object $row, Carbon $today, bool $lock): ?QuotationNonKontrak
    {
        $query = $this->withOrderAndLink($base, $today, $row)
            ->addSelect('request_quotation.*')
            ->where('request_quotation.id', $row->id)
            ->where('request_quotation.pelanggan_ID', $row->pelanggan_ID)
            ->where('request_quotation.no_document', $row->no_document);
        if ($lock) {
            $query->lockForUpdate();
        }
        $quotation = $query->first();

        return $quotation && $this->skipReason($quotation) === null ? $quotation : null;
    }

    private function sendOne(Builder $base, object $row): ?string
    {
        // Satu transaksi per QT. Jangan retry otomatis karena SMTP tidak dapat di-rollback.
        return DB::transaction(function () use ($base, $row) {
            $today = Carbon::today(config('quotation_auto.timezone'));
            $quotation = $this->recheck($base, $row, $today, true);
            if (!$quotation) {
                return null;
            }

            $expiry = $this->newExpiry($quotation, $today);
            $updated = DB::table('generate_link_quotation')
                ->where('id', $quotation->link_id)->where('id_quotation', $quotation->id)
                ->where('quotation_status', 'non_kontrak')->where('type', 'quotation')
                ->update(['expired' => $expiry]);
            if ($updated !== 1) {
                throw new \RuntimeException('Link penawaran gagal diperpanjang.');
            }
            $quotation->expired = $expiry;
            $quotation->emailed_at = Carbon::now(config('quotation_auto.timezone'))->toDateTimeString();
            $quotation->emailed_by = self::EMAILED_BY;
            if (!$quotation->save()) {
                throw new \RuntimeException('Perubahan QT gagal disimpan.');
            }
            $this->email->resendNonKontrakPenawaran($quotation, self::EMAILED_BY);

            return $expiry;
        });
    }
}
