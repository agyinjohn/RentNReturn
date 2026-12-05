// Real-browser check of the header menu: compact hamburger menu on phones, full menu on desktop, and still usable
// with JavaScript turned off. Usage: node mobile_nav.js <appUrl>
const path = require('path');
const { execSync } = require('child_process');
const { chromium } = require(path.join(execSync('npm root -g').toString().trim(), 'playwright'));
const appUrl = process.argv[2];
const [adminEmail, adminPassword] = [process.argv[3], process.argv[4]];

(async () => {
  const browser = await chromium.launch();
  const out = {};
  try {
    const visible = (page, sel) => page.isVisible(sel);
    // Phone
    let page = await browser.newPage({ viewport: { width: 390, height: 800 } });
    await page.goto(appUrl + '/');
    out.phone = { toggleVisible: await visible(page, '.nav-toggle'), menuVisibleBefore: await visible(page, '#site-nav a[href="/listings"]') };
    await page.click('.nav-toggle');
    out.phone.expanded = await page.getAttribute('.nav-toggle', 'aria-expanded');
    out.phone.menuVisibleAfter = await visible(page, '#site-nav a[href="/listings"]');
    out.phone.headerHeight = (await page.$eval('.site-header', (e) => e.getBoundingClientRect().height));
    await page.keyboard.press('Escape');
    out.phone.closedByEscape = !(await visible(page, '#site-nav a[href="/listings"]'));
    await page.close();
    // Desktop
    page = await browser.newPage({ viewport: { width: 1280, height: 800 } });
    await page.goto(appUrl + '/');
    out.desktop = { toggleVisible: await visible(page, '.nav-toggle'), menuVisible: await visible(page, '#site-nav a[href="/listings"]') };
    await page.close();
    // Signed-in admin (the longest menu): one header row at every desktop/tablet width, hamburger below that.
    if (adminEmail) {
      const actx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
      page = await actx.newPage();
      await page.goto(appUrl + '/login');
      await page.fill('input[name=email]', adminEmail);
      await page.fill('input[name=password]', adminPassword);
      await Promise.all([page.waitForNavigation(), page.click('form[action="/login"] button[type=submit]')]);
      out.admin = {};
      for (const w of [1440, 1280, 1100, 1024, 901, 768]) {
        await page.setViewportSize({ width: w, height: 800 });
        await page.goto(appUrl + '/');
        out.admin[w] = {
          headerHeight: await page.$eval('.site-header', (e) => e.getBoundingClientRect().height),
          toggleVisible: await visible(page, '.nav-toggle'),
          adminLinkVisible: await visible(page, '#site-nav a[href="/admin"]'),
        };
      }
      await actx.close();
    }
    // Phone, JavaScript off: the full menu must still be reachable.
    const ctx = await browser.newContext({ viewport: { width: 390, height: 800 }, javaScriptEnabled: false });
    page = await ctx.newPage();
    await page.goto(appUrl + '/');
    out.noJs = { menuVisible: await visible(page, '#site-nav a[href="/listings"]') };
    await ctx.close();
    console.log(JSON.stringify(out));
  } finally {
    await browser.close();
  }
})().catch((e) => { console.error(e); process.exit(1); });
