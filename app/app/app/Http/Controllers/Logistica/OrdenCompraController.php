<?php

namespace App\Http\Controllers\Logistica;

use App\Enums\EstadoOrdenCompra;
use App\Enums\EstadoRequerimiento;
use App\Http\Controllers\Controller;
use App\Models\Finanzas\CategoriaGasto;
use App\Models\Finanzas\CentroCosto;
use App\Models\Logistica\Almacen;
use App\Models\Logistica\Material;
use App\Models\Logistica\OrdenCompra;
use App\Models\Logistica\Proveedor;
use App\Models\Logistica\Requerimiento;
use App\Services\Logistica\OrdenCompraService;
use App\Services\Logistica\RequerimientoService;
use App\Support\Validacion\Reglas;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class OrdenCompraController extends Controller
{
    public function __construct(
        private readonly OrdenCompraService $ordenCompraService,
        private readonly RequerimientoService $requerimientoService,
    ) {}

    public function index(Request $request): Response
    {
        $busqueda = $request->input('buscar');
        $estado = $request->input('estado');
        $proveedorId = $request->input('proveedor_id');
        $almacenId = $request->input('almacen_id');

        $ordenes = OrdenCompra::query()
            ->with(['proveedor', 'almacenDestino', 'detalles.material', 'aprobadoPor'])
            ->whereNull('eliminado_en')
            ->when($busqueda, function ($q) use ($busqueda): void {
                $q->where('codigo', 'like', "%{$busqueda}%")
                    ->orWhereHas('proveedor', fn ($pq) => $pq->where('razon_social', 'like', "%{$busqueda}%"));
            })
            ->when($estado, fn ($q) => $q->where('estado', $estado))
            ->when($proveedorId, fn ($q) => $q->where('proveedor_id', $proveedorId))
            ->when($almacenId, fn ($q) => $q->where('almacen_destino_id', $almacenId))
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        $proveedores = Proveedor::query()->where('activo', true)->orderBy('razon_social')->get(['id', 'razon_social', 'ruc']);
        $almacenes = Almacen::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre', 'codigo']);
        $materiales = Material::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre', 'codigo', 'costo_referencial as precio_referencial']);
        $centrosCosto = CentroCosto::query()->where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre']);
        $categoriasGasto = CategoriaGasto::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre', 'tipo']);

        // Fase 9.2: requerimientos aprobados (o atendidos parcialmente) con ítems pendientes de compra,
        // listos para que la OC "jale" automáticamente sus materiales y cantidades.
        $almacenesPorSede = Almacen::query()->where('activo', true)->orderByDesc('es_principal')->get(['id', 'sede_id'])->groupBy('sede_id');
        $requerimientosPendientes = Requerimiento::query()
            ->whereIn('estado', [EstadoRequerimiento::APROBADO->value, EstadoRequerimiento::ATENDIDO_PARCIAL->value])
            ->whereNull('eliminado_en')
            ->with(['detalles.material.unidadMedida', 'sede', 'area'])
            ->orderByDesc('id')
            ->get()
            ->map(function (Requerimiento $req) use ($almacenesPorSede): ?array {
                $pendientes = $this->requerimientoService->pendientesDeCompra($req)->keyBy('requerimiento_detalle_id');
                $detalles = $req->detalles
                    ->map(function ($d) use ($pendientes): array {
                        $p = $pendientes->get($d->id);

                        return [
                            'requerimiento_detalle_id' => $d->id,
                            'material_id' => $d->material_id,
                            'material' => $d->material?->nombre,
                            'codigo' => $d->material?->codigo,
                            'unidad' => $d->material?->unidadMedida?->abreviatura,
                            'solicitada' => $p['solicitada'] ?? (float) $d->cantidad_solicitada,
                            'comprada' => $p['comprada'] ?? 0.0,
                            'pendiente' => $p['pendiente'] ?? (float) $d->cantidad_solicitada,
                            'precio_referencial' => (float) ($d->material?->costo_referencial ?? 0),
                        ];
                    })
                    ->filter(fn (array $d) => $d['pendiente'] > 0)
                    ->values();

                if ($detalles->isEmpty()) {
                    return null;
                }

                return [
                    'id' => $req->id,
                    'codigo' => $req->codigo,
                    'estado' => $req->estado?->value,
                    'estado_etiqueta' => $req->estado?->etiqueta(),
                    'prioridad' => $req->prioridad?->value,
                    'sede' => $req->sede?->nombre,
                    'area' => $req->area?->nombre,
                    'total_items' => $req->detalles->count(),
                    'almacen_sugerido_id' => $almacenesPorSede->get($req->sede_id)?->first()?->id,
                    'detalles' => $detalles,
                ];
            })
            ->filter()
            ->values();

        return Inertia::render('logistica/ordenes-compra', [
            'ordenes' => $ordenes,
            'filtros' => [
                'buscar' => $busqueda,
                'estado' => $estado,
                'proveedor_id' => $proveedorId,
                'almacen_id' => $almacenId,
            ],
            'estados' => array_map(fn ($e) => ['id' => $e->value, 'nombre' => $e->etiqueta()], EstadoOrdenCompra::cases()),
            'proveedores' => $proveedores,
            'almacenes' => $almacenes,
            'materiales' => $materiales,
            'centrosCosto' => $centrosCosto,
            'categoriasGasto' => $categoriasGasto,
            'requerimientos' => $requerimientosPendientes,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validados = $request->validate([
            'proveedor_id' => ['required', 'exists:proveedores,id'],
            'almacen_destino_id' => ['required', 'exists:almacenes,id'],
            'requerimiento_id' => ['nullable', 'exists:requerimientos,id'],
            'fecha' => Reglas::fechaRango(min: Reglas::haceAnios(1), max: Reglas::hoy()),
            'fecha_entrega_esperada' => ['nullable', 'date', 'after_or_equal:fecha', 'before_or_equal:'.Reglas::enAnios(1)],
            'condiciones_pago' => Reglas::nombreCatalogo(requerido: false, max: 100),
            'observaciones' => Reglas::textoLibre(requerido: false, max: 1000),
            'emitir_inmediata' => ['nullable', 'boolean'],
            'detalles' => ['required', 'array', 'min:1'],
            'detalles.*.material_id' => ['required', 'exists:materiales,id'],
            'detalles.*.requerimiento_detalle_id' => ['nullable', 'integer', 'exists:requerimiento_detalles,id'],
            'detalles.*.cantidad' => Reglas::cantidad(),
            'detalles.*.precio_unitario' => Reglas::monto(),
            'detalles.*.observaciones' => Reglas::textoLibre(requerido: false, max: 500),
        ], [
            'proveedor_id.required' => 'Selecciona un proveedor válido.',
            'almacen_destino_id.required' => 'Selecciona el almacén de destino.',
            'detalles.required' => 'Debes incluir al menos un material en la orden de compra.',
            'detalles.min' => 'Debes incluir al menos un material en la orden de compra.',
        ]);

        $orden = $this->ordenCompraService->crearOrden($validados, $request->user());

        return back()->with('exito', "Orden de compra {$orden->codigo} creada exitosamente.");
    }

    public function emitir(OrdenCompra $orden, Request $request): RedirectResponse
    {
        $this->ordenCompraService->emitirOrden($orden, $request->user());

        return back()->with('exito', "Orden de compra {$orden->codigo} aprobada y emitida.");
    }

    public function recepcionar(Request $request, OrdenCompra $orden): RedirectResponse
    {
        $request->merge([
            'comprobante_numero' => Reglas::aMayusculas($request->input('comprobante_numero')),
        ]);

        $validados = $request->validate([
            'recepciones' => ['required', 'array', 'min:1'],
            'recepciones.*.detalle_id' => ['required', 'integer', 'exists:orden_compra_detalles,id'],
            'recepciones.*.cantidad_recibir' => Reglas::cantidad(permitirCero: true),
            'generar_cuenta_pagar' => ['nullable', 'boolean'],
            'comprobante_tipo' => ['nullable', 'string', Rule::in(['FACTURA', 'BOLETA', 'RECIBO_HONORARIOS', 'OTRO'])],
            'comprobante_numero' => Reglas::serieNumero(requerido: false),
            'fecha_comprobante' => Reglas::fechaRango(requerido: false, min: Reglas::haceAnios(1), max: Reglas::hoy()),
            'fecha_vencimiento' => ['nullable', 'date', 'after_or_equal:fecha_comprobante'],
            'monto' => Reglas::monto(requerido: false),
            'centro_costo_id' => ['nullable', 'exists:centros_costo,id'],
            'categoria_id' => ['nullable', 'exists:categorias_gasto,id'],
        ]);

        $resultado = $this->ordenCompraService->recepcionarItems(
            $orden,
            $validados['recepciones'],
            $request->user(),
            $validados
        );

        $msg = "Recepción de ítems aplicada a la orden {$orden->codigo} e inventario actualizado.";
        if (! empty($resultado['movimiento_financiero'])) {
            $msg .= ' Se generó la cuenta por pagar en Finanzas.';
        }

        return back()->with('exito', $msg);
    }

    public function anular(Request $request, OrdenCompra $orden): RedirectResponse
    {
        $validados = $request->validate([
            'motivo' => Reglas::motivo(min: 10, max: 255),
        ], [
            'motivo.required' => 'Debes especificar el motivo de la anulación.',
        ]);

        $this->ordenCompraService->anularOrden($orden, $validados['motivo'], $request->user());

        return back()->with('exito', "La orden de compra {$orden->codigo} fue anulada.");
    }

    public function pdf(OrdenCompra $orden): HttpResponse
    {
        $orden->load(['proveedor', 'almacenDestino', 'detalles.material', 'aprobadoPor']);

        $pdf = Pdf::loadView('pdf.orden-compra', [
            'orden' => $orden,
        ])->setPaper('a4', 'portrait');

        return $pdf->download("orden_compra_{$orden->codigo}.pdf");
    }
}
