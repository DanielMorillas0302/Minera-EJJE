<?php

namespace App\Services;

use App\Enums\EstadoPago;
use App\Enums\TipoMovimientoFinanciero;
use App\Models\Finanzas\AsientoContable;
use App\Models\Finanzas\CuentaContable;
use App\Models\Finanzas\MovimientoFinanciero;
use App\Models\Logistica\OrdenCompra;
use App\Services\Logistica\CorrelativoService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Motor contable (Fase 9.5).
 *
 * Todos los asientos pasan por registrar(): valida Debe = Haber, numera con CorrelativoService
 * y evita duplicados por (documento origen, evento). Los esquemas siguen lo explicado por el docente:
 *  - Compra:   60 Compras + 40 IGV  /  42 Proveedores
 *  - Destino:  20 Mercaderías        /  61 Variación de existencias
 *  - Pago:     42 Proveedores        /  10 Banco
 *  - Venta:    12 Clientes           /  40 IGV + 70 Ventas
 *  - Costo:    69 Costo de ventas    /  20 Mercaderías
 *  - Cobranza: 10 Banco              /  12 Clientes
 */
class AsientoContableService
{
    public const EVENTO_MANUAL = 'MANUAL';

    public const EVENTO_COMPRA = 'COMPRA';

    public const EVENTO_DESTINO_COMPRA = 'DESTINO_COMPRA';

    public const EVENTO_PROVISION_GASTO = 'PROVISION_GASTO';

    public const EVENTO_INGRESO = 'INGRESO';

    public const EVENTO_PAGO = 'PAGO';

    public const EVENTO_VENTA = 'VENTA';

    public const EVENTO_COSTO_VENTA = 'COSTO_VENTA';

    public const EVENTO_COBRANZA = 'COBRANZA';

    public const EVENTO_EXTORNO = 'EXTORNO';

    public const EVENTO_NOTA_CREDITO = 'NOTA_CREDITO';

    public const EVENTO_DEVOLUCION_COSTO = 'DEVOLUCION_COSTO';

    public function __construct(
        private readonly CorrelativoService $correlativos,
    ) {}

    // ─────────────────────────── Núcleo ───────────────────────────

    /**
     * Registra un asiento. Lanza InvalidArgumentException si Debe ≠ Haber.
     * Si ya existe un asiento para (referencia, evento) lo devuelve sin duplicar.
     *
     * @param  array<string, mixed>  $cabecera  fecha_asiento, glosa_general, modulo_origen, evento?, referencia_tipo?, referencia_id?, asiento_origen_id?
     * @param  array<int, array{cuenta_contable_id: int, debe?: float|int|string, haber?: float|int|string, glosa_linea?: ?string, centro_costo_id?: ?int}>  $lineas
     */
    public function registrar(array $cabecera, array $lineas): AsientoContable
    {
        $lineas = array_values(array_filter($lineas, fn ($l) => round((float) ($l['debe'] ?? 0), 2) > 0 || round((float) ($l['haber'] ?? 0), 2) > 0));

        if (count($lineas) < 2) {
            throw new InvalidArgumentException('Un asiento contable requiere al menos dos líneas con importe.');
        }

        $totalDebe = round(array_sum(array_map(fn ($l) => (float) ($l['debe'] ?? 0), $lineas)), 2);
        $totalHaber = round(array_sum(array_map(fn ($l) => (float) ($l['haber'] ?? 0), $lineas)), 2);

        if (bccomp(number_format($totalDebe, 2, '.', ''), number_format($totalHaber, 2, '.', ''), 2) !== 0) {
            throw new InvalidArgumentException("El asiento contable no está cuadrado. Total Debe: {$totalDebe}, Total Haber: {$totalHaber}");
        }

        $evento = $cabecera['evento'] ?? null;
        $refTipo = $cabecera['referencia_tipo'] ?? null;
        $refId = $cabecera['referencia_id'] ?? null;

        if ($evento && $refTipo && $refId) {
            $existente = $this->buscar($refTipo, (int) $refId, $evento);
            if ($existente) {
                return $existente;
            }
        }

        $fecha = isset($cabecera['fecha_asiento']) ? Carbon::parse($cabecera['fecha_asiento']) : Carbon::today();

        return DB::transaction(function () use ($cabecera, $lineas, $fecha, $totalDebe, $totalHaber, $evento, $refTipo, $refId): AsientoContable {
            $asiento = AsientoContable::create([
                'numero_asiento' => $this->siguienteNumero($fecha),
                'fecha_asiento' => $fecha,
                'periodo' => $fecha->format('Y-m'),
                'glosa_general' => $cabecera['glosa_general'],
                'modulo_origen' => $cabecera['modulo_origen'] ?? 'MANUAL',
                'evento' => $evento,
                'referencia_tipo' => $refTipo,
                'referencia_id' => $refId,
                'asiento_origen_id' => $cabecera['asiento_origen_id'] ?? null,
                'total_debe' => $totalDebe,
                'total_haber' => $totalHaber,
                'estado' => 'CUADRADO',
            ]);

            foreach ($lineas as $linea) {
                $asiento->detalles()->create([
                    'cuenta_contable_id' => $linea['cuenta_contable_id'],
                    'glosa_linea' => $linea['glosa_linea'] ?? $asiento->glosa_general,
                    'debe' => round((float) ($linea['debe'] ?? 0), 2),
                    'haber' => round((float) ($linea['haber'] ?? 0), 2),
                    'centro_costo_id' => $linea['centro_costo_id'] ?? null,
                ]);
            }

            return $asiento->load('detalles.cuentaContable');
        });
    }

