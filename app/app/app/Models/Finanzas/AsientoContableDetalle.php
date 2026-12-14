<?php

namespace App\Models\Finanzas;

use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AsientoContableDetalle extends ModeloBase
{
    protected $table = 'asiento_contable_detalles';

    protected $fillable = [
        'asiento_contable_id',
        'cuenta_contable_id',
        'glosa_linea',
        'debe',
        'haber',
        'centro_costo_id',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'debe' => 'decimal:2',
            'haber' => 'decimal:2',
            'activo' => 'boolean',
        ];
    }

    public function asientoContable(): BelongsTo
    {
        return $this->belongsTo(AsientoContable::class, 'asiento_contable_id');
    }

    public function cuentaContable(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class, 'cuenta_contable_id');
    }

    public function centroCosto(): BelongsTo
    {
        return $this->belongsTo(CentroCosto::class, 'centro_costo_id');
    }
}
