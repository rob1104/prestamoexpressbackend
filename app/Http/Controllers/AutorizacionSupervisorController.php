<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Autorización de supervisor en ventanilla (SICAe2015: SisCasaEmpeño9901.frm).
 * Valida credenciales de un usuario activo con rol Administrador o Supervisor
 * y deja rastro en activity_log.
 */
class AutorizacionSupervisorController extends Controller
{
    public function autorizar(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'accion' => 'required|string|max:120',
            'referencia' => 'nullable|string|max:120',
        ]);

        $supervisor = User::where('email', $validated['email'])->first();

        if (!$supervisor || !$supervisor->active || !Hash::check($validated['password'], $supervisor->password)) {
            return response()->json([
                'message' => 'Credenciales de supervisor inválidas o usuario inactivo.',
            ], 401);
        }

        if (!$supervisor->hasAnyRole(['Administrador', 'Supervisor', 'SUPERVISOR'])) {
            return response()->json([
                'message' => 'El usuario no cuenta con permisos de Supervisor o Administrador.',
            ], 403);
        }

        activity('Autorización Supervisor')
            ->causedBy($supervisor)
            ->withProperties([
                'accion' => $validated['accion'],
                'referencia' => $validated['referencia'] ?? null,
                'solicitado_por' => $request->user()?->id,
            ])
            ->log("Autorizó: {$validated['accion']}");

        return response()->json([
            'status' => 'success',
            'message' => 'Autorización concedida.',
            'autorizado_por' => [
                'id' => $supervisor->id,
                'name' => $supervisor->name,
                'email' => $supervisor->email,
            ],
        ]);
    }
}
