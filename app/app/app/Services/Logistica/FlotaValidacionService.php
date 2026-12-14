<?php

namespace App\Services\Logistica;

use App\Models\Logistica\Conductor;
use App\Models\Logistica\Vehiculo;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * Validaciones de flota compartidas por movimientos de personal y despachos de carga:
 * vehículo activo, de la empresa elegida, con SOAT y revisión técnica vigentes,
 * y conductor activo con licencia vigente a la fecha del viaje.
 */
class FlotaValidacionService
{
    /**
     * @throws ValidationException
     */
    public function validarVehiculo(?int $vehiculoId, ?int $empresaId, CarbonInterface $fecha): ?Vehiculo
    {
        if (! $vehiculoId) {
            return null;
        }

        $dia = $fecha->copy()->startOfDay();
        $vehiculo = Vehiculo::query()->findOrFail($vehiculoId);

        if (! $vehiculo->activo) {
            throw ValidationException::withMessages(['vehiculo_id' => "El vehículo {$vehiculo->placa} está desactivado."]);
        }

        if ($empresaId && (int) $vehiculo->empresa_transporte_id !== (int) $empresaId) {
            throw ValidationException::withMessages(['vehiculo_id' => "El vehículo {$vehiculo->placa} no pertenece a la empresa de transporte seleccionada."]);
        }

        if (! $vehiculo->soat_vencimiento || $vehiculo->soat_vencimiento->lessThan($dia)) {
            throw ValidationException::withMessages(['vehiculo_id' => "El vehículo {$vehiculo->placa} tiene el SOAT vencido o sin registrar."]);
        }

        if ($vehiculo->revision_tecnica_vencimiento && $vehiculo->revision_tecnica_vencimiento->lessThan($dia)) {
            throw ValidationException::withMessages(['vehiculo_id' => "El vehículo {$vehiculo->placa} tiene la revisión técnica vencida."]);
        }

        return $vehiculo;
    }

    /**
     * @throws ValidationException
     */
    public function validarConductor(?int $conductorId, ?int $empresaId, CarbonInterface $fecha): ?Conductor
    {
        if (! $conductorId) {
            return null;
        }

        $dia = $fecha->copy()->startOfDay();
        $conductor = Conductor::query()->findOrFail($conductorId);

        if (! $conductor->activo) {
            throw ValidationException::withMessages(['conductor_id' => "El conductor {$conductor->nombre_completo} está desactivado."]);
        }

        if ($empresaId && (int) $conductor->empresa_transporte_id !== (int) $empresaId) {
            throw ValidationException::withMessages(['conductor_id' => 'El conductor no pertenece a la empresa de transporte seleccionada.']);
        }

        if (! $conductor->licencia_vencimiento || $conductor->licencia_vencimiento->lessThan($dia)) {
            throw ValidationException::withMessages(['conductor_id' => "La licencia del conductor {$conductor->nombre_completo} está vencida."]);
        }

        return $conductor;
    }
}
