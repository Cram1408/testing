<?php

use App\Http\Controllers\CartController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\OrderTrackingController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ShopController;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/shop', [ShopController::class, 'index'])->name('shop.index');
Route::get('/category/{slug}', [ShopController::class, 'category'])->name('shop.category');
Route::get('/product/{slug}', [ShopController::class, 'show'])->name('shop.show');

Route::view('/about', 'pages.about')->name('about');
Route::view('/contact', 'pages.contact')->name('contact');

Route::get('/cart', [CartController::class, 'index'])->name('cart.index');
Route::post('/cart/add', [CartController::class, 'add'])->middleware('throttle:cart')->name('cart.add');
Route::post('/cart/update', [CartController::class, 'update'])->middleware('throttle:cart')->name('cart.update');
Route::delete('/cart/remove/{variantId}', [CartController::class, 'remove'])->name('cart.remove');
Route::post('/cart/clear', [CartController::class, 'clear'])->name('cart.clear');
Route::get('/cart/mini', [CartController::class, 'miniCart'])->name('cart.mini');

Route::get('/checkout', [CheckoutController::class, 'index'])->name('checkout.index');
Route::post('/checkout', [CheckoutController::class, 'process'])->middleware('throttle:checkout')->name('checkout.process'); // BUG-033
Route::get('/order-confirmed/{orderNumber}', [CheckoutController::class, 'confirmation'])->middleware('throttle:order-view')->name('checkout.confirmation');
Route::get('/orders/{orderNumber}/invoice', [CheckoutController::class, 'invoice'])->middleware('throttle:order-view')->name('order.invoice');

Route::get('/payment/{orderNumber}', [PaymentController::class, 'show'])->middleware('throttle:payment')->name('payment.checkout');
Route::post('/payment/{orderNumber}/verify', [PaymentController::class, 'verify'])->middleware('throttle:payment')->name('payment.verify');
Route::post('/payment/{orderNumber}/failed', [PaymentController::class, 'failed'])->middleware('throttle:payment')->name('payment.failed');
Route::post('/payment/{orderNumber}/cod', [PaymentController::class, 'switchToCod'])->middleware('throttle:payment')->name('payment.cod');
Route::post('/payment/{orderNumber}/cancel', [PaymentController::class, 'cancel'])->middleware('throttle:payment')->name('payment.cancel');

Route::get('/track-order', [OrderTrackingController::class, 'index'])->middleware('throttle:order-tracking')->name('orders.track.index');
Route::post('/track-order', [OrderTrackingController::class, 'track'])->middleware('throttle:order-tracking')->name('orders.track.post');
