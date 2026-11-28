<?php

use App\Http\Controllers\Api\v1\AcledaPaymentController;
use App\Http\Controllers\Api\v1\Admin\AdminAuditLogController;
use App\Http\Controllers\Api\v1\Admin\AdminBakongController;
use App\Http\Controllers\Api\v1\Admin\AdminCategoryController;
use App\Http\Controllers\Api\v1\Admin\AdminDashboardController;
use App\Http\Controllers\Api\v1\Admin\AdminDisputeController;
use App\Http\Controllers\Api\v1\Admin\AdminPlatformSettingController;
use App\Http\Controllers\Api\v1\Admin\AdminShippingController;
use App\Http\Controllers\Api\v1\Admin\AdminStoreApplicationController;
use App\Http\Controllers\Api\v1\Admin\AdminStoreController;
use App\Http\Controllers\Api\v1\Admin\AdminTicketController;
use App\Http\Controllers\Api\v1\Admin\AdminUserController;
use App\Http\Controllers\Api\v1\Auth\AuthController;
use App\Http\Controllers\Api\v1\BakongPaymentController;
use App\Http\Controllers\Api\v1\CartController;
use App\Http\Controllers\Api\v1\CategoryController;
use App\Http\Controllers\Api\v1\CheckoutController;
use App\Http\Controllers\Api\v1\CustomerDashboardController;
use App\Http\Controllers\Api\v1\MediaController;
use App\Http\Controllers\Api\v1\NotificationController;
use App\Http\Controllers\Api\v1\OrderController;
use App\Http\Controllers\Api\v1\ProductController;
use App\Http\Controllers\Api\v1\PromotionController;
use App\Http\Controllers\Api\v1\ReportsController;
use App\Http\Controllers\Api\v1\ReviewController;
use App\Http\Controllers\Api\v1\SettingsController;
use App\Http\Controllers\Api\v1\ShippingController;
use App\Http\Controllers\Api\v1\StoreApplicationController;
use App\Http\Controllers\Api\v1\StoreController;
use App\Http\Controllers\Api\v1\StoreFollowController;
use App\Http\Controllers\Api\v1\StoreOwner\StoreAnalyticsController;
use App\Http\Controllers\Api\v1\StoreOwner\StoreBakongController;
use App\Http\Controllers\Api\v1\StoreOwner\StoreFollowerController;
use App\Http\Controllers\Api\v1\StoreOwner\StoreInventoryController;
use App\Http\Controllers\Api\v1\StoreOwner\StoreOrderController;
use App\Http\Controllers\Api\v1\StoreOwner\StorePayoutController;
use App\Http\Controllers\Api\v1\StoreOwner\StoreProductController;
use App\Http\Controllers\Api\v1\StoreOwner\StoreProfileController;
use App\Http\Controllers\Api\v1\StoreOwner\StorePromotionController;
use App\Http\Controllers\Api\v1\StoreOwner\StoreReviewController;
use App\Http\Controllers\Api\v1\StoreOwner\StoreTicketController;
use App\Http\Controllers\Api\v1\UserController;
use App\Http\Controllers\Api\v1\WishlistController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    // ==========================================
    // Public / Common Platform Endpoints
    // ==========================================
    Route::get('settings', [SettingsController::class, 'index']);

    // Auth
    Route::prefix('auth')->group(function () {
        Route::get('google/redirect', [AuthController::class, 'googleRedirect']);
        Route::get('google/callback', [AuthController::class, 'googleCallback']);

        Route::middleware('throttle:20,1')->group(function () {
            Route::post('register', [AuthController::class, 'register']);
            Route::post('login', [AuthController::class, 'login']);
            Route::post('login/verify', [AuthController::class, 'verifyLoginOtp']);
            Route::post('login/resend', [AuthController::class, 'resendLoginOtp']);
            Route::post('google', [AuthController::class, 'googleAuth']);
            Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
            Route::post('reset-password', [AuthController::class, 'resetPassword']);
        });

        Route::middleware('auth:sanctum')->group(function () {
            Route::post('logout', [AuthController::class, 'logout']);
            Route::get('me', [AuthController::class, 'user'])->middleware('active.user');
            Route::post('email/verification-notification', [AuthController::class, 'resendVerification'])
                ->middleware(['active.user', 'throttle:6,1']);
            Route::get('email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])
                ->middleware(['signed', 'throttle:6,1'])
                ->name('verification.verify');
        });
    });

    // Public Catalog
    Route::prefix('stores')->group(function () {
        Route::get('/', [StoreController::class, 'index']);
        Route::get('{id}', [StoreController::class, 'show']);
        Route::get('{id}/products', [StoreController::class, 'products']);
    });

    Route::prefix('categories')->group(function () {
        Route::get('/', [CategoryController::class, 'index']);
        Route::get('{id}', [CategoryController::class, 'show']);
    });

    Route::prefix('products')->group(function () {
        Route::get('/', [ProductController::class, 'index']);
        Route::get('{id}', [ProductController::class, 'show']);
        Route::get('{id}/related', [ProductController::class, 'related']);
    });

    // Cart
    Route::prefix('cart')->group(function () {
        Route::get('/', [CartController::class, 'index']);
        Route::post('items', [CartController::class, 'addItem']);
        Route::post('items/bulk-delete', [CartController::class, 'bulkRemoveItems']);
        Route::put('items/{id}', [CartController::class, 'updateItem']);
        Route::delete('items/{id}', [CartController::class, 'removeItem']);
        Route::delete('clear', [CartController::class, 'clear']);
        Route::middleware(['auth:sanctum', 'active.user'])->post('sync', [CartController::class, 'sync']);
    });

    // Shipping & Locations
    Route::prefix('shipping')->group(function () {
        Route::get('provinces', [ShippingController::class, 'provinces']);
        Route::get('stores/{storeId}/methods', [ShippingController::class, 'storeMethods']);
    });

    // Promotions
    Route::prefix('promotions')->group(function () {
        Route::get('/', [PromotionController::class, 'index']);
        Route::post('validate', [PromotionController::class, 'validateCoupon']);
    });

    // Reviews
    Route::prefix('reviews')->group(function () {
        Route::get('products/{productId}', [ReviewController::class, 'productReviews']);
        Route::middleware(['auth:sanctum', 'active.user'])->post('/', [ReviewController::class, 'store']);
        Route::middleware(['auth:sanctum', 'active.user'])->delete('{id}', [ReviewController::class, 'destroy']);
    });

    // Bakong Public Payment Verification & Webhook
    Route::prefix('payments/bakong')->middleware('throttle:60,1')->group(function () {
        Route::get('{billNumber}/status', [BakongPaymentController::class, 'checkStatus']);
        Route::post('webhook', [BakongPaymentController::class, 'webhook']);
    });

    // ACLEDA Bank Public Webhook & Status Verification
    Route::prefix('payments/acleda')->middleware('throttle:60,1')->group(function () {
        Route::get('status/{transaction_id}', [AcledaPaymentController::class, 'status']);
        Route::post('webhook', [AcledaPaymentController::class, 'webhook']);
    });

    // ==========================================
    // Authenticated User Endpoints
    // ==========================================
    Route::middleware(['auth:sanctum', 'active.user'])->group(function () {

        // User Account Management
        Route::prefix('users')->group(function () {
            Route::get('profile', [UserController::class, 'profile']);
            Route::put('profile', [UserController::class, 'updateProfile']);
            Route::post('avatar', [UserController::class, 'updateAvatar']);
            Route::post('change-password', [UserController::class, 'changePassword']);
            Route::post('verify/send', [UserController::class, 'sendVerificationCode'])->middleware('throttle:10,1');
            Route::post('verify/confirm', [UserController::class, 'confirmVerificationCode'])->middleware('throttle:15,1');
            Route::post('contact/change/send', [UserController::class, 'sendContactChangeCode'])->middleware('throttle:10,1');
            Route::post('contact/change/confirm', [UserController::class, 'confirmContactChangeCode'])->middleware('throttle:15,1');
            Route::post('security/action-code', [UserController::class, 'sendSecurityActionCode'])->middleware('throttle:10,1');
            Route::post('deactivate', [UserController::class, 'deactivateAccount']);
            Route::delete('delete-account', [UserController::class, 'deleteAccount']);
        });

        // Store Application
        Route::prefix('store-applications')->group(function () {
            Route::get('my', [StoreApplicationController::class, 'myApplication']);
            Route::post('apply', [StoreApplicationController::class, 'apply']);
        });

        // Wishlist
        Route::prefix('wishlist')->group(function () {
            Route::get('/', [WishlistController::class, 'index']);
            Route::post('toggle', [WishlistController::class, 'toggle']);
        });

        // Checkout
        Route::prefix('checkout')->group(function () {
            Route::post('/', [CheckoutController::class, 'checkout']);
            Route::post('sessions/{token}/cancel', [CheckoutController::class, 'cancelSession']);
        });

        // ACLEDA Bank Payment Creation (authenticated customer)
        Route::prefix('payments/acleda')->middleware('throttle:30,1')->group(function () {
            Route::post('create', [AcledaPaymentController::class, 'create']);
        });

        // Customer Orders
        Route::prefix('orders')->group(function () {
            Route::get('/', [OrderController::class, 'index']);
            Route::get('{id}', [OrderController::class, 'show']);
            Route::post('{id}/cancel', [OrderController::class, 'cancel']);
            Route::post('{id}/khqr', [OrderController::class, 'khqr']);
        });

        // Media Upload & Deletion (Centralized Cloudinary)
        Route::prefix('media')->group(function () {
            Route::post('upload', [MediaController::class, 'upload']);
            Route::post('cleanup', [MediaController::class, 'cleanup']);
            Route::delete('{id}', [MediaController::class, 'destroy']);
        });

        // Store Following
        Route::prefix('stores')->group(function () {
            Route::post('{id}/follow', [StoreFollowController::class, 'follow']);
            Route::delete('{id}/follow', [StoreFollowController::class, 'unfollow']);
        });

        // Customer Specific Features
        Route::prefix('customer')->group(function () {
            Route::get('following', [StoreFollowController::class, 'index']);
            Route::get('addresses', [CustomerDashboardController::class, 'addresses']);
            Route::post('addresses', [CustomerDashboardController::class, 'storeAddress']);
            Route::put('addresses/{id}', [CustomerDashboardController::class, 'updateAddress']);
            Route::put('addresses/{id}/default', [CustomerDashboardController::class, 'setDefaultAddress']);
            Route::delete('addresses/{id}', [CustomerDashboardController::class, 'deleteAddress']);
            Route::get('reviews', [CustomerDashboardController::class, 'reviews']);
            Route::get('tickets', [CustomerDashboardController::class, 'tickets']);
            Route::post('tickets', [CustomerDashboardController::class, 'createTicket']);
            Route::post('tickets/start', [CustomerDashboardController::class, 'startConversation']);
            Route::post('tickets/bulk-action', [CustomerDashboardController::class, 'bulkTicketAction']);
            Route::post('tickets/mark-all-read', [CustomerDashboardController::class, 'markAllTicketsRead']);
            Route::get('tickets/{id}', [CustomerDashboardController::class, 'showTicket']);
            Route::post('tickets/{id}/reply', [CustomerDashboardController::class, 'replyTicket']);
        });

        // In-App Notifications (Customer, Seller & Root Admin)
        Route::prefix('notifications')->group(function () {
            Route::get('/', [NotificationController::class, 'index']);
            Route::post('read-all', [NotificationController::class, 'markAllRead']);
            Route::delete('clear', [NotificationController::class, 'clearAll']);
            Route::post('{id}/read', [NotificationController::class, 'markRead']);
            Route::delete('{id}', [NotificationController::class, 'destroy']);
        });

        // Reports
        Route::prefix('reports')->group(function () {
            Route::get('sales', [ReportsController::class, 'sales']);
        });

        // ==========================================
        // Store Owner Dashboard (Tenant Isolated)
        // ==========================================
        Route::prefix('store-owner')
            ->middleware(['role:store_owner', 'store.approved', 'tenant.isolate'])
            ->group(function () {

                // Profile & Settings
                Route::get('profile', [StoreProfileController::class, 'show']);
                Route::put('profile', [StoreProfileController::class, 'update']);
                Route::post('branding', [StoreProfileController::class, 'updateBranding']);
                Route::put('settings', [StoreProfileController::class, 'updateSettings']);
                Route::get('dashboard', [StoreAnalyticsController::class, 'dashboard']);

                // Products CRUD
                Route::prefix('products')->group(function () {
                    Route::get('/', [StoreProductController::class, 'index']);
                    Route::post('/', [StoreProductController::class, 'store']);
                    Route::get('{id}', [StoreProductController::class, 'show']);
                    Route::put('{id}', [StoreProductController::class, 'update']);
                    Route::delete('{id}', [StoreProductController::class, 'destroy']);
                });

                // Inventory Management
                Route::prefix('inventory')->group(function () {
                    Route::get('movements', [StoreInventoryController::class, 'movements']);
                    Route::post('adjust', [StoreInventoryController::class, 'adjustStock']);
                });

                // Orders Management
                Route::prefix('orders')->group(function () {
                    Route::get('/', [StoreOrderController::class, 'index']);
                    Route::get('{id}', [StoreOrderController::class, 'show']);
                    Route::put('{id}/status', [StoreOrderController::class, 'updateStatus']);
                });

                // Bakong Payment Settings & Transactions
                Route::prefix('bakong')->group(function () {
                    Route::get('status', [StoreBakongController::class, 'status']);
                    Route::post('connect', [StoreBakongController::class, 'connect']);
                    Route::post('disconnect', [StoreBakongController::class, 'disconnect']);
                    Route::post('toggle', [StoreBakongController::class, 'toggleStatus']);
                    Route::post('renew-token', [StoreBakongController::class, 'renewToken']);
                    Route::get('health', [StoreBakongController::class, 'healthCheck']);
                    Route::get('transactions', [StoreBakongController::class, 'transactions']);
                });

                // Promotions
                Route::prefix('promotions')->group(function () {
                    Route::get('/', [StorePromotionController::class, 'index']);
                    Route::post('/', [StorePromotionController::class, 'store']);
                    Route::put('{id}', [StorePromotionController::class, 'update']);
                    Route::delete('{id}', [StorePromotionController::class, 'destroy']);
                });

                // Payouts & Earnings
                Route::prefix('payouts')->group(function () {
                    Route::get('/', [StorePayoutController::class, 'index']);
                    Route::post('/', [StorePayoutController::class, 'requestPayout']);
                });

                // Customer Reviews
                Route::get('reviews', [StoreReviewController::class, 'index']);

                // Store Followers
                Route::get('followers', [StoreFollowerController::class, 'index']);

                // Customer Support Messages
                Route::prefix('tickets')->group(function () {
                    Route::get('/', [StoreTicketController::class, 'index']);
                    Route::post('start', [StoreTicketController::class, 'startConversation']);
                    Route::post('bulk-action', [StoreTicketController::class, 'bulkAction']);
                    Route::post('mark-all-read', [StoreTicketController::class, 'markAllRead']);
                    Route::get('{id}', [StoreTicketController::class, 'show']);
                    Route::post('{id}/reply', [StoreTicketController::class, 'reply']);
                    Route::put('{id}/status', [StoreTicketController::class, 'updateStatus']);
                });
            });

        // ==========================================
        // Root Administrator APIs
        // ==========================================
        Route::prefix('admin')
            ->middleware(['role:admin'])
            ->group(function () {

                Route::get('dashboard', [AdminDashboardController::class, 'index']);

                // Store Applications Management
                Route::prefix('store-applications')->group(function () {
                    Route::get('/', [AdminStoreApplicationController::class, 'index']);
                    Route::get('{id}', [AdminStoreApplicationController::class, 'show']);
                    Route::post('{id}/approve', [AdminStoreApplicationController::class, 'approve']);
                    Route::post('{id}/reject', [AdminStoreApplicationController::class, 'reject']);
                });

                // Store Management
                Route::prefix('stores')->group(function () {
                    Route::get('/', [AdminStoreController::class, 'index']);
                    Route::get('{id}', [AdminStoreController::class, 'show']);
                    Route::post('{id}/toggle-suspension', [AdminStoreController::class, 'toggleSuspension']);
                    Route::put('{id}/commission', [AdminStoreController::class, 'updateCommission']);
                    Route::post('{id}/toggle-verification', [AdminStoreController::class, 'toggleVerification']);
                });

                // Global Categories
                Route::prefix('categories')->group(function () {
                    Route::get('/', [AdminCategoryController::class, 'index']);
                    Route::post('/', [AdminCategoryController::class, 'store']);
                    Route::put('{id}', [AdminCategoryController::class, 'update']);
                    Route::delete('{id}', [AdminCategoryController::class, 'destroy']);
                });

                // User Management
                Route::prefix('users')->group(function () {
                    Route::get('/', [AdminUserController::class, 'index']);
                    Route::get('{id}', [AdminUserController::class, 'show']);
                    Route::post('{id}/toggle-status', [AdminUserController::class, 'toggleStatus']);
                    Route::put('{id}/roles', [AdminUserController::class, 'updateRoles']);
                });

                // Global Bakong Monitor
                Route::prefix('bakong')->group(function () {
                    Route::get('overview', [AdminBakongController::class, 'overview']);
                    Route::get('accounts', [AdminBakongController::class, 'accounts']);
                    Route::get('transactions', [AdminBakongController::class, 'transactions']);
                });

                // Platform Shipping & Logistics (Root Admin Managed)
                Route::prefix('shipping')->group(function () {
                    Route::get('/', [AdminShippingController::class, 'index']);
                    Route::post('/', [AdminShippingController::class, 'store']);
                    Route::put('{id}', [AdminShippingController::class, 'update']);
                    Route::delete('{id}', [AdminShippingController::class, 'destroy']);
                    Route::put('shipments/{id}', [AdminShippingController::class, 'updateShipment']);
                });

                // Dynamic Platform Settings
                Route::prefix('settings')->group(function () {
                    Route::get('/', [AdminPlatformSettingController::class, 'index']);
                    Route::put('/', [AdminPlatformSettingController::class, 'update']);
                });

                // Disputes
                Route::prefix('disputes')->group(function () {
                    Route::get('/', [AdminDisputeController::class, 'index']);
                    Route::get('{id}', [AdminDisputeController::class, 'show']);
                    Route::post('{id}/resolve', [AdminDisputeController::class, 'resolve']);
                });

                // Customer Support Tickets
                Route::prefix('tickets')->group(function () {
                    Route::get('/', [AdminTicketController::class, 'index']);
                    Route::post('bulk-action', [AdminTicketController::class, 'bulkAction']);
                    Route::post('mark-all-read', [AdminTicketController::class, 'markAllRead']);
                    Route::get('{id}', [AdminTicketController::class, 'show']);
                    Route::post('{id}/reply', [AdminTicketController::class, 'reply']);
                    Route::put('{id}/status', [AdminTicketController::class, 'updateStatus']);
                });

                // Audit Logs
                Route::prefix('audit-logs')->group(function () {
                    Route::get('/', [AdminAuditLogController::class, 'index']);
                });
            });
    });
});

// Unversioned ACLEDA payment aliases (/api/payments/acleda/*) for gateway webhook & direct API compatibility
Route::prefix('payments/acleda')->group(function () {
    Route::middleware(['auth:sanctum', 'active.user', 'throttle:30,1'])
        ->post('create', [AcledaPaymentController::class, 'create']);

    Route::middleware('throttle:60,1')->group(function () {
        Route::get('status/{transaction_id}', [AcledaPaymentController::class, 'status']);
        Route::post('webhook', [AcledaPaymentController::class, 'webhook']);
    });
});
