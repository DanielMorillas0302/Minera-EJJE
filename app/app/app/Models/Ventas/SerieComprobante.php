<?php

namespace App\Models\Ventas;

use App\Models\Core\Sede;
use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SerieComprobante extends ModeloBase
{
    protected $table = 'series_comprobante';

    protected $fillable = [
        'tipo_comprobante',
        'serie',
        'sede_id',
        'ultimo_correlativo',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'ultimo_correlativo' => 'integer',
            'activo' => 'boolean',
        ];
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id');
    }
}
