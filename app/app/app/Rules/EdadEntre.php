<?php

namespace App\Rules;

use Carbon\Carbon;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Throwable;

/**
 * Valida que una fecha de nacimiento corresponda a una edad dentro del rango permitido.
 */
class EdadEntre implements ValidationRule
{
    public function __construct(
        private readonly int $min = 18,
        private readonly int $max = 70,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            $fecha = Carbon::parse((string) $value)->startOfDay();
        } catch (Throwable) {
            $fail('La fecha de nacimiento no es válida.');

            return;
        }

        $hoy = Carbon::today();
        $fechaMinima = $hoy->copy()->subYears($this->max);
        $fechaMaxima = $hoy->copy()->subYears($this->min);

        if ($fecha->lt($fechaMinima) || $fecha->gt($fechaMaxima)) {
            $fail("El trabajador debe tener entre {$this->min} y {$this->max} años.");
        }
    }
}
