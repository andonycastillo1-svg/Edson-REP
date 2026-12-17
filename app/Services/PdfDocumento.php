<?php

namespace App\Services;

use Dompdf\Dompdf;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;

class PdfDocumento
{
    public static function descargar(View $vista, string $nombre): Response
    {
        return response(self::generar($vista), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$nombre.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function generar(View $vista): string
    {
        $papel = $vista->getData()['formato']['papel'] ?? $vista->getData()['plantilla']['papel'] ?? 'letter';
        $pdf = new Dompdf([
            'isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false,
            'defaultFont' => 'DejaVu Sans', 'defaultMediaType' => 'print',
        ]);
        $pdf->setPaper(isset(DisenoDocumento::PAPELES[$papel]) ? $papel : 'letter');
        $pdf->loadHtml($vista->with('pdfServidor', true)->render());
        $pdf->render();

        return $pdf->output();
    }
}
