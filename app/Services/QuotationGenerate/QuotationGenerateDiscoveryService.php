<?php

namespace App\Services\QuotationGenerate;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class QuotationGenerateDiscoveryService
{
    private const KONSULTAN_EMPTY = '(rq.konsultan IS NULL OR rq.konsultan = \'\')';

    public function countQuotationCandidates(Carbon $since): int
    {
        $sql = $this->quotationRankedSubquerySql();

        return (int) DB::selectOne(
            "SELECT COUNT(*) AS aggregate FROM ({$sql}) AS ranked WHERE rn = 1",
            [$since->toDateTimeString()]
        )->aggregate;
    }

    public function countOrderCandidates(Carbon $since): int
    {
        $sql = $this->orderRankedSubquerySql();

        return (int) DB::selectOne(
            "SELECT COUNT(*) AS aggregate FROM ({$sql}) AS ranked WHERE rn = 1",
            [$since->toDateTimeString()]
        )->aggregate;
    }

    /**
     * @return Collection<int, object{
     *   customer_id: string,
     *   customer_name: string,
     *   customer_type: string,
     *   reference_order_id: int|null,
     *   reference_order_no: string|null,
     *   order_created_at: string|null,
     *   reference_quotation_id: int,
     *   reference_quotation_no: string,
     *   quotation_created_at: string,
     *   status: string
     * }>
     */
    public function fetchEligibleNew(Carbon $since, ?int $limit = null): Collection
    {
        $ranked = $this->quotationRankedSubquerySql();
        $limitSql = $limit !== null && $limit > 0 ? ' LIMIT '.(int) $limit : '';

        $rows = DB::select(
            <<<SQL
SELECT
    r.customer_id,
    mp.nama_pelanggan AS customer_name,
    'NEW' AS customer_type,
    NULL AS reference_order_id,
    NULL AS reference_order_no,
    NULL AS order_created_at,
    r.quotation_id AS reference_quotation_id,
    r.quotation_no AS reference_quotation_no,
    r.quotation_created_at,
    'ELIGIBLE' AS status
FROM ({$ranked}) AS r
INNER JOIN master_pelanggan mp
    ON mp.id_pelanggan = r.customer_id
    AND mp.is_active = 1
WHERE r.rn = 1
  AND (r.kode_promo IS NULL OR TRIM(r.kode_promo) = '')
  AND NOT EXISTS (
      SELECT 1
      FROM order_header oh
      WHERE oh.id_pelanggan = r.customer_id
        AND oh.is_active = 1
  )
{$this->newAutoDuplicateGuardSql()}
ORDER BY r.quotation_created_at DESC, r.customer_id
{$limitSql}
SQL,
            $this->newEligibleBindings($since)
        );

        return collect($rows);
    }

    /**
     * QT nonkontrak aktif (termasuk promo dan konsultan) atau order aktif
     * menggugurkan PT selama periode pemeriksaan.
     *
     * @return Collection<int, object>
     */
    public function fetchEligibleWithoutActivity(
        Carbon $since,
        Carbon $through,
        ?int $limit = null,
        ?string $customerId = null
    ): Collection {
        [$sql, $bindings] = $this->autoQtSelection($since, $through, $customerId);
        $limitSql = $limit !== null && $limit > 0 ? ' LIMIT ' . (int) $limit : '';

        return collect(DB::select(
            "SELECT customer_id, customer_name, 'NO_ACTIVITY' AS customer_type,
                    NULL AS reference_order_id, NULL AS reference_order_no, NULL AS order_created_at,
                    reference_quotation_id, reference_quotation_no, quotation_created_at, status
             FROM ({$sql}) candidates
             WHERE status = 'ELIGIBLE'
             ORDER BY quotation_created_at DESC, customer_id {$limitSql}",
            $bindings
        ));
    }

    public function previewAutoQt(Carbon $since, Carbon $through, ?string $customerId): iterable
    {
        [$sql, $bindings] = $this->autoQtSelection($since, $through, $customerId);

        return DB::cursor(
            "SELECT status, CASE WHEN status = 'ELIGIBLE' THEN email_pic_order END AS email_pic_order
             FROM ({$sql}) candidates
             ORDER BY quotation_created_at DESC, customer_id",
            $bindings
        );
    }

