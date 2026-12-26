<?php

namespace App\Filament\Pages;

use App\Models\Product;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Mmuqiitf\FilamentQrCode\Enums\BarcodeFormat;
use Mmuqiitf\FilamentQrCode\Enums\ScanMode;
use Mmuqiitf\FilamentQrCode\Forms\Components\QrCollector;
use Mmuqiitf\FilamentQrCode\Forms\Components\QrScanner;
use Mmuqiitf\FilamentQrCode\Forms\Components\QrScanSequence;
use Mmuqiitf\FilamentQrCode\Support\ScanReplay;
use Mmuqiitf\FilamentQrCode\Support\ScanStep;

/**
 * Receiving station that keeps working when the server cannot be reached
 * (filament-qr-code 1.6). Scans made offline are held in the browser and sent in
 * order once the server answers again. Every scan carries an id and the scan
 * ledger (config/qr-code.php, scan.queue.ledger) makes a scan the browser sends
 * twice count once.
 *
 * The counters come from the products table, so they show what the server
 * applied, not what the browser believes.
 *
 * @property Schema $form
 */
class OfflineQueue extends Page
{
    /**
     * The demo SKUs shown in the stock table.
     *
     * @var list<string>
     */
    public const DEMO_SKUS = ['PRD-1001', 'PRD-1002', 'PRD-1003'];

    protected string $view = 'filament.pages.offline-queue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignalSlash;

    protected static \UnitEnum|string|null $navigationGroup = 'Workflows & Operations';

    protected static ?int $navigationSort = 11;

    protected static ?string $title = 'Offline Queue';

    protected static ?string $navigationLabel = 'Offline Queue';

