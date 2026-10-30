<?php

namespace App\Filament\Resources\StockAdjustmentResource\Pages;

use App\Filament\Resources\StockAdjustmentResource;
use App\Services\StockReconciliationService;
use App\Support\LimitGuard;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Model;

class ListStockAdjustments extends ListRecords
{
    protected static string $resource = StockAdjustmentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->visible(fn (): bool => LimitGuard::allowsWrites())
                ->using(function (array $data): ?Model {
                    if (! LimitGuard::allowsWrites()) {
                        Notification::make()
                            ->danger()
                            ->title('Mode baca-saja')
                            ->body('Sistem sedang dalam mode '.LimitGuard::label().'. Penyesuaian stok tidak dapat disimpan.')
                            ->send();

                        $this->halt();

                        return null;
                    }

                    try {
                        $rawQuantity = (string) $data['quantity'];
                        $parsedQuantity = (float) str_replace(',', '.', str_replace('.', '', $rawQuantity));

                        /** @var StockReconciliationService $service */
                        $service = app(StockReconciliationService::class);

                        return $service->createManualAdjustment(
                            ingredientId: isset($data['ingredient_id']) ? (int) $data['ingredient_id'] : null,
                            quantity: $parsedQuantity,
                            adjustmentType: (string) $data['adjustment_type'],
                            reason: $data['reason'] ?? null,
                            reportedBy: $data['reported_by'] ?? null,
                            adjustedAt: $data['adjusted_at'] ?? null,
                        );
                    } catch (\RuntimeException $e) {
                        Notification::make()
                            ->title('Gagal membuat penyesuaian')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                        $this->halt();

                        return null;
                    }
                }),
        ];
    }
}
