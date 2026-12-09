# Data model and tracking lifecycle

The default Doctrine model separates a grouped page call from each observed
hit. Custom entities can reuse the same traits or replace the model through the
documented contracts.

## Page calls

`PageCall` groups hits by:

- canonical URL when supplied, otherwise the observed URL;
- `utm_campaign`, `utm_medium`, `utm_source`, `utm_term` and `utm_content`;
- the persisted robot boolean.

A deterministic 64-character `groupingKey` provides portable uniqueness even
when UTM values are null. The default entity stores:

| Field | Meaning |
|---|---|
| `url` | Grouping URL. |
| `canonicalUrl` | Explicit canonical URL when one was supplied. |
| `groupingKey` | Portable functional grouping hash. |
| `route`, `routeArgs` | Symfony route context rendered by the Twig helper. |
| `campaign`, `medium`, `source`, `term`, `content` | UTM context. |
| `nbCalls` | Aggregate hit count for the group. |
| `firstCalledAt`, `lastCalledAt` | First and most recent call timestamps. |
| `bot` | Heuristic robot result used in grouping. |
| `idSite` | Legacy integer integration field, defaulting to `0`. |
| `hits` | Related `PageCallHit` collection. |

Historical rows created before 1.3 can have a null grouping key. Use the
[dry-run-first backfill](grouping-backfill.md); do not merge them through an
ad-hoc SQL update.

## Hits

`PageCallHit` represents one tracked page interval:

| Field | Meaning |
|---|---|
| `pageCall` | Owning aggregate. |
| `url` | URL observed in the browser, including a non-canonical variant. |
| `referrer` | Host of the other site the visitor came from, lowercase and without `www.`, never a path or a query. See [where a visit comes from](#where-a-visit-comes-from). |
| `userAgent` | Raw User-Agent truncated to 512 characters. |
| `anonymizedIp` | Masked IPv4 or IPv6 address. |
| `calledAt`, `exitedAt` | Entry and optional exit instants, written at the time of PHP's default timezone, in a column with or without timezone. |
| `durationSeconds` | Calculated duration when a hit is closed; reports retain only non-negative samples. |
| `language` | Browser language supplied by JavaScript. |
| `screenWidth`, `screenHeight` | Browser screen dimensions when available. |
| `parentHit` | Previous hit identifier from the current browser session storage. |
| `delaySincePreviousHit` | Delay from the known parent call. |
| `bot` | Heuristic robot result for the hit. |
| `pageTitle`, `pageType` | Browser title and application-defined generic type. |
| `dimensions` | Nullable, bounded scalar JSON object supplied by the application. |

A value read from the page that exceeds its column (address, title, UTM value)
is shortened rather than losing the page view, and a language keeps whole
subtags as RFC 4647 lookup does (`ca-ES` for `ca-ES-valencia`).

The bundle does not create a visitor, device or session entity. `parentHit`
links only a best-effort sequence in the current browser session storage and
can be cut by consent, retention, browser behavior or failed requests.

## Where a visit comes from

For the page view that brings the visitor to a document, the controller sends
the host of `document.referrer` when it is another site, and the endpoint
checks it again:

| Arrival | `referrer` |
|---|---|
| Link from `https://www.search.example/results?q=…` | `search.example` |
| Same link, then an anchor of that page followed before consent | `search.example` |
| Typed address, bookmark, application or `no-referrer` policy | `null` |
| Link from another page of the same site | `null` |
| Turbo visit, back-forward cache restoration or reload | `null` |

Statistics rank these hosts in `StatisticsReport::$referrers`. Hits recorded
before 2.1 hold the tracked page instead, which reports ignore. To clear them
from the default table:

```sql
UPDATE seo_page_call_hit SET referrer = NULL WHERE referrer LIKE '%/%';
```

## Browser lifecycle

1. Stimulus connects and sends a JSON creation request when tracking is
   allowed.
2. The endpoint validates the payload (32 KiB at most), consent and optional
   rate limit before any row is written.
3. The page call is found or created from the functional grouping key. An
   existing one stays locked until its hit is written, so that page views of
   the same page at the same time are all counted in `nbCalls`.
4. A new hit is stored and its identifier is returned to the browser, with an
   exit token signed by `kernel.secret` that alone closes the hit.
5. The controller stores that identifier in session storage for the next
   parent link.
6. Page hide, Turbo transitions, visibility changes or Stimulus disconnect
   close the current hit through `sendBeacon()` or a keepalive `fetch()`.
7. Repeated closure is idempotent.

A tab shown again does not create a new hit, while a page restored from the
back-forward cache is tracked again as a new visit.

When JavaScript or the network is unavailable, navigation continues and no
client-side hit is created. An exit request is best effort, so statistics
distinguish open and closed hits and duration metrics use only usable closed
hits.

## Events

After a successful creation, the bundle dispatches `PageCallTrackedEvent`.
After a successful first closure, it dispatches `PageCallExitEvent`. Both
expose the configured interface instances. The tracked event also exposes the
typed bot classification used for the hit.

An application can enrich its own metrics or queue a separate integration from
these events. Keep slow remote work asynchronous where possible; bundle
collection endpoints are public request paths.

See the [cookbook event example](cookbook.md#react-to-a-tracked-hit).

## Symfony profiler

The development profiler panel shows synchronous request information:

- current Symfony route and route parameters;
- UTM campaign, source, medium, term and content present on that request.

Asynchronous `PageCallHit` creation is a separate request and is not attached
to the original page's toolbar entry. Use the browser Network panel, the
database or the typed [statistics API](statistics.md) to inspect stored hits.
