<?php

namespace App\Services\Core;

use App\Enums\EstadoEnvio;
use App\Enums\EstadoPago;
use App\Enums\EstadoRequerimiento;
use App\Enums\EstadoTrabajador;
use App\Enums\NivelNotificacion;
use App\Enums\RolUsuario;
use App\Enums\TipoMovimientoFinanciero;
use App\Enums\TipoMovimientoPersonal;
use App\Enums\TipoNotificacion;
use App\Models\Core\NotificacionSistema;
use App\Models\Finanzas\MovimientoFinanciero;
use App\Models\Finanzas\Presupuesto;
use App\Models\Logistica\Conductor;
use App\Models\Logistica\Envio;
use App\Models\Logistica\Requerimiento;
use App\Models\Logistica\StockAlmacen;
use App\Models\Logistica\Vehiculo;
use App\Models\Rrhh\ExamenOcupacional;
use App\Models\Rrhh\MovimientoPersonal;
use App\Models\Rrhh\Trabajador;
use App\Models\User;
use App\Models\Ventas\ComprobanteVenta;
use App\Services\Finanzas\FinanzasService;
use App\Services\Logistica\RequerimientoService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;

class NotificacionService
{
    public function __construct(
        private readonly ?FinanzasService $finanzasService = null,
    ) {}

    /**
     * Registra una notificación en el sistema.
     */
    public function crearNotificacion(
        TipoNotificacion $tipo,
        string $modulo,
        NivelNotificacion $nivel,
        string $titulo,
        string $mensaje,
        ?string $urlAccion = null,
        ?int $usuarioId = null,
        ?string $rolDestinatario = null,
    ): NotificacionSistema {
        return NotificacionSistema::create([
            'tipo' => $tipo,
            'modulo' => $modulo,
            'nivel' => $nivel,
            'titulo' => $titulo,
            'mensaje' => $mensaje,
            'url_accion' => $urlAccion,
            'usuario_id' => $usuarioId,
            'rol_destinatario' => $rolDestinatario,
            'leida' => false,
            'activo' => true,
        ]);
    }

