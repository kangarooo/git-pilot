# Research: existing Git → WordPress tools (December 2026)

Source code of each free plugin was downloaded and read; product pages were read for the paid ones.

| | Deployer for Git | WP Pusher | Git Updater | Git It Write | GitHub→WP Sync | **Git Pilot** |
|---|---|---|---|---|---|---|
| What it deploys | plugins, themes | plugins, themes | plugins, themes, language packs (as *updates*) | Markdown → posts | plugins, themes | plugins, themes, sub-folders |
| Hosts | GitHub, GitLab, Bitbucket, Gitea | GitHub, GitLab, Bitbucket | GitHub (+ add-ons for others) | GitHub | GitHub | GitHub (+Enterprise), GitLab, Bitbucket, Gitea/Forgejo/Codeberg |
| Public repos | free | free | free | free | free | free |
| Private repos | **Pro (paid)** | **$99–499/yr** | **$19.95/yr** | token | ? | **free** (token or GitHub code sign-in) |
| Push-to-deploy | GET/POST link, one global secret in the URL, no signature check | yes | REST/webhook | webhook | no | per-package secret, HMAC signature verified, branch filtering |
| Polling fallback | no | no | WP update checks | no | no | yes |
| Pick any commit | no (branch only) | no | branch switch | no | yes (GitHub only) | commits, tags, branches, any SHA |
| Pin / approve | no | no | no | no | no | yes |
| Rollback | no | no | no | no | restore commit | old commit **or** local backup |
| Staging/prod branches | no | no | no | no | “not for production” | environment → branch map, export/import |
| Atomic swap with restore on failure | partial | ? | WP upgrader | n/a | yes | yes |
| WP-CLI | yes | ? | yes | no | no | yes |
| Multisite | yes | yes | ? | ? | ? | yes |
| Needs per-plugin header | no | no | **yes** | n/a | no | no |

## Gaps found and how Git Pilot fills them

1. **Private repos are paywalled** almost everywhere → free here, plus device-code sign-in so no token copy-paste is required for GitHub.
2. **Webhook security is weak** in Deployer for Git (one site-wide secret passed in the query string, no payload signature, any push to any branch triggers) → per-package secrets, HMAC verification, branch/tag filtering.
3. **No way to choose a version** → full commit/tag/branch browser, deploy-any-SHA, pin.
4. **No rollback** → older commit or instant local backup.
5. **No staging story** → environment-aware branch map, approve mode for production, config export/import.
6. **Webhooks can't reach localhost/firewalled staging** → cron polling fallback.

## SyncRelease

syncrelease.com did not respond during research. Public traces (a demo repository and a CB Insights profile) describe it as a general release-management SaaS (release packages, deploy, build) for any software project, not a WordPress plugin. Ideas borrowed: release records with commit/author/trigger, approval before production.

## Reddit threads

Reddit blocks automated reading, so the two threads were not used. Common advice for dev/staging copies (host staging tools, WP Staging, Local, Git for code + migration plugin for DB) informed the "code via Git, data via your staging tool" split.
