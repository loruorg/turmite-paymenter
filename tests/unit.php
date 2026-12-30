<?php

/**
 * Unit tests without a framework and without Paymenter. Run: php tests/unit.php
 * The signatures in fixtures/ come from the signing code of the Turmite server.
 */
declare(strict_types=1);

use Paymenter\Extensions\Gateways\Turmite\Payments\Decision;
use Paymenter\Extensions\Gateways\Turmite\Payments\Payment;
use Paymenter\Extensions\Gateways\Turmite\Payments\Signature;

foreach (['Signature', 'Payment', 'Action', 'Decision'] as $class) {
    require __DIR__ . '/../Turmite/Payments/' . $class . '.php';
}

$failures = 0;
// Some servers set a precision that changes the text of a float.
ini_set('serialize_precision', '17');

function check(string $name, mixed $want, mixed $got): void
{
    global $failures;
    if ($want === $got) {
        echo "ok    $name\n";

        return;
    }
    $failures++;
    echo "FAIL  $name: want " . json_encode($want) . ', got ' . json_encode($got) . "\n";
}

foreach (json_decode((string) file_get_contents(__DIR__ . '/fixtures/signatures.json'), true, 512, JSON_THROW_ON_ERROR) as $case) {
    ['name' => $name, 'body' => $body, 'secret' => $secret, 'signature_v1' => $signature] = $case;
    $time = (int) $case['timestamp'];
    $zero = 'v1=' . str_repeat('0', 64);
    $verify = static fn (string $body, int $timestamp, string $header, string $secret, int $now): bool => Signature::verify($body, (string) $timestamp, $header, $secret, $now);
    check("$name: signature", true, $verify($body, $time, $signature, $secret, $time));
    check("$name: 300 s late", true, $verify($body, $time, $signature, $secret, $time + 300));
    check("$name: 301 s late", false, $verify($body, $time, $signature, $secret, $time + 301));
    check("$name: 301 s early", false, $verify($body, $time, $signature, $secret, $time - 301));
    check("$name: second of two values", true, $verify($body, $time, "$zero, $signature", $secret, $time));
    check("$name: wrong signature", false, $verify($body, $time, $zero, $secret, $time));
    check("$name: no signature", false, $verify($body, $time, '', $secret, $time));
    check("$name: other timestamp", false, $verify($body, $time + 1, $signature, $secret, $time));
    check("$name: other secret", false, $verify($body, $time, $signature, $secret . 'x', $time));
    check("$name: empty secret", false, $verify($body, $time, $signature, '', $time));
    check("$name: other bytes", false, $verify($case['body_pretty'], $time, $signature, $secret, $time));
}
check('signature: timestamp is not a number', false, Signature::verify('{}', "1\n", 'v1=', 's', 1));

$payment = Payment::fromJson('{"payment_id":99999999999999999999,"payment_status":"finished","order_id":"42","invoice_id":4522625843,"price_amount":100.0,"price_currency":"usd","pay_amount":1.5e-7,"actually_paid":0.00123,"payin_hash":null}');
check('payment: ID larger than 64 bits', '99999999999999999999', $payment?->id);
check('payment: invoice ID', '4522625843', $payment?->invoiceId);
check('payment: whole number', '100', $payment?->priceAmount);
check('payment: exponent', '0.00000015', $payment?->payAmount);
check('payment: decimal', '0.00123', $payment?->actuallyPaid);
foreach (['25' => '25', '100.0' => '100', '0.00041235' => '0.00041235', '0.000001' => '0.000001', '1.50e-7' => '0.00000015', '1e+21' => '1000000000000000000000', '1.25E1' => '12.5', '0.012345678901234567' => '0.012345678901234567', '0' => '0', '-1' => ''] as $json => $want) {
    check("payment: amount $json", $want, Payment::fromJson('{"note":"\\"1.0, 2","payment_id":1,"payment_status":"waiting","pay_amount":' . $json . '}')?->payAmount);
}
check('payment: order ID that looks like a number', '1e5', Payment::fromJson('{"payment_id":1,"payment_status":"waiting","order_id":"1e5"}')?->orderId);
check('payment: null field', '', $payment?->payinHash);
check('payment: string ID', '5', Payment::fromJson('{"payment_id":"5","payment_status":"waiting"}')?->id);
check('payment: test event', null, Payment::fromJson('{"message":"Test event from Turmite."}'));
check('payment: not JSON', null, Payment::fromJson('nope'));