    public function buscar(string $referenciaTipo, int $referenciaId, string $evento): ?AsientoContable
    {
        return AsientoContable::query()
            ->where('referencia_tipo', $referenciaTipo)
            ->where('referencia_id', $referenciaId)
            ->where('evento', $evento)
            ->first();
    }

    /**
     * Cuenta contable por rol (config/contabilidad.php) o por código explícito.
     */
    public function cuenta(string $rolOCodigo): CuentaContable
    {
        $codigo = config("contabilidad.cuentas.{$rolOCodigo}", $rolOCodigo);
        $cuenta = CuentaContable::query()->where('codigo', $codigo)->where('activo', true)->first();

        if (! $cuenta) {
            throw new InvalidArgumentException("No existe la cuenta contable {$codigo} ({$rolOCodigo}). Ejecute `php artisan cargar_semilla`.");
        }

        return $cuenta;
    }

    /**
     * Correlativo anual ASI-AAAA-NNNN atómico; salta números ya usados por asientos anteriores.
     */
    public function siguienteNumero(?Carbon $fecha = null): string
    {
        $anio = ($fecha ?? Carbon::today())->year;

        do {
            $numero = $this->correlativos->siguienteCodigo('ASI', $anio);
        } while (AsientoContable::withTrashed()->where('numero_asiento', $numero)->exists());

        return $numero;
    }

    /**
     * @deprecated Usar siguienteNumero(). Se mantiene por compatibilidad.
     */
    public function generarNumeroCorrelativo(?Carbon $fecha = null): string
    {
        return $this->siguienteNumero($fecha);
    }

    /**
     * Extorno: asiento espejo (Debe ↔ Haber) del asiento original.
     */
    public function extornar(AsientoContable $asiento, string $motivo, ?Carbon $fecha = null): AsientoContable
    {
        $asiento->loadMissing('detalles');

        return $this->registrar([
            'fecha_asiento' => $fecha ?? Carbon::today(),
            'glosa_general' => "Extorno de {$asiento->numero_asiento}: {$motivo}",
            'modulo_origen' => $asiento->modulo_origen,
            'evento' => self::EVENTO_EXTORNO,
            'referencia_tipo' => AsientoContable::class,
            'referencia_id' => $asiento->id,
            'asiento_origen_id' => $asiento->id,
        ], $asiento->detalles->map(fn ($d) => [
            'cuenta_contable_id' => $d->cuenta_contable_id,
            'debe' => (float) $d->haber,
            'haber' => (float) $d->debe,
            'glosa_linea' => 'Extorno: '.$d->glosa_linea,
            'centro_costo_id' => $d->centro_costo_id,
        ])->all());
    }

    /**
     * Extorna todos los asientos (no extornados) de un documento origen.
     */
    public function extornarReferencia(Model $documento, string $motivo): int
    {
        $asientos = AsientoContable::query()
            ->where('referencia_tipo', $documento::class)
            ->where('referencia_id', $documento->getKey())
            ->get();

        $total = 0;
        foreach ($asientos as $asiento) {
            if (! $this->buscar(AsientoContable::class, $asiento->id, self::EVENTO_EXTORNO)) {
                $this->extornar($asiento, $motivo);
                $total++;
            }
        }

        return $total;
    }

