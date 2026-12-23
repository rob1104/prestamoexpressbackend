<?php

use App\Http\Controllers\AbonitoController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\BoletaBloqueoController;
use App\Http\Controllers\BoletaController;
use App\Http\Controllers\BoletaMovimientoPagoController;
use App\Http\Controllers\BoletaPlazoController;
use App\Http\Controllers\BoletaReporteController;
use App\Http\Controllers\CancelacionMovimientoController;
use App\Http\Controllers\CatalogoJoyeriaController;
use App\Http\Controllers\CierreDiarioController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\CotizacionOroController;
use App\Http\Controllers\CotizacionPlataController;
use App\Http\Controllers\MovimientoCajaController;
use App\Http\Controllers\PagoController;
use App\Http\Controllers\ParametrosController;
use App\Http\Controllers\PlanPagosEspecialController;
use App\Http\Controllers\PromocionController;
use App\Http\Controllers\ReporteCarteraController;
use App\Http\Controllers\ReporteCorteVb6Controller;
use App\Http\Controllers\ReporteFlujoCajaController;
use App\Http\Controllers\ReportesController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FlujoCajaController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VentaElectronicosController;
use App\Http\Controllers\VentaJoyeriaController;
use App\Http\Controllers\DatabaseAdminController;
use App\Http\Controllers\DiaFestivoController;
use App\Http\Controllers\AutorizacionSupervisorController;
use App\Http\Controllers\CarteraAjusteController;
use App\Http\Controllers\CorteSabadoController;
use App\Http\Controllers\FlujoConceptoController;
use App\Http\Controllers\AdjudicacionController;
use App\Http\Controllers\ArqueoCajaController;
use App\Http\Controllers\ProfileController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('/user', function (Request $request) {
        $user = $request->user();
        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'roles' => $user->getRoleNames(),
            'permissions' => $user->getAllPermissions()->pluck('name'),
            'active' => $user->active
        ]);
    });

    Route::put('/profile', [ProfileController::class, 'update']);
    Route::get('/roles/names', [RoleController::class, 'getRolesName'])->name('roles.names');
    Route::get('/activity-logs', [ActivityLogController::class, 'index'])
        ->middleware('role_or_permission:Administrador|ver logs')
        ->name('activity-log');
    Route::apiResource('roles', RoleController::class)
        ->middleware('role_or_permission:Administrador|ver roles|crear roles|editar roles|borrar roles');
    Route::get('/permissions', [RoleController::class, 'getAllPermissions'])
        ->middleware('role_or_permission:Administrador|ver roles|crear roles|editar roles')
        ->name('permissions.all');
    // Adjudicaciones (Manual, Automática y Recuperación)
    Route::prefix('adjudicaciones')->middleware('role_or_permission:Administrador|ver boletas|editar boletas')->group(function () {
        Route::get('/', [AdjudicacionController::class, 'index']);
        Route::get('/buscar/{folio}', [AdjudicacionController::class, 'buscarBoleta']);
        Route::post('/manual', [AdjudicacionController::class, 'adjudicarManual']);
        Route::get('/automatica/preview', [AdjudicacionController::class, 'previewAutomatica']);
        Route::post('/automatica/ejecutar', [AdjudicacionController::class, 'ejecutarAutomatica']);
        Route::post('/revertir/{id}', [AdjudicacionController::class, 'revertirAdjudicacion']);
    });

    // Bloqueos de Boletas y Reportes de Extravío (A1)
    Route::prefix('boletas-bloqueos')->middleware('role_or_permission:Administrador|editar boletas')->group(function () {
        Route::get('/', [BoletaBloqueoController::class, 'index']);
        Route::post('/{boletaId}/bloquear', [BoletaBloqueoController::class, 'bloquear']);
        Route::post('/{boletaId}/desbloquear', [BoletaBloqueoController::class, 'desbloquear']);
    });

    Route::prefix('boletas-reportes')->middleware('role_or_permission:Administrador|ver boletas|editar boletas')->group(function () {
        Route::get('/', [BoletaReporteController::class, 'index']);
        Route::post('/{boletaId}/reportar', [BoletaReporteController::class, 'reportar']);
        Route::post('/{boletaId}/quitar', [BoletaReporteController::class, 'quitar']);
    });

    // Plazos / Prórrogas (A4)
    Route::prefix('boletas-plazos')->middleware('role_or_permission:Administrador|editar boletas')->group(function () {
        Route::get('/', [BoletaPlazoController::class, 'index']);
        Route::post('/', [BoletaPlazoController::class, 'store']);
        Route::post('/{id}/cancelar', [BoletaPlazoController::class, 'cancelar']);
    });

    // Cancelación / Reverso de Movimientos (A2)
    Route::prefix('movimientos-cancelaciones')->middleware('role_or_permission:Administrador|editar boletas|eliminar boletas')->group(function () {
        Route::get('/', [CancelacionMovimientoController::class, 'index']);
        Route::post('/{pagoId}/cancelar', [CancelacionMovimientoController::class, 'cancelar']);
    });

    // Abonitos en Custodia (A5)
    Route::prefix('abonitos')->group(function () {
        Route::get('/', [AbonitoController::class, 'index']);
        Route::get('/boleta/{boletaId}', [AbonitoController::class, 'porBoleta']);
        Route::post('/', [AbonitoController::class, 'store'])->middleware('cierre.diario');
        Route::post('/{id}/cancelar', [AbonitoController::class, 'cancelar'])
            ->middleware('role_or_permission:Administrador|editar boletas|realizar movimientos caja');
        Route::post('/{id}/revertir', [AbonitoController::class, 'revertir'])
            ->middleware('role_or_permission:Administrador|editar boletas');
    });

    // Autorización de Supervisor en ventanilla (SICAe2015: 9901.frm)
    Route::post('/auth/autorizar-supervisor', [AutorizacionSupervisorController::class, 'autorizar']);

    Route::prefix('/users')->middleware('role_or_permission:Administrador|ver usuarios|crear usuarios|editar usuarios|borrar usuarios')->group(function () {
        Route::get('/', [UserController::class, 'index'])->name('users.index');
        Route::post('/', [UserController::class, 'store'])->name('users.store');
        Route::put('/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('/{user}', [UserController::class, 'destroy'])->name('users.destroy');
        Route::patch('/{user}/toggle', [UserController::class, 'toggleStatus'])->name('users.toggleStatus');
    });
    Route::get('/clientes/search', [ClienteController::class, 'search'])->name('clientes.search');
    Route::apiResource('clientes', ClienteController::class);
    Route::get('/clientes/ines/{path}', [ClienteController::class, 'verIne'])->where('path', '.*');
    Route::get('/clientes/{cliente}/stats', [ClienteController::class, 'resumenOperaciones']);
    Route::patch('/clientes/{id}/clasificacion', [ClienteController::class, 'updateClasificacion'])->name('clientes.updateClasificacion');
    Route::patch('/clientes/{id}/boletinar', [ClienteController::class, 'boletinar'])
        ->middleware('role_or_permission:Administrador|editar clientes')
        ->name('clientes.boletinar');

    Route::prefix('/config')->group(function () {
        Route::get('/cotizacionoro', [CotizacionOroController::class, 'index'])->name('config.cotizacionoro.index');
        Route::post('/cotizacionoro/bulk-update', [CotizacionOroController::class, 'bulkUpdate'])
            ->middleware('role_or_permission:Administrador|configurar cotizacion oro')
            ->name('config.cotizacionoro.update');
        Route::get('/cotizacionplata', [CotizacionPlataController::class, 'index'])->name('config.cotizacionplata.index');
        Route::post('/cotizacionplata/bulk-update', [CotizacionPlataController::class, 'bulkUpdate'])
            ->middleware('role_or_permission:Administrador|configurar cotizacion oro')
            ->name('config.cotizacionplata.update');
        Route::get('/parametros', [ParametrosController::class, 'index'])->name('config.parametros.index');
        Route::post('/parametros', [ParametrosController::class, 'store'])
            ->middleware('role_or_permission:Administrador|configurar parametros')
            ->name('config.parametros.store');

        Route::get('/dias-festivos', [DiaFestivoController::class, 'index'])->name('config.dias-festivos.index');
        Route::post('/dias-festivos', [DiaFestivoController::class, 'store'])
            ->middleware('role_or_permission:Administrador|configurar parametros')
            ->name('config.dias-festivos.store');
        Route::put('/dias-festivos/{diaFestivo}', [DiaFestivoController::class, 'update'])
            ->middleware('role_or_permission:Administrador|configurar parametros')
            ->name('config.dias-festivos.update');
        Route::delete('/dias-festivos/{diaFestivo}', [DiaFestivoController::class, 'destroy'])
            ->middleware('role_or_permission:Administrador|configurar parametros')
            ->name('config.dias-festivos.destroy');
    });

    Route::prefix('/reportes')->group(function() {
        Route::get('/cartera', [ReporteCarteraController::class, 'generarReporteCartera'])->name('reportes.cartera');
        Route::get('/cartera/url-firmada', [ReporteCarteraController::class, 'generaUrlFirmadaReporteCartera']);
        Route::get('/flujo-caja', [ReporteFlujoCajaController::class, 'generarFlujoCaja'])->name('reportes.flujocaja');
        Route::get('/flujo-caja/url-firmada', [ReporteFlujoCajaController::class, 'generarUrlFirmada']);

        Route::get('/cierre-diario', [ReportesController::class, 'cierreDiario']);
        Route::get('/cierre-diario/url-firmada-pdf', [ReportesController::class, 'cierreDiarioUrlFirmadaPdf']);
        
        Route::post('/detalles-movimientos/preview', [App\Http\Controllers\ReporteDetallesMovimientosController::class, 'preview']);
        Route::post('/detalles-movimientos/url-firmada-pdf', [App\Http\Controllers\ReporteDetallesMovimientosController::class, 'urlFirmadaPdf']);
    });

    Route::prefix('/historial-cliente')->group(function() {
        Route::get('/buscar', [App\Http\Controllers\HistorialClienteController::class, 'buscar']);
        Route::get('/boleta/{id}', [App\Http\Controllers\HistorialClienteController::class, 'obtenerBoleta']);
        Route::get('/estadisticas/{clienteId}', [App\Http\Controllers\HistorialClienteController::class, 'historiaGeneral']);
        Route::get('/boleta/{folio}/pdf-url', [App\Http\Controllers\HistorialClienteController::class, 'reportePdfUrl']);
    });

    Route::get('/promociones', [PromocionController::class, 'index'])->name('promociones.index');
    Route::post('/boletas/simular', [BoletaController::class, 'simular'])->name('boletas.simular');
    Route::post('/boletas', [BoletaController::class, 'store'])
        ->middleware(['cierre.diario', 'role_or_permission:Administrador|crear boletas'])
        ->name('boletas.store');
    Route::get('/boletas/{id}', [BoletaController::class, 'show'])->name('boletas.show');
    Route::post('/boletas/pagos/refrendo', [PagoController::class, 'registrarRefrendo'])
        ->middleware('cierre.diario')
        ->name('boletas.refrendo');
    Route::post('/boletas/pagos/liquidacion', [BoletaController::class, 'procesarLiquidacion'])
        ->middleware('cierre.diario');
    Route::post('/boletas/pagos/abono', [BoletaController::class, 'procesarAbono'])
        ->middleware('cierre.diario');
    Route::post('/boletas/{id}/cancelar', [BoletaController::class, 'cancelar'])
        ->middleware('role_or_permission:Administrador|cancelar boletas|eliminar boletas');
    Route::post('/boletas/{id}/copiar', [BoletaController::class, 'copiar'])
        ->middleware(['cierre.diario', 'role_or_permission:Administrador|crear boletas']);
    Route::get('/boletas/{id}/ticket-resumen', [BoletaController::class, 'ticketResumen']);
    Route::post('/adjudicaciones/{boletaId}/recuperar-prestamo', [AdjudicacionController::class, 'recuperarComoPrestamo'])
        ->middleware(['cierre.diario', 'role_or_permission:Administrador|editar boletas']);
    Route::get('/boletas', [BoletaController::class, 'index'])->name('boletas.index');
    Route::get('/boletas/{id}/pdf', [BoletaController::class, 'downloadPdf'])->name('boletas.pdf');
    Route::get('/boletas/{id}/detalles', [BoletaController::class, 'detalles']);

    Route::post('/movimientoscaja/{id}/registrar-efectivo', [MovimientoCajaController::class, 'registrarEfectivo'])->name('movimientoscaja.registrar-efectivo');

    Route::get('/movimientos/boleta/{id}/pagos', [BoletaMovimientoPagoController::class, 'consultaBoleta']);
    Route::post('/movimientos/registrar-pago', [BoletaMovimientoPagoController::class, 'registrarPago'])
        ->middleware('cierre.diario');

    // Movimientos Especiales Plan Pagos (A3)
    Route::get('/movimientos/liquidacion-anticipada/{boletaId}', [PlanPagosEspecialController::class, 'cotizarLiquidacionAnticipada']);
    Route::post('/movimientos/liquidacion-anticipada', [PlanPagosEspecialController::class, 'liquidacionAnticipada'])
        ->middleware('cierre.diario');
    Route::post('/movimientos/abono-capital-pagos', [PlanPagosEspecialController::class, 'abonoCapitalPagos'])
        ->middleware('cierre.diario');
    Route::post('/movimientos/cambiate-tradicional', [PlanPagosEspecialController::class, 'cambiateTradicional'])
        ->middleware('cierre.diario');
    Route::post('/movimientos/reestructuracion', [PlanPagosEspecialController::class, 'reestructuracion'])
        ->middleware('cierre.diario');
    Route::post('/movimientos/cambio-plan', [PlanPagosEspecialController::class, 'cambioPlan'])
        ->middleware('cierre.diario');
    Route::post('/movimientos/cambiate-pagos', [PlanPagosEspecialController::class, 'cambiatePagos'])
        ->middleware('cierre.diario');

    Route::get('cierre-diario/status', [CierreDiarioController::class, 'status'])->name('cierre-diario.status');
    Route::get('cierre-diario/historial', [CierreDiarioController::class, 'historial'])->name('cierre-diario.historial');
    Route::get('cierre-diario/reportes-urls', [CierreDiarioController::class, 'reportesUrls'])->name('cierre-diario.reportes-urls');
    Route::post('cierre-diario/procesar', [CierreDiarioController::class, 'ejecutarCierreManualmente'])
        ->middleware('role_or_permission:Administrador|cierre diario')
        ->name('cierre-diario.procesar');
    Route::post('cierre-diario/regresar', [CierreDiarioController::class, 'regresarCierre'])
        ->middleware('role:Administrador')
        ->name('cierre-diario.regresar');

    // Corte de Sábado (Salida semanal Domingo -> Sábado de Almacenaje y Recargos)
    Route::get('cierre-diario/corte-sabado/preview', [CorteSabadoController::class, 'preview'])
        ->middleware('role_or_permission:Administrador|cierre diario|ver caja');
    Route::post('cierre-diario/corte-sabado/ejecutar', [CorteSabadoController::class, 'ejecutar'])
        ->middleware(['cierre.diario', 'role_or_permission:Administrador|cierre diario|realizar movimientos caja']);

    Route::get('/ventas-joyeria/nota/{folio}', [VentaJoyeriaController::class, 'buscarNota']);
    Route::get('/ventas-joyeria/siguiente-folio', [VentaJoyeriaController::class, 'siguienteFolio']);
    Route::post('/ventas-joyeria/procesar', [VentaJoyeriaController::class, 'procesarVenta'])
        ->middleware(['cierre.diario', 'role_or_permission:Administrador|ventas joyeria']);

    Route::get('/catalogos-joyeria/categorias', [CatalogoJoyeriaController::class, 'getCategorias']);
    Route::post('/catalogos-joyeria/categorias', [CatalogoJoyeriaController::class, 'storeCategoria'])
        ->middleware('role_or_permission:Administrador|gestionar catalogos joyeria');
    Route::put('/catalogos-joyeria/categorias/{id}', [CatalogoJoyeriaController::class, 'updateCategoria'])
        ->middleware('role_or_permission:Administrador|gestionar catalogos joyeria');
    Route::delete('/catalogos-joyeria/categorias/{id}', [CatalogoJoyeriaController::class, 'destroyCategoria'])
        ->middleware('role_or_permission:Administrador|gestionar catalogos joyeria');

    Route::get('/catalogos-joyeria/clasificaciones', [CatalogoJoyeriaController::class, 'getClasificaciones']);
    Route::post('/catalogos-joyeria/clasificaciones', [CatalogoJoyeriaController::class, 'storeClasificacion'])
        ->middleware('role_or_permission:Administrador|gestionar catalogos joyeria');
    Route::put('/catalogos-joyeria/clasificaciones/{id}', [CatalogoJoyeriaController::class, 'updateClasificacion'])
        ->middleware('role_or_permission:Administrador|gestionar catalogos joyeria');
    Route::delete('/catalogos-joyeria/clasificaciones/{id}', [CatalogoJoyeriaController::class, 'destroyClasificacion'])
        ->middleware('role_or_permission:Administrador|gestionar catalogos joyeria');

    Route::get('/ventas-electronicos/siguiente-folio', [VentaElectronicosController::class, 'siguienteFolio']);
    Route::get('/ventas-electronicos/nota/{folio}', [VentaElectronicosController::class, 'buscarNota']);
    Route::post('/ventas-electronicos/procesar', [VentaElectronicosController::class, 'procesarVenta'])
        ->middleware(['cierre.diario', 'role_or_permission:Administrador|ventas electronicos']);

    Route::get('/caja/conceptos', [FlujoCajaController::class, 'getConceptos']);
    Route::get('/caja/movimientos', [FlujoCajaController::class, 'historial']);
    Route::get('/caja/pendientes', [FlujoCajaController::class, 'pendientes']);
    Route::get('/caja/inventario', [FlujoCajaController::class, 'inventarioCaja']);
    Route::apiResource('/flujo-conceptos', FlujoConceptoController::class)
        ->middleware('role_or_permission:Administrador|gestionar conceptos flujo');

    // Ajustes globales de migración de Cartera (ESTRICTAMENTE solo Administrador)
    Route::prefix('/config/cartera-ajustes')->middleware('role:Administrador')->group(function () {
        Route::get('/', [CarteraAjusteController::class, 'show']);
        Route::put('/', [CarteraAjusteController::class, 'update']);
        Route::post('/bloqueo', [CarteraAjusteController::class, 'toggleBloqueo']);
    });
    Route::post('/caja/entrada-manual', [FlujoCajaController::class, 'registrarEntrada'])
        ->middleware(['cierre.diario', 'role_or_permission:Administrador|realizar movimientos caja']);
    Route::post('/caja/salida-manual', [FlujoCajaController::class, 'registrarSalida'])
        ->middleware(['cierre.diario', 'role_or_permission:Administrador|realizar movimientos caja']);
    Route::post('/caja/movimiento/{id}/cancelar', [FlujoCajaController::class, 'cancelar'])
        ->middleware(['cierre.diario', 'role_or_permission:Administrador|realizar movimientos caja']);
    Route::post('/caja/movimiento/{id}/comprobar-gxc', [FlujoCajaController::class, 'comprobarGxc'])
        ->middleware(['cierre.diario', 'role_or_permission:Administrador|realizar movimientos caja']);
    Route::get('/caja/arqueo/resumen', [ArqueoCajaController::class, 'resumen'])
        ->middleware('role_or_permission:Administrador|realizar movimientos caja|ver caja');
    Route::get('/caja/arqueos', [ArqueoCajaController::class, 'index'])
        ->middleware('role_or_permission:Administrador|realizar movimientos caja|ver caja');
    Route::post('/caja/arqueo', [ArqueoCajaController::class, 'store'])
        ->middleware('role_or_permission:Administrador|realizar movimientos caja|ver caja');
    Route::get('/caja/movimiento/{id}/ticket-url', [FlujoCajaController::class, 'ticketUrlFirmada']);
    Route::get('/caja/check-apertura', [MovimientoCajaController::class, 'checkApertura']);
    Route::post('/caja/apertura', [MovimientoCajaController::class, 'registrarApertura']);
    // Route::get('reportes/flujo-caja', [ReportesController::class, 'flujoCaja']);
    Route::get('reportes/boletas-diarias', [ReportesController::class, 'boletasDiarias']);
    Route::get('reportes/boletas-diarias/url-firmada-pdf', [ReportesController::class, 'urlFirmadaBoletasDiariasPDF']);
    Route::get('/reportes/boletas-vencidas', [ReportesController::class, 'boletasVencidas']);
    Route::get('/reportes/boletas-vencidas/url-firmada-pdf', [ReportesController::class, 'boletasVencidasUrlFirmadaPdf']);
    //Route::get('/reportes/boletas-vencidas/url-firmada-excel', [ReportesController::class, 'boletasVencidasUrlFirmadaExcel']);
    // Reporte de Ventas Detallado
    Route::get('/reportes/ventas-detallado', [ReportesController::class, 'ventasDetallado']);
    Route::get('/reportes/ventas-detallado/url-firmada-pdf', [ReportesController::class, 'ventasUrlFirmadaPdf']);
    Route::get('/reportes/ventas-detallado/url-firmada-excel', [ReportesController::class, 'ventasUrlFirmadaExcel']);

    // Reporte de Compras Detallado
    Route::get('/reportes/compras-detallado', [ReportesController::class, 'comprasDetallado']);
    Route::get('/reportes/compras-detallado/url-firmada-pdf', [ReportesController::class, 'comprasUrlFirmadaPdf']);
    Route::get('/reportes/compras-detallado/url-firmada-excel', [ReportesController::class, 'comprasUrlFirmadaExcel']);

    Route::get('/reportes/pagos-almacenaje', [ReportesController::class, 'pagosAlmacenaje']);
    Route::get('/reportes/pagos-almacenaje/url-firmada-pdf', [ReportesController::class, 'pagosAlmacenajeUrlFirmadaPdf']);

    // Reporte de Gastos Pendientes
    Route::get('/reportes/gastos-pendientes', [ReportesController::class, 'gastosPendientes']);
    Route::get('/reportes/gastos-pendientes/url-firmada-pdf', [ReportesController::class, 'gastosPendientesUrlFirmadaPdf']);

    Route::get('/dashboard/resumen', [DashboardController::class, 'resumenDiario']);

    Route::prefix('/database')->group(function () {
        Route::get('/backups', [DatabaseAdminController::class, 'index'])->name('database.backups.index');
        Route::post('/backups', [DatabaseAdminController::class, 'store'])->name('database.backups.store');
        Route::delete('/backups/{filename}', [DatabaseAdminController::class, 'destroy'])->name('database.backups.destroy');
        Route::get('/backups/{filename}/download', [DatabaseAdminController::class, 'download'])->name('database.backups.download');
        Route::post('/backups/restore', [DatabaseAdminController::class, 'restore'])->name('database.backups.restore');
        Route::post('/reset', [DatabaseAdminController::class, 'reset'])->name('database.reset');
    });
});

