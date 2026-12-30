// End-to-end tests against a real Paymenter and a real Turmite server in demo mode.
//
//   node run.mjs [regular expression for the names]
//
// Start both first: turmite-testbed up, shop.sh up. The first test uploads dist/turmite.zip (build.sh) and makes the gateway, so
// it must run one time before the others. Use the same TESTBED_NAME, TESTBED_PORT, SHOP_NAME and SHOP_PORT for each command.
// Screenshots go to SCREENSHOTS (default: no screenshots).
import { execFileSync } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const filter = new RegExp(process.argv[2] ?? '');
const here = dirname(fileURLToPath(import.meta.url));
const name = process.env.SHOP_NAME ?? 'tm-paymenter';
const port = Number(process.env.SHOP_PORT ?? 18510);
const shop = `http://localhost:${port}`;
const shots = process.env.SCREENSHOTS;
if (shots) mkdirSync(shots, { recursive: true });

const run = (file, ...args) => execFileSync(file, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] }).trim();
const testbed = (...args) => run(join(here, 'turmite-testbed'), ...args);
const sql = (query) => run('docker', 'exec', `${name}-db`, 'mariadb', '-h127.0.0.1', `-P${port + 1}`, '-uroot', '-pshop', '-N', 'paymenter', '-e', query);
const artisan = (...args) => run(join(here, 'shop.sh'), 'artisan', ...args);
const env = Object.fromEntries(testbed('env').split('\n').map((line) => line.split(/=(.*)/s).slice(0, 2)));

const sleep = (ms) => new Promise((done) => setTimeout(done, ms));
const assert = (ok, message) => {
  if (!ok) throw new Error(message);
};
const equal = (got, want, what) => assert(String(got) === String(want), `${what}: want ${want}, got ${got}`);
async function until(read, want, what) {
  let got;
  for (let i = 0; i < 60; i++) {
    got = await read();
    if (String(got) === String(want)) return;
    await sleep(500);
  }
  equal(got, want, what);
}

const browser = await chromium.launch();
let page;
async function open(width = 1280, height = 1000) {
  const context = await browser.newContext({ viewport: { width, height }, locale: 'en-US', colorScheme: 'light' });
  await context.route((url) => url.hostname !== 'localhost', (route) => route.abort());
  page = await context.newPage();
  page.setDefaultTimeout(60000);
}
const shot = (file) => shots && page.screenshot({ path: join(shots, `${file}.png`), fullPage: true });

