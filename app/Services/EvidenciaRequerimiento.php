<?php

namespace App\Services;

use App\Models\Consolidado;
use App\Models\User;
use App\Sistema\Ajustes;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EvidenciaRequerimiento
{
    public const IMAGEN = ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'];

    public function __construct(private Ajustes $ajustes) {}

    public function limite(): string
    {
        return (string) $this->ajustes->general('foto_limite', '200.00');
    }

    public function costos(iterable $codigos): Collection
    {
        return DB::table('productos')->whereIn('codigo', $codigos)->addSelect('codigo')->selectSub(
            DB::table('compra_detalles as d')->join('compras as c', 'c.id', '=', 'd.compra_id')
                ->whereColumn('d.producto_codigo', 'productos.codigo')->whereNotNull('c.no_factura')->orderByDesc('c.fecha_compra')->orderByDesc('c.id')
                ->select('d.precio_unitario')->limit(1),
            'costo'
        )->pluck('costo', 'codigo');
    }

    public function exigeFoto(mixed $costo): bool
    {
        return $costo === null || (int) round((float) $costo * 100) > (int) round((float) $this->limite() * 100);
    }

    public function guardar(UploadedFile $archivo, User $actor, ?string $codigo = null): array
    {
        return [
            'ruta' => DocumentoPrivado::guardar($archivo, 'inspecciones'),
            'nombre' => Str::limit($archivo->getClientOriginalName(), 240, ''),
            'producto_codigo' => $codigo,
            'cargada_por' => $actor->id,
            'cargada_en' => now(),
        ];
    }

    public function faltantes(Consolidado $consolidado): array
    {
        $participantes = $consolidado->participantes()->with('necesidades.fotos')->get();
        $costos = $this->costos($participantes->flatMap->necesidades->pluck('producto_codigo')->unique());
        $inspecciones = $consolidado->inspecciones()->with('fotos')->get()->groupBy('colaborador_codigo');
        $resultado = ['fotos' => [], 'costos' => []];
        foreach ($participantes as $persona) {
            $fotos = $inspecciones->get($persona->colaborador_codigo, collect())->flatMap->fotos;
            foreach ($persona->necesidades->where('cantidad', '>', 0) as $fila) {
                $costo = $costos->get($fila->producto_codigo);
                $referencia = $persona->colaborador_codigo.' · '.$fila->producto_codigo;
                if ($costo === null) {
                    $resultado['costos'][] = $referencia;
                }
                if ($this->exigeFoto($costo) && $fila->fotos->isEmpty() && !$fotos->contains('producto_codigo', $fila->producto_codigo)) {
                    $resultado['fotos'][$fila->id] = $referencia;
                }
            }
        }

        return $resultado;
    }

    public function validarCaptura(Collection $lineas, array $archivos, Collection $existentes): void
    {
        if (!config('flujo.evidencia_por_costo')) {
            return;
        }
        $costos = $this->costos($lineas->pluck('producto_codigo'));
        foreach ($lineas as $id => $linea) {
            $codigo = $linea['producto_codigo'];
            if ($this->exigeFoto($costos->get($codigo)) && empty($archivos[$id]) && !$existentes->contains('producto_codigo', $codigo)) {
                throw ValidationException::withMessages(['fotos_producto.'.$id => 'Adjunta una foto del artículo actual para '.$linea['etiqueta'].'.']);
            }
        }
    }
}