Route::get('/reportes/cartera/pdf', [ReporteCarteraController::class, 'generarPDF'])->name('reportes.cartera.pdf')->middleware('signed');
Route::get('/reportes/flujo-caja/pdf', [ReporteFlujoCajaController::class, 'generarPDF'])->name('reporte.flujocaja.pdf')->middleware('signed');
Route::get('/reportes/boletas-diarias/pdf', [ReportesController::class, 'reporteBoletasDiariasPDF'])->name('reportes.boletas_diarias_pdf')->middleware('signed');

Route::get('/exportar/boletas-vencidas/pdf', [ReportesController::class, 'exportarBoletasPdf'])->name('reportes.boletas-vencidas.pdf')->middleware('signed');
Route::get('/exportar/boletas-vencidas/excel', [ReportesController::class, 'exportarBoletasExcel'])->name('reportes.boletas-vencidas.excel')->middleware('signed');
Route::get('/caja/movimiento/{id}/ticket', [FlujoCajaController::class, 'imprimirTicket'])->name('caja.movimiento.ticket')->middleware('signed');
// Descargas Ventas
Route::get('/exportar/ventas/pdf', [ReportesController::class, 'exportarVentasPdf'])->name('reportes.ventas.pdf')->middleware('signed');
Route::get('/exportar/ventas/excel', [ReportesController::class, 'exportarVentasExcel'])->name('reportes.ventas.excel')->middleware('signed');

