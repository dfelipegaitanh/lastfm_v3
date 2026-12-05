<?php

declare(strict_types=1);

it('renders the home page zero-login with accessible table semantics, valid thumbnails, and LCP priorities', function (): void {
    $page = visit('/');

    $page
        ->assertNoSmoke()
        ->assertNoBrokenImages()
        ->assertTitleContains('Artistas Destacados - LastFM v3')
        ->assertSee('LastFM v3')
        ->assertSee('Zero-Login')
        ->assertSee('3 Artistas • 12 Fotos')
        ->assertSee('light-dark()')
        ->assertPresent('div[role="region"][tabindex="0"][aria-labelledby="artists-table-caption"]')
        ->assertPresent('caption#artists-table-caption')
        ->assertCount('thead th[scope="col"]', 5)
        ->assertCount('tbody > tr', 3)
        ->assertCount('tbody th[scope="row"]', 3);

    $expectedRows = [
        [
            'row' => 'tbody tr:nth-child(1)',
            'name' => 'Metallica',
            'genre' => 'Thrash Metal / Heavy Metal',
            'tags' => ['Metal', 'Thrash Metal', 'Hard Rock'],
            'origin' => 'Los Ángeles, EE. UU.',
            'years' => '1981 - Presente',
            'topTrack' => 'Enter Sandman',
            'listeners' => '9.4M',
            'scrobbles' => '485.2M reproducciones',
        ],
        [
            'row' => 'tbody tr:nth-child(2)',
            'name' => 'The Beatles',
            'genre' => 'Classic Rock / Psychedelic Rock',
            'tags' => ['Rock', 'Classic Rock', '60s'],
            'origin' => 'Liverpool, Reino Unido',
            'years' => '1960 - 1970',
            'topTrack' => 'Here Comes the Sun',
            'listeners' => '8.1M',
            'scrobbles' => '392.8M reproducciones',
        ],
        [
            'row' => 'tbody tr:nth-child(3)',
            'name' => 'BABYMONSTER',
            'genre' => 'K-Pop / Hip-Hop / Dance-Pop',
            'tags' => ['K-Pop', 'Hip-Hop', 'Dance'],
            'origin' => 'Seúl, Corea del Sur',
            'years' => '2023 - Presente',
            'topTrack' => 'SHEESH',
            'listeners' => '1.8M',
            'scrobbles' => '42.6M reproducciones',
        ],
    ];

    foreach ($expectedRows as $artist) {
        $page
            ->assertSeeIn($artist['row'].' th[scope="row"]', $artist['name'])
            ->assertSeeIn($artist['row'].' th[scope="row"]', $artist['genre'])
            ->assertSeeIn($artist['row'], $artist['origin'])
            ->assertSeeIn($artist['row'], $artist['years'])
            ->assertSeeIn($artist['row'], $artist['topTrack'])
            ->assertSeeIn($artist['row'], $artist['listeners'])
            ->assertSeeIn($artist['row'], $artist['scrobbles']);

        $renderedTags = $page->script(sprintf(
            '() => Array.from(document.querySelectorAll("%s td:nth-of-type(1) span")).map((el) => el.textContent?.trim())',
            $artist['row']
        ));

        expect($renderedTags)->toBe($artist['tags']);
    }

    $page
        ->assertAttribute('img[src="/images/artists/metallica/1.jpg"]', 'loading', 'eager')
        ->assertAttribute('img[src="/images/artists/metallica/1.jpg"]', 'fetchpriority', 'high')
        ->assertAttribute('img[src="/images/artists/the-beatles/1.jpg"]', 'loading', 'lazy')
        ->assertAttribute('img[src="/images/artists/the-beatles/1.jpg"]', 'fetchpriority', 'auto')
        ->assertAttribute('img[src="/images/artists/babymonster/1.png"]', 'loading', 'lazy')
        ->assertAttribute('img[src="/images/artists/babymonster/1.png"]', 'fetchpriority', 'auto')
        ->assertScript('() => Array.from(document.querySelectorAll("tbody th img")).every((img) => img.complete && img.naturalWidth > 0)', true);
});

