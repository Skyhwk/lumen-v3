<style>
    body {
        font-family: calibri, sans-serif;
        font-size: 11pt;
        color: #111;
        line-height: 1.35;
        text-align: justify;
    }
    p { margin: 0 0 3mm; }
    .field-line { width: 100%; border-collapse: collapse; margin-bottom: 2mm; }
    .field-line td { padding: 0.4mm 0; vertical-align: top; }
    .field-label { width: 48mm; white-space: nowrap; }
    .field-sep { width: 4mm; }
    .note { font-size: 9pt; font-style: italic; margin: 0 0 3mm; }
    .perihal-row {
        width: 100%;
        border-collapse: collapse;
        margin: 1.5mm 0 4mm;
    }
    .perihal-row td { padding: 0; vertical-align: top; }
    .perihal-key {
        width: 18mm;
        white-space: nowrap;
        font-weight: bold;
        font-size: 11pt;
    }
    .perihal-sep { width: 4mm; font-weight: bold; }
    .perihal-value {
        font-weight: bold;
        text-decoration: underline;
        font-size: 11pt;
    }
    .perihal-note {
        width: 50mm;
        font-size: 5pt;
        font-style: italic;
        line-height: 1.25;
        text-align: left;
        padding-left: 3mm !important;
        color: #222;
    }
    .hand-table {
        width: 100%;
        border-collapse: collapse;
        margin: 2mm 0 4mm;
    }
    .hand-table th, .hand-table td {
        border: 0.4px solid #333;
        padding: 2.4mm 2mm;
        font-size: 10pt;
        text-align: center;
    }
    .hand-table th { font-weight: bold; background: #f3f3f3; }
    .hand-table td { height: 9mm; }
    .section { margin: 3mm 0 2mm; }
    .choice-block { margin: 0 0 2.5mm 4mm; text-align: left; }
    .sign-block {
        margin-left: 0mm;
        margin-top: 6mm;
        margin-right: auto;
        page-break-inside: avoid;
        text-align: center;
        width: 78mm;
        max-width: 78mm;
    }
    .sign-date { margin: 0; text-align: center; }
    .sign-space { height: 40mm; margin: 0; line-height: 1; font-size: 1pt; }
    .sign-name { font-weight: bold; text-decoration: underline; margin: 0; text-align: center; }
    .sign-position { margin: 1mm 0 0 0; font-size: 11pt; text-align: center; }
    .perihal { font-weight: bold; margin-bottom: 3mm; }
</style>

<table class="perihal-row">
    <tr>
        <td class="perihal-key">Perihal</td>
        <td class="perihal-sep">:</td>
        <td class="perihal-value">{{ $perihal ?? 'Pembayaran Ganti Rugi Aset Perusahaan (tanpa Jaminan)' }}</td>
        <td class="perihal-note">
            *coret yang tidak perlu<br>
            (Apabila memilih metode transfer, maka dapat ditujukan ke rekening Bank BCA No. 497-888-1988 a.n. PT Inti Surya Laboratorium)
        </td>
    </tr>
</table>

<p>Saya yang bertanda tangan di bawah ini :</p>
<table class="field-line">
    <tr>
        <td class="field-label">Nama Lengkap / NIK</td>
        <td class="field-sep">:</td>
        <td>{{ $employeeName }} / {{ $employeeNik }}</td>
    </tr>
    <tr>
        <td class="field-label">Divisi / Posisi</td>
        <td class="field-sep">:</td>
        <td>{{ $divisionName }} / {{ $positionName }}</td>
    </tr>
    <tr>
        <td class="field-label">Tempat, Tanggal Lahir</td>
        <td class="field-sep">:</td>
        <td>{{ $ttl }}</td>
    </tr>
    <tr>
        <td class="field-label">Nomor HP</td>
        <td class="field-sep">:</td>
        <td>{{ $hp }}</td>
    </tr>
    <tr>
        <td class="field-label">Alamat Saat Ini</td>
        <td class="field-sep">:</td>
        <td>{{ $alamat }}</td>
    </tr>
</table>

<p>
    Dengan ini menyatakan bahwa saya menerima dan bersedia untuk membayar ganti rugi sebagai bentuk
    pertanggungjawaban saya pada aset perusahaan dengan data-data sebagai berikut :
</p>
<table class="field-line">
    @if(!empty($showNomorSuratTeguran))
    <tr>
        <td class="field-label">Nomor Surat Teguran</td>
        <td class="field-sep">:</td>
        <td>{{ $nomorSuratTeguran }}</td>
    </tr>
    @endif
    @if(!empty($showNomorSuratPeringatan))
    <tr>
        <td class="field-label">Nomor Surat Peringatan</td>
        <td class="field-sep">:</td>
        <td>{{ $nomorSuratPeringatan }}</td>
    </tr>
    @endif
    @if(!empty($showCaseCode))
    <tr>
        <td class="field-label">Case Code</td>
        <td class="field-sep">:</td>
        <td>{{ $caseCode }}</td>
    </tr>
    @endif
    @if(!empty($showNomorBak))
    <tr>
        <td class="field-label">Nomor Berita Acara Kejadian (BAK)</td>
        <td class="field-sep">:</td>
        <td>{{ $nomorBak }}</td>
    </tr>
    @endif
    @if(!empty($showUraianLainnya))
    <tr>
        <td class="field-label">Uraian Ganti Rugi</td>
        <td class="field-sep">:</td>
        <td>{{ $uraianObjekLainnya ?? '-' }}</td>
    </tr>
    @elseif(!empty($showBlokAset))
    <tr>
        <td class="field-label">Jenis Aset / Nomor Aset</td>
        <td class="field-sep">:</td>
        <td>{{ !empty($jenisAsetLine) && $jenisAsetLine !== '-' ? $jenisAsetLine : '................................................' }}</td>
    </tr>
    <!-- <tr>
        <td class="field-label">Jenis Kerusakan Aset</td>
        <td class="field-sep">:</td>
        <td>sebagian / seluruhnya *</td>
    </tr> -->
    @endif
    <tr>
        <td class="field-label">Persentase / Nominal Ganti Rugi</td>
        <td class="field-sep">:</td>
        <td>{{ $persentaseLabel }} / {{ $nominalLabel }} ({{ $nominalTerbilang }})</td>
    </tr>
</table>

<p class="section">
    Adapun pembayaran ganti rugi tersebut akan dibayarkan melalui pengurangan yang bersumber dari : (pilih salah satu)
</p>
@php
    $box = static function ($on): string {
        $on = !empty($on);
        if ($on) {
            return '<svg width="3.2mm" height="3.2mm" viewBox="0 0 12 12" style="vertical-align:middle;"><rect x="0.7" y="0.7" width="10.6" height="10.6" fill="#ffffff" stroke="#000000" stroke-width="1.1"/><polyline points="2.3,6.2 4.9,8.9 9.7,2.7" fill="none" stroke="#000000" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>';
        }

        return '<svg width="3.2mm" height="3.2mm" viewBox="0 0 12 12" style="vertical-align:middle;"><rect x="0.7" y="0.7" width="10.6" height="10.6" fill="#ffffff" stroke="#000000" stroke-width="1.1"/></svg>';
    };
    $fill = static function ($value): string {
        $text = trim((string) ($value ?? ''));

        return $text !== '' ? e($text) : '&nbsp;';
    };
    $labelFill = static function (string $labelBefore, $value, string $labelAfter = '', string $fillWidth = '32mm') use ($fill): string {
        $after = $labelAfter !== ''
            ? '<td style="white-space:nowrap;vertical-align:bottom;padding:0 0 0 0.5mm;font-size:11pt;border:none;">' . e($labelAfter) . '</td>'
            : '';

        return '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;">'
            . '<tr>'
            . '<td style="white-space:nowrap;vertical-align:bottom;padding:0 0.6mm 0 0;font-size:11pt;border:none;">' . e($labelBefore) . '</td>'
            . '<td style="width:' . $fillWidth . ';border-bottom:0.25mm dotted #111;vertical-align:bottom;padding:0 0.6mm;font-size:11pt;border-top:none;border-left:none;border-right:none;">'
            . $fill($value) . '</td>'
            . $after
            . '</tr></table>';
    };
    $cbCell = 'width:5mm;padding:0.45mm 0.8mm 0.45mm 0;vertical-align:middle;border:none;';
    $blkCell = 'padding:0.45mm 0;vertical-align:middle;border:none;font-size:11pt;';
    $indentCell = 'padding:0.35mm 0 0.35mm 7mm;border:none;font-size:11pt;vertical-align:middle;';
    $choiceLine = static function ($checked, string $bodyHtml) use ($box, $cbCell, $blkCell): string {
        return '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:11pt;">'
            . '<tr>'
            . '<td style="' . $cbCell . '">' . $box($checked) . '</td>'
            . '<td style="' . $blkCell . '">' . $bodyHtml . '</td>'
            . '</tr></table>';
    };
@endphp
<table class="choice-block" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:11pt;">
    <tr><td style="{{ $blkCell }}">
        {!! $choiceLine(!empty($checkUpah), $labelFill(
            'Upah (pada upah bulan',
            !empty($checkUpah) && !empty($bulanUpahLabel) ? $bulanUpahLabel : '',
            ')',
            '32mm'
        )) !!}
    </td></tr>
    <tr><td style="{{ $blkCell }}">
        {!! $choiceLine(!empty($checkNonUpah), '<span style="white-space:nowrap;">Non Upah (fee / komisi)</span>') !!}
    </td></tr>
    <tr><td style="{{ $blkCell }}">
        {!! $choiceLine(!empty($checkPribadi), '<span style="white-space:nowrap;">Uang Pribadi (tunai / transfer *)</span>') !!}
    </td></tr>
</table>

<p class="section">Berdasarkan detail informasi di atas, saya akan menyelesaikan pembayaran ganti rugi dengan cara : (pilih salah satu)</p>
<table class="choice-block" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:11pt;">
    <tr><td style="{{ $blkCell }}">
        {!! $choiceLine(!empty($checkPenuh), '<span style="white-space:nowrap;">Secara penuh dengan metode</span>') !!}
    </td></tr>
    <tr><td style="{{ $indentCell }}">
        {!! $choiceLine(!empty($checkPenuh) && !empty($checkTunai), '<span style="white-space:nowrap;">tunai</span>') !!}
    </td></tr>
    <tr><td style="{{ $indentCell }}">
        {!! $choiceLine(!empty($checkPenuh) && !empty($checkTransfer), '<span style="white-space:nowrap;">transfer *</span>') !!}
    </td></tr>
    <tr><td style="{{ $indentCell }}">
        {!! $labelFill(
            'selambat-lambatnya pada tanggal',
            !empty($checkPenuh) && !empty($tanggalBayarPenuhLabel) ? $tanggalBayarPenuhLabel : '',
            '.',
            '42mm'
        ) !!}
    </td></tr>
</table>
<table class="choice-block" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:11pt;">
    <tr><td style="{{ $blkCell }}">
        {!! $choiceLine(!empty($checkBertahap), $labelFill(
            'Bertahap, selama',
            !empty($checkBertahap) && (int) ($tenorBertahap ?? 0) > 0 ? (string) (int) $tenorBertahap : '',
            'bulan,',
            '14mm'
        )) !!}
    </td></tr>
    <tr><td style="{{ $indentCell }}">
        {!! $labelFill(
            'terhitung dari tanggal',
            !empty($checkBertahap) && !empty($tanggalMulaiBertahapLabel) ? $tanggalMulaiBertahapLabel : '',
            '',
            '42mm'
        ) !!}
    </td></tr>
    <tr><td style="{{ $indentCell }}">
        {!! $labelFill(
            'sampai dengan tanggal',
            !empty($checkBertahap) && !empty($tanggalAkhirBertahapLabel) ? $tanggalAkhirBertahapLabel : '',
            ', dengan jumlah dan waktu pembayaran sebagai berikut :',
            '42mm'
        ) !!}
    </td></tr>
</table>

<table class="hand-table">
    <thead>
        <tr>
            <th width="18%">Tahapan</th>
            <th width="32%">Nominal</th>
            <th width="50%">Tanggal Pengupahan / Tanggal Pembayaran</th>
        </tr>
    </thead>
    <tbody>
        @foreach (($tahapanTableRows ?? []) as $row)
            <tr>
                <td>{{ $row['no'] ?? '' }}</td>
                <td>{{ $row['nominal'] ?? '' }}</td>
                <td>{{ $row['tanggal'] ?? '' }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
@if (empty($kesanggupanFilled))
    <p class="note">Tabel di atas diisi tangan sesuai kesanggupan karyawan.</p>
@endif

<p>
    Apabila saya tidak memenuhi hal-hal yang telah dinyatakan dalam surat pernyataan ini, maka saya bersedia untuk
    dikenakan sanksi lainnya sesuai dengan kebijakan perusahaan yang berlaku, termasuk untuk menyelesaikan
    permasalahan yang timbul melalui jalur hukum secara pidana / perdata pada Pengadilan Negeri setempat.
</p>
<p>
    Demikian Surat Pernyataan dibuat dalam keadaan sadar dan tanpa paksaan dari pihak manapun, serta agar dapat
    dipergunakan sebagaimana mestinya.
</p>

<div class="sign-block">
    <p class="sign-date">Tangerang, {{ $issueDateLong }}</p>
    <div class="sign-space">&nbsp;</div>
    <p class="sign-name">{{ $employeeName }}</p>
    <p class="sign-position">{{ $positionName ?? '-' }}</p>
</div>
