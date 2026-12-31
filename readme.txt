=== Git Pilot ===
Contributors: kangarooo
Tags: git, deploy, github, gitlab, staging
Requires at least: 5.8
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.16.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Deploy plugins and themes from GitHub, GitLab, Bitbucket and Gitea. Auto-pull on push, pick any commit, pin, roll back, staging branches.

== Description ==

* Public repositories without login; private ones with a token or a GitHub "enter this code" sign-in.
* Auto-pull on push with signed webhooks, plus a polling fallback.
* Choose any commit, tag or branch; pin a version; approve mode for production.
* One-click rollback to an older commit or a local backup.
* Branch per environment (staging/production), config export/import.
* WP-CLI and multisite support. No git binary needed.

== Changelog ==

= 1.16.0 =
* A renamed repository also renames the plugin's folder, at the next check or pull: files, backups, active state and link all follow. Folders with a name you chose yourself, and themes, stay as they are.
* Plugins whose repository was renamed earlier catch up once.

= 1.15.0 =
* Instant updates: webhooks are set up by themselves for every package a saved token allows, also for packages added before the token. The list shows which packages are instant and why others are not; "Make updates instant" tries again.
* "Check" and "Check all for updates now" install what they find, unless a package is pinned, waits for approval or has auto-pull off.
* Opening the package list starts the install of new commits it finds in the background.
* A push that arrives while another is installing is no longer missed.
* During an update the plugin or theme folder is missing only for an instant, and an update interrupted by the server repairs itself.
* Git Pilot's own updates install at the next scheduled check instead of up to half a day later.

= 1.14.0 =
* Renamed or moved a repository? Git Pilot follows the git host's redirect and saves the new link, with a log entry.
* When a new version renames the plugin's main PHP file, the plugin stays active, on every site of a network too.
* "Rename folder" on a plugin's Edit screen (and `wp git-pilot rename-folder`) moves the plugin and its backups and keeps it active.
* Editing a package can no longer install a second copy under another folder name.

= 1.13.0 =
* "Update all" button next to "Check all for updates now". It appears when updates are waiting and names what will be updated. Pinned packages are left alone.

= 1.12.0 =
* "Remove link" and "Delete" also remove this site's webhook from the GitHub, GitLab or Bitbucket repository.

= 1.11.0 =
* Install several repositories at once: paste many links, or tick them in your GitHub, Bitbucket or GitLab list, with search by name.
* Each repository uses its main branch unless you change it; "Use main branch for all" resets them.
* Repositories that are already installed are marked and skipped. A summary shows what was installed, what already was and what failed.
* Package list: "Remove link" (keeps files) and "Delete" (removes the plugin or theme), one by one or for all ticked rows.

= 1.10.0 =
* Branches, commits, tags and local backups are on one page, branches first. Each list shows 5 rows with a "Load more" button.
* After deploying or restoring you return to the package list.

= 1.9.0 =
* "Add from a link" on the Packages screen: paste a public or private repository link and it is added and installed with your saved token.
* Bitbucket and GitLab tabs (self-hosted GitLab too) with "Obtain a token", repository lists and automatic webhooks.
* The repository's own main branch is used when it is not called "main".

= 1.8.0 =
* New GitHub tab with one button, "Obtain a GitHub token", a token field and "Save GitHub token". All GitHub connection options moved there from Settings.
* "Pick from GitHub": choose a repository from a list instead of pasting its address; its default branch is filled in.
* Git Pilot can create the GitHub webhook for you, when adding a package or with "Set up webhook on GitHub".

= 1.7.0 =
* Copy-and-paste GitHub token: one button opens GitHub with everything ticked, press Generate, copy, paste; it saves and checks itself.
* Git Pilot is always first in its own package list (version, last update, status) and cannot be removed there.
* Git Pilot now updates itself by default, with or without a token. Can be switched off in Settings.

= 1.6.0 =
* Plugins screen shows, for Git Pilot and every plugin it deploys: last updated, up to date or update available, and whether auto-update is on.
* "Connect GitHub automatically": create a private read-only GitHub App from a pre-filled page and choose repositories; no token to copy.
* "Get your GitHub token" button with name, expiry and read access filled in, and a paste box that checks the token before saving. "Get a token" on the package form opens the right page for GitHub, GitLab, Bitbucket or Gitea.

= 1.5.0 =
* "Update Git Pilot now" button (banner on Git Pilot screens and a link on the Plugins screen) that works without a token and with automatic self-update off. `wp git-pilot self-update` works the same way.

= 1.4.0 =
* Shows the installed version of each plugin/theme, when it was updated and whether it is the latest ("Check all for updates now" button), the version in the repository and in a waiting update; the log records version changes (1.2 → 1.3).

= 1.3.0 =
* "List branches", "Show commits" and "List tags" buttons on the Add/Edit form (work before saving), with deploy buttons for saved packages. Commits / Branches / Tags buttons on every package row.

= 1.2.0 =
* Detects automatically whether a repository is a theme or a plugin (on add, import and first deploy). A wrong type is caught before files are replaced.

= 1.1.0 =
* Git Pilot now updates itself from GitHub once an access token is added (or always/never, in Settings). New `wp git-pilot self-update`.

= 1.0.0 =
* First release.
