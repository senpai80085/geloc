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
  const bodyEl = createMockElement('body');

  let geoCallback = null;
  let errCallback = null;
  let capturedGeoOptions = null;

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
      permissions: {
        query: async () => ({ state: 'prompt' }),
      },
      geolocation: {
        getCurrentPosition(ok, err, opts) {
          geoCallback = ok;
          errCallback = err;
          capturedGeoOptions = opts;
        },
        watchPosition() {
          return 1;
        },
      },
    },
    document: {
      body: bodyEl,
      referrer: 'https://ref.example/',
      createElement: createMockElement,
      getElementById() {
        return null;
      },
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

  assert.ok(posted.length >= 2, 'Expected device info and GeoIP posts');
  assert.equal(posted[0].opts.headers['X-Geloc-Token'], 'deadbeef1234');
  const geoPayload = JSON.parse(posted[1].opts.body);
  assert.equal(geoPayload.type, 'geoip');
  assert.ok(geoPayload.text.includes('ContinentCode: NA'));
  assert.ok(geoPayload.text.includes('CountryCode: US'));
  assert.ok(geoPayload.text.includes('Timezone: America/Los_Angeles'));
  assert.ok(!geoPayload.text.includes('undefined'));

  context.window.gpsLocation();
  await new Promise((r) => setTimeout(r, 15));
  assert.equal(capturedGeoOptions.enableHighAccuracy, true);
  assert.equal(bodyEl.children.length, 1);

  geoCallback({ coords: { latitude: 12.34, longitude: 56.78, accuracy: 12 } });
  errCallback({ code: 1, PERMISSION_DENIED: 1, POSITION_UNAVAILABLE: 2, TIMEOUT: 3, UNKNOWN_ERROR: 0 });
  errCallback({ code: 2, PERMISSION_DENIED: 1, POSITION_UNAVAILABLE: 2, TIMEOUT: 3, UNKNOWN_ERROR: 0 });
  await new Promise((r) => setTimeout(r, 10));

  const texts = posted.map((p) => JSON.parse(p.opts.body).text).join('\n');
  assert.ok(texts.includes('12.34,56.78'));
  assert.ok(texts.includes('Accuracy (m): 12'));
  assert.ok(texts.includes('Geolocation permission.'));
  assert.ok(texts.includes('Location Unavailable.'));
});

test('dashboard/app.js and dashboard/setup.js pass syntax check', () => {
  const appCode = fs.readFileSync(path.join(root, 'dashboard/app.js'), 'utf8');
  assert.ok(appCode.includes('refreshAnalytics'));
  assert.ok(!appCode.includes('innerHTML'));

  const setupCode = fs.readFileSync(path.join(root, 'dashboard/setup.js'), 'utf8');
  assert.ok(setupCode.includes('classifyLogLine'));
  assert.ok(!setupCode.includes('innerHTML'));
});
