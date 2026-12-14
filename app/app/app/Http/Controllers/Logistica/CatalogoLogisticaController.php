<?php

namespace App\Http\Controllers\Logistica;

use App\Http\Controllers\Controller;
use App\Models\Core\Sede;
use App\Models\Core\UnidadMedida;
use App\Models\Logistica\Almacen;
use App\Models\Logistica\CategoriaMaterial;
use App\Models\Logistica\Material;
use App\Models\Logistica\Proveedor;
use App\Support\Validacion\Reglas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CatalogoLogisticaController extends Controller
{
    public function materiales(Request $request): Response
    {
        $buscar = trim((string) $request->query('buscar', ''));
        $categoriaId = $request->query('categoria_id');
        $estado = $request->query('estado', 'activos');

        $materiales = Material::query()
            ->when($estado === 'inactivos', static fn ($q) => $q->where('activo', false))
            ->when($estado === 'activos', static fn ($q) => $q->where('activo', true))
            ->when($buscar !== '', static function ($query) use ($buscar): void {
                $query->where(static function ($q) use ($buscar): void {
                    $q->where('codigo', 'like', "%{$buscar}%")
                        ->orWhere('nombre', 'like', "%{$buscar}%");
                });
            })
            ->when($categoriaId, static fn ($q) => $q->where('categoria_id', $categoriaId))
            ->with(['categoria', 'unidadMedida'])
            ->withSum('stocks as stock_total', 'cantidad')
            ->orderBy('codigo')
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('logistica/materiales', [
            'materiales' => $materiales,
            'categorias' => CategoriaMaterial::query()->orderBy('nombre')->get(),
            'unidadesMedida' => UnidadMedida::query()->activos()->orderBy('nombre')->get(),
            'almacenes' => Almacen::query()->with('sede')->orderBy('codigo')->get(),
            'sedes' => Sede::query()->activos()->orderBy('nombre')->get(),
            'filtros' => [
                'buscar' => $buscar,
                'categoria_id' => $categoriaId ? (int) $categoriaId : null,
                'estado' => $estado,
            ],
        ]);
    }

    public function storeMaterial(Request $request): RedirectResponse
    {
        $request->merge([
            'codigo' => Reglas::aMayusculas($request->input('codigo')),
            'nombre' => Reglas::limpiarEspacios($request->input('nombre')),
        ]);

        $datos = $request->validate([
            'codigo' => array_merge(Reglas::codigoInterno(), [Rule::unique('materiales', 'codigo')]),
            'nombre' => Reglas::nombreCatalogo(max: 160),
            'descripcion' => Reglas::textoLibre(requerido: false, max: 255),
            'categoria_id' => ['required', 'exists:categorias_material,id'],
            'unidad_medida_id' => ['required', 'exists:unidades_medida,id'],
            'stock_minimo' => Reglas::cantidad(permitirCero: true),
            'costo_referencial' => Reglas::monto(permitirCero: true),
        ], [
            'codigo.unique' => 'Ya existe un material con ese código.',
        ]);

        Material::query()->create(array_merge($datos, [
            'activo' => true,
        ]));

        return back()->with('exito', 'Material registrado correctamente.');
    }

    public function updateMaterial(Request $request, Material $material): RedirectResponse
    {
        $request->merge([
            'codigo' => Reglas::aMayusculas($request->input('codigo')),
            'nombre' => Reglas::limpiarEspacios($request->input('nombre')),
        ]);

        $datos = $request->validate([
            'codigo' => array_merge(Reglas::codigoInterno(), [Rule::unique('materiales', 'codigo')->ignore($material->id)]),
            'nombre' => Reglas::nombreCatalogo(max: 160),
            'descripcion' => Reglas::textoLibre(requerido: false, max: 255),
            'categoria_id' => ['required', 'exists:categorias_material,id'],
            'unidad_medida_id' => ['required', 'exists:unidades_medida,id'],
            'stock_minimo' => Reglas::cantidad(permitirCero: true),
            'costo_referencial' => Reglas::monto(permitirCero: true),
        ]);

        $material->update($datos);

        return back()->with('exito', 'Material actualizado correctamente.');
    }

    public function toggleMaterial(Material $material): RedirectResponse
    {
        $nuevoEstado = ! $material->activo;
        $material->update(['activo' => $nuevoEstado]);

        return back()->with('exito', $nuevoEstado ? 'Material activado.' : 'Material desactivado.');
    }

    public function storeCategoria(Request $request): RedirectResponse
    {
        $request->merge(['nombre' => Reglas::limpiarEspacios($request->input('nombre'))]);

        $datos = $request->validate([
            'nombre' => array_merge(Reglas::nombreCatalogo(max: 100), [Rule::unique('categorias_material', 'nombre')]),
            'descripcion' => Reglas::textoLibre(requerido: false, max: 255),
        ]);

        CategoriaMaterial::query()->create(array_merge($datos, ['activo' => true]));

        return back()->with('exito', 'Categoría creada correctamente.');
    }

    public function updateCategoria(Request $request, CategoriaMaterial $categoria): RedirectResponse
    {
        $request->merge(['nombre' => Reglas::limpiarEspacios($request->input('nombre'))]);

        $datos = $request->validate([
            'nombre' => array_merge(Reglas::nombreCatalogo(max: 100), [Rule::unique('categorias_material', 'nombre')->ignore($categoria->id)]),
            'descripcion' => Reglas::textoLibre(requerido: false, max: 255),
        ]);

        $categoria->update($datos);

        return back()->with('exito', 'Categoría actualizada correctamente.');
    }

    public function toggleCategoria(CategoriaMaterial $categoria): RedirectResponse
    {
        $nuevoEstado = ! $categoria->activo;
        $categoria->update(['activo' => $nuevoEstado]);

        return back()->with('exito', $nuevoEstado ? 'Categoría activada.' : 'Categoría desactivada.');
    }

    public function storeAlmacen(Request $request): RedirectResponse
    {
        $request->merge([
            'codigo' => Reglas::aMayusculas($request->input('codigo')),
            'nombre' => Reglas::limpiarEspacios($request->input('nombre')),
        ]);

        $datos = $request->validate([
            'codigo' => array_merge(Reglas::codigoInterno(max: 20), [Rule::unique('almacenes', 'codigo')]),
            'nombre' => Reglas::nombreCatalogo(max: 120),
            'sede_id' => ['required', 'exists:sedes,id'],
            'es_principal' => ['boolean'],
        ]);

        Almacen::query()->create(array_merge($datos, [
            'es_principal' => (bool) ($datos['es_principal'] ?? false),
            'activo' => true,
        ]));

        return back()->with('exito', 'Almacén registrado correctamente.');
    }

    public function proveedores(Request $request): Response
    {
        $buscar = trim((string) $request->query('buscar', ''));
        $estado = $request->query('estado', 'activos');

        $proveedores = Proveedor::query()
            ->when($estado === 'inactivos', static fn ($q) => $q->where('activo', false))
            ->when($estado === 'activos', static fn ($q) => $q->where('activo', true))
            ->when($buscar !== '', static function ($query) use ($buscar): void {
                $query->where(static function ($q) use ($buscar): void {
                    $q->where('ruc', 'like', "%{$buscar}%")
                        ->orWhere('razon_social', 'like', "%{$buscar}%")
                        ->orWhere('contacto', 'like', "%{$buscar}%");
                });
            })
            ->orderBy('razon_social')
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('logistica/proveedores', [
            'proveedores' => $proveedores,
            'filtros' => [
                'buscar' => $buscar,
                'estado' => $estado,
            ],
        ]);
    }

    public function storeProveedor(Request $request): RedirectResponse
    {
        $request->merge([
            'razon_social' => Reglas::limpiarEspacios($request->input('razon_social')),
            'contacto' => Reglas::limpiarEspacios($request->input('contacto')),
            'telefono' => Reglas::limpiarTelefono($request->input('telefono')),
            'email' => Reglas::aMinusculas($request->input('email')),
        ]);

        $datos = $request->validate([
            'ruc' => array_merge(Reglas::ruc(), [Rule::unique('proveedores', 'ruc')]),
            'razon_social' => Reglas::razonSocial(max: 180),
            'contacto' => Reglas::nombrePersona(requerido: false, max: 120),
            'telefono' => Reglas::telefono(requerido: false),
            'email' => Reglas::correo(requerido: false, max: 120),
            'direccion' => Reglas::textoLibre(requerido: false, max: 200),
            'condicion_pago' => Reglas::nombreCatalogo(max: 60),
            'observaciones' => Reglas::textoLibre(requerido: false, max: 1000),
        ], [
            'ruc.unique' => 'Ya existe un proveedor registrado con ese RUC.',
        ]);

        Proveedor::query()->create(array_merge($datos, ['activo' => true]));

        return back()->with('exito', 'Proveedor registrado correctamente.');
    }

    public function updateProveedor(Request $request, Proveedor $proveedor): RedirectResponse
    {
        $request->merge([
            'razon_social' => Reglas::limpiarEspacios($request->input('razon_social')),
            'contacto' => Reglas::limpiarEspacios($request->input('contacto')),
            'telefono' => Reglas::limpiarTelefono($request->input('telefono')),
            'email' => Reglas::aMinusculas($request->input('email')),
        ]);

        $datos = $request->validate([
            'ruc' => array_merge(Reglas::ruc(), [Rule::unique('proveedores', 'ruc')->ignore($proveedor->id)]),
            'razon_social' => Reglas::razonSocial(max: 180),
            'contacto' => Reglas::nombrePersona(requerido: false, max: 120),
            'telefono' => Reglas::telefono(requerido: false),
            'email' => Reglas::correo(requerido: false, max: 120),
            'direccion' => Reglas::textoLibre(requerido: false, max: 200),
            'condicion_pago' => Reglas::nombreCatalogo(max: 60),
            'observaciones' => Reglas::textoLibre(requerido: false, max: 1000),
        ]);

        $proveedor->update($datos);

        return back()->with('exito', 'Proveedor actualizado correctamente.');
    }

    public function toggleProveedor(Proveedor $proveedor): RedirectResponse
    {
        $nuevoEstado = ! $proveedor->activo;
        $proveedor->update(['activo' => $nuevoEstado]);

        return back()->with('exito', $nuevoEstado ? 'Proveedor activado.' : 'Proveedor desactivado.');
    }
}
