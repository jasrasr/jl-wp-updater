# JL WP Updater

Manage updates for selected plugins and themes from public GitHub releases through WordPress.

1. Install and activate the updater ZIP as a regular WordPress plugin.
2. Open **Tools → JL WP Updater**. On multisite, use **Network Admin → Settings → JL WP Updater**.
3. Select the installed plugins and themes you want to manage, then click **Save managed updates** and **Check now**.

An item appears when its main plugin file or theme stylesheet declares an HTTPS GitHub repository in its `Update URI` header. The updater stays selected so it can receive its own updates. JL WP Plugins Pack and JL WP Theme Dark start selected when installed, including after upgrading from 1.1.0. You can deselect either on the settings page. Existing selections for other items carry forward. Use a single update provider for each managed item.

New versions appear in the normal WordPress plugin or theme update screen. Enable automatic updates there if desired. **Reinstall current version** appears when the installed version matches the published release.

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

Once this workflow is merged into `main`, release a new updater version as follows:

1. Update the `Version:` header in `jl-wp-updater.php`.
2. Commit and push the version and code changes to `main`.
3. Create and push the matching tag. For example, for version `1.1.2` in PowerShell:

```powershell
git add .
git commit -m "Prepare updater version 1.1.2"
git push
git tag v1.1.2
git push origin v1.1.2
```

Pushing a `v*` tag starts **Actions -> Build and publish updater release**. It verifies the tag against the plugin version, creates `jl-wp-updater.zip` containing exactly `jl-wp-updater/jl-wp-updater.php` and `jl-wp-updater/README.md`, and publishes a GitHub Release with generated notes and the ZIP. No personal access token or repository secret is required. Review the release and test the ZIP on the local WordPress site before using it in production.

## Build the updater ZIP

From the updater repository, run:

```powershell
git archive --format=zip --prefix=jl-wp-updater/ -o ../jl-wp-updater.zip HEAD jl-wp-updater.php README.md
```

If an update fails to load, reinstall the previous known-good ZIP through WordPress or FileZilla.
