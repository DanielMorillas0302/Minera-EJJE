<?php

namespace App\Models\Finanzas;

use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CuentaContable extends ModeloBase
{
    protected $table = 'cuentas_contables';

    protected $fillable = [
        'codigo',
        'nombre',
        'tipo',
        'nivel',
        'permite_movimiento',
        'descripcion',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'nivel' => 'integer',
            'permite_movimiento' => 'boolean',
            'activo' => 'boolean',
        ];
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(AsientoContableDetalle::class, 'cuenta_contable_id');
    }

    public function getCodigoNombreAttribute(): string
    {
        return "{$this->codigo} - {$this->nombre}";
    }
}