    /**
     * Escanea el sistema y sincroniza alertas automáticas operativas.
     */
    public function sincronizarAlertasAutomaticas(): int
    {
        $hoy = Carbon::now()->toDateString();
        $en30Dias = Carbon::now()->addDays(30)->toDateString();
        $contadorNuevas = 0;

        // Alertas vigentes de estos tipos (sin leer o creadas hoy), en una sola consulta. Antes solo se miraban
        // las de hoy y una alerta sin leer se duplicaba cada día (plan 6.1: no se duplican las no leídas).
        $creadasHoy = $this->clavesExistentes(
            [TipoNotificacion::EXAMEN_POR_VENCER, TipoNotificacion::STOCK_CRITICO, TipoNotificacion::ENVIO_RETRASADO],
            soloNoLeidasOHoy: true,
        );
        $existeHoy = function (TipoNotificacion $tipo, string $titulo) use (&$creadasHoy): bool {
            $clave = $tipo->value.'|'.$titulo;
            if (isset($creadasHoy[$clave])) {
                return true;
            }
            $creadasHoy[$clave] = true; // la que se va a crear ahora

            return false;
        };

        // 1. Alertas de Salud (RR.HH.)
        $examenesPorVencer = ExamenOcupacional::query()
            ->whereNull('eliminado_en')
            ->whereDate('fecha_vencimiento', '>=', $hoy)->whereDate('fecha_vencimiento', '<=', $en30Dias)
            ->whereHas('trabajador', fn ($q) => $q->where('estado', EstadoTrabajador::ACTIVO->value))
            ->with('trabajador')
            ->get();

        foreach ($examenesPorVencer as $emo) {
            $titulo = "EMO por vencer: {$emo->trabajador?->nombres} {$emo->trabajador?->apellidos}";
            $existe = $existeHoy(TipoNotificacion::EXAMEN_POR_VENCER, $titulo);

            if (! $existe) {
                $this->crearNotificacion(
                    TipoNotificacion::EXAMEN_POR_VENCER,
                    'rrhh',
                    NivelNotificacion::ADVERTENCIA,
                    $titulo,
                    "El examen médico ocupacional vence el {$emo->fecha_vencimiento->format('d/m/Y')}. Programa su renovación.",
                    "/rrhh/trabajadores/{$emo->trabajador_id}",
                    null,
                    RolUsuario::RRHH_JEFE->value,
                );
                $contadorNuevas++;
            }
        }

        // 2. Alertas de Stock Crítico (Logística)
        $stocksBajos = StockAlmacen::query()
            ->join('materiales', 'stock_almacenes.material_id', '=', 'materiales.id')
            ->whereNull('stock_almacenes.eliminado_en')
            ->whereNull('materiales.eliminado_en')
            ->whereRaw('stock_almacenes.cantidad <= materiales.stock_minimo')
            ->with(['almacen', 'material'])
            ->get();

        foreach ($stocksBajos as $stock) {
            $titulo = "Stock crítico: {$stock->material?->nombre}";
            $existe = $existeHoy(TipoNotificacion::STOCK_CRITICO, $titulo);

            if (! $existe) {
                $this->crearNotificacion(
                    TipoNotificacion::STOCK_CRITICO,
                    'logistica',
                    NivelNotificacion::URGENTE,
                    $titulo,
                    "Stock actual: {$stock->cantidad} (mínimo de seguridad: {$stock->material?->stock_minimo}) en {$stock->almacen?->nombre}.",
                    '/logistica/kardex',
                    null,
                    RolUsuario::LOGISTICA_JEFE->value,
                );
                $contadorNuevas++;
            }
        }

        // 3. Envíos retrasados (Logística)
        $enviosRetrasados = Envio::query()
            ->whereNull('eliminado_en')
            ->where('estado', EstadoEnvio::EN_TRANSITO->value)
            ->whereDate('fecha_estimada_llegada', '<', $hoy)
            ->with(['almacenOrigen', 'almacenDestino'])
            ->get();

        foreach ($enviosRetrasados as $envio) {
            $titulo = "Envío retrasado: {$envio->codigo}";
            $existe = $existeHoy(TipoNotificacion::ENVIO_RETRASADO, $titulo);

            if (! $existe) {
                $this->crearNotificacion(
                    TipoNotificacion::ENVIO_RETRASADO,
                    'logistica',
                    NivelNotificacion::URGENTE,
                    $titulo,
                    "El despacho hacia {$envio->almacenDestino?->nombre} tenía fecha prevista {$envio->fecha_estimada_llegada?->format('d/m/Y')}.",
                    "/logistica/envios/{$envio->id}",
                    null,
                    RolUsuario::LOGISTICA_JEFE->value,
                );
                $contadorNuevas++;
            }
        }

        // Fase 9.7: alertas de exámenes vencidos, requerimientos, cuentas, presupuesto, flota, retornos y SUNAT
        $contadorNuevas += $this->sincronizarAlertasFase9();

        return $contadorNuevas;
    }

