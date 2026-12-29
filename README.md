# GH Site Updater

WordPress plugin that pulls your site's own theme and plugins directly from a GitHub repository — no FTP or VPN required.

## What it updates

Only files inside `wp-content/mu-plugins/`, `wp-content/plugins/<folder>/`, and `wp-content/themes/<folder>/` that exist in your GitHub repository. WordPress core, media uploads, `wp-config.php`, and third-party plugins are never touched.

## Install

1. Zip the `gh-site-updater` folder so `gh-site-updater/gh-site-updater.php` is inside it.
2. In WordPress, go to **Plugins > Add New > Upload Plugin**, upload the ZIP, and activate **GH Site Updater**.
3. Go to **Tools > Site updates** and enter:
   - **GitHub repository** in `owner/repo` format
   - **Branch** (default `main`)
   - **GitHub token** — a fine-grained personal access token scoped to that repository with **Contents: Read-only**
4. Save settings and run the first update by hand.

## Dashboard box

Administrators get a **Site updates** box on the WordPress Dashboard with **Check now** and **Update now** buttons. Both stay on the Dashboard and display the result inline.

## Safety

- Downloads every changed file, verifies its Git SHA-1, and checks PHP files for syntax errors before touching the site.
- Backs up replaced files for one-click **Undo last update** and automatically rolls back if the site returns a 500 error.
- Flags files edited directly on the server so automatic updates never overwrite them.
