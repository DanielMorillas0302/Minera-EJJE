<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Valida una cadena contra una expresión regular con un mensaje específico y reutilizable.
 */
class FormatoCampo implements ValidationRule
{
    public function __construct(
        private readonly string $patron,
        private readonly string $mensaje,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) && ! is_numeric($value)) {
            $fail($this->mensaje);

            return;
        }

        if (! preg_match($this->patron, (string) $value)) {
            $fail($this->mensaje);
        }
    }
}
