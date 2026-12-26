# Changelog - Xophz Magic Hookshot

All notable changes to this WordPress plugin submodule will be documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [2026-12-26]

### Fixed
- **An older release could replace newer live code (#8194)**: the GitHub Plugin Release bridge skipped only an identical version, so on 2026-12-26 a promoted 26.12.25 release replaced Card Vault 26.12.26-29 on the live sites. The bridge now also skips (`step: version_check`) a release from an earlier day than the installed version, and a same-day candidate with a lower minute than the installed candidate. A same-day final still installs over that day's candidate, and a candidate still installs over that day's final, because the nightly final can be built just after midnight UTC and be followed by newer candidates (26.12.26, then 26.12.26-1204). Versions that are not `YY.M.D` or `YY.M.D-MINS` behave as before. A deliberate rollback uses `allow_redeploy` or `force` in a signed payload. The ordering lives in `includes/class-hookshot-release-version.php` (`Hookshot_Release_Version::is_older()`). Tests: `tests/release-version-guard.test.mjs`.

## [2026-11-29]

### Fixed
- **Bomb Bag Subscribe skipped existing subscribers**: when an incoming email already existed in Bomb Bag, the bridge returned "already subscribed" and never added it to the configured list, so a planner buyer who had subscribed earlier never reached the buyers list. The bridge now adds them to the list (`INSERT IGNORE`) and never changes their status, so an unsubscribed subscriber stays unsubscribed. Emails are trimmed and lowercased before lookup.

### Added
- **Bomb Bag Subscribe options** for the planner purchase webhook: `name_field` (one full-name field split on the first space), `consent_field` + `skip_values` (a buyer whose consent value is listed, e.g. `opt_out`, is not added), `source` (written on new subscribers) and `tag_fields` (each value becomes a Bomb Bag tag `<field>:<value>`). The decision lives in `includes/class-hookshot-bombbag-plan.php` (`Hookshot_Bombbag_Plan::decide()`), with no database access. Tests: `tests/bombbag-plan.test.mjs`. Bridge results now include `action` (`create`, `add_to_list`, `already_on_list`, `skip`).

## [2026-10-27]

### Fixed
- **Concurrent release installs trampled one plugin directory**: the GitHub Plugin Release bridge deduplicated with a transient, which is stored per site, so two sites of one network that both receive a repository's release events (doit.forthexp.com and mycompassconsulting.com) installed the same release into the shared `wp-content/plugins/<slug>` at the same moment. Each run deleted the directory the other was copying into, one lost its temp zip to the other's cleanup ("Download failed"), the other found no plugin header after "Plugin installed successfully", and the two rollbacks moved over each other. On 2026-10-26 02:53 UTC that left `xophz-compass-xp` as 80 of 109 files (no `includes/class-xophz-compass-xp.php`) and seven sites fatal until the directory was restored by hand on 2026-10-27. `Hookshot_Install_Lock` (`includes/class-hookshot-install-lock.php`) now takes an exclusive `flock()` on `wp-content/hookshot/install-<slug>.lock`, shared by every site and PHP process on the host, before the version check and until the bridge returns; a second run waits up to 120 s, then sees the version the first installed and skips. When no lock file can be opened the bridge refuses to install rather than run unlocked (`install_lock_unavailable`). Tests: `tests/install-lock.test.mjs`.
- **Every deploy had a short fatal window**: the plugin path deleted the live directory and let `Plugin_Upgrader::install()` copy the new files in one by one, so for the length of the copy the main file could exist without its includes (the same fatal, for a moment, on every release). `Hookshot_Bridges::install_staged()` runs the same upgrader with a staging destination under `wp-content/hookshot/stage-<slug>-<time>` and then swaps it into place with two renames (old aside, new in); the retired copy and the stage are removed, a failed swap puts the old directory back, and a rename that cannot cross filesystems falls back to a copy. Rehearsed in the Docker site through the real upgrader: a 2 ms poller watching a second install over an existing plugin saw the directory absent or partial zero times in 11,254 samples. Locks and stages live in `wp-content/hookshot/` (created on demand, with an `index.php`) and not in `wp-content/upgrade/`, which `WP_Upgrader::unpack_package()` empties on every run.

## [2026-10-12]

### Fixed
- **Signed receive ignored the URL's webhook id (#6020)**: `POST xophz/v1/hookshot/receive/{id}` read the id with `get_param()`, which prefers a JSON body's own top-level `id`. Every Stripe event carries one (`"id": "evt_..."`), so every Stripe delivery was looked up as webhook 0 and refused with a 401 before logging. The route now reads `id` (and the legacy route's `secret`) from the URL params only. GitHub release payloads have no top-level `id`, which is why release autodeploys kept working.
- **Bearer header parsing (#6017)**: bearer mode accepts the `Authorization` scheme in any case (`Bearer`, `bearer`, `BEARER`), surrounding whitespace and more than one space after it; the token is still compared exactly with `hash_equals`.

### Added
- **Bearer verify mode (#6005)**: post meta `hookshot_verify_mode` (`hmac` default, or `bearer`), saved from the webhook editor's new "Verify with" select. In `bearer` mode `Hookshot_Signature::verify()` accepts a request only when its `Authorization` header equals `Bearer {signing secret}` (`hash_equals`), and marks it verified so `was_verified()` is true. A missing secret, missing header or mismatch is a 401; unlike `hmac`, a bearer webhook with no secret is never let through unsigned. Built for RevenueCat's fixed-header webhook. `hmac` behavior is unchanged.
- First `tests/run-tests.mjs` for the plugin (`tests/verify-mode.test.mjs`).

## [2026-10-10]

### Security
- **Webhook secrets no longer leave the server (#5955, H1)**: every `hookshot/v1` dashboard route, reads included, now needs `manage_options` (reads were open to any logged-in user, subscribers included). Responses never contain `secret`, `signing_secret`, `auth_value` or a `github_token` inside `bridge_config`; they carry `has_secret`, `has_signing_secret` and `has_auth_value` booleans. `Hookshot_Webhook_Secrets` (`includes/class-hookshot-webhook-secrets.php`) makes those fields write-only: an empty value on update keeps the stored secret, and `clear` removes one. An incoming create generates a signing secret when none is given and returns it once, in the create response only.
- **Signed receive endpoint (#5955, M7)**: added `POST xophz/v1/hookshot/receive/{id}` and `/receive/{id}/verify`, authenticated by an HMAC signature header (`Hookshot_Signature::verify_required`), so no secret travels in the URL. GitHub's `X-Hub-Signature-256` header is accepted alongside the configured one. Dashboard `endpoint` fields, the incoming test response and the wp-admin meta box now show this URL and never the secret.
- **Deprecated, still served**: `xophz/v1/hookshot/incoming/{secret}` and `/hookshot/verify/{secret}` stay because 42 GitHub release webhooks on the plugin repositories still post to them. Responses carry `Deprecation` and `Link` (successor) headers, each use stamps `hookshot_legacy_last_used` (shown as `legacy_url_last_used`), new webhooks get no URL secret, and `add_filter( 'xophz_hookshot_legacy_secret_urls', '__return_false' )` retires the routes (410).
- **GitHub token through Connectors**: registered the `github_token` connector (`Hookshot_Connectors`, `includes/class-hookshot-connectors.php`; option `compass_github_token`, constant and env var `GITHUB_TOKEN`). The GitHub Plugin Release bridge reads it and no longer reads `bridge_config['github_token']`, the `GITHUB_TOKEN`/`GITHUB_PA_TOKEN` constants directly, or the encrypted Bugnet option. A one-time migration moves any `github_token` found in `hookshot_bridge_config` meta into the connector and deletes it from meta; the bridge's settings no longer offer the field.
- **Admin-only post types**: `compass_webhook` and `compass_wh_log` map every capability to `manage_options`, so editors can no longer open a webhook or log in wp-admin.
- **Log redaction**: incoming logs store `Authorization`, `Proxy-Authorization`, `Cookie` and `X-WP-Nonce` headers as `[redacted]`.
- **IP allowlist no longer trusts `X-Forwarded-For` (#5971)**: `Hookshot_Client_Ip` (`includes/class-hookshot-client-ip.php`) takes `REMOTE_ADDR`, and reads the forwarded header only when `REMOTE_ADDR` is in `XOPHZ_HOOKSHOT_TRUSTED_PROXIES` (or the `xophz_hookshot_trusted_proxies` filter); behind a trusted proxy the client is the right-most forwarded address that is not itself a proxy, and a malformed header resolves to no address (blocked). Allowlist entries may now be IPv4/IPv6 CIDR ranges as well as single IPs.
- **Behavior flags no longer come from the query string (#5971)**: the GitHub Plugin Release bridge used to honor `?force`, `?redeploy` and `?allow_prereleases` from any caller; the query string is no longer read. Payload `force`, `redeploy` and `allow_prereleases` count only when the request passed an HMAC check (`Hookshot_Signature::was_verified`); a webhook with no signing secret honors only its stored `allow_prereleases` and `allow_redeploy` settings.
- **No exception text to senders (#5971)**: the receiver's 500 response is `Internal processing error.` and a bridge that throws reports a generic error in both the response and the stored log. The exception text still goes to the server log and the admin failure email.

## [2026-09-13]

### Added
- **GitHub Sponsors SaaS Gate Bridge**: Registered `github_sponsors` bridge in `Hookshot_Bridges::register_default_bridges` to sync incoming GitHub Sponsors webhook events (`created`, `tier_changed`, `cancelled`) with `Gatekeeper_Entitlements` in `xophz-compass-gatekeeper`.
- **Automatic Sponsor Provisioning**: Automatically generates `CX-SP-` developer licenses, maps sponsor tiers ($9/mo Solo vs $49/mo Team Power Puff), and dispatches the `xophz_github_sponsorship_sync` action for marketing drips.

## [2026-09-07]

### Added
- **GitHub Release Event Support**: Enhanced `Hookshot_Bridges::bridge_github_plugin_release` in `includes/class-hookshot-bridges.php` to handle `action: 'released'` events alongside `published`. This allows releases converted from pre-release to full release to trigger deployments seamlessly.
- **Version Equality Guard**: Added smart pre-download version comparison in `includes/class-hookshot-bridges.php` to prevent downloading large ZIP packages and redundant reinstallations when the target version is already active on disk.
- **Pre-Release Gating**: Added release state guards skipping drafts and unapproved pre-releases by default, with an opt-in `allow_prereleases` bridge configuration.
- **Force Redeployment Mode**: Added support for `?force=1` / `?redeploy=1` query parameters, payload flags, and `allow_redeploy` bridge settings to bypass the deduplication lock and version check when identical-version redeployment is required.
- **Frontend Field Configuration**: Registered `allow_prereleases` and `allow_redeploy` in `github_plugin_release` bridge schema and updated field definitions in `src/routes/hookshot/views/hookshot-detail.vue`.
