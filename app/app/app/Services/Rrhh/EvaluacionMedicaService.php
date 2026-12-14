<?php

namespace App\Services\Rrhh;

use App\Enums\ResultadoExamen;
use App\Enums\TipoExamenOcupacional;
use App\Models\Core\Adjunto;
use App\Models\Rrhh\ExamenOcupacional;
use App\Models\Rrhh\ExamenOcupacionalDetalle;
use App\Models\Rrhh\TipoEvaluacionMedica;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fase 9.4 – Registro de la batería de exámenes ocupacionales (EMO) con resultados por examen.
 * Regla única de dictamen compartida por el formulario manual y el importador de la clínica.
 */
class EvaluacionMedicaService
{
    /**
     * Dictamen global:
     *  - NO_APTO si algún examen OBLIGATORIO para mina resulta NO_APTO;
     *  - APTO_CON_RESTRICCIONES si algún examen tiene restricciones (o un complementario es NO_APTO);
     *  - APTO en otro caso.
     *
     * @param  iterable<array{tipo: TipoEvaluacionMedica, resultado: ResultadoExamen}>  $detalles
     */
    public function calcularDictamen(iterable $detalles): ResultadoExamen
    {
        $hayNoApto = false;
        $hayObservado = false;

        foreach ($detalles as $detalle) {
            $resultado = $detalle['resultado'];
            $tipo = $detalle['tipo'];

            if ($resultado === ResultadoExamen::NO_APTO) {
                if ($tipo->es_obligatorio_mina) {
                    $hayNoApto = true;
                } else {
                    $hayObservado = true;
                }
            } elseif ($resultado === ResultadoExamen::APTO_CON_RESTRICCIONES) {
                $hayObservado = true;
            }
        }

        return match (true) {
            $hayNoApto => ResultadoExamen::NO_APTO,
            $hayObservado => ResultadoExamen::APTO_CON_RESTRICCIONES,
            default => ResultadoExamen::APTO,
        };
    }

    /**
     * Vencimiento del EMO = fecha del examen + la menor vigencia (en meses) de los exámenes evaluados.
     *
     * @param  iterable<TipoEvaluacionMedica>  $tipos
     */
    public function calcularVencimiento(Carbon $fechaExamen, iterable $tipos): Carbon
    {
        $meses = collect($tipos)->map(fn (TipoEvaluacionMedica $t) => (int) $t->vigencia_meses)->filter()->min();

        return $fechaExamen->copy()->addMonths($meses ?: 12);
    }

    /**
     * Registra un EMO con su batería de exámenes. Cada detalle puede traer su PDF.
     *
     * @param  array<string, mixed>  $cabecera  trabajador_id, tipo, fecha_examen, clinica, observaciones?, fecha_vencimiento?, archivo?
     * @param  array<int, array<string, mixed>>  $detalles  tipo_evaluacion_id, resultado, valor_resultado?, hallazgos?, diagnostico?, restricciones?, observaciones?, archivo?
     *
     * @throws ValidationException
     */
    public function registrarBateria(array $cabecera, array $detalles, ?User $usuario = null): ExamenOcupacional
    {
        if ($detalles === []) {
            throw ValidationException::withMessages([
                'detalles' => 'Registre al menos un examen de la batería.',
            ]);
        }

        $tipos = TipoEvaluacionMedica::query()
            ->whereIn('id', collect($detalles)->pluck('tipo_evaluacion_id'))
            ->get()
            ->keyBy('id');

        $paraDictamen = collect($detalles)->map(fn (array $d): array => [
            'tipo' => $tipos[(int) $d['tipo_evaluacion_id']],
            'resultado' => $d['resultado'] instanceof ResultadoExamen ? $d['resultado'] : ResultadoExamen::from($d['resultado']),
        ]);

        $fechaExamen = Carbon::parse($cabecera['fecha_examen']);
        $dictamen = $this->calcularDictamen($paraDictamen);
        $vencimiento = ! empty($cabecera['fecha_vencimiento'])
            ? Carbon::parse($cabecera['fecha_vencimiento'])
            : $this->calcularVencimiento($fechaExamen, $tipos->values());

        $restriccionesConsolidadas = collect($detalles)
            ->filter(fn ($d) => ! empty($d['restricciones']))
            ->map(fn ($d) => $tipos[(int) $d['tipo_evaluacion_id']]->nombre.': '.trim((string) $d['restricciones']))
            ->implode("\n");

        return DB::transaction(function () use ($cabecera, $detalles, $tipos, $fechaExamen, $dictamen, $vencimiento, $restriccionesConsolidadas): ExamenOcupacional {
            $emo = ExamenOcupacional::create([
                'trabajador_id' => (int) $cabecera['trabajador_id'],
                'tipo' => $cabecera['tipo'] instanceof TipoExamenOcupacional ? $cabecera['tipo'] : TipoExamenOcupacional::from($cabecera['tipo']),
                'fecha_examen' => $fechaExamen,
                'fecha_vencimiento' => $vencimiento,
                'clinica' => $cabecera['clinica'],
                'resultado' => $dictamen,
                'observaciones' => ($cabecera['observaciones'] ?? null) ?: null,
                'restricciones' => $restriccionesConsolidadas ?: null,
            ]);

            if (($cabecera['archivo'] ?? null) instanceof UploadedFile) {
                $this->guardarAdjunto($cabecera['archivo'], $emo, 'Informe médico de la clínica');
            }

            foreach ($detalles as $d) {
                $detalle = $emo->detalles()->create([
                    'tipo_evaluacion_id' => (int) $d['tipo_evaluacion_id'],
                    'fecha_evaluacion' => ($d['fecha_evaluacion'] ?? null) ?: $fechaExamen,
                    'resultado' => $d['resultado'] instanceof ResultadoExamen ? $d['resultado'] : ResultadoExamen::from($d['resultado']),
                    'valor_resultado' => ($d['valor_resultado'] ?? null) ?: null,
                    'hallazgos' => ($d['hallazgos'] ?? null) ?: null,
                    'diagnostico' => ($d['diagnostico'] ?? null) ?: null,
                    'observaciones' => ($d['observaciones'] ?? null) ?: null,
                    'restricciones' => ($d['restricciones'] ?? null) ?: null,
                ]);

                if (($d['archivo'] ?? null) instanceof UploadedFile) {
                    $this->guardarAdjunto($d['archivo'], $detalle, 'Resultado: '.$tipos[(int) $d['tipo_evaluacion_id']]->nombre);
                }
            }

            return $emo->load(['detalles.tipoEvaluacion', 'detalles.adjuntos', 'adjuntos']);
        });
    }

    /**
     * Guarda un PDF/imagen asociado al EMO o a uno de sus exámenes (disco privado `local`).
     */
    public function guardarAdjunto(UploadedFile $archivo, ExamenOcupacional|ExamenOcupacionalDetalle $entidad, ?string $descripcion = null): Adjunto
    {
        $ruta = $archivo->store('rrhh/examenes', 'local');

        /** @var Model $entidad */
        return Adjunto::create([
            'archivo' => $ruta,
            'nombre_original' => $archivo->getClientOriginalName(),
            'mime_type' => $archivo->getClientMimeType(),
            'tamano' => $archivo->getSize(),
            'descripcion' => $descripcion,
            'entidad_type' => $entidad::class,
            'entidad_id' => $entidad->id,
        ]);
    }
}
