<?php

namespace Paymenter\Extensions\Gateways\Turmite\Admin\Resources;

use App\Admin\Clusters\InvoiceCluster;
use App\Admin\Resources\InvoiceResource;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Gateways\Turmite\Admin\Resources\TurmitePaymentResource\Pages\ListTurmitePayments;
use Paymenter\Extensions\Gateways\Turmite\Models\TurmitePayment;

/**
 * The payment updates of all invoices, for staff that can see transactions.
 */
class TurmitePaymentResource extends Resource
{
    protected static ?string $model = TurmitePayment::class;

    protected static ?string $cluster = InvoiceCluster::class;

    protected static ?string $slug = 'turmite-payments';

    protected static string|\BackedEnum|null $navigationIcon = 'ri-coins-line';

    protected static string|\BackedEnum|null $activeNavigationIcon = 'ri-coins-fill';

    public static function getModelLabel(): string
    {
        return __('turmite::payments.payment');
    }

    public static function getPluralModelLabel(): string
    {
        return __('turmite::payments.payments');
    }

    public static function getNavigationLabel(): string
    {
        return __('turmite::payments.payments');
    }

    public static function canViewAny(): bool
    {
        return (bool) Auth::user()?->hasPermission('admin.invoice_transactions.viewAny');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('invoice_id')
                    ->label(__('turmite::payments.invoice'))
                    ->url(fn (TurmitePayment $record): string => InvoiceResource::getUrl(config('settings.immutable_invoices_enabled', false) ? 'view' : 'edit', ['record' => $record->invoice_id]))
                    ->searchable(),
                TextColumn::make('payment_id')
                    ->label(__('turmite::payments.payment_id'))
                    ->description(fn (TurmitePayment $record): string => __('turmite::payments.amount', [
                        'paid' => $record->actually_paid,
                        'due' => $record->pay_amount,
                        'currency' => strtoupper($record->pay_currency),
                    ]))
                    ->searchable(),
                TextColumn::make('status')
                    ->label(__('turmite::payments.status'))
                    ->description(fn (TurmitePayment $record): string => (string) $record->created_at?->format('Y-m-d H:i'))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'finished' => 'success',
                        'expired', 'failed', 'refunded' => 'danger',
                        'partially_paid' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('note')
                    ->label(__('turmite::payments.note'))
                    ->formatStateUsing(fn (TurmitePayment $record): string => $record->noteText())
                    ->extraCellAttributes(['style' => 'min-width: 15rem'])
                    ->wrap(),
                TextColumn::make('network')
                    ->label(__('turmite::payments.network'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('payin_hash')
                    ->label(__('turmite::payments.transaction'))
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateHeading(__('turmite::payments.empty'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTurmitePayments::route('/'),
        ];
    }
}
