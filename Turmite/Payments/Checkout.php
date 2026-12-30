<?php

namespace Paymenter\Extensions\Gateways\Turmite\Payments;

use App\Models\Invoice;
use Illuminate\Support\Carbon;
use Paymenter\Extensions\Gateways\Turmite\Models\TurmiteInvoice;

/**
 * Finds or makes the Turmite invoice of a Paymenter invoice.
 */
final class Checkout
{
    public function __construct(private readonly Api $api) {}

    /**
     * @param  string  $amount  amount to pay as a decimal string
     * @return string the page where the customer pays
     *
     * @throws ApiException
     */
    public function open(Invoice $invoice, string $amount): string
    {
        // The customer can come back to pay the rest, or can click "Pay" again. A second Turmite invoice could take the money two times.
        $last = TurmiteInvoice::where('invoice_id', $invoice->id)->latest('id')->first();
        if ($last !== null && $last->connection === $this->api->connection() && (float) $last->amount === (float) $amount && $last->takesMoney()) {
            return $last->url;
        }

        $created = $this->api->createInvoice([
            'price_amount' => $amount,
            'price_currency' => strtolower($invoice->currency_code),
            'order_id' => (string) $invoice->id,
            'order_description' => __('turmite::checkout.invoice', ['number' => $invoice->number ?: $invoice->id]),
            'ipn_callback_url' => route('extensions.gateways.turmite.ipn'),
            // With this parameter, the page of the invoice waits for the payment and shows that it is not confirmed yet.
            'success_url' => route('invoices.show', ['invoice' => $invoice, 'checkPayment' => 'true']),
            'cancel_url' => route('invoices.show', $invoice),
        ]);
        TurmiteInvoice::create([
            'invoice_id' => $invoice->id,
            'turmite_id' => $created['id'],
            'connection' => $this->api->connection(),
            'amount' => $amount,
            'url' => $created['url'],
            'expires_at' => $created['expires_at'] === null ? null : Carbon::parse($created['expires_at']),
        ]);

        return $created['url'];
    }
}