// Descargas Compras
Route::get('/exportar/compras/pdf', [ReportesController::class, 'exportarComprasPdf'])->name('reportes.compras.pdf')->middleware('signed');
Route::get('/exportar/compras/excel', [ReportesController::class, 'exportarComprasExcel'])->name('reportes.compras.excel')->middleware('signed');
Route::get('/exportar/cierre-diario/pdf', [ReportesController::class, 'exportarCierreDiarioPdf'])->name('reportes.cierre-diario.pdf')->middleware('signed');
Route::get('/exportar/detalles-movimientos/pdf', [App\Http\Controllers\ReporteDetallesMovimientosController::class, 'generarPDF'])->name('reportes.detalles-movimientos.pdf')->middleware('signed');
Route::get('/exportar/pagos-almacenaje/pdf', [ReportesController::class, 'exportarPagosAlmacenajePdf'])->name('reportes.pagos_almacenaje.pdf')->middleware('signed');
Route::get('/exportar/gastos-pendientes/pdf', [ReportesController::class, 'exportarGastosPendientesPdf'])->name('reportes.gastos-pendientes.pdf')->middleware('signed');
Route::get('/exportar/corte/movimientos-flujo/pdf', [ReporteCorteVb6Controller::class, 'movimientosFlujoPdf'])->name('reportes.corte.movimientos_flujo.pdf')->middleware('signed');
Route::get('/exportar/corte/entradas-prestamos/pdf', [ReporteCorteVb6Controller::class, 'entradasPrestamosPdf'])->name('reportes.corte.entradas_prestamos.pdf')->middleware('signed');

Route::get('/historial-cliente/boleta/{folio}/pdf', [App\Http\Controllers\HistorialClienteController::class, 'reportePdf'])->name('historial.pdf')->middleware('signed');
