<?php

use Illuminate\Support\Facades\Route;
use App\Query\DownloadPdfQuery;

Route::get('/', function () {
    return view('welcome');
});

$downloadPdf = function (string $filename) {
    $filename = basename($filename);
    $path = public_path('img/' . $filename);

    if (!file_exists($path)) {
        abort(404);
    }

    DownloadPdfQuery::markAsDownloaded($filename);

    return response()->download($path, $filename, [
        'Content-Type' => 'application/pdf',
    ]);
};

Route::get('/download/{filename}', $downloadPdf)->name('pdf.download');

// Links antigos (notificações já enviadas); o nginx encaminha /img/*.pdf para o Laravel
Route::get('/img/{filename}', $downloadPdf)->where('filename', '.+\.pdf');

// Só leitura: abre o PDF no navegador (inline) sem marcar DOWNLOAD_REALIZADO.
// Usada pelo PriceHub para conferir a placa; as lojas continuam usando /download.
Route::get('/visualizar/{filename}', function (string $filename) {
    $filename = basename($filename);
    $path = public_path('img/' . $filename);

    if (!is_file($path)) {
        abort(404);
    }

    $ancestors = trim("'self' " . config('services.pdf_viewer.frame_ancestors', ''));

    $response = response()->file($path, [
        'Content-Type' => 'application/pdf',
        'Content-Security-Policy' => "frame-ancestors {$ancestors}",
    ]);
    $response->setContentDisposition('inline', $filename);

    return $response;
})->where('filename', '[^/]+\.pdf')
    // Sem sessão nem cookies: a rota é só leitura e não pode gravar nada (nem sessão em banco).
    ->withoutMiddleware('web')
    ->name('pdf.visualizar');
