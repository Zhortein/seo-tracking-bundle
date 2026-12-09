import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const controllerPath = fileURLToPath(new URL('../dist/tracking_controller.js', import.meta.url));

class FakeEventTarget {
    listeners = new Map();

    addEventListener(type, listener) {
        const listeners = this.listeners.get(type) ?? new Set();
        listeners.add(listener);
        this.listeners.set(type, listeners);
    }

    removeEventListener(type, listener) {
        this.listeners.get(type)?.delete(listener);
    }

    dispatch(type, properties = {}) {
        for (const listener of this.listeners.get(type) ?? []) {
            listener({ type, ...properties });
        }
    }

    listenerCount(type) {
        return this.listeners.get(type)?.size ?? 0;
    }
}

function createHarness({
    canonicalHref = null,
    consentGranted = true,
    deferredTrack = false,
    navigationType = 'navigate',
    referrer = '',
    sendBeacon = true,
    storageRefused = false,
} = {}) {
    const documentTarget = new FakeEventTarget();
    const windowTarget = new FakeEventTarget();
    const storage = new Map();
    const fetchCalls = [];
    const beaconCalls = [];
    let nextHitId = 1;
    let resolveDeferredTrack;

    const document = Object.assign(documentTarget, {
        referrer,
        title: 'Tracked page',
        visibilityState: 'visible',
        querySelector: (selector) => 'link[rel="canonical"]' === selector && canonicalHref
            ? { href: canonicalHref }
            : null,
    });
    const window = Object.assign(windowTarget, {
        location: new URL('https://example.test/first?utm_source=newsletter'),
        screen: { width: 1280, height: 720 },
    });
    const navigator = {
        language: 'fr-FR',
        sendBeacon: sendBeacon
            ? (url, body) => {
                beaconCalls.push({ url, body });

                return true;
            }
            : undefined,
    };
    const refuse = () => {
        throw new Error('The operation is insecure.');
    };
    const sessionStorage = storageRefused
        ? { getItem: refuse, setItem: refuse, removeItem: refuse }
        : {
            getItem: (key) => storage.get(key) ?? null,
            setItem: (key, value) => storage.set(key, String(value)),
            removeItem: (key) => storage.delete(key),
        };
    const performance = {
        getEntriesByType: (type) => ('navigation' === type ? [{ name: 'https://example.test/first?utm_source=newsletter', type: navigationType }] : []),
    };
    const fetch = (url, options) => {
        fetchCalls.push({ url, options });

        if (options.keepalive) {
            return Promise.resolve({ ok: true, status: 200, json: async () => ({ status: 'ok' }) });
        }

        const tracked = () => {
            const hitId = nextHitId++;

            return { hitId, exitToken: `token-${hitId}` };
        };

        if (deferredTrack && 1 === nextHitId) {
            return new Promise((resolve) => {
                resolveDeferredTrack = () => resolve({ ok: true, status: 200, json: async () => tracked() });
            });
        }

        return Promise.resolve({ ok: true, status: 200, json: async () => tracked() });
    };

    const source = readFileSync(controllerPath, 'utf8')
        .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
        .replace('export default class extends Controller', 'class TrackingController extends Controller')
        .concat('\nglobalThis.TrackingController = TrackingController;\n');
    const context = vm.createContext({
        Blob,
        URLSearchParams,
        console,
        document,
        fetch,
        navigator,
        performance,
        sessionStorage,
        URL,
        window,
    });
    new vm.Script(source, { filename: controllerPath }).runInContext(context);

    const controller = new context.TrackingController();
    Object.assign(controller, {
        canonicalUrlValue: '',
        consentGrantedValue: consentGranted,
        consentGrantEventValue: 'seo-tracking:consent-granted',
        consentRevokeEventValue: 'seo-tracking:consent-revoked',
        dimensionsValue: { plan: 'professional', authenticated: true },
        exitUrlValue: '/custom/exit',
        routeArgsValue: { slug: 'first' },
        routeValue: 'page_show',
        trackingUrlValue: '/custom/track',
        typeValue: 'article',
    });

    return {
        beaconCalls,
        controller,
        document,
        fetchCalls,
        resolveDeferredTrack: () => resolveDeferredTrack(),
        sessionStorage,
        window,
    };
}

