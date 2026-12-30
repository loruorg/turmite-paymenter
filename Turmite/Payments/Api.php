<?php

namespace Paymenter\Extensions\Gateways\Turmite\Payments;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;

/**
 * Client for the merchant API of a Turmite server.
 */
final class Api
{
    private const TIMEOUT = 20;

    private readonly string $url;

    public function __construct(string $url, #[\SensitiveParameter] private readonly string $apiKey)
    {
        $this->url = rtrim($url, '/');
    }

    /**
     * Changes when the server or the key changes. An invoice of another project is of no use here.
     */
    public function connection(): string
    {
        return substr(hash('sha256', $this->url . "\n" . $this->apiKey), 0, 16);
    }

    /**
     * POST /v1/invoice.
     *
     * @param  array<string, string>  $fields
     * @return array{id: string, url: string, expires_at: ?string}
     *
     * @throws ApiException when the request fails or the answer is not an invoice
     */
    public function createInvoice(array $fields): array
    {
        $invoice = $this->post('/v1/invoice', $fields);
        $id = $invoice['id'] ?? null;
        $url = $invoice['invoice_url'] ?? null;
        $expiresAt = $invoice['expiration_estimate_date'] ?? null;
        if ((!is_string($id) && !is_int($id)) || preg_match('/^\d{1,20}$/D', (string) $id) !== 1
            || !is_string($url) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
        ) {
            throw new ApiException('The answer has no invoice ID or invoice URL.');
        }

        return ['id' => (string) $id, 'url' => $url, 'expires_at' => is_string($expiresAt) && strtotime($expiresAt) !== false ? $expiresAt : null];
    }

    /**
     * @param  array<string, string>  $fields
     * @return array<string, mixed>
     */
    private function post(string $path, array $fields): array
    {
        try {
            // The debug log of Paymenter keeps the headers of each request that the Http facade sends, and it does not hide x-api-key.
            $response = (new Client)->post($this->url . $path, [
                RequestOptions::JSON => $fields,
                RequestOptions::HEADERS => ['x-api-key' => $this->apiKey, 'accept' => 'application/json', 'user-agent' => 'turmite-paymenter'],
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::TIMEOUT => self::TIMEOUT,
            ]);
            $body = (string) $response->getBody();
        } catch (GuzzleException $e) {
            throw new ApiException('No answer: ' . $e->getMessage());
        }

        $status = $response->getStatusCode();
        $data = json_decode($body, true, 64, JSON_BIGINT_AS_STRING);
        if ($status < 200 || $status > 299) {
            $message = is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : 'The answer is not from the Turmite API.';
            throw new ApiException($message, $status, is_array($data) && is_string($data['code'] ?? null) ? $data['code'] : '');
        }
        if (!is_array($data)) {
            throw new ApiException('The answer is not JSON.', $status);
        }

        return $data;
    }
}
