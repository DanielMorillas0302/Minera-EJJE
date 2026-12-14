<?php

namespace App\Console\Commands;

use App\Enums\EstadoTrabajador;
use App\Enums\ResultadoExamen;
use App\Enums\SexoTrabajador;
use App\Enums\TipoExamenOcupacional;
use App\Enums\TipoMovimientoInventario;
use App\Enums\TipoMovimientoPersonal;
use App\Enums\UbicacionTrabajador;
use App\Models\Core\Area;
use App\Models\Core\Cargo;
use App\Models\Core\Sede;
use App\Models\Core\UnidadMedida;
use App\Models\Finanzas\CategoriaGasto;
use App\Models\Finanzas\CuentaContable;
use App\Models\Logistica\Almacen;
use App\Models\Logistica\CategoriaMaterial;
use App\Models\Logistica\Conductor;
use App\Models\Logistica\EmpresaTransporte;
use App\Models\Logistica\Material;
use App\Models\Logistica\RutaTransporte;
use App\Models\Logistica\StockAlmacen;
use App\Models\Logistica\Vehiculo;
use App\Models\Rrhh\ExamenOcupacional;
use App\Models\Rrhh\ExamenOcupacionalDetalle;
use App\Models\Rrhh\MovimientoPersonal;
use App\Models\Rrhh\TipoEvaluacionMedica;
use App\Models\Rrhh\Trabajador;
use App\Models\User;
use App\Models\Ventas\Cliente;
use App\Models\Ventas\SerieComprobante;
use App\Services\Logistica\InventarioService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Prepara (o reinicia) los escenarios fijos que usan las pruebas Playwright.
 *
 * - Solo toca registros con prefijo E2E (placas E2E-V0x, DNI 9999xxxx, RUC 20999999xxx, MAT E2E-MAT-01).
 * - Es idempotente: cada corrida deja los mismos datos en el mismo estado, con fechas relativas a HOY.
 * - Nunca borra datos reales; los movimientos de personal E2E anteriores se dan de baja lógica (eliminado_en).
 */
class E2EPrepararEscenariosCommand extends Command
{
    protected $signature = 'e2e:preparar {--json : Imprime el resumen de escenarios en JSON (lo usa Playwright)}';

    protected $description = 'Crea o reinicia los datos de prueba E2E (prefijo E2E) con fechas relativas a hoy.';

    /** Usuarios demo esperados por las pruebas (los crea CoreSeeder con APP_DEBUG=true). */
    private const USUARIOS = [
        'admin' => 'admin@mineria.pe',
        'rrhh_jefe' => 'rrhh.jefe@mineria.pe',
        'rrhh_asistente' => 'rrhh.asistente@mineria.pe',
        'logistica_jefe' => 'logistica.jefe@mineria.pe',
        'logistica_asistente' => 'logistica.asistente@mineria.pe',
        'finanzas' => 'finanzas@mineria.pe',
        'gerente' => 'gerente@mineria.pe',
        'recepcion_pataz' => 'recepcion.pataz@mineria.pe',
    ];

