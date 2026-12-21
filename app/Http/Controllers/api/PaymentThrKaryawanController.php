<?php

namespace App\Http\Controllers\api;

use App\Models\ThrHeader;
use App\Services\ThrDisbursementService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

class PaymentThrKaryawanController extends ThrFinanceController
{
    protected const MENU = 'Payment THR Karyawan';

    public function transferThr(Request $request)
    {
        return $this->changeHeader($request, ['update', 'approve'], function (ThrHeader $header) use ($request) {
            if ($header->approved_at) {
                return response()->json(['message' => 'Dokumen THR sudah masuk antrean pembayaran.'], 409);
            }

            $date = $request->input('tanggal_transfer');
            $validator = Validator::make(['date' => $date], ['date' => 'required|date_format:Y-m-d']);
            if ($validator->fails()) {
                return response()->json(['message' => 'Tanggal transfer harus diisi dengan format tanggal yang valid.'], 422);
            }

            if (!$header->details()->where('jumlah_thr', '>', 0)->exists()) {
                return response()->json(['message' => 'Belum ada karyawan dengan nominal THR di atas nol.'], 422);
            }

            if ($header->tgl_transfer !== $date) {
                $header->tgl_transfer = $date;
                $header->exported_at = null;
                $header->save();
            }

            return response()->json(['message' => 'Tanggal transfer THR berhasil diatur.']);
        });
    }

    public function rejectThr(Request $request)
    {
        return $this->changeHeader($request, ['reject'], function (ThrHeader $header) {
            if ($header->approved_at) {
                return response()->json(['message' => 'Dokumen THR sudah masuk antrean pembayaran.'], 409);
            }

            $header->tgl_transfer = null;
            $header->exported_at = null;
            $header->returned_at = Carbon::now();
            $header->updated_at = Carbon::now();
            $header->updated_by = $this->karyawan;
            $header->save();

            return response()->json(['message' => 'Dokumen THR dikembalikan ke HRD untuk koreksi.']);
        });
    }

