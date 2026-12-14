<?php

namespace App\Http\Controllers\Rrhh;

use App\Enums\EstadoTrabajador;
use App\Enums\RolUsuario;
use App\Enums\TipoMovimientoPersonal;
use App\Http\Controllers\Controller;
use App\Enums\UbicacionTrabajador;
use App\Models\Core\Sede;
use App\Models\Logistica\Conductor;
use App\Models\Logistica\EmpresaTransporte;
use App\Models\Logistica\RutaTransporte;
use App\Models\Logistica\Vehiculo;
use App\Models\Rrhh\MovimientoPersonal;
use App\Models\Rrhh\Trabajador;
use App\Services\Rrhh\MovimientoPersonalService;
use App\Support\Validacion\Reglas;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class MovimientoPersonalController extends Controller
{
    public function index(Request $request): Response
    {
        $usuario = $request->user();
        $esMedicoAutorizado = $usuario->tieneRol(RolUsuario::ADMIN, RolUsuario::RRHH_JEFE, RolUsuario::RRHH_ASISTENTE);

        $buscar = trim((string) $request->query('q', ''));
        $tipo = (string) $request->query('tipo', '');
        $trabajadorId = (string) $request->query('trabajador_id', '');
        $desde = (string) $request->query('desde', '');
        $hasta = (string) $request->query('hasta', '');
        $vista = (string) $request->query('vista', 'todos');

        $consulta = MovimientoPersonal::query()
            ->activos()
            ->with([
                'trabajador:id,dni,nombres,apellidos,cargo_id,ubicacion_actual',
                'trabajador.cargo:id,nombre',
                'origenSede:id,nombre',
                'destinoSede:id,nombre',
                'registradoPor:id,name',
                'empresaTransporte:id,razon_social',
                'vehiculo:id,placa',
                'conductor:id,nombres,apellidos',
                'ruta.origen',
                'ruta.destino',
                'retorno:id,movimiento_salida_id,fecha_hora',
            ]);

        // Fase 9.3: vistas de seguimiento "quién sale y quién retorna".
        $this->aplicarVista($consulta, $vista);

        if ($buscar !== '') {
            $consulta->where(function ($q) use ($buscar): void {
                $q->where('transporte', 'like', "%{$buscar}%")
                    ->orWhereHas('trabajador', function ($tw) use ($buscar): void {
                        $tw->where('dni', 'like', "%{$buscar}%")
                            ->orWhere('nombres', 'like', "%{$buscar}%")
                            ->orWhere('apellidos', 'like', "%{$buscar}%");
                    });
            });
        }

        if ($tipo !== '') {
            $consulta->where('tipo', $tipo);
        }

        if ($trabajadorId !== '') {
            $consulta->where('trabajador_id', (int) $trabajadorId);
        }

        if ($desde !== '') {
            $consulta->whereDate('fecha_hora', '>=', $desde);
        }

        if ($hasta !== '') {
            $consulta->whereDate('fecha_hora', '<=', $hasta);
        }

        $movimientos = $consulta
            ->orderByDesc('fecha_hora')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (MovimientoPersonal $m): array => [
                'id' => $m->id,
                'trabajador_id' => $m->trabajador_id,
                'trabajador_dni' => $m->trabajador?->dni ?? '—',
                'trabajador_nombre' => $m->trabajador?->nombreCompleto() ?? '—',
                'cargo_nombre' => $m->trabajador?->cargo?->nombre ?? '—',
                'tipo' => $m->tipo->value,
                'tipo_etiqueta' => $m->tipo->etiqueta(),
                'fecha_hora' => $m->fecha_hora?->format('d/m/Y H:i'),
                'origen' => $m->origenSede?->nombre ?? '—',
                'destino' => $m->destinoSede?->nombre ?? '—',
                'transporte' => $m->transporte,
                'empresa_transporte' => $m->empresaTransporte?->razon_social,
                'vehiculo_placa' => $m->vehiculo?->placa,
                'conductor' => $m->conductor ? "{$m->conductor->apellidos}, {$m->conductor->nombres}" : null,
                'ruta' => $m->ruta?->descripcion,
                'fecha_retorno_programada' => $m->fecha_retorno_programada?->format('d/m/Y'),
                'retornado' => $m->retorno !== null,
                'observaciones' => $m->observaciones,
                'registrado_por' => $m->registradoPor?->name ?? 'Sistema',
            ]);

        $puedeCrear = $usuario->puede('movimientos_personal', 'C');

        $trabajadores = $puedeCrear
            ? Trabajador::activos()
                ->where('estado', EstadoTrabajador::ACTIVO->value)
                ->with('examenes')
                ->orderBy('apellidos')
                ->get()
                ->map(function (Trabajador $t) use ($esMedicoAutorizado): array {
                    $detalle = $t->detalleAptitudViaje();

                    return [
                        'id' => $t->id,
                        'label' => "{$t->apellidos}, {$t->nombres} ({$t->dni})",
                        'ubicacion_actual' => $t->ubicacion_actual?->value,
                        'ubicacion_etiqueta' => $t->ubicacion_actual?->etiqueta(),
                        'apto_viaje' => $detalle['apto'],
                        'aptitud_motivo' => $esMedicoAutorizado
                            ? $detalle['motivo']
                            : ($detalle['apto'] ? 'Habilitado para viaje' : 'No habilitado para viajar a Pataz'),
                    ];
                })
                ->values()
            : collect();

        return Inertia::render('rrhh/movimientos', [
            'movimientos' => $movimientos,
            'filtros' => [
                'q' => $buscar,
                'tipo' => $tipo,
                'trabajador_id' => $trabajadorId,
                'desde' => $desde,
                'hasta' => $hasta,
                'vista' => $vista,
            ],
            'contadores' => $this->contadoresVista(),
            'empresasTransporte' => EmpresaTransporte::activos()->orderBy('razon_social')->get(['id', 'razon_social']),
            'vehiculos' => Vehiculo::activos()->orderBy('placa')->get(['id', 'placa', 'empresa_transporte_id', 'capacidad_pasajeros', 'tipo_vehiculo', 'soat_vencimiento', 'revision_tecnica_vencimiento']),
            'conductores' => Conductor::activos()->orderBy('apellidos')->get(['id', 'nombres', 'apellidos', 'empresa_transporte_id', 'licencia_vencimiento']),
            'rutas' => RutaTransporte::activos()->with(['origen', 'destino'])->orderBy('codigo')->get(),
            'trabajadores' => $trabajadores,
            'sedes' => Sede::activos()->orderBy('nombre')->get(['id', 'nombre', 'tipo']),
            'tipos' => array_map(fn (TipoMovimientoPersonal $t): array => ['value' => $t->value, 'label' => $t->etiqueta()], TipoMovimientoPersonal::cases()),
            'puedeCrear' => $puedeCrear,
        ]);
    }

    public function store(Request $request, MovimientoPersonalService $servicio): RedirectResponse
    {
        $datos = $request->validate(
            [
                'trabajador_id' => ['required', 'integer', 'exists:trabajadores,id'],
                'tipo' => ['required', Rule::in(TipoMovimientoPersonal::valores())],
                'fecha_hora' => ['required', 'date', 'after_or_equal:'.Reglas::hoy(-30), 'before_or_equal:'.Reglas::hoy(60).' 23:59:59'],
                'origen_sede_id' => ['required', 'integer', 'exists:sedes,id'],
                'destino_sede_id' => ['required', 'integer', 'exists:sedes,id'],
                'transporte' => Reglas::textoLibre(requerido: false, max: 120),
                'empresa_transporte_id' => ['nullable', 'integer', 'exists:empresas_transporte,id'],
                'vehiculo_id' => ['nullable', 'integer', 'exists:vehiculos,id'],
                'conductor_id' => ['nullable', 'integer', 'exists:conductores,id'],
                'ruta_id' => ['nullable', 'integer', 'exists:rutas_transporte,id'],
                'fecha_retorno_programada' => ['nullable', 'date', 'after:fecha_hora', 'before_or_equal:'.Reglas::enAnios(1)],
                'observaciones' => Reglas::textoLibre(requerido: false, max: 1000),
            ],
            [
                'trabajador_id.required' => 'Selecciona un trabajador.',
                'tipo.required' => 'Selecciona el tipo de movimiento.',
                'fecha_hora.required' => 'Ingresa la fecha y hora del traslado.',
                'origen_sede_id.required' => 'Selecciona la sede de origen.',
                'destino_sede_id.required' => 'Selecciona la sede de destino.',
            ]
        );

        $movimiento = $servicio->registrar($datos, $request->user());

        return back()->with('exito', "{$movimiento->tipo->etiqueta()} registrada correctamente.");
    }

    /**
     * @param  Builder<MovimientoPersonal>  $consulta
     */
    private function aplicarVista(Builder $consulta, string $vista): void
    {
        $hoy = Carbon::today();

        match ($vista) {
            'salidas' => $consulta->where('tipo', TipoMovimientoPersonal::SALIDA_A_PATAZ->value),
            'retornos' => $consulta->where('tipo', TipoMovimientoPersonal::RETORNO_A_TRUJILLO->value),
            'en_mina' => $consulta->where('tipo', TipoMovimientoPersonal::SALIDA_A_PATAZ->value)
                ->whereDoesntHave('retorno')
                ->whereHas('trabajador', fn ($q) => $q->where('ubicacion_actual', UbicacionTrabajador::PATAZ->value)),
            'por_retornar' => $consulta->where('tipo', TipoMovimientoPersonal::SALIDA_A_PATAZ->value)
                ->whereDoesntHave('retorno')
                ->whereNotNull('fecha_retorno_programada')
                ->whereDate('fecha_retorno_programada', '<=', $hoy->copy()->addDays(7)->toDateString()),
            default => null,
        };
    }

    /**
     * @return array<string, int>
     */
    private function contadoresVista(): array
    {
        $contar = function (string $vista): int {
            $q = MovimientoPersonal::query()->activos();
            $this->aplicarVista($q, $vista);

            return $q->count();
        };

        return [
            'todos' => MovimientoPersonal::query()->activos()->count(),
            'salidas' => $contar('salidas'),
            'retornos' => $contar('retornos'),
            'en_mina' => $contar('en_mina'),
            'por_retornar' => $contar('por_retornar'),
        ];
    }
}
