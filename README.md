# Git Pilot — deploy WordPress plugins & themes from Git

Push to Git → your WordPress site pulls it. Pick any commit, tag or branch, pin a version, roll back with one click, and run staging and production from different branches.

Free and GPL. Private repositories, all git hosts and all features are included — no paid tier.

## Features

| | |
|---|---|
| **Git hosts** | GitHub, GitHub Enterprise, GitLab (cloud & self-hosted), Bitbucket Cloud, Gitea, Forgejo, Codeberg |
| **Public repos** | Work with no login and no token |
| **Private repos** | Access token per package or per host, stored encrypted (AES-256-GCM). **Connect GitHub automatically**: GitHub opens with everything filled in, you press Create, choose repositories and come back connected, with nothing to copy. The site gets read-only access and makes its own 1-hour tokens. Works on localhost and firewalled staging. Prefer a token? **Obtain a GitHub token** (GitHub tab) opens a pre-filled page: press Generate, copy, paste, done |
| **Auto-pull on push** | Per-package webhook URL + secret. Signatures verified (GitHub/Gitea/Forgejo/Bitbucket HMAC-SHA256, GitLab token). Only pushes to the tracked branch (or tags) deploy |
| **Instant by default** | With a saved token that may manage webhooks, they are set up for every package by themselves. The list shows which packages are instant and why others wait for the scheduled check |
| **Polling fallback** | Cron checks for new commits every 5/15/60 min for sites the git host can't reach |
| **Choose the version** | **List branches / Show commits / List tags** buttons right on the Add/Edit form (work before saving; click a branch to use it), and Commits / Branches / Tags buttons on every package. Deploy any of them, or type any SHA/tag/branch |
| **Version & status** | Every package shows its installed version (from its own header), when it was last updated, and whether it is the **latest** or has an **update available** (with the new version number). Plugins/themes that were installed some other way are compared by version number. *Check all for updates now* installs what it finds; `wp git-pilot list` shows the same |
| **Pin** | Keep a package on one commit; new pushes are recorded as “update waiting” instead of deployed |
| **Approve mode** | For production: pushes wait for a click (optionally emailed) |
| **Rollback** | Deploy an older commit, or restore a local backup instantly (last N versions kept on the server — works even if the git host is down) |
| **Safe swap** | Download → unzip → validate plugin/theme header → move old version to backup → move new in. On failure the old version is put back |
| **Staging / production** | Site environment (from `WP_ENVIRONMENT_TYPE`) + branch per environment, e.g. staging follows `develop`, production follows `main`. Export/import package lists between sites (tokens excluded) |
| **Many at once** | Paste several links, or tick repositories from your GitHub, Bitbucket or GitLab account (with search), choose a branch for each or main for all, and install them in one go. Installed ones are marked and skipped. Remove links or delete plugins and themes in bulk |
| **Tags / releases** | Track the newest tag instead of a branch |
| **Theme or plugin? Detected** | Reads the repository: `style.css` with “Theme Name” = theme, PHP file with “Plugin Name” = plugin. If the root is neither, it looks one folder down and fills in “Folder in repository”. Repos that are neither are refused before anything on the site changes |
| **Renames** | A repository renamed or moved at the git host is followed: the new link is saved and a plugin folder named after the repository is renamed too, staying active. If a new version renames the plugin's main PHP file, the plugin stays active. *Rename folder* on the Edit screen moves an installed plugin with its backups |
| **Monorepos** | Deploy a sub-folder of a repository |
| **After deploy** | Clears OPcache, object cache and common page caches (WP Rocket, W3TC, Super Cache, LiteSpeed, SiteGround, Fastest Cache, Autoptimize, Breeze, Cache Enabler) |
| **Log & email** | Deploy log with commit, trigger, user, duration; email on failure / waiting update / every deploy |
| **Updates itself** | Git Pilot is a fixed row in its own package list and keeps itself updated from this repository through the normal WordPress updater, no token needed. Can be switched off in Settings |
| **WP-CLI** | `wp git-pilot add|list|deploy|commits|pin|unpin|check|backups|restore|rename-folder|export|import|self-update` |
| **Multisite** | Network-admin screen, one config for the network |
| **No git binary needed** | Uses each host's archive API, so it runs on shared hosting |

