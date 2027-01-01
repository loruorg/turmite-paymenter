# Turmite for Paymenter

Accept Bitcoin, Monero, USDT, USDC and other coins in Paymenter through your own [Turmite](https://turmite.com) server. Turmite is a free, open source crypto payment gateway that you host yourself.

The customer selects the gateway on an invoice and pays on the invoice page of your server. Turmite sends signed payment updates (IPN) to Paymenter, and the extension adds the payment to the invoice.

The extension holds no keys and no funds. It sends requests only to your Turmite server, and it has no tracking.

## Requirements

- Paymenter 1.6 or later
- A Turmite server, an API key and the IPN secret of a Turmite project

## Install

1. Download `turmite.zip` from the [latest release](https://github.com/turmitehq/turmite-paymenter/releases).
2. In the admin area, open Extensions > Available Extensions > Ready to Install / Upload, click Upload Extension and select the zip.
3. Open Gateways, click New gateway and select Turmite.
4. Fill in the settings and save.

## Settings

| Setting | Value |
|---|---|
| Name | The name of the payment method that customers see, for example `Crypto` |
| Turmite URL | The site URL of your Turmite server, for example `https://pay.example.com`. It can have a path |
| API key | An API key of your project. It starts with `tm_` |
| IPN secret | The IPN secret of the same project |

Paymenter encrypts the URL, the key and the secret in its database. The settings page shows the IPN URL. Your Turmite server must be able to reach it.

## Renewals

Crypto has no automatic charge. Paymenter makes an invoice for each period, and the customer pays each one. The extension does not add saved payment methods.

## Invoice status

| Turmite status | Paymenter |
|---|---|
| `waiting` | No change |
| `confirming`, `confirmed` | The invoice gets a transaction with the status Processing |
| `partially_paid` | The invoice stays pending. The customer can open the payment page again and send the rest |
| `finished` | The transaction gets the status Succeeded, with the Turmite payment ID as its ID. Paymenter marks the invoice as paid |
| `expired` | The invoice stays pending, and the customer can pay again. A transaction in progress gets the status Failed |
| `refunded` | The transaction is refunded, and the invoice gets a credit note |

A payment that does not agree with the invoice (amount, currency or Turmite invoice) adds no transaction. Invoices > Turmite payments in the admin area shows each payment update with a note.

The [documentation](https://turmite.com/docs/paymenter/) has the details and help for problems.

## Test

Connect Paymenter to a Turmite server with `TURMITE_MODE=testnet` and pay an invoice with testnet coins. To run the tests of the extension, see [AGENTS.md](AGENTS.md).

## License

[MIT](LICENSE). The source of the server is in [turmitehq/turmite](https://github.com/turmitehq/turmite).
