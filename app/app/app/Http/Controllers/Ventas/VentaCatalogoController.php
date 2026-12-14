<?php

namespace App\Http\Controllers\Ventas;

use App\Http\Controllers\Controller;
use App\Models\Core\Sede;
use App\Models\Ventas\Cliente;
use App\Models\Ventas\SerieComprobante;
use App\Support\Validacion\Reglas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Fase 9.6 – Mantenedores de clientes y series de comprobantes.
 */
class VentaCatalogoController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('finanzas/ventas-catalogos', [
            'clientes' => Cliente::query()->orderByDesc('activo')->orderBy('razon_social')->get(),
            'series' => SerieComprobante::query()->with('sede')->orderBy('tipo_comprobante')->orderBy('serie')->get(),
            'sedes' => Sede::query()->activos()->orderBy('nombre')->get(['id', 'nombre']),
            'tiposDocumento' => collect(Cliente::TIPOS_DOCUMENTO)->map(fn ($l, $v) => ['value' => (string) $v, 'label' => $l])->values(),
        ]);
    }

    public function storeCliente(Request $request): RedirectResponse
    {
        $cliente = Cliente::create($this->validarCliente($request));

        return back()->with('exito', "Cliente {$cliente->razon_social} registrado.");
    }

    public function updateCliente(Request $request, Cliente $cliente): RedirectResponse
    {
        $cliente->update($this->validarCliente($request, $cliente->id));

        return back()->with('exito', "Cliente {$cliente->razon_social} actualizado.");
    }

    public function toggleCliente(Cliente $cliente): RedirectResponse
    {
        $cliente->update(['activo' => ! $cliente->activo]);

        return back()->with('exito', 'Cliente '.($cliente->activo ? 'activado' : 'desactivado').'.');
    }

    public function storeSerie(Request $request): RedirectResponse
    {
        $serie = SerieComprobante::create($this->validarSerie($request) + ['ultimo_correlativo' => 0]);

        return back()->with('exito', "Serie {$serie->serie} registrada.");
    }

    public function updateSerie(Request $request, SerieComprobante $serie): RedirectResponse
    {
        $datos = $this->validarSerie($request, $serie->id);
        // El correlativo no se edita: lo controla el sistema.
        $serie->update($datos);

        return back()->with('exito', "Serie {$serie->serie} actualizada.");
    }

    public function toggleSerie(SerieComprobante $serie): RedirectResponse
    {
        $serie->update(['activo' => ! $serie->activo]);

        return back()->with('exito', "Serie {$serie->serie} ".($serie->activo ? 'activada' : 'desactivada').'.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validarCliente(Request $request, ?int $ignorarId = null): array
    {
        $tipo = (string) $request->input('tipo_documento');

        $request->merge([
            'razon_social' => Reglas::limpiarEspacios($request->input('razon_social')),
            'telefono' => Reglas::limpiarTelefono($request->input('telefono')),
            'email' => Reglas::aMinusculas($request->input('email')),
        ]);

        $reglaDoc = match ($tipo) {
            '6' => Reglas::ruc(),
            '1' => Reglas::dni(),
            default => Reglas::carnetExtranjeria(),
        };

        return $request->validate([
            'tipo_documento' => ['required', Rule::in(array_map('strval', array_keys(Cliente::TIPOS_DOCUMENTO)))],
            'numero_documento' => array_merge($reglaDoc, [
                Rule::unique('clientes', 'numero_documento')->where('tipo_documento', $tipo)->ignore($ignorarId),
            ]),
            'razon_social' => $tipo === '1' ? Reglas::nombrePersona(max: 200) : Reglas::razonSocial(),
            'direccion' => Reglas::textoLibre(requerido: false, max: 250),
            'email' => Reglas::correo(requerido: false, max: 150),
            'telefono' => Reglas::telefono(requerido: false),
        ], [
            'numero_documento.unique' => 'Ya existe un cliente con ese documento.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validarSerie(Request $request, ?int $ignorarId = null): array
    {
        $tipo = (string) $request->input('tipo_comprobante');
        $prefijo = match ($tipo) {
            '01' => 'F',
            '03' => 'B',
            default => '[FB]',
        };

        return $request->validate([
            'tipo_comprobante' => ['required', Rule::in(['01', '03', '07'])],
            'serie' => [
                'required',
                'size:4',
                "regex:/^{$prefijo}[A-Z0-9]{3}$/",
                Rule::unique('series_comprobante', 'serie')->where('tipo_comprobante', $tipo)->ignore($ignorarId),
            ],
            'sede_id' => ['nullable', 'exists:sedes,id'],
        ], [
            'serie.regex' => 'La serie de facturas empieza con F y la de boletas con B (4 caracteres, ej. F001 / B001).',
            'serie.unique' => 'La serie ya existe para ese tipo de comprobante.',
        ]);
    }
}
