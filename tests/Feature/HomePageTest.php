<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia as Assert;

it('renders the welcome Inertia page without authentication and shares the app name prop', function (): void {
    $response = $this->get(route('home'));

    $response
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('welcome')
            ->where('name', config('app.name', 'LastFM v3'))
        );
});

it('includes the color-scheme meta tag and anti-FOUC blocking script in the initial HTML', function (): void {
    $response = $this->get(route('home'));

    $response
        ->assertOk()
        ->assertSee('<meta name="color-scheme" content="light dark">', false)
        ->assertSee("localStorage.getItem('color-scheme')", false);
});

it('rejects unsupported HTTP methods on the home route with 405 Method Not Allowed', function (string $method): void {
    $response = $this->call($method, route('home'));

    $response->assertMethodNotAllowed();
})->with(['POST', 'PUT', 'DELETE']);

it('ships all 12 artist gallery image assets referenced by the home page on disk', function (): void {
    $expectedAssets = [
        'images/artists/metallica/1.jpg',
        'images/artists/metallica/2.jpg',
        'images/artists/metallica/3.jpg',
        'images/artists/metallica/4.jpg',
        'images/artists/the-beatles/1.jpg',
        'images/artists/the-beatles/2.jpg',
        'images/artists/the-beatles/3.jpg',
        'images/artists/the-beatles/4.jpg',
        'images/artists/babymonster/1.png',
        'images/artists/babymonster/2.png',
        'images/artists/babymonster/3.png',
        'images/artists/babymonster/4.png',
    ];

    foreach ($expectedAssets as $relativePath) {
        $fullPath = public_path($relativePath);

        expect(is_file($fullPath))->toBeTrue('Missing gallery asset: '.$relativePath)
            ->and(filesize($fullPath))->toBeGreaterThan(0);
    }
});