it('toggles color scheme in light OS mode, persists across reload, and returns to system Auto', function (): void {
    $page = visit('/')->inLightMode();

    $toggleButton = 'header button[type="button"]';

    $page
        ->assertNoSmoke()
        ->assertSeeIn($toggleButton, 'Modo Oscuro')
        ->assertSeeIn($toggleButton, 'Auto')
        ->assertScript('() => localStorage.getItem("color-scheme")', null)
        ->assertAttribute('meta[name="color-scheme"]', 'content', 'light dark');

    // Click 1: override to dark mode.
    $page
        ->click($toggleButton)
        ->assertSeeIn($toggleButton, 'Modo Claro')
        ->assertSeeIn($toggleButton, 'Fijo')
        ->assertScript('() => localStorage.getItem("color-scheme")', 'dark')
        ->assertAttribute('meta[name="color-scheme"]', 'content', 'dark');

    // Reload: anti-FOUC script + React hydrate the persisted override.
    $page
        ->refresh()
        ->assertNoSmoke()
        ->assertSeeIn($toggleButton, 'Modo Claro')
        ->assertSeeIn($toggleButton, 'Fijo')
        ->assertScript('() => localStorage.getItem("color-scheme")', 'dark')
        ->assertAttribute('meta[name="color-scheme"]', 'content', 'dark');

    // Click 2: matches OS light scheme -> clears localStorage and restores Auto.
    $page
        ->click($toggleButton)
        ->assertSeeIn($toggleButton, 'Modo Oscuro')
        ->assertSeeIn($toggleButton, 'Auto')
        ->assertScript('() => localStorage.getItem("color-scheme")', null)
        ->assertAttribute('meta[name="color-scheme"]', 'content', 'light dark')
        ->assertNoSmoke();
});

it('toggles color scheme in dark OS mode and clears override when returning to OS scheme', function (): void {
    $page = visit('/')->inDarkMode();
    $toggleButton = 'header button[type="button"]';

    $page
        ->assertNoSmoke()
        ->assertSeeIn($toggleButton, 'Modo Claro')
        ->assertSeeIn($toggleButton, 'Auto')
        ->assertScript('() => localStorage.getItem("color-scheme")', null)
        ->assertAttribute('meta[name="color-scheme"]', 'content', 'light dark');

    // Click 1: override to light mode.
    $page
        ->click($toggleButton)
        ->assertSeeIn($toggleButton, 'Modo Oscuro')
        ->assertSeeIn($toggleButton, 'Fijo')
        ->assertScript('() => localStorage.getItem("color-scheme")', 'light')
        ->assertAttribute('meta[name="color-scheme"]', 'content', 'light');

    // Click 2: matches OS dark scheme -> clears localStorage and restores Auto.
    $page
        ->click($toggleButton)
        ->assertSeeIn($toggleButton, 'Modo Claro')
        ->assertSeeIn($toggleButton, 'Auto')
        ->assertScript('() => localStorage.getItem("color-scheme")', null)
        ->assertAttribute('meta[name="color-scheme"]', 'content', 'light dark')
        ->assertNoSmoke();
});

it('syncs ColorSchemeToggle and color-scheme meta tag on cross-tab StorageEvent', function (): void {
    $page = visit('/')->inLightMode();
    $toggleButton = 'header button[type="button"]';

    $page
        ->assertNoSmoke()
        ->assertSeeIn($toggleButton, 'Auto')
        ->assertAttribute('meta[name="color-scheme"]', 'content', 'light dark');

    $page->script('() => window.dispatchEvent(new StorageEvent("storage", { key: "color-scheme", newValue: "dark" }))');

    $page
        ->assertSeeIn($toggleButton, 'Modo Claro')
        ->assertSeeIn($toggleButton, 'Fijo')
        ->assertAttribute('meta[name="color-scheme"]', 'content', 'dark');

    $page->script('() => window.dispatchEvent(new StorageEvent("storage", { key: "color-scheme", newValue: null }))');

    $page
        ->assertSeeIn($toggleButton, 'Modo Oscuro')
        ->assertSeeIn($toggleButton, 'Auto')
        ->assertAttribute('meta[name="color-scheme"]', 'content', 'light dark')
        ->assertNoSmoke();
});

