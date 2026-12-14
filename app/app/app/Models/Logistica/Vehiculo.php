<?php

namespace App\Models\Logistica;

use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Vehiculo extends ModeloBase
{
    protected $table = 'vehiculos';

    protected $fillable = [
        'placa',
        'empresa_transporte_id',
        'tipo_vehiculo',
        'marca',
        'modelo',
        'anio_fabricacion',
        'capacidad_pasajeros',
        'capacidad_carga_tm',
        'soat_numero',
        'soat_vencimiento',
        'revision_tecnica_vencimiento',
        'gps_activo',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'anio_fabricacion' => 'integer',
            'capacidad_pasajeros' => 'integer',
            'capacidad_carga_tm' => 'decimal:2',
            'soat_vencimiento' => 'date',
            'revision_tecnica_vencimiento' => 'date',
            'gps_activo' => 'boolean',
            'activo' => 'boolean',
        ];
    }

    public function empresaTransporte(): BelongsTo
    {
        return $this->belongsTo(EmpresaTransporte::class, 'empresa_transporte_id');
    }

    public function getEsAptoCircularAttribute(): bool
    {
        $hoy = now()->startOfDay();
        $soatValido = $this->soat_vencimiento ? $this->soat_vencimiento->greaterThanOrEqualTo($hoy) : false;
        $revValida = $this->revision_tecnica_vencimiento ? $this->revision_tecnica_vencimiento->greaterThanOrEqualTo($hoy) : true;

        return $soatValido && $revValida;
    }
}
