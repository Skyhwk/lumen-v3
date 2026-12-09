<style>
    body {
        font-family: calibri, sans-serif;
        font-size: 11pt;
        color: #111;
        line-height: 1.35;
        text-align: justify;
    }
    p { margin: 0 0 1.2mm; }
    .field-line {
        width: 100%;
        border-collapse: collapse;
        margin-bottom: 2mm;
    }
    .field-line td { padding: 0.4mm 0; vertical-align: top; }
    .field-label { width: 38mm; white-space: nowrap; }
    .field-sep { width: 4mm; }
    .section-title {
        font-weight: bold;
        text-decoration: underline;
        margin: 0;
        color: #111;
    }
    .sec-line {
        margin: 2.2mm 0 0.6mm 0;
        padding: 0;
        text-align: left;
    }
    .sec-line.first { margin-top: 4mm; }
    .sec-n { font-weight: bold; }
    .lead-line { margin: 0 0 0.6mm 0; padding: 0; }
    .num-line {
        margin: 0 0 0.5mm 8mm;
        padding: 0;
        text-indent: -6mm;
        text-align: justify;
        line-height: 1.35;
    }
    .closing { margin: 2.2mm 0 1.2mm 0; }
    .sign-block { width: 100%; page-break-inside: avoid; }
    .sign-date { margin: 0 0 4mm 0; text-align: left; }
    .sign-qr-row {
        width: 100%;
        border-collapse: collapse;
        margin-top: 1mm;
    }
    .sign-qr-row td { padding: 0; text-align: left; vertical-align: top; }
    .sign-qr-row img {
        width: 12mm;
        height: 12mm;
        max-width: 12mm;
        max-height: 12mm;
    }
    .sign-wet-wrap {
        width: 100%;
        border-collapse: collapse;
        margin-top: 4mm;
        table-layout: fixed;
    }
    .sign-wet-wrap td {
        width: 33.33%;
        vertical-align: top;
        font-size: 10.5pt;
        line-height: 1.35;
        padding: 0 1.5mm;
    }
    .sign-wet-wrap td:first-child { padding-left: 0; }
    .sign-wet-wrap td:last-child { padding-right: 0; }
    .sign-wet-left { text-align: left; }
    .sign-wet-center { text-align: center; }
    .sign-wet-right { text-align: right; }
    .sign-wet-head { font-weight: normal; margin: 0; padding: 0; line-height: 1.35; }
    .sign-wet-space td {
        height: 35mm;
        padding: 0;
        font-size: 1pt;
        line-height: 35mm;
    }
    .sign-wet-person {
        font-weight: bold;
        text-decoration: underline;
        margin: 0;
        padding: 0;
    }
    .sign-wet-job {
        font-style: italic;
        font-size: 9.5pt;
        margin: 0;
        padding: 0;
    }
    .sign-wet-name td { padding-top: 0; padding-bottom: 0; vertical-align: bottom; }
    .sign-wet-job-row td { padding-top: 1mm; vertical-align: top; }
</style>

<p>Dengan ini perusahaan memberikan Surat Peringatan kepada :</p>

<table class="field-line">
    <tr>
        <td class="field-label">Nama / NIK</td>
        <td class="field-sep">:</td>
        <td>{{ $employeeNameNik }}</td>
    </tr>
    <tr>
        <td class="field-label">Jabatan / Divisi</td>
        <td class="field-sep">:</td>
        <td>{{ $positionName }}{{ $divisionName !== '-' ? ' / ' . $divisionName : '' }}</td>
    </tr>
    <tr>
        <td class="field-label">Penempatan</td>
        <td class="field-sep">:</td>
        <td>{{ $placementName }}</td>
    </tr>
</table>

@php
    $spRomans = ['I', 'II', 'III', 'IV', 'V', 'VI'];
    $spSec = 0;
@endphp

<p class="sec-line first"><span class="sec-n">{{ $spRomans[$spSec++] }}.</span> <span class="section-title">Dasar Penerbitan Surat Peringatan</span></p>
{!! $dasarHtml !!}

<p class="sec-line"><span class="sec-n">{{ $spRomans[$spSec++] }}.</span> <span class="section-title">Uraian Pelanggaran</span></p>
<p class="lead-line">Bahwa karyawan dengan data dan informasi di atas, telah melakukan pelanggaran berupa :</p>
{!! $violationHtml !!}

@if(!empty($denganSanksi) && !empty($sanksiHtml))
<p class="sec-line"><span class="sec-n">{{ $spRomans[$spSec++] }}.</span> <span class="section-title">Bentuk Sanksi</span></p>
{!! $sanksiHtml !!}
@endif

<p class="sec-line"><span class="sec-n">{{ $spRomans[$spSec++] }}.</span> <span class="section-title">Catatan</span></p>
{!! $catatanHtml !!}

