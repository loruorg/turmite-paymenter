<?php

namespace Paymenter\Extensions\Gateways\Turmite\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A Turmite invoice that was made for a Paymenter invoice.
 *
 * @property int $invoice_id ID of the Paymenter invoice
 * @property string $turmite_id
 * @property string $connection the server and key that made it, see Api::connection()
 * @property string $amount in the currency of the Paymenter invoice
 * @property string $url
 * @property ?Carbon $expires_at
 */
class TurmiteInvoice extends Model
{
    protected $table = 'ext_turmite_invoices';

    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:2',
        'expires_at' => 'datetime',
    ];

    /**
     * True while the customer can pay on the page of this invoice.
     */
    public function takesMoney(): bool
    {
        // IPNs can arrive in the wrong order, so the update time decides which status of a payment is the last one.
        $payments = TurmitePayment::where('invoice_id', $this->invoice_id)->where('turmite_invoice_id', $this->turmite_id)->orderBy('payment_updated_at')->get();
        if ($payments->whereIn('status', ['finished', 'refunded'])->isNotEmpty()) {
            return false;
        }
        // Turmite keeps an invoice open while a payment of it has funds.
        if ($payments->keyBy('payment_id')->whereIn('status', ['confirming', 'confirmed', 'partially_paid'])->isNotEmpty()) {
            return true;
        }

        return $this->expires_at !== null && $this->expires_at->isAfter(now()->addMinutes(5));
    }
}