    /**
     * Ejecuta un evento contable sin interrumpir la operación de negocio si falta configuración
     * (p. ej. plan de cuentas no sembrado). El problema queda registrado en el log.
     *
     * @template T
     *
     * @param  callable(): T  $evento
     * @return T|null
     */
    public function intentar(callable $evento): mixed
    {
        try {
            return $evento();
        } catch (InvalidArgumentException $e) {
            report($e);

            return null;
        }
    }

    // ─────────────────────────── Compras ───────────────────────────

    /**
     * Asiento de compra (60 / 40 / 42) y su destino (20 / 61) al recepcionar con factura del proveedor.
     * La referencia es la cuenta por pagar generada en la recepción.
     *
     * @return array{compra: AsientoContable, destino: AsientoContable}
     */
    public function asientoCompra(MovimientoFinanciero $cuentaPorPagar, ?OrdenCompra $orden = null): array
    {
        $orden ??= $cuentaPorPagar->orden_compra_id ? OrdenCompra::with('proveedor')->find($cuentaPorPagar->orden_compra_id) : null;
        $total = round((float) $cuentaPorPagar->monto, 2);
        [$valor, $igv] = $this->separarIgv($total);
        $fecha = $cuentaPorPagar->fecha ? Carbon::parse($cuentaPorPagar->fecha) : Carbon::today();
        $proveedor = $cuentaPorPagar->proveedor?->razon_social ?? $orden?->proveedor?->razon_social ?? 'proveedor';
        $documento = trim(($cuentaPorPagar->comprobante_tipo?->value ?? 'FACTURA').' '.($cuentaPorPagar->comprobante_numero ?? ''));
        $cc = $cuentaPorPagar->centro_costo_id;
        $codigoOc = $orden?->codigo ? " OC {$orden->codigo}" : '';

        $compra = $this->registrar([
            'fecha_asiento' => $fecha,
            'glosa_general' => "Por la compra{$codigoOc} a {$proveedor} – {$documento}",
            'modulo_origen' => 'LOGISTICA',
            'evento' => self::EVENTO_COMPRA,
            'referencia_tipo' => MovimientoFinanciero::class,
            'referencia_id' => $cuentaPorPagar->id,
        ], [
            ['cuenta_contable_id' => $this->cuenta('compras')->id, 'debe' => $valor, 'glosa_linea' => 'Valor de compra', 'centro_costo_id' => $cc],
            ['cuenta_contable_id' => $this->cuenta('igv')->id, 'debe' => $igv, 'glosa_linea' => 'IGV crédito fiscal 18%', 'centro_costo_id' => $cc],
            ['cuenta_contable_id' => $this->cuenta('proveedores')->id, 'haber' => $total, 'glosa_linea' => "Factura por pagar a {$proveedor}", 'centro_costo_id' => $cc],
        ]);

        $destino = $this->registrar([
            'fecha_asiento' => $fecha,
            'glosa_general' => "Por el ingreso al almacén de la compra{$codigoOc}",
            'modulo_origen' => 'LOGISTICA',
            'evento' => self::EVENTO_DESTINO_COMPRA,
            'referencia_tipo' => MovimientoFinanciero::class,
            'referencia_id' => $cuentaPorPagar->id,
        ], [
            ['cuenta_contable_id' => $this->cuenta('mercaderias')->id, 'debe' => $valor, 'glosa_linea' => 'Mercaderías ingresadas a almacén', 'centro_costo_id' => $cc],
            ['cuenta_contable_id' => $this->cuenta('variacion_existencias')->id, 'haber' => $valor, 'glosa_linea' => 'Variación de existencias', 'centro_costo_id' => $cc],
        ]);

        return ['compra' => $compra, 'destino' => $destino];
    }

