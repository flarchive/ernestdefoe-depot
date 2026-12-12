# Threat model: Depot (ernestdefoe/depot)

## What this project does
Depot is a Flarum 2 extension that adds a downloads section at /downloads. Members upload files (or link to a file hosted elsewhere, or point at a public GitHub repository whose releases are synced hourly). Each file has versions with changelogs and SHA-256 checksums, up to eight screenshots, reviews with author replies and helpful votes, a support discussion, and a category that can be locked to groups. Members' uploads wait in an approval queue for moderators. Files can be sold through Kiosk when it is enabled. Store extensions can register product releases through `Extend\Products`.

Files are stored on a private disk (`depot-files`, storage/depot) under the SHA-256 of their contents and are only reachable through the download route. Screenshots are re-encoded to WebP and stored on a public disk (`depot-media`, public/assets/depot).

## Where untrusted input enters
- Uploads and edits by members with `depot.upload` (Members by default): `POST /api/depot/files`, `POST /api/depot/files/{id}`, `POST /api/depot/files/{id}/versions` (src/Api/Controller/SaveFileController.php, SaveVersionController.php). Fields include name, category, version, compatibility, summary, description, licence, install steps, requirements, changelog, icon (src/Model/File.php `cleanIcon`), a link URL (must match `^https://`), and a GitHub repo name (`GitHub::validRepo`). Size is capped by `max_upload_mb`; uploads are rate limited by `uploads_per_hour`.
- File storage (src/Storage/Store.php): `putFile()` names the stored file by its hash (`ab/cd/<sha256>`), so no upload name reaches a path; the client filename is only kept through `Store::safeName()` for the Content-Disposition header. `putScreenshot()` checks the type with getimagesizefromstring (JPEG, PNG, WebP, GIF), refuses more than 40 megapixels, and redraws the image with GD. Identical bytes share one stored file; deletes (DeleteVersionController, DeleteFileController, DeleteScreenshotController) only remove the bytes when no other row references the path.
- Downloads: `GET /downloads/get/{id}` (src/Http/DownloadController.php) needs `depot.view` and `depot.download` (Guests by default), the file must pass `File::scopeVisibleTo` (approved, not in a locked category, or the actor's own, or `depot.moderate`), and `File::canDownload` (a paid file: buyer through Kiosk's `Access::has`, the uploader or a moderator; fails closed when Kiosk is off). It serves `application/octet-stream` as an attachment under `Content-Security-Policy: default-src 'none'; sandbox`, or hands the stored path to nginx through `X-Accel-Redirect` when the admin sets `accel_prefix`, or redirects (302) to an external version's URL. Downloads are counted once per member or per keyed hash of the IP (src/Service/Downloads.php).
- Reads: `GET /api/depot/browse`, `/api/depot/file`, `/api/depot/latest/{slug}` (src/Api/Controller, src/Api/Presenter.php) and the server-rendered file page meta tags (src/Content/Seo.php and views/frontend, escaped with e() and Blade). Locked categories show only a title and count (`scopeLockedTeasersFor`).
- Reviews (`depot.review`, Members by default): one per member, not on your own or unapproved files; replies by the file's owner or a moderator; helpful votes by any signed-in member.
- Support discussions: src/Service/SupportThread.php creates one per file; src/Api/Controller/LinkDiscussionController.php links an existing one, only if the actor can see it. The file page shows its latest posts through Flarum's API and renders `contentHtml` with `m.trust` (js/src/forum/components/FilePage.js), relying on Flarum's formatter.
- Outbound HTTP (src/Service/Http.php, GitHub.php, Packagist.php): `api.github.com`, `raw.githubusercontent.com`, `packagist.org`, and an admin-set Forgejo base URL (`forge_url`). The member controls only the repo name, which is interpolated into these URLs. Release data (asset URLs, release URLs, names, sizes, digests) comes back from GitHub and becomes version rows and download redirects. The `depot:sync-github` console command runs it hourly.
- Moderator routes: approve, feature, sell (`depot.moderate`). Admin routes: categories (`/api/depot/categories*`, admin asserted in the controller) and settings.

## Trust boundaries
- Guest → member (upload, review) → moderator (`depot.moderate`: sees and edits every file, approves, sells, downloads paid files) → administrator.
- An uploader is untrusted. Their file must not run on the forum's origin, must not overwrite or delete anyone else's bytes, and must not reach other users until approved, except through hard-to-guess screenshot URLs on the public disk.
- Locked categories and paid files are access controls. Every read and download path must go through `scopeVisibleTo` and `canDownload`.
- GitHub and Packagist responses are third-party data: treat them as attacker-influenced for rendering and redirects, but bugs in those services are upstream.

## Components that matter most / least
- Most: src/Http/DownloadController.php; src/Model/File.php (`scopeVisibleTo`, `canDownload`, `canEdit`, `canLinkDiscussion`); src/Storage/Store.php; SaveFileController and SaveVersionController (URL and repo validation, ownership on update); the delete controllers; src/Service/GitHub.php and Packagist.php (URL building from the repo name, redirect targets from release data); src/Api/Presenter.php (what each actor sees, including the support discussion).
- Less: download counters and trend lines, src/Http/StylesheetController.php, changelog grouping, admin category ordering, tools/ (demo seeding scripts, not shipped behavior).
- Out of scope: bugs in Flarum core, GitHub, Packagist, Kiosk itself or the web server (report upstream), and anything needing shell access.

## How to exercise it
- `ext-test` runs the integration suite (tests/integration/api, PHPUnit) offline on SQLite: DepotTest, CategoryAccessTest, KioskTest, KioskSellersTest, ProductsTest, SchemaTest, SyncCallsTest. There is no unit suite.
- `forum-start` serves a Flarum 2 forum with Depot enabled at http://127.0.0.1:8080/. Accounts: admin (administrator), mod (Mods group), alice and bob (members), password "password", plus a discussion by alice. Upload as bob, then try to read, download, edit or delete it as alice and as a guest before and after mod approves it. Lock a category to a group as admin and repeat. There is no network, so GitHub sync and Packagist calls fail. Mail goes to the log.

## How we rate severity
- Critical: code execution from an upload (for example a stored file or screenshot that is executed or served as HTML on the forum origin); writing or deleting files outside the Depot disks; downloading a paid file without buying it at scale; admin takeover.
- High: stored XSS by a member (file fields, reviews, changelog, release data, icon) that runs for other users; path traversal in storage or `X-Accel-Redirect`; downloading or reading a file in a locked category or an unapproved file of another member; deleting or replacing another member's file bytes or screenshots; SSRF to internal addresses from member input; leaking a hidden support discussion.
- Medium: issues needing a moderator or admin to act on attacker input; an open redirect through the download route beyond the intended external-link feature; CSRF on low-impact actions; review or download count manipulation; resource exhaustion from screenshots or uploads within the configured limits.
- Low: denial of service needing an admin, information already shown to the same actor, hardening with no demonstrated exploit.
- Administrators are fully trusted. Category locks, the Forgejo URL, `accel_prefix` and upload limits are admin choices.

## Anything to leave alone
- An external-link version redirecting to its https URL is the feature, not an open redirect, as long as the file passed the visibility and paid checks.
- Screenshots being public files with unguessable names is a deliberate trade-off for theme and CDN support.
- Guests downloading free, approved files is the default permission.
