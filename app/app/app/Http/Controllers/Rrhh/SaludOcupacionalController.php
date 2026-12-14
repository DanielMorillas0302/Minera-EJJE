<?php

namespace App\Http\Controllers\Rrhh;

use App\Enums\EstadoTrabajador;
use App\Enums\ResultadoExamen;
use App\Enums\RolUsuario;
use App\Enums\TipoExamenOcupacional;
use App\Http\Controllers\Controller;
use App\Models\Rrhh\ExamenOcupacional;
use App\Models\Rrhh\TipoEvaluacionMedica;
use App\Models\Rrhh\Trabajador;
use App\Services\ImportadorClinicaService;
use App\Services\Rrhh\EvaluacionMedicaService;
use App\Support\Validacion\Reglas;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SaludOcupacionalController extends Controller
{
    public function __construct(
        protected ImportadorClinicaService $importadorClinicaService,
        protected EvaluacionMedicaService $evaluacionMedicaService,
    ) {}

    /**
     * Centro de Salud Ocupacional, catálogo y desgloses de EMO.
     */
    public function index(Request $request): Response
    {
        $pestana = $request->input('tab', 'evaluaciones');
        $buscar = $request->input('buscar');
        $resultado = $request->input('resultado');

        // Catálogo completo (activos e inactivos) para el mantenedor; el formulario usa solo los activos.
        $tiposEvaluaciones = TipoEvaluacionMedica::query()
            ->withCount('detalles')
            ->orderByDesc('activo')
            ->orderBy('es_obligatorio_mina', 'desc')
            ->orderBy('nombre')
            ->get();

        $esMedicoAutorizado = $request->user()->tieneRol(RolUsuario::ADMIN, RolUsuario::RRHH_JEFE, RolUsuario::RRHH_ASISTENTE);

        $examenesQuery = ExamenOcupacional::with(['trabajador', 'detalles.tipoEvaluacion', 'detalles.adjuntos', 'adjuntos'])
            ->orderByDesc('fecha_examen');

        if ($buscar) {
            $examenesQuery->whereHas('trabajador', function ($q) use ($buscar) {
                $q->where('nombres', 'LIKE', "%{$buscar}%")
                    ->orWhere('apellidos', 'LIKE', "%{$buscar}%")
                    ->orWhere('dni', 'LIKE', "%{$buscar}%");
            });
        }

        if ($resultado) {
            $examenesQuery->where('resultado', $resultado);
        }

        $examenes = $examenesQuery->paginate(15)->withQueryString();

        // Confidencialidad médica: fuera de RR.HH./Administración solo se muestra la vigencia, no los resultados.
        if (! $esMedicoAutorizado) {
            $examenes->through(function (ExamenOcupacional $e) {
                $e->setRelation('detalles', collect());
                $e->setRelation('adjuntos', collect());
                $e->setAttribute('observaciones', null);
                $e->setAttribute('restricciones', null);

                return $e;
            });
        }

        // Métricas de salud ocupacional
        $hoy = Carbon::today();
        $totalEmos = ExamenOcupacional::count();
        $aptos = ExamenOcupacional::where('resultado', 'APTO')->count();
        $aptosRestriccion = ExamenOcupacional::where('resultado', 'APTO_CON_RESTRICCIONES')->count();
        $noAptos = ExamenOcupacional::where('resultado', 'NO_APTO')->count();

        $vencidos = ExamenOcupacional::whereDate('fecha_vencimiento', '<', $hoy)->count();
        $porVencer = ExamenOcupacional::whereDate('fecha_vencimiento', '>=', $hoy)
            ->whereDate('fecha_vencimiento', '<=', $hoy->copy()->addDays(30))
            ->count();

        $trabajadores = Trabajador::activos()
            ->where('estado', EstadoTrabajador::ACTIVO->value)
            ->orderBy('apellidos')
            ->get(['id', 'dni', 'nombres', 'apellidos']);

        return Inertia::render('rrhh/salud-ocupacional', [
            'pestanaActiva' => $pestana,
            'trabajadores' => $trabajadores,
            'motivos' => array_map(fn (TipoExamenOcupacional $t) => ['value' => $t->value, 'label' => $t->etiqueta()], TipoExamenOcupacional::cases()),
            'esMedicoAutorizado' => $esMedicoAutorizado,
            'trabajadorPreseleccionado' => $request->integer('trabajador_id') ?: null,
            'tiposEvaluaciones' => $tiposEvaluaciones,
            'examenes' => $examenes,
            'metricas' => [
                'total_emos' => $totalEmos,
                'aptos' => $aptos,
                'aptos_restriccion' => $aptosRestriccion,
                'no_aptos' => $noAptos,
                'vencidos' => $vencidos,
                'por_vencer' => $porVencer,
                'porcentaje_aptitud' => $totalEmos > 0 ? round((($aptos + $aptosRestriccion) / $totalEmos) * 100, 1) : 0,
            ],
            'filtros' => [
                'buscar' => $buscar,
                'resultado' => $resultado,
            ],
        ]);
    }

    /**
     * Registro de nuevo tipo de examen médico en el catálogo.
     */
    public function storeTipoEvaluacion(Request $request): RedirectResponse
    {
        $request->merge([
            'codigo' => Reglas::aMayusculas($request->input('codigo')),
            'nombre' => Reglas::limpiarEspacios($request->input('nombre')),
        ]);

        $validated = $request->validate([
            'codigo' => array_merge(Reglas::codigoInterno(max: 20), ['unique:tipos_evaluaciones_medicas,codigo']),
            'nombre' => Reglas::nombreCatalogo(max: 100),
            'descripcion' => Reglas::textoLibre(requerido: false, max: 500),
            'es_obligatorio_mina' => 'boolean',
            'vigencia_meses' => 'required|integer|min:1|max:36',
        ]);

        TipoEvaluacionMedica::create($validated);

        return redirect()->route('rrhh.salud.index', ['tab' => 'catalogo'])
            ->with('exito', 'Tipo de evaluación médica agregado al catálogo correctamente.');
    }

    /**
     * Fase 9.4 – Edición de un tipo de examen del catálogo.
     */
    public function updateTipoEvaluacion(Request $request, TipoEvaluacionMedica $tipo): RedirectResponse
    {
        $request->merge([
            'codigo' => Reglas::aMayusculas($request->input('codigo')),
            'nombre' => Reglas::limpiarEspacios($request->input('nombre')),
        ]);

        $validated = $request->validate([
            'codigo' => array_merge(Reglas::codigoInterno(max: 20), [Rule::unique('tipos_evaluaciones_medicas', 'codigo')->ignore($tipo->id)]),
            'nombre' => Reglas::nombreCatalogo(max: 100),
            'descripcion' => Reglas::textoLibre(requerido: false, max: 500),
            'es_obligatorio_mina' => 'boolean',
            'vigencia_meses' => 'required|integer|min:1|max:36',
        ]);

        $tipo->update($validated);

        return redirect()->route('rrhh.salud.index', ['tab' => 'catalogo'])
            ->with('exito', "Tipo de evaluación {$tipo->codigo} actualizado correctamente.");
    }

    /**
     * Fase 9.4 – Activar / desactivar un tipo de examen (no se borra: ya puede tener resultados).
     */
    public function toggleTipoEvaluacion(TipoEvaluacionMedica $tipo): RedirectResponse
    {
        $tipo->update(['activo' => ! $tipo->activo]);

        return redirect()->route('rrhh.salud.index', ['tab' => 'catalogo'])
            ->with('exito', "Tipo de evaluación {$tipo->codigo} ".($tipo->activo ? 'activado' : 'desactivado').'.');
    }

    /**
     * Fase 9.4 – Registro manual del EMO con su batería: un renglón por examen con resultado,
     * valor, hallazgos, restricciones y PDF propio. El dictamen global se calcula automáticamente.
     */
    public function storeBateria(Request $request): RedirectResponse
    {
        $request->merge([
            'clinica' => Reglas::limpiarEspacios($request->input('clinica')),
        ]);

        $datos = $request->validate([
            'trabajador_id' => ['required', 'integer', 'exists:trabajadores,id'],
            'tipo' => ['required', Rule::in(TipoExamenOcupacional::valores())],
            'fecha_examen' => Reglas::fechaRango(min: Reglas::haceAnios(2), max: Reglas::hoy()),
            'fecha_vencimiento' => [
                'nullable',
                'date',
                'after:fecha_examen',
                function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                    $examen = $request->input('fecha_examen');
                    if (! $examen || ! $value) {
                        return;
                    }
                    try {
                        $maxVenc = Carbon::parse((string) $examen)->addMonths(36);
                        if (Carbon::parse((string) $value)->gt($maxVenc)) {
                            $fail('La fecha de vencimiento no puede superar los 36 meses desde el examen.');
                        }
                    } catch (\Throwable) {
                        // Ignorar si la fecha base es inválida
                    }
                },
            ],
            'clinica' => Reglas::nombreCatalogo(max: 150),
            'observaciones' => Reglas::textoLibre(requerido: false, max: 2000),
            'archivo' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'detalles' => ['required', 'array', 'min:1'],
            'detalles.*.tipo_evaluacion_id' => ['required', 'distinct', Rule::exists('tipos_evaluaciones_medicas', 'id')->where('activo', true)],
            'detalles.*.resultado' => ['required', Rule::in(ResultadoExamen::valores())],
            'detalles.*.valor_resultado' => Reglas::textoLibre(requerido: false, max: 150),
            'detalles.*.hallazgos' => Reglas::textoLibre(requerido: false, max: 2000),
            'detalles.*.diagnostico' => Reglas::textoLibre(requerido: false, max: 2000),
            'detalles.*.restricciones' => Reglas::textoLibre(requerido: false, max: 1000),
            'detalles.*.observaciones' => Reglas::textoLibre(requerido: false, max: 1000),
            'detalles.*.archivo' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ], [
            'trabajador_id.required' => 'Selecciona el trabajador.',
            'clinica.required' => 'Ingresa la clínica o centro médico.',
            'detalles.required' => 'Marca al menos un examen realizado.',
            'detalles.min' => 'Marca al menos un examen realizado.',
            'detalles.*.tipo_evaluacion_id.distinct' => 'No repitas el mismo examen en la batería.',
            'detalles.*.resultado.required' => 'Indica el resultado de cada examen realizado.',
            'fecha_vencimiento.after' => 'La fecha de vencimiento no puede ser anterior a la fecha del examen.',
            'detalles.*.archivo.mimes' => 'Los resultados deben ser PDF, JPG o PNG.',
            'detalles.*.archivo.max' => 'Cada archivo de resultado no debe superar los 5 MB.',
        ]);

        $cabecera = $datos;
        $cabecera['archivo'] = $request->file('archivo');
        $detalles = collect($datos['detalles'])
            ->map(fn (array $d, $i) => $d + ['archivo' => $request->file("detalles.{$i}.archivo")])
            ->values()
            ->all();

        $emo = $this->evaluacionMedicaService->registrarBateria($cabecera, $detalles, $request->user());

        return redirect()->route('rrhh.salud.index', ['tab' => 'evaluaciones'])
            ->with('exito', "EMO registrado con {$emo->detalles->count()} ".($emo->detalles->count() === 1 ? 'examen' : 'exámenes').". Dictamen: {$emo->resultado->etiqueta()}.");
    }

    /**
     * Importador masivo de lote clínico en CSV, Excel o JSON.
     */
    public function importarLote(Request $request): RedirectResponse
    {
        $request->validate([
            'archivo' => ['required', 'file', 'mimes:xlsx,xls,csv,txt,json', 'max:10240'],
            'informe_pdf' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
        ]);

        $archivo = $request->file('archivo');

        try {
            $resultado = $this->importadorClinicaService->procesarArchivo($archivo);

            // Fase 9.4: el informe PDF de la clínica se adjunta a cada EMO creado por el lote.
            if ($request->hasFile('informe_pdf') && ! empty($resultado['examenes_ids'])) {
                foreach (ExamenOcupacional::whereIn('id', $resultado['examenes_ids'])->get() as $emo) {
                    $this->evaluacionMedicaService->guardarAdjunto($request->file('informe_pdf'), $emo, 'Informe de la clínica (lote importado)');
                }
            }

            $mensaje = "Se procesaron {$resultado['exitosos']} de {$resultado['total_procesados']} evaluaciones médicas correctamente.";
            if (! empty($resultado['errores'])) {
                $mensaje .= ' Observaciones: '.implode(' | ', array_slice($resultado['errores'], 0, 3));
            }

            return redirect()->route('rrhh.salud.index', ['tab' => 'evaluaciones'])
                ->with('exito', $mensaje);
        } catch (\Throwable $e) {
            return redirect()->back()->withErrors(['archivo' => 'Error al procesar el archivo: '.$e->getMessage()]);
        }
    }

    /**
     * Descarga de plantilla Excel para la clínica ocupacional.
     */
    public function descargarPlantillaExcel(): StreamedResponse
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Plantilla Clinica EMO');

        $headers = [
            'DNI',
            'Fecha_Examen',
            'Clinica',
            'Tipo_EMO',
            'Clinico',
            'Psicologico',
            'Psicotecnico',
            'Audiometria',
            'Espirometria',
            'Rayos_X',
            'Oftalmologia',
            'Laboratorio',
            'Altura',
            'Esfuerzo',
            'Diagnostico_General',
        ];

        $cols = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O'];
        foreach ($headers as $idx => $header) {
            $sheet->setCellValue($cols[$idx].'1', $header);
        }

        $sheet->getStyle('A1:O1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F766E']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        // Fila de ejemplo
        $ejemplo = [
            '45892134',
            '2026-11-20',
            'Clínica Ocupacional San Pedro - Trujillo',
            'PERIODICO',
            'APTO',
            'APTO',
            'APTO',
            'APTO',
            'APTO',
            'APTO',
            'APTO_CON_RESTRICCIONES',
            'APTO',
            'APTO',
            'APTO',
            'Apto con uso obligatorio de lentes correctivos para interior mina.',
        ];

        foreach ($ejemplo as $idx => $val) {
            $sheet->setCellValue($cols[$idx].'2', $val);
        }

        foreach ($cols as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, 'Plantilla_EMO_Clinica_SIG_AJJE.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
