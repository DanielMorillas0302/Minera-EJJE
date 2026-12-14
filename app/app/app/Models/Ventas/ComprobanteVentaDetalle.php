<?php

namespace App\Models\Ventas;

use App\Models\Logistica\Material;
use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ComprobanteVentaDetalle extends ModeloBase
{
    protected $table = 'comprobante_venta_detalles';

    protected $fillable = [
        'comprobante_venta_id',
        'material_id',
        'codigo',
        'descripcion',
        'unidad_sunat',
        'cantidad',
        'valor_unitario',
        'precio_unitario',
        'valor_venta',
        'igv',
        'total',
        'tipo_afectacion_igv',
        'costo_unitario',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'cantidad' => 'decimal:3',
            'valor_unitario' => 'decimal:4',
            'precio_unitario' => 'decimal:4',
            'valor_venta' => 'decimal:2',
            'igv' => 'decimal:2',
            'total' => 'decimal:2',
            'costo_unitario' => 'decimal:4',
            'activo' => 'boolean',
        ];
    }

    public function comprobante(): BelongsTo
    {
        return $this->belongsTo(ComprobanteVenta::class, 'comprobante_venta_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }
}
