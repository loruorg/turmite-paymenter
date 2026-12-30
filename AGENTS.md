# Turmite for Paymenter

Gateway extension for Paymenter 1.6 and later. It sends the customer to an invoice of a Turmite server and records the payment when a
signed IPN arrives. `Turmite/` is the extension as it goes into the zip.

- `Turmite/Turmite.php` is the class that Paymenter loads: settings, `pay()` and the IPN route handler. Keep it a plain `class` in the root of
  the folder, because the upload form of Paymenter finds the extension with a regular expression.
- `Turmite/Payments/Decision.php` decides what an IPN changes. It has no side effects, so `tests/unit.php` covers it.
- `Turmite/Payments/InvoiceUpdater.php` applies the decision in one database transaction, with a lock on the invoice.
- A payment pays the amount that was open when its Turmite invoice was made. Paymenter decides from the transactions if the invoice is paid.
- `Turmite/Payments/Api.php` uses Guzzle, because Paymenter saves the headers of the `Http` facade in its debug log.
- Paymenter calls no install method when the folder is copied by hand, so `enabled()` also runs the migrations.

## Test

- `php tests/unit.php`
- `tests/lint.sh DIR`, where DIR has a Paymenter checkout with its dev packages (`composer install --no-scripts`)
- End to end, on a Linux host with Docker and Node:

  ```sh
  ./build.sh
  cd tests/e2e
  npm install && npx playwright install chromium
  ./turmite-testbed up
  ./shop.sh up
  node run.mjs
  ./shop.sh down && ./turmite-testbed down
  ```

  After a change in `Turmite/`, run `./shop.sh deploy` and `node run.mjs '^(?!upload)'`.

## Release

1. Set the version in `Turmite/Turmite.php`. A change of the tables needs a new migration.
2. Push to `main` and wait for CI.
3. `git tag v1.2.3 && git push origin v1.2.3`. The release workflow attaches `turmite.zip` to the GitHub release.