    public function autoQtOrderCustomers(Carbon $since, Carbon $through): \Illuminate\Database\Query\Builder
    {
        return DB::table('order_header as oh')
            ->distinct()->select('oh.id_pelanggan')
            ->where('oh.is_active', 1)
            ->whereBetween(DB::raw($this->documentDateSql('oh', 'tanggal_order')), [
                $since->toDateString(), $through->toDateString(),
            ]);
    }

    /** Satu baris per ID pelanggan aktif. Urutan alasan skip mencegah hitung ganda. */
    private function autoQtSelection(Carbon $since, Carbon $through, ?string $customerId): array
    {
        if ($through->lt($since)) {
            throw new \InvalidArgumentException('Tanggal akhir pemeriksaan mendahului tanggal awal.');
        }

        $ranked = $this->quotationBeforePeriodSql($customerId !== null);
        $from = $since->toDateString();
        $to = $through->toDateString();
        $createdBy = (string) config('quotation_auto.generate.created_by', 'Quotation Auto Generate');
        $marker = (string) config('quotation_auto.generate.kode_promo_marker', 'AUTO');
        $customer = $customerId === null ? [] : [$customerId];
        $filterPt = $customerId === null ? '' : 'AND id_pelanggan = ?';
        $filterQt = $customerId === null ? '' : 'AND pelanggan_ID = ?';
        $orders = $this->autoQtOrderCustomers($since, $through);
        if ($customerId !== null) {
            $orders->where('oh.id_pelanggan', $customerId);
        }

        $sql = <<<SQL
SELECT mp.id_pelanggan AS customer_id, mp.nama_pelanggan AS customer_name,
       rq.id AS reference_quotation_id, rq.no_document AS reference_quotation_no,
       rq.created_at AS quotation_created_at, rq.email_pic_order,
       CASE
           WHEN qt.customer_id IS NOT NULL AND ord.id_pelanggan IS NOT NULL THEN 'BOTH'
           WHEN qt.customer_id IS NOT NULL THEN 'QUOTATION'
           WHEN ord.id_pelanggan IS NOT NULL THEN 'ORDER'
           WHEN rq.id IS NULL THEN 'NO_SOURCE'
           WHEN TRIM(rq.kode_promo) <> '' OR rq.created_by = ? OR prev.last_auto >= rq.created_at THEN 'EXCLUDED_SOURCE'
           WHEN {$this->sourceRequireDataPendukungSql('rq')} THEN 'ELIGIBLE'
           ELSE 'INVALID_SAMPLING'
       END AS status
FROM (
    SELECT id_pelanggan, MAX(nama_pelanggan) AS nama_pelanggan
    FROM master_pelanggan
    WHERE is_active = 1 AND id_pelanggan IS NOT NULL AND id_pelanggan <> '' {$filterPt}
    GROUP BY id_pelanggan
) mp
LEFT JOIN ({$ranked}) r ON r.customer_id = mp.id_pelanggan AND r.rn = 1
LEFT JOIN request_quotation rq ON rq.id = r.quotation_id
LEFT JOIN (
    SELECT DISTINCT pelanggan_ID AS customer_id FROM request_quotation q
    WHERE is_active = 1 AND {$this->documentDateSql('q', 'tanggal_penawaran')} BETWEEN ? AND ? {$filterQt}
) qt ON qt.customer_id = mp.id_pelanggan
LEFT JOIN ({$orders->toSql()}) ord ON ord.id_pelanggan = mp.id_pelanggan
LEFT JOIN (
    SELECT pelanggan_ID AS customer_id, MAX(created_at) AS last_auto
    FROM request_quotation
    WHERE is_active = 1 AND kode_promo = ? AND created_by = ? {$filterQt}
    GROUP BY pelanggan_ID
) prev ON prev.customer_id = mp.id_pelanggan
SQL;

        return [$sql, array_merge(
            [$createdBy], $customer,
            [$from], $customer,
            [$from, $to], $customer,
            $orders->getBindings(),
            [$marker, $createdBy], $customer
        )];
    }

