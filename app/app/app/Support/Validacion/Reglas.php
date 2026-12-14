<?php

namespace App\Support\Validacion;

use App\Rules\EdadEntre;
use App\Rules\FormatoCampo;
use App\Rules\RucValido;
use Carbon\Carbon;

/**
 * Catálogo único de reglas de validación y saneamiento para controladores e importadores.
 */
class Reglas
{
    /**
     * Nombres y apellidos de persona: solo letras (incluye tildes, ñ, ü) y espacios, mínimo 2 letras.
     *
     * @return list<mixed>
     */
    public static function nombrePersona(bool $requerido = true, int $max = 100): array
    {
        return self::envolver($requerido, [
            'string',
            'min:2',
            "max:{$max}",
            new FormatoCampo(
                '/^(?=(?:.*[A-Za-zÁÉÍÓÚÜÑáéíóúüñ]){2,})[A-Za-zÁÉÍÓÚÜÑáéíóúüñ ]+$/u',
                'El campo :attribute solo admite letras y espacios.'
            ),
        ]);
    }

    /**
     * Nombres de catálogos (sede, área, cargo, categoría, almacén, clínica, etc.).
     *
     * @return list<mixed>
     */
    public static function nombreCatalogo(bool $requerido = true, int $max = 120): array
    {
        return self::envolver($requerido, [
            'string',
            'min:2',
            "max:{$max}",
            new FormatoCampo(
                '/^[A-Za-zÁÉÍÓÚÜÑáéíóúüñ][A-Za-zÁÉÍÓÚÜÑáéíóúüñ0-9 \-"\/()]*$/u',
                'Solo se permiten letras, números, espacios y guiones.'
            ),
        ]);
    }

    /**
     * Razón social de empresa (permite puntos, comas, &, guion y apóstrofo).
     *
     * @return list<mixed>
     */
    public static function razonSocial(bool $requerido = true, int $max = 200): array
    {
        return self::envolver($requerido, [
            'string',
            'min:3',
            "max:{$max}",
            new FormatoCampo(
                '/^(?=.*[A-Za-zÁÉÍÓÚÜÑáéíóúüñ0-9])[A-Za-zÁÉÍÓÚÜÑáéíóúüñ0-9 .,&\'()-]+$/u',
                'La razón social contiene caracteres no permitidos.'
            ),
        ]);
    }

    /**
     * Código interno (material, almacén, centro de costo, ruta, tipo de evaluación).
     *
     * @return list<mixed>
     */
    public static function codigoInterno(bool $requerido = true, int $max = 30): array
    {
        return self::envolver($requerido, [
            'string',
            'min:2',
            "max:{$max}",
            new FormatoCampo(
                '/^[A-Z0-9-]+$/',
                'El código solo admite letras mayúsculas, números y guiones (sin espacios).'
            ),
        ]);
    }

    /**
     * DNI peruano de 8 dígitos.
     *
     * @return list<mixed>
     */
    public static function dni(bool $requerido = true): array
    {
        return self::envolver($requerido, [
            'string',
            'digits:8',
        ]);
    }

    /**
     * RUC peruano de 11 dígitos con prefijo válido y dígito verificador SUNAT.
     *
     * @return list<mixed>
     */
    public static function ruc(bool $requerido = true): array
    {
        return self::envolver($requerido, [
            'string',
            new RucValido(),
        ]);
    }

    /**
     * Carnet de extranjería o pasaporte (alfanumérico, 9 a 12 caracteres).
     *
     * @return list<mixed>
     */
    public static function carnetExtranjeria(bool $requerido = true): array
    {
        return self::envolver($requerido, [
            'string',
            new FormatoCampo(
                '/^[A-Za-z0-9]{9,12}$/',
                'El documento solo admite letras y números.'
            ),
        ]);
    }

