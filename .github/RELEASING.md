# WordPress updater releases

Changes to the shipped `jl-wp-updater.php` or `README.md` must raise the PHP Version header above both the base version and the highest stable tag. Treat changes to archive attributes the same way. Do not reuse a released version. Changes only to non-package files, such as workflows, do not require a bump.

On pull requests into main, **Release version check** detects missing bumps. To make it a merge gate, have a maintainer require that check on main and require an up-to-date branch (or check the latest merge candidate before merging). Direct pushes should be restricted if the pre-merge gate is mandatory. The publisher fails if a changed package uses an existing version, but accepts an identical package on a repeat run.

After a new package version lands on main, verify the stable tag, the attached `jl-wp-updater.zip`, and the update offer under Tools → JL WP Updater → Check now on staging. Do not use the repository source ZIP or republish an existing release.
