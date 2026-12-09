import { Controller } from '@hotwired/stimulus';

const DEFAULT_TRACKING_URL = '/zhortein/seo-tracking/page-call/track';
const DEFAULT_EXIT_URL = '/zhortein/seo-tracking/page-call/exit';
const HIT_STORAGE_KEY = 'page-call-hit-id';
const DEFAULT_CONSENT_GRANT_EVENT = 'seo-tracking:consent-granted';
const DEFAULT_CONSENT_REVOKE_EVENT = 'seo-tracking:consent-revoked';

// A document keeps the referrer of its arrival through Turbo visits and back-forward cache restorations.
let arrivalReported = false;

export default class extends Controller {
    static values = {
        type: { type: String, default: 'generic' },
        route: { type: String, default: '' },
        routeArgs: { type: Object, default: {} },
        canonicalUrl: { type: String, default: '' },
        trackingUrl: { type: String, default: DEFAULT_TRACKING_URL },
        exitUrl: { type: String, default: DEFAULT_EXIT_URL },
        consentGranted: { type: Boolean, default: true },
        consentGrantEvent: { type: String, default: DEFAULT_CONSENT_GRANT_EVENT },
        consentRevokeEvent: { type: String, default: DEFAULT_CONSENT_REVOKE_EVENT },
        dimensions: { type: Object, default: {} },
    };

    activeHitId = null;
    activeExitToken = null;
    closeRequested = false;
    connected = false;
    lastTrackedUrl = null;
    listenersAttached = false;
    trackPromise = null;
    closedHitIds = new Set();
    revocations = 0;
    trackingAllowed = true;
    attachedConsentGrantEvent = null;
    attachedConsentRevokeEvent = null;

    connect() {
        this.connected = true;
        this.trackingAllowed = this.consentGrantedValue;
        if (!this.trackingAllowed) {
            this.clearStoredParentHit();
        }
        this.attachListeners();
        if (this.trackingAllowed) {
            void this.trackCurrentPage();
        }
    }

    disconnect() {
        this.connected = false;
        this.detachListeners();
        this.closeCurrentHit();
    }

    attachListeners() {
        if (this.listenersAttached) {
            return;
        }

        document.addEventListener('visibilitychange', this.onVisibilityChange);
        document.addEventListener('turbo:before-visit', this.onTurboBeforePageChange);
        document.addEventListener('turbo:before-render', this.onTurboBeforePageChange);
        document.addEventListener('turbo:before-cache', this.onTurboBeforePageChange);
        document.addEventListener('turbo:load', this.onTurboLoad);
        window.addEventListener('pagehide', this.onPageHide);
        window.addEventListener('pageshow', this.onPageShow);
        this.attachedConsentGrantEvent = this.consentGrantEventValue || DEFAULT_CONSENT_GRANT_EVENT;
        this.attachedConsentRevokeEvent = this.consentRevokeEventValue || DEFAULT_CONSENT_REVOKE_EVENT;
        document.addEventListener(this.attachedConsentGrantEvent, this.onConsentGranted);
        document.addEventListener(this.attachedConsentRevokeEvent, this.onConsentRevoked);
        this.listenersAttached = true;
    }

    detachListeners() {
        if (!this.listenersAttached) {
            return;
        }

        document.removeEventListener('visibilitychange', this.onVisibilityChange);
        document.removeEventListener('turbo:before-visit', this.onTurboBeforePageChange);
        document.removeEventListener('turbo:before-render', this.onTurboBeforePageChange);
        document.removeEventListener('turbo:before-cache', this.onTurboBeforePageChange);
        document.removeEventListener('turbo:load', this.onTurboLoad);
        window.removeEventListener('pagehide', this.onPageHide);
        window.removeEventListener('pageshow', this.onPageShow);
        if (this.attachedConsentGrantEvent) {
            document.removeEventListener(this.attachedConsentGrantEvent, this.onConsentGranted);
        }
        if (this.attachedConsentRevokeEvent) {
            document.removeEventListener(this.attachedConsentRevokeEvent, this.onConsentRevoked);
        }
        this.attachedConsentGrantEvent = null;
        this.attachedConsentRevokeEvent = null;
        this.listenersAttached = false;
    }

