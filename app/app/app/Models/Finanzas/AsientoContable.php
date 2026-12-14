<?php

namespace App\Models\Finanzas;

use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AsientoContable extends ModeloBase
{
    protected $table = 'asientos_contables';

    protected $fillable = [
        'numero_asiento',
        'fecha_asiento',
        'periodo',
        'glosa_general',
        'modulo_origen',
        'evento',
        'referencia_tipo',
        'referencia_id',
        'asiento_origen_id',
        'total_debe',
        'total_haber',
        'estado',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'fecha_asiento' => 'date',
            'total_debe' => 'decimal:2',
            'total_haber' => 'decimal:2',
            'activo' => 'boolean',
        ];
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(AsientoContableDetalle::class, 'asiento_contable_id');
    }

    public function getEstaCuadradoAttribute(): bool
    {
        return bccomp((string) $this->total_debe, (string) $this->total_haber, 2) === 0;
    }

    public function asientoOrigen(): BelongsTo
    {
        return $this->belongsTo(self::class, 'asiento_origen_id');
    }

    /**
     * Los asientos generados por el sistema no se editan: se corrigen con un extorno.
     */
    public function getEsAutomaticoAttribute(): bool
    {
        return $this->modulo_origen !== 'MANUAL' && $this->evento !== null;
    }
}
