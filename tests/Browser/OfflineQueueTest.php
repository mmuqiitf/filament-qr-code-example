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

it('queues linear sequence steps offline, halts on a bad SKU, and runs onCompleted once after fixing', function () {
    $root = '[data-testid="linear-sequence"]';
    $palletInput = "{$root} input[data-qr-step=\"pallet\"]";
    $skuInput = "{$root} input[data-qr-step=\"item_sku\"]";
    $halted = "{$root} [data-qr-part=\"sequence.step-halted\"]";
    $queueStatus = "{$root} [data-qr-part=\"queue.status\"]";

    $page = signIn()
        ->navigate('/admin/offline-queue')
        ->waitForEvent('networkidle')
        ->assertSee('One linear sequence, queued step by step')
        ->assertSeeIn('[data-added="PRD-1003"]', '+0');

    $page->offline()->wait(0.5);

    // Focusing a step routes keyboard-wedge bursts into the sequence above/below the collector cleanly.
    $page->click($palletInput);
    wedgeBurst($page, 'PAL-101');
    wedgeBurst($page, 'PRD-9999');
    wedgeBurst($page, 'SN-1003-01');

    $page->assertScript("document.querySelectorAll('{$root} [data-qr-part=\"sequence.step-pending\"]').length", 3)
        ->assertScript("document.querySelectorAll('{$root} .fi-qr-sequence-chip-pending').length", 3)
        ->assertAttribute($root, 'data-qr-queue-pending', 'true')
        ->assertSeeIn('[data-added="PRD-1003"]', '+0');

    // Submit guard blocks Finish receiving while sequence steps remain queued.
    $page->press('Finish receiving')
        ->wait(0.4)
        ->assertSeeIn("{$root} [data-qr-part=\"queue.submit-notice\"]", 'Scans are still waiting to be sent (3)')
        ->assertSeeIn('[data-added="PRD-1003"]', '+0');

    // Reconnect: PAL-101 succeeds, PRD-9999 halts at step 2 with SN-1003-01 still waiting behind it.
    $page->online()->wait(4);

    $page->assertVisible($halted)
        ->assertSeeIn($halted.' .fi-qr-queue-code', 'PRD-9999')
        ->assertSeeIn($halted.' .fi-qr-sequence-step-halted-reason', 'No record found for "PRD-9999".')
        ->assertScript("document.querySelectorAll('{$root} .fi-qr-sequence-chip-halted').length", 1)
        ->assertSeeIn($queueStatus, 'Paused on SKU. Retry, skip, or discard.')
        ->assertSeeIn('[data-added="PRD-1003"]', '+0');

    // Replace the halted SKU with a valid SKU: queue resumes and completes SN-1003-01, incrementing stock once.
    scanOffline($page, $skuInput, 'PRD-1003');
    $page->wait(3);

    $page->assertMissing($halted)
        ->assertSeeIn($queueStatus, 'All sent')
        ->assertSeeIn('[data-added="PRD-1003"]', '+1')
        ->assertNoJavaScriptErrors();

    expect(Product::query()->where('sku', 'PRD-1003')->value('stock'))->toBe(31);
});

it('queues bounded repeat(2) bundle sequence offline and completes on reconnect', function () {
    $root = '[data-testid="bundle-sequence"]';
    $boxInput = "{$root} input[data-qr-step=\"box\"]";
    $queueStatus = "{$root} [data-qr-part=\"queue.status\"]";

    $page = signIn()
        ->navigate('/admin/offline-queue')
        ->waitForEvent('networkidle')
        ->assertSee('One bounded repeat(2) sequence, queued offline');

    $page->offline()->wait(0.5);

    $page->click($boxInput);
    wedgeBurst($page, 'BOX-12');
    wedgeBurst($page, 'UNIT-A1');

    // At 1 / 2 the step-chip override must NOT show a completed green checkmark early.
    $page->assertScript("document.querySelectorAll('{$root} .fi-qr-sequence-step-chip.bg-success-500').length", 0)
        ->assertSeeIn($root, '1 / 2');

    wedgeBurst($page, 'UNIT-A2');

    $page->assertAttribute($root, 'data-qr-queue-pending', 'true')
        ->assertSeeIn($queueStatus, '3');

    $page->online()->wait(4);

    $page->assertSeeIn($queueStatus, 'All sent')
        ->assertSee('Bundle BOX-12 complete')
        ->assertNoJavaScriptErrors();
});

it('queues static optional() skip and open-ended repeat() parcel sequence offline and completes on reconnect', function () {
    $root = '[data-testid="parcel-sequence"]';
    $carrierInput = "{$root} input[data-qr-step=\"carrier\"]";
    $queueStatus = "{$root} [data-qr-part=\"queue.status\"]";

    $page = signIn()
        ->navigate('/admin/offline-queue')
        ->waitForEvent('networkidle')
        ->assertSee('One static optional() + open-ended repeat() sequence, queued offline');

    $page->offline()->wait(0.5);

    $page->click($carrierInput);
    wedgeBurst($page, 'CAR-42');

    // Inline Skip button skips the empty static optional() seal step while offline.
    $page->click("{$root} button[aria-label=\"Skip Seal (optional)\"]")
        ->wait(0.3);

    wedgeBurst($page, 'ITM-101');
    wedgeBurst($page, 'ITM-102');
    wedgeBurst($page, 'DONE');

    $page->assertAttribute($root, 'data-qr-queue-pending', 'true');

    $page->online()->wait(4);

    $page->assertSeeIn($queueStatus, 'All sent')
        ->assertSee('Parcel CAR-42 sealed')
        ->assertNoJavaScriptErrors();
});
