<?php

namespace App\Filament\Pages;

use App\Models\Product;
use App\Models\ReceivedLine;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Mmuqiitf\FilamentQrCode\Enums\BarcodeFormat;
use Mmuqiitf\FilamentQrCode\Enums\BarcodeType;
use Mmuqiitf\FilamentQrCode\Enums\HardwareInputScope;
use Mmuqiitf\FilamentQrCode\Forms\Components\QrScanner;
use Mmuqiitf\FilamentQrCode\Gs1\ElementString;
use Mmuqiitf\FilamentQrCode\Gs1\Gs1;
use Mmuqiitf\FilamentQrCode\Tables\Columns\BarcodeColumn;

/**
 * Receiving against GS1 logistic labels: one scan of a GS1-128 (or GS1
 * DataMatrix / GS1 QR) label fills the GTIN, expiry, batch, serial, net
 * weight and count. The package rejects labels that are not valid GS1 or
 * lack a GTIN and expiry; the page then rejects expired stock and GTINs that
 * are not in Products. Received lines are listed with their label redrawn as
 * GS1-128.
 *
 * @property Schema $form
 */
class Gs1Receiving extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.gs1-receiving';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static \UnitEnum|string|null $navigationGroup = 'Workflows & Operations';

    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'GS1 Receiving';

    protected static ?string $navigationLabel = 'GS1 Receiving';

    protected static ?string $slug = 'gs1-receiving';

    /**
     * AI => field the scan fills.
     */
    public const FILL = [
        '01' => 'gtin',
        '10' => 'batch',
        '17' => 'expires_at',
        '21' => 'serial',
        '3103' => 'net_weight_kg',
        '30' => 'quantity',
    ];

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'gs1Receiving';
    }

    public function mount(): void
    {
        $this->form->fill(['quantity' => 1, 'strict_gs1' => false]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Scan the pallet or case label')
                    ->description('Shoot the GS1-128 label with a handheld scanner (no need to click the field) or use the camera. The label must carry a GTIN (01) and an expiry date (17).')
                    ->schema([
                        Toggle::make('strict_gs1')
                            ->label('Strict GS1 syntax rules (times, ISO codes, AI pairing)')
                            ->helperText('Added in 1.5: opt into strict: true validation from the GS1 Barcode Syntax Dictionary.')
                            ->default(false)
                            ->live()
                            ->dehydrated(false),

                        QrScanner::make('label')
                            ->label('GS1 label')
                            // Filament lower-cases the label's first letter ("gS1 label") in messages.
                            ->validationAttribute('GS1 label')
                            // Fills these fields and empties the ones a label does not carry.
                            ->gs1(fill: self::FILL, require: ['01', '17'], strict: fn (Get $get): bool => (bool) $get('strict_gs1'))
                            // Downstream hooks receive the parsed ElementString directly (1.7+) without re-parsing.
                            ->validateUsing(function (ElementString $gs1): ?string {
                                $expiry = $gs1->date('17');

                                return $expiry !== null && $expiry->lt(today())
                                    ? "Expired on {$expiry->toDateString()}. Quarantine the stock instead of receiving it."
                                    : null;
                            })
                            ->validateUsing(function (ElementString $gs1): ?string {
                                $gtin = $gs1->get('01');

                                return Product::forGtin($gtin) === null
                                    ? "GTIN {$gtin} is not in the product catalogue."
                                    : null;
                            })
                            // Runs for scans and pasted labels, after the package's GS1 fill.
                            ->afterStateUpdated(fn (?string $state, Get $get, Set $set) => $this->showProduct($state, $get, $set))
                            // The package shows the reason under the field and leaves the
                            // mapped fields as they were; a rejected label must not leave
                            // an earlier label's line behind.
                            ->onRejected(fn (Set $set) => $this->clearLine($set))
                            ->hardwareInput(scope: HardwareInputScope::Page)
                            ->formats([BarcodeFormat::Code128, BarcodeFormat::DataMatrix, BarcodeFormat::QrCode])
                            ->beep(success: true, error: true)
                            ->preferRearCamera()
                            ->required()
                            ->placeholder('Scan a GS1 label…'),

                        Grid::make(['default' => 1, 'md' => 3])->schema([
                            TextInput::make('product')
                                ->label('Product')
                                ->readOnly()
                                ->dehydrated(false),
                            TextInput::make('gtin')
                                ->label('GTIN (01)')
                                ->validationAttribute('GTIN (01)')
                                ->readOnly()
                                ->required(),
                            DatePicker::make('expires_at')
                                ->label('Expiry (17)')
                                ->readOnly()
                                ->required(),
                            TextInput::make('batch')
                                ->label('Batch / lot (10)')
                                ->readOnly(),
                            TextInput::make('serial')
                                ->label('Serial (21)')
                                ->readOnly(),
                            TextInput::make('net_weight_kg')
                                ->label('Net weight (3103)')
                                ->suffix('kg')
                                ->readOnly(),
                            TextInput::make('quantity')
                                ->label('Count (30)')
                                ->helperText('From AI (30) when the label has one.')
                                ->integer()
                                ->minValue(1)
                                ->required(),
                        ]),
                    ]),
            ]);
    }

    /**
     * Show the product for the label's GTIN. A label without AI (30) leaves
     * the count empty, so fall back to one.
     */
    protected function showProduct(?string $label, Get $get, Set $set): void
    {
        $set('product', filled($label) ? Product::forGtin(Gs1::parse($label)->get('01'))?->name : null);

        if (blank($get('quantity'))) {
            $set('quantity', 1);
        }
    }

    protected function clearLine(Set $set): void
    {
        foreach (self::FILL as $field) {
            $set($field, $field === 'quantity' ? 1 : null);
        }

        $set('product', null);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(ReceivedLine::query()->with('product'))
            ->heading('Received lines')
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('product.name')
                    ->label('Product'),
                BarcodeColumn::make('label')
                    ->type(BarcodeType::Gs1128),
                TextColumn::make('batch')
                    ->placeholder('-'),
                TextColumn::make('serial')
                    ->placeholder('-'),
                TextColumn::make('expires_at')
                    ->label('Expiry')
                    ->date(),
                TextColumn::make('net_weight_kg')
                    ->label('Net kg')
                    ->placeholder('-'),
                TextColumn::make('quantity')
                    ->label('Count'),
                TextColumn::make('created_at')
                    ->label('Received')
                    ->since(),
            ])
            ->emptyStateHeading('Nothing received yet')
            ->emptyStateDescription('Scan a label from the GS1 Labels page.');
    }

    public function receive(): void
    {
        // getState() runs the GS1 and page checks again on the stored label.
        $data = $this->form->getState();

        $product = Product::forGtin(Gs1::parse($data['label'])->get('01'));

        if ($product === null) {
            $this->addError('data.label', 'The label\'s GTIN is not in the product catalogue.');

            return;
        }

        $line = ReceivedLine::create([
            'product_id' => $product->getKey(),
            'label' => $data['label'],
            'gtin' => $data['gtin'],
            'batch' => $data['batch'] ?? null,
            'serial' => $data['serial'] ?? null,
            'expires_at' => $data['expires_at'],
            'net_weight_kg' => $data['net_weight_kg'] ?? null,
            'quantity' => (int) $data['quantity'],
        ]);

        Notification::make()
            ->title("Received {$line->quantity} × {$product->name}")
            ->body("Expires {$data['expires_at']}".($line->batch ? ", batch {$line->batch}" : '').'.')
            ->success()
            ->send();

        $this->form->fill(['quantity' => 1]);
    }
}