    /**
     * Provisión de un gasto directo (sin OC): 6x Gasto + 40 IGV / 42 Proveedores.
     * La cuenta de gasto sale de la categoría; si no tiene, de la configuración.
     */
    public function asientoProvisionGasto(MovimientoFinanciero $movimiento): AsientoContable
    {
        $movimiento->loadMissing(['categoria.cuentaContable', 'proveedor']);
        $total = round((float) $movimiento->monto, 2);
        $conIgv = in_array($movimiento->comprobante_tipo?->value, ['FACTURA'], true);
        [$valor, $igv] = $conIgv ? $this->separarIgv($total) : [$total, 0.0];
        $cuentaGasto = $movimiento->categoria?->cuentaContable ?? $this->cuenta('gasto_por_defecto');
        $cc = $movimiento->centro_costo_id;

        return $this->registrar([
            'fecha_asiento' => $movimiento->fecha ?? Carbon::today(),
            'glosa_general' => "Por {$movimiento->concepto} – {$movimiento->comprobante_tipo?->value} {$movimiento->comprobante_numero}",
            'modulo_origen' => 'FINANZAS',
            'evento' => self::EVENTO_PROVISION_GASTO,
            'referencia_tipo' => MovimientoFinanciero::class,
            'referencia_id' => $movimiento->id,
        ], [
            ['cuenta_contable_id' => $cuentaGasto->id, 'debe' => $valor, 'glosa_linea' => "Gasto: {$movimiento->concepto}", 'centro_costo_id' => $cc],
            ['cuenta_contable_id' => $this->cuenta('igv')->id, 'debe' => $igv, 'glosa_linea' => 'IGV crédito fiscal 18%', 'centro_costo_id' => $cc],
            ['cuenta_contable_id' => $this->cuenta('proveedores')->id, 'haber' => $total, 'glosa_linea' => 'Cuenta por pagar '.($movimiento->proveedor?->razon_social ?? ''), 'centro_costo_id' => $cc],
        ]);
    }

    /**
     * Pago de una cuenta por pagar: 42 Proveedores / 10 Banco.
     */
    public function asientoPago(MovimientoFinanciero $movimiento): AsientoContable
    {
        $total = round((float) $movimiento->monto, 2);
        $cc = $movimiento->centro_costo_id;

        return $this->registrar([
            'fecha_asiento' => $movimiento->fecha_pago ?? $movimiento->fecha ?? Carbon::today(),
            'glosa_general' => "Por el pago de {$movimiento->concepto}",
            'modulo_origen' => 'FINANZAS',
            'evento' => self::EVENTO_PAGO,
            'referencia_tipo' => MovimientoFinanciero::class,
            'referencia_id' => $movimiento->id,
        ], [
            ['cuenta_contable_id' => $this->cuenta('proveedores')->id, 'debe' => $total, 'glosa_linea' => 'Cancelación de la obligación', 'centro_costo_id' => $cc],
            ['cuenta_contable_id' => $this->cuenta('banco')->id, 'haber' => $total, 'glosa_linea' => 'Salida de banco', 'centro_costo_id' => $cc],
        ]);
    }

    /**
     * Ingreso de tesorería registrado directamente (no proveniente de un comprobante de venta): 10 / 7x.
     */
    public function asientoIngreso(MovimientoFinanciero $movimiento): AsientoContable
    {
        $movimiento->loadMissing('categoria.cuentaContable');
        $total = round((float) $movimiento->monto, 2);
        $cuentaIngreso = $movimiento->categoria?->cuentaContable ?? $this->cuenta('ingreso_por_defecto');
        $cc = $movimiento->centro_costo_id;

        return $this->registrar([
            'fecha_asiento' => $movimiento->fecha ?? Carbon::today(),
            'glosa_general' => "Por el ingreso: {$movimiento->concepto}",
            'modulo_origen' => 'FINANZAS',
            'evento' => self::EVENTO_INGRESO,
            'referencia_tipo' => MovimientoFinanciero::class,
            'referencia_id' => $movimiento->id,
        ], [
            ['cuenta_contable_id' => $this->cuenta('banco')->id, 'debe' => $total, 'glosa_linea' => 'Ingreso a banco', 'centro_costo_id' => $cc],
            ['cuenta_contable_id' => $cuentaIngreso->id, 'haber' => $total, 'glosa_linea' => $movimiento->concepto, 'centro_costo_id' => $cc],
        ]);
    }

    /**
     * Contabiliza un movimiento financiero según su tipo y estado (gancho de FinanzasService).
     * Un egreso vinculado a una OC ya fue provisionado en la recepción: solo genera el pago.
     *
     * @return list<AsientoContable>
     */
    public function contabilizarMovimiento(MovimientoFinanciero $movimiento): array
    {
        $asientos = [];

        if ($movimiento->tipo === TipoMovimientoFinanciero::INGRESO) {
            return [$this->asientoIngreso($movimiento)];
        }

        if (! $movimiento->orden_compra_id) {
            $asientos[] = $this->asientoProvisionGasto($movimiento);
        }

        if ($movimiento->estado_pago === EstadoPago::PAGADO) {
            $asientos[] = $this->asientoPago($movimiento);
        }

        return $asientos;
    }

