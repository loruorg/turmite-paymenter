<?php

namespace Paymenter\Extensions\Gateways\Turmite;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Gateways\Turmite\Payments\Api;
use Paymenter\Extensions\Gateways\Turmite\Payments\ApiException;
use Paymenter\Extensions\Gateways\Turmite\Payments\Checkout;
use Paymenter\Extensions\Gateways\Turmite\Payments\InvoiceUpdater;
use Paymenter\Extensions\Gateways\Turmite\Payments\Payment;
use Paymenter\Extensions\Gateways\Turmite\Payments\Signature;
use Throwable;

#[ExtensionMeta(
    name: 'Turmite',
    description: 'Accept Bitcoin, Monero, USDT, USDC and other coins through your own Turmite server.',
    version: '1.0.0',
    author: 'Turmite',
    url: 'https://turmite.com/docs/paymenter/',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNiAyNiI+PHBhdGggZD0iTTAgMGgyNnYyNkgweiIvPjxwYXRoIGZpbGw9IiNmZmYiIGQ9Ik02IDZoNHY0SDZ6TTExIDZoNHY0aC00ek0xNiA2aDR2NGgtNHpNMTEgMTFoNHY0aC00ek0xMSAxNmg0djJhMiAyIDAgMCAxLTQgMHoiLz48L3N2Zz4=',
)]
class Turmite extends Gateway
{
    private const MIGRATIONS = 'extensions/Gateways/Turmite/database/migrations';

    public function boot()
    {
        self::loadTexts();
        require __DIR__ . '/routes.php';
    }

    public function installed()
    {
        ExtensionHelper::runMigrations(self::MIGRATIONS);
    }

    /**
     * A copied folder has no install step, so the tables are also made when the gateway is created.
     */
    public function enabled(): void
    {
        ExtensionHelper::runMigrations(self::MIGRATIONS);
    }

    public function upgraded($oldVersion = null)
    {
        ExtensionHelper::runMigrations(self::MIGRATIONS);
    }

    /**
     * @param  array  $values
     * @return array
     */
    public function getConfig($values = [])
    {
        // Paymenter boots a gateway only after it was created, but this form comes before that.
        self::loadTexts();

        return [
            [
                'name' => 'url',
                'label' => __('turmite::settings.url'),
                'type' => 'text',
                'placeholder' => 'https://pay.example.com',
                'description' => __('turmite::settings.url_help'),
                'required' => true,
                'encrypted' => true,
                'validation' => ['url:http,https'],
            ],
            [
                'name' => 'api_key',
                'label' => __('turmite::settings.api_key'),
                'type' => 'password',
                'description' => __('turmite::settings.api_key_help'),
                'required' => true,
                'encrypted' => true,
                'validation' => ['regex:/^\s*[\x21-\x7e]+\s*$/'],
            ],
            [
                'name' => 'ipn_secret',
                'label' => __('turmite::settings.ipn_secret'),
                'type' => 'password',
                'description' => __('turmite::settings.ipn_secret_help', ['url' => url('/extensions/turmite/ipn')]),
                'required' => true,
                'encrypted' => true,
            ],
        ];
    }

    /**
     * @param  float  $total
     * @param  string  $currency
     * @param  string  $type
     * @param  mixed  $items
     */
    public function canUseGateway($total, $currency, $type, $items = []): bool
    {
        return $total > 0 && $this->setting('url') !== '' && $this->setting('api_key') !== '' && $this->setting('ipn_secret') !== '';
    }

    /**
     * @param  float  $total
     * @return string the page where the customer pays
     *
     * @throws DisplayException
     */
    public function pay(Invoice $invoice, $total)
    {
        $checkout = new Checkout(new Api($this->setting('url'), $this->setting('api_key')));

        try {
            // A double click must not make two Turmite invoices.
            return Cache::lock('turmite-invoice-' . $invoice->id, 30)->block(25, fn () => $checkout->open($invoice, number_format($total, 2, '.', '')));
        } catch (ApiException $e) {
            Log::error(sprintf('Turmite made no invoice for invoice %d: %s (HTTP %d %s)', $invoice->id, $e->getMessage(), $e->getCode(), $e->errorCode));
        } catch (LockTimeoutException) {
            Log::error(sprintf('Turmite made no invoice for invoice %d: another request for it did not end.', $invoice->id));
        }

        throw new DisplayException(__('turmite::checkout.failed'));
    }

    /**
     * Receives the payment updates of the Turmite server.
     */
    public function ipn(Request $request): JsonResponse
    {
        $body = $request->getContent();
        $signatures = implode(',', $request->headers->all('x-turmite-signature'));
        if (!Signature::verify($body, (string) $request->headers->get('x-turmite-timestamp'), $signatures, $this->setting('ipn_secret'))) {
            Log::warning('Turmite: refused an IPN. The signature is missing or wrong, or the clock of a server is wrong.');

            return self::reply(401, 'bad signature');
        }
        if (!is_array(json_decode($body, true))) {
            return self::reply(400, 'bad json');
        }
        $payment = Payment::fromJson($body);
        if ($payment === null) {
            // A test event has no payment.
            return self::reply(200);
        }

        try {
            $found = (new InvoiceUpdater)->apply($payment);
        } catch (Throwable $e) {
            Log::error(sprintf('Turmite: the IPN for payment %s failed: %s', $payment->id, $e->getMessage()));

            return self::reply(500, 'internal error');
        }

        return $found ? self::reply(200) : self::reply(404, 'invoice not found');
    }

    private static function reply(int $status, string $error = ''): JsonResponse
    {
        return response()->json($error === '' ? ['ok' => true] : ['ok' => false, 'error' => $error], $status);
    }

    private static function loadTexts(): void
    {
        Lang::addNamespace('turmite', __DIR__ . '/resources/lang');
    }

    private function setting(string $key): string
    {
        return trim((string) $this->config($key));
    }
}
