<?php

namespace App\Enums;

enum TipoMovimientoPago: int
{
    case REFRENDO = 3;
    case LIQUIDACION = 4;
    case ABONO_CAPITAL = 5;
    case PAGO_CUOTA = 6;

    public function label(): string
    {
        return match ($this) {
            self::REFRENDO => 'Refrendo Tradicional',
            self::LIQUIDACION => 'Liquidación / Desempeño',
            self::ABONO_CAPITAL => 'Abono a Capital',
            self::PAGO_CUOTA => 'Pago de Cuota (Plan Pagos)',
        };
    }

    public function codigoCorto(): string
    {
        return match ($this) {
            self::REFRENDO => 'R',
            self::LIQUIDACION => 'D',
            self::ABONO_CAPITAL => 'A',
            self::PAGO_CUOTA => 'P',
        };
    }

    /**
     * Todos los tipos que representan cobranza de pagos de boletas.
     *
     * @return array<int>
     */
    public static function todos(): array
    {
        return [
            self::REFRENDO->value,
            self::LIQUIDACION->value,
            self::ABONO_CAPITAL->value,
            self::PAGO_CUOTA->value,
        ];
    }

    /**
     * Tipos que amortizan capital.
     *
     * @return array<int>
     */
    public static function conCapital(): array
    {
        return [
            self::LIQUIDACION->value,
            self::ABONO_CAPITAL->value,
            self::PAGO_CUOTA->value,
        ];
    }
}