    public function fetchEligibleExisting(Carbon $since, ?int $limit = null): Collection
    {
        $ranked = $this->orderRankedSubquerySql();
        $limitSql = $limit !== null && $limit > 0 ? ' LIMIT '.(int) $limit : '';

        $rows = DB::select(
            <<<SQL
SELECT
    r.customer_id,
    mp.nama_pelanggan AS customer_name,
    'EXISTING' AS customer_type,
    r.order_id AS reference_order_id,
    r.order_no AS reference_order_no,
    r.order_created_at,
    rq.id AS reference_quotation_id,
    rq.no_document AS reference_quotation_no,
    rq.created_at AS quotation_created_at,
    'ELIGIBLE' AS status
FROM ({$ranked}) AS r
INNER JOIN request_quotation rq
    ON rq.no_document = r.order_quotation_doc
    AND rq.is_active = 1
    AND (rq.konsultan IS NULL OR rq.konsultan = '')
INNER JOIN master_pelanggan mp
    ON mp.id_pelanggan = r.customer_id
    AND mp.is_active = 1
WHERE r.rn = 1
  AND (rq.kode_promo IS NULL OR TRIM(rq.kode_promo) = '')
{$this->existingAutoDuplicateGuardSql()}
ORDER BY r.order_created_at DESC, r.customer_id
{$limitSql}
SQL,
            $this->existingEligibleBindings($since)
        );

        return collect($rows);
    }

    public function countEligibleNew(Carbon $since): int
    {
        $ranked = $this->quotationRankedSubquerySql();

        return (int) DB::selectOne(
            <<<SQL
SELECT COUNT(*) AS aggregate
FROM ({$ranked}) AS r
INNER JOIN master_pelanggan mp
    ON mp.id_pelanggan = r.customer_id
    AND mp.is_active = 1
WHERE r.rn = 1
  AND (r.kode_promo IS NULL OR TRIM(r.kode_promo) = '')
  AND NOT EXISTS (
      SELECT 1 FROM order_header oh
      WHERE oh.id_pelanggan = r.customer_id
        AND oh.is_active = 1
  )
{$this->newAutoDuplicateGuardSql()}
SQL,
            $this->newEligibleBindings($since)
        )->aggregate;
    }

    public function countEligibleExisting(Carbon $since): int
    {
        $ranked = $this->orderRankedSubquerySql();

        return (int) DB::selectOne(
            <<<SQL
SELECT COUNT(*) AS aggregate
FROM ({$ranked}) AS r
INNER JOIN request_quotation rq
    ON rq.no_document = r.order_quotation_doc
    AND rq.is_active = 1
    AND (rq.konsultan IS NULL OR rq.konsultan = '')
INNER JOIN master_pelanggan mp
    ON mp.id_pelanggan = r.customer_id
    AND mp.is_active = 1
WHERE r.rn = 1
  AND (rq.kode_promo IS NULL OR TRIM(rq.kode_promo) = '')
{$this->existingAutoDuplicateGuardSql()}
SQL,
            $this->existingEligibleBindings($since)
        )->aggregate;
    }

    /**
     * @return array<int, object>
     */
    public function explainNewDiscovery(Carbon $since): array
    {
        $ranked = $this->quotationRankedSubquerySql();

        return DB::select(
            "EXPLAIN SELECT r.customer_id FROM ({$ranked}) AS r
             INNER JOIN master_pelanggan mp ON mp.id_pelanggan = r.customer_id AND mp.is_active = 1
             WHERE r.rn = 1
               AND (r.kode_promo IS NULL OR TRIM(r.kode_promo) = '')
               AND NOT EXISTS (
                   SELECT 1 FROM order_header oh
                   WHERE oh.id_pelanggan = r.customer_id AND oh.is_active = 1
               )
               {$this->newAutoDuplicateGuardSql()}",
            $this->newEligibleBindings($since)
        );
    }

