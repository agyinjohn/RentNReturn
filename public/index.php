<?php

declare(strict_types=1);

$config = require dirname(__DIR__) . '/bootstrap.php';

App\Security::enforceHttps($config);
App\Security::sendHeaders($config);

// Webhooks come from Stripe's servers: no session.
if (!str_starts_with((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/webhooks/')) {
    App\Auth::init($config);
}

// Notifications queued during this request are sent after the response has gone to the browser.
register_shutdown_function(static function () use ($config): void {
    if (App\Notifications\Notifier::$queued > 0) {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        App\Notifications\Notifier::deliverQueued($config);
    }
});

$router = new App\Router($config);

// Route flags: get/post(path, handler, auth required, verified email required)

// Guest
$router->get('/', 'App\Controllers\HomeController::index');
$router->get('/login', 'App\Controllers\AuthController::loginForm');
$router->post('/login', 'App\Controllers\AuthController::login');
$router->get('/signup', 'App\Controllers\AuthController::signupForm');
$router->post('/signup', 'App\Controllers\AuthController::signup');
$router->get('/forgot-password', 'App\Controllers\PasswordResetController::requestForm');
$router->post('/forgot-password', 'App\Controllers\PasswordResetController::sendLink');
$router->get('/reset-password', 'App\Controllers\PasswordResetController::resetForm');
$router->post('/reset-password', 'App\Controllers\PasswordResetController::reset');
$router->get('/verify-email/confirm', 'App\Controllers\EmailVerificationController::confirm');

// Auth required
$router->post('/logout', 'App\Controllers\AuthController::logout', true);
$router->get('/verify-email', 'App\Controllers\EmailVerificationController::notice', true);
$router->post('/verify-email/resend', 'App\Controllers\EmailVerificationController::resend', true);
$router->get('/profile', 'App\Controllers\ProfileController::edit', true);
$router->post('/profile', 'App\Controllers\ProfileController::update', true);
$router->post('/profile/notifications', 'App\Controllers\AccountController::notifications', true);
$router->post('/profile/email', 'App\Controllers\AccountController::requestEmailChange', true);
$router->get('/profile/email/confirm', 'App\Controllers\AccountController::confirmEmailChange');
$router->get('/profile/export', 'App\Controllers\AccountController::export', true);
$router->post('/profile/close', 'App\Controllers\AccountController::close', true);

// Verification (mobile code, identity check). Public member pages show only display name, badge and history.
$router->get('/verify/phone', 'App\Controllers\VerificationController::phoneForm', true);
$router->post('/verify/phone', 'App\Controllers\VerificationController::sendPhoneCode', true);
$router->post('/verify/phone/confirm', 'App\Controllers\VerificationController::confirmPhone', true);
$router->post('/verify/identity', 'App\Controllers\VerificationController::startIdentity', true);
$router->get('/verify/identity/simulate', 'App\Controllers\VerificationController::simulateForm', true);
$router->post('/verify/identity/simulate', 'App\Controllers\VerificationController::simulateSubmit', true);
$router->get('/people/{id}', 'App\Controllers\PublicProfileController::show');

// Listings (browse public; creating/publishing needs a verified email)
$router->get('/listings', 'App\Controllers\ListingController::index');
$router->get('/listings/create', 'App\Controllers\ListingController::createForm', true, true);
$router->post('/listings/create/describe', 'App\Controllers\ListingController::describeImage', true, true);
$router->get('/listings/create/review', 'App\Controllers\ListingController::reviewForm', true, true);
$router->post('/listings/create/review', 'App\Controllers\ListingController::saveFromReview', true, true);
$router->get('/listings/create/details', 'App\Controllers\ListingController::detailsForm', true, true);
$router->get('/listings/create/draft-image', 'App\Controllers\ListingController::draftImage', true);
$router->post('/listings/create', 'App\Controllers\ListingController::create', true, true);
$router->get('/listings/my', 'App\Controllers\ListingController::myListings', true);
$router->get('/listings/{slug}', 'App\Controllers\ListingController::show');
$router->post('/listings/{id}/publish', 'App\Controllers\ListingController::publish', true, true);
$router->post('/listings/{id}/unpublish', 'App\Controllers\ListingController::unpublish', true);
$router->post('/listings/{id}/photos', 'App\Controllers\ListingController::addPhotos', true, true);

// AI description
$router->post('/api/listing/ai-describe', 'App\Controllers\Api\AiDescribeController::describe', true, true);

// Requests & bookings (requesting and accepting need a verified email)
$router->post('/listings/{id}/request', 'App\Controllers\RentalRequestController::create', true, true);
$router->get('/requests', 'App\Controllers\RentalRequestController::myRequests', true);
$router->get('/dashboard', 'App\Controllers\DashboardController::index', true);
$router->post('/requests/{id}/accept', 'App\Controllers\RentalRequestController::accept', true, true);
$router->post('/requests/{id}/decline', 'App\Controllers\RentalRequestController::decline', true);
$router->get('/rentals/{id}', 'App\Controllers\RentalRequestController::show', true);
$router->post('/rentals/{id}/pay', 'App\Controllers\PaymentController::pay', true, true);
$router->post('/rentals/{id}/owner-cancel', 'App\Controllers\PaymentController::ownerCancel', true, true);
$router->post('/rentals/{id}/cancel-request', 'App\Controllers\RentalRequestController::cancelRequest', true);
$router->post('/rentals/{id}/status', 'App\Controllers\RentalRequestController::transition', true);

// Owner payouts (Stripe Connect)
$router->get('/payouts', 'App\Controllers\PaymentController::payouts', true);
$router->post('/payouts/onboard', 'App\Controllers\PaymentController::onboard', true, true);
$router->get('/payouts/return', 'App\Controllers\PaymentController::onboardReturn', true);
$router->get('/payouts/refresh', 'App\Controllers\PaymentController::onboardRefresh', true);
$router->post('/payouts/dashboard', 'App\Controllers\PaymentController::stripeDashboard', true);

// Disputes (renter / owner; admins see them too)
$router->get('/disputes', 'App\Controllers\DisputeController::index', true);
$router->get('/rentals/{id}/dispute', 'App\Controllers\DisputeController::newForm', true, true);
$router->post('/rentals/{id}/dispute', 'App\Controllers\DisputeController::create', true, true);
$router->get('/disputes/{id}', 'App\Controllers\DisputeController::show', true);
$router->post('/disputes/{id}/messages', 'App\Controllers\DisputeController::message', true);
$router->post('/disputes/{id}/evidence', 'App\Controllers\DisputeController::evidence', true);
$router->get('/disputes/{id}/evidence/{eid}', 'App\Controllers\DisputeController::evidenceFile', true);

// Admin (role "admin" only — everyone else gets 404). Every change needs a reason and is audit-logged.
$router->adminGet('/admin', 'App\Controllers\AdminController::overview');
$router->adminGet('/admin/users', 'App\Controllers\AdminController::users');
$router->adminGet('/admin/users/{id}', 'App\Controllers\AdminController::user');
$router->adminPost('/admin/users/{id}/suspend', 'App\Controllers\AdminController::suspend');
$router->adminPost('/admin/users/{id}/unsuspend', 'App\Controllers\AdminController::unsuspend');
$router->adminPost('/admin/users/{id}/withdraw-identity', 'App\Controllers\AdminController::withdrawIdentity');
$router->adminGet('/admin/listings', 'App\Controllers\AdminController::listings');
$router->adminPost('/admin/listings/{id}/unpublish', 'App\Controllers\AdminController::unpublishListing');
$router->adminGet('/admin/bookings', 'App\Controllers\AdminController::bookingList');
$router->adminGet('/admin/bookings/{id}', 'App\Controllers\AdminController::booking');
$router->adminPost('/admin/bookings/{id}/refund', 'App\Controllers\AdminController::refund');
$router->adminPost('/admin/bookings/{id}/retry-payout', 'App\Controllers\AdminController::retryPayout');
$router->adminGet('/admin/disputes', 'App\Controllers\AdminController::disputeList');
$router->adminPost('/admin/disputes/{id}/resolve', 'App\Controllers\AdminController::resolveDispute');
$router->adminGet('/admin/audit', 'App\Controllers\AdminController::auditLog');

// Stripe → RentNReturn. Authenticated by signature inside the handler; the only way a booking becomes paid.
$router->webhook('/webhooks/stripe', 'App\Controllers\WebhookController::stripe');

$router->dispatch();
