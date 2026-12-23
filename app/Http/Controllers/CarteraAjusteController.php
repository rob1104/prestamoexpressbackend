<?php

namespace App\Http\Controllers;

use App\Models\CarteraAjuste;
use App\Services\ResumenCapitalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CarteraAjusteController extends Controller
{
    public function __construct(private ResumenCapitalService $resumenService)
    {
    }

    /**
     * Devuelve los valores calculados del sistema, el ajuste global activo y el historial.
     */
    public function show()
    {
        $calculo = $this->resumenService->calcularConAjustes();

        $historial = CarteraAjuste::with('user:id,name')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => array_merge($calculo, [
                'historial' => $historial,
            ]),
        ]);
    }

    /**
     * Guarda una nueva versión del ajuste global activo (conservando historial completo).
     */
    public function update(Request $request)
    {
        $rules = [
            'motivo' => 'required|string|max:255',
            'fecha_corte_migracion' => 'nullable|date',
            'capital_objetivo_vb6' => 'nullable|numeric',
            'saldo_inicial_cartera_capital' => 'nullable|numeric',
            'saldo_inicial_cartera_comision' => 'nullable|numeric',
        ];

        foreach (CarteraAjuste::CAMPOS_RESUMEN as $campo) {
            $rules[$campo] = 'nullable|numeric';
        }

        $validated = $request->validate($rules);

        $nuevo = DB::transaction(function () use ($validated) {
            $activo = CarteraAjuste::where('activo', true)->lockForUpdate()->first();

            if ($activo && $activo->bloqueado) {
                throw ValidationException::withMessages([
                    'bloqueado' => 'Los ajustes de cartera están bloqueados. Desbloquéelos primero si necesita modificarlos.',
                ]);
            }

            // Desactivar la versión anterior para mantener exactamente un ajuste global activo
            CarteraAjuste::where('activo', true)->update(['activo' => false]);

            $payload = [
                'activo' => true,
                'bloqueado' => false,
                'fecha_corte_migracion' => $validated['fecha_corte_migracion'] ?? now()->toDateString(),
                'capital_objetivo_vb6' => (float) ($validated['capital_objetivo_vb6'] ?? 0),
                'saldo_inicial_cartera_capital' => (float) ($validated['saldo_inicial_cartera_capital'] ?? 0),
                'saldo_inicial_cartera_comision' => (float) ($validated['saldo_inicial_cartera_comision'] ?? 0),
                'motivo' => trim($validated['motivo']),
                'user_id' => Auth::id() ?? 1,
            ];

            foreach (CarteraAjuste::CAMPOS_RESUMEN as $campo) {
                $payload[$campo] = round((float) ($validated[$campo] ?? 0), 2);
            }

            return CarteraAjuste::create($payload);
        });

        $calculo = $this->resumenService->calcularConAjustes($nuevo);

        return response()->json([
            'status' => 'success',
            'message' => 'Ajuste global de cartera guardado correctamente.',
            'data' => $calculo,
        ]);
    }

    /**
     * Bloquea o desbloquea el ajuste global activo para evitar cambios accidentales.
     */
    public function toggleBloqueo(Request $request)
    {
        $request->validate([
            'bloqueado' => 'required|boolean',
            'motivo' => 'nullable|string|max:255',
        ]);

        $ajuste = CarteraAjuste::activoGlobal();

        if (!$ajuste) {
            $ajuste = CarteraAjuste::create([
                'activo' => true,
                'bloqueado' => (bool) $request->bloqueado,
                'motivo' => $request->input('motivo') ?: ($request->bloqueado ? 'Bloqueo inicial' : 'Desbloqueo inicial'),
                'user_id' => Auth::id() ?? 1,
            ]);
        } else {
            $ajuste->bloqueado = (bool) $request->bloqueado;
            if ($request->filled('motivo')) {
                $ajuste->motivo = trim($request->motivo);
            }
            $ajuste->save();
        }

        return response()->json([
            'status' => 'success',
            'message' => $ajuste->bloqueado
                ? 'Ajustes de cartera bloqueados correctamente.'
                : 'Ajustes de cartera desbloqueados.',
            'data' => $ajuste,
        ]);
    }
}
