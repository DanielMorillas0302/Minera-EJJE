<?php

namespace App\Models\Ventas;

use App\Models\Core\Sede;
use App\Models\Logistica\Almacen;
use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Comprobante de pago electrónico (factura 01, boleta 03, nota de crédito 07).
 */
class ComprobanteVenta extends ModeloBase
{
    /** Catálogo 09 SUNAT: motivos de nota de crédito habilitados en el sistema. */
    public const MOTIVOS_NOTA_CREDITO = [
        '01' => 'Anulación de la operación',
        '02' => 'Anulación por error en el RUC',
        '06' => 'Devolución total',
    ];

    /** Motivos que implican reingreso de la mercadería al almacén. */
    public const MOTIVOS_CON_DEVOLUCION = ['01', '06'];

    public const TIPOS = [
        '01' => 'Factura',
        '03' => 'Boleta de venta',
        '07' => 'Nota de crédito',
    ];

    protected $table = 'comprobantes_venta';

    protected $fillable = [
        'tipo_comprobante',
        'serie',
        'correlativo',
        'numero_completo',
        'fecha_emision',
        'fecha_vencimiento',
        'cliente_id',
        'sede_id',
        'almacen_id',
        'moneda',
        'forma_pago',
        'op_gravada',
        'igv',
        'total',
        'total_letras',
        'estado',
        'estado_cobro',
        'fecha_cobro',
        'estado_sunat',
        'metodo_envio',
        'modo_sunat',
        'sunat_codigo',
        'sunat_descripcion',
        'sunat_notas',
        'hash_cpe',
        'xml_path',
        'cdr_path',
        'intentos_envio',
        'enviado_en',
        'resumen_diario_id',
        'comprobante_referencia_id',
        'motivo_nota',
        'codigo_motivo_nota',
        'observaciones',
        'activo',
    ];

    protected $appends = ['tipo_etiqueta'];

    protected function casts(): array
    {
        return [
            'fecha_emision' => 'datetime',
            'fecha_vencimiento' => 'date',
            'fecha_cobro' => 'date',
            'enviado_en' => 'datetime',
            'op_gravada' => 'decimal:2',
            'igv' => 'decimal:2',
            'total' => 'decimal:2',
            'sunat_notas' => 'array',
            'correlativo' => 'integer',
            'intentos_envio' => 'integer',
            'activo' => 'boolean',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id');
    }

    public function almacen(): BelongsTo
    {
        return $this->belongsTo(Almacen::class, 'almacen_id');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(ComprobanteVentaDetalle::class, 'comprobante_venta_id');
    }

    public function resumenDiario(): BelongsTo
    {
        return $this->belongsTo(ResumenDiario::class, 'resumen_diario_id');
    }

    public function comprobanteReferencia(): BelongsTo
    {
        return $this->belongsTo(self::class, 'comprobante_referencia_id');
    }

    public function notasCredito(): HasMany
    {
        return $this->hasMany(self::class, 'comprobante_referencia_id')->where('tipo_comprobante', '07');
    }

    public function esNotaCredito(): bool
    {
        return $this->tipo_comprobante === '07';
    }

    public function getTipoEtiquetaAttribute(): string
    {
        return self::TIPOS[$this->tipo_comprobante] ?? $this->tipo_comprobante;
    }

    public function esFactura(): bool
    {
        return $this->tipo_comprobante === '01';
    }

    public function esBoleta(): bool
    {
        return $this->tipo_comprobante === '03';
    }

    /**
     * Nombre SUNAT del archivo: RUC-TIPO-SERIE-CORRELATIVO.
     */
    public function nombreArchivo(): string
    {
        return config('sunat.ruc').'-'.$this->tipo_comprobante.'-'.$this->serie.'-'.$this->correlativo;
    }
}
