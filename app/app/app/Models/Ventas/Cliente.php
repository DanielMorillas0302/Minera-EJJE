<?php

namespace App\Models\Ventas;

use App\Models\ModeloBase;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Cliente extends ModeloBase
{
    public const TIPOS_DOCUMENTO = [
        '6' => 'RUC',
        '1' => 'DNI',
        '0' => 'Sin documento',
    ];

    protected $table = 'clientes';

    protected $fillable = [
        'tipo_documento',
        'numero_documento',
        'razon_social',
        'direccion',
        'email',
        'telefono',
        'activo',
    ];

    protected $appends = ['etiqueta'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function comprobantes(): HasMany
    {
        return $this->hasMany(ComprobanteVenta::class, 'cliente_id');
    }

    public function getEtiquetaAttribute(): string
    {
        $tipo = self::TIPOS_DOCUMENTO[$this->tipo_documento] ?? 'DOC';

        return "{$this->razon_social} ({$tipo} {$this->numero_documento})";
    }
}
