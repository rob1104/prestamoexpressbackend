<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>CARTERA - Sicae0208020103.RPT</title>
    <style>
        @page { margin: 1.0cm 1.1cm; }
        body { font-family: 'Helvetica', 'Arial', sans-serif; font-size: 9px; color: #000; margin: 0; padding: 0; }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .text-left { text-align: left; }
        .bold { font-weight: bold; }
        .uppercase { text-transform: uppercase; }
        .page-break { page-break-after: always; }

        .rpt-header { width: 100%; margin-bottom: 6px; }
        .rpt-title { font-size: 14px; font-weight: bold; letter-spacing: 0.5px; }
        .rpt-sub { font-size: 10px; }
        .meta-table { width: 100%; border-collapse: collapse; font-size: 9px; margin-bottom: 6px; }
        .meta-table td { padding: 1px 0; }
        .banner-bar { width: 100%; border: 1px solid #000; text-align: center; font-size: 13px; font-weight: bold; letter-spacing: 5px; padding: 3px 0; margin: 6px 0 10px 0; }

        .grid-3 { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin-bottom: 8px; }
        .grid-3 td.box-cell { width: 33.33%; vertical-align: top; }
        .box-title { text-align: center; font-weight: bold; font-size: 9px; margin-bottom: 2px; }
        .box-frame { border: 1px solid #000; padding: 6px; }
        .kv-table { width: 100%; border-collapse: collapse; }
        .kv-table td { padding: 2px 3px; font-size: 8.5px; }
        .kv-label { border: 1px solid #000; padding: 2px 4px; font-size: 8px; width: 42%; }
        .kv-val { border: 1px solid #000; padding: 2px 4px; text-align: right; font-size: 9px; width: 58%; }
        .sub-kv { font-size: 8px; color: #111; }

        .por-cobrar-wrap { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin-bottom: 10px; }
        .posible-box { border: 1px solid #000; padding: 5px 8px; margin: 0 6px 10px 6px; }
        .resumen-bar { border: 1px solid #000; text-align: center; font-weight: bold; letter-spacing: 3px; padding: 2px 0; font-size: 10px; margin: 0 6px 4px 6px; }

        .resumen-table { width: 96%; margin: 0 auto; border-collapse: collapse; font-size: 9px; }
        .resumen-table th { border-bottom: 1px solid #000; padding: 3px 4px; text-align: right; font-weight: bold; }
        .resumen-table td { padding: 2px 4px; }
        .resumen-table tr.total-line td { border-top: 1px solid #000; font-weight: bold; padding-top: 4px; }
        .big-total { margin: 14px 12px 0 12px; font-size: 16px; font-weight: bold; }

        /* Página 2 */
        .det-table { width: 94%; margin: 0 auto 14px auto; border-collapse: collapse; font-size: 9px; }
        .det-table th { border-top: 1px solid #000; border-bottom: 1px solid #000; padding: 3px 4px; font-weight: bold; }
        .det-table td { padding: 2px 4px; }
        .det-table tr.sub-line td { border-top: 1px solid #000; font-weight: bold; }
        .sep-line { border-top: 1px solid #000; margin: 8px 20px; }

        /* Página 3 */
        .cap-banner { width: 65%; border: 1px solid #000; background: #d9d9d9; text-align: center; font-size: 12px; font-weight: bold; letter-spacing: 4px; padding: 4px 0; margin: 20px 0 16px 20px; }
        .cap-table { width: 68%; margin-left: 20px; border-collapse: collapse; font-size: 10px; }
        .cap-table td { padding: 4px 4px; font-weight: bold; }
    </style>
</head>
<body>
@php
    $empresa = strtoupper($config['empresa'] ?? 'PRESTAMO EXPRESS');
    $razon = strtoupper($config['razon_social'] ?? 'CORPORATIVO EXPRESS S.A. DE C.V.');
    $fechaReporte = strtoupper(\Carbon\Carbon::parse($data['fecha_reporte'])->format('d-M-Y'));
    $fechaHoy = strtoupper(now()->format('d-M-Y'));
    $horaHoy = strtolower(now()->format('h:ia'));

    $detP = $data['detalle']['pagos'];
    $detT = $data['detalle']['tradicional'];

    $pnCap = (float)($detP['nuevos']['capital'] ?? 0) + (float)($detT['nuevos']['capital'] ?? 0);
    $pnCom = (float)($detP['nuevos']['comision'] ?? 0) + (float)($detT['nuevos']['comision'] ?? 0);
    $pnSub = round($pnCom / 1.16, 2);
    $pnIva = round($pnCom - $pnSub, 2);

    $pagCap = (float)($detP['liq_normales']['capital'] ?? 0) + (float)($detT['liq_normales']['capital'] ?? 0) + (float)($detT['liq_abonos']['capital'] ?? 0);
    $pagCom = (float)($detP['liq_normales']['comision'] ?? 0) + (float)($detT['liq_normales']['comision'] ?? 0) + (float)($detT['liq_abonos']['comision'] ?? 0) + (float)($detT['refrendos']['comision'] ?? 0);
    $pagSub = round($pagCom / 1.16, 2);
    $pagIva = round($pagCom - $pagSub, 2);

    $adjCap = (float)($detP['adj_normal']['capital'] ?? 0) + (float)($detT['adj_normal']['capital'] ?? 0) + (float)($detT['adj_oro']['capital'] ?? 0);
    $adjCom = (float)($detP['adj_normal']['comision'] ?? 0) + (float)($detT['adj_normal']['comision'] ?? 0) + (float)($detT['adj_oro']['comision'] ?? 0);
    $adjSub = round($adjCom / 1.16, 2);
    $adjIva = round($adjCom - $adjSub, 2);

    $vigCap = (float)($detP['vigente']['capital'] ?? 0) + (float)($detT['vigente']['capital'] ?? 0);
    $vigCom = (float)($detP['vigente']['comision'] ?? 0) + (float)($detT['vigente']['comision'] ?? 0);
    $venCap = (float)($detP['vencido']['capital'] ?? 0) + (float)($detT['vencido']['capital'] ?? 0) + (float)($detP['adjudicado']['capital'] ?? 0) + (float)($detT['adjudicado']['capital'] ?? 0);
    $venCom = (float)($detP['vencido']['comision'] ?? 0) + (float)($detT['vencido']['comision'] ?? 0) + (float)($detP['adjudicado']['comision'] ?? 0) + (float)($detT['adjudicado']['comision'] ?? 0);

    $posCap = (float)($detP['adjudicado']['capital'] ?? 0) + (float)($detT['adjudicado']['capital'] ?? 0);
    $posCom = (float)($detP['adjudicado']['comision'] ?? 0) + (float)($detT['adjudicado']['comision'] ?? 0);
    $posCant = (int)($detP['adjudicado']['cantidad'] ?? 0) + (int)($detT['adjudicado']['cantidad'] ?? 0);

    $totalCarteraCap = $vigCap + $venCap;
    $totalCarteraCom = $vigCom + $venCom;
    $saldoInicialCap = max(0, $totalCarteraCap - $pnCap + $pagCap + $adjCap);
    $saldoInicialCom = $totalCarteraCom - $pnCom + $pagCom + $adjCom;
    $fechaSaldoIni = strtoupper(\Carbon\Carbon::parse($data['fecha_reporte'])->subDay()->format('d-M-Y'));

    $rc = $data['resumen_capital'];
    $capitalCalculado = isset($rc['capital_calculado'])
        ? (float) $rc['capital_calculado']
        : ((float)$rc['gastos_cartera_pendiente'] + (float)$rc['gastos_pendientes_pago'] + (float)$rc['saldo_en_caja'] + (float)$rc['contratos_vigentes'] + (float)$rc['compras_menores_100']
            - (float)$rc['entradas_prestamo'] - (float)$rc['recargos'] - (float)$rc['almacenaje'] - (float)$rc['venta_aparatos'] - (float)$rc['venta_oro'] - (float)$rc['entradas_varias'] - (float)$rc['abonitos']
            + (float)($rc['ajuste_redondeo'] ?? 0) + (float)($rc['ajuste_diferencial'] ?? 0));
@endphp

<!-- ======================== PÁGINA 1: CARTERA RESUMEN ======================== -->
<div class="rpt-header text-center">
    <div class="rpt-title">{{ $empresa }}</div>
    <div class="rpt-sub">{{ $razon }}</div>
    <div class="rpt-sub">SISTEMA DE CASAS DE EMPEÑO "SICAE"</div>
    <div class="rpt-sub">CARTERA</div>
</div>
<table class="meta-table">
    <tr>
        <td style="width: 40%;">FECHA: {{ $fechaHoy }}</td>
        <td style="width: 30%; text-align: right;">PAG: &nbsp; 1</td>
        <td style="width: 30%; text-align: right;">HORA: {{ $horaHoy }}<br><span style="font-size: 7.5px;">Sicae0208020103.RPT</span></td>
    </tr>
</table>
<div class="bold" style="font-size: 11px; margin-bottom: 4px;">FECHA DE CARTERA: {{ $fechaReporte }}</div>
<div class="banner-bar">C A R T E R A</div>

<table class="grid-3">
    <tr>
        <td class="box-cell">
            <div class="box-title">PRESTAMOS NUEVOS</div>
            <div class="box-frame">
                <table class="kv-table">
                    <tr><td class="kv-label">CAPITAL</td><td class="kv-val">{{ number_format($pnCap, 2) }}</td></tr>
                    <tr><td colspan="2" style="height:4px;"></td></tr>
                    <tr><td class="kv-label">COMISION</td><td class="kv-val">{{ number_format($pnCom, 2) }}</td></tr>
                    <tr class="sub-kv"><td>Sub Total:</td><td class="text-right">{{ number_format($pnSub, 2) }}</td></tr>
                    <tr class="sub-kv"><td>I.V.A:</td><td class="text-right">{{ number_format($pnIva, 2) }}</td></tr>
                </table>
            </div>
        </td>
        <td class="box-cell">
            <div class="box-title">P A G O S</div>
            <div class="box-frame">
                <table class="kv-table">
                    <tr><td class="kv-label">CAPITAL</td><td class="kv-val">{{ number_format($pagCap, 2) }}</td></tr>
                    <tr><td colspan="2" style="height:4px;"></td></tr>
                    <tr><td class="kv-label">COMISION</td><td class="kv-val">{{ number_format($pagCom, 2) }}</td></tr>
                    <tr class="sub-kv"><td>Sub Total:</td><td class="text-right">{{ number_format($pagSub, 2) }}</td></tr>
                    <tr class="sub-kv"><td>I.V.A:</td><td class="text-right">{{ number_format($pagIva, 2) }}</td></tr>
                </table>
            </div>
        </td>
        <td class="box-cell">
            <div class="box-title">ADJUDICACIONES POR COBRAR</div>
            <div class="box-frame">
                <table class="kv-table">
                    <tr><td class="kv-label">CAPITAL</td><td class="kv-val">{{ number_format($adjCap, 2) }}</td></tr>
                    <tr><td colspan="2" style="height:4px;"></td></tr>
                    <tr><td class="kv-label">COMISION</td><td class="kv-val">{{ number_format($adjCom, 2) }}</td></tr>
                    <tr class="sub-kv"><td>Sub Total:</td><td class="text-right">{{ number_format($adjSub, 2) }}</td></tr>
                    <tr class="sub-kv"><td>I.V.A:</td><td class="text-right">{{ number_format($adjIva, 2) }}</td></tr>
                </table>
            </div>
        </td>
    </tr>
</table>

<table class="por-cobrar-wrap">
    <tr>
        <td style="width: 66.66%; vertical-align: top;">
            <div class="box-frame" style="padding: 0;">
                <div class="text-center bold" style="border-bottom: 1px solid #000; padding: 2px; letter-spacing: 3px;">P O R &nbsp; C O B R A R</div>
                <table style="width:100%; border-collapse: collapse;">
                    <tr>
                        <td style="width: 50%; border-right: 1px solid #000; padding: 6px; vertical-align: top;">
                            <div class="text-center bold" style="letter-spacing: 2px; margin-bottom: 6px;">V I G E N T E</div>
                            <table class="kv-table">
                                <tr><td class="kv-label">CAPITAL</td><td class="kv-val">{{ number_format($vigCap, 2) }}</td></tr>
                                <tr><td colspan="2" style="height:6px;"></td></tr>
                                <tr><td class="kv-label">COMISION</td><td class="kv-val">{{ number_format($vigCom, 2) }}</td></tr>
                            </table>
                        </td>
                        <td style="width: 50%; padding: 6px; vertical-align: top;">
                            <div class="text-center bold" style="letter-spacing: 2px; margin-bottom: 6px;">V E N C I D O</div>
                            <table class="kv-table">
                                <tr><td class="kv-label">CAPITAL</td><td class="kv-val">{{ number_format($venCap, 2) }}</td></tr>
                                <tr><td colspan="2" style="height:6px;"></td></tr>
                                <tr><td class="kv-label">COMISION</td><td class="kv-val">{{ number_format($venCom, 2) }}</td></tr>
                            </table>
                        </td>
                    </tr>
                </table>
            </div>
        </td>
        <td style="width: 33.33%; vertical-align: top;">
            <div class="box-title">ADJUDICACIONES RECUPERADAS</div>
            <div class="box-frame">
                <table class="kv-table">
                    <tr><td class="kv-label">CAPITAL</td><td class="kv-val">0.00</td></tr>
                    <tr><td colspan="2" style="height:4px;"></td></tr>
                    <tr><td class="kv-label">COMISION</td><td class="kv-val">0.00</td></tr>
                    <tr class="sub-kv"><td>Sub Total:</td><td class="text-right">0.00</td></tr>
                    <tr class="sub-kv"><td>I.V.A:</td><td class="text-right">0.00</td></tr>
                </table>
            </div>
        </td>
    </tr>
</table>

<div class="posible-box">
    <div class="bold" style="border-bottom: 1px solid #000; padding-bottom: 2px; margin-bottom: 5px;">POSIBLE ADJUDICACION: (Capital Total)</div>
    <table style="width:100%; border-collapse: collapse;">
        <tr>
            <td class="kv-label" style="width: 11%;">CAPITAL</td>
            <td class="kv-val" style="width: 22%;">{{ number_format($posCap, 2) }}</td>
            <td style="width: 2%;"></td>
            <td class="kv-label" style="width: 12%;">COMISION</td>
            <td class="kv-val" style="width: 22%;">{{ number_format($posCom, 2) }}</td>
            <td style="width: 2%;"></td>
            <td class="kv-label" style="width: 13%;">CANTIDAD</td>
            <td class="kv-val" style="width: 16%;">{{ $posCant }}</td>
        </tr>
    </table>
</div>

<div class="resumen-bar">R E S U M E N &nbsp; D E &nbsp; C A R T E R A</div>
<table class="resumen-table">
    <thead>
        <tr>
            <th style="width: 44%; text-align: left; border-bottom: none;"></th>
            <th style="width: 15%;">CAPITAL</th>
            <th style="width: 14%;">COMISION</th>
            <th style="width: 15%;">TOTAL</th>
            <th style="width: 12%; border-bottom: none;"></th>
        </tr>
    </thead>
    <tbody>
        <tr><td class="text-right bold">SALDO INICIAL EN CARTERA</td><td class="text-right">{{ number_format($saldoInicialCap, 2) }}</td><td class="text-right">{{ number_format($saldoInicialCom, 2) }}</td><td class="text-right">{{ number_format($saldoInicialCap + $saldoInicialCom, 2) }}</td><td class="text-right" style="font-size:8px;">{{ $fechaSaldoIni }}</td></tr>
        <tr><td class="text-right">+ PRESTAMOS NUEVOS</td><td class="text-right">{{ number_format($pnCap, 2) }}</td><td class="text-right">{{ number_format($pnCom, 2) }}</td><td class="text-right">{{ number_format($pnCap + $pnCom, 2) }}</td><td></td></tr>
        <tr><td class="text-right">+ PRESTAMOS NUEVOS DE ORO</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td></td></tr>
        <tr><td class="text-right">+ Penalización por Liquidación Total:</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td></td></tr>
        <tr><td class="text-right bold">- Pagos</td><td class="text-right">{{ number_format($pagCap, 2) }}</td><td class="text-right">{{ number_format($pagCom, 2) }}</td><td class="text-right">{{ number_format($pagCap + $pagCom, 2) }}</td><td></td></tr>
        <tr><td class="text-right bold">- Adjudicaciones por Cobrar</td><td class="text-right">{{ number_format($adjCap, 2) }}</td><td class="text-right">{{ number_format($adjCom, 2) }}</td><td class="text-right">{{ number_format($adjCap + $adjCom, 2) }}</td><td></td></tr>
        <tr><td class="text-right bold">- Adjudicaciones de Oro</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td></td></tr>
        <tr><td class="text-right bold">- Bonificación Comisión por Liquidación Total</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td></td></tr>
        <tr><td class="text-right bold">- Bonificación Comisión por ReEstructura Préstamo</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td></td></tr>
        <tr><td class="text-right bold">- Bonificación Comisión por Abono a Capital</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td></td></tr>
        <tr><td class="text-right bold">- Bonificación por Cambio Plan Pago</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td></td></tr>
        <tr><td class="text-right bold">- Bonificación Cambiate a Tradicional</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td></td></tr>
        <tr><td class="text-right">- AJUSTE POR REDONDEO</td><td class="text-right">{{ number_format($rc['ajuste_redondeo'] ?? 0, 2) }}</td><td class="text-right">0.00</td><td class="text-right">{{ number_format($rc['ajuste_redondeo'] ?? 0, 2) }}</td><td></td></tr>
        <tr class="total-line">
            <td></td>
            <td class="text-right">{{ number_format($totalCarteraCap, 2) }}</td>
            <td class="text-right">{{ number_format($totalCarteraCom, 2) }}</td>
            <td class="text-right">{{ number_format($totalCarteraCap + $totalCarteraCom, 2) }}</td>
            <td></td>
        </tr>
    </tbody>
</table>

<table style="width:94%; margin: 16px auto 0 auto;">
    <tr>
        <td class="big-total" style="width: 45%;">TOTAL DE CARTERA:</td>
        <td class="big-total text-right" style="width: 35%;">{{ number_format($totalCarteraCap, 2) }}</td>
        <td class="big-total text-right" style="width: 20%;">0.00 %</td>
    </tr>
</table>

<div class="page-break"></div>

<!-- ======================== PÁGINA 2: INFORMACIÓN DETALLADA ======================== -->
<div class="rpt-header text-center">
    <div class="rpt-title">{{ $empresa }}</div>
    <div class="rpt-sub">{{ $razon }}</div>
    <div class="rpt-sub">SISTEMA DE CASAS DE EMPEÑO "SICAE"</div>
    <div class="rpt-sub">CARTERA</div>
</div>
<table class="meta-table">
    <tr>
        <td style="width: 40%;">FECHA: {{ $fechaHoy }}</td>
        <td style="width: 30%; text-align: right;">PAG: &nbsp; 2</td>
        <td style="width: 30%; text-align: right;">HORA: {{ $horaHoy }}<br><span style="font-size: 7.5px;">Sicae0208020103.RPT</span></td>
    </tr>
</table>
<div class="bold" style="font-size: 11px; margin-bottom: 4px;">FECHA DE CARTERA: {{ $fechaReporte }}</div>
<div class="banner-bar">C A R T E R A</div>
<div class="text-center bold" style="font-style: italic; margin-bottom: 4px;">Información Detallada</div>

@php
    $pVigCap = (float)($detP['vigente']['capital'] ?? 0);
    $pVigCom = (float)($detP['vigente']['comision'] ?? 0);
    $pVenCap = (float)($detP['vencido']['capital'] ?? 0) + (float)($detP['adjudicado']['capital'] ?? 0);
    $pVenCom = (float)($detP['vencido']['comision'] ?? 0) + (float)($detP['adjudicado']['comision'] ?? 0);

    $tVigCap = (float)($detT['vigente']['capital'] ?? 0);
    $tVigCom = (float)($detT['vigente']['comision'] ?? 0);
    $tVenCap = (float)($detT['vencido']['capital'] ?? 0) + (float)($detT['adjudicado']['capital'] ?? 0);
    $tVenCom = (float)($detT['vencido']['comision'] ?? 0) + (float)($detT['adjudicado']['comision'] ?? 0);
@endphp

<table class="det-table">
    <thead>
        <tr>
            <th style="width: 46%; text-align: center; letter-spacing: 2px;">P A G O S</th>
            <th style="width: 18%; text-align: right;">Capital</th>
            <th style="width: 18%; text-align: right;">Comisión</th>
            <th style="width: 18%; text-align: right;">Total</th>
        </tr>
    </thead>
    <tbody>
        <tr><td class="bold">+ Préstamos Nuevos</td><td class="text-right">{{ number_format($detP['nuevos']['capital'] ?? 0, 2) }}</td><td class="text-right">{{ number_format($detP['nuevos']['comision'] ?? 0, 2) }}</td><td class="text-right">{{ number_format(($detP['nuevos']['capital'] ?? 0) + ($detP['nuevos']['comision'] ?? 0), 2) }}</td></tr>
        <tr><td class="bold">+ Penalización Liquidación Total</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td></tr>
        <tr><td class="bold">- Pagos</td><td class="text-right">{{ number_format($detP['liq_normales']['capital'] ?? 0, 2) }}</td><td class="text-right">{{ number_format($detP['liq_normales']['comision'] ?? 0, 2) }}</td><td class="text-right">{{ number_format(($detP['liq_normales']['capital'] ?? 0) + ($detP['liq_normales']['comision'] ?? 0), 2) }}</td></tr>
        <tr><td class="bold">- Ajuste por Redondeo</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td></tr>
        <tr><td class="bold">- Adjudicaciones por Cobrar</td><td class="text-right">{{ number_format($detP['adj_normal']['capital'] ?? 0, 2) }}</td><td class="text-right">{{ number_format($detP['adj_normal']['comision'] ?? 0, 2) }}</td><td class="text-right">{{ number_format(($detP['adj_normal']['capital'] ?? 0) + ($detP['adj_normal']['comision'] ?? 0), 2) }}</td></tr>
        <tr><td class="bold">- Bonificaciones</td><td></td><td></td><td></td></tr>
        <tr><td style="padding-left: 16px;">Liquidación Total</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td></tr>
        <tr><td style="padding-left: 16px;">ReEstructura Préstamo</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td></tr>
        <tr><td style="padding-left: 16px;">Abono a Capital</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td></tr>
        <tr><td style="padding-left: 16px;">Cambio Plan de Pago</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td></tr>
        <tr><td style="padding-left: 16px;">Cambiate a Tradicional</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td></tr>
        <tr><td colspan="4" style="height: 5px;"></td></tr>
        <tr><td class="bold">Adjudicaciones Recuperadas</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td></tr>
        <tr><td colspan="4" style="height: 5px;"></td></tr>
        <tr><td class="bold">Por Cobrar Vigente</td><td class="text-right">{{ number_format($pVigCap, 2) }}</td><td class="text-right">{{ number_format($pVigCom, 2) }}</td><td class="text-right">{{ number_format($pVigCap + $pVigCom, 2) }}</td></tr>
        <tr><td class="bold">Por Cobrar Vencido</td><td class="text-right">{{ number_format($pVenCap, 2) }}</td><td class="text-right">{{ number_format($pVenCom, 2) }}</td><td class="text-right">{{ number_format($pVenCap + $pVenCom, 2) }}</td></tr>
        <tr class="sub-line"><td></td><td class="text-right">{{ number_format($pVigCap + $pVenCap, 2) }}</td><td class="text-right">{{ number_format($pVigCom + $pVenCom, 2) }}</td><td class="text-right">{{ number_format($pVigCap + $pVenCap + $pVigCom + $pVenCom, 2) }}</td></tr>
        <tr><td colspan="4" style="height: 5px;"></td></tr>
        <tr><td class="bold">Posible Adjudicación &nbsp;&nbsp;&nbsp; {{ $detP['adjudicado']['cantidad'] ?? 0 }}</td><td class="text-right">{{ number_format($detP['adjudicado']['capital'] ?? 0, 2) }}</td><td class="text-right">{{ number_format($detP['adjudicado']['comision'] ?? 0, 2) }}</td><td class="text-right">{{ number_format(($detP['adjudicado']['capital'] ?? 0) + ($detP['adjudicado']['comision'] ?? 0), 2) }}</td></tr>
    </tbody>
</table>

<div class="sep-line"></div>

<table class="det-table">
    <thead>
        <tr>
            <th style="width: 46%; text-align: center; letter-spacing: 2px;">T R A D I C I O N A L</th>
            <th style="width: 18%; text-align: right;">Capital</th>
            <th style="width: 18%; text-align: right;">Comisión</th>
            <th style="width: 18%; text-align: right;">Total</th>
        </tr>
    </thead>
    <tbody>
        <tr><td class="bold">+ Préstamos Nuevos</td><td class="text-right">{{ number_format($detT['nuevos']['capital'] ?? 0, 2) }}</td><td class="text-right">{{ number_format($detT['nuevos']['comision'] ?? 0, 2) }}</td><td class="text-right">{{ number_format(($detT['nuevos']['capital'] ?? 0) + ($detT['nuevos']['comision'] ?? 0), 2) }}</td></tr>
        <tr><td class="bold">+ Préstamos Nuevos de Oro</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td></tr>
        <tr><td class="bold">- Liquidaciones Normales</td><td class="text-right">{{ number_format($detT['liq_normales']['capital'] ?? 0, 2) }}</td><td class="text-right">{{ number_format($detT['liq_normales']['comision'] ?? 0, 2) }}</td><td class="text-right">{{ number_format(($detT['liq_normales']['capital'] ?? 0) + ($detT['liq_normales']['comision'] ?? 0), 2) }}</td></tr>
        <tr><td class="bold">- Liquidaciones Abono a Capital</td><td class="text-right">{{ number_format($detT['liq_abonos']['capital'] ?? 0, 2) }}</td><td class="text-right">{{ number_format($detT['liq_abonos']['comision'] ?? 0, 2) }}</td><td class="text-right">{{ number_format(($detT['liq_abonos']['capital'] ?? 0) + ($detT['liq_abonos']['comision'] ?? 0), 2) }}</td></tr>
        <tr><td class="bold">- Liquidaciones Cambiate Pagos</td><td class="text-right">0.00</td><td class="text-right">0.00</td><td class="text-right">0.00</td></tr>
        <tr><td class="bold">- Adjudicaciones</td><td class="text-right">{{ number_format($detT['adj_normal']['capital'] ?? 0, 2) }}</td><td class="text-right">{{ number_format($detT['adj_normal']['comision'] ?? 0, 2) }}</td><td class="text-right">{{ number_format(($detT['adj_normal']['capital'] ?? 0) + ($detT['adj_normal']['comision'] ?? 0), 2) }}</td></tr>
        <tr><td class="bold">- Adjudicaciones de Oro</td><td class="text-right">{{ number_format($detT['adj_oro']['capital'] ?? 0, 2) }}</td><td class="text-right">{{ number_format($detT['adj_oro']['comision'] ?? 0, 2) }}</td><td class="text-right">{{ number_format(($detT['adj_oro']['capital'] ?? 0) + ($detT['adj_oro']['comision'] ?? 0), 2) }}</td></tr>
        <tr><td colspan="4" style="height: 5px;"></td></tr>
        <tr><td class="bold">Refrendos</td><td class="text-right">0.00</td><td class="text-right">{{ number_format($detT['refrendos']['comision'] ?? 0, 2) }}</td><td class="text-right">{{ number_format($detT['refrendos']['comision'] ?? 0, 2) }}</td></tr>
        <tr><td colspan="4" style="height: 5px;"></td></tr>
        <tr><td class="bold">Por Cobrar Vigente</td><td class="text-right">{{ number_format($tVigCap, 2) }}</td><td class="text-right">{{ number_format($tVigCom, 2) }}</td><td class="text-right">{{ number_format($tVigCap + $tVigCom, 2) }}</td></tr>
        <tr><td class="bold">Por Cobrar Vencido</td><td class="text-right">{{ number_format($tVenCap, 2) }}</td><td class="text-right">{{ number_format($tVenCom, 2) }}</td><td class="text-right">{{ number_format($tVenCap + $tVenCom, 2) }}</td></tr>
        <tr class="sub-line"><td></td><td class="text-right">{{ number_format($tVigCap + $tVenCap, 2) }}</td><td class="text-right">{{ number_format($tVigCom + $tVenCom, 2) }}</td><td class="text-right">{{ number_format($tVigCap + $tVenCap + $tVigCom + $tVenCom, 2) }}</td></tr>
        <tr><td colspan="4" style="height: 5px;"></td></tr>
        <tr><td class="bold">Posible Adjudicación &nbsp;&nbsp;&nbsp; {{ $detT['adjudicado']['cantidad'] ?? 0 }}</td><td class="text-right">{{ number_format($detT['adjudicado']['capital'] ?? 0, 2) }}</td><td class="text-right">{{ number_format($detT['adjudicado']['comision'] ?? 0, 2) }}</td><td class="text-right">{{ number_format(($detT['adjudicado']['capital'] ?? 0) + ($detT['adjudicado']['comision'] ?? 0), 2) }}</td></tr>
        <tr><td colspan="4" style="height: 10px;"></td></tr>
        <tr><td colspan="3" class="text-right" style="color: #444;">Ajuste Diferencial:</td><td class="text-right" style="color: #444;">{{ number_format($rc['ajuste_diferencial'] ?? 0, 2) }}</td></tr>
        <tr><td colspan="3" class="text-right bold" style="font-size: 10px;">Total de Pagos + Tradicional (Vigente y Vencido):</td><td class="text-right bold" style="font-size: 10px;">{{ number_format($totalCarteraCap, 2) }}</td></tr>
    </tbody>
</table>

<div class="page-break"></div>

<!-- ======================== PÁGINA 3: RESUMEN DE CAPITAL ======================== -->
<div class="rpt-header text-center">
    <div class="rpt-title">{{ $empresa }}</div>
    <div class="rpt-sub">{{ $razon }}</div>
    <div class="rpt-sub">SISTEMA DE CASAS DE EMPEÑO "SICAE"</div>
    <div class="rpt-sub">CARTERA</div>
</div>
<table class="meta-table">
    <tr>
        <td style="width: 40%;">FECHA: {{ $fechaHoy }}</td>
        <td style="width: 30%; text-align: right;">PAG: &nbsp; 3</td>
        <td style="width: 30%; text-align: right;">HORA: {{ $horaHoy }}<br><span style="font-size: 7.5px;">Sicae0208020103.RPT</span></td>
    </tr>
</table>
<div class="bold" style="font-size: 11px; margin-bottom: 4px;">FECHA DE CARTERA: {{ $fechaReporte }}</div>
<div class="banner-bar">C A R T E R A</div>

<div class="cap-banner">R E S U M E N &nbsp; D E &nbsp; C A P I T A L</div>

<table class="cap-table">
    <tr>
        <td style="font-size: 16px; letter-spacing: 3px; text-align: right; width: 48%;">Capital:</td>
        <td style="font-size: 16px; text-align: left; padding-left: 12px;">${{ number_format($capitalCalculado, 2) }}</td>
    </tr>
    <tr>
        <td></td>
        <td style="font-size: 10px; padding-left: 12px;">${{ number_format($rc['capital'], 2) }}</td>
    </tr>
    <tr>
        <td style="text-align: right; font-size: 9px; padding-top: 8px;">DIFERENCIA:</td>
        <td style="font-size: 9px; padding-left: 12px; padding-top: 8px;">${{ number_format($rc['diferencia'], 2) }}</td>
    </tr>
    <tr><td colspan="2" style="height: 12px;"></td></tr>
    <tr><td>+ GASTOS CARTERA PENDIENTE:</td><td class="text-right">{{ number_format($rc['gastos_cartera_pendiente'], 2) }}</td></tr>
    <tr><td>+ GASTOS PENDIENTES DE PAGO:</td><td class="text-right">{{ number_format($rc['gastos_pendientes_pago'], 2) }}</td></tr>
    <tr><td>+ SALDO EN CAJA:</td><td class="text-right">{{ number_format($rc['saldo_en_caja'], 2) }}</td></tr>
    <tr><td>+ CONTRATOS VIGENTES:</td><td class="text-right">{{ number_format($rc['contratos_vigentes'], 2) }}</td></tr>
    <tr><td>+ COMPRAS MENORES DE 100:</td><td class="text-right">{{ number_format($rc['compras_menores_100'], 2) }}</td></tr>
    <tr><td>- ENTRADAS POR PRESTAMO:</td><td class="text-right">{{ number_format($rc['entradas_prestamo'], 2) }}</td></tr>
    <tr><td>- RECARGOS:</td><td class="text-right">{{ number_format($rc['recargos'], 2) }}</td></tr>
    <tr><td>- ALMACENAJE:</td><td class="text-right">{{ number_format($rc['almacenaje'], 2) }}</td></tr>
    <tr><td>- VENTAS DE APARATOS:</td><td class="text-right">{{ number_format($rc['venta_aparatos'], 2) }}</td></tr>
    <tr><td>- VENTAS DE ORO:</td><td class="text-right">{{ number_format($rc['venta_oro'] ?? 0, 2) }}</td></tr>
    <tr><td>- ENTRADAS VARIAS:</td><td class="text-right">{{ number_format($rc['entradas_varias'] ?? 0, 2) }}</td></tr>
    <tr><td>- ABONITOS:</td><td class="text-right">{{ number_format($rc['abonitos'], 2) }}</td></tr>
    <tr><td>+ AJUSTE POR REDONDEO:</td><td class="text-right">{{ number_format($rc['ajuste_redondeo'] ?? 0, 2) }}</td></tr>
    <tr><td>+ AJUSTE DIFERENCIAL:</td><td class="text-right">{{ number_format($rc['ajuste_diferencial'] ?? 0, 2) }}</td></tr>
</table>

</body>
</html>
