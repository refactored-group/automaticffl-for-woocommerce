/** Run the shipped CSS against WooCommerce Blocks field layouts in a local browser. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const addressControl = (field, type) => type === 'text'
  ? `<div><input id="shipping-${field}" type="text"></div>`
  : `<div><div><div><select id="shipping-${field}"><option>US</option></select></div></div></div>`;

(async () => {
  const browser = await chromium.launch(fs.existsSync(chromium.executablePath()) ? {} : { channel: 'chrome' });
  try {
    const page = await browser.newPage({ offline: true });
    await page.addStyleTag({ path: path.resolve(__dirname, '../../assets/css/main.css') });
    for (const state of ['text', 'select']) {
      for (const country of ['select', 'text']) {
        for (const saved of [false, true]) {
          const fields = `<fieldset id="shipping-fields">
            <div id="shipping" class="wc-block-components-address-form">
              ${addressControl('country', country)}
              <div><input id="shipping-first_name" name="shipping_first_name" value="${saved ? 'Alex' : ''}"></div>
              <div><input id="shipping-last_name" name="shipping_last_name" value="${saved ? 'Shopper' : ''}"></div>
              <div><input id="shipping-address_1" name="shipping_address_1"></div>
              <input class="wc-block-components-address-form__address_2-hidden-input" id="shipping-address_2" ${saved ? 'name="shipping_address_2"' : ''}>
              ${addressControl('state', state)}
            </div>
            <button>Find a Dealer</button>
          </fieldset>
          <fieldset id="billing-fields"><div><input id="billing-first_name"></div><div><input id="billing-last_name"></div></fieldset>`;
          await page.evaluate(html => { document.body.innerHTML = html; }, fields);
          for (const managed of [false, true, false]) {
            const context = JSON.stringify({ state, country, saved, managed });
            await page.evaluate(enabled => {
              document.body.classList.add('automaticffl-ffl-required');
              document.body.classList.toggle('automaticffl-managed-recipient', enabled);
            }, managed);
            for (const name of ['first_name', 'last_name']) {
              const input = page.locator('#shipping-' + name);
              assert.equal(await input.isVisible(), !managed, context + ' ' + name);
              if (!managed) {
                assert.ok(await input.isEditable(), context);
                assert.equal(await input.evaluate(el => getComputedStyle(el).pointerEvents), 'auto', context);
              }
              assert.ok(await page.locator('#billing-' + name).isVisible(), context);
            }
            for (const field of ['address_1', 'address_2', 'state', 'country']) {
              assert.equal(await page.locator('#shipping-' + field).isVisible(), false, context + ' ' + field);
            }
            assert.ok(await page.locator('button').isVisible(), context);
          }
        }
      }
    }
    console.log('PASS Blocks shipping names across 24 layout, customer and recipient states');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