async function signIn(email) {
  await open(email.startsWith('admin') ? 1440 : 1280);
  await page.goto(`${shop}/login`);
  await page.waitForLoadState('networkidle');
  await page.locator('input[name=email]').fill(email);
  await page.locator('input[name=password]').fill('turmite-testbed-only');
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

const invoice = (id) => {
  const [status, currency] = sql(`select status,currency_code from invoices where id=${id}`).split('\t');
  return { status, currency };
};
const status = (id) => invoice(id).status;
const transactions = (id) => sql(`select group_concat(transaction_id,':',status,':',amount,':',refunded_amount order by id) from invoice_transactions where invoice_id=${id}`);
const notes = (id) => sql(`select group_concat(status,':',note order by id) from ext_turmite_payments where invoice_id=${id}`);
const turmiteInvoices = (id) => sql(`select group_concat(turmite_id order by id) from ext_turmite_invoices where invoice_id=${id}`);
const service = (id) => sql(`select s.status from services s join invoice_items i on i.reference_id=s.id and i.reference_type='App\\\\Models\\\\Service' where i.invoice_id=${id}`);

/** Buys a product in the shop and opens the payment window of the invoice. */
async function checkout(product = 'vps-s') {
  await signIn('ada@example.com');
  // A product without options goes into the cart at once. Paymenter takes 10 products in a minute, so wait and try again.
  for (let i = 0; i < 8 && !page.url().endsWith('/cart'); i++) {
    await page.goto(`${shop}/products/servers/${product}/checkout`);
    await page.waitForURL(`${shop}/cart`, { timeout: 10000 }).catch(() => {});
  }
  await page.waitForLoadState('networkidle');
  await page.getByRole('button', { name: /checkout/i }).click();
  await page.waitForURL(/\/invoices\/.*pay=/);
  await page.waitForLoadState('networkidle');
  return sql('select max(id) from invoices');
}
async function pay() {
  await page.getByRole('paragraph').filter({ hasText: /^Crypto$/ }).click();
  const button = page.getByRole('button', { name: /^Pay/ }).last();
  await button.and(page.locator(':enabled')).waitFor();
  await shot('checkout');
  await button.click();
}
/** Buys a product and goes to the Turmite invoice. */
async function order(product) {
  const id = await checkout(product);
  await pay();
  await page.waitForURL(`${env.TURMITE_URL}/i/**`);
  equal(status(id), 'pending', 'status of the new invoice');
  return { id, total: product === 'vps-l' ? 24 : 6.5, invoice: turmiteInvoices(id), url: page.url() };
}

const ipnUrl = `${shop}/extensions/turmite/ipn`;
function ipn(body, { secret = env.TURMITE_IPN_SECRET, time = Math.floor(Date.now() / 1000), headers } = {}) {
  const raw = typeof body === 'string' ? body : JSON.stringify(body);
  return fetch(ipnUrl, {
    method: 'POST',
    redirect: 'manual',
    body: raw,
    headers: headers ?? {
      'content-type': 'application/json',
      'x-turmite-timestamp': String(time),
      'x-turmite-signature': `v1=${createHmac('sha256', secret).update(`${time}.${raw}`).digest('hex')}`,
    },
  }).then(async (r) => {
    equal(JSON.parse(await r.text()).ok, r.status === 200, 'answer body');
    assert(!r.headers.get('set-cookie'), 'the answer has no session');
    return r.status;
  });
}
let nextPayment = Date.now() * 1000;
const payment = (o, state, change = {}) => ({
  payment_id: nextPayment++, payment_status: state, order_id: o.id, invoice_id: Number(o.invoice), price_amount: o.total, price_currency: 'usd',
  pay_amount: 0.001, actually_paid: 0.001, pay_currency: 'btc', network: 'btc', payin_hash: null, updated_at: new Date().toISOString(), ...change,
});
const setting = (key, value) =>
  artisan('tinker', `--execute=App\\Models\\Gateway::firstWhere('extension', 'Turmite')->settings()->where('key', '${key}')->first()->update(['value' => '${value}', 'encrypted' => true]);`);

const tests = {
  async 'upload and settings'() {
    await signIn('admin@example.com');
    await page.goto(`${shop}/admin/extensions/extension`);
    await page.waitForLoadState('networkidle');
    await page.getByText('Ready to Install / Upload').click();
    await page.getByRole('button', { name: 'Upload Extension' }).click();
    await page.locator('input[type=file]').setInputFiles(join(here, '../../dist/turmite.zip'));
    await page.getByText('Upload complete', { exact: true }).waitFor();
    await page.getByRole('dialog').getByRole('button', { name: 'Submit' }).click();
    await page.getByText('Extension uploaded successfully').waitFor();

    await page.goto(`${shop}/admin/gateways/create`);
    await page.waitForLoadState('networkidle');
    await page.getByLabel('Name', { exact: false }).first().fill('Crypto');
    await page.locator('.fi-select-input, [wire\\:key*="extension"] button').first().click();
    await page.getByRole('option', { name: 'Turmite' }).click();
    const url = page.getByLabel('Turmite URL');
    await url.waitFor();
    await url.fill('ftp://nope');
    await page.getByLabel('API key').fill(env.TURMITE_API_KEY);
    await page.getByLabel('IPN secret').fill(env.TURMITE_IPN_SECRET);
    await page.getByRole('button', { name: 'Create', exact: true }).click();
    await page.getByText('must be a valid URL').waitFor();
    await url.fill(`${env.TURMITE_URL}/`);
    await shot('settings');
    await page.getByRole('button', { name: 'Create', exact: true }).click();
    await page.waitForURL(/gateways\/\d+\/edit/);
    const settings = sql("select value from settings where `key` in ('url','api_key','ipn_secret') and settingable_type='App\\\\Models\\\\Gateway'").split('\n');
    equal(settings.length, 3, 'saved settings');
    assert(settings.every((value) => !value.includes('tm_') && !value.includes('localhost') && !value.includes(env.TURMITE_IPN_SECRET)), 'the settings are encrypted');
    for (const label of ['API key', 'IPN secret']) equal(await page.getByLabel(label).getAttribute('type'), 'password', label);
    equal(sql(`select count(*) from audits where concat(new_values, old_values) like '%${env.TURMITE_API_KEY.replaceAll('_', '\\_')}%'`), 0, 'audit entries with the key');
  },

  async 'paid, and the same IPN again'() {
    const o = await order();
    const paid = JSON.parse(testbed('pay', o.id));
    await until(() => status(o.id), 'paid', 'status');
    equal(transactions(o.id), `${paid.payment_id}:succeeded:6.50:0.00`, 'transactions');
    equal(service(o.id), 'active', 'service');
    await page.goto(`${shop}/invoices/${o.id}?checkPayment=true`);
    await page.getByText('Paid', { exact: true }).first().waitFor();
    await shot('paid');
    const before = notes(o.id);
    equal(await ipn(payment(o, 'finished', { payment_id: Number(paid.payment_id), actually_paid: paid.actually_paid, updated_at: paid.updated_at })), 200, 'repeat');
    equal(notes(o.id), before, 'events after the repeat');
    equal(transactions(o.id), `${paid.payment_id}:succeeded:6.50:0.00`, 'transactions after the repeat');
  },

  async 'the page waits for the payment'() {
    const o = await order();
    await page.goto(`${shop}/invoices/${o.id}?checkPayment=true`);
    await page.getByText('processing', { exact: false }).first().waitFor();
    equal(status(o.id), 'pending', 'status after the success page');
    await shot('waiting');
    equal(await ipn(payment(o, 'finished')), 200, 'payment');
    await page.getByText('Paid', { exact: true }).first().waitFor();
  },

  async 'confirming, then paid'() {
    const o = await order();
    const body = payment(o, 'confirming');
    equal(await ipn(body), 200, 'confirming');
    equal(await ipn({ ...body, updated_at: new Date().toISOString() }), 200, 'one more confirmation');
    equal(transactions(o.id), `${body.payment_id}:processing:6.50:0.00`, 'transactions');
    equal(status(o.id), 'pending', 'status');
    await page.goto(`${shop}/invoices/${o.id}`);
    equal(await page.getByRole('button', { name: /^Pay/ }).count(), 0, 'pay buttons while the payment is in progress');
    equal(await ipn({ ...body, payment_status: 'finished', updated_at: new Date().toISOString() }), 200, 'finished');
    equal(transactions(o.id), `${body.payment_id}:succeeded:6.50:0.00`, 'transactions');
    equal(status(o.id), 'paid', 'status');
    equal(await ipn({ ...body, payment_status: 'confirmed', updated_at: '2020-01-01T00:00:00.000Z' }), 200, 'an old update');
    equal(transactions(o.id), `${body.payment_id}:succeeded:6.50:0.00`, 'transactions after an old update');
  },

  async 'two IPNs at the same moment'() {
    const o = await order();
    const body = payment(o, 'finished');
    equal(await Promise.all([1, 2, 3, 4].map(() => ipn(body))), '200,200,200,200', 'answers');
    equal(transactions(o.id), `${body.payment_id}:succeeded:6.50:0.00`, 'transactions');
    const second = payment(o, 'finished');
    equal(await ipn(second), 200, 'a second payment');
    equal(transactions(o.id), `${body.payment_id}:succeeded:6.50:0.00,${second.payment_id}:succeeded:6.50:0.00`, 'both payments are recorded');
    assert(notes(o.id).endsWith('finished:double'), 'the second payment has a note');
  },

  async 'half paid, then the rest'() {
    const o = await order('vps-l');
    testbed('pay', o.id, 'btc', '0.5');
    await until(() => notes(o.id).split(',').includes('partially_paid:partial'), true, 'note after half');
    equal(status(o.id), 'pending', 'status after half');
    equal(transactions(o.id), 'NULL', 'transactions after half');
    // The Turmite invoice is no longer open, but its payment has money. An old update arrives last.
    const half = JSON.parse(testbed('status', o.id)).at(-1);
    const old = { payment_id: Number(half.payment_id), actually_paid: 0.00000001, updated_at: '2020-01-01T00:00:00.000Z' };
    equal(await ipn(payment(o, 'waiting', old)), 200, 'an old update');
    sql(`update ext_turmite_invoices set expires_at='2020-01-01' where invoice_id=${o.id}`);
    await page.goto(`${shop}/invoices/${o.id}?pay=true`);
    await page.waitForLoadState('networkidle');
    await pay();
    await page.waitForURL(`${env.TURMITE_URL}/**`);
    equal(turmiteInvoices(o.id), o.invoice, 'the customer returns to the same Turmite invoice');
    testbed('pay', o.id, 'btc', '0.5');
    await until(() => status(o.id), 'paid', 'status after the rest');
  },

  async 'refunded'() {
    const o = await order();
    const paid = JSON.parse(testbed('pay', o.id));
    await until(() => status(o.id), 'paid', 'status');
    testbed('action', o.id, 'refunded');
    await until(() => transactions(o.id), `${paid.payment_id}:succeeded:6.50:6.50`, 'transactions after the refund');
    equal(sql(`select concat(type,amount) from adjustment_notes where invoice_id=${o.id}`), 'credit-6.50', 'credit note');
  },

  async 'expired, then a late payment'() {
    const o = await order();
    const old = payment(o, 'waiting', { actually_paid: 0 });
    equal(await ipn(old), 200, 'waiting');
    equal(await ipn({ ...old, payment_status: 'expired', updated_at: new Date().toISOString() }), 200, 'expired');
    equal(status(o.id), 'pending', 'the customer can still pay');
    equal(transactions(o.id), 'NULL', 'transactions');
    equal(await ipn({ ...old, payment_status: 'finished', actually_paid: 0.001, updated_at: new Date().toISOString() }), 200, 'late payment');
    equal(status(o.id), 'paid', 'status after the late payment');
  },

  async 'a deposit that disappears'() {
    const o = await order();
    const body = payment(o, 'confirming');
    equal(await ipn(body), 200, 'confirming');
    equal(await ipn({ ...body, payment_status: 'expired', actually_paid: 0, updated_at: new Date().toISOString() }), 200, 'expired');
    equal(transactions(o.id), `${body.payment_id}:failed:6.50:0.00`, 'transactions');
    equal(status(o.id), 'pending', 'status');
  },

  async 'a payment for a cancelled invoice'() {
    const o = await order();
    artisan('tinker', `--execute=App\\Models\\Invoice::find(${o.id})->update(['status' => 'cancelled']);`);
    const body = payment(o, 'finished');
    equal(await ipn(body), 200, 'answer');
    equal(status(o.id), 'cancelled', 'status');
    equal(transactions(o.id), `${body.payment_id}:succeeded:6.50:0.00`, 'the money is recorded');
    equal(notes(o.id), 'finished:cancelled', 'note');
  },

  async 'a part paid with credit'() {
    const id = await checkout('vps-l');
    artisan('tinker', `--execute=App\\Helpers\\ExtensionHelper::addPayment(${id}, null, 10, isCreditTransaction: true);`);
    await page.reload();
    await page.waitForLoadState('networkidle');
    await pay();
    await page.waitForURL(`${env.TURMITE_URL}/i/**`);
    equal(sql(`select amount from ext_turmite_invoices where invoice_id=${id}`), '14.00', 'price of the Turmite invoice');
    testbed('pay', id);
    await until(() => status(id), 'paid', 'status');
  },

  async 'the invoice became more expensive'() {
    const o = await order();
    sql(`update invoice_items set price=9 where invoice_id=${o.id}`);
    equal(await ipn(payment(o, 'finished')), 200, 'answer');
    equal(status(o.id), 'pending', 'the invoice is not paid in full');
    await page.goto(`${shop}/invoices/${o.id}?pay=true`);
    await page.waitForLoadState('networkidle');
    await pay();
    await page.waitForURL(`${env.TURMITE_URL}/i/**`);
    equal(sql(`select group_concat(amount order by id) from ext_turmite_invoices where invoice_id=${o.id}`), '6.50,2.50', 'the second Turmite invoice has the rest');
  },

  async 'pay button two times'() {
    const o = await order();
    await page.goto(`${shop}/invoices/${o.id}?pay=true`);
    await page.waitForLoadState('networkidle');
    await pay();
    await page.waitForURL(`${env.TURMITE_URL}/i/**`);
    equal(page.url(), o.url, 'Turmite invoice of the second click');
    equal(turmiteInvoices(o.id), o.invoice, 'Turmite invoices');
  },

  async 'refused IPNs'() {
    const o = await order();
    const body = payment(o, 'finished');
    equal(await ipn(body, { secret: 'wrong' }), 401, 'wrong signature');
    equal(await ipn(body, { headers: { 'content-type': 'application/json' } }), 401, 'no signature');
    equal(await ipn(body, { time: Math.floor(Date.now() / 1000) - 301 }), 401, 'old timestamp');
    equal(await ipn('nope'), 400, 'not JSON');
    equal(await ipn({ message: 'Test event from Turmite.' }), 200, 'test event');
    equal(await ipn({ ...body, order_id: '99999999' }), 404, 'unknown invoice');
    equal(await ipn({ ...body, order_id: 'x' }), 404, 'invoice ID that is not a number');
    equal(status(o.id), 'pending', 'status');
    equal(transactions(o.id), 'NULL', 'transactions');
  },

  async 'wrong amount, currency and invoice'() {
    for (const [change, field] of [[{ price_amount: 1 }, 'price_amount'], [{ price_currency: 'xau' }, 'price_currency'], [{ invoice_id: 1 }, 'invoice_id']]) {
      const o = await order();
      equal(await ipn(payment(o, 'finished', change)), 200, field);
      equal(status(o.id), 'pending', `status with a wrong ${field}`);
      equal(sql(`select mismatch from ext_turmite_payments where invoice_id=${o.id}`), field, 'note');
      equal(transactions(o.id), 'NULL', 'transactions');
    }
  },

  async 'payments in the admin area'() {
    await signIn('admin@example.com');
    await page.goto(`${shop}/admin/invoice/turmite-payments`);
    await page.getByText('Does not agree with the invoice').first().waitFor();
    await shot('payments');
    const last = sql('select max(invoice_id) from invoice_transactions where amount=24 and refunded_amount=0');
    await page.goto(`${shop}/admin/invoice/invoices/${last}/edit`);
    // Paymenter loads the transactions when they come into view.
    await page.mouse.wheel(0, 3000);
    await page.getByText(sql(`select transaction_id from invoice_transactions where invoice_id=${last}`)).waitFor();
    await shot('invoice');
  },

  async 'Turmite refuses the invoice'() {
    setting('api_key', 'tm_wrong');
    try {
      await checkout();
      await pay();
      await page.getByText('The crypto payment could not start.').waitFor();
      await shot('error');
      const log = run('docker', 'exec', name, 'sh', '-c', 'cat storage/logs/*.log | grep "Turmite made no invoice" | tail -1');
      assert(log.includes('HTTP 401') && !log.includes('tm_wrong'), `the log has the reason and no key: ${log}`);
    } finally {
      setting('api_key', env.TURMITE_API_KEY);
    }
  },

  async 'not configured'() {
    setting('url', '');
    try {
      await checkout();
      equal(await page.getByRole('paragraph').filter({ hasText: /^Crypto$/ }).count(), 0, 'payment methods');
    } finally {
      setting('url', env.TURMITE_URL);
    }
  },
};

let failed = 0;
for (const [title, test] of Object.entries(tests)) {
  if (!filter.test(title)) continue;
  const start = Date.now();
  try {
    await test();
    console.log(`ok    ${title} (${((Date.now() - start) / 1000).toFixed(1)} s)`);
  } catch (e) {
    failed++;
    console.log(`FAIL  ${title}: ${e.message}\n      at ${page?.url()}`);
    await Promise.resolve(shot(`failed-${title.replace(/\W+/g, '-')}`)).catch(() => {});
  }
  await page?.context().close();
  page = undefined;
}
await browser.close();
process.exit(failed ? 1 : 0);