    protected static ?string $slug = 'offline-queue';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * Stock of each demo SKU when the page opened, so the table can show what this session added.
     *
     * @var array<string, int>
     */
    public array $baseline = [];

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'offlineQueue';
    }

    public function mount(): void
    {
        $this->baseline = Product::query()
            ->whereIn('sku', self::DEMO_SKUS)
            ->pluck('stock', 'sku')
            ->map(fn (mixed $stock): int => (int) $stock)
            ->all();

        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('One scanner, one unit per scan')
                    ->description('A server-checked scanner: every scan is looked up and adds one unit to the product. Offline, scans wait in the browser (pending, not applied) and are sent in order when the server answers.')
                    ->schema([
                        QrScanner::make('sku')
                            ->label('Receive one unit')
                            ->mode(ScanMode::Continuous)
                            ->formats([BarcodeFormat::QrCode, BarcodeFormat::Code128])
                            ->normalizeWith(uppercase: true)
                            ->lookup(Product::class, 'sku')
                            ->queueWhenOffline()
                            // Per field: up to 50 held scans, dropped after 4 hours. The config defaults are 200 and 12 hours.
                            ->offlineQueue(maxItems: 50, ttlMinutes: 240)
                            // The scanner funnel already skips onScanned() for a scan id it has seen, so this runs once per scan.
                            ->onScanned(function (Product $record): void {
                                $record->increment('stock');
                            })
                            ->dehydrated(false)
                            ->beep(success: true, error: true)
                            ->flash()
                            ->placeholder('Scan PRD-1001...'),
                    ]),

                Section::make('One collector, a host hook that uses the scan id')
                    ->description('Collector scans that need the server (item rules, or a host hook like this page has) queue too. The hook runs once per scan id, even when the browser sends the scan again after a lost response.')
                    ->schema([
                        QrCollector::make('batch')
                            ->label('Receive a batch')
                            ->itemRules(['regex:/^PRD-\d+$/', Rule::exists('products', 'sku')])
                            ->normalizeWith(uppercase: true)
                            ->formats([BarcodeFormat::QrCode, BarcodeFormat::Code128])
                            ->delayBetweenScans(300)
                            ->queueWhenOffline()
                            ->dehydrated(false),
                    ]),

                Section::make('One linear sequence, queued step by step')
                    ->description('Statically linear, static optional(), bounded repeat(n), and open-ended repeat() server-checked QrScanSequence steps queue offline (when(), optional(Closure), repeat(Closure), and continuous() still block). Held steps advance the cursor locally, halt on a failing step (Retry, Skip, Discard, or rescan), and run onCompleted() once when the batch finishes.')
                    ->schema([
                        QrScanSequence::make()
                            ->statePath('package')
                            ->steps([
                                ScanStep::make('pallet')
                                    ->label('Pallet')
                                    ->validateUsing(['regex:/^PAL-\d+$/']),
                                ScanStep::make('item_sku')
                                    ->label('SKU')
                                    ->lookup(Product::class, 'sku'),
                                ScanStep::make('serial')
                                    ->label('Serial')
                                    ->validateUsing(['regex:/^SN-[A-Z0-9-]+$/']),
                            ])
                            ->normalizeWith(uppercase: true)
                            ->formats([BarcodeFormat::QrCode, BarcodeFormat::Code128])
                            ->queueWhenOffline()
                            ->offlineQueue(maxItems: 50, ttlMinutes: 240)
                            ->onCompleted(function (array $values, ?string $scanId): void {
                                $sku = strtoupper((string) ($values['item_sku'] ?? ''));

                                if ($sku === '') {
                                    return;
                                }

                                ScanReplay::once(
                                    $scanId,
                                    fn (): int => Product::query()->where('sku', $sku)->increment('stock'),
                                    scope: 'offline-queue-demo:package',
                                );
                            })
                            ->extraAttributes([
                                'data-testid' => 'linear-sequence',
                                'x-on:offline-queue-finished.window' => 'resetSequence()',
                            ]),
                    ]),

                Section::make('One bounded repeat(2) sequence, queued offline')
                    ->description('Added in 1.5: bounded repeat(n) steps queue offline with local k / n progress and pending chips, halt at the head on rejection, and complete only once the queued batch drains.')
                    ->schema([
                        QrScanSequence::make()
                            ->statePath('bundle')
                            ->steps([
                                ScanStep::make('box')
                                    ->label('Box')
                                    ->validateUsing(['regex:/^BOX-\d+$/']),
                                ScanStep::make('units')
                                    ->label('Unit serials (×2)')
                                    ->repeat(2)
                                    ->validateUsing(['regex:/^UNIT-[A-Z0-9-]+$/']),
                            ])
                            ->normalizeWith(uppercase: true)
                            ->formats([BarcodeFormat::QrCode, BarcodeFormat::Code128])
                            ->queueWhenOffline()
                            ->offlineQueue(maxItems: 50, ttlMinutes: 240)
                            ->onCompleted(function (array $values, ?string $scanId): void {
                                $box = (string) ($values['box'] ?? '');

                                if ($box === '') {
                                    return;
                                }

                                ScanReplay::once(
                                    $scanId,
                                    fn () => Notification::make()
                                        ->title("Bundle {$box} complete")
                                        ->body('Both unit serials verified after queue replay.')
                                        ->success()
                                        ->send(),
                                    scope: 'offline-queue-demo:bundle',
                                );
                            })
                            ->extraAttributes([
                                'data-testid' => 'bundle-sequence',
                                'x-on:offline-queue-finished.window' => 'resetSequence()',
                            ]),
                    ]),

                Section::make('One static optional() + open-ended repeat() sequence, queued offline')
                    ->description('Added in 1.6: skip an empty static optional() step inline while offline, scan any number of items into an open-ended repeat() step, and finish with DONE or the Done control.')
                    ->schema([
                        QrScanSequence::make()
                            ->statePath('parcel')
                            ->steps([
                                ScanStep::make('carrier')
                                    ->label('Carrier')
                                    ->validateUsing(['regex:/^CAR-\d+$/']),
                                ScanStep::make('seal')
                                    ->label('Seal (optional)')
                                    ->optional()
                                    ->validateUsing(['regex:/^SEAL-\d+$/']),
                                ScanStep::make('items')
                                    ->label('Item serials')
                                    ->repeat()
                                    ->finishWith('DONE')
                                    ->validateUsing(['regex:/^ITM-[A-Z0-9-]+$/']),
                            ])
                            ->normalizeWith(uppercase: true)
                            ->formats([BarcodeFormat::QrCode, BarcodeFormat::Code128])
                            ->queueWhenOffline()
                            ->offlineQueue(maxItems: 50, ttlMinutes: 240)
                            ->onCompleted(function (array $values, ?string $scanId): void {
                                $carrier = (string) ($values['carrier'] ?? '');

                                if ($carrier === '') {
                                    return;
                                }

                                $itemCount = is_array($values['items'] ?? null) ? count($values['items']) : 0;

                                ScanReplay::once(
                                    $scanId,
                                    fn () => Notification::make()
                                        ->title("Parcel {$carrier} sealed")
                                        ->body("{$itemCount} item(s) verified after queue replay.")
                                        ->success()
                                        ->send(),
                                    scope: 'offline-queue-demo:parcel',
                                );
                            })
                            ->extraAttributes([
                                'data-testid' => 'parcel-sequence',
                                'x-on:offline-queue-finished.window' => 'resetSequence()',
                            ]),
                    ]),
            ]);
    }

    /**
     * The collector calls this for every accepted scan (and `QrCollectAction` would too).
     * As of 1.5, the package wraps queued handleCollectorScan() calls in ScanLedger
     * automatically; keeping ScanReplay::once() here also protects direct Livewire calls.
     */
    public function handleCollectorScan(string $code, ?string $scanId = null, ?string $queuedAt = null): void
    {
        ScanReplay::once(
            $scanId,
            fn (): int => Product::query()->where('sku', strtoupper($code))->increment('stock'),
            scope: 'offline-queue-demo:batch',
        );
    }

    public function submit(): void
    {
        $this->form->getState();

        Notification::make()
            ->title('Receiving finished')
            ->body('Every scan was sent to the server.')
            ->success()
            ->send();

        $this->form->fill();
        $this->dispatch('offline-queue-finished');
    }

    /**
     * @return Collection<int, array{sku: string, name: string, stock: int, added: int}>
     */
    public function getStockRows(): Collection
    {
        return Product::query()
            ->whereIn('sku', self::DEMO_SKUS)
            ->orderBy('sku')
            ->get()
            ->map(fn (Product $product): array => [
                'sku' => (string) $product->sku,
                'name' => (string) $product->name,
                'stock' => (int) $product->stock,
                'added' => (int) $product->stock - ($this->baseline[$product->sku] ?? (int) $product->stock),
            ]);
    }
}
