<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Gastos Pendientes de Pago - Sicae0208020108.RPT</title>
    <style>
        @page { margin: 1.0cm 1.1cm; }
        body { font-family: 'Helvetica', 'Arial', sans-serif; font-size: 8.5px; color: #000; margin: 0; padding: 0; }
        .header { text-align: center; margin-bottom: 8px; }
        .title { font-size: 14px; font-weight: bold; }
        .subtitle { font-size: 10px; margin-top: 1px; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 6px; font-size: 9px; }
        .meta td { padding: 1px 0; }
        table.grid { width: 100%; border-collapse: collapse; }
        table.grid thead th {
            border-top: 1px solid #000;
            border-bottom: 1px solid #000;
            border-left: 1px solid #000;
            border-right: 1px solid #000;
            padding: 3px 5px;
            font-size: 8.5px;
            font-weight: normal;
            text-align: center;
        }
        table.grid td { padding: 2px 5px; vertical-align: top; font-size: 8.5px; }
        .text-right { text-align: right; }
        .text-left { text-align: left; }
        .text-center { text-align: center; }
        .bold { font-weight: bold; }
        .cat-header { font-size: 10.5px; font-weight: bold; padding-top: 12px; padding-bottom: 4px; text-transform: uppercase; }
        .subtotal-line { border-top: 1px solid #000; font-weight: bold; padding-top: 3px; padding-bottom: 6px; }
        .grand-total-line { border-top: 1.5px solid #000; font-weight: bold; font-size: 9.5px; padding-top: 4px; }
    </style>
</head>
<body>
@php
    $sucursal = \App\Models\SucursalConfig::first();
    $nombreSuc = strtoupper($sucursal->nombre_sucursal ?? 'PRESTAMO EXPRESS');
    $razonSoc = strtoupper($sucursal->razon_social ?? 'CORPORATIVO EXPRESS S.A. DE C.V.');
@endphp

<div class="header">
    <div class="title">{{ $nombreSuc }}</div>
    <div class="subtitle">{{ $razonSoc }}</div>
    <div class="subtitle">SISTEMA DE CASAS DE EMPEÑO "SICAE"</div>
    <div class="subtitle">GASTOS PENDIENTES DE PAGO</div>
</div>

<table class="meta">
    <tr>
        <td style="width: 45%;">FECHA: {{ strtoupper($fechaImpresion) }}</td>
        <td style="width: 25%; text-align: right;">PAG: &nbsp; 1</td>
        <td style="width: 30%; text-align: right;">HORA: {{ strtolower($horaImpresion) }}<br><span style="font-size: 7.5px;">Sicae0208020108.RPT</span></td>
    </tr>
    <tr>
        <td colspan="3" style="padding-top: 3px;">GASTOS A LA FECHA DE: &nbsp;&nbsp; <strong>{{ strtoupper($fecha_corte) }}</strong></td>
    </tr>
</table>

<table class="grid">
    <thead>
        <tr>
            <th style="width: 11%;">FOLIO</th>
            <th style="width: 13%;">FECHA</th>
            <th style="width: 61%;">OBSERVACION</th>
            <th style="width: 15%;">IMPORTE</th>
        </tr>
    </thead>
    <tbody>
        @forelse($agrupaciones as $grupo)
            <tr>
                <td colspan="4" class="cat-header">{{ strtoupper($grupo['clasificacion']) }}</td>
            </tr>
            @foreach($grupo['movimientos'] as $mov)
                <tr>
                    <td class="text-right" style="padding-right: 10px;">{{ $mov['folio'] }}</td>
                    <td class="text-center">{{ strtolower($mov['fecha']) }}</td>
                    <td class="text-left">{{ strtoupper($mov['observacion']) }}</td>
                    <td class="text-right">{{ number_format($mov['importe'], 2) }}</td>
                </tr>
            @endforeach
            <tr>
                <td colspan="3" class="subtotal-line text-right">TOTAL DE {{ strtoupper($grupo['clasificacion']) }}:</td>
                <td class="subtotal-line text-right">{{ number_format($grupo['total_clasificacion'], 2) }}</td>
            </tr>
        @empty
            <tr>
                <td colspan="4" class="text-center" style="padding: 16px;">SIN GASTOS PENDIENTES DE PAGO A LA FECHA DE CORTE</td>
            </tr>
        @endforelse
        <tr>
            <td colspan="4" style="height: 8px;"></td>
        </tr>
        <tr>
            <td colspan="3" class="grand-total-line text-right">TOTAL GENERAL DE GASTOS PENDIENTES DE PAGO:</td>
            <td class="grand-total-line text-right">{{ number_format($gran_total, 2) }}</td>
        </tr>
    </tbody>
</table>

</body>
</html>
