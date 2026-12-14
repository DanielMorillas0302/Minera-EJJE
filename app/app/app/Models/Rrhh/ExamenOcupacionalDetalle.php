<?php

namespace App\Models\Rrhh;

use App\Enums\ResultadoExamen;
use App\Models\Core\Adjunto;
use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class ExamenOcupacionalDetalle extends ModeloBase
{
    protected $table = 'examen_ocupacional_detalles';

    protected $fillable = [
        'examen_ocupacional_id',
        'tipo_evaluacion_id',
        'fecha_evaluacion',
        'resultado',
        'valor_resultado',
        'hallazgos',
        'diagnostico',
        'observaciones',
        'restricciones',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'fecha_evaluacion' => 'date',
            'resultado' => ResultadoExamen::class,
            'activo' => 'boolean',
        ];
    }

    public function examenOcupacional(): BelongsTo
    {
        return $this->belongsTo(ExamenOcupacional::class, 'examen_ocupacional_id');
    }

    public function tipoEvaluacion(): BelongsTo
    {
        return $this->belongsTo(TipoEvaluacionMedica::class, 'tipo_evaluacion_id');
    }

    /**
     * PDF / imagen del resultado de este examen (Fase 9.4).
     */
    public function adjuntos(): MorphMany
    {
        return $this->morphMany(Adjunto::class, 'entidad');
    }
}
