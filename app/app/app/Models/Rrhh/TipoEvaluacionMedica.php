<?php

namespace App\Models\Rrhh;

use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TipoEvaluacionMedica extends ModeloBase
{
    protected $table = 'tipos_evaluaciones_medicas';

    protected $fillable = [
        'codigo',
        'nombre',
        'descripcion',
        'es_obligatorio_mina',
        'vigencia_meses',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'es_obligatorio_mina' => 'boolean',
            'vigencia_meses' => 'integer',
            'activo' => 'boolean',
        ];
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(ExamenOcupacionalDetalle::class, 'tipo_evaluacion_id');
    }
}
