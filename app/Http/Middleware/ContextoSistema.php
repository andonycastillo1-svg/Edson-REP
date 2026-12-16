<?php

namespace App\Http\Middleware;

use App\Services\DocumentoPrivado;
use App\Sistema\IdentidadEmpresa;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ContextoSistema
{
    public function __construct(private IdentidadEmpresa $identidad) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && ($user->acceso_activo === false || $user->role?->activo === false)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            abort(403, 'La cuenta o su rol está desactivado.');
        }

        $original = config()->getMany(['app.name', 'app.empresa', 'mail.from.name']);
        $datos = $this->identidad->datos();
        config(['app.name' => $datos['nombre'], 'app.empresa' => $datos['empresa']]);
        if ($original['mail.from.name'] === $original['app.name']) {
            config(['mail.from.name' => $this->identidad->marca()]);
        }

        try {
            return $next($request);
        } finally {
            config($original);
            foreach ($request->attributes->get('archivos_campos_sistema', []) as $ruta) {
                if (!DB::table('sistema_campo_valores')->where('valor->ruta', $ruta)->exists()
                    && !DB::table('sistema_campo_historial')->where('valor->ruta', $ruta)->exists()) {
                    DocumentoPrivado::descartar($ruta);
                }
            }
        }
    }
}
