<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Valida un RUC peruano de 11 dígitos usando prefijo válido (10, 15, 17, 20)
 * y el algoritmo de dígito verificador Módulo 11 de SUNAT.
 */
class RucValido implements ValidationRule
{
    private const PREFIJOS_VALIDOS = ['10', '15', '17', '20'];

    private const FACTORES = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $ruc = trim((string) $value);

        if (! preg_match('/^\d{11}$/', $ruc)) {
            $fail('El RUC no es válido (revisa los dígitos).');

            return;
        }

        if (! in_array(substr($ruc, 0, 2), self::PREFIJOS_VALIDOS, true)) {
            $fail('El RUC no es válido (revisa los dígitos).');

            return;
        }

        $suma = 0;
        for ($i = 0; $i < 10; $i++) {
            $suma += ((int) $ruc[$i]) * self::FACTORES[$i];
        }

        $complemento = 11 - ($suma % 11);
        $digitoEsperado = match ($complemento) {
            10 => 0,
            11 => 1,
            default => $complemento,
        };

        if ((int) $ruc[10] !== $digitoEsperado) {
            $fail('El RUC no es válido (revisa los dígitos).');
        }
    }
}
