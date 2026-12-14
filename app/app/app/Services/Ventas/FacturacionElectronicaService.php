<?php

namespace App\Services\Ventas;

use App\Models\Ventas\ComprobanteVenta;
use App\Models\Ventas\ResumenDiario;
use App\Models\Ventas\SunatEnvioLog;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Fase 9.6 – Envío de comprobantes a SUNAT (individual y resumen diario) con Greenter.
 * Guarda XML/CDR en storage, actualiza el estado SUNAT y registra cada intento en sunat_envios_log.
 */
class FacturacionElectronicaService
{
    public function __construct(
        private readonly SunatCliente $sunat,
    ) {}

    /**
     * Envía (o simula) un comprobante individual: facturas y boletas que no van al resumen diario.
     */
    public function enviarComprobante(ComprobanteVenta $comprobante): ComprobanteVenta
    {
        $inicio = microtime(true);
        $modo = $this->sunat->modo();

        try {
            $r = $this->sunat->enviarComprobante($comprobante);
        } catch (Throwable $e) {
            $comprobante->update([
                'estado_sunat' => 'ERROR',
                'sunat_codigo' => 'EXC',
                'sunat_descripcion' => $e->getMessage(),
                'intentos_envio' => $comprobante->intentos_envio + 1,
                'modo_sunat' => $modo,
            ]);
            $this->log($comprobante, 'ENVIAR', false, 'EXC', $e->getMessage(), $inicio);

            return $comprobante->fresh();
        }

        $base = $this->rutaBase($comprobante->fecha_emision);
        $xmlPath = $r['xml'] ? "{$base}/{$comprobante->nombreArchivo()}.xml" : null;
        if ($xmlPath) {
            Storage::disk($this->disco())->put($xmlPath, $r['xml']);
        }

        $cdrPath = null;
        if (! empty($r['cdr_zip'])) {
            $cdrPath = "{$base}/R-{$comprobante->nombreArchivo()}.zip";
            Storage::disk($this->disco())->put($cdrPath, $r['cdr_zip']);
        }

        $estado = $this->estadoDesdeCdr($r['exito'], $r['codigo'], $r['notas']);

        $comprobante->update([
            'estado_sunat' => $estado,
            'sunat_codigo' => $r['codigo'],
            'sunat_descripcion' => $r['descripcion'],
            'sunat_notas' => $r['notas'] ?: null,
            'hash_cpe' => $r['hash'] ?? $comprobante->hash_cpe,
            'xml_path' => $xmlPath ?? $comprobante->xml_path,
            'cdr_path' => $cdrPath ?? $comprobante->cdr_path,
            'intentos_envio' => $comprobante->intentos_envio + 1,
            'enviado_en' => now(),
            'modo_sunat' => $modo,
        ]);

        $this->log($comprobante, 'ENVIAR', $r['exito'], $r['codigo'], $r['descripcion'], $inicio);

        return $comprobante->fresh();
    }

    /**
     * Carga diaria (pedido del docente): envía los comprobantes individuales pendientes o con error.
     *
     * @return array{enviados: int, aceptados: int, con_error: int}
     */
    public function enviarPendientes(?Carbon $hasta = null, bool $ignorarLimiteIntentos = false): array
    {
        $pendientes = ComprobanteVenta::query()
            ->where('estado', 'EMITIDO')
            ->where('metodo_envio', 'INDIVIDUAL')
            ->whereIn('estado_sunat', ['PENDIENTE', 'ERROR'])
            ->when(! $ignorarLimiteIntentos, fn ($q) => $q->where('intentos_envio', '<', (int) config('sunat.max_intentos', 3)))
            ->when($hasta, fn ($q) => $q->where('fecha_emision', '<=', $hasta->copy()->endOfDay()))
            ->orderBy('fecha_emision')
            ->get();

        $resumen = ['enviados' => 0, 'aceptados' => 0, 'con_error' => 0];
        foreach ($pendientes as $comprobante) {
            $resultado = $this->enviarComprobante($comprobante);
            $resumen['enviados']++;
            in_array($resultado->estado_sunat, ['ACEPTADO', 'OBSERVADO'], true) ? $resumen['aceptados']++ : $resumen['con_error']++;
        }

        return $resumen;
    }

