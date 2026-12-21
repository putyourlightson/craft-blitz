# TODOS

## Craft 6 port

- [ ] Port Blitz Diagnostics and its report to Craft 6.
- [x] Restore HTTP Basic Authentication for the HTTP generator, including its settings toggle and credentials fields. Verify generation against a site protected by Basic Authentication.
- [ ] Port and test the Commerce, Datastar, and SEOmatic integrations. Update the custom integration registration API and document how existing integrations migrate.
- [ ] Port the standalone File Storage PHP rewrite and verify the server rewrite examples against Craft 6 pagination, cached includes, and compressed files.
- [ ] Restore File Storage’s cached-files summary in the utility and the per-site page counts in the widget. The native File Storage driver already calculates the counts.
- [ ] Restore the settings screen’s SSI detection, gzip support feedback, API request examples, and multisite selectors for URI patterns, query-string parameters, and custom site URIs.
- [ ] Restore the CLI’s ability to run generation and refresh work synchronously, with optional per-URL progress and output. Document how Blitz 5’s `--queue` and `--verbose` workflows map to Craft 6.
- [ ] Audit the remaining Blitz 5 extension hooks and settings. Map the cache-hit, request eligibility, and driver-operation events to Laravel equivalents or document their removal. Resolve retained settings with no native effect, including `debug`, `sourceIdAttributes`, `liveStatuses`, and `refreshCacheJobPriority`.
- [ ] Verify tracked-query refresh performance on sites with many queries. Compare the broad Craft tag fallback and current per-element replay with Blitz 5’s candidate selection on representative multisite fixtures.
- [ ] Run an end-to-end Blitz 5.17.1 to Blitz 6 upgrade on MySQL and PostgreSQL. Verify existing Project Config, cache rebuilds, and queue workers alongside the native test suite.

## Deferred

- [ ] Revisit batching descendant URL refreshes per Craft queue job. The removed `blitz_descendanturirefreshes` table saved each descendant’s old slug and URL before Craft wrote the new ones, then recorded the invalidated cache tags. Blitz used the job’s UUID to combine affected pages and retired URLs into one refresh after the job finished. The saved data let retries and scheduled recovery pick up interrupted work, including old URLs and their cached query-string variants. Changed descendant URLs currently refresh individually.
- [ ] Add the Blitz Cache Utility’s refresh options to the dashboard widget under a similar **More refresh options** disclosure. Include a link to the utility for users who have permission to access it.
- [ ] Add info boxes to the Blitz utility actions explaining what each action does in more detail.
