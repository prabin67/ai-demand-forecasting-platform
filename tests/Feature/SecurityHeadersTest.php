<?php

test('pages carry the security headers', function () {
    $this->get('/login')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeaderMissing('Strict-Transport-Security');
});

test('strict transport security is sent only over https', function () {
    $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security');
});
