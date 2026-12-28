<?php

namespace App\Services;

use App\Services\OfferingSalaryEmail;
use App\Services\RecruitmentPictureService;

class GenerateMessageAtsEmail
{
    /**
     * CC HR Management dari env ATS_HR_MANAGEMENT_CC (multi, pisah koma).
     * Dipakai di pemanggilan SendEmail ke kandidat — bukan di class SendEmail.
     *
     * @return array<int, string>
     */
    public static function hrManagementCcEmails(): array
    {
        $raw = trim((string) env('ATS_HR_MANAGEMENT_CC', ''));
        if ($raw === '') {
            return [];
        }

        $out = [];
        foreach (preg_split('/[,;]+/', $raw) as $part) {
            $email = strtolower(trim($part));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $out[] = $email;
        }

        return array_values(array_unique($out));
    }

    /** Portal rekrutmen (PORTALV4): salary-decision, candidate-offering, assessment, dll. */
    private static function recruitmentCandidatePortalBaseUrl(): string
    {
        $portal = rtrim((string) env('PORTALV4', 'https://portal.intilab.com'), '/');
        $absolute = self::normalizeAbsoluteEmailBaseUrl($portal);

        return $absolute !== '' ? $absolute : 'https://portal.intilab.com';
    }

    /**
     * Apps-Approval untuk email persetujuan kandidat (approve/reject/keep) ke Ibu Direktur.
     * Bukan untuk salary-decision (tetap portal).
     */
    private static function directorApprovalEmailBaseUrl(): string
    {
        $approval = rtrim((string) config('approval_app.public_url', ''), '/');
        if ($approval !== '') {
            $absolute = self::normalizeAbsoluteEmailBaseUrl($approval);

            return $absolute !== '' ? $absolute : self::recruitmentCandidatePortalBaseUrl();
        }

        return self::recruitmentCandidatePortalBaseUrl();
    }

    /** Hindari href relatif (mis. ../../apps-approval) di klien email. */
    private static function normalizeAbsoluteEmailBaseUrl(string $base): string
    {
        $base = rtrim(trim($base), '/');
        if ($base === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $base)) {
            return $base;
        }

