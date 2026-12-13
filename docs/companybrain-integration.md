<!--
SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Company Brain integration — development checkpoint

**Not deployable.** This branch adds an internal source-only candidate, without changing the module registry, grants, app metadata, production package, or installed applications. The live installation must be identified and the native authorization suite must pass before registration.

## Baselines

- MCP fork: `gellenburg/mcp-for-nextcloud`, historical fork 1.4.1, commit `b101c703b7d1ac61a651a4e1e98703553a6ce83b`. Upstream: `sintax-tech/mcp-for-nextcloud`.
- Company Brain source: `Mikweb2025-design/companybrain`, 0.6.0, commit `78417559e25fe6cb63f7e87542d398319f58a73a`.
- Installed AppDrop 1.4.1 supplied by the administrator: SHA-256 `6be66f34e94821d3d37456728a30826439933c552b70033722d31769facbad5e`. ZIP integrity passed; the archive directly contains `mcp/` (no nested ZIP). The reconstructed Git tree of all 1,753 `mcp/lib/` files is `45ce3da668898acbe21640e31167dfcc71bf2f9b`, identical to commit `9274db33de5bb1698efa92cae421a7a34c43b51f` on `dev/native-admission-integration-tests` (24 commits ahead of main). The deployed baseline supersedes the original historical main baseline for all integration work.
- Live MCP health and its Files guide were confirmed. They do not expose installed app version, installed PHP code, or an administrator deployment surface. The supplied installed package has been verified against the deployed branch's PHP source tree; the running server itself was not accessed.
- No real document contents or private paths are included in this branch.

## Findings

Company Brain's native ask endpoint accepts q only. Search::rank computes BM25 corpus statistics across cb_access before live per-hit Visibility checks; Search::ask then caps candidates to 40. Memory and Galaxy apply their own limits before live checks. Filtering returned results would lose in-scope matches and could expose out-of-scope information through aggregate scores, related decisions, experts and graph metadata. Company Brain status also calls Indexer::activate; it is not a pure read.

Use a direct PHP adapter and the existing index, with the authorized scoped file population established first. Reuse the native BM25, Tokenizer, Snippet, Conflicts and Top helpers, rather than a new indexing system or an external provider. The index schema and ETag stamp are private Company Brain interfaces and are pinned to 0.6.0. Do not silently support later versions.

## Candidate source

- BrainScope: explicit actor-relative path, segment-boundary matching, descendant exclusions, hidden/traversal refusal.
- BrainCorpus: actor session, Files read grant, Guests, app enablement/version, FilesAccessGuard, native Visibility, all-alias admission, live .nobrain and folder exclusions, canonical owner metadata, file eligibility, bounded traversal, programmatic rate limit, whole-corpus recheck.
- BrainIndex: bound file IDs plus actor cb_access on every query; bounded result sets; fresh index metadata; no global corpus statistics and no index writes.
- ScopedBrainReader: status (without activating indexing), scoped lexical search, extracted decisions, quantity conflicts and possible duplicates, and scoped top-term relationships. Outputs current path, file ID, indexed and modified timestamps, passages and limited coverage. No AI scheduling. This is a candidate API, not five discovered MCP tools yet.

Conservative differences from the web UI: every alias must remain inside the selected scope and pass both policies; unsupported origins and ambiguous/stale names or ETags are omitted. Root selection is refused if the Files grant restricts it. Search uses exact normalized terms rather than native prefix fallback. Status does not activate indexing or show unscoped counts. The decision view does not include deadlines; the checks view does not include stale-business-document heuristics or dismissed IDs. Galaxy is a bounded recent-document top-term graph, not the native visualization. No operation asserts exhaustive retrieval. If a whole-corpus/row budget is exceeded the result is refused, not silently truncated before ranking. All output content is untrusted.

## Registration and verification gates (not complete)

1. MCP 1.4.1 AppDrop supplied and PHP source matched to the deployed branch. Confirm installed Company Brain version and obtain its exact source if it differs from pinned 0.6.0; inventory any further server-side modifications. Never include config.php, auth tokens, indexed content, or unrelated user data in a source export.
2. Verify native autoload/DI and query-builder behavior with a real Nextcloud instance; review rate-limit identifiers and exception handling. The candidate is not currently wired to the native HTTP controller or tool registry.
3. Register the brain module and static tool definitions, app/version capability probe, default-denied brain.read grant, independent files.read requirement, per-user enablement, administrator grant matrix, guide and tool titles. Keep disabled/missing app safe. Update discovery, architecture, permission and locale snapshots only after proving the intended changes. Do not relax existing authorization or CSRF checks.
4. Test using synthetic fixtures: same prefix sibling directories, excluded descendants, dot files, hidden tags/backup mirrors, restricted grant scopes, no Files grant, absent app, revoked and renamed shares, removed group ACL, download-disabled shares, owner .nobrain, newly added exclusion markers, aliased file IDs, stale ETag/index records, incomplete indexing and failed extraction, malformed scope, query limits, large corpus and rate limits. Compare scoped results/score/aggregate output before and after adding unrelated high-relevance documents. Validate both query-time and final rechecks. Treat the final permission-check-to-response race and native filesystem caches as a limitation, not an atomic guarantee.
5. Exercise all five operations and current MCP regression suite on supported versions. Verify real Nextcloud behavior of the optional app's internal classes, extraction-version stamp, share storage wrappers, owner resolution and DB snapshot consistency. The unit tests here cover only path semantics and freshness; they do not establish native authorization or production readiness.
6. On success build using the existing Composer/PHPUnit/AppDrop procedure in FORK-DEPLOYMENT.md. Back up existing installed app and configuration, retain the original ZIP, validate version/commit. Install the inner AppDrop ZIP via the established admin procedure, refresh ChatGPT discovery and grant only the intended account/group brain.read. On regression disable the new grant, restore prior package, and validate original tools. No Company Brain reindex or migration is required by this design.

## Test status

Source candidate committed for review only. No native test run, package installation, permission change, or deployment is claimed. Do not merge or deploy until the registration and verification gates are satisfied.
