<?php

namespace App\Models\Finanzas;

use App\Enums\TipoMovimientoFinanciero;
use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CategoriaGasto extends ModeloBase
{
    protected $table = 'categorias_gasto';

    protected $fillable = [
        'nombre',
        'tipo',
        'cuenta_contable_id',
        'descripcion',
        'activo',
    ];

    protected $appends = [
        'codigo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo' => TipoMovimientoFinanciero::class,
        ];
    }

    public function getCodigoAttribute(): string
    {
        return (string) ($this->tipo?->value ?? $this->tipo ?? 'EGRESO');
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoFinanciero::class, 'categoria_id');
    }

    /**
     * Cuenta contable a la que se imputa el gasto/ingreso de esta categoría (Fase 9.5).
     */
    public function cuentaContable(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class, 'cuenta_contable_id');
    }
}