    async trackCurrentPage() {
        if (!this.trackingAllowed) {
            return null;
        }

        const url = window.location.href;
        if (this.trackPromise || (this.activeHitId && this.lastTrackedUrl === url)) {
            return this.trackPromise;
        }

        if ('function' !== typeof fetch) {
            console.warn('SEO tracking is unavailable because fetch() is not supported.');
            return null;
        }

        if (this.activeHitId) {
            this.closeCurrentHit();
        }

        this.closeRequested = false;
        const params = new URLSearchParams(window.location.search);
        const previousHitId = this.useSessionState((storage) => storage.getItem(HIT_STORAGE_KEY), 'read');
        const revocations = this.revocations;
        const payload = {
            url,
            canonicalUrl: this.resolveCanonicalUrl(),
            route: this.routeValue || null,
            routeArgs: this.routeArgsValue ?? null,
            campaign: params.get('utm_campaign'),
            medium: params.get('utm_medium'),
            source: params.get('utm_source'),
            term: params.get('utm_term'),
            content: params.get('utm_content'),
            language: navigator.language || null,
            screen: {
                width: window.screen?.width ?? null,
                height: window.screen?.height ?? null,
            },
            parentHitId: previousHitId,
            title: document.title || null,
            type: this.typeValue || 'generic',
            dimensions: this.dimensionsValue ?? {},
            referrer: this.arrivalReferrer(),
        };

        this.trackPromise = fetch(this.trackingUrlValue || DEFAULT_TRACKING_URL, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
            body: JSON.stringify(payload),
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error(`Tracking endpoint returned HTTP ${response.status}.`);
                }

                return response.json();
            })
            .then((data) => {
                if (null === data.hitId || undefined === data.hitId) {
                    return null;
                }

                this.activeHitId = String(data.hitId);
                this.activeExitToken = data.exitToken ?? null;
                this.lastTrackedUrl = url;
                // A revocation during the request keeps the next flow unlinked, even after a new grant.
                if (revocations === this.revocations) {
                    this.useSessionState((storage) => storage.setItem(HIT_STORAGE_KEY, this.activeHitId), 'save');
                }

                if (this.closeRequested || !this.connected) {
                    this.closeCurrentHit();
                }

                return this.activeHitId;
            })
            .catch((error) => {
                console.warn('SEO tracking request failed.', error);

                return null;
            })
            .finally(() => {
                this.trackPromise = null;
            });

        return this.trackPromise;
    }

    resolveCanonicalUrl() {
        const configuredUrl = this.canonicalUrlValue?.trim();
        if (configuredUrl) {
            return configuredUrl;
        }

        return document.querySelector('link[rel="canonical"]')?.href || null;
    }

    // Only the host of another site, and only for the page view that brought the visitor to this document.
    arrivalReferrer() {
        if (arrivalReported) {
            return null;
        }

        arrivalReported = true;
        if (!document.referrer || !this.isArrival()) {
            return null;
        }

        try {
            const referrer = new URL(document.referrer);
            const host = (url) => url.hostname.replace(/^www\./, '');
            if (!['http:', 'https:'].includes(referrer.protocol) || host(referrer) === host(window.location)) {
                return null;
            }

            return host(referrer);
        } catch {
            return null;
        }
    }

    // A reload or a return through history is no arrival, while an anchor followed since then keeps the visitor on the same page.
    isArrival() {
        const navigation = globalThis.performance?.getEntriesByType?.('navigation')?.[0];
        if (!navigation) {
            return true;
        }

        const { pathname, search } = new URL(navigation.name);

        return !['reload', 'back_forward'].includes(navigation.type) && pathname === window.location.pathname && search === window.location.search;
    }

    clearStoredParentHit() {
        this.useSessionState((storage) => storage.removeItem(HIT_STORAGE_KEY), 'clear');
    }

    // A browser blocking site data refuses session storage, which only links page views.
    useSessionState(operation, action) {
        try {
            return operation(sessionStorage);
        } catch (error) {
            console.warn(`SEO tracking could not ${action} its session state.`, error);

            return null;
        }
    }

    closeCurrentHit() {
        if (!this.activeHitId) {
            this.closeRequested = null !== this.trackPromise;

            return;
        }

        const hitId = this.activeHitId;
        this.activeHitId = null;
        this.closeRequested = false;

        if (this.closedHitIds.has(hitId)) {
            return;
        }

        this.closedHitIds.add(hitId);
        const body = JSON.stringify({ hitId, exitToken: this.activeExitToken });
        let beaconSent = false;

        if ('function' === typeof navigator.sendBeacon && 'function' === typeof Blob) {
            try {
                beaconSent = navigator.sendBeacon(
                    this.exitUrlValue || DEFAULT_EXIT_URL,
                    new Blob([body], { type: 'application/json' }),
                );
            } catch (error) {
                console.warn('SEO tracking beacon failed.', error);
            }
        }

        if (!beaconSent && 'function' === typeof fetch) {
            void fetch(this.exitUrlValue || DEFAULT_EXIT_URL, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                keepalive: true,
                body,
            }).catch((error) => {
                console.warn('SEO tracking exit request failed.', error);
            });
        }
    }

    // A tab shown again is the same page view, never counted twice.
    onVisibilityChange = () => {
        if ('hidden' === document.visibilityState) {
            this.closeCurrentHit();
        }
    };

    onTurboBeforePageChange = () => {
        this.closeCurrentHit();
    };

    onTurboLoad = () => {
        if (this.connected) {
            void this.trackCurrentPage();
        }
    };

    onPageHide = () => {
        this.closeCurrentHit();
    };

    onPageShow = (event) => {
        if (event.persisted && this.connected) {
            void this.trackCurrentPage();
        }
    };

    onConsentGranted = () => {
        this.trackingAllowed = true;
        this.consentGrantedValue = true;
        if (this.connected) {
            void this.trackCurrentPage();
        }
    };

    onConsentRevoked = () => {
        ++this.revocations;
        this.trackingAllowed = false;
        this.consentGrantedValue = false;
        this.closeCurrentHit();
        this.clearStoredParentHit();
    };
}