test('configurable endpoints, canonical URL and listeners work without duplication', async () => {
    const harness = createHarness();
    harness.controller.canonicalUrlValue = 'https://example.test/canonical';

    harness.controller.connect();
    harness.controller.connect();
    await harness.controller.trackPromise;

    assert.equal(harness.fetchCalls.length, 1);
    assert.equal(harness.fetchCalls[0].url, '/custom/track');
    const payload = JSON.parse(harness.fetchCalls[0].options.body);
    assert.equal(payload.canonicalUrl, 'https://example.test/canonical');
    assert.equal(payload.source, 'newsletter');
    assert.deepEqual(payload.dimensions, { plan: 'professional', authenticated: true });
    assert.equal(harness.document.listenerCount('visibilitychange'), 1);
    assert.equal(harness.document.listenerCount('turbo:load'), 1);

    harness.document.dispatch('turbo:before-visit');
    harness.document.dispatch('turbo:before-render');
    harness.controller.disconnect();

    assert.equal(harness.beaconCalls.length, 1);
    assert.equal(harness.beaconCalls[0].url, '/custom/exit');
    assert.equal(harness.document.listenerCount('visibilitychange'), 0);
    assert.equal(harness.document.listenerCount('turbo:load'), 0);
});

test('Turbo page changes close the current hit and track the next page once', async () => {
    const harness = createHarness({ canonicalHref: 'https://example.test/first' });

    harness.controller.connect();
    await harness.controller.trackPromise;
    harness.document.dispatch('turbo:load');
    harness.document.dispatch('turbo:before-visit');
    assert.equal(harness.beaconCalls.length, 1, 'the hit ends when the visitor leaves, not when the next page renders');
    harness.window.location.href = 'https://example.test/second';
    harness.document.dispatch('turbo:load');
    await harness.controller.trackPromise;

    const trackingCalls = harness.fetchCalls.filter((call) => !call.options.keepalive);
    assert.equal(trackingCalls.length, 2);
    assert.equal(JSON.parse(trackingCalls[0].options.body).canonicalUrl, 'https://example.test/first');
    assert.equal(JSON.parse(trackingCalls[1].options.body).parentHitId, '1');
    assert.equal(harness.beaconCalls.length, 1);
});

test('fetch keepalive closes hits when sendBeacon is unavailable', async () => {
    const harness = createHarness({ sendBeacon: false });

    harness.controller.connect();
    await harness.controller.trackPromise;
    harness.document.visibilityState = 'hidden';
    harness.document.dispatch('visibilitychange');
    await Promise.resolve();

    const exitCall = harness.fetchCalls.find((call) => call.options.keepalive);
    assert.ok(exitCall);
    assert.equal(exitCall.url, '/custom/exit');
    assert.deepEqual(JSON.parse(exitCall.options.body), { hitId: '1', exitToken: 'token-1' });
});

test('returning to a hidden tab does not count the page again', async () => {
    const harness = createHarness();

    harness.controller.connect();
    await harness.controller.trackPromise;
    harness.document.visibilityState = 'hidden';
    harness.document.dispatch('visibilitychange');
    harness.document.visibilityState = 'visible';
    harness.document.dispatch('visibilitychange');
    await harness.controller.trackPromise;

    assert.equal(harness.fetchCalls.length, 1);
    assert.equal(harness.beaconCalls.length, 1);
});

test('a page restored from the back-forward cache is counted again, not as an arrival', async () => {
    const harness = createHarness({ referrer: 'https://search.example/' });

    harness.controller.connect();
    await harness.controller.trackPromise;
    harness.window.dispatch('pagehide');
    harness.window.dispatch('pageshow', { persisted: true });
    await harness.controller.trackPromise;

    assert.equal(harness.fetchCalls.length, 2);
    assert.equal(JSON.parse(harness.fetchCalls[1].options.body).parentHitId, '1');
    assert.equal(JSON.parse(harness.fetchCalls[1].options.body).referrer, null);
});

test('a page hidden before the tracking response is still closed', async () => {
    const harness = createHarness({ deferredTrack: true });

    harness.controller.connect();
    harness.document.visibilityState = 'hidden';
    harness.document.dispatch('visibilitychange');
    harness.resolveDeferredTrack();
    await harness.controller.trackPromise;

    assert.equal(harness.beaconCalls.length, 1);
});

