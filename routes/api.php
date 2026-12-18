<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CreateLog;
use App\Http\Controllers\GenerateImage;
use App\Http\Controllers\PriceHub\PlacasGeradas;
use App\Http\Middleware\TokenPriceHub;
use App\Http\Controllers\RecoverAllFamilias;
use App\Http\Controllers\RecoverFamilias;
use App\Http\Controllers\RecoverPdf;
use App\Http\Controllers\RecoverPdfByPromotion;
use App\Http\Controllers\RecoverPdfByStore;
use App\Http\Controllers\RecoverPdfTemplate;
use App\Http\Controllers\RecoverPromotionTypes;
use App\Http\Controllers\RecoverPromotions;
use App\Http\Controllers\RecoverTemplates;
use App\Http\Controllers\RecoverTemplatesProducts;
use App\Http\Controllers\RecoverTypePage;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login']);

Route::post('create-log', CreateLog::class);
Route::post('generate-image', GenerateImage::class);
Route::post('print', [GenerateImage::class, 'print']);
Route::get('recoverFamilias', RecoverFamilias::class);
Route::get('recoverAllFamilias', RecoverAllFamilias::class);
Route::get('recoverPdf', RecoverPdf::class);
Route::get('recoverPdfByPromotion', RecoverPdfByPromotion::class);
Route::get('recoverPdfByStore', RecoverPdfByStore::class);
Route::get('recoverPdfTemplate', RecoverPdfTemplate::class);
//Route::get('recoverPdfTemplateByStore', RecoverPdfTemplatesByStore::class);
Route::get('recoverPromotions', RecoverPromotions::class);
Route::get('recoverPromotionTypes', RecoverPromotionTypes::class);
Route::get('recoverTemplates', RecoverTemplates::class);
Route::get('recoverTemplatesProducts', RecoverTemplatesProducts::class);
Route::get('recoverTypePage', RecoverTypePage::class);

// PriceHub: placas e etiquetas já geradas por loja e dia (só leitura, token próprio)
Route::middleware(TokenPriceHub::class)->group(function () {
    Route::get('pricehub/placas-geradas', PlacasGeradas::class);
    Route::get('pricehub/placas-geradas/{requisicao}', [PlacasGeradas::class, 'detalhe'])->whereNumber('requisicao');
});
