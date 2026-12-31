<?php

use App\Filament\Pages\OfflineQueue;
use App\Models\Product;
use App\Models\User;
use Livewire\Livewire;
use Mmuqiitf\FilamentQrCode\Forms\Components\QrCollector;
use Mmuqiitf\FilamentQrCode\Forms\Components\QrScanner;
use Mmuqiitf\FilamentQrCode\Forms\Components\QrScanSequence;

beforeEach(function () {
    $this->actingAs(User::factory()->create());

    $this->mouse = Product::factory()->create(['sku' => 'PRD-1001', 'name' => 'Wireless Mouse', 'stock' => 10]);
    Product::factory()->create(['sku' => 'PRD-1002', 'name' => 'Gaming Keyboard', 'stock' => 20]);
});

function offlineQueueFieldKey(mixed $test, string $class, string $name): string
{
    return $test->instance()->form
        ->getComponent(fn ($component): bool => $component instanceof $class && $component->getName() === $name)
        ->getKey();
}

it('serves the offline queue page at /admin/offline-queue', function () {
    expect(OfflineQueue::getUrl())->toEndWith('/admin/offline-queue')
        ->and(OfflineQueue::getRouteName())->toBe('filament.admin.pages.offlineQueue');

    $this->get(OfflineQueue::getUrl())
        ->assertSuccessful()
        ->assertSee('Offline Queue');
});

it('turns the queue on for the scanner and the collector and holds the ledger config', function () {
    Livewire::test(OfflineQueue::class)
        ->assertSeeHtml('data-field-name="sku"')
        ->assertSee('Receive a batch')
        ->assertSeeHtml('&quot;offline&quot;:&quot;queue&quot;')
        ->assertSeeHtml('&quot;maxItems&quot;:50')
        ->assertSeeHtml('\u0022offline\u0022:\u0022queue\u0022');

    // The default stays the banner: only the fields on this page opt in.
    expect(config('qr-code.scan.offline'))->toBe('banner')
        ->and(config('qr-code.scan.queue.ledger.store'))->toBeNull();

    Livewire::test(OfflineQueue::class)
        ->assertSeeHtml('data-qr-guard-submit');
});

it('adds one unit per scanner scan id, even when the browser sends the scan again', function () {
    $test = Livewire::test(OfflineQueue::class);
    $key = offlineQueueFieldKey($test, QrScanner::class, 'sku');
    $scan = ['code' => 'PRD-1001', 'source' => 'camera', 'scanId' => '2f4c7b1e-0a53-4f0b-9d84-6c1a7f3b8e21'];

    $test->call('callSchemaComponentMethod', $key, 'handleScan', $scan)
        ->assertReturned(fn (array $result): bool => $result['passes'] === true && ! isset($result['duplicate']));

    $test->call('callSchemaComponentMethod', $key, 'handleScan', $scan)
        ->assertReturned(fn (array $result): bool => $result['passes'] === true && $result['duplicate'] === true);

    expect($this->mouse->fresh()->stock)->toBe(11);

    $test->call('callSchemaComponentMethod', $key, 'handleScan', [...$scan, 'scanId' => '9b0f6d3a-7c2e-4a51-8e17-3d5c0b9a4f62']);

    expect($this->mouse->fresh()->stock)->toBe(12);
});

it('runs the collector hook once per scan id and shows what the server applied', function () {
    $test = Livewire::test(OfflineQueue::class);

    $test->call('handleCollectorScan', 'prd-1002', 'c5e8a1d4-3b7f-4e92-a6d0-8f1b2c4e7a93', now()->toIso8601String())
        ->call('handleCollectorScan', 'PRD-1002', 'c5e8a1d4-3b7f-4e92-a6d0-8f1b2c4e7a93', now()->toIso8601String())
        ->assertSeeHtml('data-added="PRD-1002"')
        ->assertSee('+1');

    expect(Product::query()->where('sku', 'PRD-1002')->value('stock'))->toBe(21);

    $test->call('handleCollectorScan', 'PRD-1002', 'a1d9e2f6-5c48-4b07-9e3a-7d6f0c8b1a54');

    expect(Product::query()->where('sku', 'PRD-1002')->value('stock'))->toBe(22);
});

it('checks a collector scan without side effects and rejects unknown SKUs', function () {
    $test = Livewire::test(OfflineQueue::class);
    $key = offlineQueueFieldKey($test, QrCollector::class, 'batch');

    $test->call('callSchemaComponentMethod', $key, 'checkCollectorItem', ['code' => 'PRD-1001'])
        ->assertReturned(fn (array $result): bool => $result['passes'] === true);

    $test->call('callSchemaComponentMethod', $key, 'checkCollectorItem', ['code' => 'PRD-9999'])
        ->assertReturned(fn (array $result): bool => $result['passes'] === false);

    expect($this->mouse->fresh()->stock)->toBe(10);
});

it('finishes receiving and tells the browser to clear', function () {
    Livewire::test(OfflineQueue::class)
        ->call('submit')
        ->assertNotified('Receiving finished')
        ->assertDispatched('offline-queue-finished');
});

