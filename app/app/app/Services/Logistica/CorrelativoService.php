<?php

namespace App\Services\Logistica;

use App\Models\Logistica\CorrelativoDocumento;
use Illuminate\Support\Facades\DB;

class CorrelativoService
{
    /**
     * Tabla y columna donde vive el código de cada tipo de documento. Se usa para no entregar un código
     * que ya existe (por ejemplo, documentos cargados por la semilla o por importación sin pasar por el
     * correlativo), lo que antes terminaba en un error 500 por clave única duplicada.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const DOCUMENTOS = [
        'OC' => ['ordenes_compra', 'codigo'],
        'REQ' => ['requerimientos', 'codigo'],
        'ENV' => ['envios', 'codigo'],
        'ASI' => ['asientos_contables', 'numero_asiento'],
    ];

    /**
     * Genera un correlativo anual atómico con formato TIPO-AAAA-NNNN.
     */
    public function siguienteCodigo(string $tipo, ?int $anio = null): string
    {
        $tipoNormalizado = strtoupper(trim($tipo));
        $anioObjetivo = $anio ?? (int) now()->format('Y');

        return DB::transaction(function () use ($tipoNormalizado, $anioObjetivo): string {
            $registro = CorrelativoDocumento::query()
                ->where('tipo', $tipoNormalizado)
                ->where('anio', $anioObjetivo)
                ->lockForUpdate()
                ->first();

            if (! $registro) {
                $registro = CorrelativoDocumento::query()->create([
                    'tipo' => $tipoNormalizado,
                    'anio' => $anioObjetivo,
                    'ultimo_numero' => 0,
                ]);
                $registro->refresh();
            }

            $numero = (int) $registro->ultimo_numero;
            do {
                $numero++;
                $codigo = sprintf('%s-%d-%04d', $tipoNormalizado, $anioObjetivo, $numero);
            } while ($this->codigoYaUsado($tipoNormalizado, $codigo));

            $registro->ultimo_numero = $numero;
            $registro->save();

            return $codigo;
        });
    }

    /** Incluye los registros con baja lógica: la clave única de la tabla también los cuenta. */
    private function codigoYaUsado(string $tipo, string $codigo): bool
    {
        if (! isset(self::DOCUMENTOS[$tipo])) {
            return false;
        }

        [$tabla, $columna] = self::DOCUMENTOS[$tipo];

        return DB::table($tabla)->where($columna, $codigo)->exists();
    }
}
