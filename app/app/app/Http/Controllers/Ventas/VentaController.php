<?php

namespace App\Http\Controllers\Ventas;

use App\Http\Controllers\Controller;
use App\Models\Finanzas\AsientoContable;
use App\Models\Logistica\Almacen;
use App\Models\Logistica\Material;
use App\Models\Logistica\StockAlmacen;
use App\Models\Ventas\Cliente;
use App\Models\Ventas\ComprobanteVenta;
use App\Models\Ventas\ResumenDiario;
use App\Models\Ventas\SerieComprobante;
use App\Models\Ventas\SunatEnvioLog;
use App\Services\Ventas\FacturacionElectronicaService;
use App\Services\Ventas\SunatCliente;
use App\Services\Ventas\VentaService;
use App\Support\Validacion\Reglas;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fase 9.6 – Ventas y facturación electrónica (Greenter / SUNAT).
 */
class VentaController extends Controller
{
    public function __construct(
        private readonly VentaService $ventas,
        private readonly FacturacionElectronicaService $facturacion,
        private readonly SunatCliente $sunat,
    ) {}

    public function index(Request $request): Response
    {
        $tipo = $request->input('tipo');
        $estadoSunat = $request->input('estado_sunat');
        $buscar = trim((string) $request->input('buscar', ''));

        $comprobantes = ComprobanteVenta::query()
            ->with('cliente')
            ->when($tipo, fn ($q) => $q->where('tipo_comprobante', $tipo))
            ->when($estadoSunat, fn ($q) => $q->where('estado_sunat', $estadoSunat))
            ->when($buscar !== '', function ($q) use ($buscar): void {
                $q->where(function ($sub) use ($buscar): void {
                    $sub->where('numero_completo', 'like', "%{$buscar}%")
                        ->orWhereHas('cliente', fn ($c) => $c->where('razon_social', 'like', "%{$buscar}%")->orWhere('numero_documento', 'like', "%{$buscar}%"));
                });
            })
            ->orderByDesc('fecha_emision')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        $mes = Carbon::today()->startOfMonth();

        return Inertia::render('finanzas/ventas', [
            'comprobantes' => $comprobantes,
            'filtros' => ['tipo' => $tipo, 'estado_sunat' => $estadoSunat, 'buscar' => $buscar],
            'clientes' => Cliente::query()->activos()->orderBy('razon_social')->get(),
            'series' => SerieComprobante::query()->activos()->with('sede')->orderBy('tipo_comprobante')->orderBy('serie')->get(),
            'almacenes' => Almacen::query()->activos()->orderBy('nombre')->get(['id', 'nombre', 'codigo']),
            'materiales' => Material::query()->activos()->with('unidadMedida')->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'costo_referencial', 'unidad_medida_id']),
            'stock' => StockAlmacen::query()->where('cantidad', '>', 0)->get(['almacen_id', 'material_id', 'cantidad']),
            'metricas' => [
                'ventas_mes' => (float) ComprobanteVenta::query()->where('estado', 'EMITIDO')->where('tipo_comprobante', '!=', '07')->where('fecha_emision', '>=', $mes)->sum('total'),
                'por_cobrar' => (float) ComprobanteVenta::query()->where('estado', 'EMITIDO')->where('estado_cobro', 'PENDIENTE')->where('tipo_comprobante', '!=', '07')->sum('total'),
                'pendientes_sunat' => ComprobanteVenta::query()->where('estado', 'EMITIDO')->whereIn('estado_sunat', ['PENDIENTE', 'ERROR', 'EN_RESUMEN'])->count(),
                'rechazados' => ComprobanteVenta::query()->where('estado_sunat', 'RECHAZADO')->count(),
            ],
            'sunat' => [
                'modo' => $this->sunat->modo(),
                'greenter_instalado' => $this->sunat->greenterInstalado(),
                'envio_inmediato' => (bool) config('sunat.envio_inmediato'),
                'ruc_emisor' => config('sunat.ruc'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $datos = $request->validate([
            'tipo_comprobante' => ['required', Rule::in(['01', '03'])],
            'serie_id' => ['required', 'exists:series_comprobante,id'],
            'cliente_id' => ['required', 'exists:clientes,id'],
            'fecha_emision' => Reglas::fechaRango(requerido: false, min: Reglas::hoy(-3), max: Reglas::hoy()),
            'fecha_vencimiento' => ['nullable', 'required_if:forma_pago,CREDITO', 'date', 'after_or_equal:fecha_emision', 'before_or_equal:'.Reglas::enAnios(2)],
            'forma_pago' => ['nullable', Rule::in(['CONTADO', 'CREDITO'])],
            'almacen_id' => ['nullable', 'exists:almacenes,id'],
            'observaciones' => Reglas::textoLibre(requerido: false, max: 1000),
            'items' => ['required', 'array', 'min:1'],
            'items.*.material_id' => ['nullable', 'exists:materiales,id'],
            'items.*.descripcion' => Reglas::textoLibre(requerido: false, max: 250),
            'items.*.cantidad' => Reglas::cantidad(),
            'items.*.precio_unitario' => Reglas::monto(),
        ], [
            'items.required' => 'Agregue al menos un ítem al comprobante.',
            'items.*.cantidad.gt' => 'La cantidad debe ser mayor a cero.',
            'items.*.precio_unitario.gt' => 'El precio debe ser mayor a cero.',
            'fecha_vencimiento.required_if' => 'La fecha de vencimiento es obligatoria cuando la venta es a crédito.',
        ]);

        $comprobante = $this->ventas->emitir($datos, $datos['items'], $request->user());

        return redirect()->route('finanzas.ventas.show', $comprobante)
            ->with('exito', "{$comprobante->tipo_etiqueta} {$comprobante->numero_completo} emitida por S/ ".number_format((float) $comprobante->total, 2).'.');
    }

    public function show(ComprobanteVenta $comprobante): Response
    {
        $comprobante->load(['cliente', 'detalles.material', 'sede', 'almacen', 'resumenDiario', 'comprobanteReferencia', 'notasCredito']);

        // Asientos del comprobante y sus extornos (al anular, el extorno se enlaza al asiento original, no al comprobante).
        $propios = AsientoContable::query()
            ->where('referencia_tipo', ComprobanteVenta::class)
            ->where('referencia_id', $comprobante->id)
            ->pluck('id');

        $asientos = AsientoContable::query()
            ->with('detalles.cuentaContable')
            ->where(fn ($q) => $q->whereIn('id', $propios)->orWhereIn('asiento_origen_id', $propios))
            ->orderBy('id')
            ->get();

        return Inertia::render('finanzas/venta-detalle', [
            'comprobante' => $comprobante,
            'asientos' => $asientos,
            'historialSunat' => SunatEnvioLog::query()
                ->where('documento_type', ComprobanteVenta::class)
                ->where('documento_id', $comprobante->id)
                ->latest('id')
                ->get(),
            'sunat' => ['modo' => $this->sunat->modo(), 'greenter_instalado' => $this->sunat->greenterInstalado()],
            'motivosNotaCredito' => collect(ComprobanteVenta::MOTIVOS_NOTA_CREDITO)
                ->map(fn (string $etiqueta, string $codigo) => ['codigo' => $codigo, 'etiqueta' => $etiqueta])
                ->values(),
        ]);
    }

    /**
     * Fase 9 (brecha 1): nota de crédito total sobre una factura o boleta aceptada por SUNAT.
     */
    public function notaCredito(Request $request, ComprobanteVenta $comprobante): RedirectResponse
    {
        $datos = $request->validate([
            'codigo_motivo' => ['required', Rule::in(array_keys(ComprobanteVenta::MOTIVOS_NOTA_CREDITO))],
            'descripcion' => Reglas::motivo(min: 10, max: 200),
        ], [
            'codigo_motivo.required' => 'Seleccione el motivo de la nota de crédito.',
            'codigo_motivo.in' => 'Seleccione un motivo de nota de crédito válido.',
            'descripcion.required' => 'Describa el sustento de la nota de crédito.',
        ]);

        $nota = $this->ventas->emitirNotaCredito($comprobante, $datos['codigo_motivo'], $datos['descripcion'], $request->user());

        return redirect()->route('finanzas.ventas.show', $nota)
            ->with('exito', "Nota de crédito {$nota->numero_completo} emitida sobre {$comprobante->numero_completo} por S/ ".number_format((float) $nota->total, 2).'.');
    }

    public function enviarSunat(ComprobanteVenta $comprobante): RedirectResponse
    {
        if ($comprobante->estado !== 'EMITIDO') {
            return back()->withErrors(['sunat' => 'Solo se envían comprobantes emitidos.']);
        }

        if ($comprobante->estado_sunat === 'RECHAZADO' && $comprobante->metodo_envio === 'INDIVIDUAL') {
            return back()->with('error', "SUNAT rechazó {$comprobante->numero_completo}: no se reenvía. Anúlelo o emita una nota de crédito y un comprobante nuevo.");
        }

        // Boleta ya incluida en un resumen enviado: se consulta su ticket en lugar de reenviar.
        if ($comprobante->resumen_diario_id && $comprobante->resumenDiario?->estado === 'ENVIADO') {
            $resumen = $this->facturacion->consultarTicket($comprobante->resumenDiario);

            return back()->with(
                $resumen->estado === 'ACEPTADO' ? 'exito' : 'error',
                $resumen->estado === 'ENVIADO'
                    ? "SUNAT aún no responde el ticket {$resumen->ticket} del resumen {$resumen->identificador}; se volverá a consultar en la carga diaria."
                    : "Resumen {$resumen->identificador}: {$resumen->estado} – {$resumen->sunat_descripcion}"
            );
        }

        if ($comprobante->metodo_envio === 'RESUMEN') {
            $resumen = $this->facturacion->enviarResumenDiario($comprobante->fecha_emision->copy()->startOfDay());

            return back()->with('exito', $resumen
                ? "Resumen diario {$resumen->identificador}: {$resumen->estado}. {$resumen->sunat_descripcion}"
                : 'No hay boletas pendientes para el resumen de esa fecha.');
        }

        $resultado = $this->facturacion->enviarComprobante($comprobante);

        return back()->with(
            in_array($resultado->estado_sunat, ['ACEPTADO', 'OBSERVADO'], true) ? 'exito' : 'error',
            "SUNAT ({$resultado->modo_sunat}): {$resultado->estado_sunat} – {$resultado->sunat_descripcion}"
        );
    }

    /**
     * Contingencia: reenvía a SUNAT todo lo pendiente (individuales, resúmenes por fecha y tickets).
     */
    public function reenviarContingencia(): RedirectResponse
    {
        $r = $this->facturacion->reenviarContingencia();

        $texto = "Reenvío a SUNAT ({$this->sunat->modo()}): {$r['enviados']} comprobante(s) enviados, {$r['aceptados']} aceptados, {$r['con_error']} con error.";
        $texto .= $r['resumenes'] ? ' Resúmenes: '.implode(', ', $r['resumenes']).'.' : '';
        $texto .= $r['tickets'] ? " Tickets consultados: {$r['tickets']}." : '';

        return back()->with($r['con_error'] > 0 ? 'error' : 'exito', $texto);
    }

    public function cobrar(Request $request, ComprobanteVenta $comprobante): RedirectResponse
    {
        $request->validate([
            'fecha_cobro' => Reglas::fechaRango(requerido: false, min: '2020-01-01', max: Reglas::hoy()),
        ]);
        $this->ventas->registrarCobro($comprobante, $request->input('fecha_cobro'));

        return back()->with('exito', "Cobro de {$comprobante->numero_completo} registrado (asiento 10 / 12).");
    }

    public function anular(Request $request, ComprobanteVenta $comprobante): RedirectResponse
    {
        $datos = $request->validate(['motivo' => Reglas::motivo(min: 10, max: 255)]);
        $this->ventas->anular($comprobante, $datos['motivo'], $request->user());

        return back()->with('exito', "Comprobante {$comprobante->numero_completo} anulado; stock y asientos revertidos.");
    }

    public function descargarXml(ComprobanteVenta $comprobante): StreamedResponse
    {
        abort_unless($comprobante->xml_path && Storage::disk(config('sunat.disco'))->exists($comprobante->xml_path), 404, 'El XML aún no fue generado.');

        return Storage::disk(config('sunat.disco'))->download($comprobante->xml_path, $comprobante->nombreArchivo().'.xml');
    }

    public function descargarCdr(ComprobanteVenta $comprobante): StreamedResponse
    {
        abort_unless($comprobante->cdr_path && Storage::disk(config('sunat.disco'))->exists($comprobante->cdr_path), 404, 'No hay CDR (en modo SIMULADO SUNAT no devuelve constancia).');

        return Storage::disk(config('sunat.disco'))->download($comprobante->cdr_path, 'R-'.$comprobante->nombreArchivo().'.zip');
    }

    public function pdf(ComprobanteVenta $comprobante): HttpResponse
    {
        $comprobante->load(['cliente', 'detalles', 'comprobanteReferencia']);

        return Pdf::loadView('pdf.comprobante', [
            'c' => $comprobante,
            'emisor' => config('sunat.emisor'),
            'ruc' => config('sunat.ruc'),
            'modo' => $comprobante->modo_sunat ?? $this->sunat->modo(),
        ])->setPaper('a4')->download("{$comprobante->numero_completo}.pdf");
    }

    /**
     * Bandeja de estado SUNAT: pendientes, rechazados y resúmenes diarios.
     */
    public function bandejaSunat(): Response
    {
        return Inertia::render('finanzas/sunat', [
            'pendientes' => ComprobanteVenta::query()->with(['cliente', 'resumenDiario:id,identificador,ticket,estado'])
                ->where('estado', 'EMITIDO')
                ->whereIn('estado_sunat', ['PENDIENTE', 'ERROR', 'RECHAZADO', 'EN_RESUMEN'])
                ->orderBy('fecha_emision')
                ->orderBy('id')
                ->get(),
            'resumenes' => ResumenDiario::query()->withCount('comprobantes')->latest('id')->take(30)->get(),
            'bitacora' => SunatEnvioLog::query()->latest('id')->take(30)->get(),
            'sunat' => [
                'modo' => $this->sunat->modo(),
                'greenter_instalado' => $this->sunat->greenterInstalado(),
                'envio_inmediato' => (bool) config('sunat.envio_inmediato'),
                'ruc_emisor' => config('sunat.ruc'),
            ],
        ]);
    }

    public function ejecutarCargaDiaria(Request $request): RedirectResponse
    {
        $fecha = $request->filled('fecha') ? Carbon::parse($request->input('fecha')) : Carbon::today();

        $individual = $this->facturacion->enviarPendientes($fecha);
        $resumen = $this->facturacion->enviarResumenDiario($fecha);
        $tickets = $this->facturacion->consultarTicketsPendientes();

        $texto = "Carga a SUNAT ({$this->sunat->modo()}): {$individual['enviados']} comprobante(s) enviados, {$individual['aceptados']} aceptados, {$individual['con_error']} con error.";
        $texto .= $resumen ? " Resumen {$resumen->identificador}: {$resumen->estado}." : ' Sin boletas para resumen diario.';
        $texto .= $tickets ? " Tickets consultados: {$tickets}." : '';

        return back()->with('exito', $texto);
    }
}
