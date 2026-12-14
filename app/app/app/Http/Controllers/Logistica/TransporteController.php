<?php

namespace App\Http\Controllers\Logistica;

use App\Http\Controllers\Controller;
use App\Models\Core\Sede;
use App\Models\Logistica\Conductor;
use App\Models\Logistica\EmpresaTransporte;
use App\Models\Logistica\PuntoRuta;
use App\Models\Logistica\RutaTransporte;
use App\Models\Logistica\Vehiculo;
use App\Support\Validacion\Reglas;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Mantenedores de transporte: empresas, flota de vehículos, conductores, destinos y rutas.
 * Fase 9.1: alta, edición y activación/desactivación (borrado lógico) de cada catálogo.
 */
class TransporteController extends Controller
{
    private const TIPOS_SERVICIO = ['PERSONAL', 'CARGA_MINERAL', 'SUMINISTROS', 'MIXTO'];

    private const TIPOS_VEHICULO = ['CAMIONETA_4X4', 'MINIBUS', 'VOLQUETE_MINERAL', 'CAMION_CISTERNA', 'OTRO'];

    private const CATEGORIAS_LICENCIA = ['A-I', 'A-IIa', 'A-IIb', 'A-IIIa', 'A-IIIb', 'A-IIIc'];

    /**
     * Centro de control de Transporte, Flota de Vehículos, Conductores y Rutas.
     */
    public function index(Request $request): Response
    {
        $pestana = $request->input('tab', 'vehiculos');
        $buscar = $request->input('buscar');

        $empresas = EmpresaTransporte::withCount(['vehiculos', 'conductores'])
            ->when($buscar && $pestana === 'empresas', function ($q) use ($buscar) {
                $q->where(function ($sub) use ($buscar) {
                    $sub->where('razon_social', 'LIKE', "%{$buscar}%")
                        ->orWhere('ruc', 'LIKE', "%{$buscar}%");
                });
            })
            ->orderByDesc('activo')
            ->orderBy('razon_social')
            ->get();

        $vehiculos = Vehiculo::with('empresaTransporte')
            ->when($buscar && $pestana === 'vehiculos', function ($q) use ($buscar) {
                $q->where(function ($sub) use ($buscar) {
                    $sub->where('placa', 'LIKE', "%{$buscar}%")
                        ->orWhere('marca', 'LIKE', "%{$buscar}%")
                        ->orWhere('modelo', 'LIKE', "%{$buscar}%");
                });
            })
            ->orderByDesc('activo')
            ->orderBy('tipo_vehiculo')
            ->orderBy('placa')
            ->get();

        $conductores = Conductor::with('empresaTransporte')
            ->when($buscar && $pestana === 'conductores', function ($q) use ($buscar) {
                $q->where(function ($sub) use ($buscar) {
                    $sub->where('nombres', 'LIKE', "%{$buscar}%")
                        ->orWhere('apellidos', 'LIKE', "%{$buscar}%")
                        ->orWhere('dni', 'LIKE', "%{$buscar}%")
                        ->orWhere('numero_licencia', 'LIKE', "%{$buscar}%");
                });
            })
            ->orderByDesc('activo')
            ->orderBy('apellidos')
            ->get();

        $puntos = PuntoRuta::with('sede')->orderByDesc('activo')->orderBy('nombre')->get();
        $rutas = RutaTransporte::with(['origen', 'destino'])->orderByDesc('activo')->orderBy('codigo')->get();

        // Métricas de flota (solo unidades activas)
        $hoy = Carbon::today();
        $activos = $vehiculos->where('activo', true);
        $soatPorVencer = $activos->filter(function ($v) use ($hoy) {
            return $v->soat_vencimiento && $v->soat_vencimiento->greaterThanOrEqualTo($hoy)
                && $v->soat_vencimiento->lessThanOrEqualTo($hoy->copy()->addDays(30));
        })->count();
        $soatVencidos = $activos->filter(fn ($v) => $v->soat_vencimiento && $v->soat_vencimiento->lessThan($hoy))->count();

        return Inertia::render('logistica/transporte', [
            'pestanaActiva' => $pestana,
            'empresas' => $empresas,
            'vehiculos' => $vehiculos,
            'conductores' => $conductores,
            'puntos' => $puntos,
            'rutas' => $rutas,
            'sedes' => Sede::query()->activos()->orderBy('nombre')->get(['id', 'nombre']),
            'tiposPunto' => PuntoRuta::TIPOS,
            'metricas' => [
                'total_vehiculos' => $activos->count(),
                'volquetes' => $activos->where('tipo_vehiculo', 'VOLQUETE_MINERAL')->count(),
                'camionetas' => $activos->where('tipo_vehiculo', 'CAMIONETA_4X4')->count(),
                'minibuses' => $activos->where('tipo_vehiculo', 'MINIBUS')->count(),
                'soat_por_vencer' => $soatPorVencer,
                'soat_vencidos' => $soatVencidos,
                'total_conductores' => $conductores->where('activo', true)->count(),
            ],
            'filtros' => [
                'buscar' => $buscar,
            ],
        ]);
    }

