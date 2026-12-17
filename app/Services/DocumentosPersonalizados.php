<?php

namespace App\Services;

use App\Models\Colaborador;
use App\Models\User;
use App\Sistema\Permisos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DocumentosPersonalizados
{
    private const PREFIJO = 'documento.personalizado.';

    public function buscar(string $tipo): array
    {
        abort_unless(preg_match('/\Ap[a-f0-9]{22}\z/', $tipo), 404);
        $json = DB::table('sistema_ajustes')->where('clave', self::PREFIJO.$tipo)->value('valor');
        abort_if($json === null, 404);

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    public function listar()
    {
        $pagina = DB::table('sistema_ajustes')->where('clave', 'like', self::PREFIJO.'%')->orderBy('clave')->paginate(12);
        $tipos = $pagina->getCollection()->map(fn ($fila) => Str::after($fila->clave, self::PREFIJO))->all();
        $versiones = DB::table('documento_formatos')->whereIn('tipo', $tipos)->groupBy('tipo')
            ->selectRaw('tipo, MAX(id) as version')->pluck('version', 'tipo');

        return $pagina->through(function ($fila) use ($versiones) {
            $tipo = Str::after($fila->clave, self::PREFIJO);

            return ['tipo' => $tipo, 'version' => $versiones[$tipo] ?? null] + json_decode($fila->valor, true, flags: JSON_THROW_ON_ERROR);
        });
    }

    public function guardar(?string $tipo, array $datos): string
    {
        $tipo ??= 'p'.bin2hex(random_bytes(11));
        $datos['revision'] = (string) Str::uuid();
        DB::table('sistema_ajustes')->upsert([[
            'clave' => self::PREFIJO.$tipo, 'valor' => json_encode($datos, JSON_THROW_ON_ERROR),
        ]], ['clave'], ['valor']);

        return $tipo;
    }

    public function borrar(string $tipo): void
    {
        if ($this->historial($tipo)) {
            throw ValidationException::withMessages(['documento' => 'El documento tiene historial. Puedes desactivarlo.']);
        }

        DB::table('sistema_ajustes')->where('clave', self::PREFIJO.$tipo)
            ->orWhere('clave', 'like', 'borrador.'.$tipo.'.%')->delete();
    }

    public function historial(string $tipo): bool
    {
        return DB::table('documento_formatos')->where('tipo', $tipo)->exists()
            || DB::table('documento_versiones_emitidas')->where('tipo', $tipo)->exists();
    }

    public function colaborador(User $usuario, string $codigo): Colaborador
    {
        $usuario = $usuario->fresh();
        abort_unless($usuario && app(Permisos::class)->ruta($usuario, 'admin.colaboradores.index'), 403);

        return Colaborador::query()->select(['codigo', 'nombre', 'puesto', 'region_id'])
            ->with('region:id,nombre')->findOrFail($codigo);
    }

    public function variables(array $identidad, string $responsable, ?Colaborador $colaborador): array
    {
        return [
            'razon_social' => $identidad['razon_social'] ?? null, 'direccion' => $identidad['direccion'] ?? null,
            'telefono' => $identidad['telefono'] ?? null, 'correo_corporativo' => $identidad['correo_corporativo'] ?? null,
            'responsable' => $responsable, 'colaborador' => $colaborador?->nombre, 'codigo' => $colaborador?->codigo,
            'puesto' => $colaborador?->puesto, 'region' => $colaborador?->region?->nombre,
        ];
    }
}
