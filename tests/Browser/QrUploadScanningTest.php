<?php

use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
});

// Filament 5.10 pulls session notifications with a Livewire request right
// after the login page loads; filling the form before that round trip
// finishes can lose the typed password, so let it settle first.
function signIn(): mixed
{
    return visit('/admin/login')
        ->waitForEvent('networkidle')
        ->wait(1)
        ->fill('input[type="email"]', test()->user->email)
        ->fill('input[type="password"]', 'password')
        ->press('button[type="submit"]')
        ->assertPathIs('/admin');
}

it('signs in through the Filament login form', function () {
    signIn()->assertSee('Dashboard');
});

it('renders the scanner showcase without JavaScript errors', function () {
    signIn()
        ->navigate('/admin/scanner-showcase')
        ->assertSee('Scanner Showcase')
        ->assertSee('QR codes only')
        ->assertSee('Focus handoff pair')
        ->assertNoJavaScriptErrors();
});

it('decodes an uploaded QR image into the basic scanner field', function () {
    signIn()
        ->navigate('/admin/scanner-showcase')
        // Scope the click to the unrestricted basic scanner: the title
        // attribute repeats on every section's button.
        ->click('section:has-text("Basic scanner") >> button[title="Scan QR with camera"]')
        // The modal's file input is scoped the same way: every section
        // renders an identical input, and restricted sections (e.g. retail
        // barcodes) intentionally reject QR uploads via their formats() filter.
        ->attach('section:has-text("Basic scanner") >> input[type="file"]', __DIR__.'/Fixtures/qr-code-sample.png')
        ->wait(5)
        ->assertValue('input[placeholder="Scan any code..."]', 'technomed.asia');
});

it('shows the offline banner on both showcase fields and blocks scans only in block mode', function () {
    $bannerInput = '[data-field-name="offline_banner"] [data-qr-part="scanner.input"]';
    $blockInput = '[data-field-name="offline_block"] [data-qr-part="scanner.input"]';
    $bannerNotice = '[data-field-name="offline_banner"] [data-qr-part="offline.banner"]';
    $blockNotice = '[data-field-name="offline_block"] [data-qr-part="offline.banner"]';
    $blockReasons = '[data-field-name="offline_block"] [data-qr-part="scanner.reasons"]';

    $page = signIn()
        ->navigate('/admin/scanner-showcase')
        ->waitForEvent('networkidle')
        ->assertSee('Offline banner and block')
        ->assertMissing($bannerNotice)
        ->assertMissing($blockNotice);

    $page->offline()->wait(0.5)
        ->assertVisible($bannerNotice)
        ->assertVisible($blockNotice)
        ->assertSeeIn($bannerNotice, 'This page is offline')
        ->assertSeeIn($blockNotice, 'This page is offline');

    $page->click($bannerInput)
        ->typeSlowly($bannerInput, 'BANNER-1', 8)
        ->keys($bannerInput, 'Enter')
        ->wait(1)
        ->assertValue($bannerInput, 'BANNER-1');

    $page->click($blockInput)
        ->typeSlowly($blockInput, 'BLOCKED-1', 8)
        ->keys($blockInput, 'Enter')
        ->wait(1)
        ->assertValueIsNot($blockInput, 'BLOCKED-1')
        ->assertVisible($blockReasons)
        ->assertSeeIn($blockReasons, 'Scanning is blocked while this page is offline.');
});