## Install

Download the zip of this repository (Code → Download ZIP), upload it in **Plugins → Add New → Upload**, activate. Or:

```bash
wp plugin install https://github.com/kangarooo/git-pilot/archive/refs/heads/main.zip --activate
```

Git Pilot updates itself (switch it off under **Settings → Update Git Pilot itself**). New versions show up in Dashboard → Updates and install automatically.

Automatic updates off? A banner on Git Pilot's screens (and a link on the Plugins screen) offers **Update Git Pilot now** whenever a newer version exists — it works without a token. `wp git-pilot self-update` does the same from the command line.

The Plugins screen shows, for Git Pilot and every plugin it deploys, when it was last updated, whether it is up to date, and whether auto-update is on.

## Quick start

1. **Git Pilot → Add package**, paste the repository URL (e.g. `https://github.com/you/my-plugin`) and the branch. Theme or plugin is detected for you.
2. Private repo? Paste a token (GitHub fine-grained token with *Contents: read*; GitLab `read_api`; Bitbucket access token or `user:app_password`; Gitea token) — or open the **GitHub**, **Bitbucket** or **GitLab** tab, press **Obtain a token**, then paste the repository link on the Packages screen: it is added and installed for you.
3. **Deploy latest**.
4. Copy the webhook URL + secret from the package's Edit screen into your repository's webhook settings. From now on every push deploys.

### From the command line

```bash
wp git-pilot add https://github.com/you/my-plugin --branch=main --deploy
wp git-pilot commits my-plugin
wp git-pilot deploy my-plugin --ref=a1b2c3d --pin   # roll back and hold
wp git-pilot unpin my-plugin
```

### Deploy from GitHub Actions

See [examples/deploy-on-push.yml](examples/deploy-on-push.yml). Useful when you want tests to pass before the site pulls:

```bash
curl -fsS -X POST -H "X-Git-Pilot-Secret: $SECRET" \
  -d "{\"ref\":\"$GITHUB_REF\",\"after\":\"$GITHUB_SHA\"}" \
  "https://example.com/wp-json/git-pilot/v1/hook/<package-id>"
```

### Staging and production

1. On staging set **Settings → This site is: staging** (or define `WP_ENVIRONMENT_TYPE`).
2. In the package set *Branch per environment*: `staging = develop`, `production = main`.
3. **Settings → Export** on one site, **Import** on the other. Add tokens, deploy once.
4. Point one webhook at each site — each deploys only its own branch. Use *approve* mode on production if you want a human click.

### Webhook responses

| Response | Meaning |
|---|---|
| `{"status":"deployed"}` | New commit is live |
| `{"status":"pending"}` | Package is pinned or in approve mode; shown as “update waiting” |
| `{"status":"skipped"}` | Push was to a branch this site doesn't track |
| `{"status":"unchanged"}` | Commit already deployed |
| `401` | Bad secret or signature |

## Security notes

* Webhook secrets are per package and compared in constant time; GitHub/Gitea/Bitbucket payloads are verified by HMAC over the body.
* Tokens are encrypted with a key derived from your `wp-config.php` salts (define `GIT_PILOT_KEY` for a dedicated key). Changing salts invalidates saved tokens.
* Only users with `install_plugins` (network: `manage_network_plugins`) see the screens. All actions use nonces.
* Backups (previous versions, for rollback) live in `wp-content/git-pilot-backups/`, outside the plugins folder so WordPress does not list or run them, with deny rules for Apache.

## How it compares

Built after studying Deployer for Git, WP Pusher, Git Updater, Git It Write and GitHub-to-WordPress-Sync — see [docs/RESEARCH.md](docs/RESEARCH.md).

## Roadmap

* Push changes made on the server back to a branch (two-way sync)
* Run `composer install` / build steps via GitHub Actions artifacts
* Deploy Markdown files as posts/pages
* Database + uploads sync between staging and production

## Tests

`php tests/test-rename.php /path/to/throw-away-wordpress` (and `test-instant.php`) runs the tests against a real WordPress and a fake GitHub.

## License

GPL-2.0-or-later.
