<?php

use App\Models\Product;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();

    Product::factory()->create(['sku' => 'PRD-1001', 'name' => 'Wireless Mouse', 'stock' => 10]);
    Product::factory()->create(['sku' => 'PRD-1002', 'name' => 'Gaming Keyboard', 'stock' => 20]);
    Product::factory()->create(['sku' => 'PRD-1003', 'name' => 'USB-C Hub', 'stock' => 30]);
});

// signIn() lives in QrUploadScanningTest.php and reads test()->user.

function scanOffline(mixed $page, string $input, string $code): void
{
    $page->click($input)
        ->typeSlowly($input, $code, 8)
        ->keys($input, 'Enter')
        ->wait(0.3);
}

it('holds scanner scans offline and applies each one once after reconnecting', function () {
    $input = '[data-field-name="sku"] [data-qr-part="scanner.input"]';
    $status = '[data-field-name="sku"] [data-qr-part="queue.status"]';
    $added = '[data-added="PRD-1001"]';

    $page = signIn()
        ->navigate('/admin/offline-queue')
        ->waitForEvent('networkidle')
        ->assertSee('Offline Queue')
        ->assertSeeIn($added, '+0');

    $page->offline()->wait(0.5);

    scanOffline($page, $input, 'PRD-1001');
    scanOffline($page, $input, 'PRD-1001');
    scanOffline($page, $input, 'PRD-1001');

    // Pending, not applied: the server has not seen any of the three.
    $page->assertSeeIn($status, 'Offline. Scans are saved and sent later.')
        ->assertSeeIn($status, '3')
        ->assertSeeIn($added, '+0');

    $page->online()->wait(4);

    $page->assertSeeIn($status, 'All sent')
        ->assertSeeIn($added, '+3')
        ->assertNoJavaScriptErrors();

    expect(Product::query()->where('sku', 'PRD-1001')->value('stock'))->toBe(13);
});

it('holds collector scans offline and runs the host hook once for each', function () {
    $page = signIn()
        ->navigate('/admin/offline-queue')
        ->waitForEvent('networkidle');

    $page->offline()->wait(0.5);

    // signIn() lives in QrUploadScanningTest.php, wedgeBurst() in GoodsReceivingScanningTest.php.
    wedgeBurst($page, 'PRD-1002');
    wedgeBurst($page, 'PRD-1003');

    $page->assertScript("document.querySelectorAll('[data-qr-part=\"collector.pending-item\"]').length", 2);

    expect(Product::query()->where('sku', 'PRD-1002')->value('stock'))->toBe(20);

    $page->online()->wait(4);

    $page->assertSeeIn('[data-added="PRD-1002"]', '+1')
        ->assertSeeIn('[data-added="PRD-1003"]', '+1')
        ->assertScript("document.querySelectorAll('[data-qr-part=\"collector.pending-item\"]').length", 0)
        ->assertNoJavaScriptErrors();

    expect(Product::query()->where('sku', 'PRD-1002')->value('stock'))->toBe(21)
        ->and(Product::query()->where('sku', 'PRD-1003')->value('stock'))->toBe(31);
});
