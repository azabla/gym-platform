<?php

it('keeps every page out of other sites\' frames and its files from being guessed at', function (string $url) {
    $this->get($url)
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'")
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
})->with(['/staff/login', '/admin/login', '/password/forgot', '/api/v1/me']);

it('asks browsers to stay on https only when the page came over it', function () {
    $this->get('https://localhost/password/forgot')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    $this->get('http://localhost/password/forgot')->assertHeaderMissing('Strict-Transport-Security');
});
