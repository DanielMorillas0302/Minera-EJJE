<?php

namespace App\Models\Ventas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Bitácora técnica de cada interacción con SUNAT (no es dato de negocio: no usa ModeloBase).
 */
class SunatEnvioLog extends Model
{
    protected $table = 'sunat_envios_log';

    protected $fillable = [
        'documento_type',
        'documento_id',
        'accion',
        'modo',
        'exito',
        'codigo',
        'mensaje',
        'duracion_ms',
    ];

    protected function casts(): array
    {
        return ['exito' => 'boolean'];
    }

    public function documento(): MorphTo
    {
        return $this->morphTo();
    }
}
