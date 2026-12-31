<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Mmuqiitf\FilamentQrCode\Tables\Actions\QrCollectAction;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    /**
     * Called by the collect-action modal for every scanned code (the $wire channel).
     */
    public function handleCollectorScan(string $code, ?string $scanId = null, ?string $queuedAt = null): void
    {
        $action = $this->getMountedAction() ?? $this->getTable()->getAction('qr_collect');

        if (! $action instanceof QrCollectAction) {
            return;
        }

        $action->handleScan($code, $this, $scanId, $queuedAt);
    }
}
