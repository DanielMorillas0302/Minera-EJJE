<?php

namespace App\Services\Rrhh;

use App\Enums\EstadoTrabajador;
use App\Enums\TipoMovimientoPersonal;
use App\Enums\UbicacionTrabajador;
use App\Models\Core\Sede;
use App\Models\Rrhh\MovimientoPersonal;
use App\Models\Rrhh\Trabajador;
use App\Models\User;
use App\Services\Logistica\FlotaValidacionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MovimientoPersonalService
{
    /**
     * Registra un movimiento Trujillo <-> Pataz validando aptitud médica obligatoria en SALIDA_A_PATAZ.
     *
     * @param  array<string, mixed>  $datos
     */
    public function registrar(array $datos, ?User $usuario = null): MovimientoPersonal
    {
        return DB::transaction(function () use ($datos, $usuario): MovimientoPersonal {
            /** @var Trabajador $trabajador */
            $trabajador = Trabajador::query()
                ->with('examenes')
                ->lockForUpdate()
                ->findOrFail((int) $datos['trabajador_id']);

            if (! $trabajador->activo || $trabajador->estado !== EstadoTrabajador::ACTIVO) {
                throw ValidationException::withMessages([
                    'trabajador_id' => "No se pueden registrar movimientos para un trabajador en estado {$trabajador->estado->etiqueta()}.",
                ]);
            }

            $origen = Sede::query()->findOrFail((int) $datos['origen_sede_id']);
            $destino = Sede::query()->findOrFail((int) $datos['destino_sede_id']);

            if ($origen->id === $destino->id) {
                throw ValidationException::withMessages([
                    'destino_sede_id' => 'La sede de destino debe ser distinta a la sede de origen.',
                ]);
            }

            $tipo = $datos['tipo'] instanceof TipoMovimientoPersonal
                ? $datos['tipo']
                : TipoMovimientoPersonal::from((string) $datos['tipo']);

            if ($tipo === TipoMovimientoPersonal::SALIDA_A_PATAZ) {
                $aptitud = $trabajador->detalleAptitudViaje();
                if (! $aptitud['apto']) {
                    throw ValidationException::withMessages([
                        'trabajador_id' => 'Salida a Pataz bloqueada: '.$aptitud['motivo'],
                    ]);
                }
            }

            $fechaHora = Carbon::parse($datos['fecha_hora']);
            $this->validarTransporte($datos, $tipo, $fechaHora);

            $fechaRetorno = ($datos['fecha_retorno_programada'] ?? null) ?: null;
            if ($fechaRetorno && Carbon::parse($fechaRetorno)->lessThanOrEqualTo($fechaHora->copy()->startOfDay())) {
                throw ValidationException::withMessages([
                    'fecha_retorno_programada' => 'La fecha de retorno programada debe ser posterior a la fecha de salida.',
                ]);
            }

            // En un retorno se enlaza la última salida abierta del trabajador (Fase 9.3).
            $salidaId = null;
            if ($tipo === TipoMovimientoPersonal::RETORNO_A_TRUJILLO) {
                $salidaId = MovimientoPersonal::query()
                    ->where('trabajador_id', $trabajador->id)
                    ->where('tipo', TipoMovimientoPersonal::SALIDA_A_PATAZ->value)
                    ->whereDoesntHave('retorno')
                    ->latest('fecha_hora')
                    ->value('id');
            }

            $movimiento = MovimientoPersonal::create([
                'trabajador_id' => $trabajador->id,
                'tipo' => $tipo,
                'fecha_hora' => $fechaHora,
                'fecha_retorno_programada' => $tipo === TipoMovimientoPersonal::SALIDA_A_PATAZ ? $fechaRetorno : null,
                'origen_sede_id' => $origen->id,
                'destino_sede_id' => $destino->id,
                'transporte' => ($datos['transporte'] ?? null) ?: null,
                'empresa_transporte_id' => ($datos['empresa_transporte_id'] ?? null) ?: null,
                'vehiculo_id' => ($datos['vehiculo_id'] ?? null) ?: null,
                'conductor_id' => ($datos['conductor_id'] ?? null) ?: null,
                'ruta_id' => ($datos['ruta_id'] ?? null) ?: null,
                'movimiento_salida_id' => $salidaId,
                'observaciones' => ($datos['observaciones'] ?? null) ?: null,
                'registrado_por' => $usuario?->id,
            ]);

            $nuevaUbicacion = $this->resolverUbicacionResultante($tipo, $destino, $datos['ubicacion_resultante'] ?? null);
            $trabajador->update(['ubicacion_actual' => $nuevaUbicacion]);

            return $movimiento;
        });
    }

    /**
     * Fase 9.3 – Reglas de transporte: vehículo y conductor de la empresa elegida, SOAT, revisión técnica
     * y licencia vigentes a la fecha del viaje, y aforo del vehículo en ese día.
     *
     * @param  array<string, mixed>  $datos
     *
     * @throws ValidationException
     */
    private function validarTransporte(array $datos, TipoMovimientoPersonal $tipo, Carbon $fechaHora): void
    {
        $empresaId = ($datos['empresa_transporte_id'] ?? null) ?: null;
        $fecha = $fechaHora->copy()->startOfDay();
        $flota = app(FlotaValidacionService::class);

        $vehiculo = $flota->validarVehiculo(
            (($datos['vehiculo_id'] ?? null) ?: null) ? (int) $datos['vehiculo_id'] : null,
            $empresaId ? (int) $empresaId : null,
            $fecha,
        );

        if ($vehiculo && $tipo === TipoMovimientoPersonal::SALIDA_A_PATAZ) {
            $ocupados = MovimientoPersonal::query()
                ->where('vehiculo_id', $vehiculo->id)
                ->where('tipo', TipoMovimientoPersonal::SALIDA_A_PATAZ->value)
                ->whereDate('fecha_hora', $fecha->toDateString())
                ->count();

            if ($ocupados + 1 > (int) $vehiculo->capacidad_pasajeros) {
                throw ValidationException::withMessages([
                    'vehiculo_id' => "Aforo completo en {$vehiculo->placa}: {$ocupados}/{$vehiculo->capacidad_pasajeros} pasajeros para esa fecha.",
                ]);
            }
        }

        $flota->validarConductor(
            (($datos['conductor_id'] ?? null) ?: null) ? (int) $datos['conductor_id'] : null,
            $empresaId ? (int) $empresaId : null,
            $fecha,
        );
    }

    private function resolverUbicacionResultante(
        TipoMovimientoPersonal $tipo,
        Sede $destino,
        ?string $ubicacionExplicita
    ): UbicacionTrabajador {
        if ($tipo === TipoMovimientoPersonal::SALIDA_A_PATAZ) {
            return UbicacionTrabajador::PATAZ;
        }

        if ($tipo === TipoMovimientoPersonal::RETORNO_A_TRUJILLO) {
            return UbicacionTrabajador::TRUJILLO;
        }

        if ($ubicacionExplicita && in_array($ubicacionExplicita, UbicacionTrabajador::valores(), true)) {
            return UbicacionTrabajador::from($ubicacionExplicita);
        }

        if (stripos($destino->nombre, 'pataz') !== false) {
            return UbicacionTrabajador::PATAZ;
        }

        if (stripos($destino->nombre, 'trujillo') !== false) {
            return UbicacionTrabajador::TRUJILLO;
        }

        return UbicacionTrabajador::EN_TRANSITO;
    }
}