    /**
     * Contingencia: reenvía todo lo que SUNAT aún no recibió, a pedido del usuario (sin límite de intentos):
     * comprobantes individuales pendientes o con error, un resumen por cada fecha con boletas sin informar,
     * y la consulta de los tickets de resúmenes ya enviados.
     *
     * @return array{enviados: int, aceptados: int, con_error: int, resumenes: list<string>, tickets: int}
     */
    public function reenviarContingencia(): array
    {
        $individuales = $this->enviarPendientes(null, true);

        $fechas = ComprobanteVenta::query()
            ->where('tipo_comprobante', '03')
            ->where('metodo_envio', 'RESUMEN')
            ->where('estado', 'EMITIDO')
            ->whereNull('resumen_diario_id')
            ->whereIn('estado_sunat', ['PENDIENTE', 'ERROR'])
            ->orderBy('fecha_emision')
            ->get(['fecha_emision'])
            ->map(fn (ComprobanteVenta $c) => $c->fecha_emision->toDateString())
            ->unique()
            ->values();

        $resumenes = [];
        foreach ($fechas as $fecha) {
            if ($resumen = $this->enviarResumenDiario(Carbon::parse($fecha))) {
                $resumenes[] = "{$resumen->identificador}: {$resumen->estado}";
            }
        }

        return $individuales + ['resumenes' => $resumenes, 'tickets' => $this->consultarTicketsPendientes()];
    }

    /**
     * Genera y envía el resumen diario con las boletas (metodo_envio = RESUMEN) emitidas en la fecha.
     */
    public function enviarResumenDiario(Carbon $fecha): ?ResumenDiario
    {
        /** @var Collection<int, ComprobanteVenta> $boletas */
        $boletas = ComprobanteVenta::query()
            ->with('cliente')
            ->where('tipo_comprobante', '03')
            ->where('metodo_envio', 'RESUMEN')
            ->where('estado', 'EMITIDO')
            ->whereNull('resumen_diario_id')
            ->whereDate('fecha_emision', $fecha->toDateString())
            ->orderBy('serie')
            ->orderBy('correlativo')
            ->get();

        if ($boletas->isEmpty()) {
            return null;
        }

        $resumen = DB::transaction(function () use ($fecha, $boletas): ResumenDiario {
            $correlativo = (int) ResumenDiario::withTrashed()->whereDate('fecha_generacion', today())->max('correlativo') + 1;

            $resumen = ResumenDiario::create([
                'identificador' => 'RC-'.today()->format('Ymd').'-'.$correlativo,
                'fecha_referencia' => $fecha->toDateString(),
                'fecha_generacion' => today()->toDateString(),
                'correlativo' => $correlativo,
                'estado' => 'PENDIENTE',
                'modo_sunat' => $this->sunat->modo(),
            ]);

            ComprobanteVenta::query()->whereIn('id', $boletas->pluck('id'))->update([
                'resumen_diario_id' => $resumen->id,
                'estado_sunat' => 'EN_RESUMEN',
            ]);

            return $resumen;
        });

        $inicio = microtime(true);
        try {
            $r = $this->sunat->enviarResumen($resumen, $boletas);
        } catch (Throwable $e) {
            $resumen->update(['estado' => 'ERROR', 'sunat_codigo' => 'EXC', 'sunat_descripcion' => $e->getMessage()]);
            $this->log($resumen, 'RESUMEN', false, 'EXC', $e->getMessage(), $inicio);
            $this->liberarBoletas($resumen, 'ERROR', 'EXC', $e->getMessage());

            return $resumen->fresh();
        }

        $xmlPath = null;
        if ($r['xml']) {
            $xmlPath = $this->rutaBase($fecha).'/'.config('sunat.ruc')."-{$resumen->identificador}.xml";
            Storage::disk($this->disco())->put($xmlPath, $r['xml']);
        }

        $resumen->update([
            'ticket' => $r['ticket'],
            'estado' => $r['exito'] ? 'ENVIADO' : 'ERROR',
            'sunat_codigo' => $r['codigo'],
            'sunat_descripcion' => $r['descripcion'],
            'xml_path' => $xmlPath,
        ]);

        $this->log($resumen, 'RESUMEN', $r['exito'], $r['codigo'], $r['descripcion'], $inicio);

        if (! $r['exito']) {
            $this->liberarBoletas($resumen, 'ERROR', $r['codigo'], $r['descripcion']);

            return $resumen->fresh();
        }

        // En modo simulado el ticket se puede consultar de inmediato.
        if ($r['exito'] && str_starts_with((string) $r['ticket'], 'SIM-')) {
            return $this->consultarTicket($resumen->fresh());
        }

        return $resumen->fresh();
    }