it('queues the linear receiving sequence and runs onCompleted once per completing scan id', function () {
    $test = Livewire::test(OfflineQueue::class);

    /** @var QrScanSequence $sequence */
    $sequence = $test->instance()->form->getComponent(fn ($component): bool => $component instanceof QrScanSequence);
    $key = $sequence->getKey();
    $payload = $sequence->getScanPayload();

    expect($payload['offline'])->toBe('queue')
        ->and($payload['offlineQueue']['maxItems'])->toBe(50);

    $test->call('callSchemaComponentMethod', $key, 'handleStepScan', [
        'step' => 'pallet',
        'code' => 'PAL-101',
        'source' => 'hardware',
        'scanId' => '0c1f2e3a-4b5c-4d6e-8f70-1a2b3c4d5e61',
    ])->assertReturned(fn (array $result): bool => $result['passes'] === true && $result['completed'] === false);

    $test->call('callSchemaComponentMethod', $key, 'handleStepScan', [
        'step' => 'item_sku',
        'code' => 'prd-1002',
        'source' => 'hardware',
        'scanId' => '0c1f2e3a-4b5c-4d6e-8f70-1a2b3c4d5e62',
    ])->assertReturned(fn (array $result): bool => $result['passes'] === true && $result['code'] === 'PRD-1002');

    $completing = [
        'step' => 'serial',
        'code' => 'SN-1002-01',
        'source' => 'hardware',
        'scanId' => '0c1f2e3a-4b5c-4d6e-8f70-1a2b3c4d5e63',
    ];

    $test->call('callSchemaComponentMethod', $key, 'handleStepScan', $completing)
        ->assertReturned(fn (array $result): bool => $result['passes'] === true && $result['completed'] === true && ! isset($result['duplicate']));

    // Replaying the same completing scanId must converge without incrementing stock again.
    $test->call('callSchemaComponentMethod', $key, 'handleStepScan', $completing)
        ->assertReturned(fn (array $result): bool => $result['passes'] === true && $result['duplicate'] === true);

    expect(Product::query()->where('sku', 'PRD-1002')->value('stock'))->toBe(21);
});

it('queues the bounded repeat(2) bundle sequence offline and completes after two unit serials', function () {
    $test = Livewire::test(OfflineQueue::class);

    /** @var QrScanSequence $bundle */
    $bundle = $test->instance()->form->getComponent(
        fn ($component): bool => $component instanceof QrScanSequence && $component->getComponentStatePath() === 'data.bundle',
    );
    $key = $bundle->getKey();
    $payload = $bundle->getScanPayload();

    expect($payload['offline'])->toBe('queue')
        ->and($payload['steps'][1]['repeat'])->toBe(2);

    $test->call('callSchemaComponentMethod', $key, 'handleStepScan', [
        'step' => 'box',
        'code' => 'BOX-7',
        'source' => 'hardware',
        'scanId' => '11111111-2222-4333-8444-555555555501',
    ])->assertReturned(fn (array $result): bool => $result['passes'] === true && $result['next_step'] === 'units');

    $test->call('callSchemaComponentMethod', $key, 'handleStepScan', [
        'step' => 'units',
        'code' => 'UNIT-A1',
        'source' => 'hardware',
        'scanId' => '11111111-2222-4333-8444-555555555502',
    ])->assertReturned(fn (array $result): bool => $result['passes'] === true && $result['completed'] === false);

    $test->call('callSchemaComponentMethod', $key, 'handleStepScan', [
        'step' => 'units',
        'code' => 'UNIT-A2',
        'source' => 'hardware',
        'scanId' => '11111111-2222-4333-8444-555555555503',
    ])->assertReturned(fn (array $result): bool => $result['passes'] === true && $result['completed'] === true)
        ->assertNotified('Bundle BOX-7 complete');
});

it('queues the static optional() and open-ended repeat() parcel sequence offline and finishes on DONE', function () {
    $test = Livewire::test(OfflineQueue::class);

    /** @var QrScanSequence $parcel */
    $parcel = $test->instance()->form->getComponent(
        fn ($component): bool => $component instanceof QrScanSequence && $component->getComponentStatePath() === 'data.parcel',
    );
    $key = $parcel->getKey();
    $payload = $parcel->getScanPayload();

    expect($payload['offline'])->toBe('queue')
        ->and($payload['steps'][1]['optional'])->toBeTrue()
        ->and($payload['steps'][2]['repeating'])->toBeTrue()
        ->and($payload['steps'][2]['repeat'])->toBeNull();

    $test->call('callSchemaComponentMethod', $key, 'handleStepScan', [
        'step' => 'carrier',
        'code' => 'CAR-42',
        'source' => 'hardware',
        'scanId' => '22222222-2222-4333-8444-555555555501',
    ])->assertReturned(fn (array $result): bool => $result['passes'] === true && $result['next_step'] === 'seal');

    // Static optional() seal gives way to the following open-ended repeat() items step.
    $test->call('callSchemaComponentMethod', $key, 'handleStepScan', [
        'step' => 'seal',
        'code' => 'ITM-101',
        'source' => 'hardware',
        'scanId' => '22222222-2222-4333-8444-555555555502',
    ])->assertReturned(fn (array $result): bool => $result['passes'] === true && $result['step'] === 'items' && $result['skipped'] === ['seal']);

    $test->call('callSchemaComponentMethod', $key, 'handleStepScan', [
        'step' => 'items',
        'code' => 'DONE',
        'source' => 'hardware',
        'scanId' => '22222222-2222-4333-8444-555555555503',
    ])->assertReturned(fn (array $result): bool => $result['passes'] === true && $result['completed'] === true)
        ->assertNotified('Parcel CAR-42 sealed');
});
