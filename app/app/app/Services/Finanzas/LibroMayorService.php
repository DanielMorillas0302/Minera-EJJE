<?php

namespace App\Services\Finanzas;

use App\Models\Finanzas\CuentaContable;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fase 9.5 – Libro mayor por cuenta y balance de comprobación (sumas y saldos).
 * Toma todas las líneas de asientos vigentes (los extornos se compensan solos).
 */
class LibroMayorService
{
    /**
     * Balance de comprobación entre dos fechas.
     *
     * @return array{cuentas: Collection<int, array<string, mixed>>, totales: array<string, float>, cuadra: bool}
     */
    public function balanceComprobacion(Carbon $desde, Carbon $hasta): array
    {
        $anteriores = $this->sumasPorCuenta(null, $desde->copy()->subDay());
        $periodo = $this->sumasPorCuenta($desde, $hasta);

        $ids = $anteriores->keys()->merge($periodo->keys())->unique();
        $cuentas = CuentaContable::query()->whereIn('id', $ids)->orderBy('codigo')->get();

        $filas = $cuentas->map(function (CuentaContable $c) use ($anteriores, $periodo): array {
            $ant = $anteriores->get($c->id);
            $per = $periodo->get($c->id);
            $saldoAnterior = round((float) ($ant->debe ?? 0) - (float) ($ant->haber ?? 0), 2);
            $debe = round((float) ($per->debe ?? 0), 2);
            $haber = round((float) ($per->haber ?? 0), 2);
            $saldo = round($saldoAnterior + $debe - $haber, 2);

            return [
                'cuenta_id' => $c->id,
                'codigo' => $c->codigo,
                'nombre' => $c->nombre,
                'tipo' => $c->tipo,
                'saldo_anterior' => $saldoAnterior,
                'debe' => $debe,
                'haber' => $haber,
                'saldo_deudor' => $saldo > 0 ? $saldo : 0.0,
                'saldo_acreedor' => $saldo < 0 ? abs($saldo) : 0.0,
            ];
        })->values();

        $totales = [
            'debe' => round($filas->sum('debe'), 2),
            'haber' => round($filas->sum('haber'), 2),
            'saldo_deudor' => round($filas->sum('saldo_deudor'), 2),
            'saldo_acreedor' => round($filas->sum('saldo_acreedor'), 2),
        ];

        return [
            'cuentas' => $filas,
            'totales' => $totales,
            'cuadra' => bccomp((string) $totales['debe'], (string) $totales['haber'], 2) === 0
                && bccomp((string) $totales['saldo_deudor'], (string) $totales['saldo_acreedor'], 2) === 0,
        ];
    }

    /**
     * Libro mayor de una cuenta: saldo anterior, movimientos con saldo acumulado y saldo final.
     *
     * @return array<string, mixed>
     */
    public function mayorDeCuenta(CuentaContable $cuenta, Carbon $desde, Carbon $hasta): array
    {
        $anterior = $this->sumasPorCuenta(null, $desde->copy()->subDay())->get($cuenta->id);
        $saldo = round((float) ($anterior->debe ?? 0) - (float) ($anterior->haber ?? 0), 2);
        $saldoAnterior = $saldo;

        $lineas = DB::table('asiento_contable_detalles as d')
            ->join('asientos_contables as a', 'a.id', '=', 'd.asiento_contable_id')
            ->leftJoin('centros_costo as cc', 'cc.id', '=', 'd.centro_costo_id')
            ->where('d.cuenta_contable_id', $cuenta->id)
            ->whereNull('a.eliminado_en')
            ->whereNull('d.eliminado_en')
            ->whereBetween('a.fecha_asiento', [$desde->toDateString(), $hasta->toDateString()])
            ->orderBy('a.fecha_asiento')
            ->orderBy('a.id')
            ->orderBy('d.id')
            ->get(['a.id as asiento_id', 'a.numero_asiento', 'a.fecha_asiento', 'a.glosa_general', 'a.modulo_origen', 'd.glosa_linea', 'd.debe', 'd.haber', 'cc.nombre as centro_costo'])
            ->map(function ($l) use (&$saldo): array {
                $saldo = round($saldo + (float) $l->debe - (float) $l->haber, 2);

                return [
                    'asiento_id' => $l->asiento_id,
                    'numero_asiento' => $l->numero_asiento,
                    'fecha' => Carbon::parse($l->fecha_asiento)->format('Y-m-d'),
                    'glosa' => $l->glosa_linea ?: $l->glosa_general,
                    'modulo' => $l->modulo_origen,
                    'centro_costo' => $l->centro_costo,
                    'debe' => round((float) $l->debe, 2),
                    'haber' => round((float) $l->haber, 2),
                    'saldo' => $saldo,
                ];
            });

        return [
            'cuenta' => ['id' => $cuenta->id, 'codigo' => $cuenta->codigo, 'nombre' => $cuenta->nombre, 'tipo' => $cuenta->tipo],
            'saldo_anterior' => $saldoAnterior,
            'lineas' => $lineas->values(),
            'total_debe' => round($lineas->sum('debe'), 2),
            'total_haber' => round($lineas->sum('haber'), 2),
            'saldo_final' => $saldo,
        ];
    }

    /**
     * @return Collection<int, object{cuenta_contable_id: int, debe: float, haber: float}>
     */
    private function sumasPorCuenta(?Carbon $desde, Carbon $hasta): Collection
    {
        return DB::table('asiento_contable_detalles as d')
            ->join('asientos_contables as a', 'a.id', '=', 'd.asiento_contable_id')
            ->whereNull('a.eliminado_en')
            ->whereNull('d.eliminado_en')
            ->when($desde, fn ($q) => $q->where('a.fecha_asiento', '>=', $desde->toDateString()))
            ->where('a.fecha_asiento', '<=', $hasta->toDateString())
            ->groupBy('d.cuenta_contable_id')
            ->selectRaw('d.cuenta_contable_id, COALESCE(SUM(d.debe),0) as debe, COALESCE(SUM(d.haber),0) as haber')
            ->get()
            ->keyBy('cuenta_contable_id');
    }
}