    /**
     * Teléfono peruano: celular de 9 dígitos que empieza en 9, o fijo de 6 a 8 dígitos (con +51 o 0 opcional).
     *
     * @return list<mixed>
     */
    public static function telefono(bool $requerido = true): array
    {
        return self::envolver($requerido, [
            'string',
            'max:20',
            new FormatoCampo(
                '/^(?:\+?51)?(?:9\d{8}|0?\d{6,8})$/',
                'Ingresa un teléfono válido (celular de 9 dígitos que empieza en 9, o fijo).'
            ),
        ]);
    }

    /**
     * Correo electrónico válido.
     *
     * @return list<mixed>
     */
    public static function correo(bool $requerido = true, int $max = 150): array
    {
        return self::envolver($requerido, [
            'string',
            'email:rfc',
            "max:{$max}",
        ]);
    }

    /**
     * Placa vehicular peruana (ej. ABC-123 o A1B123).
     *
     * @return list<mixed>
     */
    public static function placa(bool $requerido = true): array
    {
        return self::envolver($requerido, [
            'string',
            'max:10',
            new FormatoCampo(
                '/^[A-Z0-9]{3}-?\d{3}$/',
                'La placa debe tener el formato ABC-123.'
            ),
        ]);
    }

    /**
     * Licencia de conducir peruana (una letra seguida de 8 dígitos, ej. Q12345678).
     *
     * @return list<mixed>
     */
    public static function licenciaConducir(bool $requerido = true): array
    {
        return self::envolver($requerido, [
            'string',
            'max:15',
            new FormatoCampo(
                '/^[A-Z]\d{8}$/',
                'La licencia debe ser una letra seguida de 8 dígitos (ej. Q12345678).'
            ),
        ]);
    }

    /**
     * Serie-número de comprobante o guía de remisión (ej. F001-123, T001-4567).
     *
     * @return list<mixed>
     */
    public static function serieNumero(bool $requerido = true, int $max = 20): array
    {
        return self::envolver($requerido, [
            'string',
            "max:{$max}",
            new FormatoCampo(
                '/^[A-Z0-9]{4}-\d{1,8}$/',
                'Usa el formato SERIE-NÚMERO (ej. F001-123).'
            ),
        ]);
    }

    /**
     * Texto libre seguro (sin etiquetas HTML ni símbolos de control).
     *
     * @return list<mixed>
     */
    public static function textoLibre(bool $requerido = true, int $min = 1, int $max = 500): array
    {
        return self::envolver($requerido, [
            'string',
            "min:{$min}",
            "max:{$max}",
            new FormatoCampo(
                '/^(?=.*[^\s])[\p{L}\p{N}\s.,;:()\p{Pd}\/#°\'"]+$/u',
                'El texto contiene caracteres no permitidos (< > { } …).'
            ),
        ]);
    }

    /**
     * Motivo de rechazo, anulación, extorno o nota de crédito (mínimo 10 caracteres y al menos una palabra).
     *
     * @return list<mixed>
     */
    public static function motivo(bool $requerido = true, int $min = 10, int $max = 500): array
    {
        return self::envolver($requerido, [
            'string',
            "max:{$max}",
            new FormatoCampo(
                '/^(?=.{'.$min.',}$)(?=.*[A-Za-zÁÉÍÓÚÜÑáéíóúüñ]{2,})[\p{L}\p{N}\s.,;:()\p{Pd}\/#°\'"]+$/su',
                "Describe el motivo con al menos {$min} caracteres."
            ),
        ]);
    }

    /**
     * Monto monetario en soles/dólares: hasta 2 decimales y tope razonable.
     *
     * @return list<mixed>
     */
    public static function monto(bool $requerido = true, bool $permitirCero = false, float $max = 99999999.99): array
    {
        $minRule = $permitirCero ? 'min:0' : 'gt:0';

        return self::envolver($requerido, [
            'numeric',
            'decimal:0,2',
            $minRule,
            "max:{$max}",
        ]);
    }

    /**
     * Cantidad logística: hasta 3 decimales y tope razonable.
     *
     * @return list<mixed>
     */
    public static function cantidad(bool $requerido = true, bool $permitirCero = false, float $max = 9999999.999): array
    {
        $minRule = $permitirCero ? 'min:0' : 'gt:0';

        return self::envolver($requerido, [
            'numeric',
            'decimal:0,3',
            $minRule,
            "max:{$max}",
        ]);
    }