    // ─────────────────────────── Ventas ───────────────────────────

    /**
     * Asiento de venta: 12 Clientes / 40 IGV + 70 Ventas.
     * Ejemplo del docente: venta de S/ 2,360 → 70: 2,000.00 · 40: 360.00 · 12: 2,360.00.
     */
    public function asientoVenta(Model $comprobante, float $valorVenta, float $igv, string $glosa, ?string $fecha = null, bool $esServicio = false): AsientoContable
    {
        $total = round($valorVenta + $igv, 2);

        return $this->registrar([
            'fecha_asiento' => $fecha ?? Carbon::today(),
            'glosa_general' => $glosa,
            'modulo_origen' => 'VENTAS',
            'evento' => self::EVENTO_VENTA,
            'referencia_tipo' => $comprobante::class,
            'referencia_id' => $comprobante->getKey(),
        ], [
            ['cuenta_contable_id' => $this->cuenta('clientes')->id, 'debe' => $total, 'glosa_linea' => 'Precio de venta (cliente)'],
            ['cuenta_contable_id' => $this->cuenta('igv')->id, 'haber' => round($igv, 2), 'glosa_linea' => 'IGV débito fiscal 18%'],
            ['cuenta_contable_id' => $this->cuenta($esServicio ? 'ventas_servicios' : 'ventas')->id, 'haber' => round($valorVenta, 2), 'glosa_linea' => 'Valor de venta'],
        ]);
    }

    /**
     * Costo de la mercadería vendida: 69 Costo de ventas / 20 Mercaderías.
     */
    public function asientoCostoVenta(Model $comprobante, float $costo, string $glosa, ?string $fecha = null): ?AsientoContable
    {
        if (round($costo, 2) <= 0) {
            return null;
        }

        return $this->registrar([
            'fecha_asiento' => $fecha ?? Carbon::today(),
            'glosa_general' => $glosa,
            'modulo_origen' => 'VENTAS',
            'evento' => self::EVENTO_COSTO_VENTA,
            'referencia_tipo' => $comprobante::class,
            'referencia_id' => $comprobante->getKey(),
        ], [
            ['cuenta_contable_id' => $this->cuenta('costo_ventas')->id, 'debe' => round($costo, 2), 'glosa_linea' => 'Costo de la mercadería vendida'],
            ['cuenta_contable_id' => $this->cuenta('mercaderias')->id, 'haber' => round($costo, 2), 'glosa_linea' => 'Salida de mercadería del almacén'],
        ]);
    }

    /**
     * Nota de crédito: revierte la venta → 70 Ventas + 40 IGV / 12 Clientes.
     */
    public function asientoNotaCredito(Model $nota, float $valorVenta, float $igv, string $glosa, ?string $fecha = null, bool $esServicio = false): AsientoContable
    {
        $total = round($valorVenta + $igv, 2);

        return $this->registrar([
            'fecha_asiento' => $fecha ?? Carbon::today(),
            'glosa_general' => $glosa,
            'modulo_origen' => 'VENTAS',
            'evento' => self::EVENTO_NOTA_CREDITO,
            'referencia_tipo' => $nota::class,
            'referencia_id' => $nota->getKey(),
        ], [
            ['cuenta_contable_id' => $this->cuenta($esServicio ? 'ventas_servicios' : 'ventas')->id, 'debe' => round($valorVenta, 2), 'glosa_linea' => 'Reversión del valor de venta'],
            ['cuenta_contable_id' => $this->cuenta('igv')->id, 'debe' => round($igv, 2), 'glosa_linea' => 'Reversión del IGV débito fiscal'],
            ['cuenta_contable_id' => $this->cuenta('clientes')->id, 'haber' => $total, 'glosa_linea' => 'Disminución de la cuenta del cliente'],
        ]);
    }

    /**
     * Devolución de mercadería por nota de crédito: 20 Mercaderías / 69 Costo de ventas.
     */
    public function asientoDevolucionCosto(Model $nota, float $costo, string $glosa, ?string $fecha = null): ?AsientoContable
    {
        if (round($costo, 2) <= 0) {
            return null;
        }

        return $this->registrar([
            'fecha_asiento' => $fecha ?? Carbon::today(),
            'glosa_general' => $glosa,
            'modulo_origen' => 'VENTAS',
            'evento' => self::EVENTO_DEVOLUCION_COSTO,
            'referencia_tipo' => $nota::class,
            'referencia_id' => $nota->getKey(),
        ], [
            ['cuenta_contable_id' => $this->cuenta('mercaderias')->id, 'debe' => round($costo, 2), 'glosa_linea' => 'Reingreso de mercadería devuelta'],
            ['cuenta_contable_id' => $this->cuenta('costo_ventas')->id, 'haber' => round($costo, 2), 'glosa_linea' => 'Reversión del costo de ventas'],
        ]);
    }