<p class="sec-line"><span class="sec-n">{{ $spRomans[$spSec++] }}.</span> <span class="section-title">Masa Berlaku Surat Peringatan</span></p>
<p class="num-line">
    1.&nbsp;Surat Peringatan ini berlaku selama {{ $validityMonths }} ({{ $validityMonthsTerbilang }}) bulan,
    terhitung sejak tanggal {{ $validityStartLabel }} sampai dengan tanggal {{ $validityEndLabel }}.
</p>
<p class="num-line">
    2.&nbsp;Apabila selama masa berlaku Surat Peringatan ini, {{ $honorific }} tidak mengulangi pelanggaran dan memperbaiki kinerja,
    maka Surat Peringatan ini akan dianggap selesai dan tidak berlaku.
</p>
<p class="num-line">3.&nbsp;@if(!empty($isSp3))Apabila selama masa berlaku Surat Peringatan ini, {{ $honorific }} masih mengulangi pelanggaran, tidak memperbaiki kinerja, dan/atau melakukan pelanggaran lain, maka Perusahaan berhak melakukan pengakhiran hubungan kerja kepada {{ $honorific }}.@else Apabila selama masa berlaku Surat Peringatan ini, {{ $honorific }} masih mengulangi pelanggaran, tidak memperbaiki kinerja, dan/atau melakukan pelanggaran lain, maka Perusahaan berhak memberikan Surat Peringatan berikutnya (SP-{{ $nextSpLabel }}) hingga melakukan pengakhiran hubungan kerja kepada {{ $honorific }}.@endif</p>

<p class="closing">
    Demikian Surat Peringatan {{ $spLevelNumber }} ini dibuat agar dapat diperhatikan dan ditaati dengan sebaik-baiknya oleh {{ $honorific }}.
</p>

<div style="page-break-inside: avoid;">
<div class="sign-block" style="margin-top: 5mm;">
    @if(!empty($wetSignature))
        <table class="sign-wet-wrap" width="100%" cellpadding="0" cellspacing="0">
            <tr>
                <td class="sign-wet-left" width="33%">
                    <div class="sign-wet-head">Tangerang, {{ $issueDateLong }}</div>
                </td>
                <td class="sign-wet-center" width="34%"></td>
                <td class="sign-wet-right" width="33%"></td>
            </tr>
            <tr>
                <td class="sign-wet-left" width="33%"></td>
                <td class="sign-wet-center" width="34%">
                    <div class="sign-wet-head">Diterima oleh,</div>
                </td>
                <td class="sign-wet-right" width="33%">
                    <div class="sign-wet-head">Diketahui oleh,</div>
                </td>
            </tr>
            <tr class="sign-wet-space">
                <td height="99" style="height: 30mm; line-height: 30mm; font-size: 1pt;">&nbsp;</td>
                <td height="99" style="height: 30mm; line-height: 30mm; font-size: 1pt;">&nbsp;</td>
                <td height="99" style="height: 30mm; line-height: 30mm; font-size: 1pt;">&nbsp;</td>
            </tr>
            <tr class="sign-wet-name">
                <td class="sign-wet-left">
                    <div class="sign-wet-person">{{ $signerName !== '' ? $signerName : '................................' }}</div>
                </td>
                <td class="sign-wet-center">
                    <div class="sign-wet-person">{{ $recipientName !== '' ? $recipientName : '................................' }}</div>
                </td>
                <td class="sign-wet-right">
                    <div class="sign-wet-person">{{ $knowingName !== '' ? $knowingName : '................................' }}</div>
                </td>
            </tr>
            <tr class="sign-wet-job-row">
                <td class="sign-wet-left">
                    <div class="sign-wet-job">{{ $signerTitle !== '' ? $signerTitle : '&nbsp;' }}</div>
                </td>
                <td class="sign-wet-center">
                    <div class="sign-wet-job">{{ $recipientTitle !== '' ? $recipientTitle : '&nbsp;' }}</div>
                </td>
                <td class="sign-wet-right">
                    <div class="sign-wet-job">{{ $knowingTitle !== '' ? $knowingTitle : '&nbsp;' }}</div>
                </td>
            </tr>
        </table>
    @else
    <p class="sign-date">Tangerang, {{ $issueDateLong }}</p>
    @endif
    @if(empty($wetSignature) && !empty($qrImagePath))
        <table class="sign-qr-row" width="100%" cellpadding="0" cellspacing="0">
            <tr>
                <td align="left">
                    <img
                        src="{{ $qrImagePath }}"
                        alt="QR Pengesahan"
                        width="40"
                        height="40"
                        style="width: 17mm; height: 17mm; max-width: 17mm; max-height: 17mm; margin-left: 8%;"
                    >
                </td>
            </tr>
        </table>
    @elseif(empty($wetSignature))
        <p style="font-size: 10pt; color: #666; margin: 2mm 0 0 0; text-align: left;">
            Menunggu pengesahan (QR)
        </p>
    @endif
</div>
</div>
