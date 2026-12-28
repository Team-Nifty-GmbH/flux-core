<?php

test('serves an icon from the icon folder', function (): void {
    $this->get('/pwa-icons/icons-192.png')
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');
});

test('returns 404 for an icon that does not exist', function (): void {
    $this->get('/pwa-icons/missing.png')
        ->assertNotFound();
});

test('rejects a file path outside the icon folder', function (): void {
    $this->get('/pwa-icons/../../../composer.json')
        ->assertNotFound();
});

test('rejects the icon folder itself', function (): void {
    $this->get('/pwa-icons/.')
        ->assertNotFound();
});
