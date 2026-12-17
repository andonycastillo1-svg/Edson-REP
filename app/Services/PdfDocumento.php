<?php

namespace App\Services;

use Dompdf\Dompdf;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;

class PdfDocumento
{
    public static function descargar(View $vista, string $nombre): Response
    {
        $pdf = new Dompdf([
            'isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false,
            'defaultFont' => 'DejaVu Sans', 'defaultMediaType' => 'print',
        ]);
        $pdf->setPaper('letter');
        $pdf->loadHtml($vista->with('pdfServidor', true)->render());
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$nombre.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
