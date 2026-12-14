<?php

namespace App\Http\Controllers\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\Finanzas\AsientoContable;
use App\Models\Finanzas\CuentaContable;
use App\Services\AsientoContableService;
use App\Services\Finanzas\LibroMayorService;
use App\Support\Validacion\Reglas;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AsientoContableController extends Controller
{
    public function __construct(
        protected AsientoContableService $asientoService
    ) {}

    /**
     * Vista principal del Libro Diario con listado de Asientos Contables.
     */
    public function index(Request $request): Response
    {
        $periodo = $request->input('periodo', Carbon::today()->format('Y-m'));
        $modulo = $request->input('modulo');
        $buscar = $request->input('buscar');

        $query = AsientoContable::with(['detalles.cuentaContable', 'detalles.centroCosto'])
            ->orderByDesc('fecha_asiento')
            ->orderByDesc('id');

        if ($periodo) {
            $query->where('periodo', $periodo);
        }

        if ($modulo) {
            $query->where('modulo_origen', $modulo);
        }

        if ($buscar) {
            $query->where(function ($q) use ($buscar) {
                $q->where('numero_asiento', 'LIKE', "%{$buscar}%")
                    ->orWhere('glosa_general', 'LIKE', "%{$buscar}%");
            });
        }

        $asientos = $query->paginate(15)->withQueryString();

        // Totales del periodo seleccionado
        $totalesPeriodo = AsientoContable::query()
            ->when($periodo, fn ($q) => $q->where('periodo', $periodo))
            ->selectRaw('COUNT(*) as total_asientos, COALESCE(SUM(total_debe), 0) as total_debe, COALESCE(SUM(total_haber), 0) as total_haber')
            ->first();

        // Cuentas contables para el modal de nuevo asiento manual
        $cuentasContables = CuentaContable::where('activo', true)
            ->where('permite_movimiento', true)
            ->orderBy('codigo')
            ->get(['id', 'codigo', 'nombre', 'tipo']);

        $centrosCosto = \App\Models\Finanzas\CentroCosto::where('activo', true)
            ->orderBy('nombre')
            ->get(['id', 'codigo', 'nombre']);

        return Inertia::render('finanzas/libro-diario', [
            'asientos' => $asientos,
            'filtros' => [
                'periodo' => $periodo,
                'modulo' => $modulo,
                'buscar' => $buscar,
            ],
            'totales' => [
                'total_asientos' => $totalesPeriodo->total_asientos ?? 0,
                'total_debe' => (float) ($totalesPeriodo->total_debe ?? 0),
                'total_haber' => (float) ($totalesPeriodo->total_haber ?? 0),
                'cuadrado' => bccomp((string) ($totalesPeriodo->total_debe ?? 0), (string) ($totalesPeriodo->total_haber ?? 0), 2) === 0,
            ],
            'cuentasContables' => $cuentasContables,
            'centrosCosto' => $centrosCosto,
        ]);
    }

    /**
     * Registro de Asiento Contable manual.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'fecha_asiento' => Reglas::fechaRango(min: '2020-01-01', max: Reglas::hoy()),
            'glosa_general' => Reglas::textoLibre(min: 5, max: 500),
            'modulo_origen' => 'nullable|string|max:30',
            'lineas' => 'required|array|min:2',
            'lineas.*.cuenta_contable_id' => 'required|exists:cuentas_contables,id',
            'lineas.*.glosa_linea' => Reglas::textoLibre(requerido: false, max: 255),
            'lineas.*.debe' => Reglas::monto(permitirCero: true),
            'lineas.*.haber' => Reglas::monto(permitirCero: true),
            'lineas.*.centro_costo_id' => 'nullable|exists:centros_costo,id',
        ]);

        foreach ($validated['lineas'] as $idx => $linea) {
            $debe = (float) ($linea['debe'] ?? 0);
            $haber = (float) ($linea['haber'] ?? 0);
            if (($debe > 0 && $haber > 0) || ($debe <= 0 && $haber <= 0)) {
                return redirect()->back()->withErrors([
                    "lineas.{$idx}.debe" => 'Cada línea debe tener monto en Debe o en Haber (no en ambos ni en cero).',
                ]);
            }
        }

        try {
            $asiento = $this->asientoService->crearAsientoManual(
                [
                    'fecha_asiento' => $validated['fecha_asiento'],
                    'glosa_general' => $validated['glosa_general'],
                    'modulo_origen' => $validated['modulo_origen'] ?? 'MANUAL',
                ],
                $validated['lineas']
            );

            return redirect()->back()->with('exito', "Asiento contable {$asiento->numero_asiento} registrado y cuadrado correctamente.");
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withErrors(['lineas' => $e->getMessage()]);
        }
    }

    /**
     * Exportación oficial del Libro Diario a Excel.
     */
    public function exportarExcel(Request $request): StreamedResponse
    {
        $periodo = $request->input('periodo', Carbon::today()->format('Y-m'));

        $asientos = AsientoContable::with(['detalles.cuentaContable', 'detalles.centroCosto'])
            ->when($periodo, fn ($q) => $q->where('periodo', $periodo))
            ->orderBy('fecha_asiento')
            ->orderBy('numero_asiento')
            ->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Libro Diario');

        // Encabezado corporativo
        $sheet->setCellValue('A1', 'SIG AJJE - SISTEMA INTEGRADO DE GESTIÓN MINERA');
        $sheet->setCellValue('A2', "LIBRO DIARIO OFICIAL - PERIODO {$periodo}");
        $sheet->mergeCells('A1:G1');
        $sheet->mergeCells('A2:G2');

        $sheet->getStyle('A1:A2')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A1:A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Cabeceras de columnas
        $headers = ['N° Asiento', 'Fecha', 'Cuenta Contable', 'Denominación', 'Glosa Operación', 'Debe (S/)', 'Haber (S/)'];
        $cols = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];

        foreach ($headers as $idx => $header) {
            $sheet->setCellValue($cols[$idx].'4', $header);
        }

        $sheet->getStyle('A4:G4')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $fila = 5;
        $totalDebe = 0;
        $totalHaber = 0;

        foreach ($asientos as $asiento) {
            foreach ($asiento->detalles as $det) {
                $sheet->setCellValue("A{$fila}", $asiento->numero_asiento);
                $sheet->setCellValue("B{$fila}", $asiento->fecha_asiento?->format('d/m/Y'));
                $sheet->setCellValue("C{$fila}", $det->cuentaContable?->codigo);
                $sheet->setCellValue("D{$fila}", $det->cuentaContable?->nombre);
                $sheet->setCellValue("E{$fila}", $det->glosa_linea ?: $asiento->glosa_general);
                $sheet->setCellValue("F{$fila}", (float) $det->debe);
                $sheet->setCellValue("G{$fila}", (float) $det->haber);

                $totalDebe += (float) $det->debe;
                $totalHaber += (float) $det->haber;
                $fila++;
            }
        }

        // Fila de totales
        $sheet->setCellValue("E{$fila}", 'TOTALES GENERALES');
        $sheet->setCellValue("F{$fila}", $totalDebe);
        $sheet->setCellValue("G{$fila}", $totalHaber);

        $sheet->getStyle("A{$fila}:G{$fila}")->applyFromArray([
            'font' => ['bold' => true],
            'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN], 'bottom' => ['borderStyle' => Border::BORDER_DOUBLE]],
        ]);

        $sheet->getStyle("F5:G{$fila}")->getNumberFormat()->setFormatCode('#,##0.00');

        foreach ($cols as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $filename = "Libro_Diario_SIG_AJJE_{$periodo}.xlsx";

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Fase 9.5 – Anula un asiento mediante extorno (asiento espejo). Nunca se borra.
     */
    public function extornar(Request $request, AsientoContable $asiento): \Illuminate\Http\RedirectResponse
    {
        $datos = $request->validate(['motivo' => Reglas::motivo(min: 10, max: 255)]);

        if ($asiento->evento === AsientoContableService::EVENTO_EXTORNO) {
            return back()->withErrors(['motivo' => 'Un extorno no puede volver a extornarse.']);
        }

        if ($this->asientoService->buscar(AsientoContable::class, $asiento->id, AsientoContableService::EVENTO_EXTORNO)) {
            return back()->withErrors(['motivo' => "El asiento {$asiento->numero_asiento} ya fue extornado."]);
        }

        $extorno = $this->asientoService->extornar($asiento, $datos['motivo']);

        return back()->with('exito', "Asiento {$asiento->numero_asiento} extornado con {$extorno->numero_asiento}.");
    }

    /**
     * Fase 9.5 – Libro mayor por cuenta y balance de comprobación del período.
     */
    public function libroMayor(Request $request, LibroMayorService $mayor): Response
    {
        [$desde, $hasta] = $this->rangoFechas($request);
        $cuentaId = $request->integer('cuenta_id') ?: null;

        $balance = $mayor->balanceComprobacion($desde, $hasta);
        $cuenta = $cuentaId ? CuentaContable::query()->find($cuentaId) : null;

        return Inertia::render('finanzas/libro-mayor', [
            'filtros' => [
                'desde' => $desde->toDateString(),
                'hasta' => $hasta->toDateString(),
                'cuenta_id' => $cuentaId,
            ],
            'balance' => $balance,
            'mayor' => $cuenta ? $mayor->mayorDeCuenta($cuenta, $desde, $hasta) : null,
            'cuentas' => CuentaContable::query()->where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
        ]);
    }

    /**
     * Exporta a Excel el libro mayor de una cuenta (o el balance de comprobación si no se elige cuenta).
     */
    public function exportarLibroMayor(Request $request, LibroMayorService $mayor): StreamedResponse
    {
        [$desde, $hasta] = $this->rangoFechas($request);
        $cuenta = $request->integer('cuenta_id') ? CuentaContable::query()->find($request->integer('cuenta_id')) : null;

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A1', 'SIG AJJE - SISTEMA INTEGRADO DE GESTIÓN MINERA');
        $sheet->getStyle('A1:A2')->getFont()->setBold(true)->setSize(13);
        $estiloCabecera = [
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ];
        $periodo = $desde->format('d/m/Y').' al '.$hasta->format('d/m/Y');

        if ($cuenta) {
            $datos = $mayor->mayorDeCuenta($cuenta, $desde, $hasta);
            $sheet->setTitle('Libro Mayor');
            $sheet->setCellValue('A2', "LIBRO MAYOR – {$cuenta->codigo} {$cuenta->nombre} – {$periodo}");
            $sheet->fromArray(['Fecha', 'N° Asiento', 'Glosa', 'Debe (S/)', 'Haber (S/)', 'Saldo (S/)'], null, 'A4');
            $sheet->getStyle('A4:F4')->applyFromArray($estiloCabecera);
            $sheet->fromArray(['', '', 'SALDO ANTERIOR', '', '', $datos['saldo_anterior']], null, 'A5');
            $fila = 6;
            foreach ($datos['lineas'] as $l) {
                $sheet->fromArray([$l['fecha'], $l['numero_asiento'], $l['glosa'], $l['debe'], $l['haber'], $l['saldo']], null, "A{$fila}");
                $fila++;
            }
            $sheet->fromArray(['', '', 'TOTALES / SALDO FINAL', $datos['total_debe'], $datos['total_haber'], $datos['saldo_final']], null, "A{$fila}");
            $sheet->getStyle("A{$fila}:F{$fila}")->getFont()->setBold(true);
            $sheet->getStyle("D5:F{$fila}")->getNumberFormat()->setFormatCode('#,##0.00');
            $nombre = "Libro_Mayor_{$cuenta->codigo}_{$desde->format('Ymd')}_{$hasta->format('Ymd')}.xlsx";
            $columnas = ['A', 'B', 'C', 'D', 'E', 'F'];
        } else {
            $datos = $mayor->balanceComprobacion($desde, $hasta);
            $sheet->setTitle('Balance de Comprobación');
            $sheet->setCellValue('A2', "BALANCE DE COMPROBACIÓN – {$periodo}");
            $sheet->fromArray(['Cuenta', 'Denominación', 'Saldo anterior', 'Debe', 'Haber', 'Saldo deudor', 'Saldo acreedor'], null, 'A4');
            $sheet->getStyle('A4:G4')->applyFromArray($estiloCabecera);
            $fila = 5;
            foreach ($datos['cuentas'] as $c) {
                $sheet->fromArray([$c['codigo'], $c['nombre'], $c['saldo_anterior'], $c['debe'], $c['haber'], $c['saldo_deudor'], $c['saldo_acreedor']], null, "A{$fila}");
                $fila++;
            }
            $t = $datos['totales'];
            $sheet->fromArray(['', 'TOTALES', '', $t['debe'], $t['haber'], $t['saldo_deudor'], $t['saldo_acreedor']], null, "A{$fila}");
            $sheet->getStyle("A{$fila}:G{$fila}")->getFont()->setBold(true);
            $sheet->getStyle("C5:G{$fila}")->getNumberFormat()->setFormatCode('#,##0.00');
            $nombre = "Balance_Comprobacion_{$desde->format('Ymd')}_{$hasta->format('Ymd')}.xlsx";
            $columnas = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];
        }

        foreach ($columnas as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
        }, $nombre, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function rangoFechas(Request $request): array
    {
        $desde = $request->filled('desde') ? Carbon::parse($request->input('desde')) : Carbon::today()->startOfMonth();
        $hasta = $request->filled('hasta') ? Carbon::parse($request->input('hasta')) : Carbon::today()->endOfMonth();

        if ($hasta->lessThan($desde)) {
            [$desde, $hasta] = [$hasta, $desde];
        }

        return [$desde->startOfDay(), $hasta->startOfDay()];
    }
}