    // ───────────────────────── Empresas de transporte ─────────────────────────

    public function storeEmpresa(Request $request): RedirectResponse
    {
        EmpresaTransporte::create($this->validarEmpresa($request));

        return $this->volver('empresas', 'Empresa de transporte registrada correctamente.');
    }

    public function updateEmpresa(Request $request, EmpresaTransporte $empresa): RedirectResponse
    {
        $empresa->update($this->validarEmpresa($request, $empresa->id));

        return $this->volver('empresas', 'Empresa de transporte actualizada correctamente.');
    }

    public function toggleEmpresa(EmpresaTransporte $empresa): RedirectResponse
    {
        $empresa->update(['activo' => ! $empresa->activo]);

        return $this->volver('empresas', 'Empresa de transporte '.($empresa->activo ? 'activada' : 'desactivada').'.');
    }

    // ───────────────────────── Vehículos ─────────────────────────

    public function storeVehiculo(Request $request): RedirectResponse
    {
        Vehiculo::create($this->validarVehiculo($request));

        return $this->volver('vehiculos', 'Vehículo registrado en la flota correctamente.');
    }

    public function updateVehiculo(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $vehiculo->update($this->validarVehiculo($request, $vehiculo->id));

        return $this->volver('vehiculos', "Vehículo {$vehiculo->placa} actualizado correctamente.");
    }

    public function toggleVehiculo(Vehiculo $vehiculo): RedirectResponse
    {
        $vehiculo->update(['activo' => ! $vehiculo->activo]);

        return $this->volver('vehiculos', "Vehículo {$vehiculo->placa} ".($vehiculo->activo ? 'activado' : 'desactivado').'.');
    }

    // ───────────────────────── Conductores ─────────────────────────

    public function storeConductor(Request $request): RedirectResponse
    {
        Conductor::create($this->validarConductor($request));

        return $this->volver('conductores', 'Conductor registrado correctamente.');
    }

    public function updateConductor(Request $request, Conductor $conductor): RedirectResponse
    {
        $conductor->update($this->validarConductor($request, $conductor->id));

        return $this->volver('conductores', 'Conductor actualizado correctamente.');
    }

    public function toggleConductor(Conductor $conductor): RedirectResponse
    {
        $conductor->update(['activo' => ! $conductor->activo]);

        return $this->volver('conductores', 'Conductor '.($conductor->activo ? 'activado' : 'desactivado').'.');
    }

    // ───────────────────────── Destinos (puntos de ruta) ─────────────────────────

    public function storePunto(Request $request): RedirectResponse
    {
        PuntoRuta::create($this->validarPunto($request));

        return $this->volver('rutas', 'Destino registrado correctamente.');
    }

    public function updatePunto(Request $request, PuntoRuta $punto): RedirectResponse
    {
        $punto->update($this->validarPunto($request, $punto->id));

        return $this->volver('rutas', 'Destino actualizado correctamente.');
    }

    public function togglePunto(PuntoRuta $punto): RedirectResponse
    {
        $punto->update(['activo' => ! $punto->activo]);

        return $this->volver('rutas', 'Destino '.($punto->activo ? 'activado' : 'desactivado').'.');
    }

