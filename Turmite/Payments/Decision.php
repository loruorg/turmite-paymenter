<?php

namespace Paymenter\Extensions\Gateways\Turmite\Payments;

/**
 * Decides what an IPN changes. It has no side effects.
 */
final class Decision
{
    /**
     * @param  string  $note  why, for the merchant: a key of `notes` in the language file, or empty
     * @param  string[]  $mismatch  fields of the IPN that do not agree with the invoice
     */
    private function __construct(
        public readonly Action $action,
        public readonly string $note = '',
        public readonly array $mismatch = [],
    ) {}

    /**
     * @param  string|null  $amount  price of the Turmite invoice as a decimal string, null when this Paymenter invoice has no such Turmite invoice
     * @param  string  $currency  currency code of the Paymenter invoice
     * @param  string  $invoiceStatus  status of the Paymenter invoice
     * @param  string|null  $transaction  status of the Paymenter transaction of this payment, null when it has none
     * @param  string  $seen  latest updated_at of the earlier IPNs of this payment, or empty
     */
    public static function make(
        Payment $payment,
        ?string $amount,
        string $currency,
        string $invoiceStatus,
        ?string $transaction,
        string $seen,
    ): self {
        $mismatch = [];
        if ($amount === null) {
            $mismatch[] = 'invoice_id';
        }
        if (strtolower($payment->priceCurrency) !== strtolower($currency)) {
            $mismatch[] = 'price_currency';
        }
        if ($amount !== null && (!is_numeric($payment->priceAmount) || (float) $payment->priceAmount !== (float) $amount)) {
            $mismatch[] = 'price_amount';
        }
        if ($mismatch) {
            return new self(Action::None, 'mismatch', $mismatch);
        }

        if ($payment->status === 'waiting') {
            return new self(Action::None);
        }

        // Turmite repeats a failed IPN for two days, so an old status can arrive after a newer one.
        if (strcmp($payment->updatedAt, $seen) < 0) {
            return new self(Action::None, 'late');
        }

        $isPaid = $transaction === 'succeeded';

        return match ($payment->status) {
            'confirming', 'confirmed' => new self($isPaid ? Action::None : Action::Process),
            // A transaction in progress hides the "Pay" button of Paymenter, but the customer must send the rest.
            'partially_paid' => new self($transaction === 'processing' ? Action::Drop : Action::None, $isPaid ? '' : 'partial'),
            'finished' => match (true) {
                $isPaid => new self(Action::None, 'more'),
                $invoiceStatus === 'paid' => new self(Action::Succeed, 'double'),
                $invoiceStatus === 'cancelled' => new self(Action::Succeed, 'cancelled'),
                default => new self(Action::Succeed),
            },
            'expired', 'failed' => new self($transaction === 'processing' ? Action::Fail : Action::None),
            'refunded' => new self(match ($transaction) {
                'succeeded' => Action::Refund,
                'processing' => Action::Fail,
                default => Action::None,
            }),
            default => new self(Action::None),
        };
    }
}