    public function handle(InventarioService $inventario): int
    {
        if (! config('e2e.habilitado')) {
            $this->error('E2E deshabilitado. Define E2E_HABILITADO=true en el .env del entorno de pruebas.');

            return self::FAILURE;
        }

        $faltantes = collect(self::USUARIOS)->filter(fn (string $email) => ! User::query()->where('email', $email)->exists());
        if ($faltantes->isNotEmpty()) {
            $this->error('Faltan usuarios demo: '.$faltantes->implode(', ').'. Ejecuta `php artisan cargar_semilla` con APP_DEBUG=true.');

            return self::FAILURE;
        }

        $admin = User::query()->where('email', self::USUARIOS['admin'])->firstOrFail();
        if (! Hash::check((string) config('e2e.password_demo'), $admin->password)) {
            $this->warn('La contraseña de los usuarios demo no coincide con E2E_PASSWORD; el login de Playwright fallará.');
        }

        Auth::setUser($admin); // auditoría: creado_por / actualizado_por = admin
        $hoy = Carbon::today();

        $resumen = DB::transaction(function () use ($hoy, $admin, $inventario): array {
            $trujillo = Sede::query()->where('nombre', 'Trujillo')->firstOrFail();
            $pataz = Sede::query()->where('nombre', 'Pataz')->firstOrFail();
            $area = Area::query()->where('sede_id', $trujillo->id)->where('activo', true)->orderBy('id')->firstOrFail();
            $cargo = Cargo::query()->where('activo', true)->orderBy('id')->firstOrFail();
            $ruta = RutaTransporte::query()->where('codigo', 'RUT-TRU-CAMP')->first();

            // ── Flota ──
            $empresaA = $this->empresa('20999999001', 'E2E TRANSPORTES ANDINOS S.A.C.');
            $empresaB = $this->empresa('20999999002', 'E2E TRANSPORTES COSTA S.A.C.');

            $vehiculos = [
                'ok' => $this->vehiculo('E2E-V01', $empresaA, 'MINIBUS', 2, $hoy->copy()->addYear(), $hoy->copy()->addYear(), true),
                'soat_vencido' => $this->vehiculo('E2E-V02', $empresaA, 'CAMIONETA_4X4', 4, $hoy->copy()->subDay(), $hoy->copy()->addYear(), true),
                'revision_vencida' => $this->vehiculo('E2E-V03', $empresaA, 'CAMIONETA_4X4', 4, $hoy->copy()->addYear(), $hoy->copy()->subDay(), true),
                'por_vencer' => $this->vehiculo('E2E-V04', $empresaA, 'CAMIONETA_4X4', 4, $hoy->copy()->addDays(10), $hoy->copy()->addYear(), true),
                'inactivo' => $this->vehiculo('E2E-V05', $empresaA, 'CAMIONETA_4X4', 4, $hoy->copy()->addYear(), $hoy->copy()->addYear(), false),
                'otra_empresa' => $this->vehiculo('E2E-V06', $empresaB, 'MINIBUS', 10, $hoy->copy()->addYear(), $hoy->copy()->addYear(), true),
            ];

            $conductores = [
                'ok' => $this->conductor('99999901', 'E2E Conductor', 'Vigente', $empresaA, $hoy->copy()->addYear()),
                'licencia_vencida' => $this->conductor('99999902', 'E2E Conductor', 'Licencia Vencida', $empresaA, $hoy->copy()->subDay()),
                'otra_empresa' => $this->conductor('99999903', 'E2E Conductor', 'Costa', $empresaB, $hoy->copy()->addYear()),
            ];

            // ── Trabajadores (cada caso usa el suyo para no contaminar a otros) ──
            $defTrabajadores = [
                'apto_1' => ['99990001', 'Apto Uno', ResultadoExamen::APTO, 365],
                'apto_2' => ['99990002', 'Apto Dos', ResultadoExamen::APTO, 365],
                'apto_3' => ['99990003', 'Apto Tres', ResultadoExamen::APTO, 365],
                'sin_emo' => ['99990004', 'Sin Emo', null, null],
                'emo_vencido' => ['99990005', 'Emo Vencido', ResultadoExamen::APTO, -1],
                'no_apto' => ['99990006', 'No Apto', ResultadoExamen::NO_APTO, 365],
                'con_restricciones' => ['99990007', 'Con Restricciones', ResultadoExamen::APTO_CON_RESTRICCIONES, 365],
                'en_mina' => ['99990008', 'En Mina', ResultadoExamen::APTO, 365],
                // EMO vigente con un resultado del tipo E2E_EVAL (búsqueda por DNI y "tipo con resultados" del plan 1.1 y 1.3)
                'salud' => ['99990009', 'Salud Ocupacional', ResultadoExamen::APTO, 365],
                'importacion' => ['99990010', 'Importacion Clinica', null, null],
            ];

            $trabajadores = [];
            foreach ($defTrabajadores as $clave => [$dni, $apellidos, $resultado, $diasVigencia]) {
                $trabajadores[$clave] = $this->trabajador($dni, $apellidos, $cargo, $area, $trujillo, $resultado, $diasVigencia, $hoy);
            }

            // Historial del trabajador "no_apto": 16 EMO NO APTO antiguos (ya vencidos) + el vigente = 17 → 2 páginas
            // de 15 al buscar su DNI con el filtro NO APTO (plan 1.1: los filtros se conservan al paginar).
            // Son anteriores al examen vigente, así que no cambian su aptitud ni generan alertas de vencimiento.
            for ($i = 1; $i <= 16; $i++) {
                $fecha = $hoy->copy()->subYears(2)->subDays($i * 7);
                ExamenOcupacional::create([
                    'trabajador_id' => $trabajadores['no_apto']->id,
                    'tipo' => TipoExamenOcupacional::PERIODICO,
                    'fecha_examen' => $fecha,
                    'fecha_vencimiento' => $fecha->copy()->addYear(),
                    'clinica' => 'Clínica E2E (historial)',
                    'resultado' => ResultadoExamen::NO_APTO,
                    'observaciones' => 'E2E: historial para la prueba de paginación',
                ]);
            }

            // Tipo de evaluación propio de las pruebas: NO obligatorio para mina (no altera la aptitud de nadie).
            // Cada corrida lo deja activo, con 12 meses de vigencia y un resultado en el EMO del trabajador "salud".
            $tipoE2E = TipoEvaluacionMedica::withTrashed()->updateOrCreate(['codigo' => 'E2E_EVAL'], [
                'nombre' => 'E2E Evaluación de prueba',
                'descripcion' => 'Tipo de evaluación exclusivo de las pruebas automáticas.',
                'es_obligatorio_mina' => false,
                'vigencia_meses' => 12,
                'activo' => true,
            ]);
            $tipoE2E->trashed() && $tipoE2E->restore();
            $emoSalud = ExamenOcupacional::query()->where('trabajador_id', $trabajadores['salud']->id)->latest('id')->firstOrFail();
            ExamenOcupacionalDetalle::create([
                'examen_ocupacional_id' => $emoSalud->id,
                'tipo_evaluacion_id' => $tipoE2E->id,
                'fecha_evaluacion' => $emoSalud->fecha_examen,
                'resultado' => ResultadoExamen::APTO,
                'observaciones' => 'E2E: resultado del tipo de evaluación de prueba',
                'activo' => true,
            ]);

            // Movimientos E2E previos: baja lógica para que el aforo y "en mina" partan de cero
            $idsTrabajadores = collect($trabajadores)->pluck('id');
            $idsVehiculos = collect($vehiculos)->pluck('id');
            MovimientoPersonal::query()
                ->where(fn ($q) => $q->whereIn('trabajador_id', $idsTrabajadores)->orWhereIn('vehiculo_id', $idsVehiculos))
                ->get()
                ->each->delete();

            // Escenario "retorno pendiente": salió hace 6 días, retorno programado ayer, sin retorno
            $enMina = $trabajadores['en_mina'];
            MovimientoPersonal::create([
                'trabajador_id' => $enMina->id,
                'tipo' => TipoMovimientoPersonal::SALIDA_A_PATAZ->value,
                'fecha_hora' => $hoy->copy()->subDays(6)->setTime(6, 0),
                'origen_sede_id' => $trujillo->id,
                'destino_sede_id' => $pataz->id,
                'empresa_transporte_id' => $empresaA->id,
                'ruta_id' => $ruta?->id,
                'fecha_retorno_programada' => $hoy->copy()->subDay(),
                'observaciones' => 'E2E: escenario de retorno pendiente',
                'registrado_por' => $admin->id,
            ]);
            $enMina->update(['ubicacion_actual' => UbicacionTrabajador::PATAZ]);

            // ── Almacén y ventas ──
            $almacen = Almacen::query()->where('codigo', 'ALM-TRUJILLO')->firstOrFail();
            $material = Material::withTrashed()->updateOrCreate(
                ['codigo' => 'E2E-MAT-01'],
                [
                    'nombre' => 'Material E2E de prueba',
                    'descripcion' => 'Material exclusivo de las pruebas automáticas',
                    'categoria_id' => CategoriaMaterial::query()->orderBy('id')->value('id'),
                    'unidad_medida_id' => UnidadMedida::query()->orderBy('id')->value('id'),
                    'stock_minimo' => 0,
                    'costo_referencial' => 50,
                    'precio_referencial' => 118,
                    'activo' => true,
                ],
            );
            if ($material->trashed()) {
                $material->restore();
            }

            // Segundo material para requerimientos y órdenes de compra con varios ítems (CU-2.3).
            $material2 = Material::withTrashed()->updateOrCreate(
                ['codigo' => 'E2E-MAT-02'],
                [
                    'nombre' => 'Material E2E de prueba 2',
                    'descripcion' => 'Material exclusivo de las pruebas automáticas',
                    'categoria_id' => CategoriaMaterial::query()->orderBy('id')->value('id'),
                    'unidad_medida_id' => UnidadMedida::query()->orderBy('id')->value('id'),
                    'stock_minimo' => 0,
                    'costo_referencial' => 20,
                    'precio_referencial' => 40,
                    'activo' => true,
                ],
            );
            if ($material2->trashed()) {
                $material2->restore();
            }

            $stock = (float) (StockAlmacen::query()->where('almacen_id', $almacen->id)->where('material_id', $material->id)->value('cantidad') ?? 0);
            if ($stock < 500) {
                $inventario->aplicarMovimiento(
                    $almacen->id,
                    $material->id,
                    TipoMovimientoInventario::AJUSTE,
                    1000 - $stock,
                    $admin,
                    false,
                    null,
                    null,
                    'E2E: reposición de stock para pruebas automáticas',
                );
            }

            // ── Finanzas: categorías propias para los asientos automáticos (CU-4.1) ──
            $cuentaGasto = CuentaContable::query()->where('codigo', '6311')->where('activo', true)->first()
                ?? throw new \RuntimeException('No existe la cuenta 6311: ejecuta `php artisan cargar_semilla`.');
            $categorias = [
                'gasto_con_cuenta' => $this->categoriaFinanzas('E2E Gasto con cuenta', 'EGRESO', $cuentaGasto->id),
                'gasto_sin_cuenta' => $this->categoriaFinanzas('E2E Gasto sin cuenta', 'EGRESO', null),
                'ingreso_sin_cuenta' => $this->categoriaFinanzas('E2E Ingreso sin cuenta', 'INGRESO', null),
            ];

            $clientes = [
                'ruc' => $this->cliente('6', '20999999101', 'E2E CLIENTE CORPORATIVO S.A.C.'),
                'dni' => $this->cliente('1', '99999101', 'E2E CLIENTE PERSONA'),
            ];

            $series = SerieComprobante::query()->whereIn('serie', ['F001', 'B001', 'FC01', 'BC01'])->pluck('activo', 'serie');
            foreach (['F001', 'B001', 'FC01', 'BC01'] as $serie) {
                if (! ($series[$serie] ?? false)) {
                    throw new \RuntimeException("La serie {$serie} no existe o está inactiva: ejecuta `php artisan cargar_semilla`.");
                }
            }

            return [
                'generado_en' => now()->toIso8601String(),
                'hoy' => $hoy->toDateString(),
                'usuarios' => self::USUARIOS,
                'sedes' => ['trujillo' => $trujillo->id, 'pataz' => $pataz->id],
                'ruta_tru_camp' => $ruta?->only(['id', 'codigo']),
                'empresas' => ['a' => $empresaA->only(['id', 'ruc', 'razon_social']), 'b' => $empresaB->only(['id', 'ruc', 'razon_social'])],
                'vehiculos' => collect($vehiculos)->map(fn (Vehiculo $v) => $v->only(['id', 'placa', 'capacidad_pasajeros']))->all(),
                'conductores' => collect($conductores)->map(fn (Conductor $c) => ['id' => $c->id, 'dni' => $c->dni, 'nombre' => trim("{$c->nombres} {$c->apellidos}")])->all(),
                'trabajadores' => collect($trabajadores)->map(fn (Trabajador $t) => ['id' => $t->id, 'dni' => $t->dni, 'nombre' => trim("{$t->nombres} {$t->apellidos}")])->all(),
                'almacen_trujillo' => $almacen->only(['id', 'codigo', 'nombre']),
                'almacen_pataz' => Almacen::query()->where('codigo', 'ALM-PATAZ')->first()?->only(['id', 'codigo', 'nombre']),
                'material' => $material->only(['id', 'codigo', 'nombre']),
                'material_2' => $material2->only(['id', 'codigo', 'nombre']),
                'categorias_finanzas' => collect($categorias)->map(fn (CategoriaGasto $c) => [
                    'id' => $c->id,
                    'nombre' => $c->nombre,
                    'cuenta' => $c->cuenta_contable_id ? $cuentaGasto->codigo : null,
                ])->all(),
                'clientes' => collect($clientes)->map(fn (Cliente $c) => $c->only(['id', 'numero_documento', 'razon_social']))->all(),
                'tipo_evaluacion' => $tipoE2E->only(['id', 'codigo', 'nombre']),
            ];
        });

        if ($this->option('json')) {
            $this->line(json_encode($resumen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info('Escenarios E2E listos ('.$resumen['hoy'].'): '.count($resumen['vehiculos']).' vehículos, '.count($resumen['trabajadores']).' trabajadores, material '.$resumen['material']['codigo'].'.');
        }

        return self::SUCCESS;
    }

    private function empresa(string $ruc, string $razonSocial): EmpresaTransporte
    {
        $empresa = EmpresaTransporte::withTrashed()->updateOrCreate(['ruc' => $ruc], [
            'razon_social' => $razonSocial,
            'tipo_servicio' => 'MIXTO',
            'poliza_sctr_vigencia' => Carbon::today()->addYear(),
            'activo' => true,
        ]);
        $empresa->trashed() && $empresa->restore();

        return $empresa;
    }

    private function vehiculo(string $placa, EmpresaTransporte $empresa, string $tipo, int $capacidad, Carbon $soat, Carbon $revision, bool $activo): Vehiculo
    {
        $vehiculo = Vehiculo::withTrashed()->updateOrCreate(['placa' => $placa], [
            'empresa_transporte_id' => $empresa->id,
            'tipo_vehiculo' => $tipo,
            'marca' => 'E2E',
            'modelo' => 'Prueba',
            'anio_fabricacion' => 2022,
            'capacidad_pasajeros' => $capacidad,
            'soat_numero' => 'SOAT-'.$placa,
            'soat_vencimiento' => $soat,
            'revision_tecnica_vencimiento' => $revision,
            'gps_activo' => true,
            'activo' => $activo,
        ]);
        $vehiculo->trashed() && $vehiculo->restore();
        // restore() reactiva el registro: se vuelve a fijar el estado esperado
        $vehiculo->activo !== $activo && $vehiculo->update(['activo' => $activo]);

        return $vehiculo->fresh();
    }

    private function conductor(string $dni, string $nombres, string $apellidos, EmpresaTransporte $empresa, Carbon $licencia): Conductor
    {
        $conductor = Conductor::withTrashed()->updateOrCreate(['dni' => $dni], [
            'empresa_transporte_id' => $empresa->id,
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'numero_licencia' => 'Q'.$dni,
            'categoria_licencia' => 'A-IIIb',
            'licencia_vencimiento' => $licencia,
            'activo' => true,
        ]);
        $conductor->trashed() && $conductor->restore();

        return $conductor->fresh();
    }

    private function trabajador(string $dni, string $apellidos, Cargo $cargo, Area $area, Sede $sede, ?ResultadoExamen $resultado, ?int $diasVigencia, Carbon $hoy): Trabajador
    {
        $trabajador = Trabajador::withTrashed()->updateOrCreate(['dni' => $dni], [
            'nombres' => 'E2E',
            'apellidos' => $apellidos,
            'fecha_nacimiento' => '1990-01-01',
            'sexo' => SexoTrabajador::MASCULINO,
            'cargo_id' => $cargo->id,
            'area_id' => $area->id,
            'sede_base_id' => $sede->id,
            'fecha_ingreso' => $hoy->copy()->subYear(),
            'estado' => EstadoTrabajador::ACTIVO,
            'ubicacion_actual' => UbicacionTrabajador::TRUJILLO,
            'activo' => true,
        ]);
        $trabajador->trashed() && $trabajador->restore();

        // EMO: se reemplaza el historial E2E por un único examen con el resultado del escenario
        ExamenOcupacional::query()->where('trabajador_id', $trabajador->id)->get()->each->delete();
        if ($resultado) {
            ExamenOcupacional::create([
                'trabajador_id' => $trabajador->id,
                'tipo' => TipoExamenOcupacional::PERIODICO,
                'fecha_examen' => $diasVigencia < 0 ? $hoy->copy()->subYear()->subDay() : $hoy->copy()->subMonth(),
                'fecha_vencimiento' => $hoy->copy()->addDays($diasVigencia),
                'clinica' => 'Clínica E2E',
                'resultado' => $resultado,
                'observaciones' => 'E2E: examen del escenario',
                'restricciones' => $resultado === ResultadoExamen::APTO_CON_RESTRICCIONES ? 'E2E: no trabajos en altura' : null,
            ]);
        }

        return $trabajador->fresh();
    }

    private function cliente(string $tipoDocumento, string $numero, string $razonSocial): Cliente
    {
        $cliente = Cliente::withTrashed()->updateOrCreate(['tipo_documento' => $tipoDocumento, 'numero_documento' => $numero], [
            'razon_social' => $razonSocial,
            'direccion' => 'Av. Pruebas 123, Trujillo',
            'activo' => true,
        ]);
        $cliente->trashed() && $cliente->restore();

        return $cliente->fresh();
    }

    private function categoriaFinanzas(string $nombre, string $tipo, ?int $cuentaContableId): CategoriaGasto
    {
        $categoria = CategoriaGasto::withTrashed()->updateOrCreate(['nombre' => $nombre], [
            'tipo' => $tipo,
            'cuenta_contable_id' => $cuentaContableId,
            'descripcion' => 'Categoría exclusiva de las pruebas automáticas',
            'activo' => true,
        ]);
        $categoria->trashed() && $categoria->restore();

        return $categoria->fresh();
    }
}