    /**
     * Fase 9.7 – Alertas adicionales. Cada alerta se crea una sola vez mientras siga sin leer (o una vez al día).
     */
    public function sincronizarAlertasFase9(): int
    {
        $hoy = Carbon::today();
        $nuevas = 0;

        // Alertas vigentes (sin leer o creadas hoy) de los tipos de esta fase, cargadas en una sola consulta.
        $vigentes = $this->clavesExistentes([
            TipoNotificacion::EXAMEN_VENCIDO, TipoNotificacion::REQUERIMIENTO_URGENTE, TipoNotificacion::REQUERIMIENTO_SIN_OC,
            TipoNotificacion::CUENTA_VENCIDA, TipoNotificacion::PRESUPUESTO_SOBREGIRADO, TipoNotificacion::DOCUMENTO_FLOTA_POR_VENCER,
            TipoNotificacion::RETORNO_PENDIENTE, TipoNotificacion::SUNAT_PENDIENTE, TipoNotificacion::SUNAT_RECHAZADO,
        ], soloNoLeidasOHoy: true);

        $alerta = function (TipoNotificacion $tipo, string $modulo, NivelNotificacion $nivel, string $titulo, string $mensaje, ?string $url, string $rol) use (&$nuevas, &$vigentes): void {
            $clave = $tipo->value.'|'.$titulo;
            if (isset($vigentes[$clave])) {
                return;
            }

            $this->crearNotificacion($tipo, $modulo, $nivel, $titulo, $mensaje, $url, null, $rol);
            $vigentes[$clave] = true;
            $nuevas++;
        };

        // 1. EMO vencido de trabajador activo (solo el último examen de cada trabajador)
        $ultimos = ExamenOcupacional::query()
            ->selectRaw('trabajador_id, MAX(fecha_vencimiento) as vence')
            ->whereNull('eliminado_en')
            ->groupBy('trabajador_id')
            ->havingRaw('MAX(fecha_vencimiento) < ?', [$hoy->toDateString()])
            ->get();
        $trabajadores = Trabajador::query()
            ->whereIn('id', $ultimos->pluck('trabajador_id'))
            ->where('estado', EstadoTrabajador::ACTIVO->value)
            ->get()
            ->keyBy('id');
        foreach ($ultimos as $u) {
            $t = $trabajadores->get($u->trabajador_id);
            if (! $t) {
                continue;
            }
            $alerta(TipoNotificacion::EXAMEN_VENCIDO, 'rrhh', NivelNotificacion::URGENTE,
                "EMO vencido: {$t->nombres} {$t->apellidos}",
                'El examen médico ocupacional venció el '.Carbon::parse($u->vence)->format('d/m/Y').'. No puede viajar a mina hasta renovarlo.',
                "/rrhh/salud-ocupacional?tab=registrar&trabajador_id={$t->id}", RolUsuario::RRHH_JEFE->value);
        }

        // 2. Requerimiento ALTA/URGENTE enviado hace más de 24 h sin aprobar
        $requerimientos = Requerimiento::query()
            ->where('estado', EstadoRequerimiento::ENVIADO->value)
            ->whereIn('prioridad', ['ALTA', 'URGENTE'])
            ->where('actualizado_en', '<=', now()->subDay())
            ->get();
        foreach ($requerimientos as $r) {
            $alerta(TipoNotificacion::REQUERIMIENTO_URGENTE, 'logistica', NivelNotificacion::ADVERTENCIA,
                "Requerimiento {$r->codigo} pendiente de aprobación",
                "Prioridad {$r->prioridad->value}: lleva más de 24 horas sin aprobarse.",
                '/logistica/requerimientos', RolUsuario::LOGISTICA_JEFE->value);
        }

        // 3. Requerimiento aprobado hace más de 3 días con ítems pendientes de compra
        $reqService = app(RequerimientoService::class);
        $aprobados = Requerimiento::query()
            ->where('estado', EstadoRequerimiento::APROBADO->value)
            ->where('fecha_aprobacion', '<=', now()->subDays(3))
            ->with('detalles')
            ->get();
        foreach ($aprobados as $r) {
            if ($reqService->pendientesDeCompra($r)->sum('pendiente') > 0) {
                $alerta(TipoNotificacion::REQUERIMIENTO_SIN_OC, 'logistica', NivelNotificacion::INFO,
                    "Requerimiento {$r->codigo} sin orden de compra",
                    'Fue aprobado hace más de 3 días y aún tiene materiales pendientes de compra.',
                    '/logistica/ordenes-compra', RolUsuario::LOGISTICA_JEFE->value);
            }
        }

        // 4. Cuentas por pagar vencidas
        $vencidas = MovimientoFinanciero::query()
            ->where('estado_pago', EstadoPago::PENDIENTE->value)
            ->whereNotNull('fecha_vencimiento')
            ->whereDate('fecha_vencimiento', '<', $hoy->toDateString())
            ->get();
        foreach ($vencidas as $m) {
            $alerta(TipoNotificacion::CUENTA_VENCIDA, 'finanzas', NivelNotificacion::URGENTE,
                "Cuenta por pagar vencida: {$m->concepto}",
                'Venció el '.$m->fecha_vencimiento->format('d/m/Y').' por S/ '.number_format((float) $m->monto, 2).'.',
                '/finanzas/cuentas-por-pagar', RolUsuario::FINANZAS->value);
        }

        // 5. Presupuesto del mes sobregirado por centro de costo
        $presupuestos = Presupuesto::query()
            ->with('centroCosto')
            ->where('anio', $hoy->year)
            ->where('mes', $hoy->month)
            ->where('monto_presupuestado', '>', 0)
            ->get();
        // Egresos del mes agrupados por centro de costo (una consulta para todos los presupuestos).
        $ejecutadoPorCentro = $presupuestos->isEmpty() ? collect() : MovimientoFinanciero::query()
            ->where('tipo', TipoMovimientoFinanciero::EGRESO->value)
            ->whereIn('centro_costo_id', $presupuestos->pluck('centro_costo_id')->unique())
            ->whereYear('fecha', $hoy->year)
            ->whereMonth('fecha', $hoy->month)
            ->groupBy('centro_costo_id')
            ->selectRaw('centro_costo_id, SUM(monto) as total')
            ->pluck('total', 'centro_costo_id');
        foreach ($presupuestos as $p) {
            $ejecutado = (float) ($ejecutadoPorCentro[$p->centro_costo_id] ?? 0);
            if ($ejecutado > (float) $p->monto_presupuestado) {
                $alerta(TipoNotificacion::PRESUPUESTO_SOBREGIRADO, 'finanzas', NivelNotificacion::URGENTE,
                    'Presupuesto sobregirado: '.($p->centroCosto?->nombre ?? 'centro de costo'),
                    'Ejecutado S/ '.number_format($ejecutado, 2).' de S/ '.number_format((float) $p->monto_presupuestado, 2).' en '.$hoy->translatedFormat('F Y').'.',
                    '/finanzas/presupuestos', RolUsuario::FINANZAS->value);
            }
        }

        // 6. Documentos de flota (SOAT, revisión técnica, licencia) vencidos o por vencer (config flota.dias_por_vencer, igual que el semáforo)
        $limite = $hoy->copy()->addDays((int) config('flota.dias_por_vencer', 30));
        foreach (Vehiculo::query()->where('activo', true)->get() as $v) {
            // [nombre, adjetivo "vencido/a" según el género del documento]
            foreach (['soat_vencimiento' => ['SOAT', 'vencido'], 'revision_tecnica_vencimiento' => ['Revisión técnica', 'vencida']] as $campo => [$nombre, $adjVencido]) {
                $fecha = $v->{$campo};
                if ($fecha && $fecha->lessThanOrEqualTo($limite)) {
                    $vencido = $fecha->lessThan($hoy);
                    $alerta(TipoNotificacion::DOCUMENTO_FLOTA_POR_VENCER, 'logistica', $vencido ? NivelNotificacion::URGENTE : NivelNotificacion::ADVERTENCIA,
                        "{$nombre} ".($vencido ? $adjVencido : 'por vencer').": {$v->placa}",
                        "{$nombre} del vehículo {$v->placa} ".($vencido ? 'venció' : 'vence').' el '.$fecha->format('d/m/Y').'.',
                        '/logistica/transporte?tab=vehiculos', RolUsuario::LOGISTICA_JEFE->value);
                }
            }
        }
        foreach (Conductor::query()->where('activo', true)->get() as $c) {
            if ($c->licencia_vencimiento && $c->licencia_vencimiento->lessThanOrEqualTo($limite)) {
                $vencido = $c->licencia_vencimiento->lessThan($hoy);
                $alerta(TipoNotificacion::DOCUMENTO_FLOTA_POR_VENCER, 'logistica', $vencido ? NivelNotificacion::URGENTE : NivelNotificacion::ADVERTENCIA,
                    'Licencia '.($vencido ? 'vencida' : 'por vencer').": {$c->apellidos}, {$c->nombres}",
                    'La licencia '.$c->numero_licencia.' '.($vencido ? 'venció' : 'vence').' el '.$c->licencia_vencimiento->format('d/m/Y').'.',
                    '/logistica/transporte?tab=conductores', RolUsuario::LOGISTICA_JEFE->value);
            }
        }

        // 7. Retorno programado vencido sin retorno registrado
        $salidas = MovimientoPersonal::query()
            ->with('trabajador')
            ->where('tipo', TipoMovimientoPersonal::SALIDA_A_PATAZ->value)
            ->whereNotNull('fecha_retorno_programada')
            ->whereDate('fecha_retorno_programada', '<', $hoy->toDateString())
            ->whereDoesntHave('retorno')
            ->get();
        foreach ($salidas as $s) {
            $alerta(TipoNotificacion::RETORNO_PENDIENTE, 'rrhh', NivelNotificacion::ADVERTENCIA,
                "Retorno pendiente: {$s->trabajador?->nombres} {$s->trabajador?->apellidos}",
                'Debía retornar el '.$s->fecha_retorno_programada->format('d/m/Y').' y no se registró su retorno.',
                '/rrhh/movimientos?vista=por_retornar', RolUsuario::RRHH_JEFE->value);
        }

        // 8. Comprobantes sin informar a SUNAT por más de 24 h y rechazados
        if (Schema::hasTable('comprobantes_venta')) {
            $sinInformar = ComprobanteVenta::query()
                ->where('estado', 'EMITIDO')
                ->whereIn('estado_sunat', ['PENDIENTE', 'ERROR'])
                ->where('fecha_emision', '<=', now()->subDay())
                ->get();
            foreach ($sinInformar as $c) {
                $alerta(TipoNotificacion::SUNAT_PENDIENTE, 'finanzas', NivelNotificacion::URGENTE,
                    "Comprobante sin informar a SUNAT: {$c->numero_completo}",
                    'Emitido el '.$c->fecha_emision->format('d/m/Y H:i').': supera las 24 horas sin carga a SUNAT.',
                    "/finanzas/ventas/{$c->id}", RolUsuario::FINANZAS->value);
            }

            foreach (ComprobanteVenta::query()->where('estado_sunat', 'RECHAZADO')->get() as $c) {
                $alerta(TipoNotificacion::SUNAT_RECHAZADO, 'finanzas', NivelNotificacion::URGENTE,
                    "Comprobante rechazado por SUNAT: {$c->numero_completo}",
                    "Código {$c->sunat_codigo}: {$c->sunat_descripcion}",
                    "/finanzas/ventas/{$c->id}", RolUsuario::FINANZAS->value);
            }
        }

        return $nuevas;
    }