    public function exportBank(Request $request)
    {
        return $this->changeHeader($request, ['approve', 'export'], function (ThrHeader $header) use ($request) {
            if ($header->approved_at) {
                return response()->json(['message' => 'Dokumen THR sudah masuk antrean pembayaran.'], 409);
            }

            $bank = $request->input('bank');
            if (!in_array($bank, ['btpn', 'mybank'], true) || !$header->tgl_transfer) {
                return response()->json(['message' => 'Atur tanggal transfer dan pilih format bank.'], 422);
            }

            if ($bank === 'mybank' && (!config('thr.mybank_company_id') || !config('thr.mybank_debit_account'))) {
                return response()->json(['message' => 'Konfigurasi rekening sumber MyBank untuk THR belum lengkap.'], 422);
            }

            $details = $header->details()->where('jumlah_thr', '>', 0)->orderBy('nik_karyawan')->get();
            if ($details->isEmpty()) {
                return response()->json(['message' => 'Belum ada karyawan dengan nominal THR di atas nol.'], 422);
            }

            foreach ($details as $detail) {
                if (!preg_match('/^\d+$/', (string) $detail->no_rekening) || trim((string) $detail->nama_karyawan) === '') {
                    return response()->json(['message' => 'Lengkapi rekening dan nama penerima untuk NIK ' . $detail->nik_karyawan . '.'], 422);
                }
            }

            $csv = $this->buildBankCsv($header, $details, $bank);
            $header->exported_at = Carbon::now();
            $header->save();

            $file = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $header->no_document) . '-' . $bank . '.csv';
            return response($csv, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="' . $file . '"',
                'Cache-Control' => 'no-store',
            ]);
        });
    }

    public function approveThr(Request $request)
    {
        $approval = $this->changeHeader($request, ['approve'], function (ThrHeader $header) {
            if (!$header->tgl_transfer || !$header->exported_at) {
                return response()->json(['message' => 'Atur tanggal transfer dan ekspor file bank terlebih dahulu.'], 422);
            }

            if (!config('thr.worker_token') || !config('payroll_disbursement.enabled')) {
                return response()->json(['message' => 'Worker disbursement THR belum dikonfigurasi.'], 503);
            }

            if (!$header->approved_at) {
                $header->approved_at = Carbon::now();
                $header->approved_by = $this->karyawan;
                $header->save();
            }

            return (int) $header->id;
        });

        if (!is_int($approval)) {
            return $approval;
        }

        if (!app(ThrDisbursementService::class)->dispatch($approval)) {
            return response()->json(['message' => 'Approval tersimpan. Worker belum menerima permintaan. Gunakan Proses Ulang.'], 503);
        }

        return response()->json(['message' => 'Dokumen THR masuk antrean. Rekap diperbarui setelah worker selesai.']);
    }

    public function completeThrDisbursement(Request $request)
    {
        $expected = (string) config('thr.worker_token');
        if ($expected === '' || !hash_equals($expected, (string) $request->header('token'))) {
            return response()->json(['message' => 'Akses worker THR ditolak.'], 403);
        }

        // Python /lumen/invoke mengembalikan ID lewat field ini untuk setiap target slice.
        $headerId = (int) $request->input('payroll_header_id');
        if ($headerId <= 0) {
            return response()->json(['message' => 'ID dokumen THR wajib diisi.'], 422);
        }

        $result = app(ThrDisbursementService::class)->complete($headerId);
        if ($result === null) {
            return response()->json(['message' => 'Dokumen THR belum disetujui atau tidak aktif.'], 404);
        }

        return response()->json(['message' => 'Disbursement THR selesai diproses.', 'data' => $result]);
    }

    private function buildBankCsv(ThrHeader $header, $details, string $bank): string
    {
        $note = 'THR ' . $header->pilihan . ' ' . $header->tahun;
        $file = fopen('php://temp', 'w+');
        try {
            if ($bank === 'btpn') {
                fputcsv($file, ['No. Rekening Penerima', 'Nama Penerima', 'Nominal Transfer', 'Catatan (Opsional)'], ',', '"', '');
                foreach ($details as $detail) {
                    fputcsv($file, [$detail->no_rekening, $this->csvText($detail->nama_karyawan), $detail->jumlah_thr, $note], ',', '"', '');
                }
            } else {
                $width = Coordinate::columnIndexFromString('LY');
                $write = static function (array $values) use ($file, $width) {
                    $row = array_fill(0, $width, '');
                    foreach ($values as $column => $value) {
                        $row[Coordinate::columnIndexFromString($column) - 1] = $value;
                    }
                    fputcsv($file, $row, ',', '"', '');
                };
                $write(['A' => '00', 'B' => config('thr.mybank_company_id'), 'C' => $note]);
                $date = date('dmY', strtotime($header->tgl_transfer));
                foreach ($details as $detail) {
                    $write([
                        'A' => '01', 'B' => 'IT', 'C' => 'Payroll Within Bii', 'D' => 'ID', 'E' => $date,
                        'H' => $this->csvText($detail->nik_karyawan), 'J' => $note, 'K' => 'IDR',
                        'L' => $detail->jumlah_thr, 'M' => 'Y', 'N' => 'IDR',
                        'O' => config('thr.mybank_debit_account'), 'P' => $detail->no_rekening,
                        'T' => $this->csvText($detail->nama_karyawan), 'AF' => 'ID',
                        'CX' => $note, 'CY' => $note, 'DF' => '01',
                    ]);
                }
                $write(['A' => '99', 'B' => $details->count(), 'C' => $details->sum('jumlah_thr')]);
            }

            rewind($file);
            return str_replace("\n", "\r\n", stream_get_contents($file));
        } finally {
            fclose($file);
        }
    }

    private function csvText(?string $value): string
    {
        $text = preg_replace('/[\r\n]+/', ' ', trim((string) $value));
        return preg_match('/^[=+@-]/', $text) ? "'" . $text : $text;
    }
}
