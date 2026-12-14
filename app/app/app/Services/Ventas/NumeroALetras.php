<?php

namespace App\Services\Ventas;

/**
 * Convierte un importe a letras para la leyenda SUNAT 1000 ("SON ... CON 00/100 SOLES").
 */
class NumeroALetras
{
    private const UNIDADES = ['', 'UNO', 'DOS', 'TRES', 'CUATRO', 'CINCO', 'SEIS', 'SIETE', 'OCHO', 'NUEVE',
        'DIEZ', 'ONCE', 'DOCE', 'TRECE', 'CATORCE', 'QUINCE', 'DIECISÉIS', 'DIECISIETE', 'DIECIOCHO', 'DIECINUEVE',
        'VEINTE', 'VEINTIUNO', 'VEINTIDÓS', 'VEINTITRÉS', 'VEINTICUATRO', 'VEINTICINCO', 'VEINTISÉIS', 'VEINTISIETE', 'VEINTIOCHO', 'VEINTINUEVE'];

    private const DECENAS = ['', '', '', 'TREINTA', 'CUARENTA', 'CINCUENTA', 'SESENTA', 'SETENTA', 'OCHENTA', 'NOVENTA'];

    private const CENTENAS = ['', 'CIENTO', 'DOSCIENTOS', 'TRESCIENTOS', 'CUATROCIENTOS', 'QUINIENTOS', 'SEISCIENTOS', 'SETECIENTOS', 'OCHOCIENTOS', 'NOVECIENTOS'];

    public static function convertir(float $monto, string $moneda = 'SOLES'): string
    {
        $monto = round($monto, 2);
        $entero = (int) floor($monto);
        $centimos = (int) round(($monto - $entero) * 100);

        $texto = $entero === 0 ? 'CERO' : self::numero($entero);

        return trim('SON '.$texto.' CON '.str_pad((string) $centimos, 2, '0', STR_PAD_LEFT).'/100 '.$moneda);
    }

    private static function numero(int $n): string
    {
        if ($n >= 1_000_000) {
            $millones = intdiv($n, 1_000_000);
            $resto = $n % 1_000_000;
            $prefijo = $millones === 1 ? 'UN MILLÓN' : self::numero($millones).' MILLONES';

            return trim($prefijo.' '.($resto ? self::numero($resto) : ''));
        }

        if ($n >= 1000) {
            $miles = intdiv($n, 1000);
            $resto = $n % 1000;
            $prefijo = $miles === 1 ? 'MIL' : self::apocopar(self::numero($miles)).' MIL';

            return trim($prefijo.' '.($resto ? self::numero($resto) : ''));
        }

        if ($n >= 100) {
            if ($n === 100) {
                return 'CIEN';
            }

            return trim(self::CENTENAS[intdiv($n, 100)].' '.self::numero($n % 100));
        }

        if ($n < 30) {
            return self::UNIDADES[$n];
        }

        $decena = self::DECENAS[intdiv($n, 10)];
        $unidad = $n % 10;

        return $unidad ? "{$decena} Y ".self::UNIDADES[$unidad] : $decena;
    }

    /**
     * "UNO" → "UN" delante de MIL (veintiún mil, treinta y un mil).
     */
    private static function apocopar(string $texto): string
    {
        return (string) preg_replace(['/VEINTIUNO$/u', '/UNO$/u'], ['VEINTIÚN', 'UN'], $texto);
    }
}