test('pending consent blocks tracking until grant and revocation closes the active hit', async () => {
    const harness = createHarness({ consentGranted: false });

    harness.controller.connect();
    await Promise.resolve();
    assert.equal(harness.fetchCalls.length, 0);
    assert.equal(harness.document.listenerCount('seo-tracking:consent-granted'), 1);
    assert.equal(harness.document.listenerCount('seo-tracking:consent-revoked'), 1);

    harness.document.dispatch('seo-tracking:consent-granted');
    harness.document.dispatch('seo-tracking:consent-granted');
    await harness.controller.trackPromise;
    assert.equal(harness.fetchCalls.filter((call) => !call.options.keepalive).length, 1);

    harness.document.dispatch('seo-tracking:consent-revoked');
    harness.document.dispatch('seo-tracking:consent-revoked');
    assert.equal(harness.beaconCalls.length, 1);

    harness.document.dispatch('turbo:load');
    harness.document.visibilityState = 'hidden';
    harness.document.dispatch('visibilitychange');
    harness.document.visibilityState = 'visible';
    harness.document.dispatch('visibilitychange');
    await Promise.resolve();
    assert.equal(harness.fetchCalls.filter((call) => !call.options.keepalive).length, 1);

    harness.controller.disconnect();
    harness.controller.connect();
    await Promise.resolve();
    assert.equal(harness.fetchCalls.filter((call) => !call.options.keepalive).length, 1);

    harness.document.dispatch('seo-tracking:consent-granted');
    await harness.controller.trackPromise;
    assert.equal(harness.fetchCalls.filter((call) => !call.options.keepalive).length, 2);
    const secondPayload = JSON.parse(harness.fetchCalls.filter((call) => !call.options.keepalive)[1].options.body);
    assert.equal(secondPayload.parentHitId, null);

    harness.controller.disconnect();
    assert.equal(harness.document.listenerCount('seo-tracking:consent-granted'), 0);
    assert.equal(harness.document.listenerCount('seo-tracking:consent-revoked'), 0);
});

test('a revocation, even during the tracking request, leaves no link to the next flow', async () => {
    const harness = createHarness({ deferredTrack: true });

    harness.controller.connect();
    harness.document.dispatch('seo-tracking:consent-revoked');
    harness.resolveDeferredTrack();
    await harness.controller.trackPromise;
    harness.document.dispatch('seo-tracking:consent-granted');
    await harness.controller.trackPromise;
    harness.document.dispatch('seo-tracking:consent-revoked');
    harness.document.dispatch('seo-tracking:consent-granted');
    await harness.controller.trackPromise;

    const trackingCalls = harness.fetchCalls.filter((call) => !call.options.keepalive);
    assert.equal(harness.beaconCalls.length, 2);
    assert.deepEqual(trackingCalls.map((call) => JSON.parse(call.options.body).parentHitId), [null, null, null]);

    const regranted = createHarness({ deferredTrack: true });
    regranted.controller.connect();
    regranted.document.dispatch('seo-tracking:consent-revoked');
    regranted.document.dispatch('seo-tracking:consent-granted');
    regranted.resolveDeferredTrack();
    await regranted.controller.trackPromise;
    assert.equal(regranted.sessionStorage.getItem('page-call-hit-id'), null);
});

test('a browser refusing session storage still records the page view', async () => {
    const harness = createHarness({ storageRefused: true });

    harness.controller.connect();
    await harness.controller.trackPromise;

    assert.equal(harness.fetchCalls.length, 1);
    assert.equal(JSON.parse(harness.fetchCalls[0].options.body).parentHitId, null);
});

test('only the arrival on a document from another site sends that site', async () => {
    const harness = createHarness({ referrer: 'https://www.Search.example/results?q=secret' });

    harness.controller.connect();
    await harness.controller.trackPromise;
    harness.document.dispatch('turbo:before-visit');
    harness.window.location.href = 'https://example.test/second';
    harness.document.dispatch('turbo:load');
    await harness.controller.trackPromise;

    const referrers = harness.fetchCalls.filter((call) => !call.options.keepalive).map((call) => JSON.parse(call.options.body).referrer);
    assert.deepEqual(referrers, ['search.example', null]);

    for (const options of [{ referrer: 'https://example.test/other' }, { referrer: 'https://search.example/', navigationType: 'reload' }]) {
        const other = createHarness(options);
        other.controller.connect();
        await other.controller.trackPromise;
        assert.equal(JSON.parse(other.fetchCalls[0].options.body).referrer, null);
    }

    const pending = createHarness({ consentGranted: false, referrer: 'https://search.example/' });
    pending.controller.connect();
    pending.window.location.href = 'https://example.test/second';
    pending.document.dispatch('turbo:load');
    pending.document.dispatch('seo-tracking:consent-granted');
    await pending.controller.trackPromise;
    assert.equal(JSON.parse(pending.fetchCalls[0].options.body).referrer, null);
});

test('an anchor followed before consent leaves the arrival on the same document', async () => {
    const harness = createHarness({ consentGranted: false, referrer: 'https://search.example/' });

    harness.controller.connect();
    harness.window.location.href = 'https://example.test/first?utm_source=newsletter#menu';
    harness.document.dispatch('seo-tracking:consent-granted');
    await harness.controller.trackPromise;

    assert.equal(JSON.parse(harness.fetchCalls[0].options.body).referrer, 'search.example');
});