    /**
     * @return array<int, object>
     */
    public function explainExistingDiscovery(Carbon $since): array
    {
        $ranked = $this->orderRankedSubquerySql();

        return DB::select(
            "EXPLAIN SELECT r.customer_id FROM ({$ranked}) AS r
             INNER JOIN request_quotation rq ON rq.no_document = r.order_quotation_doc AND rq.is_active = 1
               AND (rq.konsultan IS NULL OR rq.konsultan = '')
             INNER JOIN master_pelanggan mp ON mp.id_pelanggan = r.customer_id AND mp.is_active = 1
             WHERE r.rn = 1
               AND (rq.kode_promo IS NULL OR TRIM(rq.kode_promo) = '')
               {$this->existingAutoDuplicateGuardSql()}",
            $this->existingEligibleBindings($since)
        );
    }

    /**
     * NEW: QT referensi bukan hasil copy pipeline; belum ada QT AUTO sejak QT terbaru ini.
     */
    private function newAutoDuplicateGuardSql(): string
    {
        return <<<'SQL'

  AND NOT EXISTS (
      SELECT 1
      FROM request_quotation rq_src
      WHERE rq_src.id = r.quotation_id
        AND rq_src.created_by = ?
  )
  AND NOT EXISTS (
      SELECT 1
      FROM request_quotation rq_auto
      WHERE rq_auto.pelanggan_ID = r.customer_id
        AND rq_auto.is_active = 1
        AND rq_auto.kode_promo = ?
        AND rq_auto.created_by = ?
        AND rq_auto.created_at >= r.quotation_created_at
  )
SQL;
    }

    /**
     * @return array<int, string>
     */
    private function newEligibleBindings(Carbon $since): array
    {
        $createdBy = (string) config('quotation_auto.generate.created_by', 'Quotation Auto Generate');
        $marker = (string) config('quotation_auto.generate.kode_promo_marker', 'AUTO');

        return [
            $since->toDateTimeString(),
            $createdBy,
            $marker,
            $createdBy,
        ];
    }

    /**
     * EXISTING: sudah pernah auto-generate untuk siklus order terbaru (QT AUTO sejak order_created_at).
     */
    private function existingAutoDuplicateGuardSql(): string
    {
        return <<<'SQL'

  AND NOT EXISTS (
      SELECT 1
      FROM request_quotation rq_auto
      WHERE rq_auto.pelanggan_ID = r.customer_id
        AND rq_auto.is_active = 1
        AND rq_auto.kode_promo = ?
        AND rq_auto.created_by = ?
        AND rq_auto.created_at >= r.order_created_at
  )
SQL;
    }

    /**
     * @return array<int, string>
     */
    private function existingEligibleBindings(Carbon $since): array
    {
        return [
            $since->toDateTimeString(),
            (string) config('quotation_auto.generate.kode_promo_marker', 'AUTO'),
            (string) config('quotation_auto.generate.created_by', 'Quotation Auto Generate'),
        ];
    }

    private function sourceSkipKodePromoSql(string $alias): string
    {
        $markers = array_values(array_filter(array_map('strval', (array) config('quotation_auto.generate.source_skip_kode_promo', []))));
        $prefixes = array_values(array_filter(array_map('strval', (array) config('quotation_auto.generate.source_skip_kode_promo_prefix', []))));
        if ($markers === [] && $prefixes === []) {
            return '';
        }

        $skipParts = [];
        if ($markers !== []) {
            $escaped = implode(',', array_map(function ($marker) {
                return "'" . str_replace("'", "''", $marker) . "'";
            }, $markers));
            $skipParts[] = "{$alias}.kode_promo NOT IN ({$escaped})";
        }
        foreach ($prefixes as $prefix) {
            $like = str_replace(['!', '%', '_', "'"], ['!!', '!%', '!_', "''"], $prefix) . '%';
            $skipParts[] = "{$alias}.kode_promo NOT LIKE '{$like}' ESCAPE '!'";
        }

        $skipSql = implode(' AND ', $skipParts);

        return "AND ({$alias}.kode_promo IS NULL OR TRIM({$alias}.kode_promo) = '' OR ({$skipSql}))";
    }

