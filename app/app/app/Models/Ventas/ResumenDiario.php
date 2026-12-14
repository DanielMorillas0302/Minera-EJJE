<?php

namespace App\Models\Ventas;

use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Resumen diario de boletas enviado a SUNAT (proceso asíncrono con ticket).
 */
class ResumenDiario extends ModeloBase
{
    protected $table = 'resumenes_diarios';

    protected $fillable = [
        'identificador',
        'fecha_referencia',
        'fecha_generacion',
        'correlativo',
        'ticket',
        'estado',
        'modo_sunat',
        'sunat_codigo',
        'sunat_descripcion',
        'xml_path',
        'cdr_path',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'fecha_referencia' => 'date',
            'fecha_generacion' => 'date',
            'correlativo' => 'integer',
            'activo' => 'boolean',
        ];
    }

    public function comprobantes(): HasMany
    {
        return $this->hasMany(ComprobanteVenta::class, 'resumen_diario_id');
    }
}
