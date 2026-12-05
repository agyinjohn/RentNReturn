// Real-browser check (Chromium via Playwright): the "Pay", "Set up payouts" and "Verify identity" buttons must actually reach
// Stripe's hosted pages. Browsers apply the page's Content-Security-Policy (form-action) to the redirect after
// a form submit, which HTTP-level tests cannot see. We only check that the browser *requests* Stripe's page
// (a CSP block stops it before any request); whether Stripe itself loads does not matter here.
// Usage: node stripe_redirects.js <appUrl> <renterEmail> <ownerEmail> <password> <rentalId>
const path = require('path');
const { execSync } = require('child_process');
const { chromium } = require(path.join(execSync('npm root -g').toString().trim(), 'playwright'));

const [appUrl, renterEmail, ownerEmail, password, rentalId] = process.argv.slice(2);

async function check(browser, email, pagePath, buttonSelector, stripeHost) {
  const context = await browser.newContext();
  const page = await context.newPage();
  const csp = [];
  page.on('console', (m) => { if (/Content Security Policy/i.test(m.text())) csp.push(m.text()); });
  let reached = null;
  // Redirect hops are not interceptable with route(), but they do emit request events.
  page.on('request', (r) => { if (reached === null && new URL(r.url()).host === stripeHost) reached = r.url(); });
  await page.goto(appUrl + '/login');
  await page.fill('#email', email);
  await page.fill('#password', password);
  await Promise.all([page.waitForNavigation(), page.click('form[action="/login"] button')]);
  await page.goto(appUrl + pagePath);
  await page.click(buttonSelector);
  await page.waitForTimeout(1500);
  await context.close();
  return { reached, csp };
}

(async () => {
  // Never contact the real Stripe: its hosts resolve nowhere, so the browser's request to them is recorded and then
  // fails. (With internet access, Stripe answers our fake links with further redirects that are not ours to test.)
  const browser = await chromium.launch({ args: ['--host-resolver-rules=MAP *.stripe.com ~NOTFOUND, MAP stripe.com ~NOTFOUND'] });
  try {
    const pay = await check(browser, renterEmail, `/rentals/${rentalId}`, 'form[action$="/pay"] button', 'checkout.stripe.com');
    const onboard = await check(browser, ownerEmail, '/payouts', 'form[action="/payouts/onboard"] button', 'connect.stripe.com');
    const identity = await check(browser, ownerEmail, '/profile', 'form[action="/verify/identity"] button', 'verify.stripe.com');
    console.log(JSON.stringify({ pay, onboard, identity }));
  } finally {
    await browser.close();
  }
})().catch((e) => { console.error(e); process.exit(1); });