        $fallback = rtrim((string) env('PORTALV4', 'https://portal.intilab.com'), '/');
        $parts = parse_url(preg_match('#^https?://#i', $fallback) ? $fallback : 'https://portal.intilab.com');
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? 'portal.intilab.com');
        if (!empty($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }

        if (str_starts_with($base, '/')) {
            return $origin . $base;
        }

        if (preg_match('#(^|/)apps-approval/?$#', $base)) {
            return $origin . '/apps-approval';
        }

        $stripped = ltrim(preg_replace('#(\.\./)+#', '', $base), './');

        return $origin . '/' . $stripped;
    }

    /** Label ke kandidat: {grade_master_karyawan} - {divisi_alias}. */
    public static function posisiLabelCandidate($data): string
    {
        if ($data === null) {
            return '-';
        }
        if (method_exists($data, 'loadMissing')) {
            $data->loadMissing(['personnelRequest', 'personalRequest']);
        }
        foreach (['personnelRequest', 'personalRequest'] as $relation) {
            if (!empty($data->{$relation})) {
                $label = self::posisiLabelFromPersonnelRequest($data->{$relation});
                if ($label !== '-') {
                    return $label;
                }
            }
        }
        $prId = $data->personnel_request_id ?? null;
        if ($prId) {
            $pr = \Illuminate\Support\Facades\DB::table('personnel_requests')->where('id', $prId)->first();
            $label = self::posisiLabelFromPersonnelRequest($pr);
            if ($label !== '-') {
                return $label;
            }
        }
        $recruitmentId = $data->id ?? $data->new_recruitment_id ?? null;
        if ($recruitmentId && class_exists(\App\Models\NewRecruitment::class)) {
            $recruitment = \App\Models\NewRecruitment::query()
                ->with(['personnelRequest', 'personalRequest'])
                ->find($recruitmentId);
            if ($recruitment) {
                foreach (['personnelRequest', 'personalRequest'] as $relation) {
                    if (!empty($recruitment->{$relation})) {
                        $label = self::posisiLabelFromPersonnelRequest($recruitment->{$relation});
                        if ($label !== '-') {
                            return $label;
                        }
                    }
                }
                if (!empty($recruitment->personnel_request_id)) {
                    $pr = \Illuminate\Support\Facades\DB::table('personnel_requests')
                        ->where('id', $recruitment->personnel_request_id)
                        ->first();
                    $label = self::posisiLabelFromPersonnelRequest($pr);
                    if ($label !== '-') {
                        return $label;
                    }
                }
            }
        }
        return HrdEmailViewData::getNamaJabatan($data);
    }

    /** Label internal: posisi lamaran asli (master jabatan / posisi_dilamar). */
    public static function posisiLabelInternal($data): string
    {
        return HrdEmailViewData::getNamaJabatan($data);
    }

    private static function posisiLabelFromPersonnelRequest($personnelRequest): string
    {
        if (!$personnelRequest) {
            return '-';
        }
        $grade = trim((string) ($personnelRequest->grade_master_karyawan ?? ''));
        $alias = trim((string) ($personnelRequest->divisi_alias ?? ''));
        if ($grade !== '' && $alias !== '') {
            return $grade . ' - ' . $alias;
        }
        if ($alias !== '') {
            return $alias;
        }
        if ($grade !== '') {
            return $grade;
        }
        return '-';
    }

    private static function directorDecisionButtons($recruitment): object
    {
        $portalUrl = self::directorApprovalEmailBaseUrl();
        $encodedToken = $recruitment->token_approval;

        return (object) [
            'approve' => $portalUrl ? "{$portalUrl}/public/recruitment/decision/{$encodedToken}?decision=approve" : '',
            'reject'  => $portalUrl ? "{$portalUrl}/public/recruitment/decision/{$encodedToken}?decision=reject" : '',
            'keep'    => $portalUrl ? "{$portalUrl}/public/recruitment/decision/{$encodedToken}?decision=keep" : '',
        ];
    }

    public static function buildCandidateOfferingButtons($recruitment, $token = null): object
    {
        $portalUrl = self::recruitmentCandidatePortalBaseUrl();
        $encodedToken = $token ?? $recruitment->token;
        $canNegotiate = !CandidateOfferingDecisionService::hasNegotiatedOnce($recruitment);

        return (object) [
            'approve'    => $portalUrl ? "{$portalUrl}/public/recruitment/candidate-offering/{$encodedToken}?decision=approve" : '',
            'reject'     => $portalUrl ? "{$portalUrl}/public/recruitment/candidate-offering/{$encodedToken}?decision=reject" : '',
            'negotiate'  => ($portalUrl && $canNegotiate)
                ? "{$portalUrl}/public/recruitment/candidate-offering/{$encodedToken}?decision=negotiate"
                : '',
        ];
    }

    private static function candidateOfferingActionButtonsHtml($btn): string
    {
        if (!$btn || (empty($btn->approve) && empty($btn->reject))) {
            return '';
        }

        $approve = htmlspecialchars((string) $btn->approve, ENT_QUOTES, 'UTF-8');
        $reject = htmlspecialchars((string) $btn->reject, ENT_QUOTES, 'UTF-8');
        $negotiate = !empty($btn->negotiate)
            ? "<a href='" . htmlspecialchars((string) $btn->negotiate, ENT_QUOTES, 'UTF-8') . "' style='display:inline-block;background:#0284c7;color:#ffffff;text-decoration:none;font-size:13px;font-weight:700;padding:6px 14px;margin-left:6px;'>Negotiate</a>"
            : '';

        return "
            <p style='margin:22px 0 12px 0;font-size:14px;line-height:1.7;color:#1e293b;'>
                Silakan klik salah satu tombol di bawah ini untuk mengonfirmasi keputusan Anda atas penawaran upah ini :
            </p>
            <div style='text-align:center;margin:8px 0 18px 0;'>
                <a href='{$approve}' style='display:inline-block;background:#16a34a;color:#ffffff;text-decoration:none;font-size:13px;font-weight:700;padding:6px 14px;margin-right:6px;'>Approve</a>
                <a href='{$reject}' style='display:inline-block;background:#dc2626;color:#ffffff;text-decoration:none;font-size:13px;font-weight:700;padding:6px 14px;'>Reject</a>
                {$negotiate}
            </div>";
    }

    private static function formatIndoDate($value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        try {
            return \Carbon\Carbon::parse($value)->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d F Y');
        } catch (\Throwable $e) {
            return '-';
        }
    }

    private static function candidateTestDate($data): string
    {
        $date = $data->tanggal_tes ?? $data->tgl_tes ?? null;

        if (!$date) {
            $recruitmentId = $data->id ?? $data->new_recruitment_id ?? null;
            if ($recruitmentId) {
                try {
                    $date = \Illuminate\Support\Facades\DB::table('assessment_sessions as s')
                        ->join('assessment_attempts as a', 'a.id', '=', 's.assessment_attempt_id')
                        ->where('a.recruitment_id', $recruitmentId)
                        ->whereNotNull('s.started_at')
                        ->orderBy('s.started_at')
                        ->value('s.started_at');
                } catch (\Throwable $e) {
                    $date = null;
                }
            }
        }

        return self::formatIndoDate($date);
    }

    private static function candidateProfileRowsHtml($data): string
    {
        $nama = htmlspecialchars((string) ($data->nama_lengkap ?? $data->nama_kandidat ?? '-'));
        $posisi = htmlspecialchars(self::posisiLabelCandidate($data));
        $tanggalMelamar = htmlspecialchars(self::formatIndoDate($data->created_at ?? null));
        $tanggalTes = htmlspecialchars(self::candidateTestDate($data));
        $rows = [
            'Nama' => $nama,
            'Posisi Dilamar' => $posisi,
            'Tanggal Melamar' => $tanggalMelamar,
            'Tanggal Tes' => $tanggalTes,
        ];

        $html = '';
        foreach ($rows as $label => $value) {
            $html .= "
                <tr>
                    <td style='padding:3px 0;font-size:14px;font-weight:700;color:#0f172a;width:150px;vertical-align:top;'>{$label}</td>
                    <td style='padding:3px 8px;font-size:14px;color:#0f172a;width:16px;vertical-align:top;'>:</td>
                    <td style='padding:3px 0;font-size:14px;color:#0f172a;vertical-align:top;'>{$value}</td>
                </tr>";
        }

        return "<table role='presentation' cellspacing='0' cellpadding='0' style='margin:8px 0 18px 0;'>{$html}</table>";
    }

    private static function candidateLetterCloseHtml(string $extra = ''): string
    {
        return "
            {$extra}
            <p style='margin:22px 0 0 0;font-size:14px;line-height:1.7;color:#0f172a;'>
                Salam,<br>
                <strong>Tim Human Resources Department</strong><br>
                PT Inti Surya Laboratorium
            </p>
            <p style='margin:18px 0 0 0;font-size:11px;line-height:1.6;color:#94a3b8;'>
                Pesan ini dikirimkan secara otomatis melalui sistem resmi milik PT Inti Surya Laboratorium.<br>
                Dokumen ini bersifat strictly confidential dan hanya ditujukan kepada kandidat yang namanya tercantum secara eksplisit sebagai penerima e-mail ini.<br>
                Setiap bentuk pengungkapan, penyebarluasan, penggandaan, dan/atau penyalahgunaan atas dokumen ini oleh pihak yang tidak berwenang menjadi tanggung jawab pribadi kandidat penerima, dan perusahaan dengan ini membebaskan diri dari segala bentuk tanggung jawab atas kebocoran dimaksud.
            </p>";
    }

    private static function candidateNoticeDocument(string $title, string $bodyHtml): string
    {
        $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');

        return "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='utf-8'>
            <meta name='viewport' content='width=device-width, initial-scale=1.0'>
            <title>{$safeTitle}</title>
        </head>
        <body style='margin:0;padding:24px 16px;background:#ffffff;font-family:Arial,Helvetica,sans-serif;color:#1e293b;'>
            <div style='max-width:680px;margin:0 auto;'>
                {$bodyHtml}
                " . self::candidateLetterCloseHtml() . "
            </div>
        </body>
        </html>";
    }

    public static function bodyEmailCandidateOfferingSalary($data, $btn = null, object $letterData = null): string
    {
        if ($data == null) {
            return '';
        }

        if ($btn === null && !empty($data->token)) {
            $btn = self::buildCandidateOfferingButtons($data);
        }

        $letter = $letterData ?? (object) [];
        $actionButtonsHtml = self::candidateOfferingActionButtonsHtml($btn);

        $gajiPokok = self::positiveAmount($letter->gaji_pokok
            ?? optional($data->sallaryOffer)->sallary_offer_hrd
            ?? $data->sallary_offer_hrd
            ?? $data->ekspetasi_gaji
            ?? 0);
        $tunjangan = self::positiveAmount($letter->tunjangan_kerja ?? 0);
        $totalUpah = $gajiPokok + $tunjangan;
        $gajiFormatted = htmlspecialchars(HrdEmailViewData::formatRupiah($gajiPokok));
        $tunjanganFormatted = htmlspecialchars(HrdEmailViewData::formatRupiah($tunjangan));
        $totalFormatted = htmlspecialchars(HrdEmailViewData::formatRupiah($totalUpah));
        $profileRows = self::candidateProfileRowsHtml($data);
        $tunjanganRow = $tunjangan > 0
            ? "<tr>
                    <td style='padding:10px 12px;border-bottom:1px solid #e2e8f0;color:#dc2626;font-weight:700;'>Tunjangan Kerja Tidak Tetap (Gross)</td>
                    <td style='padding:10px 12px;border-bottom:1px solid #e2e8f0;text-align:right;color:#dc2626;font-weight:700;'>{$tunjanganFormatted} / bulan</td>
               </tr>"
            : '';
        $deadlineLabel = htmlspecialchars(
            CandidateOfferingDecisionService::deadlineFrom()->locale('id')->translatedFormat('d F Y') . ' pukul 23.00 WIB'
        );

        $body = "
            <p style='margin:0 0 14px 0;font-size:14px;line-height:1.7;color:#334155;'>
                Terima kasih telah mengikuti tahapan seleksi rekrutmen di <strong>PT Inti Surya Laboratorium</strong>.
            </p>
            <p style='margin:0 0 8px 0;font-size:14px;line-height:1.7;color:#334155;'>
                Berdasarkan lamaran Anda dengan data sebagai berikut :
            </p>
            {$profileRows}
            <p style='margin:0 0 12px 0;font-size:14px;line-height:1.7;color:#334155;'>
                Dengan ini kami menyampaikan penawaran upah awal kepada Anda, dengan rincian sebagai berikut :
            </p>
            <table role='presentation' width='100%' cellspacing='0' cellpadding='0' style='border-collapse:collapse;margin:0 0 18px 0;'>
                <tr>
                    <td colspan='2' style='background:#0f2942;color:#ffffff;font-weight:700;text-align:center;padding:8px 12px;letter-spacing:0.4px;'>RINCIAN PENAWARAN UPAH</td>
                </tr>
                <tr>
                    <td style='padding:10px 12px;border-bottom:1px solid #e2e8f0;font-weight:700;color:#0f172a;'>Gaji Pokok (Gross)</td>
                    <td style='padding:10px 12px;border-bottom:1px solid #e2e8f0;text-align:right;font-weight:700;color:#1d4ed8;'>{$gajiFormatted} / bulan</td>
                </tr>
                {$tunjanganRow}
                <tr>
                    <td style='padding:10px 12px;font-weight:700;color:#0f172a;'>Total Upah (Gross)</td>
                    <td style='padding:10px 12px;text-align:right;font-weight:700;color:#1d4ed8;'>{$totalFormatted} / bulan</td>
                </tr>
            </table>
            {$actionButtonsHtml}
            <div style='border:1px solid #0f172a;text-align:center;font-weight:700;padding:10px 12px;margin:8px 0 16px 0;color:#0f172a;'>
                PENAWARAN UPAH INI BERLAKU SELAMA 2 (DUA) HARI, SAMPAI {$deadlineLabel}
            </div>
            <p style='margin:0 0 6px 0;font-size:14px;font-weight:700;color:#0f172a;'>Catatan :</p>
            <p style='margin:0 0 8px 0;font-size:14px;line-height:1.7;color:#0f172a;font-weight:700;text-decoration:none;'>
                <span style='text-decoration:none;'>1. Penawaran ini merupakan bagian dari </span><u>proses klarifikasi awal tahapan rekrutmen Perusahaan, dan bukan merupakan keputusan final Perusahaan</u> maupun Surat Keputusan Penerimaan Resmi <em style='font-style:italic;'>(Hiring Letter)</em>.
            </p>
            <p style='margin:0;font-size:14px;line-height:1.7;color:#0f172a;font-weight:400;'>
                2. Apabila Anda memerlukan penjelasan lebih lanjut, silakan menghubungi Tim HRD.
            </p>
        ";

        return self::candidateNoticeDocument('Penawaran Upah - PT Inti Surya Laboratorium', $body);
    }

    /**
     * Pemberitahuan ke Finance saat kandidat menyetujui penawaran gaji HRD.
     *
     * @param object $data { nama_kandidat, posisi, no_request, penawaran_gaji, approved_at }
     */
    public static function bodyEmailFinanceCandidateSalaryApproved($data): string
    {
        $namaKandidat = htmlspecialchars($data->nama_kandidat ?? 'Kandidat');
        $posisi = htmlspecialchars($data->posisi ?? self::posisiLabelInternal($data));
        $noRequest = htmlspecialchars($data->no_request ?? '-');
        $penawaranGaji = htmlspecialchars($data->penawaran_gaji ?? '-');
        $approvedAt = htmlspecialchars($data->approved_at ?? '-');
        $greeting = self::internalGreetingHtml('Tim Finance');

        return "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='utf-8'>
            <title>Pemberitahuan Persetujuan Penawaran Gaji Kandidat - PT Inti Surya Laboratorium</title>
        </head>
        <body style='font-family: \"Helvetica Neue\", Helvetica, Arial, sans-serif; background-color: #f8fafc; margin: 0; padding: 30px 0; color: #334155;'>
            <table align='center' border='0' cellpadding='0' cellspacing='0' width='600' style='background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);'>
                " . self::emailHeaderHtml() . "

                <tr>
                    <td style='padding: 0;'>
                        <div style='background-color: #dcfce7; border-left: 4px solid #16a34a; padding: 14px 32px;'>
                            <span style='font-size: 13px; font-weight: 700; color: #15803d; text-transform: uppercase; letter-spacing: 0.5px;'>&#10003; Kandidat Menyetujui Penawaran Gaji</span>
                        </div>
                    </td>
                </tr>

                <tr>
                    <td style='padding: 32px;'>
                        {$greeting}

                        <p style='font-size: 14px; line-height: 1.6; color: #334155;'>
                            Melalui email ini kami informasikan bahwa kandidat berikut telah <strong>menyetujui penawaran gaji</strong> yang sebelumnya ditawarkan oleh HRD melalui surat penawaran gaji.
                        </p>

                        <div style='background-color: #f1f5f9; border-left: 4px solid #2563eb; border-radius: 4px; padding: 18px; margin: 20px 0;'>
                            <div style='font-size: 13px; font-weight: 700; color: #1e293b; margin-bottom: 10px; text-transform: uppercase; letter-spacing: 0.5px;'>
                                Ringkasan Kandidat
                            </div>
                            <table border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size: 14px;'>
                                <tr>
                                    <td style='padding: 4px 0; color: #475569; font-weight: 600; width: 150px;'>Nama Kandidat</td>
                                    <td style='padding: 4px 0; color: #0f172a; font-weight: 700;'>{$namaKandidat}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 4px 0; color: #475569; font-weight: 600;'>Posisi</td>
                                    <td style='padding: 4px 0; color: #0f172a; font-weight: 700;'>{$posisi}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 4px 0; color: #475569; font-weight: 600;'>No. Request</td>
                                    <td style='padding: 4px 0; color: #0f172a; font-weight: 600;'>{$noRequest}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 4px 0; color: #475569; font-weight: 600;'>Penawaran Gaji HRD</td>
                                    <td style='padding: 4px 0; color: #0f172a; font-weight: 700;'>{$penawaranGaji}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 4px 0; color: #475569; font-weight: 600;'>Waktu Persetujuan</td>
                                    <td style='padding: 4px 0; color: #0f172a; font-weight: 600;'>{$approvedAt}</td>
                                </tr>
                            </table>
                        </div>

                        <p style='font-size: 14px; line-height: 1.6; color: #334155; margin-bottom: 0;'>
                            Email ini bersifat pemberitahuan agar Divisi Finance dapat mengetahui bahwa kandidat telah menerima penawaran gaji yang diajukan HRD. Mohon ditindaklanjuti sesuai prosedur rekrutmen yang berlaku.
                        </p>
                    </td>
                </tr>

                " . self::emailFooterHtml() . "
            </table>
        </body>
        </html>
        ";
    }

    /**
     * Email notifikasi ke kandidat saat approve — Hiring Letter.
     *
     * @param object $data Kandidat (NewRecruitment atau object serupa)
     * @param object|null $letterData Payload surat (gaji, tanggal mulai, dll.)
     */
    public static function bodyEmailCandidateHiringLetter($data, object $letterData = null): string
    {
        if ($data == null) {
            return '';
        }

        $letter = $letterData ?? $data;
        $tglMulaiKerja = htmlspecialchars($letter->tanggal_mulai_kerja ?? '-');
        $profileRows = self::candidateProfileRowsHtml($data);

        $body = "
            <p style='margin:0 0 14px 0;font-size:14px;line-height:1.7;color:#334155;'>
                Terima kasih atas kesediaan Anda dalam mengikuti seluruh tahapan seleksi rekrutmen di <strong>PT Inti Surya Laboratorium</strong>.
            </p>
            <p style='margin:0 0 8px 0;font-size:14px;line-height:1.7;color:#334155;'>
                Berdasarkan lamaran Anda dengan data sebagai berikut :
            </p>
            {$profileRows}
            <p style='margin:0 0 14px 0;font-size:14px;line-height:1.7;color:#0f172a;'>
                Dengan ini kami menyampaikan bahwa <strong>Anda <u>DITERIMA</u> untuk bergabung bekerja di PT Inti Surya Laboratorium</strong>, sesuai dengan besaran upah sebagaimana tercantum dalam <em style='font-style:italic;'>Offering Letter</em> elektronik yang telah Anda setujui pada sistem resmi perusahaan, dengan <u><strong>tanggal mulai bekerja</strong></u> :
                <strong>{$tglMulaiKerja}, pukul 08.00 WIB</strong>.
            </p>
            <p style='margin:0 0 14px 0;font-size:14px;line-height:1.7;color:#0f172a;'>
                <strong>E-mail ini merupakan bukti sah penerimaan kerja dan </strong><u><strong>wajib ditunjukkan oleh kandidat kepada Tim HRD</strong></u> pada tanggal dan jam mulai bekerja, sebagaimana tercantum di atas, guna keperluan penandatanganan dokumen penerimaan karyawan.
            </p>
            <p style='margin:0 0 16px 0;font-size:14px;line-height:1.7;color:#334155;'>
                Apabila Anda memerlukan penjelasan lebih lanjut, silakan menghubungi Tim HRD.
            </p>
        ";

        return self::candidateNoticeDocument('Keputusan Penerimaan - PT Inti Surya Laboratorium', $body);
    }

    /**
     * Kirim email Hiring Letter ke kandidat (body ATS, tanpa lampiran).
     *
     * @param \App\Models\NewRecruitment|object $applicant
     */
    public static function sendCandidateHiringLetterEmail($applicant, object $dataObj, string $sender = 'HRD'): bool
    {
        if (empty($applicant->email)) {
            self::sendCandidateHiringLetterWhatsapp($applicant, $dataObj);
            return false;
        }

        $subject = 'Surat Keputusan Penerimaan - PT Inti Surya Laboratorium';
        $bodyEmail = self::bodyEmailCandidateHiringLetter($applicant, $dataObj);

        try {
            SendEmail::where('to', $applicant->email)
                ->where('subject', $subject)
                ->where('body', $bodyEmail)
                ->where('karyawan', $sender)
                ->noReply('PT Inti Surya Laboratorium')
                ->where('cc', self::hrManagementCcEmails())
                ->replyToAtsHrd()
                ->send();

            self::sendCandidateHiringLetterWhatsapp($applicant, $dataObj);

            return true;
        } catch (\Throwable $e) {
            \Log::warning('Candidate hiring letter email failed', [
                'recruitment_id' => $applicant->id ?? null,
                'message'        => $e->getMessage(),
            ]);

            self::sendCandidateHiringLetterWhatsapp($applicant, $dataObj);

            return false;
        }
    }

    /**
     * Kirim email Salary Offering Letter ke kandidat (body ATS + tombol keputusan, tanpa lampiran).
     *
     * @param \App\Models\NewRecruitment|object $applicant
     */
    public static function sendCandidateOfferingSalaryEmail($applicant, object $dataObj, string $sender = 'HRD', $btn = null): bool
    {
        if (empty($applicant->email)) {
            self::sendCandidateOfferingSalaryWhatsapp($applicant, $dataObj);
            return false;
        }

        $subject = 'Penawaran Gaji - PT Inti Surya Laboratorium';
        $btn = $btn ?? self::buildCandidateOfferingButtons($applicant);
        $bodyEmail = self::bodyEmailCandidateOfferingSalary($applicant, $btn, $dataObj);

        try {
            SendEmail::where('to', $applicant->email)
                ->where('subject', $subject)
                ->where('body', $bodyEmail)
                ->where('karyawan', $sender)
                ->noReply('PT Inti Surya Laboratorium')
                ->where('cc', self::hrManagementCcEmails())
                ->replyToAtsHrd()
                ->send();

            self::sendCandidateOfferingSalaryWhatsapp($applicant, $dataObj);

            return true;
        } catch (\Throwable $e) {
            \Log::warning('Candidate salary offering email failed', [
                'recruitment_id' => $applicant->id ?? null,
                'message'        => $e->getMessage(),
            ]);

            self::sendCandidateOfferingSalaryWhatsapp($applicant, $dataObj);

            throw $e;
        }
    }

    public static function sendCandidateOfferingSalaryWhatsapp($applicant, object $dataObj): bool
    {
        $whatsappData = (object) array_merge((array) $dataObj, [
            'nama_lengkap'    => $applicant->nama_lengkap ?? ($dataObj->nama_lengkap ?? 'Kandidat'),
            'email'           => $applicant->email ?? null,
            'jenis_kelamin'   => $applicant->jenis_kelamin ?? ($dataObj->jenis_kelamin ?? null),
            'posisi_di_lamar' => $dataObj->posisi_di_lamar ?? self::posisiLabelCandidate($applicant),
            'nama_jabatan'    => $dataObj->nama_jabatan ?? self::posisiLabelCandidate($applicant),
        ]);

        $message = (new GenerateMessageAtsWhatsapp($whatsappData))->SalaryOfferingLetter();

        return self::sendCandidateWhatsappMessage($applicant, $message, 'salary offering letter');
    }

    public static function sendCandidateHiringLetterWhatsapp($applicant, object $dataObj): bool
    {
        $whatsappData = (object) array_merge((array) $dataObj, [
            'nama_lengkap'    => $applicant->nama_lengkap ?? ($dataObj->nama_lengkap ?? 'Kandidat'),
            'email'           => $applicant->email ?? null,
            'jenis_kelamin'   => $applicant->jenis_kelamin ?? ($dataObj->jenis_kelamin ?? null),
            'posisi_di_lamar' => $dataObj->posisi_di_lamar ?? self::posisiLabelCandidate($applicant),
            'nama_jabatan'    => $dataObj->nama_jabatan ?? self::posisiLabelCandidate($applicant),
        ]);

        $message = (new GenerateMessageAtsWhatsapp($whatsappData))->HiringLetter();

        return self::sendCandidateWhatsappMessage($applicant, $message, 'hiring letter');
    }

    private static function resolveCandidatePhone($applicant): ?string
    {
        if (is_object($applicant) && method_exists($applicant, 'loadMissing')) {
            $applicant->loadMissing('candidateProfile');
        }

        $profile = is_object($applicant) ? ($applicant->candidateProfile ?? null) : null;
        $candidates = [
            is_object($applicant) ? ($applicant->no_telepon ?? null) : null,
            is_object($applicant) ? ($applicant->no_hp ?? null) : null,
            is_object($applicant) ? ($applicant->no_whatsapp ?? null) : null,
            is_object($profile) ? ($profile->no_whatsapp ?? null) : null,
            is_object($profile) ? ($profile->no_telepon ?? null) : null,
        ];

        foreach ($candidates as $phone) {
            $phone = trim((string) $phone);
            if ($phone !== '') {
                return $phone;
            }
        }

        return null;
    }

    private static function sendCandidateWhatsappMessage($applicant, string $message, string $context): bool
    {
        $phone = self::resolveCandidatePhone($applicant);
        if (!$phone) {
            return false;
        }

        try {
            (new SendWhatsapp(trim($phone), $message))->send();
            return true;
        } catch (\Throwable $e) {
            \Log::warning('Candidate WhatsApp failed (' . $context . ')', [
                'recruitment_id' => is_object($applicant) ? ($applicant->id ?? null) : null,
                'phone'          => $phone,
                'message'        => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @param \App\Models\NewRecruitment|object $applicant
     */
    public static function buildOfferingLetterPayload($applicant, array $overrides = []): object
    {
        if (method_exists($applicant, 'loadMissing')) {
            $applicant->loadMissing([
                'sallaryOffer',
                'candidateDataOffer',
                'personalRequest.masterJabatan',
                'personnelRequest.masterJabatan',
            ]);
        }

        $offer = $applicant->sallaryOffer ?? null;
        $cOffer = $applicant->candidateDataOffer ?? null;
        $posisiName = self::posisiLabelCandidate($applicant);

        $resolveAmount = function (string $key, array $fallbacks) use ($overrides) {
            if (array_key_exists($key, $overrides)) {
                return $overrides[$key];
            }

            foreach ($fallbacks as $value) {
                if ($value !== null && $value !== '') {
                    return $value;
                }
            }

            return 0;
        };

        if (array_key_exists('tanggal_mulai_kerja', $overrides)) {
            $tanggalMulaiKerja = $overrides['tanggal_mulai_kerja'];
        } elseif (!empty($cOffer->tanggal_mulai_kerja)) {
            try {
                $tanggalMulaiKerja = \Carbon\Carbon::parse($cOffer->tanggal_mulai_kerja)
                    ->locale('id')
                    ->translatedFormat('d F Y');
            } catch (\Throwable $e) {
                $tanggalMulaiKerja = '-';
            }
        } else {
            $tanggalMulaiKerja = '-';
        }

        return (object) [
            'nama_lengkap'        => $applicant->nama_lengkap,
            'alamat'              => $applicant->alamat_domisili ?: ($applicant->alamat_ktp ?: '-'),
            'no_telepon'          => $applicant->no_telepon ?: ($applicant->no_hp ?: '-'),
            'nama_jabatan'        => $posisiName,
            'posisi_di_lamar'     => $posisiName,
            'gaji_pokok'          => $resolveAmount('gaji_pokok', [
                optional($cOffer)->gaji_pokok,
                optional($offer)->final_sallary,
                optional($offer)->sallary_offer_hrd,
                $applicant->ekspetasi_gaji ?? null,
            ]),
            'tunjangan_kerja'     => $resolveAmount('tunjangan_kerja', [optional($cOffer)->tunjangan_kerja]),
            'potongan_bpjs_kes'   => $resolveAmount('potongan_bpjs_kes', [optional($cOffer)->potongan_bpjs_kes]),
            'potongan_bpjs_tk'    => $resolveAmount('potongan_bpjs_tk', [optional($cOffer)->potongan_bpjs_tk]),
            'pot_pph21'           => $resolveAmount('pot_pph21', [optional($cOffer)->pot_pph21]),
            'pencadangan_upah'    => $resolveAmount('pencadangan_upah', [optional($cOffer)->pencadangan_upah]),
            'tanggal_mulai_kerja' => $tanggalMulaiKerja,
            'hari_kerja'          => $overrides['hari_kerja'] ?? 'Senin s.d Jumat',
            'jenis_kelamin'       => $applicant->jenis_kelamin ?? null,
        ];
    }

    public static function generateSalaryOfferingLetterPdfPath(object $dataObj): ?string
    {
        return self::generateLetterPdfPath($dataObj, 'salary_offer');
    }

    public static function generateHiringLetterPdfPath(object $dataObj): ?string
    {
        return self::generateLetterPdfPath($dataObj, 'hiring');
    }

    /** @deprecated Use generateSalaryOfferingLetterPdfPath or generateHiringLetterPdfPath */
    public static function generateOfferingLetterPdfPath(object $dataObj): ?string
    {
        return self::generateHiringLetterPdfPath($dataObj);
    }

    public static function generateLetterPdfPath(object $dataObj, string $type = 'hiring'): ?string
    {
        $bodyEmail = $type === 'salary_offer'
            ? self::bodyEmailSalaryOfferingLetter($dataObj)
            : self::bodyEmailHiringLetter($dataObj);

        $prefix = $type === 'salary_offer' ? 'Surat_Penawaran_Gaji_' : 'Hiring_Letter_';
        $safeName = preg_replace('/[^A-Za-z0-9_]/', '_', $dataObj->nama_lengkap ?? 'Kandidat');
        $pdfPath = sys_get_temp_dir() . '/' . $prefix . $safeName . '_' . time() . '.pdf';

        try {
            $mpdf = new \Mpdf\Mpdf([
                'mode' => 'utf-8',
                'format' => 'A4',
                'margin_top' => 15,
                'margin_bottom' => 15,
                'margin_left' => 15,
                'margin_right' => 15,
            ]);
            $mpdf->WriteHTML($bodyEmail);
            $mpdf->Output($pdfPath, \Mpdf\Output\Destination::FILE);

            return file_exists($pdfPath) ? $pdfPath : null;
        } catch (\Throwable $e) {
            \Log::warning('Letter PDF generation failed', [
                'type'      => $type,
                'candidate' => $dataObj->nama_lengkap ?? null,
                'message'   => $e->getMessage(),
            ]);

            return null;
        }
    }

    public static function buildSalaryDecisionButtons($recruitment, $token = null): object
    {
        $portalUrl = self::recruitmentCandidatePortalBaseUrl();
        $encodedToken = rawurlencode((string) ($token ?? $recruitment->token_approval ?? ''));

        // Persetujuan penawaran gaji Direktur — halaman di PORTALV4, bukan Apps-Approval.
        return (object) [
            'approve'   => $portalUrl && $encodedToken !== '' ? "{$portalUrl}/public/recruitment/salary-decision/{$encodedToken}?decision=approve" : '',
            'reject'    => $portalUrl && $encodedToken !== '' ? "{$portalUrl}/public/recruitment/salary-decision/{$encodedToken}?decision=reject" : '',
            'negotiate' => '',
        ];
    }

    private static function recruitmentPhotoForEmail($recruitment): string
    {
        $photoUrl = app(RecruitmentPictureService::class)->toPathUrl($recruitment->picture ?? null);

        return $photoUrl ?: '';
    }

    public static function decisionActionTitle(string $flow, string $decision): string
    {
        $decisionLabels = [
            'approve' => 'Berhasil Disetujui',
            'reject' => 'Berhasil Ditolak',
            'keep' => 'Berhasil Ditahan',
            'negotiate' => 'Berhasil Dinegosiasikan',
        ];

        return ($flow === 'salary_decision' ? 'Salary Decision' : 'Final Decision')
            . ' ' . ($decisionLabels[$decision] ?? 'Berhasil Diproses');
    }

    /**
     * Ringkasan hasil action untuk pengambil keputusan. Tidak memuat tombol action lagi.
     */
    public static function bodyEmailDecisionActionConfirmation($recruitment, string $flow, string $decision): string
    {
        $title = self::decisionActionTitle($flow, $decision);
        $subtitle = $flow === 'salary_decision'
            ? 'Pemberitahuan hasil keputusan persetujuan penawaran gaji.'
            : 'Pemberitahuan hasil keputusan persetujuan kandidat.';

        $request = \Illuminate\Support\Facades\DB::table('personnel_requests')
            ->where('id', $recruitment->personnel_request_id ?? null)
            ->first();
        $placement = \Illuminate\Support\Facades\DB::table('master_cabang')
            ->where('id', $request->lokasi_penempatan_cabang ?? null)
            ->value('nama_cabang')
            ?? (($request->lokasi_penempatan_cabang ?? null) == 1 ? 'HEAD OFFICE' : '-');
        $position = \Illuminate\Support\Facades\DB::table('master_jabatan')
            ->where('id', $request->posisi ?? null)
            ->value('nama_jabatan')
            ?? ($request->divisi_alias ?? null)
            ?? $recruitment->posisi_dilamar
            ?? '-';
        $shioElemen = \App\Helpers\ShioElemenHelper::resolve(
            $recruitment->tanggal_lahir ?? null,
            $recruitment->shio ?? null,
            $recruitment->elemen ?? null
        );
        $photoUrl = self::recruitmentPhotoForEmail($recruitment);

        $escape = fn($value) => htmlspecialchars((string) ($value ?? '-'), ENT_QUOTES, 'UTF-8');
        $photo = $photoUrl !== ''
            ? "<img src='" . $escape($photoUrl) . "' alt='Foto kandidat' width='92' height='92' style='display:block; width:92px; height:92px; object-fit:cover; border-radius:12px; border:1px solid #dbeafe;'>"
            : '';

        return "<!DOCTYPE html>
<html><head><meta charset='utf-8'></head>
<body style='margin:0; padding:24px; background:#f4f7ff; font-family:Arial,Helvetica,sans-serif; color:#0f172a;'>
  <table role='presentation' width='640' align='center' cellpadding='0' cellspacing='0' style='max-width:640px; background:#fff; border-radius:16px; overflow:hidden;'>
    <tr><td style='padding:30px 32px; background:linear-gradient(120deg,#2247b9,#5699f8); color:#fff;'>
      <div style='font-size:12px; font-weight:700; letter-spacing:1.2px;'>PT INTI SURYA LABORATORIUM</div>
      <div style='margin-top:14px; font-size:25px; line-height:1.2; font-weight:700;'>" . $escape($title) . "</div>
      <div style='margin-top:10px; font-size:14px;'>" . $escape($subtitle) . "</div>
    </td></tr>
    <tr><td style='padding:28px 32px 34px;'>
      <div style='font-size:18px; font-weight:700; margin-bottom:16px;'>Data Kandidat</div>
      <table role='presentation' width='100%' cellpadding='0' cellspacing='0' style='background:#f8fafc; border:1px solid #dbe4f0; border-radius:12px;'>
        <tr>
          <td style='padding:20px; vertical-align:top;'>
            <table role='presentation' cellpadding='0' cellspacing='0' style='font-size:14px; line-height:1.75;'>
              <tr><td style='width:155px; color:#64748b;'>Nama</td><td style='font-weight:700;'>: " . $escape($recruitment->nama_lengkap) . "</td></tr>
              <tr><td style='color:#64748b;'>Lokasi Penempatan</td><td style='font-weight:700;'>: " . $escape($placement) . "</td></tr>
              <tr><td style='color:#64748b;'>Posisi Dilamar</td><td style='font-weight:700;'>: " . $escape($position) . "</td></tr>
              <tr><td style='color:#64748b;'>Zodiak</td><td style='font-weight:700;'>: " . $escape($shioElemen['shio'] ?? $recruitment->shio ?? '-') . "</td></tr>
              <tr><td style='color:#64748b;'>Elemen</td><td style='font-weight:700;'>: " . $escape($shioElemen['elemen'] ?? $recruitment->elemen ?? '-') . "</td></tr>
            </table>
          </td>
          <td style='padding:20px 20px 20px 0; width:92px; vertical-align:top;'>" . $photo . "</td>
        </tr>
      </table>
    </td></tr>
  </table>
</body></html>";
    }

    private static function resolveAiMatchingReason($recruitment): ?string
    {
        if (!empty($recruitment->ai_matching_reason)) {
            return trim((string) $recruitment->ai_matching_reason);
        }

        if (!empty($recruitment->ai_matching_response)) {
            $parsed = json_decode($recruitment->ai_matching_response, true);
            if (is_array($parsed) && !empty($parsed['reason'])) {
                return trim((string) $parsed['reason']);
            }
        }

        return null;
    }

    private static function letterIssueLocation(): string
    {
        return 'Tangerang Selatan';
    }

    private static function positiveAmount($value): float
    {
        return max(0, (float) ($value ?? 0));
    }

    private static function formatLetterRupiah($value): string
    {
        return number_format(self::positiveAmount($value), 0, ',', '.');
    }

    private static function salaryDeductionItems(object $data): array
    {
        $items = [];
        $map = [
            'Potongan BPJS Kesehatan' => 'potongan_bpjs_kes',
            'Potongan BPJS Ketenagakerjaan' => 'potongan_bpjs_tk',
            'Potongan PPh 21' => 'pot_pph21',
            'Pencadangan Upah' => 'pencadangan_upah',
        ];

        foreach ($map as $label => $key) {
            $amount = self::positiveAmount($data->{$key} ?? 0);
            if ($amount > 0) {
                $items[] = ['label' => $label, 'amount' => $amount];
            }
        }

        return $items;
    }

    private static function buildSalaryTunjanganPdfRow(object $data): string
    {
        $amount = self::positiveAmount($data->tunjangan_kerja ?? 0);
        if ($amount <= 0) {
            return '';
        }

        $formatted = self::formatLetterRupiah($amount);

        return "
                    <tr>
                        <td class='label-col'>Tunjangan Kerja</td>
                        <td class='value-col' style='color: #0f2942; font-size: 14px;'>Rp {$formatted} <span style='font-weight: 400; font-size: 12px; color: #64748b;'>/ bulan (gross)</span></td>
                    </tr>";
    }

    private static function buildSalaryTunjanganEmailRow(object $data): string
    {
        $amount = self::positiveAmount($data->tunjangan_kerja ?? 0);
        if ($amount <= 0) {
            return '';
        }

        $formatted = htmlspecialchars(HrdEmailViewData::formatRupiah($amount));

        return "
                                <tr>
                                    <td style='padding: 12px 18px; color: #64748b; font-weight: 600; border-top: 1px solid #e2e8f0;'>Tunjangan Kerja (Gross)</td>
                                    <td style='padding: 12px 18px; color: #0f172a; font-weight: 700; font-size: 15px; border-top: 1px solid #e2e8f0;'>
                                        {$formatted} <span style='font-size: 12px; font-weight: 500; color: #64748b;'>/ bulan</span>
                                    </td>
                                </tr>";
    }

    private static function buildSalaryDeductionPdfRows(object $data): string
    {
        $html = '';
        foreach (self::salaryDeductionItems($data) as $item) {
            $label = htmlspecialchars($item['label']);
            $formatted = self::formatLetterRupiah($item['amount']);
            $html .= "
                    <tr>
                        <td class='label-col'>{$label}</td>
                        <td class='value-col'>Rp {$formatted}</td>
                    </tr>";
        }

        return $html;
    }

    private static function buildSalaryDeductionEmailRows(object $data): string
    {
        $html = '';
        foreach (self::salaryDeductionItems($data) as $item) {
            $label = htmlspecialchars($item['label']);
            $formatted = htmlspecialchars(HrdEmailViewData::formatRupiah($item['amount']));
            $html .= "
                                <tr>
                                    <td style='padding: 8px 12px; color: #64748b; font-weight: 600; font-size: 13px; border-top: 1px solid #f1f5f9; width: 200px;'>{$label}</td>
                                    <td style='padding: 8px 12px; color: #dc2626; font-weight: 700; font-size: 13px; border-top: 1px solid #f1f5f9;'>- {$formatted}</td>
                                </tr>";
        }

        return $html;
    }

    private static function buildPencadanganNotePdf(object $data): string
    {
        if (self::positiveAmount($data->pencadangan_upah ?? 0) <= 0) {
            return '';
        }

        return "
                <div class='note-box'>
                    <strong>Catatan Pencadangan Upah:</strong> Pencadangan upah akan dikembalikan secara bertahap setelah masa Training selesai.
                </div>";
    }

    private static function buildPencadanganNoteEmail(object $data): string
    {
        if (self::positiveAmount($data->pencadangan_upah ?? 0) <= 0) {
            return '';
        }

        return "
                        <div style='background-color: #fffbebf5; border-left: 4px solid #f59e0b; border-radius: 6px; padding: 14px 18px; margin: 18px 0; font-size: 13px; color: #92400e; line-height: 1.6;'>
                            <strong style='color: #b45309;'>Catatan Pencadangan Upah:</strong> Pencadangan upah akan dikembalikan secara bertahap setelah masa Training selesai.
                        </div>";
    }

    public static function resolveSalutation($data)
    {
        $gender = strtolower(trim((string) ($data->jenis_kelamin ?? $data->gender ?? '')));

        if (in_array($gender, ['female', 'perempuan', 'f', 'wanita'], true)) {
            return 'Saudari';
        }

        // Male / unknown → Saudara (jangan pakai "Saudara/i")
        return 'Saudara';
    }

    private static function candidateGreetingHtml($data, $name)
    {
        $salutation = self::resolveSalutation($data);
        $namaLengkap = htmlspecialchars($name);

        return "<p style='font-size: 14px; margin-top: 0; color: #0f172a;'>Yth. {$salutation} <strong>{$namaLengkap}</strong>,</p>";
    }

    private static function internalGreetingHtml($name)
    {
        $nama = htmlspecialchars($name);

        return "<p style='font-size: 14px; margin-top: 0; color: #0f172a;'>Yth. Bapak/Ibu <strong>{$nama}</strong>,</p>";
    }

    private static function emailHeaderHtml()
    {
        return "
                <tr>
                    <td style='background: linear-gradient(135deg, #0f2942 0%, #1e3a5f 100%); padding: 28px 36px; border-bottom: 3px solid #2563eb; text-align: left;'>
                        <table border='0' cellpadding='0' cellspacing='0' width='100%'>
                            <tr>
                                <td>
                                    <div style='color: #ffffff; font-size: 19px; font-weight: 800; letter-spacing: 0.8px; text-transform: uppercase; font-family: -apple-system, BlinkMacSystemFont, \"Segoe UI\", Roboto, sans-serif;'>PT INTI SURYA LABORATORIUM</div>
                                    <div style='color: #94a3b8; font-size: 12px; font-weight: 600; margin-top: 4px; letter-spacing: 0.5px; text-transform: uppercase;'>Human Resources Division</div>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>";
    }

    private static function emailFooterHtml()
    {
        return "
                <tr>
                    <td style='background-color: #f8fafc; padding: 24px 36px; border-top: 1px solid #e2e8f0; font-size: 12px; color: #64748b; text-align: left;'>
                        <table border='0' cellpadding='0' cellspacing='0' width='100%'>
                            <tr>
                                <td>
                                    <strong style='color: #1e293b; font-size: 13px;'>Hormat kami,</strong><br>
                                    <span style='font-weight: 700; color: #0f2942; font-size: 13px;'>Tim Human Resources Division</span><br>
                                    <span style='color: #475569;'>PT Inti Surya Laboratorium</span>
                                    <div style='margin-top: 14px; font-size: 11px; color: #94a3b8; line-height: 1.5; border-top: 1px solid #e2e8f0; padding-top: 12px;'>
                                        Ruko Icon Business Park Blok O No. 5-6, BSD City, Kec. Cisauk, Tangerang Selatan, Banten 15345<br>
                                        Pesan ini dikirimkan secara otomatis oleh Sistem ATS PT Inti Surya Laboratorium.
                                    </div>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>";
    }

    /** Header untuk pemberitahuan otomatis ke user/manajemen (bukan surat HR). */
    private static function emailStakeholderSystemHeaderHtml()
    {
        return "
                <tr>
                    <td style='background: linear-gradient(135deg, #0f2942 0%, #1e3a5f 100%); padding: 28px 36px; border-bottom: 3px solid #2563eb; text-align: left;'>
                        <table border='0' cellpadding='0' cellspacing='0' width='100%'>
                            <tr>
                                <td>
                                    <div style='color: #ffffff; font-size: 19px; font-weight: 800; letter-spacing: 0.8px; text-transform: uppercase; font-family: -apple-system, BlinkMacSystemFont, \"Segoe UI\", Roboto, sans-serif;'>PT INTI SURYA LABORATORIUM</div>
                                    <div style='color: #94a3b8; font-size: 12px; font-weight: 600; margin-top: 4px; letter-spacing: 0.5px; text-transform: uppercase;'>Pemberitahuan Sistem · Applicant Tracking System</div>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>";
    }

    private static function emailStakeholderSystemFooterHtml()
    {
        return "
                <tr>
                    <td style='background-color: #f8fafc; padding: 24px 36px; border-top: 1px solid #e2e8f0; font-size: 11px; color: #64748b; text-align: left; line-height: 1.6;'>
                        Email ini hanya bersifat pemberitahuan informasi dan dikirim secara otomatis oleh <strong style='color: #475569;'>Sistem ATS</strong>.
                        Mohon tidak membalas email ini. Apabila diperlukan tindak lanjut operasional, silakan berkoordinasi dengan Divisi HRD melalui kanal internal yang berlaku.<br><br>
                        <span style='color: #94a3b8;'>PT Inti Surya Laboratorium · Ruko Icon Business Park Blok O No. 5-6, BSD City, Tangerang Selatan, Banten 15345</span>
                    </td>
                </tr>";
    }

    /**
     * Concise, Neutral & Professional Email Template for Approved Candidate (HRD Interview)
     * 
     * @param object $data
     * @return string
     */
    public static function bodyEmailApproveKandidat($data)
    {
        $posisi = htmlspecialchars(self::posisiLabelCandidate($data));
        $hari = htmlspecialchars($data->hariIndonesia ?? '');
        $tanggal = htmlspecialchars($data->tglInter ?? '');
        $jam = htmlspecialchars($data->jam_interview ?? $data->jam_interview_hrd ?? '');
        $jenisMode = htmlspecialchars($data->jenis_interview_hrd ?? 'Online');

        $locationDetail = '';
        if ($jenisMode === 'Online') {
            $linkGmeet = htmlspecialchars($data->link_gmeet_hrd ?? '-');
            $locationDetail = "
                <tr>
                    <td style='padding: 6px 0; color: #475569; font-weight: 600; width: 140px;'>Meeting Link</td>
                    <td style='padding: 6px 0; color: #1e293b;'><a href='{$linkGmeet}' target='_blank' style='color: #2563eb; text-decoration: underline; font-weight: 600;'>{$linkGmeet}</a></td>
                </tr>";
        } else {
            // $alamat = nl2br(htmlspecialchars($data->alamat_cabang ?? 'Ruang HRD PT Inti Surya Laboratorium'));
            // $locationDetail = "
            //     <tr>
            //         <td style='padding: 6px 0; color: #475569; font-weight: 600; width: 140px; vertical-align: top;'>Lokasi Ruangan</td>
            //         <td style='padding: 6px 0; color: #1e293b; font-weight: 500;'>{$alamat}</td>
            //     </tr>
            //     <tr>
            //         <td colspan='2' style='padding: 6px 0; color: #64748b; font-size: 13px;'>
            //             * Harap hadir 10 menit sebelum jadwal dan membawa berkas pendukung (CV Terbaru, FC KTP & KK).
            //         </td>
            //     </tr>";
            $locationDetail = "
                <tr>
                    <td colspan='2' style='padding: 6px 0; color: #64748b; font-size: 13px;'>
                        * Harap hadir 30 menit sebelum jadwal dan membawa berkas pendukung (CV Terbaru, FC KTP & KK).
                    </td>
                </tr>";
        }

        $greeting = self::candidateGreetingHtml($data, $data->nama_lengkap ?? 'Kandidat');
        $recruitmentEmail = 'recruitment.hrd@intilab.com';
        $waNumber = collect(explode(',', (string) env('NUMBER', '')))
            ->map(fn($number) => trim($number))
            ->filter()
            ->first() ?? '';
        $waNumberDisplay = htmlspecialchars($waNumber !== '' ? $waNumber : '-');
        $waNumberDigits = preg_replace('/[^0-9]/', '', $waNumber);
        $waLink = $waNumberDigits !== '' ? 'https://wa.me/' . $waNumberDigits : '#';

        return "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='utf-8'>
            <title>Undangan Interview HRD - PT Inti Surya Laboratorium</title>
        </head>
        <body style='font-family: \"Helvetica Neue\", Helvetica, Arial, sans-serif; background-color: #f8fafc; margin: 0; padding: 30px 0; color: #334155;'>
            <table align='center' border='0' cellpadding='0' cellspacing='0' width='600' style='background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);'>
                <!-- Header -->
                " . self::emailHeaderHtml() . "

                <!-- Content -->
                <tr>
                    <td style='padding: 32px;'>
                        {$greeting}

                        <p style='font-size: 14px; line-height: 1.6; color: #334155;'>
                            Sehubungan dengan proses seleksi posisi <strong>{$posisi}</strong> di <strong>PT Inti Surya Laboratorium</strong>, kami mengundang Anda untuk mengikuti tahapan <strong>Interview HRD</strong> dengan rincian sebagai berikut:
                        </p>

                        <!-- Schedule Box -->
                        <div style='background-color: #f1f5f9; border-left: 4px solid #2563eb; border-radius: 4px; padding: 18px; margin: 20px 0;'>
                            <div style='font-size: 13px; font-weight: 700; color: #1e293b; margin-bottom: 10px; text-transform: uppercase; letter-spacing: 0.5px;'>
                                Jadwal Wawancara
                            </div>
                            <table border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size: 14px;'>
                                <tr>
                                    <td style='padding: 4px 0; color: #475569; font-weight: 600; width: 140px;'>Posisi</td>
                                    <td style='padding: 4px 0; color: #0f172a; font-weight: 700;'>{$posisi}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 4px 0; color: #475569; font-weight: 600;'>Hari & Tanggal</td>
                                    <td style='padding: 4px 0; color: #0f172a; font-weight: 600;'>{$hari}, {$tanggal}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 4px 0; color: #475569; font-weight: 600;'>Waktu</td>
                                    <td style='padding: 4px 0; color: #0f172a; font-weight: 600;'>{$jam} WIB</td>
                                </tr>
                                <tr>
                                    <td style='padding: 4px 0; color: #475569; font-weight: 600;'>Metode</td>
                                    <td style='padding: 4px 0; color: #2563eb; font-weight: 700;'>{$jenisMode}</td>
                                </tr>
                                {$locationDetail}
                            </table>
                        </div>

                        <p style='font-size: 14px; line-height: 1.6; color: #334155;'>
                            Mohon konfirmasi balasan ketersediaan Anda paling lambat <strong>24 jam</strong> setelah pesan ini diterima.
                            Anda <strong>wajib melakukan konfirmasi kehadiran</strong> dengan membalas melalui email
                            <a href='mailto:{$recruitmentEmail}' style='color: #2563eb; text-decoration: underline;'>{$recruitmentEmail}</a>
                            atau WhatsApp ke nomor
                            <a href='{$waLink}' target='_blank' style='color: #2563eb; text-decoration: underline;'>{$waNumberDisplay}</a>
                            dengan format berikut:
                        </p>

                        <p style='font-size: 14px; line-height: 1.6; color: #dc2626; font-weight: 700; text-align: center; margin: 12px 0 20px 0;'>
                            Bersedia / Tidak Bersedia_Nama Lengkap
                        </p>

                        <p style='font-size: 14px; line-height: 1.6; color: #334155; margin-bottom: 0;'>
                            Demikian pemberitahuan ini kami sampaikan. Atas perhatian Anda, kami ucapkan terima kasih.
                        </p>
                    </td>
                </tr>

                <!-- Footer -->
                " . self::emailFooterHtml() . "
            </table>
        </body>
        </html>
        ";
    }

    /**
     * Surat Penawaran Gaji (Finance) — bukan surat keputusan penerimaan kerja.
     *
     * @param object $data
     * @return string
     */
    public static function bodyEmailSalaryOfferingLetter($data)
    {
        $namaLengkap = htmlspecialchars($data->nama_lengkap ?? 'Kandidat');
        $salutation = htmlspecialchars(self::resolveSalutation($data));
        $posisi = htmlspecialchars(self::posisiLabelCandidate($data));
        $alamat = nl2br(htmlspecialchars($data->alamat ?? '-'));
        $noTelepon = htmlspecialchars($data->no_telepon ?? '-');
        $gajiPokok = number_format((float) ($data->gaji_pokok ?? 0), 0, ',', '.');
        $tanggalSurat = htmlspecialchars(
            $data->tanggal_surat ?? \Carbon\Carbon::now()->locale('id')->translatedFormat('d F Y')
        );
        $lokasiSurat = htmlspecialchars(self::letterIssueLocation());
        $tunjanganRowHtml = self::buildSalaryTunjanganPdfRow($data);
        $deductionRowsHtml = self::buildSalaryDeductionPdfRows($data);
        $pencadanganNoteHtml = self::buildPencadanganNotePdf($data);

        return "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='utf-8'>
            <title>Surat Penawaran Gaji - PT Inti Surya Laboratorium</title>
            <style>
                body {
                    font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
                    color: #1e293b;
                    margin: 0;
                    padding: 0;
                    font-size: 13px;
                    line-height: 1.6;
                }
                .container {
                    width: 100%;
                    max-width: 680px;
                    margin: 0 auto;
                    padding: 30px 40px;
                    background-color: #ffffff;
                }
                .header-table {
                    width: 100%;
                    border-collapse: collapse;
                    border-bottom: 2px solid #0f2942;
                    padding-bottom: 12px;
                    margin-bottom: 20px;
                }
                .company-name {
                    font-size: 20px;
                    font-weight: 800;
                    color: #0f2942;
                    letter-spacing: 0.8px;
                    text-transform: uppercase;
                }
                .company-sub {
                    font-size: 11px;
                    color: #64748b;
                    margin-top: 3px;
                    font-weight: 600;
                    letter-spacing: 0.5px;
                }
                .document-title {
                    text-align: center;
                    margin: 25px 0 20px 0;
                }
                .title-main {
                    font-size: 16px;
                    font-weight: 700;
                    color: #0f2942;
                    text-transform: uppercase;
                    letter-spacing: 1px;
                }
                .title-sub {
                    font-size: 11px;
                    color: #64748b;
                    font-style: italic;
                    margin-top: 2px;
                }
                .info-table {
                    width: 100%;
                    border-collapse: collapse;
                    margin-bottom: 20px;
                    font-size: 13px;
                }
                .info-table td {
                    vertical-align: top;
                }
                .details-table {
                    width: 100%;
                    border-collapse: collapse;
                    margin: 18px 0;
                    background-color: #f8fafc;
                    border: 1px solid #cbd5e1;
                    border-radius: 6px;
                    overflow: hidden;
                }
                .details-table td {
                    padding: 11px 16px;
                    font-size: 13px;
                    border-bottom: 1px solid #e2e8f0;
                }
                .details-table tr:last-child td {
                    border-bottom: none;
                }
                .label-col {
                    width: 40%;
                    color: #475569;
                    font-weight: 600;
                }
                .value-col {
                    color: #0f172a;
                    font-weight: 700;
                }
                .note-box {
                    background-color: #fef3c7;
                    border-left: 4px solid #d97706;
                    border-radius: 4px;
                    padding: 12px 16px;
                    margin: 20px 0;
                    font-size: 12px;
                    color: #92400e;
                    line-height: 1.6;
                }
                .signature-section {
                    margin-top: 35px;
                    width: 100%;
                    border-collapse: collapse;
                }
                .signature-cell {
                    vertical-align: top;
                    font-size: 13px;
                    color: #1e293b;
                }
            </style>
        </head>
        <body>
            <div class='container'>
                <!-- Header Kop Surat -->
                <table class='header-table'>
                    <tr>
                        <td style='vertical-align: middle;'>
                            <div class='company-name'>PT INTI SURYA LABORATORIUM</div>
                            <div class='company-sub'>HUMAN RESOURCES DEPARTMENT</div>
                        </td>
                    </tr>
                </table>

                <!-- Title -->
                <div class='document-title'>
                    <div class='title-main'>SURAT PENAWARAN GAJI</div>
                    <div class='title-sub'>SALARY OFFERING LETTER</div>
                </div>

                <!-- Info Meta Table -->
                <table class='info-table'>
                    <tr>
                        <td width='58%'>
                            <span style='color: #64748b; font-size: 11px; text-transform: uppercase; font-weight: 700;'>Kepada Yth.</span><br>
                            <strong style='font-size: 14px; color: #0f2942;'>{$salutation} {$namaLengkap}</strong><br>
                            <span style='color: #334155;'>{$alamat}</span><br>
                            <span style='color: #475569;'>No. Telp / HP: {$noTelepon}</span>
                        </td>
                        <td width='42%' style='text-align: right;'>
                            <span style='color: #64748b; font-size: 12px;'>{$lokasiSurat}, {$tanggalSurat}</span><br>
                            <span style='color: #64748b; font-size: 11px; display: inline-block; margin-top: 4px; padding: 2px 8px; background-color: #f1f5f9; border-radius: 4px; font-weight: 600;'>Sifat: Rahasia (Confidential)</span>
                        </td>
                    </tr>
                </table>

                <div style='margin-bottom: 16px; font-weight: 600; color: #0f2942;'>
                    Perihal: Penawaran Gaji &mdash; Posisi {$posisi}
                </div>

                <p style='margin-top: 0;'>Dengan hormat,</p>

                <p style='text-align: justify;'>
                    Sehubungan dengan hasil evaluasi kualifikasi dan tahapan wawancara yang telah Anda jalani di <strong>PT Inti Surya Laboratorium</strong>, Perusahaan bermaksud menyampaikan penawaran gaji awal untuk posisi <strong>{$posisi}</strong> dengan rincian sebagai berikut:
                </p>

                <!-- Rincian Tabel -->
                <table class='details-table'>
                    <tr>
                        <td class='label-col'>Posisi / Jabatan yang Ditawarkan</td>
                        <td class='value-col'>{$posisi}</td>
                    </tr>
                    <tr>
                        <td class='label-col'>Penawaran Gaji Pokok</td>
                        <td class='value-col' style='color: #0f2942; font-size: 14px;'>Rp {$gajiPokok} <span style='font-weight: 400; font-size: 12px; color: #64748b;'>/ bulan (gross)</span></td>
                    </tr>
                    {$tunjanganRowHtml}
                    {$deductionRowsHtml}
                </table>

                {$pencadanganNoteHtml}

                <!-- Note Disclaimer Box -->
                <div class='note-box'>
                    <strong>Catatan Penting:</strong> Dokumen ini merupakan <strong>Surat Penawaran Gaji (Salary Offering Letter)</strong> dalam rangka klarifikasi dan persetujuan awal hak gaji. Surat ini <strong>bukan merupakan Perjanjian Kerja maupun Surat Keputusan Penerimaan Kerja (Hiring Letter) resmi</strong>. Keputusan penerimaan kerja resmi akan diterbitkan setelah seluruh tahapan administrasi dan persetujuan Manajemen Direksi diselesaikan.
                </div>

                <p style='text-align: justify;'>
                    Apabila Sdr/Sdri menyetujui struktur penawaran gaji tersebut di atas, mohon untuk memberikan konfirmasi balasan. Apabila terdapat hal yang memerlukan penjelasan lebih lanjut, Anda dapat menghubungi Tim HRD Perusahaan.
                </p>

                <p style='text-align: justify;'>
                    Demikian penawaran ini kami sampaikan. Atas perhatian dan kerja sama Sdr/Sdri, kami ucapkan terima kasih.
                </p>

                <!-- Tanda Tangan Footer -->
                <table class='signature-section'>
                    <tr>
                        <td class='signature-cell' width='60%'>
                            <span style='color: #64748b; font-size: 12px;'>Hormat kami,</span><br>
                            <strong style='color: #0f2942;'>PT INTI SURYA LABORATORIUM</strong><br><br><br><br>
                            <strong style='text-decoration: underline; color: #0f2942;'>Tim HRD</strong><br>
                            <span style='color: #64748b; font-size: 11px;'>Human Resources Department</span>
                        </td>
                    </tr>
                </table>
            </div>
        </body>
        </html>
        ";
    }

    /**
     * Surat Keputusan Penerimaan / Hiring Letter (setelah Direktur approve).
     *
     * @param object $data
     * @return string
     */
    public static function bodyEmailHiringLetter($data)
    {
        $namaLengkap = htmlspecialchars($data->nama_lengkap ?? 'Kandidat');
        $salutation = htmlspecialchars(self::resolveSalutation($data));
        $posisi = htmlspecialchars(self::posisiLabelCandidate($data));
        $alamat = nl2br(htmlspecialchars($data->alamat ?? 'Jakarta'));
        $noTelepon = htmlspecialchars($data->no_telepon ?? '-');

        $gajiPokok = number_format((float)($data->gaji_pokok ?? 0), 0, ',', '.');

        $tglMulaiKerja = htmlspecialchars($data->tanggal_mulai_kerja ?? '-');
        $hariKerja = htmlspecialchars($data->hari_kerja ?? 'Senin s.d Jumat');
        $tanggalSurat = htmlspecialchars(
            $data->tanggal_surat ?? \Carbon\Carbon::now()->locale('id')->translatedFormat('d F Y')
        );
        $lokasiSurat = htmlspecialchars(self::letterIssueLocation());
        $tunjanganRowHtml = self::buildSalaryTunjanganPdfRow($data);
        $deductionRowsHtml = self::buildSalaryDeductionPdfRows($data);
        $pencadanganNoteHtml = self::buildPencadanganNotePdf($data);

        return "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='utf-8'>
            <title>Surat Keputusan Penerimaan - PT Inti Surya Laboratorium</title>
            <style>
                body {
                    font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
                    color: #1e293b;
                    margin: 0;
                    padding: 0;
                    font-size: 13px;
                    line-height: 1.6;
                }
                .container {
                    width: 100%;
                    max-width: 680px;
                    margin: 0 auto;
                    padding: 30px 40px;
                    background-color: #ffffff;
                }
                .header-table {
                    width: 100%;
                    border-collapse: collapse;
                    border-bottom: 2px solid #0f2942;
                    padding-bottom: 12px;
                    margin-bottom: 20px;
                }
                .company-name {
                    font-size: 20px;
                    font-weight: 800;
                    color: #0f2942;
                    letter-spacing: 0.8px;
                    text-transform: uppercase;
                }
                .company-sub {
                    font-size: 11px;
                    color: #64748b;
                    margin-top: 3px;
                    font-weight: 600;
                    letter-spacing: 0.5px;
                }
                .document-title {
                    text-align: center;
                    margin: 25px 0 20px 0;
                }
                .title-main {
                    font-size: 16px;
                    font-weight: 700;
                    color: #0f2942;
                    text-transform: uppercase;
                    letter-spacing: 1px;
                }
                .title-sub {
                    font-size: 11px;
                    color: #64748b;
                    font-style: italic;
                    margin-top: 2px;
                }
                .info-table {
                    width: 100%;
                    border-collapse: collapse;
                    margin-bottom: 20px;
                    font-size: 13px;
                }
                .info-table td {
                    vertical-align: top;
                }
                .details-table {
                    width: 100%;
                    border-collapse: collapse;
                    margin: 18px 0;
                    background-color: #f8fafc;
                    border: 1px solid #cbd5e1;
                    border-radius: 6px;
                    overflow: hidden;
                }
                .details-table td {
                    padding: 11px 16px;
                    font-size: 13px;
                    border-bottom: 1px solid #e2e8f0;
                }
                .details-table tr:last-child td {
                    border-bottom: none;
                }
                .label-col {
                    width: 40%;
                    color: #475569;
                    font-weight: 600;
                }
                .value-col {
                    color: #0f172a;
                    font-weight: 700;
                }
                .confirm-box {
                    background-color: #f0f9ff;
                    border-left: 4px solid #0284c7;
                    border-radius: 4px;
                    padding: 12px 16px;
                    margin: 20px 0;
                    font-size: 12px;
                    color: #0369a1;
                    line-height: 1.6;
                }
                .signature-section {
                    margin-top: 35px;
                    width: 100%;
                    border-collapse: collapse;
                }
                .signature-cell {
                    vertical-align: top;
                    font-size: 13px;
                    color: #1e293b;
                }
            </style>
        </head>
        <body>
            <div class='container'>
                <!-- Header Kop Surat -->
                <table class='header-table'>
                    <tr>
                        <td style='vertical-align: middle;'>
                            <div class='company-name'>PT INTI SURYA LABORATORIUM</div>
                            <div class='company-sub'>HUMAN RESOURCES DEPARTMENT</div>
                        </td>
                    </tr>
                </table>

                <!-- Title -->
                <div class='document-title'>
                    <div class='title-main'>SURAT KEPUTUSAN PENERIMAAN KERJA</div>
                    <div class='title-sub'>OFFICIAL HIRING LETTER</div>
                </div>

                <!-- Info Meta Table -->
                <table class='info-table'>
                    <tr>
                        <td width='58%'>
                            <span style='color: #64748b; font-size: 11px; text-transform: uppercase; font-weight: 700;'>Kepada Yth.</span><br>
                            <strong style='font-size: 14px; color: #0f2942;'>{$salutation} {$namaLengkap}</strong><br>
                            <span style='color: #334155;'>{$alamat}</span><br>
                            <span style='color: #475569;'>No. Telp / HP: {$noTelepon}</span>
                        </td>
                        <td width='42%' style='text-align: right;'>
                            <span style='color: #64748b; font-size: 12px;'>{$lokasiSurat}, {$tanggalSurat}</span><br>
                            <span style='color: #64748b; font-size: 11px; display: inline-block; margin-top: 4px; padding: 2px 8px; background-color: #f1f5f9; border-radius: 4px; font-weight: 600;'>Sifat: Penting &amp; Rahasia</span>
                        </td>
                    </tr>
                </table>

                <div style='margin-bottom: 16px; font-weight: 600; color: #0f2942;'>
                    Perihal: Surat Keputusan Penerimaan Kerja &mdash; Posisi {$posisi}
                </div>

                <p style='margin-top: 0;'>Dengan hormat,</p>

                <p style='text-align: justify;'>
                    Berdasarkan hasil seleksi rekrutmen, <strong>PT Inti Surya Laboratorium</strong> menyatakan bahwa Sdr/Sdri <strong>diterima</strong> untuk bergabung pada posisi <strong>{$posisi}</strong>.
                </p>

                <!-- Rincian Tabel -->
                <table class='details-table'>
                    <tr>
                        <td class='label-col'>Posisi / Jabatan</td>
                        <td class='value-col'>{$posisi}</td>
                    </tr>
                    <tr>
                        <td class='label-col'>Status Kepegawaian</td>
                        <td class='value-col'>Masa Pelatihan (Training)</td>
                    </tr>
                    <tr>
                        <td class='label-col'>Gaji Pokok</td>
                        <td class='value-col' style='color: #0f2942; font-size: 14px;'>Rp {$gajiPokok} <span style='font-weight: 400; font-size: 12px; color: #64748b;'>/ bulan (gross)</span></td>
                    </tr>
                    {$tunjanganRowHtml}
                    {$deductionRowsHtml}
                    <tr>
                        <td class='label-col'>Tanggal Mulai Bekerja</td>
                        <td class='value-col' style='color: #0284c7;'>{$tglMulaiKerja}</td>
                    </tr>
                    <tr>
                        <td class='label-col'>Hari &amp; Jam Kerja</td>
                        <td class='value-col'>{$hariKerja}, 08.00 &ndash; 17.00 WIB</td>
                    </tr>
                </table>

                {$pencadanganNoteHtml}

                <!-- Confirm Box -->
                <div class='confirm-box'>
                    <strong>Ketentuan Tambahan &amp; Konfirmasi:</strong> Sdr/Sdri diharapkan memberikan konfirmasi penerimaan Surat Keputusan ini paling lambat <strong>1 x 24 jam</strong> sejak surat ini diterima. Mohon untuk membawa dokumen fisik pendukung (KTP, KK, NPWP, Ijazah &amp; Transkrip Nilai Asli) pada hari pertama kerja.
                </div>

                <p style='text-align: justify;'>
                    Selamat bergabung di <strong>PT Inti Surya Laboratorium</strong>. Kami berharap Sdr/Sdri dapat berkontribusi dan berkembang bersama Perusahaan.
                </p>

                <p style='text-align: justify;'>
                    Demikian Surat Keputusan ini kami sampaikan. Atas perhatian dan kesediaan Sdr/Sdri, kami ucapkan terima kasih.
                </p>

                <!-- Tanda Tangan Footer -->
                <table class='signature-section'>
                    <tr>
                        <td class='signature-cell' width='60%'>
                            <span style='color: #64748b; font-size: 12px;'>Hormat kami,</span><br>
                            <strong style='color: #0f2942;'>PT INTI SURYA LABORATORIUM</strong><br><br><br><br>
                            <strong style='text-decoration: underline; color: #0f2942;'>Tim HRD</strong><br>
                            <span style='color: #64748b; font-size: 11px;'>Human Resources Department</span>
                        </td>
                    </tr>
                </table>
            </div>
        </body>
        </html>
        ";
    }

    /** @deprecated Use bodyEmailHiringLetter */
    public static function bodyEmailOfferingLetter($data)
    {
        return self::bodyEmailHiringLetter($data);
    }

    /**
     * Exact User Refined Dignified Rejection Email Template
     * 
     * @param object $data
     * @return string
     */
    public static function bodyEmailRejectKandidat($data, bool $initialScreening = false)
    {
        $profileRows = self::candidateProfileRowsHtml($data);
        unset($initialScreening);

        $body = "
            <p style='margin:0 0 14px 0;font-size:14px;line-height:1.7;color:#334155;'>
                Terima kasih atas kesediaan Anda dalam mengikuti proses rekrutmen di <strong>PT Inti Surya Laboratorium</strong>.
            </p>
            <p style='margin:0 0 8px 0;font-size:14px;line-height:1.7;color:#334155;'>
                Berdasarkan lamaran Anda dengan data sebagai berikut :
            </p>
            {$profileRows}
            <p style='margin:0 0 14px 0;font-size:14px;line-height:1.7;color:#0f172a;'>
                Dengan ini kami menyampaikan bahwa <strong>Anda <u>BELUM DAPAT DITERIMA</u> proses rekrutmen di PT Inti Surya Laboratorium</strong>.
            </p>
            <p style='margin:0 0 14px 0;font-size:14px;line-height:1.7;color:#334155;'>
                Kandidat berkesempatan untuk melamar kerja kembali ke PT Inti Surya Laboratorium setelah melewati jangka waktu 6 (enam) bulan terhitung sejak tanggal e-mail ini dikirimkan.
            </p>
            <p style='margin:0;font-size:14px;line-height:1.7;color:#334155;'>
                Apabila Anda memerlukan penjelasan lebih lanjut, silakan menghubungi Tim HRD.
            </p>
        ";

        return self::candidateNoticeDocument('Informasi Hasil Seleksi - PT Inti Surya Laboratorium', $body);
    }

    /**
     * Professional email notification to Personnel Request creator when HRD approves a candidate
     *
     * @param object $data  { nama_user, nama_kandidat, posisi, no_request, approved_by, approved_at }
     * @return string
     */
    public static function bodyEmailHrdApprovalNotifUser($data)
    {
        $namaUser      = htmlspecialchars($data->nama_user      ?? 'User');
        $namaKandidat  = htmlspecialchars($data->nama_kandidat  ?? 'Candidate');
        $posisi        = htmlspecialchars(self::posisiLabelInternal($data));
        $noRequest     = htmlspecialchars($data->no_request     ?? '-');
        $approvedBy    = htmlspecialchars($data->approved_by    ?? 'HRD');
        $approvedAt    = htmlspecialchars($data->approved_at    ?? '-');
        $greeting      = self::internalGreetingHtml($data->nama_user ?? 'User');

        return "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='utf-8'>
            <title>Pemberitahuan Hasil Interview HRD - PT Inti Surya Laboratorium</title>
        </head>
        <body style='font-family: \"Helvetica Neue\", Helvetica, Arial, sans-serif; background-color: #f8fafc; margin: 0; padding: 30px 0; color: #334155;'>
            <table align='center' border='0' cellpadding='0' cellspacing='0' width='600' style='background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);'>
                <!-- Header -->
                " . self::emailHeaderHtml() . "

                <!-- Status Banner -->
                <tr>
                    <td style='padding: 0;'>
                        <div style='background-color: #dcfce7; border-left: 4px solid #16a34a; padding: 14px 32px;'>
                            <span style='font-size: 13px; font-weight: 700; color: #15803d; text-transform: uppercase; letter-spacing: 0.5px;'>&#10003; Interview HRD Disetujui</span>
                        </div>
                    </td>
                </tr>

                <!-- Content -->
                <tr>
                    <td style='padding: 32px;'>
                        {$greeting}

                        <p style='font-size: 14px; line-height: 1.6; color: #334155;'>
                            Dengan hormat, kami informasikan bahwa kandidat berikut telah <strong>dinyatakan lulus tahap Interview HRD</strong> untuk permintaan personel yang Bapak/Ibu ajukan. Kandidat tersebut kini siap untuk dijadwalkan pada tahap <strong>Interview User</strong>.
                        </p>

                        <!-- Candidate Info Box -->
                        <div style='background-color: #f1f5f9; border-left: 4px solid #2563eb; border-radius: 4px; padding: 18px; margin: 20px 0;'>
                            <div style='font-size: 13px; font-weight: 700; color: #1e293b; margin-bottom: 10px; text-transform: uppercase; letter-spacing: 0.5px;'>
                                Informasi Kandidat
                            </div>
                            <table border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size: 14px;'>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600; width: 160px;'>Nama Kandidat</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 700;'>{$namaKandidat}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Posisi Dilamar</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$posisi}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>No. Permintaan</td>
                                    <td style='padding: 5px 0; color: #2563eb; font-weight: 700;'>{$noRequest}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Disetujui Oleh</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$approvedBy}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Tanggal Persetujuan</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$approvedAt}</td>
                                </tr>
                            </table>
                        </div>

                        <p style='font-size: 14px; line-height: 1.6; color: #334155;'>
                            Mohon segera berkoordinasi dengan tim HRD untuk menjadwalkan <strong>Interview User</strong> sesuai waktu yang tersedia.
                        </p>

                        <p style='font-size: 14px; line-height: 1.6; color: #334155; margin-bottom: 0;'>
                            Demikian pemberitahuan ini kami sampaikan. Atas perhatian Bapak/Ibu, kami ucapkan terima kasih.
                        </p>
                    </td>
                </tr>

                <!-- Footer -->
                " . self::emailFooterHtml() . "
            </table>
        </body>
        </html>
        ";
    }

    /**
     * Professional Email Template to Candidate for Completing Personal Profile after passing HRD Interview
     * 
     * @param object $data
     * @return string
     */
    public static function bodyEmailCompleteProfileCandidate($data)
    {
        $posisi      = htmlspecialchars(self::posisiLabelCandidate($data));
        $isReminder  = !empty($data->reminder_without_link);
        $linkProfile = $isReminder ? null : htmlspecialchars($data->link_complete_profile ?? ('https://apps.intilab.com/candidate-profile?id=' . ($data->id ?? '')));
        $greeting    = self::candidateGreetingHtml($data, $data->nama_lengkap ?? 'Kandidat');
        $intro       = $isReminder
            ? "Kami mengingatkan bahwa kelengkapan data diri untuk proses rekrutmen posisi <strong>{$posisi}</strong> di <strong>PT Inti Surya Laboratorium</strong> belum diselesaikan. Mohon segera melengkapinya sesuai undangan yang telah kami kirimkan sebelumnya."
            : "Sehubungan dengan proses rekrutmen posisi <strong>{$posisi}</strong> di <strong>PT Inti Surya Laboratorium</strong>, kami memohon kesediaan Anda untuk <strong>melengkapi data diri</strong> serta mengunggah berkas pendukung yang dibutuhkan melalui tautan di bawah ini:";
        $actionHtml = $isReminder ? '' : "
                        <!-- CTA Button -->
                        <div style='text-align: center; margin: 28px 0;'>
                            <a href='{$linkProfile}' target='_blank' style='background-color: #2563eb; color: #ffffff; padding: 14px 28px; text-decoration: none; font-size: 14px; font-weight: 700; border-radius: 6px; display: inline-block; box-shadow: 0 4px 6px -1px rgba(37, 99, 235, 0.25);'>
                                Lengkapi Data Diri
                            </a>
                        </div>
                        <p style='font-size: 12px; color: #64748b; text-align: center; margin-bottom: 24px;'>
                            Atau akses tautan berikut melalui peramban (browser) Anda:<br>
                            <a href='{$linkProfile}' target='_blank' style='color: #2563eb; word-break: break-all;'>{$linkProfile}</a>
                        </p>";

        return "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='utf-8'>
            <title>Permintaan Kelengkapan Data Diri - PT Inti Surya Laboratorium</title>
        </head>
        <body style='font-family: \"Helvetica Neue\", Helvetica, Arial, sans-serif; background-color: #f8fafc; margin: 0; padding: 30px 0; color: #334155;'>
            <table align='center' border='0' cellpadding='0' cellspacing='0' width='600' style='background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);'>
                <!-- Header -->
                " . self::emailHeaderHtml() . "

                <!-- Content -->
                <tr>
                    <td style='padding: 32px;'>
                        {$greeting}

                        <p style='font-size: 14px; line-height: 1.6; color: #334155;'>
                            {$intro}
                        </p>

                        <!-- Instruction Checklist Box -->
                        <div style='background-color: #f8fafc; border: 1px solid #cbd5e1; border-radius: 6px; padding: 18px; margin: 20px 0;'>
                            <div style='font-size: 13px; font-weight: 700; color: #0f172a; margin-bottom: 12px; text-transform: uppercase; letter-spacing: 0.5px;'>
                                Data Yang Perlu Dilengkapi:
                            </div>
                            <ul style='margin: 0; padding-left: 20px; font-size: 14px; color: #334155; line-height: 1.8;'>
                                <li><strong>Data Diri Lengkap:</strong> NIK, No. KK, NPWP, BPJS, Alamat KTP &amp; Domisili.</li>
                                <li><strong>Riwayat Pendidikan:</strong> Jenjang, Nama Sekolah/Universitas, Jurusan, &amp; IPK.</li>
                                <li><strong>Pengalaman Kerja:</strong> Perusahaan Terakhir, Posisi, Masa Kerja, &amp; Kontak Referensi.</li>
                                <li><strong>Dokumen Lampiran:</strong> Softcopy KTP, KK, NPWP, Ijazah, Transkrip, &amp; Sertifikat.</li>
                            </ul>
                        </div>

                        {$actionHtml}

                        <p style='font-size: 14px; line-height: 1.6; color: #334155;'>
                            Kelengkapan data ini diperlukan untuk pembaruan data rekrutmen dan mendukung kelancaran proses selanjutnya.
                        </p>

                        <p style='font-size: 14px; line-height: 1.6; color: #334155; margin-bottom: 0;'>
                            Demikian informasi ini kami sampaikan. Apabila ada pertanyaan, silakan menghubungi tim HRD kami. Atas perhatian dan kerja sama Anda, kami ucapkan terima kasih.
                        </p>
                    </td>
                </tr>

                <!-- Footer -->
                " . self::emailFooterHtml() . "
            </table>
        </body>
        </html>
        ";
    }


    public static function bodyEmailHrdSchaduled($data)
    {
        $namaUser       = htmlspecialchars($data->nama_user ?? 'User');
        $namaKandidat   = htmlspecialchars($data->nama_kandidat ?? 'Candidate');
        $divisi         = htmlspecialchars($data->divisi ?? '-');
        $posisi         = htmlspecialchars($data->posisi ?? self::posisiLabelInternal($data));
        $cabang         = htmlspecialchars($data->cabang ?? '-');
        $jenisInterview = htmlspecialchars($data->jenis_interview ?? '-');
        $catatan        = $data->catatan_interview ?? '-'; // TinyMCE content (HTML)
        $tglInterview   = isset($data->tgl_interview) ? \Carbon\Carbon::parse($data->tgl_interview)->locale('id')->translatedFormat('l, d F Y H:i') : '-';

        return "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='utf-8'>
            <title>Jadwal Interview Kandidat - PT Inti Surya Laboratorium</title>
        </head>
        <body style='font-family: \"Helvetica Neue\", Helvetica, Arial, sans-serif; background-color: #f8fafc; margin: 0; padding: 30px 0; color: #334155;'>
            <table align='center' border='0' cellpadding='0' cellspacing='0' width='600' style='background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);'>
                <!-- Header -->
                " . self::emailHeaderHtml() . "

                <!-- Status Banner -->
                <tr>
                    <td style='padding: 0;'>
                        <div style='background-color: #e0f2fe; border-left: 4px solid #0284c7; padding: 14px 32px;'>
                            <span style='font-size: 13px; font-weight: 700; color: #0369a1; text-transform: uppercase; letter-spacing: 0.5px;'>&#9432; Jadwal Interview Telah Dibuat</span>
                        </div>
                    </td>
                </tr>

                <!-- Content -->
                <tr>
                    <td style='padding: 32px;'>
                        <p style='font-size: 14px; margin-top: 0; color: #0f172a;'>Yth. <strong>Tim HRD</strong>,</p>

                        <p style='font-size: 14px; line-height: 1.6; color: #334155;'>
                            Melalui email ini kami informasikan bahwa User (<strong>Bapak/Ibu {$namaUser}</strong>) telah selesai menjadwalkan <strong>Interview User</strong> untuk kandidat di bawah ini.
                        </p>

                        <!-- Candidate Info Box -->
                        <div style='background-color: #f1f5f9; border-left: 4px solid #2563eb; border-radius: 4px; padding: 18px; margin: 20px 0;'>
                            <div style='font-size: 13px; font-weight: 700; color: #1e293b; margin-bottom: 10px; text-transform: uppercase; letter-spacing: 0.5px;'>
                                Informasi Kandidat
                            </div>
                            <table border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size: 14px;'>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600; width: 140px;'>Nama Kandidat</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 700;'>{$namaKandidat}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Divisi</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$divisi}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Posisi</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$posisi}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Cabang</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$cabang}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Tanggal Interview</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$tglInterview} WIB</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Tipe Interview</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 600; text-transform: capitalize;'>{$jenisInterview}</td>
                                </tr>
                            </table>
                        </div>

                        <div style='margin-top: 20px;'>
                            <strong style='font-size: 14px; color: #475569;'>Catatan / Pesan Tambahan:</strong>
                            <div style='font-size: 14px; line-height: 1.6; color: #334155; background-color: #fff; border: 1px solid #e2e8f0; padding: 12px; border-radius: 4px; margin-top: 6px;'>
                                {$catatan}
                            </div>
                        </div>

                        <p style='font-size: 14px; line-height: 1.6; color: #334155; margin-bottom: 0; margin-top: 24px;'>
                            Mohon bantuan Tim HRD untuk menindaklanjuti penyiapan proses selanjutnya, baik berupa pembuatan tautan (link) Google Meet maupun penyiapan ruangan yang akan digunakan untuk proses Interview User. Atas perhatian dan kerja sama yang baik, kami ucapkan terima kasih.
                        </p>
                    </td>
                </tr>

                <!-- Footer -->
                " . self::emailFooterHtml() . "
            </table>
        </body>
        </html>
        ";
    }

    /**
     * Email notifikasi hasil interview user ke HRD
     */
    static function bodyEmailHasilInterviewUser(
        $recruitment,
        $pr,
        $interview,
        $decision,
        array $assessmentAttachments = [],
        array $candidateDocumentAttachments = []
    ) {
        try {
            //code...

            $profile = \Illuminate\Support\Facades\DB::table('candidate_profiles')
                ->where('new_recruitment_id', $recruitment->id)->first();

            $educations = \Illuminate\Support\Facades\DB::table('candidate_educations')
                ->where('new_recruitment_id', $recruitment->id)
                ->where('is_active', 1)->get();

            $medicalInfo = \Illuminate\Support\Facades\DB::table('candidate_medical_informations')
                ->where('new_recruitment_id', $recruitment->id)
                ->first();

            $photoUrl = self::recruitmentPhotoForEmail($recruitment);

            $birthDate = $recruitment->tanggal_lahir ?? null;
            $shioElemen = \App\Helpers\ShioElemenHelper::resolve(
                $birthDate,
                $recruitment->shio ?? null,
                $recruitment->elemen ?? null
            );

            $formatDateId = function ($dateStr) {
                if (empty($dateStr) || $dateStr === '-' || $dateStr === '0000-00-00') return '-';
                try {
                    return \Carbon\Carbon::parse($dateStr)->locale('id')->isoFormat('D MMMM YYYY');
                } catch (\Exception $e) {
                    return $dateStr;
                }
            };

            $posisiInternal = HrdEmailViewData::getNamaJabatan($recruitment);

            $dataCv = (object) array_merge(
                $recruitment ? $recruitment->toArray() : [],
                $profile ? (array)$profile : [],
                [
                    'nama_cabang' => $pr->detailCabang->nama_cabang ?? $pr->lokasi_penempatan_cabang ?? '-',
                    'posisi_di_lamar' => $posisiInternal,
                    'nama_jabatan' => $posisiInternal,
                    'status_nikah' => $profile->status_pernikahan ?? null,
                    'bpjs_kesehatan' => $profile->no_bpjs_ks ?? null,
                    'bpjs_ketenagakerjaan' => $profile->no_bpjs_tk ?? null,
                    'alamat_domisili' => $profile->alamat_domisili ?? null,
                    'alamat_ktp' => $profile->alamat_ktp ?? null,
                    'no_hp' => $recruitment->no_telepon ?? null,
                    'gender' => $recruitment->jenis_kelamin ?? null,
                    'tgl_nikah' => $formatDateId($recruitment->tgl_nikah ?? null),
                    'tanggal_lahir' => $formatDateId($recruitment->tanggal_lahir ?? null),
                    'tgl_exp_identitas' => $formatDateId($recruitment->tgl_exp_identitas ?? null),
                    'shio' => $shioElemen['shio'] ?? null,
                    'elemen' => $shioElemen['elemen'] ?? null,
                ]
            );

            $pendidikan = $educations->map(function ($ed) {
                return [
                    'jenjang' => $ed->jenjang_pendidikan,
                    'institusi' => $ed->nama_institusi,
                    'jurusan' => $ed->jurusan,
                    'tahun_masuk' => $ed->tahun_masuk,
                    'tahun_lulus' => $ed->tahun_lulus,
                ];
            })->toArray();

            $pengalamanKerja = is_string($recruitment->pengalaman_kerja) ? json_decode($recruitment->pengalaman_kerja, true) : ($recruitment->pengalaman_kerja ?? []);
            if (is_array($pengalamanKerja)) {
                foreach ($pengalamanKerja as &$pk) {
                    if (isset($pk['mulai_kerja'])) $pk['mulai_kerja'] = $formatDateId($pk['mulai_kerja']);
                    if (isset($pk['akhir_kerja'])) $pk['akhir_kerja'] = $formatDateId($pk['akhir_kerja']);
                }
            }

            $skill = is_string($recruitment->skill) ? json_decode($recruitment->skill, true) : ($recruitment->skill ?? []);
            $referensiList = \App\Services\HrdEmailViewData::normalizePersonReferenceList($recruitment->referensi ?? null);
            $rekomendasiList = \App\Services\HrdEmailViewData::normalizePersonRekomendasiList($recruitment->rekomendasi ?? null);

            $hrdInterview = \Illuminate\Support\Facades\DB::table('recruitment_interviews')
                ->where('new_recruitment_id', $recruitment->id)
                ->where('stage', 'hrd')
                ->where('is_active', 1)
                ->orderBy('id', 'desc')
                ->first();

            $cv = [
                'data' => $dataCv,
                'profile' => $profile,
                'medicalInfo' => $medicalInfo,
                'photoUrl' => $photoUrl,
                'pendidikan' => $pendidikan,
                'pengalamanKerja' => $pengalamanKerja,
                'skills' => $skill,
                'skillBahasa' => \App\Services\HrdEmailViewData::decodeJsonField($recruitment->skill_bahasa ?? null),
                'minat' => \App\Services\HrdEmailViewData::decodeJsonField($recruitment->minat ?? null),
                'organisasi' => \App\Services\HrdEmailViewData::decodeJsonField($recruitment->organisasi ?? null),
                'referensi' => $referensiList,
                'rekomendasi' => $rekomendasiList,
                'sertifikat' => \App\Services\HrdEmailViewData::decodeJsonField($recruitment->sertifikat ?? null),
                'kursus' => \App\Services\HrdEmailViewData::decodeJsonField($recruitment->kursus ?? null),
                'salaryFormatted' => \App\Services\HrdEmailViewData::formatRupiah($recruitment->salary_user ?? null),
                'tanggalJoinFormatted' => HrdEmailViewData::resolveTanggalJoin($recruitment, $interview, $hrdInterview),
            ];

            $umur = '-';
            if (!empty($birthDate)) {
                try {
                    $umur = \Carbon\Carbon::parse($birthDate)->age;
                } catch (\Exception $e) {
                    $umur = $recruitment->umur ?? $recruitment->usia ?? '-';
                }
            } elseif (!empty($recruitment->umur ?? $recruitment->usia ?? null)) {
                $umur = $recruitment->umur ?? $recruitment->usia;
            }

            $alamat = trim((string) ($profile->alamat_domisili ?? $recruitment->alamat_domisili ?? $recruitment->alamat_ktp ?? ''));
            $kota = trim((string) ($profile->kota_domisili ?? ''));
            $provinsi = trim((string) ($profile->provinsi_domisili ?? ''));
            if ($alamat !== '' && $kota !== '' && stripos($alamat, $kota) === false) {
                $alamat .= ', ' . $kota;
            }
            if ($alamat !== '' && $provinsi !== '' && stripos($alamat, $provinsi) === false) {
                $alamat .= ', ' . $provinsi;
            }
            if ($alamat === '') {
                $alamat = '-';
            }

            $candidateInfo = (object) [
                'nama_lengkap' => $recruitment->nama_lengkap ?? '-',
                'shio' => $shioElemen['shio'] ?? '-',
                'elemen' => $shioElemen['elemen'] ?? '-',
                'nama_jabatan' => $posisiInternal,
                'umur' => $umur,
                'alamat' => $alamat,
            ];

            $contact = \App\Services\HrdEmailViewData::contactLine((object) [
                'no_hp' => $recruitment->no_telepon ?? null,
                'email' => $recruitment->email ?? null,
            ]);

            if (empty($assessmentAttachments)) {
                $assessmentAttachments = app(GenerateAssessmentDocumentService::class)
                    ->listAttachmentLabels((int) $recruitment->id);
            }

            if (empty($candidateDocumentAttachments)) {
                $candidateDocumentAttachments = app(CandidateDocumentAttachmentService::class)
                    ->listAttachmentLabels((int) $recruitment->id);
            }

            return view('TemplateEmail.ats.hasil-interview-user', [
                'recruitment' => $recruitment,
                'pr' => $pr,
                'interview' => $interview,
                'hrdInterview' => $hrdInterview,
                'decision' => $decision,
                'candidateInfo' => $candidateInfo,
                'contact' => $contact,
                'photoUrl' => $photoUrl,
                'aiMatchingReason' => self::resolveAiMatchingReason($recruitment),
                'assessmentAttachments' => $assessmentAttachments,
                'candidateDocumentAttachments' => $candidateDocumentAttachments,
                'cv' => $cv,
                'btn' => self::directorDecisionButtons($recruitment),
            ])->render();
        } catch (\Throwable $th) {
            throw $th;
        }
    }

    /**
     * Email Template to Candidate for User Interview Schedule & Location / Link
     *
     * @param object $data
     * @return string
     */
    public static function bodyEmailUserInterviewCandidate($data)
    {
        $namaKandidat   = htmlspecialchars($data->nama_kandidat ?? 'Candidate');
        $posisi         = htmlspecialchars(self::posisiLabelCandidate($data));
        $jenisInterview = htmlspecialchars($data->jenis_interview ?? '-');
        $linkGmeet      = htmlspecialchars($data->link_gmeet ?? '');
        $ruangan        = htmlspecialchars($data->ruangan_interview ?? 'Office Room');
        $catatan        = $data->catatan ?? '';
        $tglInterview   = $data->tgl_interview ?? '-';

        $jenisTypeStr = strtolower(strip_tags($data->jenis_interview ?? 'online'));

        $detailLocationHtml = "";
        if ($jenisTypeStr === 'online') {
            $detailLocationHtml = "
            <tr>
                <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Link Google Meet</td>
                <td style='padding: 5px 0; color: #0284c7; font-weight: 600;'><a href='{$linkGmeet}' target='_blank' style='color: #2563eb;'>{$linkGmeet}</a></td>
            </tr>";
        } else {
            $detailLocationHtml = "
            <tr>
                <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Ruangan Interview</td>
                <td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$ruangan}</td>
            </tr>";
        }

        $catatanHtml = "";
        if (!empty($catatan)) {
            $catatanHtml = "
            <div style='margin-top: 20px;'>
                <strong style='font-size: 14px; color: #475569;'>Catatan / Pesan Tambahan:</strong>
                <div style='font-size: 14px; line-height: 1.6; color: #334155; background-color: #fff; border: 1px solid #e2e8f0; padding: 12px; border-radius: 4px; margin-top: 6px;'>
                    {$catatan}
                </div>
            </div>";
        }

        $greeting = self::candidateGreetingHtml($data, $data->nama_kandidat ?? $data->nama_lengkap ?? 'Candidate');

        return "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='utf-8'>
            <title>Undangan User Interview - PT Inti Surya Laboratorium</title>
        </head>
        <body style='font-family: \"Helvetica Neue\", Helvetica, Arial, sans-serif; background-color: #f8fafc; margin: 0; padding: 30px 0; color: #334155;'>
            <table align='center' border='0' cellpadding='0' cellspacing='0' width='600' style='background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);'>
                <!-- Header -->
                " . self::emailHeaderHtml() . "

                <!-- Status Banner -->
                <tr>
                    <td style='padding: 0;'>
                        <div style='background-color: #e0f2fe; border-left: 4px solid #0284c7; padding: 14px 32px;'>
                            <span style='font-size: 13px; font-weight: 700; color: #0369a1; text-transform: uppercase; letter-spacing: 0.5px;'>&#9432; Undangan User Interview</span>
                        </div>
                    </td>
                </tr>

                <!-- Content -->
                <tr>
                    <td style='padding: 32px;'>
                        {$greeting}

                        <p style='font-size: 14px; line-height: 1.6; color: #334155;'>
                            Sehubungan dengan proses seleksi penerimaan karyawan untuk posisi <strong>{$posisi}</strong> di PT Inti Surya Laboratorium, kami mengundang Anda untuk mengikuti sesi <strong>User Interview</strong> yang telah dijadwalkan sebagai berikut:
                        </p>

                        <!-- Candidate Info Box -->
                        <div style='background-color: #f1f5f9; border-left: 4px solid #2563eb; border-radius: 4px; padding: 18px; margin: 20px 0;'>
                            <div style='font-size: 13px; font-weight: 700; color: #1e293b; margin-bottom: 10px; text-transform: uppercase; letter-spacing: 0.5px;'>
                                Detail Jadwal Interview
                            </div>
                            <table border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size: 14px;'>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600; width: 150px;'>Nama Kandidat</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 700;'>{$namaKandidat}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Posisi</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$posisi}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Tanggal Interview</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$tglInterview}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Tipe Interview</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 600; text-transform: capitalize;'>{$jenisInterview}</td>
                                </tr>
                                {$detailLocationHtml}
                            </table>
                        </div>

                        <p style='font-size: 14px; line-height: 1.6; color: #334155; margin-bottom: 0; margin-top: 24px;'>
                            Mohon konfirmasi kehadiran Anda dan harap mempersiapkan diri dengan baik sebelum waktu interview dimulai. Atas perhatian dan kerja samanya, kami ucapkan terima kasih.
                        </p>
                    </td>
                </tr>

                <!-- Footer -->
                " . self::emailFooterHtml() . "
            </table>
        </body>
        </html>
        ";
    }

    /**
     * Email Template to Requesting User for User Interview Schedule & Location / Link
     *
     * @param object $data
     * @return string
     */
    public static function bodyEmailUserInterviewUserNotif($data)
    {
        $namaUser       = htmlspecialchars($data->nama_user ?? 'User');
        $namaKandidat   = htmlspecialchars($data->nama_kandidat ?? 'Candidate');
        $noRequest      = htmlspecialchars($data->no_request ?? '-');
        $posisi         = htmlspecialchars(self::posisiLabelInternal($data));
        $jenisInterview = htmlspecialchars($data->jenis_interview ?? '-');
        $linkGmeet      = htmlspecialchars($data->link_gmeet ?? '');
        $ruangan        = htmlspecialchars($data->ruangan_interview ?? 'Office Room');
        $catatan        = $data->catatan ?? '';
        $tglInterview   = $data->tgl_interview ?? '-';

        $jenisTypeStr = strtolower(strip_tags($data->jenis_interview ?? 'online'));

        $detailLocationHtml = "";
        if ($jenisTypeStr === 'online') {
            $detailLocationHtml = "
            <tr>
                <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Link Google Meet</td>
                <td style='padding: 5px 0; color: #0284c7; font-weight: 600;'><a href='{$linkGmeet}' target='_blank' style='color: #2563eb;'>{$linkGmeet}</a></td>
            </tr>";
        } else {
            $detailLocationHtml = "
            <tr>
                <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Ruangan Interview</td>
                <td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$ruangan}</td>
            </tr>";
        }

        $catatanHtml = "";
        if (!empty($catatan)) {
            $catatanHtml = "
            <div style='margin-top: 20px;'>
                <strong style='font-size: 14px; color: #475569;'>Catatan / Pesan Tambahan:</strong>
                <div style='font-size: 14px; line-height: 1.6; color: #334155; background-color: #fff; border: 1px solid #e2e8f0; padding: 12px; border-radius: 4px; margin-top: 6px;'>
                    {$catatan}
                </div>
            </div>";
        }

        $greeting = self::internalGreetingHtml($data->nama_user ?? 'User');

        return "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='utf-8'>
            <title>Pemberitahuan User Interview - PT Inti Surya Laboratorium</title>
        </head>
        <body style='font-family: \"Helvetica Neue\", Helvetica, Arial, sans-serif; background-color: #f8fafc; margin: 0; padding: 30px 0; color: #334155;'>
            <table align='center' border='0' cellpadding='0' cellspacing='0' width='600' style='background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);'>
                <!-- Header -->
                " . self::emailHeaderHtml() . "

                <!-- Status Banner -->
                <tr>
                    <td style='padding: 0;'>
                        <div style='background-color: #e0f2fe; border-left: 4px solid #0284c7; padding: 14px 32px;'>
                            <span style='font-size: 13px; font-weight: 700; color: #0369a1; text-transform: uppercase; letter-spacing: 0.5px;'>&#9432; Sarana User Interview Telah Disediakan</span>
                        </div>
                    </td>
                </tr>

                <!-- Content -->
                <tr>
                    <td style='padding: 32px;'>
                        {$greeting}

                        <p style='font-size: 14px; line-height: 1.6; color: #334155;'>
                            Melalui email ini kami informasikan bahwa sarana/ruangan untuk sesi <strong>User Interview</strong> kandidat pada Personnel Request Anda (No. Request: <strong>{$noRequest}</strong>) telah disiapkan:
                        </p>

                        <!-- Candidate Info Box -->
                        <div style='background-color: #f1f5f9; border-left: 4px solid #2563eb; border-radius: 4px; padding: 18px; margin: 20px 0;'>
                            <div style='font-size: 13px; font-weight: 700; color: #1e293b; margin-bottom: 10px; text-transform: uppercase; letter-spacing: 0.5px;'>
                                Informasi Sesi Interview
                            </div>
                            <table border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size: 14px;'>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600; width: 150px;'>No. Request</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 700;'>{$noRequest}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Nama Kandidat</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 700;'>{$namaKandidat}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Posisi</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$posisi}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Tanggal Interview</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$tglInterview}</td>
                                </tr>
                                <tr>
                                    <td style='padding: 5px 0; color: #475569; font-weight: 600;'>Tipe Interview</td>
                                    <td style='padding: 5px 0; color: #0f172a; font-weight: 600; text-transform: capitalize;'>{$jenisInterview}</td>
                                </tr>
                                {$detailLocationHtml}
                            </table>
                        </div>

                        {$catatanHtml}

                        <p style='font-size: 14px; line-height: 1.6; color: #334155; margin-bottom: 0; margin-top: 24px;'>
                            Demikian pemberitahuan ini disampaikan. Atas perhatian dan kerjasamanya, kami ucapkan terima kasih.
                        </p>
                    </td>
                </tr>

                <!-- Footer -->
                " . self::emailFooterHtml() . "
            </table>
        </body>
        </html>
        ";
    }

    /**
     * Email ke stakeholder (user requester / inspector): kandidat dimigrasikan & akan mulai bekerja.
     *
     * @param object $data { nama_user, nama_kandidat, no_request, posisi_jabatan, nik_karyawan, tgl_mulai_kerja, status_karyawan, cabang, departemen, gaji_pokok, tunjangan_kerja, potongan_bpjs_kes, potongan_bpjs_tk, pot_pph21, pencadangan_upah, processed_by, processed_at }
     */
    public static function bodyEmailEmployeeMigratedNotifStakeholder($data)
    {
        $namaKandidat = htmlspecialchars($data->nama_kandidat ?? 'Kandidat');
        $noRequest = htmlspecialchars($data->no_request ?? '-');
        $posisi = htmlspecialchars($data->posisi_jabatan ?? '-');
        $nik = htmlspecialchars($data->nik_karyawan ?? '-');
        $tglMulai = htmlspecialchars($data->tgl_mulai_kerja ?? '-');
        $status = htmlspecialchars($data->status_karyawan ?? '-');
        $cabang = htmlspecialchars($data->cabang ?? '-');
        $departemen = htmlspecialchars($data->departemen ?? '-');
        $processedAt = htmlspecialchars($data->processed_at ?? '-');
        $gajiPokok = $data->gaji_pokok ?? null;
        $tunjangan = $data->tunjangan_kerja ?? null;
        $total = is_numeric($gajiPokok) && is_numeric($tunjangan) ? $gajiPokok + $tunjangan : null;
        $gajiFormatted = HrdEmailViewData::formatRupiah($gajiPokok);
        $tunjanganFormatted = HrdEmailViewData::formatRupiah($tunjangan);
        $totalFormatted = HrdEmailViewData::formatRupiah($total);
        $deductionRows = self::buildSalaryDeductionEmailRows($data);
        $greeting = self::internalGreetingHtml($data->nama_user ?? 'User');

        $atasanLangsung = htmlspecialchars($data->atasan_langsung ?? '-');

        $statusAwal = htmlspecialchars($data->status_awal ?? '-');
        $tanggalMulaiKerja = htmlspecialchars($data->tanggal_mulai_kerja ?? '-');
        $tanggalBerakhirKontrak = htmlspecialchars($data->tanggal_berakhir_kontrak ?? '-');
        $durasiKontrak = htmlspecialchars($data->durasi_kontrak ?? '-');

        $gajiPokok = htmlspecialchars($data->gaji_pokok ?? '-');
        $totalGaji = htmlspecialchars($data->total_gaji ?? '-');
        $gajiBerlakuMulai = htmlspecialchars($data->gaji_berlaku_mulai ?? '-');

        // Nominal kosong/0 (termasuk "Rp 0") tidak ditampilkan barisnya.
        $optionalNominalRow = function (string $label, $value): string {
            $value = htmlspecialchars((string) ($value ?? ''));
            if ((int) preg_replace('/\D/', '', $value) <= 0) {
                return '';
            }

            return "<tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>{$label}</td><td style='padding: 5px 0; color: #0f172a; font-weight: 700;'>{$value}</td></tr>";
        };
        $tunjanganKerjaRow = $optionalNominalRow('Tunjangan Kerja', $data->tunjangan_kerja ?? '-');
        $potonganBpjsKsRow = $optionalNominalRow('Potongan BPJS KS', $data->potongan_bpjs_ks ?? '-');
        $potonganBpjsTkRow = $optionalNominalRow('Potongan BPJS TK', $data->potongan_bpjs_tk ?? '-');
        $potonganPph21Row = $optionalNominalRow('Potongan PPH 21', $data->potongan_pph21 ?? '-');
        $pencadanganUpahRow = $optionalNominalRow('Pencadangan Upah', $data->pencadangan_upah ?? '-');

        return "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='utf-8'>
            <title>Pemberitahuan Sistem — Kandidat Akan Bergabung - PT Inti Surya Laboratorium</title>
        </head>
        <body style='font-family: \"Helvetica Neue\", Helvetica, Arial, sans-serif; background-color: #f8fafc; margin: 0; padding: 30px 0; color: #334155;'>
            <table align='center' border='0' cellpadding='0' cellspacing='0' width='600' style='background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);'>
                " . self::emailStakeholderSystemHeaderHtml() . "
                <tr>
                    <td style='padding: 0;'>
                        <div style='background-color: #dcfce7; border-left: 4px solid #16a34a; padding: 14px 32px;'>
                            <span style='font-size: 13px; font-weight: 700; color: #15803d; text-transform: uppercase; letter-spacing: 0.5px;'>&#10003; Pemberitahuan — Kandidat Akan Bergabung</span>
                        </div>
                    </td>
                </tr>
                <tr>
                    <td style='padding: 32px;'>
                        {$greeting}
                        <p style='font-size: 14px; line-height: 1.75; color: #334155; margin-top: 0;'>
                            Dengan hormat, melalui pemberitahuan sistem ini kami informasikan bahwa proses rekrutmen untuk personnel request
                            <strong>{$noRequest}</strong> telah mencapai tahap penempatan karyawan.
                        </p>
                        <p style='font-size: 14px; line-height: 1.75; color: #334155;'>
                            <strong>{$namaKandidat}</strong> telah terdaftar sebagai bagian dari <strong>PT Inti Surya Laboratorium</strong>
                            dan dijadwalkan <strong>mulai bekerja pada {$tglMulai}</strong>, dengan rincian penempatan sebagai berikut.
                        </p>
                        <div style='background-color: #f1f5f9; border-left: 4px solid #2563eb; border-radius: 4px; padding: 18px; margin: 20px 0;'>
                            <div style='font-size: 13px; font-weight: 700; color: #1e293b; margin-bottom: 10px; text-transform: uppercase; letter-spacing: 0.5px;'>
                                Ringkasan Penempatan
                            </div>
                            <table border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size: 14px;'>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600; width: 180px;'>Nama</td><td style='padding: 5px 0; color: #0f172a; font-weight: 700;'>{$namaKandidat}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>No. Personnel Request</td><td style='padding: 5px 0; color: #2563eb; font-weight: 700;'>{$noRequest}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Jabatan / Posisi</td><td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$posisi}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>NIK Karyawan</td><td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$nik}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Tanggal Mulai Bekerja</td><td style='padding: 5px 0; color: #15803d; font-weight: 700;'>{$tglMulai}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Status Awal</td><td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$status}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Cabang Penempatan</td><td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$cabang}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Departemen</td><td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$departemen}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Waktu Pencatatan Sistem</td><td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$processedAt}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Atasan Langsung</td><td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$atasanLangsung}</td></tr>
                            </table>
                        </div>
                        <div style='background-color: #f1f5f9; border-left: 4px solid #2563eb; border-radius: 4px; padding: 18px; margin: 20px 0;'>
                            <div style='font-size: 13px; font-weight: 700; color: #1e293b; margin-bottom: 10px; text-transform: uppercase; letter-spacing: 0.5px;'>
                            Informasi Hubungan Kerja
                            </div>
                            <table border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size: 14px;'>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600; width: 180px;'>Status Awal</td><td style='padding: 5px 0; color: #0f172a; font-weight: 700;'>{$statusAwal}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Tanggal Mulai Kerja</td><td style='padding: 5px 0; color: #2563eb; font-weight: 700;'>{$tanggalMulaiKerja}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Tanggal Berakhir Kontrak</td><td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$tanggalBerakhirKontrak}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Durasi Kontrak</td><td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$durasiKontrak}</td></tr>
                            </table>
                        </div>
                        <div style='background-color: #f1f5f9; border-left: 4px solid #2563eb; border-radius: 4px; padding: 18px; margin: 20px 0;'>
                            <div style='font-size: 13px; font-weight: 700; color: #1e293b; margin-bottom: 10px; text-transform: uppercase; letter-spacing: 0.5px;'>
                            Ringkasan Gaji
                            </div>
                            <table border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size: 14px;'>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600; width: 180px;'>Gaji Pokok</td><td style='padding: 5px 0; color: #0f172a; font-weight: 700;'>{$gajiPokok}</td></tr>
                                {$tunjanganKerjaRow}
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Total Gaji</td><td style='padding: 5px 0; color: #0f172a; font-weight: 700;'>{$totalGaji}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Gaji Berlaku Mulai</td><td style='padding: 5px 0; color: #0f172a; font-weight: 700;'>{$gajiBerlakuMulai}</td></tr>
                                {$potonganBpjsKsRow}
                                {$potonganBpjsTkRow}
                                {$potonganPph21Row}
                                {$pencadanganUpahRow}
                            </table>
                        </div>
                        <div style='background-color: #f1f5f9; border-left: 4px solid #2563eb; border-radius: 4px; padding: 18px; margin: 20px 0;'>
                            <div style='font-size: 13px; font-weight: 700; color: #1e293b; margin-bottom: 10px; text-transform: uppercase; letter-spacing: 0.5px;'>
                                Ringkasan Gaji
                            </div>
                            <table border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size: 14px;'>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600; width: 180px;'>Gaji Pokok</td><td style='padding: 5px 0; color: #0f172a;'>{$gajiFormatted}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Tunjangan Kerja</td><td style='padding: 5px 0; color: #0f172a;'>{$tunjanganFormatted}</td></tr>
                                <tr><td style='padding: 8px 0 5px; border-top: 1px solid #cbd5e1; color: #0f172a; font-weight: 700;'>Total Gaji</td><td style='padding: 8px 0 5px; border-top: 1px solid #cbd5e1; color: #0f172a; font-weight: 700;'>{$totalFormatted}</td></tr>
                                {$deductionRows}
                            </table>
                        </div>
                        <p style='font-size: 14px; line-height: 1.75; color: #64748b; margin-bottom: 0;'>
                            Informasi ini disampaikan untuk keperluan koordinasi internal terkait personnel request yang Bapak/Ibu ajukan.
                            Demikian pemberitahuan ini kami sampaikan. Atas perhatian dan kerja samanya, kami ucapkan terima kasih.
                        </p>
                    </td>
                </tr>
                " . self::emailStakeholderSystemFooterHtml() . "
            </table>
        </body>
        </html>
        ";
    }

    /**
     * Email ke stakeholder: kandidat hired divoid (batal masuk).
     *
     * @param object $data { nama_user, nama_kandidat, no_request, posisi, void_reason, void_by, void_at }
     */
    public static function bodyEmailHiredVoidNotifStakeholder($data)
    {
        $namaKandidat = htmlspecialchars($data->nama_kandidat ?? 'Kandidat');
        $noRequest = htmlspecialchars($data->no_request ?? '-');
        $posisi = htmlspecialchars($data->posisi ?? '-');
        $reason = htmlspecialchars($data->void_reason ?? '-');
        $voidAt = htmlspecialchars($data->void_at ?? '-');
        $greeting = self::internalGreetingHtml($data->nama_user ?? 'User');

        return "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='utf-8'>
            <title>Pemberitahuan Sistem — Pembatalan Proses Bergabung - PT Inti Surya Laboratorium</title>
        </head>
        <body style='font-family: \"Helvetica Neue\", Helvetica, Arial, sans-serif; background-color: #f8fafc; margin: 0; padding: 30px 0; color: #334155;'>
            <table align='center' border='0' cellpadding='0' cellspacing='0' width='600' style='background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);'>
                " . self::emailStakeholderSystemHeaderHtml() . "
                <tr>
                    <td style='padding: 0;'>
                        <div style='background-color: #fee2e2; border-left: 4px solid #dc2626; padding: 14px 32px;'>
                            <span style='font-size: 13px; font-weight: 700; color: #b91c1c; text-transform: uppercase; letter-spacing: 0.5px;'>&#9888; Pemberitahuan — Pembatalan Proses Bergabung</span>
                        </div>
                    </td>
                </tr>
                <tr>
                    <td style='padding: 32px;'>
                        {$greeting}
                        <p style='font-size: 14px; line-height: 1.75; color: #334155; margin-top: 0;'>
                            Dengan hormat, melalui pemberitahuan sistem ini kami informasikan bahwa kandidat berikut
                            <strong>tidak melanjutkan proses untuk bergabung</strong> ke PT Inti Surya Laboratorium
                            terkait personnel request <strong>{$noRequest}</strong>.
                        </p>
                        <p style='font-size: 14px; line-height: 1.75; color: #334155;'>
                            Status proses bergabung kandidat dicatat sebagai <strong>pembatalan (void)</strong> pada sistem rekrutmen.
                            Kandidat tidak akan dijadwalkan mulai bekerja dan tidak terdaftar sebagai karyawan.
                        </p>
                        <div style='background-color: #f1f5f9; border-left: 4px solid #dc2626; border-radius: 4px; padding: 18px; margin: 20px 0;'>
                            <div style='font-size: 13px; font-weight: 700; color: #1e293b; margin-bottom: 10px; text-transform: uppercase; letter-spacing: 0.5px;'>
                                Ringkasan
                            </div>
                            <table border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size: 14px;'>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600; width: 160px;'>Nama</td><td style='padding: 5px 0; color: #0f172a; font-weight: 700;'>{$namaKandidat}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>No. Personnel Request</td><td style='padding: 5px 0; color: #2563eb; font-weight: 700;'>{$noRequest}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Posisi Lamaran</td><td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$posisi}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Keterangan</td><td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$reason}</td></tr>
                                <tr><td style='padding: 5px 0; color: #475569; font-weight: 600;'>Waktu Pencatatan Sistem</td><td style='padding: 5px 0; color: #0f172a; font-weight: 600;'>{$voidAt}</td></tr>
                            </table>
                        </div>
                        <p style='font-size: 14px; line-height: 1.75; color: #64748b; margin-bottom: 0;'>
                            Informasi ini disampaikan untuk penyesuaian perencanaan kebutuhan personel terkait request yang Bapak/Ibu ajukan.
                            Demikian pemberitahuan ini kami sampaikan. Atas perhatian dan kerja samanya, kami ucapkan terima kasih.
                        </p>
                    </td>
                </tr>
                " . self::emailStakeholderSystemFooterHtml() . "
            </table>
        </body>
        </html>
        ";
    }

    /**
     * Professional Email Template for Candidate Salary Offer Approval (Permohonan Persetujuan Offering Salary)
     * 
     * @param object $data
     * @param object|null $btn
     * @param string|null $mark
     * @return string
     */
    public static function bodyEmailSallaryOffer($data, $btn = null, $mark = 'Offering Salary')
    {
        // $data isinya adalah new_recruitment, dikirim dari controller
        if ($data == null) {
            return '';
        }

        if ($btn === null && !empty($data->token_approval)) {
            $btn = self::buildSalaryDecisionButtons($data);
        }

        return view('TemplateEmail.hrd.permohonan-persetujuan-salary-offer', [
            'data'    => $data,
            'btn'     => $btn,
            'mark'    => $mark,
            'contact' => OfferingSalaryEmail::contactLine($data),

            // cv diambil dari data CandidateProfile dan relasi2 tabel candidate lain
            'cv'      => OfferingSalaryEmail::prepareCvData($data),
        ])->render();
    }
}
