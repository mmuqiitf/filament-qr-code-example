<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Support\ProductBarcodeType;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Mmuqiitf\FilamentQrCode\Enums\BarcodeFormat;
use Mmuqiitf\FilamentQrCode\Enums\BarcodeType;
use Mmuqiitf\FilamentQrCode\Forms\Components\BarcodeDisplay;
use Mmuqiitf\FilamentQrCode\Forms\Components\QrCodeDisplay;
use Mmuqiitf\FilamentQrCode\Forms\Components\QrScanner;

class ProductForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Product Name')
                    ->required()
                    ->maxLength(255),

                QrScanner::make('sku')
                    ->label('Product SKU (QR / Barcode Scanner)')
                    ->required()
                    ->unique(ignoreRecord: true)
                    ->formats([
                        BarcodeFormat::QrCode,
                        BarcodeFormat::Ean13,
                        BarcodeFormat::Code128,
                        BarcodeFormat::Code39,
                    ])
                    // Programmatic-only hook (formatScannedValue()/triggerOnScan flows).
                    // Live camera/hardware scans normalize via normalizeUsing() below.
                    ->scanFormat(fn (?string $rawValue): ?string => $rawValue ? strtoupper(trim($rawValue)) : null)
                    ->normalizeUsing(fn ($rawValue) => filled($rawValue) ? strtoupper(trim((string) $rawValue)) : $rawValue)
                    // Submit-time guard plus instant feedback: BAD-prefixed scans clear
                    // immediately and dispatch a `qr-scan-rejected` event for notify().
                    ->scanRules(['min:3'])
                    // Scans post live on their own; typed SKUs sync on blur so
                    // rejectWhen()/normalizeUsing() and the QR preview below refresh.
                    ->live(onBlur: true)
                    ->rejectWhen(
                        fn ($state) => str_starts_with((string) $state, 'BAD'),
                        fn ($state) => "Rejected scan [{$state}]: reserved prefix.",
                    )
                    ->sound(true)
                    ->vibrate(true)
                    ->beepFrequency(660)
                    ->beepDuration(120)
                    ->vibrateDuration(200)
                    ->hardwareScanner(enabled: true, burstThresholdMs: 50, terminators: ['Enter', 'Tab'], minBarcodeLength: 2)
                    ->allowUpload(true)
                    ->fps(15)
                    ->placeholder('Scan QR/barcode with camera, handheld scanner, or enter SKU...'),

                TextInput::make('barcode')
                    ->label('Alternative Barcode / EAN')
                    ->maxLength(50),

                TextInput::make('price')
                    ->numeric()
                    ->prefix('$')
                    ->default(0.00)
                    ->required(),

                TextInput::make('stock')
                    ->numeric()
                    ->default(0)
                    ->required(),

                Textarea::make('description')
                    ->rows(3)
                    ->columnSpanFull(),

                QrCodeDisplay::make('product_qr')
                    ->label('Generated Product QR Code')
                    ->data(fn ($record, $get) => filled($get('sku')) ? $get('sku') : $record?->sku)
                    ->size(180)
                    ->color('#0f172a')
                    ->caption('Official Product SKU Verification QR')
                    ->downloadable(true)
                    ->columnSpanFull(),

                BarcodeDisplay::make('product_barcode')
                    ->label('Generated Product Barcode')
                    ->type(fn ($record, $get): BarcodeType => ProductBarcodeType::for(filled($get('barcode')) ? (string) $get('barcode') : ($record?->barcode ? (string) $record->barcode : null)))
                    ->data(fn ($record, $get): ?string => filled($get('barcode')) ? (string) $get('barcode') : ($record?->barcode ? (string) $record->barcode : null))
                    ->columnSpanFull(),
            ]);
    }
}
