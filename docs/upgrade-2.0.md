# Upgrade to 2.0

Version 2.0 supports only the current stack and fixes how page views are counted. Collection payloads, configuration and the database schema are unchanged.

## Compatibility

Version 2.0 requires PHP 8.6, Symfony and AssetMapper 8.2, Doctrine DBAL 4.6, Doctrine ORM 3.8 and DoctrineBundle 3.4 or later, and Stimulus 3.

Version 1.7 does not run on Symfony 8.2, where AssetMapper has its own bundle: it no longer registers its Stimulus controller there. Update the bundle in the same deployment as Symfony.

## Update

1. Update the bundle and review the lockfile:

   ```bash
   composer require zhortein/seo-tracking-bundle:^2.0
   ```

2. Clear the Symfony cache through the application's normal process.
3. Recompile the asset map:

   ```bash
   php bin/console asset-map:compile
   ```

No Doctrine migration is required: `lastCalledAt` keeps its column type.

## Breaking changes

- `getLastCalledAt()` and `setLastCalledAt()` use `\DateTimeImmutable`, like the other dates. Entities built on `PageCallTrait` need no change. A custom page-call entity declaring its own setter must accept a `\DateTimeImmutable`.
- The bundle's Doctrine mapping no longer declares the `ZhorteinSeoTracking` alias, which Doctrine ORM 3 no longer resolves.

## Counting

A tab shown again no longer records a new page view. Before 2.0, each return to a hidden tab counted the page once more, so totals collected after the update can be lower for the same traffic. A page restored from the back-forward cache is still counted.

## Rollback

Version 1.7 runs only on Symfony 8.1 or earlier. Roll back together with Symfony, restore the `\DateTime` signature of a custom `setLastCalledAt()`, clear the cache and recompile the asset map. No database rollback is required.
