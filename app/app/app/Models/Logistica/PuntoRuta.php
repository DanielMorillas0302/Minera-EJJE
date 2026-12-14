<?php

namespace App\Models\Logistica;

use App\Models\Core\Sede;
use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Destino u origen físico de un traslado (oficina Trujillo, campamento en Pataz, etc.).
 */
class PuntoRuta extends ModeloBase
{
    public const TIPOS = ['OFICINA', 'ALMACEN', 'CAMPAMENTO', 'MINA', 'OTRO'];

    protected $table = 'puntos_ruta';

    protected $fillable = [
        'nombre',
        'sede_id',
        'tipo',
        'ubicacion',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
        ];
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id');
    }
}
