<?php

namespace App\Models\Logistica;

use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RutaTransporte extends ModeloBase
{
    protected $table = 'rutas_transporte';

    protected $fillable = [
        'codigo',
        'origen_id',
        'destino_id',
        'distancia_km',
        'horas_estimadas',
        'observaciones',
        'activo',
    ];

    protected $appends = ['descripcion'];

    protected function casts(): array
    {
        return [
            'distancia_km' => 'decimal:2',
            'horas_estimadas' => 'decimal:1',
            'activo' => 'boolean',
        ];
    }

    public function origen(): BelongsTo
    {
        return $this->belongsTo(PuntoRuta::class, 'origen_id');
    }

    public function destino(): BelongsTo
    {
        return $this->belongsTo(PuntoRuta::class, 'destino_id');
    }

    /**
     * Texto legible "Origen → Destino" (carga las relaciones solo si hace falta).
     */
    public function getDescripcionAttribute(): string
    {
        $origen = $this->origen?->nombre ?? '¿?';
        $destino = $this->destino?->nombre ?? '¿?';

        return "{$origen} → {$destino}";
    }
}
