<?php

declare(strict_types=1);

use App\Controllers\Account;
use App\Controllers\Admin;
use App\Controllers\HealthController;
use App\Controllers\PageController;
use App\Controllers\SiteController;
use App\Controllers\StockCartController;
use App\Controllers\StockController;
use App\Core\Router;
use App\Middleware\IdentifyBuyer;
use App\Middleware\RequireClientKey;
use App\Middleware\RequireCustomer;
use App\Middleware\RequireStaff;

/*
 * Every API route lives in this file.
 * Everything except /v1/health is only reachable by the stock website (X-Client-Key).
 * Account routes also need a buyer login token, admin routes a staff login token (Authorization: Bearer …).
 * Cart routes work for guests too: their cart is found by the token of their cart cookie (X-Cart-Token).
 */
return static function (Router $router): void {
    $router->get('/v1/health', [HealthController::class, 'show']);

    $router->group('/v1', static function (Router $router): void {
        $router->get('/site', [SiteController::class, 'show']);
        $router->get('/pages/{slug:[a-z0-9-]+}', [PageController::class, 'show']);

        // Stock: ready clothes sold by set, by department and category
        $router->get('/stock/sections', [StockController::class, 'sections']);
        $router->get('/stock/styles', [StockController::class, 'styles']);
        $router->get('/stock/styles/{slug:[a-z0-9-]+}', [StockController::class, 'style']);
        $router->get('/stock/redirect', [StockController::class, 'redirect']);

        // The cart: sets of stock colours, for guests and buyers
        $router->group('/stock/cart', static function (Router $router): void {
            $router->get('', [StockCartController::class, 'show']);
            $router->post('/lines', [StockCartController::class, 'add']);
            $router->put('/lines/{colorId:\d+}', [StockCartController::class, 'update']);
            $router->delete('/lines/{colorId:\d+}', [StockCartController::class, 'destroy']);
        }, [IdentifyBuyer::class]);

        // Buyer accounts (signing up, logging in and resetting a password move the guest's cart, sent as cart_token, into the account)
        $router->post('/account/signup', [Account\AuthController::class, 'signup']);
        $router->post('/account/login', [Account\AuthController::class, 'login']);
        $router->post('/account/verify-email', [Account\AuthController::class, 'verifyEmail']);
        $router->post('/account/forgot-password', [Account\AuthController::class, 'forgotPassword']);
        $router->post('/account/reset-password', [Account\AuthController::class, 'resetPassword']);

        $router->group('/account', static function (Router $router): void {
            $router->get('', [Account\ProfileController::class, 'show']);
            $router->put('', [Account\ProfileController::class, 'update']);
            $router->put('/password', [Account\ProfileController::class, 'changePassword']);
            $router->post('/logout', [Account\AuthController::class, 'logout']);
            $router->post('/verify-email/resend', [Account\AuthController::class, 'resendVerification']);

            $router->get('/addresses', [Account\AddressController::class, 'index']);
            $router->post('/addresses', [Account\AddressController::class, 'store']);
            $router->put('/addresses/{id:\d+}', [Account\AddressController::class, 'update']);
            $router->delete('/addresses/{id:\d+}', [Account\AddressController::class, 'destroy']);

            $router->get('/stock-checkout', [Account\StockOrderController::class, 'checkout']);
            $router->post('/stock-orders', [Account\StockOrderController::class, 'store']);
            $router->get('/orders', [Account\OrderController::class, 'index']);
            $router->get('/orders/{orderNo:PK-[0-9-]+}', [Account\OrderController::class, 'show']);
            $router->post('/orders/{orderNo:PK-[0-9-]+}/cancel', [Account\OrderController::class, 'cancel']);
            $router->post('/orders/{orderNo:PK-[0-9-]+}/payments', [Account\OrderController::class, 'submitPayment']);
            $router->get('/orders/{orderNo:PK-[0-9-]+}/receipts/{receiptNo:RCPT-[0-9-]+}', [Account\OrderController::class, 'receipt']);
        }, [RequireCustomer::class]);

        $router->post('/admin/auth/login', [Admin\AuthController::class, 'login']);

        $router->group('/admin', static function (Router $router): void {
            $router->get('/auth/me', [Admin\AuthController::class, 'me']);
            $router->post('/auth/logout', [Admin\AuthController::class, 'logout']);
            $router->put('/auth/password', [Admin\AuthController::class, 'changePassword']);
            $router->get('/dashboard', [Admin\DashboardController::class, 'show']);

            // Orders and payments
            $router->get('/orders', [Admin\OrderController::class, 'index']);
            $router->get('/orders/{id:\d+}', [Admin\OrderController::class, 'show']);
            $router->post('/orders/{id:\d+}/cancel', [Admin\OrderController::class, 'cancel']);
            $router->post('/orders/{id:\d+}/ship', [Admin\OrderController::class, 'ship']);
            $router->post('/orders/{id:\d+}/deliver', [Admin\OrderController::class, 'deliver']);
            $router->post('/orders/{id:\d+}/collected', [Admin\OrderController::class, 'collected']);
            $router->post('/orders/{id:\d+}/notes', [Admin\OrderController::class, 'note']);
            $router->post('/orders/{id:\d+}/payments', [Admin\PaymentController::class, 'record']);
            $router->get('/payments', [Admin\PaymentController::class, 'index']);
            $router->post('/payments/{id:\d+}/confirm', [Admin\PaymentController::class, 'confirm']);
            $router->post('/payments/{id:\d+}/reject', [Admin\PaymentController::class, 'reject']);
            $router->get('/payments/{id:\d+}/receipt', [Admin\PaymentController::class, 'receipt']);
            $router->get('/payments/{id:\d+}/slip', [Admin\OrderController::class, 'slip']);

            // Buyers
            $router->get('/customers', [Admin\CustomerController::class, 'index']);
            $router->get('/customers/{id:\d+}', [Admin\CustomerController::class, 'show']);
            $router->put('/customers/{id:\d+}', [Admin\CustomerController::class, 'update']);

            // Stock: departments, categories, listings, colours and their sets
            foreach (['departments' => Admin\StockDepartmentController::class, 'categories' => Admin\StockCategoryController::class] as $path => $controller) {
                $router->get("/stock/{$path}", [$controller, 'index']);
                $router->post("/stock/{$path}", [$controller, 'store']);
                $router->put("/stock/{$path}/{id:\\d+}", [$controller, 'update']);
                $router->delete("/stock/{$path}/{id:\\d+}", [$controller, 'destroy']);
            }
            $router->get('/stock/product-types', [Admin\StockCategoryController::class, 'productTypes']);
            $router->get('/stock/styles', [Admin\StockStyleController::class, 'index']);
            $router->post('/stock/styles', [Admin\StockStyleController::class, 'store']);
            $router->get('/stock/styles/{id:\d+}', [Admin\StockStyleController::class, 'show']);
            $router->put('/stock/styles/{id:\d+}', [Admin\StockStyleController::class, 'update']);
            $router->delete('/stock/styles/{id:\d+}', [Admin\StockStyleController::class, 'destroy']);
            $router->post('/stock/styles/{id:\d+}/colors', [Admin\StockColorController::class, 'store']);
            $router->put('/stock/colors/{id:\d+}', [Admin\StockColorController::class, 'update']);
            $router->delete('/stock/colors/{id:\d+}', [Admin\StockColorController::class, 'destroy']);
            $router->post('/stock/colors/{id:\d+}/stock', [Admin\StockColorController::class, 'stock']);
            $router->get('/stock/movements', [Admin\StockStyleController::class, 'movements']);
            $router->get('/stock/export', [Admin\StockToolsController::class, 'export']);
            $router->post('/stock/import', [Admin\StockToolsController::class, 'import']);
            $router->get('/stock/import-listings/template', [Admin\StockToolsController::class, 'listingsTemplate']);
            $router->post('/stock/import-listings', [Admin\StockToolsController::class, 'importListings']);
            $router->get('/stock/report', [Admin\StockToolsController::class, 'report']);
            $router->post('/uploads', [Admin\UploadController::class, 'store']);

            // Website pages, staff and settings
            $router->get('/pages', [Admin\PageController::class, 'index']);
            $router->get('/pages/{slug:[a-z0-9-]+}', [Admin\PageController::class, 'show']);
            $router->put('/pages/{slug:[a-z0-9-]+}', [Admin\PageController::class, 'update']);
            $router->get('/staff', [Admin\StaffController::class, 'index']);
            $router->post('/staff', [Admin\StaffController::class, 'store']);
            $router->put('/staff/{id:\d+}', [Admin\StaffController::class, 'update']);
            $router->post('/staff/{id:\d+}/reset-password', [Admin\StaffController::class, 'resetPassword']);
            $router->get('/settings', [Admin\SettingsController::class, 'index']);
            $router->put('/settings/{group:[a-z_]+}', [Admin\SettingsController::class, 'update']);
        }, [RequireStaff::class]);
    }, [RequireClientKey::class]);
};
