<?php

namespace App\Http\Controllers;

use App\Models\CotizacionPlata;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Catálogo de Cotización de Plata (SICAe2015: SisCasaEmpeño02080311.frm).
 */
class CotizacionPlataController extends Controller
{
    public function index()
    {
        return response()->json(CotizacionPlata::orderBy('ley')->get());
    }

    public function bulkUpdate(Request $request)
    {
        $request->validate([
            'items' => 'required|array|min:1',
            'items.*.id' => 'required|exists:cotizacion_platas,id',
            'items.*.precio_nuevo' => 'required|numeric|min:0',
            'items.*.precio_bueno' => 'required|numeric|min:0',
            'items.*.precio_excelente' => 'required|numeric|min:0',
            'items.*.precio_compra' => 'required|numeric|min:0',
        ]);

        DB::transaction(function () use ($request) {
            foreach ($request->items as $item) {
                CotizacionPlata::where('id', $item['id'])->update([
                    'precio_nuevo' => $item['precio_nuevo'],
                    'precio_bueno' => $item['precio_bueno'],
                    'precio_excelente' => $item['precio_excelente'],
                    'precio_compra' => $item['precio_compra'],
                ]);
            }
        });

        return response()->json([
            'message' => 'Cotizaciones de plata actualizadas correctamente.',
            'data' => CotizacionPlata::orderBy('ley')->get(),
        ]);
    }
}
