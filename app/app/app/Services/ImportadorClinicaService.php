<?php

namespace App\Services;

use App\Enums\ResultadoExamen;
use App\Enums\TipoExamenOcupacional;
use App\Models\Rrhh\ExamenOcupacional;
use App\Models\Rrhh\TipoEvaluacionMedica;
use App\Models\Rrhh\Trabajador;
use App\Services\Rrhh\EvaluacionMedicaService;
use App\Support\Validacion\Reglas;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ImportadorClinicaService
{
    /**
     * Procesa un archivo (CSV, JSON o Excel XLSX) con resultados de exámenes ocupacionales.
     *
     * @return array{total_procesados: int, exitosos: int, errores: list<string>, examenes_ids: list<int>}
     */
    public function procesarArchivo(UploadedFile $archivo): array
    {
        $extension = strtolower($archivo->getClientOriginalExtension());
        $filas = [];

        if ($extension === 'json') {
            $contenido = file_get_contents($archivo->getRealPath());
            $filas = json_decode($contenido, true);
            if (! is_array($filas)) {
                throw new InvalidArgumentException('El archivo JSON no tiene una estructura de lista válida.');
            }
        } elseif (in_array($extension, ['csv', 'txt'])) {
            $filas = $this->leerCsv($archivo->getRealPath());
        } elseif (in_array($extension, ['xlsx', 'xls'])) {
            $filas = $this->leerExcel($archivo->getRealPath());
        } else {
            throw new InvalidArgumentException("Formato no soportado (.{$extension}). Utilice CSV, JSON o Excel (.xlsx).");
        }

        return $this->procesarRegistros($filas);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function leerCsv(string $ruta): array
    {
        $filas = [];
        if (($gestor = fopen($ruta, 'r')) !== false) {
            $encabezados = fgetcsv($gestor, 1000, ',');
            if (! $encabezados) {
                fclose($gestor);

                return [];
            }

            // Normalizar encabezados (quitar BOM y espacios)
            $encabezados = array_map(fn ($h) => trim(str_replace("\xEF\xBB\xBF", '', strtolower((string) $h))), $encabezados);

            while (($datos = fgetcsv($gestor, 1000, ',')) !== false) {
                if (count($datos) === count($encabezados)) {
                    $filas[] = array_combine($encabezados, $datos);
                }
            }
            fclose($gestor);
        }

        return $filas;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function leerExcel(string $ruta): array
    {
        $spreadsheet = IOFactory::load($ruta);
        $hoja = $spreadsheet->getActiveSheet();
        $filasMatriz = $hoja->toArray();

        if (empty($filasMatriz)) {
            return [];
        }

        $encabezados = array_map(fn ($h) => trim(strtolower((string) $h)), array_shift($filasMatriz));
        $filas = [];

        foreach ($filasMatriz as $datos) {
            if (count($datos) >= count($encabezados) && ! empty(array_filter($datos))) {
                $filas[] = array_combine($encabezados, array_slice($datos, 0, count($encabezados)));
            }
        }

        return $filas;
    }

    /**
     * Procesa las filas del lote clínico. Cada fila crea un EMO con su batería de exámenes;
     * el dictamen y el vencimiento se calculan con EvaluacionMedicaService (misma regla que el registro manual).
     *
     * @param  list<array<string, mixed>>  $registros
     * @return array{total_procesados: int, exitosos: int, errores: list<string>, examenes_ids: list<int>}
     */
    public function procesarRegistros(array $registros): array
    {
        $exitosos = 0;
        $errores = [];
        $examenesIds = [];
        $evaluacion = app(EvaluacionMedicaService::class);

        $tiposCatalogo = TipoEvaluacionMedica::where('activo', true)->get()->keyBy(fn ($t) => strtoupper($t->codigo));

        $mapeoPruebas = [
            'CLINICO' => ['clinico', 'examen_clinico', 'medico_general', 'medico'],
            'PSIC' => ['psicologico', 'psico', 'psicologia'],
            'PSICOTEC' => ['psicotecnico', 'psicosensometrico', 'psicotecnia'],
            'AUDIO' => ['audiometria', 'audio'],
            'ESPIRO' => ['espirometria', 'pulmonar'],
            'RX_OIT' => ['rayos_x', 'rx', 'rx_oit', 'torax'],
            'OFTALMO' => ['oftalmologia', 'vista', 'agudeza_visual'],
            'LAB_TOX' => ['laboratorio', 'toxicologico', 'sangre'],
            'ALT_ESTR' => ['altura', 'altura_estructural', 'test_altura'],
            'OSTEO_CARDIO' => ['osteomuscular', 'esfuerzo', 'cardio'],
        ];

        foreach ($registros as $idx => $fila) {
            $numFila = $idx + 2;
            $fila = array_change_key_case((array) $fila, CASE_LOWER);

            $dni = trim((string) ($fila['dni'] ?? $fila['documento'] ?? ''));
            if (! $dni) {
                $errores[] = "Fila {$numFila}: El campo DNI es obligatorio.";

                continue;
            }

            $trabajador = Trabajador::where('dni', $dni)->first();
            if (! $trabajador) {
                $errores[] = "Fila {$numFila}: No se encontró trabajador con DNI {$dni}.";

                continue;
            }

            try {
                $fechaExamen = ! empty($fila['fecha_examen']) ? Carbon::parse((string) $fila['fecha_examen']) : Carbon::today();
            } catch (\Throwable) {
                $errores[] = "Fila {$numFila}: La fecha de examen no es válida.";

                continue;
            }

            if ($fechaExamen->gt(Carbon::today()) || $fechaExamen->lt(Carbon::today()->subYears(2))) {
                $errores[] = "Fila {$numFila}: La fecha de examen debe estar entre hace 2 años y hoy.";

                continue;
            }

            $clinica = Reglas::limpiarEspacios((string) ($fila['clinica'] ?? '')) ?: 'Clínica Ocupacional Trujillo';
            $valClinica = Validator::make(['clinica' => $clinica], ['clinica' => Reglas::nombreCatalogo(max: 150)]);
            if ($valClinica->fails()) {
                $errores[] = "Fila {$numFila}: ".$valClinica->errors()->first('clinica');

                continue;
            }
            $tipoMotivo = strtoupper(trim((string) ($fila['tipo_emo'] ?? $fila['tipo'] ?? 'PERIODICO')));
            $enumMotivo = match ($tipoMotivo) {
                'INGRESO' => TipoExamenOcupacional::INGRESO,
                'RETIRO' => TipoExamenOcupacional::RETIRO,
                default => TipoExamenOcupacional::PERIODICO,
            };

            $detalles = [];
            foreach ($mapeoPruebas as $codTipo => $aliasList) {
                $valorResultado = null;
                foreach ($aliasList as $alias) {
                    if (isset($fila[$alias]) && trim((string) $fila[$alias]) !== '') {
                        $valorResultado = strtoupper(trim((string) $fila[$alias]));
                        break;
                    }
                }

                if ($valorResultado === null || ! isset($tiposCatalogo[$codTipo])) {
                    continue;
                }

                $detalles[] = [
                    'tipo_evaluacion_id' => $tiposCatalogo[$codTipo]->id,
                    'resultado' => match ($valorResultado) {
                        'APTO' => ResultadoExamen::APTO,
                        'APTO_CON_RESTRICCIONES', 'OBSERVADO', 'RESTRICCION' => ResultadoExamen::APTO_CON_RESTRICCIONES,
                        default => ResultadoExamen::NO_APTO,
                    },
                    'observaciones' => $fila['obs_'.strtolower($codTipo)] ?? null,
                ];
            }

            $observaciones = $fila['diagnostico_general'] ?? $fila['observaciones'] ?? 'Importado de lote clínico';

            if ($detalles === []) {
                // Sin desglose: se registra el dictamen global informado por la clínica.
                $resG = strtoupper(trim((string) ($fila['resultado_global'] ?? '')));
                $resultadoGlobal = ResultadoExamen::tryFrom($resG);
                if (! $resultadoGlobal) {
                    $errores[] = "Fila {$numFila}: No hay resultados por examen ni un resultado_global válido.";

                    continue;
                }

                $emo = ExamenOcupacional::create([
                    'trabajador_id' => $trabajador->id,
                    'tipo' => $enumMotivo,
                    'fecha_examen' => $fechaExamen,
                    'fecha_vencimiento' => $fechaExamen->copy()->addYear(),
                    'clinica' => $clinica,
                    'resultado' => $resultadoGlobal,
                    'observaciones' => $observaciones,
                ]);
            } else {
                $emo = $evaluacion->registrarBateria([
                    'trabajador_id' => $trabajador->id,
                    'tipo' => $enumMotivo,
                    'fecha_examen' => $fechaExamen->toDateString(),
                    'clinica' => $clinica,
                    'observaciones' => $observaciones,
                ], $detalles);
            }

            $examenesIds[] = $emo->id;
            $exitosos++;
        }

        return [
            'total_procesados' => count($registros),
            'exitosos' => $exitosos,
            'errores' => $errores,
            'examenes_ids' => $examenesIds,
        ];
    }
}