    /**
     * QT terakhir kosong / {} / [] dilewati. Tidak mundur ke QT sebelumnya.
     */
    private function sourceRequireDataPendukungSql(string $alias): string
    {
        if (!config('quotation_auto.generate.require_source_data_pendukung')) {
            return '1 = 1';
        }

        return <<<SQL
CASE WHEN JSON_VALID({$alias}.data_pendukung_sampling)
     THEN UPPER(JSON_TYPE({$alias}.data_pendukung_sampling)) IN ('ARRAY', 'OBJECT')
          AND JSON_LENGTH({$alias}.data_pendukung_sampling) > 0
     ELSE 0 END
SQL;
    }

    private function quotationRankedSubquerySql(): string
    {
        return $this->quotationLatestSubquerySql(true);
    }

    private function quotationBeforePeriodSql(bool $filterCustomer): string
    {
        $konsultan = self::KONSULTAN_EMPTY;
        $skipSql = $this->sourceSkipKodePromoSql('rq');
        $sourceDateSql = $this->documentDateSql('rq', 'tanggal_penawaran');
        $customerSql = $filterCustomer ? 'AND rq.pelanggan_ID = ?' : '';

        return <<<SQL
SELECT
    rq.pelanggan_ID AS customer_id,
    rq.id AS quotation_id,
    ROW_NUMBER() OVER (
        PARTITION BY rq.pelanggan_ID
        ORDER BY {$sourceDateSql} DESC, rq.id DESC
    ) AS rn
FROM request_quotation rq
WHERE rq.is_active = 1
  AND rq.pelanggan_ID IS NOT NULL
  AND rq.pelanggan_ID != ''
  AND {$konsultan}
  {$skipSql}
  AND {$sourceDateSql} < ?
  {$customerSql}
SQL;
    }

    private function documentDateSql(string $alias, string $column): string
    {
        // MySQL strict menolak perbandingan langsung kolom DATE dengan string kosong.
        $date = "SUBSTR({$alias}.{$column}, 1, 10)";
        return "DATE(COALESCE(NULLIF(NULLIF({$date}, ''), '0000-00-00'), {$alias}.created_at))";
    }

    private function quotationLatestSubquerySql(bool $requireSince = false): string
    {
        $konsultan = self::KONSULTAN_EMPTY;
        $skipSql = $this->sourceSkipKodePromoSql('rq');
        $sinceSql = $requireSince ? 'AND rq.created_at >= ?' : '';

        return <<<SQL
SELECT
    rq.pelanggan_ID AS customer_id,
    rq.id AS quotation_id,
    rq.no_document AS quotation_no,
    rq.created_at AS quotation_created_at,
    rq.kode_promo AS kode_promo,
    rq.data_pendukung_sampling AS data_pendukung_sampling,
    ROW_NUMBER() OVER (
        PARTITION BY rq.pelanggan_ID
        ORDER BY rq.created_at DESC, rq.id DESC
    ) AS rn
FROM request_quotation rq
WHERE rq.is_active = 1
  AND rq.pelanggan_ID IS NOT NULL
  AND rq.pelanggan_ID != ''
  AND {$konsultan}
  {$skipSql}
  {$sinceSql}
SQL;
    }

    private function orderRankedSubquerySql(): string
    {
        return <<<'SQL'
SELECT
    oh.id_pelanggan AS customer_id,
    oh.id AS order_id,
    oh.no_order AS order_no,
    oh.no_document AS order_quotation_doc,
    oh.created_at AS order_created_at,
    ROW_NUMBER() OVER (
        PARTITION BY oh.id_pelanggan
        ORDER BY oh.created_at DESC, oh.id DESC
    ) AS rn
FROM order_header oh
WHERE oh.created_at >= ?
  AND oh.is_active = 1
  AND oh.id_pelanggan IS NOT NULL
  AND oh.id_pelanggan != ''
  AND oh.no_document IS NOT NULL
  AND oh.no_document != ''
SQL;
    }
}
