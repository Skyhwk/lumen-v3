<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body {
            font-family: DejaVu Sans, sans-serif;
            color: #000;
            margin: 0;
            padding: 0;
        }
        .label-box {
            width: 100%;
            border: 1px dashed #000;
            padding: 1.8mm 1.6mm 2.2mm 1.6mm;
            box-sizing: border-box;
            page-break-inside: avoid;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
        }
        .header-table td {
            padding: 0;
            vertical-align: top;
        }
        .top-right {
            text-align: right;
            font-size: 7.5px;
            font-weight: bold;
            line-height: 1;
        }
        .preservative {
            text-align: center;
            font-size: 12px;
            font-weight: bold;
            line-height: 1.1;
            padding: 0.7mm 0 0.9mm 0;
        }
        .line {
            border: 0;
            border-top: 0.6px solid #000;
            margin: 0.6mm 0;
        }
        .params-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }
        .params-table td {
            vertical-align: middle;
            text-align: left;
            font-size: 6.5px;
            line-height: 1.15;
            padding: 0.4mm 0.5mm 0.4mm 0;
            overflow: hidden;
        }
        .chk {
            font-family: DejaVu Sans, sans-serif;
            font-size: 7.5px;
        }
        .param-text {
            font-size: 6.5px;
        }
        .bottom-code {
            font-size: 8.5px;
            font-weight: bold;
            line-height: 1.2;
            padding-top: 0.4mm;
            padding-bottom: 0.4mm;
        }
    </style>
</head>
<body>
@php $label = $label ?? ($labels[0] ?? null); @endphp
@if ($label)
    <div class="label-box">
        <table class="header-table">
            <tr>
                <td></td>
                <td class="top-right">{{ $label['top_right'] }}</td>
            </tr>
        </table>
        <div class="preservative">{{ $label['preservative'] }}</div>
        <hr class="line">

        <table class="params-table">
            @foreach ($label['param_rows'] as $row)
                @php
                    $cols = max(count($row), 1);
                    $width = number_format(100 / $cols, 4, '.', '') . '%';
                @endphp
                <tr>
                    @foreach ($row as $param)
                        <td width="{{ $width }}" style="width:{{ $width }};">
                            @if ($param !== null && $param !== '')
                                <span class="chk">&#9744;</span><span class="param-text"> {{ $param }}</span>
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </table>

        <hr class="line">
        <div class="bottom-code">{{ $label['bottom_code'] }}</div>
    </div>
@endif
</body>
</html>
