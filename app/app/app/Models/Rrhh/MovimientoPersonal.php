<?php

namespace App\Models\Rrhh;

use App\Enums\TipoMovimientoPersonal;
use App\Models\Core\Sede;
use App\Models\ModeloBase;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MovimientoPersonal extends ModeloBase
{
    protected $table = 'movimientos_personal';

    protected $fillable = [
        'trabajador_id',
        'tipo',
        'fecha_hora',
        'origen_sede_id',
        'destino_sede_id',
        'transporte',
        'empresa_transporte_id',
        'vehiculo_id',
        'conductor_id',
        'ruta_id',
        'fecha_retorno_programada',
        'movimiento_salida_id',
        'observaciones',
        'registrado_por',
        'activo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo' => TipoMovimientoPersonal::class,
            'fecha_hora' => 'datetime',
            'fecha_retorno_programada' => 'date',
        ];
    }

    public function trabajador(): BelongsTo
    {
        return $this->belongsTo(Trabajador::class, 'trabajador_id');
    }

    public function origenSede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'origen_sede_id');
    }

    public function destinoSede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'destino_sede_id');
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    public function empresaTransporte(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Logistica\EmpresaTransporte::class, 'empresa_transporte_id');
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Logistica\Vehiculo::class, 'vehiculo_id');
    }

    public function conductor(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Logistica\Conductor::class, 'conductor_id');
    }

    public function ruta(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Logistica\RutaTransporte::class, 'ruta_id');
    }

    /**
     * En un RETORNO, la salida a la que corresponde (Fase 9.3).
     */
    public function movimientoSalida(): BelongsTo
    {
        return $this->belongsTo(self::class, 'movimiento_salida_id');
    }

    /**
     * En una SALIDA, su retorno registrado (si existe).
     */
    public function retorno(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(self::class, 'movimiento_salida_id');
    }
}