    /**
     * Fecha de nacimiento de trabajador (18 a 70 años).
     *
     * @return list<mixed>
     */
    public static function fechaNacimiento(bool $requerido = true, int $minEdad = 18, int $maxEdad = 70): array
    {
        return self::envolver($requerido, [
            'date',
            new EdadEntre($minEdad, $maxEdad),
        ]);
    }

    /**
     * Fecha dentro de un rango explícito (YYYY-MM-DD).
     *
     * @return list<mixed>
     */
    public static function fechaRango(
        bool $requerido = true,
        string $min = '2000-01-01',
        string $max = '2100-12-31',
    ): array {
        return self::envolver($requerido, [
            'date',
            "after_or_equal:{$min}",
            "before_or_equal:{$max}",
        ]);
    }

    /**
     * Esquema de rotación minera (ej. 14x7, 21x7).
     *
     * @return list<mixed>
     */
    public static function esquemaRotacion(bool $requerido = false): array
    {
        return self::envolver($requerido, [
            'string',
            'max:10',
            new FormatoCampo(
                '/^\d{1,2}x\d{1,2}$/i',
                'El esquema de rotación debe tener el formato días trabajo x días descanso (ej. 14x7).'
            ),
        ]);
    }

    /**
     * Abreviatura de catálogo (ej. KG, UND, TM).
     *
     * @return list<mixed>
     */
    public static function abreviatura(bool $requerido = true): array
    {
        return self::envolver($requerido, [
            'string',
            new FormatoCampo(
                '/^[A-Za-z0-9]{1,10}$/',
                'La abreviatura solo admite letras y números (1 a 10 caracteres).'
            ),
        ]);
    }

    /**
     * Fecha de hoy en formato Y-m-d.
     */
    public static function hoy(int $diasDesplazamiento = 0): string
    {
        $fecha = Carbon::today();

        return ($diasDesplazamiento >= 0
            ? $fecha->addDays($diasDesplazamiento)
            : $fecha->subDays(abs($diasDesplazamiento))
        )->format('Y-m-d');
    }

    /**
     * Fecha hace N años en formato Y-m-d.
     */
    public static function haceAnios(int $anios): string
    {
        return Carbon::today()->subYears($anios)->format('Y-m-d');
    }

    /**
     * Fecha en N años adelante en formato Y-m-d.
     */
    public static function enAnios(int $anios): string
    {
        return Carbon::today()->addYears($anios)->format('Y-m-d');
    }

    /**
     * Colapsa espacios múltiples y recorta extremos en nombres/textos.
     */
    public static function limpiarEspacios(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $limpio = preg_replace('/\s+/u', ' ', trim($valor));

        return $limpio === '' ? null : $limpio;
    }

    /**
     * Limpia espacios y convierte a mayúsculas (códigos, placas, licencias, series).
     */
    public static function aMayusculas(?string $valor): ?string
    {
        $limpio = self::limpiarEspacios($valor);

        return $limpio === null ? null : mb_strtoupper($limpio, 'UTF-8');
    }

    /**
     * Normaliza teléfono quitando espacios y guiones.
     */
    public static function limpiarTelefono(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $limpio = preg_replace('/[\s\-()]+/', '', trim($valor));

        return $limpio === '' ? null : $limpio;
    }

    /**
     * Limpia espacios y convierte a minúsculas (correos).
     */
    public static function aMinusculas(?string $valor): ?string
    {
        $limpio = self::limpiarEspacios($valor);

        return $limpio === null ? null : mb_strtolower($limpio, 'UTF-8');
    }

    /**
     * @param  list<mixed>  $reglas
     * @return list<mixed>
     */
    private static function envolver(bool $requerido, array $reglas): array
    {
        return array_merge([$requerido ? 'required' : 'nullable'], $reglas);
    }
}
