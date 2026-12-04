<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Kintai\Bundles\StorePhotos\Http\ImageController;
use Kintai\Bundles\StorePhotos\Http\PhotosController;

// Chargé dans le groupe du noyau : préfixe /extensions/store-photos, noms bundle.store-photos.*, middlewares web, auth et bundle.
// Le middleware ne vérifie que « droit détenu quelque part » : le magasin visé est revérifié dans `Acces` (hors périmètre ou
// inconnu : 404 identique ; droit d'action manquant : 403). Magasin, jour et chemins ne sont jamais lus dans la requête.
Route::get('/', [PhotosController::class, 'index'])->middleware('permission:store_photos.view')->name('index');
Route::get('/magasins/{magasin}/envoyer', [PhotosController::class, 'form'])->middleware('permission:store_photos.create')->whereNumber('magasin')->name('form');
Route::post('/magasins/{magasin}/envois', [PhotosController::class, 'store'])->middleware('permission:store_photos.create')->whereNumber('magasin')->name('store');
Route::get('/envois/{envoi}', [PhotosController::class, 'show'])->middleware('permission:store_photos.view')->whereNumber('envoi')->name('show');
Route::post('/envois/{envoi}/supprimer', [PhotosController::class, 'destroy'])->middleware('permission:store_photos.delete')->whereNumber('envoi')->name('destroy');
Route::post('/images/{image}/supprimer', [PhotosController::class, 'destroyImage'])->middleware('permission:store_photos.delete')->whereNumber('image')->name('image.destroy');
Route::get('/images/{image}/{taille}', [ImageController::class, 'show'])->middleware('permission:store_photos.view')->whereNumber('image')->whereIn('taille', ['grande', 'miniature'])->name('image');
