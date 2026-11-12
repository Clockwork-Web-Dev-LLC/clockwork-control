<?php

use App\Http\Middleware\SetSecurityHeaders;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Modules\Feedback\Models\FeedbackItem;

beforeEach(function () {
    mockIssueCounterZero();
});

it('sends the baseline security headers on web pages', function () {
    $response = $this->get(route('login'))->assertOk();

    $response->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'")
        ->assertHeader('Permissions-Policy', SetSecurityHeaders::PERMISSIONS_POLICY)
        ->assertHeaderMissing('X-Powered-By')
        ->assertHeaderMissing('Strict-Transport-Security');

    // No directive that would break the inline Alpine handlers or the SSO
    // form that redirects off-site.
    expect($response->headers->get('Content-Security-Policy'))
        ->not->toContain('script-src')
        ->not->toContain('form-action');
});

it('adds HSTS only on HTTPS requests', function () {
    $this->get('https://localhost/login')
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
});

it('keeps a page\'s own stricter headers and only adds frame-ancestors to its CSP', function () {
    Route::middleware('web')->get('/__security-headers-own', fn () => response('preview')
        ->header('Content-Security-Policy', "default-src 'none'; sandbox")
        ->header('Referrer-Policy', 'no-referrer'));

    $response = $this->get('/__security-headers-own')->assertOk();

    expect($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox; frame-ancestors 'self'");
    $response->assertHeader('Referrer-Policy', 'no-referrer');
});

it('leaves streamed downloads intact', function () {
    $user = User::factory()->create();
    FeedbackItem::create([
        'user_id' => $user->id,
        'url' => 'http://control.test/monitoring',
        'path' => '/monitoring',
        'type' => FeedbackItem::TYPE_BUG,
        'status' => FeedbackItem::STATUS_APPROVED,
        'title' => 'Header check',
        'content' => 'Body',
    ]);

    $response = $this->actingAs($user)->get(route('feedback.prompt.download', ['status' => 'approved']));

    $response->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->headers->get('Content-Disposition'))->toContain('attachment');
    expect($response->streamedContent())->toContain('Header check');
});
