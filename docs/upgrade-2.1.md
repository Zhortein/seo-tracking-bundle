# Upgrade to 2.1

Version 2.1 records the site a visit comes from and classifies more robots. Configuration and the database schema are unchanged.

## Compatibility

Version 2.1 runs on the same stack as 2.0. Composer adds `jaybizzle/crawler-detect`.

## Update

1. Update the bundle and review the lockfile:

   ```bash
   composer require zhortein/seo-tracking-bundle:^2.1
   ```

2. Clear the Symfony cache through the application's normal process.
3. Recompile the asset map:

   ```bash
   php bin/console asset-map:compile
   ```

No Doctrine migration is required. A page still running the previous script cannot close its hit, which stays open and out of durations until the page is loaded again.

## Robots

Generic crawlers are now classified by `jaybizzle/crawler-detect`. Symfony's test client (`Symfony BrowserKit`), headless browsers, command-line and HTTP clients now record robot hits. An application's functional tests that expect human hits from these clients must send a browser User-Agent or expect robot hits. Human totals can be lower for the same traffic.

## Where a visit comes from

`referrer` now holds the host of the other site a visit comes from. Earlier hits hold the tracked page, which reports ignore. See [where a visit comes from](data-model.md#where-a-visit-comes-from) to clear them.

Rate-limit buckets and cached reports start afresh once.

## Rollback

Deploy 2.0 again, clear the cache and recompile the asset map. No database rollback is required.
