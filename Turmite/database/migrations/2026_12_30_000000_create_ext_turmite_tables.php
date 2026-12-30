<?php

use App\Models\Invoice;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ext_turmite_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(Invoice::class)->constrained()->cascadeOnDelete();
            $table->string('turmite_id', 20);
            $table->string('connection', 16);
            $table->decimal('amount', 17, 2);
            $table->string('url', 1024);
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['invoice_id', 'turmite_id']);
        });

        // Amounts and IDs of a payment are text: a coin can have 18 decimals, and an ID can be larger than an integer.
        Schema::create('ext_turmite_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(Invoice::class)->constrained()->cascadeOnDelete();
            $table->string('payment_id', 20);
            $table->string('turmite_invoice_id', 20);
            $table->string('status', 32);
            $table->string('actually_paid', 80);
            $table->string('pay_amount', 80);
            $table->string('pay_currency', 32);
            $table->string('network', 32);
            $table->string('payin_hash', 128);
            $table->string('payment_updated_at', 32);
            $table->string('note', 16);
            $table->string('mismatch', 64);
            $table->timestamps();
            $table->unique(['invoice_id', 'payment_id', 'status', 'actually_paid'], 'ext_turmite_payments_event_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_turmite_payments');
        Schema::dropIfExists('ext_turmite_invoices');
    }
};
