<?php

namespace App\Models\Logistica;

use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmpresaTransporte extends ModeloBase
{
    protected $table = 'empresas_transporte';

    protected $fillable = [
        'razon_social',
        'ruc',
        'direccion',
        'telefono',
        'contacto',
        'tipo_servicio',
        'poliza_sctr_vigencia',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'poliza_sctr_vigencia' => 'date',
            'activo' => 'boolean',
        ];
    }

    public function vehiculos(): HasMany
    {
        return $this->hasMany(Vehiculo::class, 'empresa_transporte_id');
    }

    public function conductores(): HasMany
    {
        return $this->hasMany(Conductor::class, 'empresa_transporte_id');
    }
}
