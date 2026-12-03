<style>
    body {
        font-family: calibri, sans-serif;
        font-size: 11pt;
        color: #111;
        line-height: 1.35;
        text-align: justify;
    }
    p { margin: 0 0 3mm; }
    .field-line {
        width: 100%;
        border-collapse: collapse;
        margin-bottom: 4mm;
    }
    .field-line td { padding: 0.5mm 0; vertical-align: top; }
    .field-label { width: 22mm; white-space: nowrap; }
    .field-sep { width: 4mm; }
    .perihal-value {
        font-weight: bold;
        text-decoration: underline;
    }
    .sp-gap-sm td { height: 4mm; padding: 0; font-size: 1pt; line-height: 1pt; }
    .sp-gap td { height: 6mm; padding: 0; font-size: 1pt; line-height: 1pt; }
    .section-title {
        font-weight: bold;
        text-decoration: underline;
        margin: 0 0 2mm 0;
    }
    .list-block {
        margin: 2mm 0 2mm 6mm;
        padding-left: 0;
    }
    .list-block p { margin-bottom: 2mm; }
    .dash-item {
        width: 100%;
        border-collapse: collapse;
        margin: 0 0 2mm 0;
    }
    .dash-item td {
        padding: 0;
        vertical-align: top;
        text-align: justify;
        line-height: 1.35;
    }
    .dash-mark {
        width: 5mm;
        white-space: nowrap;
    }
    .dash-text {
        width: auto;
    }
    .dash-text br {
        line-height: 1.35;
    }
    .dash-intro {
        margin: 0 0 1.5mm 0;
        padding: 0;
    }
    .dash-sublist {
        width: 100%;
        border-collapse: collapse;
        margin: 1mm 0 0 4mm;
    }
    .dash-sublist tr {
        margin: 0;
    }
    .dash-sublist td {
        padding: 0 0 1.2mm 0;
        vertical-align: top;
        text-align: justify;
        line-height: 1.35;
    }
    .dash-sublist tr:last-child td {
        padding-bottom: 0;
    }
    .dash-sub-mark {
        width: 5mm;
        white-space: nowrap;
        padding-right: 1mm;
    }
    .dash-sub-text {
        width: auto;
    }
    .closing { margin: 0 0 3mm 0; }
    .sign-block {
        width: 100%;
        page-break-inside: avoid;
    }
    .sign-date {
        margin: 0 0 4mm 0;
        text-align: left;
    }
    .sign-qr-row {
        width: 100%;
        border-collapse: collapse;
        margin-top: 1mm;
    }
    .sign-qr-row td {
        padding: 0;
        text-align: left;
        vertical-align: top;
    }
    .sign-qr-row img {
        width: 12mm;
        height: 12mm;
        max-width: 12mm;
        max-height: 12mm;
    }
    .sign-name {
        font-weight: bold;
        text-decoration: underline;
        margin-top: 2mm;
    }
    .sign-title { font-style: italic; margin-top: 1mm; }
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
    .sign-wet-wrap td:first-child {
        padding-left: 0;
    }
    .sign-wet-wrap td:last-child {
        padding-right: 0;
    }
    .sign-wet-left { text-align: left; }
    .sign-wet-center { text-align: center; }
    .sign-wet-right { text-align: right; }
    .sign-wet-head {
        font-weight: normal;
        margin: 0;
        padding: 0;
        line-height: 1.35;
    }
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
    .sign-wet-name td {
        padding-top: 0;
        padding-bottom: 0;
        vertical-align: bottom;
    }
    .sign-wet-job-row td {
        padding-top: 1mm;
        vertical-align: top;
    }
</style>

<table class="field-line">
    <tr>
        <td class="field-label">Perihal</td>
        <td class="field-sep">:</td>
        <td class="perihal-value">{{ $perihal }}</td>
    </tr>
</table>

<table class="sp-gap-sm" width="100%" cellpadding="0" cellspacing="0"><tr><td>&nbsp;</td></tr></table>

<p>Perusahaan menerbitkan Surat Teguran kepada karyawan dengan data sebagai berikut :</p>

<table class="field-line">
    <tr>
        <td class="field-label">Nama / NIK</td>
        <td class="field-sep">:</td>
        <td>{{ $employeeNameNik }}</td>
    </tr>
    <tr>
        <td class="field-label">Jabatan</td>
        <td class="field-sep">:</td>
        <td>{{ $positionName }}</td>
    </tr>
    <tr>
        <td class="field-label">Divisi / Posisi</td>
        <td class="field-sep">:</td>
        <td>{{ $divisionName }}</td>
    </tr>
    <tr>
        <td class="field-label">Penempatan</td>
        <td class="field-sep">:</td>
        <td>{{ $placementName }}</td>
    </tr>
</table>

<table class="sp-gap" width="100%" cellpadding="0" cellspacing="0"><tr><td>&nbsp;</td></tr></table>

<div class="section-title">Dasar Penerbitan Surat Teguran</div>
<p>Bahwa karyawan telah melakukan pelanggaran, yaitu sebagai berikut :</p>

<div class="list-block">
    @if(!empty($violationHtml))
        {!! $violationHtml !!}
    @else
        <p>-</p>
    @endif
</div>

<table class="sp-gap" width="100%" cellpadding="0" cellspacing="0"><tr><td>&nbsp;</td></tr></table>

<p class="closing">
    Oleh karena itu, surat teguran ini diberikan dengan tujuan sebagai teguran tertulis perusahaan kepada
    {{ $honorific }}{{ !empty($employeeName) && $employeeName !== '-' ? ' ' . $employeeName : '' }}
    agar dapat mematuhi peraturan perusahaan yang berlaku dan {{ $honorific }}
    tidak mengulangi / melakukan pelanggaran serupa di kemudian hari.
</p>
@if(!empty($denganSanksi) && !empty($sanksiHtml))
<p class="closing">
    Berdasarkan pertimbangan perusahaan, maka {{ $honorific }} juga diberikan sanksi atas pelanggaran
    yang dilakukan oleh {{ $honorific }}.
</p>
<div class="section-title">Bentuk Sanksi</div>
<p class="closing">{!! $sanksiHtml !!}</p>
@endif
<p class="closing">
    Apabila {{ $honorific }} <strong>mengulangi / melakukan pelanggaran lain,</strong> maka perusahaan dapat memberikan
    Surat Teguran / Surat Peringatan / sampai dengan pengenaan Pemutusan Hubungan Kerja (PHK) kepada {{ $honorific }}.
</p>
<p class="closing">
    Demikian Surat Teguran ini dibuat agar dapat diperhatikan dan dipatuhi dengan sebaik-baiknya oleh {{ $honorific }}.
</p>

<div style="page-break-inside: avoid;">
<div class="sign-block" style="margin-top: 5mm;">
    @if(!empty($wetSignature))
        <table class="sign-wet-wrap" width="100%" cellpadding="0" cellspacing="0">
            <tr>
                <td class="sign-wet-left" width="33%">
                    <div class="sign-wet-head">Tangerang, {{ $issueDateLong }}</div>
                </td>
                <td class="sign-wet-center" width="34%">
                </td>
                <td class="sign-wet-right" width="33%">
                </td>
            </tr>
            <tr>
                <td class="sign-wet-left" width="33%">
                </td>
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