    /**
     * Consulta el ticket del resumen y actualiza el estado de sus boletas.
     */
    public function consultarTicket(ResumenDiario $resumen): ResumenDiario
    {
        if (! $resumen->ticket) {
            return $resumen;
        }

        $inicio = microtime(true);
        try {
            $r = $this->sunat->consultarTicket($resumen->ticket);
        } catch (Throwable $e) {
            $this->log($resumen, 'CONSULTAR_TICKET', false, 'EXC', $e->getMessage(), $inicio);

            return $resumen;
        }

        $this->log($resumen, 'CONSULTAR_TICKET', $r['exito'], $r['codigo'], $r['descripcion'], $inicio);

        if (! $r['procesado']) {
            return $resumen; // sigue en proceso (código 98)
        }

        $cdrPath = null;
        if (! empty($r['cdr_zip'])) {
            $cdrPath = $this->rutaBase($resumen->fecha_referencia).'/R-'.config('sunat.ruc')."-{$resumen->identificador}.zip";
            Storage::disk($this->disco())->put($cdrPath, $r['cdr_zip']);
        }

        $estadoBoletas = $this->estadoDesdeCdr($r['exito'], $r['codigo'], []);
        $aceptado = in_array($estadoBoletas, ['ACEPTADO', 'OBSERVADO'], true);
        $resumen->update([
            'estado' => $aceptado ? 'ACEPTADO' : 'RECHAZADO',
            'sunat_codigo' => $r['codigo'],
            'sunat_descripcion' => $r['descripcion'],
            'cdr_path' => $cdrPath,
        ]);

        if (! $aceptado) {
            // Se rechazó el archivo del resumen: sus boletas vuelven a la cola para el siguiente resumen.
            $this->liberarBoletas($resumen, $estadoBoletas, $r['codigo'], $r['descripcion']);

            return $resumen->fresh();
        }

        $resumen->comprobantes()->update([
            'estado_sunat' => $estadoBoletas,
            'sunat_codigo' => $r['codigo'],
            'sunat_descripcion' => $r['descripcion'],
            'modo_sunat' => $resumen->modo_sunat,
            'enviado_en' => now(),
        ]);

        return $resumen->fresh();
    }

    /**
     * Consulta los tickets de resúmenes enviados aún sin respuesta.
     */
    public function consultarTicketsPendientes(): int
    {
        $pendientes = ResumenDiario::query()->where('estado', 'ENVIADO')->whereNotNull('ticket')->get();
        foreach ($pendientes as $resumen) {
            $this->consultarTicket($resumen);
        }

        return $pendientes->count();
    }

    /**
     * Código CDR: 0 = aceptado (observado si trae notas), 2000-3999 = rechazado, otro = error.
     *
     * @param  list<string>  $notas
     */
    public function estadoDesdeCdr(bool $exito, ?string $codigo, array $notas): string
    {
        if (! $exito) {
            return 'ERROR';
        }

        $n = (int) $codigo;

        return match (true) {
            $codigo !== null && $n === 0 => $notas !== [] && ! str_contains(implode(' ', $notas), 'sin firma') ? 'OBSERVADO' : 'ACEPTADO',
            $n >= 2000 && $n <= 3999 => 'RECHAZADO',
            $n >= 4000 => 'OBSERVADO',
            default => 'ERROR',
        };
    }

    /**
     * Si SUNAT no recibe o rechaza un resumen, sus boletas se desvinculan para que el próximo resumen
     * de esa fecha las vuelva a incluir; guardan el código y el mensaje de SUNAT para mostrar el motivo.
     */
    private function liberarBoletas(ResumenDiario $resumen, string $estado, ?string $codigo, ?string $descripcion): void
    {
        ComprobanteVenta::query()->where('resumen_diario_id', $resumen->id)->update([
            'resumen_diario_id' => null,
            'estado_sunat' => $estado,
            'sunat_codigo' => $codigo,
            'sunat_descripcion' => $descripcion !== null ? mb_substr("Resumen {$resumen->identificador}: {$descripcion}", 0, 1000) : null,
        ]);
    }

    private function rutaBase(\DateTimeInterface $fecha): string
    {
        return 'sunat/'.$fecha->format('Y').'/'.$fecha->format('m');
    }

    private function disco(): string
    {
        return (string) config('sunat.disco', 'local');
    }

    private function log(Model $documento, string $accion, bool $exito, ?string $codigo, ?string $mensaje, float $inicio): void
    {
        SunatEnvioLog::create([
            'documento_type' => $documento::class,
            'documento_id' => $documento->getKey(),
            'accion' => $accion,
            'modo' => $this->sunat->modo(),
            'exito' => $exito,
            'codigo' => $codigo,
            'mensaje' => $mensaje ? mb_substr($mensaje, 0, 2000) : null,
            'duracion_ms' => (int) round((microtime(true) - $inicio) * 1000),
        ]);
    }
}
