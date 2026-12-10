<?php

use App\Http\Controllers\Api\V1\ApplicationController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CityController;
use App\Http\Controllers\Api\V1\HomeController;
use App\Http\Controllers\Api\V1\JobController;
use App\Http\Controllers\Api\V1\JobQuestionController;
use App\Http\Controllers\Api\V1\MapController;
use App\Http\Controllers\Api\V1\MidtransWebhookController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\OrderSubmissionController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\WalletController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    /*
    |--------------------------------------------------------------------------
    | Master data & beranda (publik)
    |--------------------------------------------------------------------------
    */
    Route::get('/home', [HomeController::class, 'index']);
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::get('/cities', [CityController::class, 'index']);

    /*
    |--------------------------------------------------------------------------
    | Task (publik)
    |--------------------------------------------------------------------------
    */
    Route::get('/jobs', [JobController::class, 'index']);
    Route::get('/jobs/{slug}', [JobController::class, 'show']);
    Route::get('/jobs/{job}/questions', [JobQuestionController::class, 'index']);
    Route::get('/map/jobs', [MapController::class, 'jobs']);
    Route::get('/profiles/{username}', [ProfileController::class, 'publicProfile']);

    /*
    |--------------------------------------------------------------------------
    | Auth
    |--------------------------------------------------------------------------
    */
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:6,1');
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

    /*
    |--------------------------------------------------------------------------
    | Berkas bukti hasil kerja (signed URL, tanpa header Authorization)
    |--------------------------------------------------------------------------
    */
    Route::get('/order-submissions/{submission}/file', [OrderSubmissionController::class, 'file'])
        ->middleware(['web', 'signed', 'throttle:api'])
        ->name('order-submissions.file');

    /*
    |--------------------------------------------------------------------------
    | Notifikasi pembayaran (dipanggil server Midtrans, tanpa auth)
    |--------------------------------------------------------------------------
    */
    Route::post('/webhooks/midtrans', MidtransWebhookController::class)
        ->middleware('throttle:60,1')
        ->name('webhooks.midtrans');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        /*
        |----------------------------------------------------------------------
        | Profil
        |----------------------------------------------------------------------
        */
        Route::get('/profile', [ProfileController::class, 'show']);
        Route::put('/profile', [ProfileController::class, 'update']);
        Route::put('/profile/password', [ProfileController::class, 'updatePassword']);

        Route::post('/profile/avatar', [ProfileController::class, 'updateAvatar']);
        Route::delete('/profile/avatar', [ProfileController::class, 'destroyAvatar']);

        /*
        |----------------------------------------------------------------------
        | Task milik saya (pemberi kerja)
        |----------------------------------------------------------------------
        */
        Route::post('/jobs', [JobController::class, 'store']);
        Route::get('/my/jobs', [JobController::class, 'myJobs']);
        Route::patch('/jobs/{job}', [JobController::class, 'update']);
        Route::delete('/jobs/{job}', [JobController::class, 'destroy']);
        Route::post('/jobs/{job}/publish', [JobController::class, 'publish']);

        /*
        |----------------------------------------------------------------------
        | Lamaran / Request Task
        |----------------------------------------------------------------------
        */
        Route::post('/jobs/{job}/applications', [ApplicationController::class, 'store']);
        Route::get('/my/applications', [ApplicationController::class, 'myApplications']);
        Route::get('/jobs/{job}/applications', [ApplicationController::class, 'index']);
        Route::post('/applications/{application}/accept', [ApplicationController::class, 'accept']);
        Route::post('/applications/{application}/reject', [ApplicationController::class, 'reject']);

        /*
        |----------------------------------------------------------------------
        | Tanya jawab task
        |----------------------------------------------------------------------
        */
        Route::post('/jobs/{job}/questions', [JobQuestionController::class, 'store'])->middleware('throttle:20,1');
        Route::post('/questions/{question}/answer', [JobQuestionController::class, 'answer'])->middleware('throttle:30,1');

        /*
        |----------------------------------------------------------------------
        | Order / Pembayaran / Bukti hasil
        |----------------------------------------------------------------------
        */
        Route::get('/orders', [OrderController::class, 'index']);
        Route::get('/orders/{order}', [OrderController::class, 'show']);
        Route::post('/orders/{order}/start', [OrderController::class, 'start']);
        Route::post('/orders/{order}/request-revision', [OrderController::class, 'requestRevision']);
        Route::post('/orders/{order}/payment', [PaymentController::class, 'store']);
        Route::get('/orders/{order}/payment', [PaymentController::class, 'show']);
        Route::post('/orders/{order}/pay', [OrderController::class, 'pay']);
        Route::post('/orders/{order}/submit', [OrderController::class, 'submit']);
        Route::get('/orders/{order}/submissions', [OrderController::class, 'submissions']);
        Route::post('/orders/{order}/approve', [OrderController::class, 'approve']);
        Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel']);

        /*
        |----------------------------------------------------------------------
        | Dompet (baca saja)
        |----------------------------------------------------------------------
        */
        Route::get('/wallet', [WalletController::class, 'show']);

        /*
        |----------------------------------------------------------------------
        | Notifikasi
        |----------------------------------------------------------------------
        */
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'read']);
    });
});

// SEC-01: Simulasi pembayaran hanya di non-production
if (config('payment.simulation_enabled')) {
    Route::post('orders/{order}/pay/simulate', [App\Http\Controllers\Api\V1\OrderController::class, 'paySimulated'])
        ->middleware(['auth:sanctum', 'throttle:10,1']);
}
