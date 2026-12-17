import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';

const root = process.cwd();

function createMockElement(tagName) {
  const el = {
    tagName: tagName.toUpperCase(),
    className: '',
    style: {},
    children: [],
    _textContent: '',
    value: '',
    attributes: {},
    appendChild(child) {
      this.children.push(child);
      return child;
    },
    addEventListener() {},
    getAttribute(name) {
      return this.attributes[name] ?? null;
    },
  };
  Object.defineProperty(el, 'textContent', {
    get() {
      return this._textContent;
    },
    set(v) {
      this._textContent = String(v);
    },
  });
  Object.defineProperty(el, 'innerHTML', {
    get() {
      throw new Error('innerHTML should not be read');
    },
    set() {
      throw new Error('innerHTML must not be assigned (XSS risk)');
    },
  });
  return el;
}

test('script.js: appendMessage escapes HTML via textContent and random() hits index 3', () => {
  const chatEl = createMockElement('main');
  chatEl.scrollHeight = 250;
  const formEl = createMockElement('form');
  const inputEl = createMockElement('input');
  const initialTimeEl = createMockElement('div');
  const initialImgEl = createMockElement('div');

  const context = {
    console,
    Date,
    Math,
    setTimeout,
    document: {
      createElement: createMockElement,
      querySelector(sel) {
        if (sel === '.msger-inputarea') return formEl;
        if (sel === '.msger-input') return inputEl;
        if (sel === '.msger-chat') return chatEl;
        if (sel === '.msg-info-time') return initialTimeEl;
        if (sel === '.left-msg .msg-img') return initialImgEl;
        return null;
      },
    },
  };

  const code = fs.readFileSync(path.join(root, 'public/script.js'), 'utf8');
  vm.runInNewContext(code, context);

  assert.match(initialTimeEl.textContent, /^\d{2}:\d{2}$/);
  assert.ok(initialImgEl.style.backgroundImage.includes('data:image/svg+xml'));

  const xssPayload = '<img src=x onerror=alert(1)>';
  context.appendMessage('Attacker<b>', 'https://example.com/a.png', 'right', xssPayload);
  assert.equal(chatEl.children.length, 1);
  const msgEl = chatEl.children[0];
  const bubbleEl = msgEl.children[1];
  const infoEl = bubbleEl.children[0];
  const textEl = bubbleEl.children[1];
  assert.equal(infoEl.children[0].textContent, 'Attacker<b>');
  assert.equal(textEl.textContent, xssPayload);

  const seen = new Set();
  for (let i = 0; i < 200; i++) {
    seen.add(context.random(0, 3));
  }
  assert.deepEqual([...seen].sort(), [0, 1, 2, 3]);
});

test('telemetry.js: sends X-Geloc-Token, calls /geoip.php, and formats geolocation + errors', async () => {
  const posted = [];
  const tokenMeta = createMockElement('meta');
  tokenMeta.attributes.content = 'deadbeef1234';

  let geoCallback = null;
  let errCallback = null;

  const context = {
    console,
    Date,
    String,
    window: {},
    screen: { width: 1920, height: 1080 },
    navigator: {
      userAgent: 'TestBrowser/1.0',
      userAgentData: { platform: 'Linux' },
      cookieEnabled: true,
      language: 'en-US',
      deviceMemory: 8,
      hardwareConcurrency: 4,
      geolocation: {
        getCurrentPosition(ok, err) {
          geoCallback = ok;
          errCallback = err;
        },
      },
    },
    document: {
      referrer: 'https://ref.example/',
      querySelector(sel) {
        if (sel === 'meta[name="geloc-token"]') return tokenMeta;
        return null;
      },
    },
    fetch: async (url, opts = {}) => {
      if (url === '/geoip.php') {
        return {
          json: async () => ({
            status: 'success',
            ip: '203.0.113.42',
            continent: 'North America',
            continentCode: 'NA',
            country: 'United States',
            countryCode: 'US',
            region: 'CA',
            regionName: 'California',
            city: 'San Francisco',
            zip: '94105',
            timezone: 'America/Los_Angeles',
            offset: '-28800',
            currency: 'USD',
            as: 'AS15169',
            isp: 'Example ISP',
            lat: '37.7749',
            lon: '-122.4194',
          }),
        };
      }
      posted.push({ url, opts });
      return { json: async () => ({ ok: true }) };
    },
  };
  context.window = context;

  const code = fs.readFileSync(path.join(root, 'public/telemetry.js'), 'utf8');
  vm.runInNewContext(code, context);
  await new Promise((r) => setTimeout(r, 20));

  assert.ok(posted.length >= 3, 'Expected device info, IP, and GeoIP posts');
  assert.equal(posted[0].opts.headers['X-Geloc-Token'], 'deadbeef1234');
  const geoPost = JSON.parse(posted[2].opts.body);
  assert.ok(geoPost.includes('ContinentCode: NA'));
  assert.ok(geoPost.includes('CountryCode: US'));
  assert.ok(geoPost.includes('Timezone: America/Los_Angeles'));
  assert.ok(!geoPost.includes('undefined'));

  context.window.gpsLocation();
  geoCallback({ coords: { latitude: 12.34, longitude: 56.78 } });
  errCallback({ code: 1, PERMISSION_DENIED: 1, POSITION_UNAVAILABLE: 2, TIMEOUT: 3, UNKNOWN_ERROR: 0 });
  errCallback({ code: 2, PERMISSION_DENIED: 1, POSITION_UNAVAILABLE: 2, TIMEOUT: 3, UNKNOWN_ERROR: 0 });
  await new Promise((r) => setTimeout(r, 10));

  const bodies = posted.map((p) => JSON.parse(p.opts.body)).join('\n');
  assert.ok(bodies.includes('12.34,56.78'));
  assert.ok(bodies.includes('Geolocation permission.'));
  assert.ok(bodies.includes('Location Unavailable.'));
});