/**
 * @param  array<string, mixed>  $payment  changes of the IPN
 * @param  array<string, mixed>  $invoice  changes of the invoice
 */
function decide(string $status, array $payment = [], array $invoice = []): string
{
    $object = Payment::fromJson((string) json_encode($payment + [
        'payment_id' => 200, 'payment_status' => $status, 'invoice_id' => 7, 'price_amount' => 49.9, 'price_currency' => 'eur',
        'updated_at' => '2026-10-23T12:00:05.000Z',
    ]));
    $invoice += ['amount' => '49.90', 'currency' => 'EUR', 'status' => 'pending', 'transaction' => null, 'seen' => ''];
    $decision = Decision::make($object, $invoice['amount'], $invoice['currency'], $invoice['status'], $invoice['transaction'], $invoice['seen']);

    return trim($decision->action->name . ' ' . $decision->note . ' ' . implode(',', $decision->mismatch));
}

$processing = ['transaction' => 'processing'];
$failed = ['transaction' => 'failed'];
$paid = ['transaction' => 'succeeded', 'status' => 'paid'];
$paidByOther = ['status' => 'paid'];
$cancelled = ['status' => 'cancelled'];
$ahead = ['seen' => '2026-10-23T12:00:06.000Z'];
$cases = [
    ['waiting', [], [], 'None'],
    ['waiting', [], $ahead, 'None'],
    ['waiting', ['price_amount' => 1], [], 'None mismatch price_amount'],
    ['some-new-status', [], [], 'None'],
    ['confirming', [], [], 'Process'],
    ['confirming', [], $failed, 'Process'],
    ['confirming', [], $ahead, 'None late'],
    ['confirming', [], $paid, 'None'],
    ['confirmed', [], $processing, 'Process'],
    ['partially_paid', [], [], 'None partial'],
    ['partially_paid', [], $processing, 'Drop partial'],
    ['partially_paid', [], $paid, 'None'],
    ['finished', [], [], 'Succeed'],
    ['finished', [], $processing, 'Succeed'],
    ['finished', [], $failed, 'Succeed'],
    ['finished', [], $paid, 'None more'],
    ['finished', [], $paidByOther, 'Succeed double'],
    ['finished', [], $cancelled, 'Succeed cancelled'],
    ['finished', [], $ahead, 'None late'],
    ['expired', [], [], 'None'],
    ['expired', [], $processing, 'Fail'],
    ['expired', [], $paid, 'None'],
    ['failed', [], $processing, 'Fail'],
    ['refunded', [], [], 'None'],
    ['refunded', [], $processing, 'Fail'],
    ['refunded', [], $paid, 'Refund'],
    ['refunded', [], $paidByOther, 'None'],
    ['finished', ['price_amount' => 49.89], [], 'None mismatch price_amount'],
    ['finished', ['price_amount' => 49.901], [], 'None mismatch price_amount'],
    ['finished', ['price_currency' => 'usd'], [], 'None mismatch price_currency'],
    ['finished', [], ['amount' => null], 'None mismatch invoice_id'],
    ['finished', ['price_amount' => 5000], ['amount' => '5000', 'currency' => 'JPY'], 'None mismatch price_currency'],
];
foreach ($cases as $i => [$status, $change, $invoice, $want]) {
    check("decision $i: $status", $want, decide($status, $change, $invoice));
}

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
