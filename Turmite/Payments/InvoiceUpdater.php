<?php

namespace Paymenter\Extensions\Gateways\Turmite\Payments;

use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Gateways\Turmite\Models\TurmiteInvoice;
use Paymenter\Extensions\Gateways\Turmite\Models\TurmitePayment;

/**
 * Applies a payment update to the transactions of a Paymenter invoice.
 */
final class InvoiceUpdater
{
    private const GATEWAY = 'Turmite';

    /**
     * @return bool false when Paymenter has no such invoice
     */
    public function apply(Payment $payment): bool
    {
        if (preg_match('/^\d{1,18}$/D', $payment->orderId) !== 1) {
            return false;
        }

        // The event and the change of the transaction are saved together, so a repeated IPN never does half of the work.
        return DB::transaction(function () use ($payment): bool {
            $invoice = Invoice::whereKey((int) $payment->orderId)->lockForUpdate()->first();
            if ($invoice === null) {
                return false;
            }
            $this->applyLocked($payment, $invoice);

            return true;
        });
    }

    private function applyLocked(Payment $payment, Invoice $invoice): void
    {
        $events = TurmitePayment::where('invoice_id', $invoice->id)->where('payment_id', $payment->id)->get();
        if ($events->contains(fn (TurmitePayment $event) => $event->status === $payment->status && $event->actually_paid === $payment->actuallyPaid)) {
            return;
        }

        $amount = TurmiteInvoice::where('invoice_id', $invoice->id)->where('turmite_id', $payment->invoiceId)->value('amount');
        $transaction = $invoice->transactions()->where('transaction_id', $payment->id)->first();
        $decision = Decision::make(
            $payment,
            $amount === null ? null : (string) $amount,
            $invoice->currency_code,
            $invoice->status,
            $transaction?->status->value,
            (string) $events->max('payment_updated_at'),
        );

        TurmitePayment::create([
            'invoice_id' => $invoice->id,
            'payment_id' => $payment->id,
            'turmite_invoice_id' => $payment->invoiceId,
            'status' => $payment->status,
            'actually_paid' => $payment->actuallyPaid,
            'pay_amount' => $payment->payAmount,
            'pay_currency' => $payment->payCurrency,
            'network' => $payment->network,
            'payin_hash' => $payment->payinHash,
            'payment_updated_at' => $payment->updatedAt,
            'note' => $decision->note,
            'mismatch' => implode(', ', $decision->mismatch),
        ]);
        if ($decision->mismatch) {
            Log::warning(sprintf('Turmite payment %s (%s) does not agree with invoice %d: %s.', $payment->id, $payment->status, $invoice->id, implode(', ', $decision->mismatch)));
        }

        $this->change($decision->action, $invoice, (string) $amount, $payment->id, $transaction);
    }

    private function change(Action $action, Invoice $invoice, string $amount, string $paymentId, ?InvoiceTransaction $transaction): void
    {
        match ($action) {
            Action::None => null,
            Action::Process => ExtensionHelper::addProcessingPayment($invoice, self::GATEWAY, $amount, null, $paymentId),
            Action::Drop => $transaction?->delete(),
            Action::Succeed => ExtensionHelper::addPayment($invoice, self::GATEWAY, $amount, null, $paymentId),
            Action::Fail => ExtensionHelper::addFailedPayment($invoice, self::GATEWAY, $amount, null, $paymentId),
            Action::Refund => $this->refund($transaction),
        };
    }

    /**
     * Records the refund. The merchant can already have recorded a part of it in Paymenter.
     */
    private function refund(?InvoiceTransaction $transaction): void
    {
        $rest = $transaction === null ? 0.0 : round((float) $transaction->amount - (float) $transaction->refunded_amount, 2);
        if ($transaction !== null && $rest > 0) {
            ExtensionHelper::refundLocally($transaction, $rest);
        }
    }
}