it('opens artist gallery hover cards and navigates slides with next, previous, dots, and loop', function (): void {
    $page = visit('/');

    // Hover Metallica trigger to open Radix HoverCard.
    $page
        ->hover('tbody tr:nth-child(1) th button')
        ->assertVisible('[data-slot="hover-card-content"]')
        ->assertSeeIn('[data-slot="hover-card-content"]', 'Metallica')
        ->assertSeeIn('[data-slot="hover-card-content"]', 'Los Ángeles, EE. UU. • 1981 - Presente')
        ->assertSeeIn('[data-slot="hover-card-content"]', '1 / 4')
        ->assertSeeIn('[data-slot="hover-card-content"]', 'En vivo en The O2 Arena, Londres (WorldWired Tour)')
        ->assertSeeIn('[data-slot="hover-card-content"]', 'Enter Sandman')
        ->assertAriaAttribute('[data-slot="hover-card-content"] [role="tab"][aria-label="Ir a foto 1"]', 'selected', 'true');

    // Confirm all 4 gallery images for Metallica loaded properly.
    $page->assertScript(
        'async () => {
            const imgs = Array.from(document.querySelectorAll("[data-slot=\'hover-card-content\'] img"));
            await Promise.all(imgs.map((img) => img.complete ? Promise.resolve() : new Promise((resolve) => {
                img.addEventListener("load", resolve, { once: true });
                img.addEventListener("error", resolve, { once: true });
            })));
            return imgs.length === 4 && imgs.every((img) => img.complete && img.naturalWidth > 0);
        }',
        true
    );

    // Next slide -> 2 / 4.
    $page
        ->click('[data-slot="hover-card-content"] [data-slot="carousel-next"]')
        ->assertSeeIn('[data-slot="hover-card-content"]', '2 / 4')
        ->assertAriaAttribute('[data-slot="hover-card-content"] [role="tab"][aria-label="Ir a foto 2"]', 'selected', 'true');

    // Previous slide -> back to 1 / 4.
    $page
        ->click('[data-slot="hover-card-content"] [data-slot="carousel-previous"]')
        ->assertSeeIn('[data-slot="hover-card-content"]', '1 / 4')
        ->assertAriaAttribute('[data-slot="hover-card-content"] [role="tab"][aria-label="Ir a foto 1"]', 'selected', 'true');

    // Jump via dot to slide 4 -> 4 / 4.
    $page
        ->click('[data-slot="hover-card-content"] [role="tab"][aria-label="Ir a foto 4"]')
        ->assertSeeIn('[data-slot="hover-card-content"]', '4 / 4')
        ->assertAriaAttribute('[data-slot="hover-card-content"] [role="tab"][aria-label="Ir a foto 4"]', 'selected', 'true')
        ->assertSeeIn('[data-slot="hover-card-content"]', 'Presentación clásica en vivo en Londres (2003)');

    // Next slide on slide 4 loops back to 1 / 4.
    $page
        ->click('[data-slot="hover-card-content"] [data-slot="carousel-next"]')
        ->assertSeeIn('[data-slot="hover-card-content"]', '1 / 4')
        ->assertAriaAttribute('[data-slot="hover-card-content"] [role="tab"][aria-label="Ir a foto 1"]', 'selected', 'true');

    // Move away so Metallica's HoverCard closes, then open BABYMONSTER's independent HoverCard (.png assets).
    $page
        ->hover('header > div h1')
        ->wait(0.35)
        ->hover('tbody tr:nth-child(3) th button')
        ->assertVisible('[data-slot="hover-card-content"]')
        ->assertSeeIn('[data-slot="hover-card-content"]', 'BABYMONSTER')
        ->assertSeeIn('[data-slot="hover-card-content"]', 'Seúl, Corea del Sur • 2023 - Presente')
        ->assertSeeIn('[data-slot="hover-card-content"]', '1 / 4')
        ->assertSeeIn('[data-slot="hover-card-content"]', 'Promoción oficial del álbum DRIP (Noviembre 2024)')
        ->assertSeeIn('[data-slot="hover-card-content"]', 'SHEESH');

    $page->assertScript(
        'async () => {
            const imgs = Array.from(document.querySelectorAll("[data-slot=\'hover-card-content\'] img"));
            await Promise.all(imgs.map((img) => img.complete ? Promise.resolve() : new Promise((resolve) => {
                img.addEventListener("load", resolve, { once: true });
                img.addEventListener("error", resolve, { once: true });
            })));
            return imgs.length === 4 && imgs.every((img) => img.complete && img.naturalWidth > 0 && img.getAttribute("src")?.endsWith(".png"));
        }',
        true
    );

    $page->assertNoSmoke();
});

it('adapts layout on mobile viewport with horizontal table scroll and hidden stats badge', function (): void {
    $page = visit('/')->on()->mobile();

    $page
        ->assertNoSmoke()
        ->assertNoBrokenImages()
        ->assertSee('Metallica')
        ->assertSee('The Beatles')
        ->assertSee('BABYMONSTER')
        ->assertDontSee('3 Artistas • 12 Fotos')
        ->assertAttributeContains('div[role="region"][aria-labelledby="artists-table-caption"]', 'class', 'overflow-x-auto')
        ->assertScript(
            '() => {
                const region = document.querySelector("div[role=\'region\'][aria-labelledby=\'artists-table-caption\']");
                if (!region) {
                    return false;
                }
                const style = getComputedStyle(region);
                return style.overflowX === "auto" && region.scrollWidth > region.clientWidth;
            }',
            true
        );
});