    /**
     * Cobranza del comprobante: 10 Banco / 12 Clientes.
     */
    public function asientoCobranza(Model $comprobante, float $total, string $glosa, ?string $fecha = null): AsientoContable
    {
        return $this->registrar([
            'fecha_asiento' => $fecha ?? Carbon::today(),
            'glosa_general' => $glosa,
            'modulo_origen' => 'VENTAS',
            'evento' => self::EVENTO_COBRANZA,
            'referencia_tipo' => $comprobante::class,
            'referencia_id' => $comprobante->getKey(),
        ], [
            ['cuenta_contable_id' => $this->cuenta('banco')->id, 'debe' => round($total, 2), 'glosa_linea' => 'Cobro al cliente'],
            ['cuenta_contable_id' => $this->cuenta('clientes')->id, 'haber' => round($total, 2), 'glosa_linea' => 'Cancelación de la cuenta por cobrar'],
        ]);
    }

    // ─────────────────────────── Compatibilidad / manual ───────────────────────────

    /**
     * Registro de asiento contable manual con validación de balance.
     *
     * @param  array<string, mixed>  $datosCabecera
     * @param  array<int, array<string, mixed>>  $lineas
     */
    public function crearAsientoManual(array $datosCabecera, array $lineas): AsientoContable
    {
        return $this->registrar([
            'fecha_asiento' => $datosCabecera['fecha_asiento'] ?? Carbon::today(),
            'glosa_general' => $datosCabecera['glosa_general'],
            'modulo_origen' => $datosCabecera['modulo_origen'] ?? 'MANUAL',
            'evento' => null,
            'referencia_tipo' => $datosCabecera['referencia_tipo'] ?? null,
            'referencia_id' => $datosCabecera['referencia_id'] ?? null,
        ], $lineas);
    }

    /**
     * Compatibilidad con la Fase anterior (semillas): contabiliza un movimiento financiero.
     */
    public function generarDesdeMovimiento(MovimientoFinanciero $movimiento): AsientoContable
    {
        $asientos = $this->contabilizarMovimiento($movimiento);

        return $asientos[0];
    }

    /**
     * Compatibilidad: provisión de una OC completa (60 / 40 / 42) referida a la propia OC.
     */
    public function generarDesdeOrdenCompra(OrdenCompra $ordenCompra): AsientoContable
    {
        $ordenCompra->loadMissing('proveedor');
        $subtotal = round((float) $ordenCompra->subtotal, 2);
        $igv = round((float) $ordenCompra->igv, 2);
        $total = round($subtotal + $igv, 2);

        return $this->registrar([
            'fecha_asiento' => $ordenCompra->fecha ?? Carbon::today(),
            'glosa_general' => "Provisión de Orden de Compra {$ordenCompra->codigo} – {$ordenCompra->proveedor?->razon_social}",
            'modulo_origen' => 'LOGISTICA',
            'evento' => self::EVENTO_COMPRA,
            'referencia_tipo' => OrdenCompra::class,
            'referencia_id' => $ordenCompra->id,
        ], [
            ['cuenta_contable_id' => $this->cuenta('compras')->id, 'debe' => $subtotal, 'glosa_linea' => "Compras OC {$ordenCompra->codigo}"],
            ['cuenta_contable_id' => $this->cuenta('igv')->id, 'debe' => $igv, 'glosa_linea' => 'IGV crédito fiscal 18%'],
            ['cuenta_contable_id' => $this->cuenta('proveedores')->id, 'haber' => $total, 'glosa_linea' => "Factura por pagar a {$ordenCompra->proveedor?->razon_social}"],
        ]);
    }

    /**
     * Separa un importe con IGV en [valor, igv] redondeados para que sumen exactamente el total.
     *
     * @return array{0: float, 1: float}
     */
    public function separarIgv(float $total): array
    {
        $tasa = (float) config('contabilidad.igv_tasa', 0.18);
        $valor = round($total / (1 + $tasa), 2);

        return [$valor, round($total - $valor, 2)];
    }
}
