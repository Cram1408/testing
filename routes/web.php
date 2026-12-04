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
Route::post('/cart/add', [CartController::class, 'add'])->name('cart.add');
Route::post('/cart/update', [CartController::class, 'update'])->name('cart.update');
Route::delete('/cart/remove/{variantId}', [CartController::class, 'remove'])->name('cart.remove');
Route::post('/cart/clear', [CartController::class, 'clear'])->name('cart.clear');
Route::get('/cart/mini', [CartController::class, 'miniCart'])->name('cart.mini');

Route::get('/checkout', [CheckoutController::class, 'index'])->name('checkout.index');
Route::post('/checkout', [CheckoutController::class, 'process'])->name('checkout.process');
Route::get('/order-confirmed/{orderNumber}', [CheckoutController::class, 'confirmation'])->name('checkout.confirmation');
Route::get('/orders/{orderNumber}/invoice', [CheckoutController::class, 'invoice'])->name('order.invoice');

Route::get('/payment/{orderNumber}', [PaymentController::class, 'show'])->name('payment.checkout');
Route::post('/payment/{orderNumber}/verify', [PaymentController::class, 'verify'])->name('payment.verify');
Route::post('/payment/{orderNumber}/failed', [PaymentController::class, 'failed'])->name('payment.failed');
Route::post('/payment/{orderNumber}/cod', [PaymentController::class, 'switchToCod'])->name('payment.cod');
Route::post('/payment/{orderNumber}/cancel', [PaymentController::class, 'cancel'])->name('payment.cancel');

Route::get('/track-order', [OrderTrackingController::class, 'index'])->name('orders.track.index');
Route::post('/track-order', [OrderTrackingController::class, 'track'])->name('orders.track.post');
