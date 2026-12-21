# JL WP Updater

Manage updates for selected plugins and themes from public GitHub or Gitea releases through WordPress.

1. Install and activate the updater ZIP as a regular WordPress plugin.
2. Open **Tools → JL WP Updater**. On multisite, use **Network Admin → Settings → JL WP Updater**.
3. Select the installed plugins and themes you want to manage, then click **Save managed updates** and **Check now**.

An item appears when its main plugin file or theme stylesheet declares an HTTPS GitHub repository in its `Update URI` header. The updater stays selected so it can receive its own updates. JL WP Plugins Pack and JL WP Theme Dark start selected when installed, including after upgrading from 1.1.0. You can deselect either on the settings page. Existing selections for other items carry forward. Use a single update provider for each managed item.

Starting with 1.1.2, a dedicated hourly WP-Cron event checks only managed GitHub plugins and themes and updates their entries in the native WordPress update lists. Other plugins and themes retain their normal schedule. Actual execution depends on WP-Cron; GitHub rate-limit responses pause lookups for at least one hour (up to 24 hours), including manual checks. Check Now otherwise bypasses the normal lookup cache.

The settings table also shows when each managed release was published and when the updater last looked it up (shown in the site's date and time format; both read “—” when no valid release was found). New versions appear in the normal WordPress plugin or theme update screen. Enable automatic updates there if desired. **Reinstall current version** appears when the installed version matches the published release.

For managed plugins, **View details** in the WordPress Plugins screen shows release information from the configured public repository instead of querying WordPress.org.

## Gitea support (1.2.0)

An item can also use an HTTPS Gitea repository in its `Update URI`, for example `https://git.jasr.cloud/jasrasr/JL-WP-Today-in-History`. The updater only contacts hostnames on an exact allowlist. The default is `git.jasr.cloud`. To change it, add this to `wp-config.php`, using a comma-separated list of exact hostnames:

```php
define( 'JL_WP_UPDATER_GITEA_HOSTS', 'git.jasr.cloud' );
```

Release rules match GitHub: a stable release tagged like `v1.0.0` with a ZIP named after the installed directory. The repository must be public, because lookups are anonymous. Lookups use `/api/v1/repos/<owner>/<repo>/releases/latest`. A rate-limit response (HTTP 429) pauses lookups for that host only. GitHub-hosted items are unaffected.

## Add a plugin repository

The updater settings page can add a public GitHub or allowlisted Gitea repository before the plugin is installed. Enter its URL under **Add a public plugin repository**, then use **View details / Install**. The repository name becomes the plugin slug and must publish a stable release ZIP named after that slug.

After installation, the repository is recognized automatically when the installed plugin directory matches the repository slug and is included in managed update checks. Use **Override an installed plugin repository** only when the repository name differs from the installed directory.

## Update artwork

The root `assets/` folder contains `icon-128x128.png` and `icon-256x256.png` for Git Updater update notices and the View details window. The icons use the site's blue and red JL logo as their color and shape reference.

## Package format

Publish a stable release tagged with the version in the main plugin or theme file, such as `v1.1.0`. Attach a ZIP named after the **installed directory**. The ZIP must contain one top-level directory with that same name and the main PHP file or theme stylesheet inside. The version in that file must match the release.

| Item | Asset | Required entry |
| --- | --- | --- |
| JL WP Updater | `jl-wp-updater.zip` | `jl-wp-updater/jl-wp-updater.php` |
| JL WP Plugins Pack | `jl-wp-plugins-pack.zip` | `jl-wp-plugins-pack/jl-wp-plugins-pack.php` |
| JL WP Theme Dark | `jl-wp-theme-dark.zip` | `jl-wp-theme-dark/style.css` |

Public release lookups use GitHub without authentication. Successful lookups are cached for 15 minutes. **Check now** bypasses that cache. Drafts, prereleases, and releases without the expected asset are skipped.

## Release automation

Bump the plugin version header, test changes, and merge into `main`. GitHub Actions validates the version and ZIP, creates the version tag and publishes a release if it does not already exist. Manual tag pushes and workflow dispatch remain supported. Verify the release and test the ZIP on a staging WordPress site before production.

## Build the updater ZIP

From the updater repository, run:

```powershell
git archive --format=zip --prefix=jl-wp-updater/ -o ../jl-wp-updater.zip HEAD jl-wp-updater.php README.md
```

If an update fails to load, reinstall the previous known-good ZIP through WordPress or FileZilla.
