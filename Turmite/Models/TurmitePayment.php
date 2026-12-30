<?php

namespace Paymenter\Extensions\Gateways\Turmite\Models;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One update of a Turmite payment, as the IPN had it.
 *
 * @property int $invoice_id ID of the Paymenter invoice
 * @property string $payment_id
 * @property string $turmite_invoice_id
 * @property string $status
 * @property string $actually_paid
 * @property string $pay_amount
 * @property string $pay_currency
 * @property string $network
 * @property string $payin_hash
 * @property string $payment_updated_at
 * @property string $note a key of `notes` in the language file, or empty
 * @property string $mismatch
 * @property ?Carbon $created_at
 */
class TurmitePayment extends Model
{
    protected $table = 'ext_turmite_payments';

    protected $guarded = [];

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function noteText(): string
    {
        return $this->note === '' ? '' : __('turmite::notes.' . $this->note, ['fields' => $this->mismatch]);
    }
}