    /**
     * Claves "tipo|título" de las alertas ya existentes que impiden crear un duplicado.
     *
     * @param  list<TipoNotificacion>  $tipos
     * @param  bool  $soloNoLeidasOHoy  true: sin leer o creadas hoy (Fase 9); false: solo creadas hoy.
     * @return array<string, true>
     */
    private function clavesExistentes(array $tipos, bool $soloNoLeidasOHoy): array
    {
        $hoy = Carbon::today()->toDateString();

        return NotificacionSistema::query()
            ->whereIn('tipo', array_map(fn (TipoNotificacion $t) => $t->value, $tipos))
            ->when(
                $soloNoLeidasOHoy,
                fn ($q) => $q->where(fn ($w) => $w->where('leida', false)->orWhereDate('creado_en', $hoy)),
                fn ($q) => $q->whereDate('creado_en', $hoy),
            )
            ->get(['tipo', 'titulo'])
            ->mapWithKeys(fn (NotificacionSistema $n) => [($n->tipo instanceof TipoNotificacion ? $n->tipo->value : $n->tipo).'|'.$n->titulo => true])
            ->all();
    }

    /**
     * @return Collection<int, NotificacionSistema>
     */
    public function obtenerParaUsuario(User $usuario, bool $soloNoLeidas = false, int $limite = 30): Collection
    {
        $query = NotificacionSistema::query()
            ->paraUsuario($usuario)
            ->orderByDesc('id')
            ->limit($limite);

        if ($soloNoLeidas) {
            $query->noLeidas();
        }

        return $query->get();
    }

    public function contarNoLeidas(User $usuario): int
    {
        return NotificacionSistema::query()
            ->paraUsuario($usuario)
            ->noLeidas()
            ->count();
    }

    public function marcarComoLeida(int $notificacionId, User $usuario): bool
    {
        $notif = NotificacionSistema::query()
            ->paraUsuario($usuario)
            ->whereKey($notificacionId)
            ->first();

        if ($notif) {
            $notif->update([
                'leida' => true,
                'fecha_leida' => Carbon::now(),
            ]);

            return true;
        }

        return false;
    }

    public function marcarTodasComoLeidas(User $usuario): int
    {
        return NotificacionSistema::query()
            ->paraUsuario($usuario)
            ->noLeidas()
            ->update([
                'leida' => true,
                'fecha_leida' => Carbon::now(),
            ]);
    }
}