    // ───────────────────────── Rutas ─────────────────────────

    public function storeRuta(Request $request): RedirectResponse
    {
        RutaTransporte::create($this->validarRuta($request));

        return $this->volver('rutas', 'Ruta registrada correctamente.');
    }

    public function updateRuta(Request $request, RutaTransporte $ruta): RedirectResponse
    {
        $ruta->update($this->validarRuta($request, $ruta->id));

        return $this->volver('rutas', "Ruta {$ruta->codigo} actualizada correctamente.");
    }

    public function toggleRuta(RutaTransporte $ruta): RedirectResponse
    {
        $ruta->update(['activo' => ! $ruta->activo]);

        return $this->volver('rutas', "Ruta {$ruta->codigo} ".($ruta->activo ? 'activada' : 'desactivada').'.');
    }

    // ───────────────────────── Validaciones ─────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function validarEmpresa(Request $request, ?int $ignorarId = null): array
    {
        $request->merge([
            'razon_social' => Reglas::limpiarEspacios($request->input('razon_social')),
            'contacto' => Reglas::limpiarEspacios($request->input('contacto')),
            'telefono' => Reglas::limpiarTelefono($request->input('telefono')),
        ]);

        return $request->validate([
            'razon_social' => Reglas::razonSocial(max: 150),
            'ruc' => array_merge(Reglas::ruc(), [Rule::unique('empresas_transporte', 'ruc')->ignore($ignorarId)]),
            'direccion' => Reglas::textoLibre(requerido: false, max: 200),
            'telefono' => Reglas::telefono(requerido: false),
            'contacto' => Reglas::nombrePersona(requerido: false, max: 100),
            'tipo_servicio' => ['required', Rule::in(self::TIPOS_SERVICIO)],
            'poliza_sctr_vigencia' => Reglas::fechaRango(requerido: false, min: '2015-01-01', max: Reglas::enAnios(10)),
        ], [
            'ruc.unique' => 'Ya existe una empresa de transporte con ese RUC.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validarVehiculo(Request $request, ?int $ignorarId = null): array
    {
        $request->merge([
            'placa' => Reglas::aMayusculas($request->input('placa')),
            'marca' => Reglas::limpiarEspacios($request->input('marca')),
            'modelo' => Reglas::limpiarEspacios($request->input('modelo')),
            'soat_numero' => Reglas::aMayusculas($request->input('soat_numero')),
        ]);

        $datos = $request->validate([
            'placa' => array_merge(Reglas::placa(), [Rule::unique('vehiculos', 'placa')->ignore($ignorarId)]),
            'empresa_transporte_id' => ['nullable', 'exists:empresas_transporte,id'],
            'tipo_vehiculo' => ['required', Rule::in(self::TIPOS_VEHICULO)],
            'marca' => Reglas::nombreCatalogo(max: 50),
            'modelo' => Reglas::nombreCatalogo(max: 50),
            'anio_fabricacion' => ['nullable', 'integer', 'min:1980', 'max:'.(now()->year + 1)],
            'capacidad_pasajeros' => ['required', 'integer', 'min:1', 'max:60'],
            'capacidad_carga_tm' => ['nullable', 'numeric', 'min:0', 'max:60'],
            'soat_numero' => ['nullable', 'string', 'max:50', 'regex:/^[A-Z0-9\-]+$/'],
            'soat_vencimiento' => Reglas::fechaRango(requerido: false, min: '2015-01-01', max: Reglas::enAnios(10)),
            'revision_tecnica_vencimiento' => Reglas::fechaRango(requerido: false, min: '2015-01-01', max: Reglas::enAnios(10)),
            'gps_activo' => ['boolean'],
        ], [
            'placa.unique' => 'Ya existe un vehículo con esa placa.',
        ]);

        $datos['empresa_transporte_id'] = ($datos['empresa_transporte_id'] ?? null) ?: null;
        $datos['capacidad_carga_tm'] = ($datos['capacidad_carga_tm'] ?? '') === '' ? null : $datos['capacidad_carga_tm'];

        return $datos;
    }

    /**
     * @return array<string, mixed>
     */
    private function validarConductor(Request $request, ?int $ignorarId = null): array
    {
        $request->merge([
            'nombres' => Reglas::limpiarEspacios($request->input('nombres')),
            'apellidos' => Reglas::limpiarEspacios($request->input('apellidos')),
            'telefono' => Reglas::limpiarTelefono($request->input('telefono')),
            'numero_licencia' => Reglas::aMayusculas($request->input('numero_licencia')),
        ]);

        $datos = $request->validate([
            'dni' => array_merge(Reglas::dni(), [Rule::unique('conductores', 'dni')->ignore($ignorarId)]),
            'empresa_transporte_id' => ['nullable', 'exists:empresas_transporte,id'],
            'nombres' => Reglas::nombrePersona(max: 80),
            'apellidos' => Reglas::nombrePersona(max: 80),
            'telefono' => Reglas::telefono(requerido: false),
            'numero_licencia' => Reglas::licenciaConducir(),
            'categoria_licencia' => ['required', Rule::in(self::CATEGORIAS_LICENCIA)],
            'licencia_vencimiento' => Reglas::fechaRango(min: '2015-01-01', max: Reglas::enAnios(10)),
            'autorizacion_mina_vigencia' => Reglas::fechaRango(requerido: false, min: '2015-01-01', max: Reglas::enAnios(10)),
        ], [
            'dni.digits' => 'El DNI debe tener 8 dígitos.',
            'dni.unique' => 'Ya existe un conductor con ese DNI.',
        ]);

        $datos['empresa_transporte_id'] = ($datos['empresa_transporte_id'] ?? null) ?: null;

        return $datos;
    }

    /**
     * @return array<string, mixed>
     */
    private function validarPunto(Request $request, ?int $ignorarId = null): array
    {
        $request->merge(['nombre' => Reglas::limpiarEspacios($request->input('nombre'))]);

        $datos = $request->validate([
            'nombre' => array_merge(Reglas::nombreCatalogo(max: 120), [Rule::unique('puntos_ruta', 'nombre')->ignore($ignorarId)]),
            'sede_id' => ['nullable', 'exists:sedes,id'],
            'tipo' => ['required', Rule::in(PuntoRuta::TIPOS)],
            'ubicacion' => Reglas::textoLibre(requerido: false, max: 200),
        ], [
            'nombre.unique' => 'Ya existe un destino con ese nombre.',
        ]);

        $datos['sede_id'] = ($datos['sede_id'] ?? null) ?: null;

        return $datos;
    }

    /**
     * @return array<string, mixed>
     */
    private function validarRuta(Request $request, ?int $ignorarId = null): array
    {
        $request->merge(['codigo' => Reglas::aMayusculas($request->input('codigo'))]);

        return $request->validate([
            'codigo' => array_merge(Reglas::codigoInterno(max: 20), [Rule::unique('rutas_transporte', 'codigo')->ignore($ignorarId)]),
            'origen_id' => ['required', 'exists:puntos_ruta,id'],
            'destino_id' => [
                'required',
                'exists:puntos_ruta,id',
                'different:origen_id',
                Rule::unique('rutas_transporte', 'destino_id')
                    ->where('origen_id', $request->integer('origen_id'))
                    ->ignore($ignorarId),
            ],
            'distancia_km' => ['nullable', 'numeric', 'min:0', 'max:2000'],
            'horas_estimadas' => ['nullable', 'numeric', 'min:0', 'max:72'],
            'observaciones' => Reglas::textoLibre(requerido: false, max: 1000),
        ], [
            'codigo.unique' => 'Ya existe una ruta con ese código.',
            'destino_id.different' => 'El destino debe ser distinto del origen.',
            'destino_id.unique' => 'Ya existe una ruta con ese origen y destino.',
        ]);
    }

    private function volver(string $pestana, string $mensaje): RedirectResponse
    {
        return redirect()->route('logistica.transporte.index', ['tab' => $pestana])->with('exito', $mensaje);
    }
}
