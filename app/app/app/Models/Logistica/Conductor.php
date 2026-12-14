<?php

namespace App\Models\Logistica;

use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Conductor extends ModeloBase
{
    protected $table = 'conductores';

    protected $fillable = [
        'empresa_transporte_id',
        'dni',
        'nombres',
        'apellidos',
        'telefono',
        'numero_licencia',
        'categoria_licencia',
        'licencia_vencimiento',
        'autorizacion_mina_vigencia',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'licencia_vencimiento' => 'date',
            'autorizacion_mina_vigencia' => 'date',
            'activo' => 'boolean',
        ];
    }

    public function empresaTransporte(): BelongsTo
    {
        return $this->belongsTo(EmpresaTransporte::class, 'empresa_transporte_id');
    }

    public function getNombreCompletoAttribute(): string
    {
        return "{$this->apellidos}, {$this->nombres}";
    }

    public function getLicenciaVigenteAttribute(): bool
    {
        return $this->licencia_vencimiento ? $this->licencia_vencimiento->startOfDay()->greaterThanOrEqualTo(now()->startOfDay()) : false;
    }
}
