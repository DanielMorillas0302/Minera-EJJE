<?php

namespace App\Services\Ventas;

use App\Enums\TipoMovimientoInventario;
use App\Models\Logistica\Material;
use App\Models\User;
use App\Models\Ventas\Cliente;
use App\Models\Ventas\ComprobanteVenta;
use App\Models\Ventas\SerieComprobante;
use App\Services\AsientoContableService;
use App\Services\Logistica\InventarioService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fase 9.6 – Emisión de comprobantes de venta.
 *
 * Al emitir: correlativo por serie, cálculo de IGV 18 % por línea, salida de kardex para ítems de almacén,
 * asiento de venta (12/40/70) y de costo (69/20). El envío a SUNAT se hace al emitir
 * (SUNAT_ENVIO_INMEDIATO=true) o en la carga diaria programada.
 */
class VentaService
{
    public function __construct(
        private readonly AsientoContableService $contabilidad,
        private readonly InventarioService $inventario,
        private readonly FacturacionElectronicaService $facturacion,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  tipo_comprobante, serie_id, cliente_id, fecha_emision?, almacen_id?, forma_pago?, fecha_vencimiento?, observaciones?
     * @param  array<int, array<string, mixed>>  $items  material_id?, descripcion, cantidad, precio_unitario (con IGV), unidad_sunat?
     *
     * @throws ValidationException
     */
    public function emitir(array $datos, array $items, User $usuario): ComprobanteVenta
    {
        $tipo = (string) $datos['tipo_comprobante'];
        $cliente = Cliente::query()->findOrFail((int) $datos['cliente_id']);

        if ($items === []) {
            throw ValidationException::withMessages(['items' => 'Agregue al menos un ítem al comprobante.']);
        }

        if ($tipo === '01' && ($cliente->tipo_documento !== '6' || strlen($cliente->numero_documento) !== 11)) {
            throw ValidationException::withMessages(['cliente_id' => 'La factura requiere un cliente con RUC de 11 dígitos.']);
        }

        if ($tipo === '03' && $cliente->tipo_documento === '6') {
            throw ValidationException::withMessages(['cliente_id' => 'Para clientes con RUC emita una factura, no una boleta.']);
        }

        $lineas = $this->calcularLineas($items);
        $opGravada = round(array_sum(array_column($lineas, 'valor_venta')), 2);
        $igv = round(array_sum(array_column($lineas, 'igv')), 2);
        $total = round($opGravada + $igv, 2);

        if ($tipo === '03' && $cliente->tipo_documento === '0' && $total > (float) config('sunat.umbral_boleta_individual', 700)) {
            throw ValidationException::withMessages(['cliente_id' => 'Boletas mayores a S/ '.config('sunat.umbral_boleta_individual').' requieren el DNI del cliente.']);
        }

        $conMaterial = array_filter($lineas, fn ($l) => $l['material_id']);
        if ($conMaterial !== [] && empty($datos['almacen_id'])) {
            throw ValidationException::withMessages(['almacen_id' => 'Seleccione el almacén del que salen los materiales vendidos.']);
        }

        $comprobante = DB::transaction(function () use ($datos, $tipo, $cliente, $lineas, $opGravada, $igv, $total, $usuario): ComprobanteVenta {
            /** @var SerieComprobante $serie */
            $serie = SerieComprobante::query()->lockForUpdate()->findOrFail((int) $datos['serie_id']);

            if ($serie->tipo_comprobante !== $tipo || ! $serie->activo) {
                throw ValidationException::withMessages(['serie_id' => 'La serie no corresponde al tipo de comprobante o está inactiva.']);
            }

            $serie->increment('ultimo_correlativo');
            $correlativo = (int) $serie->fresh()->ultimo_correlativo;
            $fecha = ! empty($datos['fecha_emision']) ? Carbon::parse($datos['fecha_emision']) : now();

            $metodo = 'INDIVIDUAL';
            if ($tipo === '03' && $total <= (float) config('sunat.umbral_boleta_individual', 700)) {
                $metodo = 'RESUMEN';
            }

            $comprobante = ComprobanteVenta::create([
                'tipo_comprobante' => $tipo,
                'serie' => $serie->serie,
                'correlativo' => $correlativo,
                'numero_completo' => $serie->serie.'-'.str_pad((string) $correlativo, 8, '0', STR_PAD_LEFT),
                'fecha_emision' => $fecha,
                'fecha_vencimiento' => ($datos['fecha_vencimiento'] ?? null) ?: null,
                'cliente_id' => $cliente->id,
                'sede_id' => $serie->sede_id,
                'almacen_id' => ($datos['almacen_id'] ?? null) ?: null,
                'moneda' => 'PEN',
                'forma_pago' => ($datos['forma_pago'] ?? 'CONTADO') ?: 'CONTADO',
                'op_gravada' => $opGravada,
                'igv' => $igv,
                'total' => $total,
                'total_letras' => NumeroALetras::convertir($total),
                'estado' => 'EMITIDO',
                'estado_cobro' => 'PENDIENTE',
                'estado_sunat' => 'PENDIENTE',
                'metodo_envio' => $metodo,
                'observaciones' => ($datos['observaciones'] ?? null) ?: null,
            ]);

            $costoTotal = 0.0;
            foreach ($lineas as $l) {
                $comprobante->detalles()->create($l);

                if ($l['material_id']) {
                    // Salida de almacén por venta (valida stock suficiente)
                    $this->inventario->aplicarMovimiento(
                        (int) $comprobante->almacen_id,
                        (int) $l['material_id'],
                        TipoMovimientoInventario::SALIDA_VENTA,
                        (float) $l['cantidad'],
                        $usuario,
                        true,
                        ComprobanteVenta::class,
                        $comprobante->id,
                        "Venta {$comprobante->numero_completo}",
                    );
                    $costoTotal += round((float) $l['cantidad'] * (float) $l['costo_unitario'], 2);
                }
            }

            // Asientos: venta (12/40/70) y costo de la mercadería vendida (69/20)
            $soloServicios = $costoTotal <= 0 && array_filter($lineas, fn ($l) => $l['material_id']) === [];
            $glosa = "Por la venta según {$comprobante->tipo_etiqueta} {$comprobante->numero_completo} a {$cliente->razon_social}";
            $fechaAsiento = $comprobante->fecha_emision->toDateString();

            $this->contabilidad->intentar(fn () => $this->contabilidad->asientoVenta($comprobante, $opGravada, $igv, $glosa, $fechaAsiento, $soloServicios));
            $this->contabilidad->intentar(fn () => $this->contabilidad->asientoCostoVenta($comprobante, $costoTotal, "Por el costo de la mercadería vendida – {$comprobante->numero_completo}", $fechaAsiento));

            return $comprobante;
        });

        if (config('sunat.envio_inmediato') && $comprobante->metodo_envio === 'INDIVIDUAL') {
            $this->enviarDespuesDeResponder($comprobante->id);
        }

        return $comprobante->load(['cliente', 'detalles']);
    }

    /**
     * Registra el cobro del comprobante: asiento 10 / 12.
     *
     * @throws ValidationException
     */
    public function registrarCobro(ComprobanteVenta $comprobante, ?string $fecha = null): ComprobanteVenta
    {
        if ($comprobante->estado !== 'EMITIDO') {
            throw ValidationException::withMessages(['estado' => 'Solo se pueden cobrar comprobantes emitidos.']);
        }

        if ($comprobante->estado_cobro === 'COBRADO') {
            throw ValidationException::withMessages(['estado' => 'El comprobante ya fue cobrado.']);
        }

        if ($comprobante->tipo_comprobante === '07') {
            throw ValidationException::withMessages(['estado' => 'Las notas de crédito no se cobran.']);
        }

        if ($comprobante->estado_cobro !== 'PENDIENTE') {
            throw ValidationException::withMessages(['estado' => 'El comprobante tiene una nota de crédito: ya no se puede cobrar.']);
        }

        $fecha = $fecha ?: now()->toDateString();

        DB::transaction(function () use ($comprobante, $fecha): void {
            $comprobante->update(['estado_cobro' => 'COBRADO', 'fecha_cobro' => $fecha]);
            $this->contabilidad->intentar(fn () => $this->contabilidad->asientoCobranza(
                $comprobante,
                (float) $comprobante->total,
                "Por la cobranza de {$comprobante->numero_completo}",
                $fecha,
            ));
        });

        return $comprobante->fresh();
    }

    /**
     * Anula un comprobante que todavía no fue informado a SUNAT: devuelve el stock y extorna los asientos.
     * Si ya fue aceptado por SUNAT, debe emitirse una nota de crédito.
     *
     * @throws ValidationException
     */
    public function anular(ComprobanteVenta $comprobante, string $motivo, User $usuario): ComprobanteVenta
    {
        if ($comprobante->estado === 'ANULADO') {
            throw ValidationException::withMessages(['estado' => 'El comprobante ya está anulado.']);
        }

        if (! in_array($comprobante->estado_sunat, ['PENDIENTE', 'ERROR', 'RECHAZADO'], true)) {
            throw ValidationException::withMessages([
                'estado' => 'El comprobante ya fue informado a SUNAT: corresponde emitir una nota de crédito.',
            ]);
        }

        return DB::transaction(function () use ($comprobante, $motivo, $usuario): ComprobanteVenta {
            $esNota = $comprobante->tipo_comprobante === '07';
            // Una nota de crédito no enviada que se anula revierte su efecto: la mercadería reingresada vuelve a salir
            // y la venta original recupera su saldo por cobrar.
            $mueveStock = ! $esNota || in_array($comprobante->codigo_motivo_nota, ComprobanteVenta::MOTIVOS_CON_DEVOLUCION, true);

            foreach ($mueveStock && $comprobante->almacen_id ? $comprobante->detalles()->whereNotNull('material_id')->get() : [] as $d) {
                $this->inventario->aplicarMovimiento(
                    (int) $comprobante->almacen_id,
                    (int) $d->material_id,
                    TipoMovimientoInventario::AJUSTE,
                    (float) $d->cantidad,
                    $usuario,
                    $esNota,
                    ComprobanteVenta::class,
                    $comprobante->id,
                    $esNota ? "Salida por anulación de la nota de crédito {$comprobante->numero_completo}" : "Reingreso por anulación de {$comprobante->numero_completo}",
                );
            }

            $this->contabilidad->intentar(fn () => $this->contabilidad->extornarReferencia($comprobante, "Anulación de {$comprobante->numero_completo}: {$motivo}"));

            if ($esNota && $comprobante->comprobanteReferencia?->estado_cobro === 'ANULADO_NC') {
                $comprobante->comprobanteReferencia->update(['estado_cobro' => 'PENDIENTE']);
            }

            $comprobante->update([
                'estado' => 'ANULADO',
                'observaciones' => trim(($comprobante->observaciones ?? '')."\n[ANULADO por {$usuario->name}]: {$motivo}"),
            ]);

            return $comprobante->fresh();
        });
    }

    /**
     * Fase 9 (brecha 1): emite una nota de crédito total sobre una factura o boleta ya informada a SUNAT.
     * Motivos (catálogo 09): 01 anulación de la operación, 02 error en el RUC, 06 devolución total.
     * Con 01 y 06 la mercadería vuelve al almacén. Asientos: 70 + 40 / 12 y, si hay devolución, 20 / 69.
     *
     * @throws ValidationException
     */
    public function emitirNotaCredito(ComprobanteVenta $origen, string $codigoMotivo, string $descripcion, User $usuario): ComprobanteVenta
    {
        if (! in_array($origen->tipo_comprobante, ['01', '03'], true)) {
            throw ValidationException::withMessages(['comprobante' => 'Solo se emiten notas de crédito sobre facturas o boletas.']);
        }

        if ($origen->estado !== 'EMITIDO') {
            throw ValidationException::withMessages(['comprobante' => "El comprobante {$origen->numero_completo} está anulado."]);
        }

        if (! in_array($origen->estado_sunat, ['ACEPTADO', 'OBSERVADO'], true)) {
            throw ValidationException::withMessages([
                'comprobante' => 'El comprobante aún no fue aceptado por SUNAT: anúlelo en lugar de emitir una nota de crédito.',
            ]);
        }

        if (! array_key_exists($codigoMotivo, ComprobanteVenta::MOTIVOS_NOTA_CREDITO)) {
            throw ValidationException::withMessages(['codigo_motivo' => 'Seleccione un motivo de nota de crédito válido.']);
        }

        if ($codigoMotivo === '02' && $origen->tipo_comprobante !== '01') {
            throw ValidationException::withMessages(['codigo_motivo' => 'El motivo "Anulación por error en el RUC" solo aplica a facturas.']);
        }

        $existente = $origen->notasCredito()->where('estado', 'EMITIDO')->first();
        if ($existente) {
            throw ValidationException::withMessages([
                'comprobante' => "El comprobante {$origen->numero_completo} ya tiene la nota de crédito {$existente->numero_completo}.",
            ]);
        }

        $prefijo = $origen->tipo_comprobante === '01' ? 'F' : 'B';
        $serieId = SerieComprobante::query()
            ->where('tipo_comprobante', '07')
            ->where('activo', true)
            ->where('serie', 'like', $prefijo.'%')
            ->orderBy('serie')
            ->value('id');

        if (! $serieId) {
            throw ValidationException::withMessages([
                'comprobante' => 'No hay una serie de nota de crédito activa para '.($prefijo === 'F' ? 'facturas (FC01)' : 'boletas (BC01)').'.',
            ]);
        }

        $origen->loadMissing(['detalles', 'cliente']);
        $devuelveMercaderia = in_array($codigoMotivo, ComprobanteVenta::MOTIVOS_CON_DEVOLUCION, true);
        $motivoTexto = ComprobanteVenta::MOTIVOS_NOTA_CREDITO[$codigoMotivo].' – '.trim($descripcion);

        $nota = DB::transaction(function () use ($origen, $serieId, $codigoMotivo, $motivoTexto, $devuelveMercaderia, $usuario): ComprobanteVenta {
            /** @var SerieComprobante $serie */
            $serie = SerieComprobante::query()->lockForUpdate()->findOrFail($serieId);
            $serie->increment('ultimo_correlativo');
            $correlativo = (int) $serie->fresh()->ultimo_correlativo;

            $nota = ComprobanteVenta::create([
                'tipo_comprobante' => '07',
                'serie' => $serie->serie,
                'correlativo' => $correlativo,
                'numero_completo' => $serie->serie.'-'.str_pad((string) $correlativo, 8, '0', STR_PAD_LEFT),
                'fecha_emision' => now(),
                'cliente_id' => $origen->cliente_id,
                'sede_id' => $origen->sede_id,
                'almacen_id' => $origen->almacen_id,
                'moneda' => $origen->moneda,
                'forma_pago' => 'CONTADO',
                'op_gravada' => $origen->op_gravada,
                'igv' => $origen->igv,
                'total' => $origen->total,
                'total_letras' => $origen->total_letras,
                'estado' => 'EMITIDO',
                // Si la venta ya se cobró, queda un saldo a devolver al cliente; si no, la deuda se extingue.
                'estado_cobro' => $origen->estado_cobro === 'COBRADO' ? 'POR_DEVOLVER' : 'NO_APLICA',
                'estado_sunat' => 'PENDIENTE',
                'metodo_envio' => 'INDIVIDUAL',
                'comprobante_referencia_id' => $origen->id,
                'motivo_nota' => $motivoTexto,
                'codigo_motivo_nota' => $codigoMotivo,
            ]);

            $costoDevuelto = 0.0;
            foreach ($origen->detalles as $d) {
                $nota->detalles()->create([
                    'material_id' => $d->material_id,
                    'codigo' => $d->codigo,
                    'descripcion' => $d->descripcion,
                    'unidad_sunat' => $d->unidad_sunat,
                    'cantidad' => $d->cantidad,
                    'valor_unitario' => $d->valor_unitario,
                    'precio_unitario' => $d->precio_unitario,
                    'valor_venta' => $d->valor_venta,
                    'igv' => $d->igv,
                    'total' => $d->total,
                    'tipo_afectacion_igv' => $d->tipo_afectacion_igv,
                    'costo_unitario' => $d->costo_unitario,
                ]);

                if ($devuelveMercaderia && $d->material_id && $origen->almacen_id) {
                    $this->inventario->aplicarMovimiento(
                        (int) $origen->almacen_id,
                        (int) $d->material_id,
                        TipoMovimientoInventario::AJUSTE,
                        (float) $d->cantidad,
                        $usuario,
                        false,
                        ComprobanteVenta::class,
                        $nota->id,
                        "Reingreso por nota de crédito {$nota->numero_completo}",
                    );
                    $costoDevuelto += round((float) $d->cantidad * (float) $d->costo_unitario, 2);
                }
            }

            if ($origen->estado_cobro === 'PENDIENTE') {
                $origen->update(['estado_cobro' => 'ANULADO_NC']);
            }

            $soloServicios = $origen->detalles->whereNotNull('material_id')->isEmpty();
            $fecha = $nota->fecha_emision->toDateString();
            $this->contabilidad->intentar(fn () => $this->contabilidad->asientoNotaCredito(
                $nota,
                (float) $nota->op_gravada,
                (float) $nota->igv,
                "Por la nota de crédito {$nota->numero_completo} que afecta a {$origen->numero_completo}",
                $fecha,
                $soloServicios,
            ));
            $this->contabilidad->intentar(fn () => $this->contabilidad->asientoDevolucionCosto(
                $nota,
                $costoDevuelto,
                "Por el reingreso de mercadería – {$nota->numero_completo}",
                $fecha,
            ));

            return $nota;
        });

        if (config('sunat.envio_inmediato')) {
            $this->enviarDespuesDeResponder($nota->id);
        }

        return $nota->load(['cliente', 'detalles', 'comprobanteReferencia']);
    }

    /**
     * Contingencia: el comprobante ya quedó emitido; el envío a SUNAT corre después de responder al usuario.
     * Si SUNAT no contesta, queda PENDIENTE/ERROR y se reenvía desde la Bandeja SUNAT o en la carga diaria.
     */
    private function enviarDespuesDeResponder(int $comprobanteId): void
    {
        dispatch(function () use ($comprobanteId): void {
            $comprobante = ComprobanteVenta::query()->find($comprobanteId);
            if ($comprobante && in_array($comprobante->estado_sunat, ['PENDIENTE', 'ERROR'], true)) {
                app(FacturacionElectronicaService::class)->enviarComprobante($comprobante);
            }
        })->afterResponse();
    }

    /**
     * Calcula valor de venta e IGV por línea a partir del precio unitario con IGV.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function calcularLineas(array $items): array
    {
        $tasa = (float) config('contabilidad.igv_tasa', 0.18);
        $materiales = Material::query()->whereIn('id', array_filter(array_column($items, 'material_id')))->get()->keyBy('id');

        return array_values(array_map(function (array $item) use ($tasa, $materiales): array {
            $cantidad = round((float) $item['cantidad'], 3);
            $precio = round((float) $item['precio_unitario'], 4);

            if ($cantidad <= 0 || $precio <= 0) {
                throw ValidationException::withMessages(['items' => 'Cantidad y precio deben ser mayores a cero.']);
            }

            $material = ! empty($item['material_id']) ? $materiales->get((int) $item['material_id']) : null;
            $total = round($cantidad * $precio, 2);
            $valorVenta = round($total / (1 + $tasa), 2);
            $igv = round($total - $valorVenta, 2);

            return [
                'material_id' => $material?->id,
                'codigo' => $material?->codigo ?? ($item['codigo'] ?? null),
                'descripcion' => trim((string) ($item['descripcion'] ?? '')) ?: ($material?->nombre ?? 'Servicio'),
                'unidad_sunat' => $item['unidad_sunat'] ?? ($material ? 'NIU' : 'ZZ'),
                'cantidad' => $cantidad,
                'valor_unitario' => round($precio / (1 + $tasa), 4),
                'precio_unitario' => $precio,
                'valor_venta' => $valorVenta,
                'igv' => $igv,
                'total' => $total,
                'tipo_afectacion_igv' => '10',
                'costo_unitario' => (float) ($material?->costo_referencial ?? 0),
            ];
        }, $items));
    }
}
