# Copilot instructions for JL WP Updater

## Repository shape

This is a deliberately small, dependency-free WordPress plugin. The shipped
runtime is `jl-wp-updater.php`; `README.md` documents the update protocol and
release/package format; `assets/` contains artwork; `.github/workflows/`
contains release validation and publishing automation. There is no Composer,
npm, PHPUnit, or project test/lint configuration.

## Build, test, and lint

- Syntax-check the plugin with `php -l jl-wp-updater.php`.
- There is currently no automated test suite or lint script, so there is no
  single-test command. For behavioral changes, validate the plugin on a staging
  WordPress installation, including both single-site and multisite paths when
  relevant.
- Build the distributable archive from the repository root with:

  ```powershell
  git archive --format=zip --prefix=jl-wp-updater/ -o ../jl-wp-updater.zip HEAD jl-wp-updater.php README.md
  ```

- The release workflow repeats the archive checks and publishes the ZIP from
  `main` or a matching `vX.Y.Z` tag. The pull-request workflow is the
  `Release version check`.

## Architecture

- `JL_WP_Updater` is the single final class and is bootstrapped at the end of
  `jl-wp-updater.php`. `boot()` registers WordPress actions and filters for
  admin UI, WP-Cron, native plugin/theme update offers, and post-download
  package validation.
- `candidates()` discovers installed plugins and themes whose main file or
  stylesheet has an HTTPS `Update URI` for GitHub or an exact allowlisted
  Gitea host. Installed plugins can also be mapped to a repository from the
  settings page; those mappings are stored in the network-wide
  `jl_wp_updater_repositories_v1` option and override the plugin's `Update URI`.
  `gitea_hosts()` reads the optional `JL_WP_UPDATER_GITEA_HOSTS`
  comma-separated `wp-config.php` constant.
- `release()` is the provider boundary. It calls the public GitHub or Gitea
  latest-release endpoint, accepts only stable `X.Y.Z`/`vX.Y.Z` releases with
  the expected `<installed-directory>.zip` asset, and stores results in site
  transients. Rate-limit backoff is tracked per provider host.
- `plugin_offer()` and `theme_offer()` translate release data into WordPress'
  native update structures. The hourly cron handler updates the corresponding
  site transients for managed items; the admin `Check now` action refreshes
  them and triggers WordPress update checks.
- `plugin_information()` handles WordPress' plugin-details modal for managed
  non-WordPress.org plugins, returning release metadata and the repository
  package URL so `View details` does not fall through to WordPress.org.
- Managed selections live in the network-wide
  `jl_wp_updater_managed_v2` option. The updater manages itself, preserves
  legacy selections, and defaults the plugins pack and dark theme to selected
  when migrating from the legacy option.
- The admin screen is under Tools on single-site installs and Network Admin →
  Settings on multisite. `action()` handles nonce/capability-checked saves,
  checks, and same-version reinstalls. `check_source()` rejects update ZIPs
  whose top-level directory, entry file, or embedded version does not match
  the release offer.

## Conventions and change-sensitive rules

- Keep the plugin compatible with PHP 7.4 and WordPress 6.3+. Follow the
  existing WordPress PHP style: tabs, snake_case method names, WordPress APIs,
  translated user-facing strings, capability checks, nonce checks, and escaped
  admin output.
- Preserve the provider and cache invariants: GitHub uses its existing
  backoff/cache key format for compatibility; Gitea keys include the exact
  hostname; all remote requests must remain anonymous and restricted to
  `https://` endpoints accepted by `parse_update_uri()`.
- A managed item is identified as `plugin:<plugin-file>` or
  `theme:<theme-directory>`. Keep this identity consistent across discovery,
  selections, cron filtering, update offers, and reinstall handling.
- Repository mappings are for installed plugins only. Adding a mapping makes
  the plugin a candidate; source repositories can also be added before
  installation and are exposed through WordPress' plugin-information install
  flow. Source repository names become sanitized plugin slugs and are matched
  to the installed directory after installation. Repository URLs must pass the
  same HTTPS GitHub or allowlisted Gitea validation as an `Update URI`.
- Release assets must be named after the installed directory and contain one
  top-level directory with the expected main PHP file or `style.css`. The
  embedded version must equal the release version; do not use the repository
  source ZIP as the plugin package.
- Any change to shipped `jl-wp-updater.php`, `README.md`, or `.gitattributes`
  must bump the plugin header to a new unused stable version above the current
  base/highest stable tag. Workflow-only changes do not require a bump. Do not
  reuse released versions.
- Release automation creates/publishes `v<Version>` from `main` or a matching
  tag. After release changes, verify the tag, attached ZIP, and update offer on
  a staging WordPress site.
