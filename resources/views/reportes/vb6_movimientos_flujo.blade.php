<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $titulo }} - {{ $rpt }}</title>
    <style>
        @page { margin: 1.0cm 1.0cm; }
        body { font-family: 'Helvetica', 'Arial', sans-serif; font-size: 8.5px; color: #000; margin: 0; padding: 0; }
        .header { text-align: center; margin-bottom: 8px; }
        .title { font-size: 14px; font-weight: bold; }
        .subtitle { font-size: 10px; margin-top: 1px; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 6px; font-size: 9px; }
        table.grid { width: 100%; border-collapse: collapse; }
        table.grid thead th {
            border: 1px solid #000;
            padding: 3px 4px;
            font-size: 8px;
            font-weight: bold;
            text-align: center;
            background: #f3f3f3;
        }
        table.grid td { padding: 2px 4px; vertical-align: top; font-size: 8px; }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .bold { font-weight: bold; }
        .cat-header { font-size: 9.5px; font-weight: bold; padding-top: 10px; padding-bottom: 3px; text-transform: uppercase; }
        .subtotal-line { border-top: 1px solid #000; font-weight: bold; padding-top: 3px; padding-bottom: 5px; }
        .grand-total-line { border-top: 1.5px solid #000; font-weight: bold; font-size: 9.5px; padding-top: 4px; }
    </style>
</head>
<body>
@php
    $nombreSuc = strtoupper($sucursal->nombre_sucursal ?? 'PRESTAMO EXPRESS');
    $razonSoc = strtoupper($sucursal->razon_social ?? 'CORPORATIVO EXPRESS S.A. DE C.V.');
@endphp

<div class="header">
    <div class="title">{{ $nombreSuc }}</div>
    <div class="subtitle">{{ $razonSoc }}</div>
    <div class="subtitle">SISTEMA DE CASAS DE EMPEÑO "SICAE"</div>
    <div class="subtitle bold">{{ $titulo }}</div>
</div>

<table class="meta">
    <tr>
        <td style="width: 45%;">FECHA: {{ $fechaImpresion }}</td>
        <td style="width: 25%; text-align: right;">PAG: &nbsp; 1</td>
        <td style="width: 30%; text-align: right;">HORA: {{ $horaImpresion }}<br><span style="font-size: 7.5px;">{{ $rpt }}</span></td>
    </tr>
    <tr>
        <td colspan="3" style="padding-top: 2px;">RANGO: <strong>{{ $rango }}</strong></td>
    </tr>
</table>

<table class="grid">
    <thead>
        <tr>
            <th style="width: 8%;">FOLIO</th>
            <th style="width: 11%;">FECHA / HORA</th>
            <th style="width: 37%;">OBSERVACION</th>
            <th style="width: 10%;">RECIBIO</th>
            <th style="width: 10%;">ENTREGO</th>
            <th style="width: 10%;">AUTORIZO</th>
            <th style="width: 14%;">IMPORTE</th>
        </tr>
    </thead>
    <tbody>
        @forelse($agrupados as $concepto => $items)
            <tr>
                <td colspan="7" class="cat-header">{{ strtoupper($concepto) }}</td>
            </tr>
            @foreach($items as $row)
                <tr>
                    <td class="text-center">{{ $row->folio }}</td>
                    <td class="text-center">
                        {{ \Carbon\Carbon::parse($row->created_at)->format('d-M-Y') }}<br>
                        <span style="font-size: 7px;">{{ \Carbon\Carbon::parse($row->created_at)->format('H:i:s') }}</span>
                    </td>
                    <td>{{ strtoupper($row->observaciones ?: '-') }}</td>
                    <td class="text-center">{{ strtoupper($row->recibido_por ?: '-') }}</td>
                    <td class="text-center">{{ strtoupper($row->entregado_por ?: '-') }}</td>
                    <td class="text-center">{{ strtoupper($row->autorizado_por ?: '-') }}</td>
                    <td class="text-right">{{ number_format($row->importe, 2) }}</td>
                </tr>
            @endforeach
            <tr>
                <td colspan="6" class="subtotal-line text-right">TOTAL DE {{ strtoupper($concepto) }}:</td>
                <td class="subtotal-line text-right">{{ number_format($items->sum('importe'), 2) }}</td>
            </tr>
        @empty
            <tr>
                <td colspan="7" class="text-center" style="padding: 16px;">SIN MOVIMIENTOS REGISTRADOS EN EL RANGO SELECCIONADO</td>
            </tr>
        @endforelse
        <tr><td colspan="7" style="height: 8px;"></td></tr>
        <tr>
            <td colspan="5" class="grand-total-line">TOTAL DE MOVIMIENTOS: {{ $totalRegistros }}</td>
            <td class="grand-total-line text-right">TOTAL GENERAL:</td>
            <td class="grand-total-line text-right">{{ number_format($granTotal, 2) }}</td>
        </tr>
    </tbody>
</table>

</body>
</html>
