# FW89 store backend

Public firmware and app downloads for [FW89](https://github.com/siemens-mobile-hacks/FW89/)
at https://fw89.siepatch.dev, as a website and as the API of the phone's App store.
Symfony handles the API and the maintenance commands. The `web` container runs
the catalog on FrankenPHP. Its built-in Caddy server serves the generated
[website](website/README.md), feeds and resumable downloads directly and forwards
private uploads to a separate FrankenPHP `logs` container. The store has no database.
Composer installs locked dependencies during the Docker build.

## Local Docker store

Use Docker with Compose v2 and BuildKit. Run these commands from the checkout.
Create the bind mount directories as the account that maintains the store. If
your UID and GID differ from 1000, set both `STORE_USER` and `LOGS_USER` in
`.env` to the values from `id -u` and `id -g`, for example `1001:1001`.

```sh
mkdir -p uploads public
install -d -m 700 logs access-logs
docker compose -f compose.local.yml run --rm --build cli store:publish
docker compose -f compose.local.yml up -d --build
curl -fsS 'http://127.0.0.1:8089/v1/apps?platform=sgold2-240x320&sdk=0.103'
```

Open [the website](http://127.0.0.1:8089/) or [the catalog](http://127.0.0.1:8089/v1/apps).
A new checkout starts with empty feeds. Only phone logs are uploaded over HTTP.
Full publication requires v2 packages, including firmware bundles. For an existing
store with v1 uploads, keep the generated public directory and rebuild or
withdraw obsolete inputs before full publication. For single updates, see
[Update one app](#update-one-app). Validation failures preserve
the existing feeds.

Set `STORE_PORT` in `.env` to change the port. Stop the stack with
`docker compose -f compose.local.yml down` before switching to production.
The host keeps the files. The single-use CLI and test containers stay out of
the running server stack.

From another computer, run `ssh -N -L 8089:127.0.0.1:8089 user@server`
and open the local catalog link there. The phone client uses
`https://fw89.siepatch.dev` and needs the HTTPS deployment below.
For manual installation, copy a compatible downloaded package to the phone,
open it in Files and choose Install. In the phone terminal, use `packages`
to list installed packages and `uninstall calculator.pkg89` to remove one.
Delisting on the server leaves installed copies alone.

## Development and tests

```sh
docker compose -f compose.local.yml run --rm --build test
docker compose -f compose.local.yml run --rm --build cli list store
```

The test image runs PHP syntax checks, Symfony container lint and PHPUnit,
including HTTP tests that start both FrankenPHP services on loopback.
It uses temporary stores and has no production data mounts. Run the test
command after editing code. Rebuild the server containers after code or
dependency changes. Changes in `website/` only need a publish.

| Location | Responsibility |
| --- | --- |
| `src/Controller`, `src/Catalog`, `src/Logs` | HTTP endpoints, catalog selection and private log storage |
| `src/Command`, `src/Build` | Symfony Console commands and the FW89 build adapter |
| `src/Package`, `src/Release` | ZIP, ELF, prelinked module and automatic update validation |
| `src/Publishing` | Firmware targets, installers, feeds, website and staged publication |
| `config/`, `http/`, `Caddyfile` | Symfony and FrankenPHP routing and configuration |

## Package sources

Commit the trusted Git repositories and refs in [sources.json](sources.json).
The `fw89` entry selects the firmware and SDK. The keys under `apps` are the IDs
of standalone projects. Each entry has a `repository` and a `ref` (branch, tag or
full commit hash). Pin commits for repeatable builds. To add a standalone app,
add its source here and commit its `fw89.json`, bundled dependencies and screenshots
to that repository. A mismatched package or manifest ID stops the build.

FW89 generates `build/<platform>/packages/store.json` for each platform. It maps
distributable filenames to manifests in the FW89 tree, including optional libraries,
resources and pinned submodules such as Agave. The separate `packages.txt` controls
preinstallation. Only register standalone repositories in `apps`.

A project's `fw89.json` supplies its metadata, supported platforms and ordered
screenshot paths. See the FW89 SDK guide for the format. Prepared packages,
listing JSON and screenshot folders live together in `uploads/apps/<id>/`.
A private `.source.json` beside each newly built archive records its SHA-256,
FW89 commit and, for independent Git projects, the app commit. These records
stay out of the public feed. Prebuilt archives have no inferred source revision.

## Update one app

Run the following from the store checkout with PHP, Composer dependencies, Git
and the FW89 toolchain. The builder uses the cached SDK from a previous rebuild
or a built sibling FW89 checkout. Use `--fw89 /path/to/FW89` to select a build.

```sh
php bin/console store:prepare --app telegram --dry-run
php bin/console store:prepare --app telegram --publish
php bin/console store:prepare --app calculator --publish
```

An external ID fetches just that project's configured ref into a fresh checkout.
A firmware ID selects the matching packages in the built inventories. Repeat
`--app` to select multiple apps. Unknown IDs fail. With `--publish` the selected
downloads and catalog entries are updated while unrelated pending uploads,
existing downloads and firmware feeds stay in place. Without it the command
only prepares uploads. A dry run builds and compares without changing uploads
or publishing.

For a local project, use `--app ./path/to/repo` to build its committed HEAD.
Use `--with-env` only with one selected local project to include its untracked
`.env`. Values compiled into the binary are readable from the download.
Use `--app chat --package /path/to/chat.pkg89` for a prebuilt archive with its
manifest and screenshots beside it.

**Only build trusted checkouts.** Custom commands run with the builder's privileges,
even during a dry run. Use an isolated worker for third-party code.

## Docker builder and full rebuilds

```sh
php bin/console store:prepare --rebuild --dry-run
php bin/console store:prepare --rebuild
```

A full rebuild fetches the configured FW89 revision, initializes its pinned
submodules and Osmocom sources, builds all platforms, and builds each registered
app with that SDK. It prepares the catalog and publishes the local feeds using
the firmware releases already in `uploads/`. See [System updates](#system-updates)
for producing and staging new firmware releases. Use `--out /path/to/apps` to
prepare a separate upload tree without publishing. Without `--rebuild` or an
app selection, the command prepares only the existing FW89 inventories.

Keep `.build/docker/` for incremental builds and logs. To override the FW89 Git
ref or repository for a rebuild use `--ref` or `--fw89`. To use local repositories
for all projects, copy `sources.json` to `.build/local.json`, change the repository
URLs to absolute paths or paths beginning with `./` or `../` relative to the file,
and pass `--sources .build/local.json`. Initialize the submodules of local mirrors
first. Use paths visible inside the container when running Docker.

The optional Compose builder uses the sibling FW89 Dockerfile for the toolchain.
Set `FW89_PATH` and `BUILD_JOBS` in `.env` to override the build context and six
build jobs. Compose must support additional build contexts.

```sh
mkdir -p .build uploads public
docker compose -f compose.builder.yml build builder
docker compose -f compose.builder.yml run --rm builder --rebuild
docker compose -f compose.builder.yml run --rm builder --app telegram --publish
```

Only apps whose contents or listing changed are written. ZIP dates don't count, and neither
does the SDK version alone, as older builds run on newer firmware. The files are named
`<name>-<version>-<platform>-sdk<oldest SDK>.pkg89`:

- **A new version, or a changed app that needs a newer SDK,** goes beside the older file, which
  phones with older firmware still get.
- **A changed app with the same version, SDK and platform** fails preparation.
  Raise the application version before publishing changed code.
- **A version raised without any other change** is not published. The script names the app
  and the older version stays.
- **An app that is no longer built** stays and is named at the end. Withdraw it by hand.

## Prepare, publish and withdraw an app

Use a v2 release package from the FW89 SDK. Check its version, platform,
SDK bounds and dependencies. Each package is limited to 8 MiB.

```sh
mkdir -p uploads/apps/calculator
mv calculator-1.0.pkg89 uploads/apps/calculator/
docker compose -f compose.local.yml run --rm --build cli store:publish
curl -fsS 'http://127.0.0.1:8089/v1/apps?q=calculator'
```

For a remote store, replace the move and publish steps above with these
commands. Adjust the SSH account and checkout path. Stage the package outside
`uploads/` on the same filesystem so publishing cannot read a partial transfer.

```sh
scp calculator-1.0.pkg89 user@server:fw89-store-backend/
ssh user@server 'cd fw89-store-backend && mkdir -p uploads/apps/calculator && mv calculator-1.0.pkg89 uploads/apps/calculator/ && docker compose -f compose.local.yml run --rm --build cli store:publish'
```

For an update, keep the manifest name, raise the version and use a new
filename. To roll back, move the new version out of the upload tree and
publish. The previous compatible version becomes visible again. To delist
an app entirely, withdraw every version and platform build. Move any matching
sidecar JSON files and `.screenshots` directories too. To withdraw Calculator 1.0, run the following in Bash.

```sh
mkdir -p withdrawn
mv uploads/apps/calculator/calculator-1.0.pkg89 withdrawn/
docker compose -f compose.local.yml run --rm --build cli store:publish
```

Keep withdrawn files private. To withdraw firmware,
move its release directory out of `uploads/` and publish, or move just the
update with its matching apps bundle. A failed validation leaves the last
feeds in place. Fix or withdraw the reported file and publish again.

**Delisted downloads remain accessible by URL.** For a permanent takedown,
record the URL before withdrawing, publish, then check the exact filename
against all generated feeds and pinned manifests with `grep -rF -- 'HASH' public/v1/ public/files/*.json`.
Only if no feed references it and the search succeeded without errors,
move that exact file from `public/files/` to private storage. Check for
HTTP 404. Do the same for any screenshots or bundles that need removal.
Previously cached copies can persist for a year.

## Deploy over HTTPS

Point the hostname at the Docker host. Start [perk11/nginx-proxy](https://github.com/perk11/nginx-proxy)
and its Let's Encrypt companion as described in that project's README. They use
the external Docker network `nginx-proxy` and handle TLS on ports 80 and 443.
The proxy forwards to `web:8000`. This stack exposes no host ports.

The production web service trusts `X-Real-IP` from private networks for log
upload limits and [access logs](#access-logs). Make sure nginx-proxy overwrites that header. Set `TRUSTED_PROXIES`
in `.env` to the proxy's IP or CIDR to narrow that trust on a shared network.
Local Compose ignores client-supplied forwarding headers.

```sh
cp .env.example .env
# Set LETSENCRYPT_EMAIL in .env to your address.
mkdir -p public uploads
install -d -m 700 logs access-logs
docker compose run --rm --build cli store:publish
docker compose up -d --build
curl -fsS https://fw89.siepatch.dev/v1/apps
```

When upgrading from the three-container stack, use
`docker compose up -d --build --remove-orphans` to retire the old `catalog`
container. Check for other orphaned services in the same Compose project first.

To serve an old hostname too, list both, as in
`DOMAIN=fw89.siepatch.dev,fw89-store.siepatch.dev`. Firmware built before the hostname
changed still asks the old one.

Run the first publish as the account that will maintain the uploads. Run
`docker compose run --rm --build test` to run the tests in temporary directories.

## Publishing

Upload over SSH to the project directory. Finish all transfers before running
`docker compose -f compose.local.yml run --rm --build cli store:publish`. For transfers that may overlap a publish, upload with a `.part`
suffix and rename when complete. Only trusted maintainers should have write access.
The web container mounts only the generated output, read-only. Its Caddyfile is built into the image.

Each download has a root-relative URL on the same HTTPS host, its size in bytes
and a lowercase SHA-256 digest. A client can resume with HTTP Range and check the
complete file against the digest before handing it to FW89. The digest comes
from the same host as the download. It does not independently authenticate a
release. FW89 must still check compatibility and validate installation.

Removing an upload and publishing again delists it. Old URLs remain public
so previously fetched indexes and interrupted downloads keep working.
Budget disk space for the uploads, retained downloads and one extra copy of
the active uploads during publication. Back up `uploads/` and `.env`. Keep
`public/files/` too if you need to preserve delisted downloads.

## Upload layout

```text
uploads/
  stable/2026-12-21-01/
    FW89-abcdef1_E71_EL71.upd89
    FW89-abcdef1_E71_EL71_Apps.pkg89
    FW89-abcdef1_E71_EL71_Java.pkg89
    FW89-abcdef1_E71_EL71_Full_From_0008.bin
    FW89-abcdef1_SGOLD.upd89
    FW89-abcdef1_SGOLD_Firmware_From_0084.bin
    FW89-abcdef1_SGOLD_Apps-only_<phones>_From_0100.bin
    FW89-abcdef1_SGOLD_Agave-FFmpeg-only_<phones>_From_00E0.bin
    FW89_SGOLD_Start-1_From_0008.bin
  testing/2026-12-22-01/
    FW89-bbbbbbb_S75_S68.upd89
  one-offs/
    bluetooth-fix.upd89
  apps/
    documents/
      documents.pkg89
```

Use one folder per release under `stable/` or `testing/`, named
`YYYY-MM-DD-NN` with a two-digit sequence for releases on the same day.
The highest folder name wins independently for each shared build, regardless
of file timestamps. Each folder can contain one update per shared build.
To promote a release, copy its folder from testing to stable and publish.

A file `VERSION` in the folder with a number such as `0.2.0` names the release. The website and
the phone's App store then show the number, and the website's downloads have it in their names.
The feeds keep the commit in `version`, which phones compare with their own.

The `.bin` files are for the website's cable installs. Copy all of the kit's `flasher/`
folders into the release folder. The publisher checks that they belong to the update
beside them and offers them as one `_Install.zip` per update, never as single files.
V_KLay takes the flash address from a `.bin`'s name, so keep the names. An SGOLD update
with `.bin` files needs all four, or publishing stops. Updates without any are fine: the
website then has no cable install for them.

For a **public one-off test**, copy a file straight into `uploads/one-offs/`
or use a named subfolder there. For example, from your development machine,
assuming the project lives in the deployment user's home directory.

```sh
scp bluetooth-fix.upd89 user@fw89.siepatch.dev:fw89-store-backend/uploads/one-offs/
ssh user@fw89.siepatch.dev 'cd fw89-store-backend && docker compose -f compose.local.yml run --rm --build cli store:publish'
```

Keep each optional `_Apps.pkg89` beside its matching firmware with the same
filename stem as produced by the FW89 kit. An orphan bundle aborts
publication. The kit uses version 1.0 for different app bundles, so always
use the link from the selected firmware release. Standalone packages go in
`uploads/apps/<app-id>/`. Keep older packages under distinct paths to retain them.

## Phone logs

`POST /v1/logs` takes the ZIP that **App store → Upload logs** on the phone sends and
stores it as `logs/YYYYMMDD-HHMMSS-<random>.zip` (UTC). The answer is HTTP 200 with the
name as `id`. The logs can hold personal data such as the IMEI and SIM numbers: they are
readable by the owner of `logs/` only, the web container doesn't see them, and no URL
returns them. Fetch them over SSH.

- **The website's form** sends `multipart/form-data` with the ZIP as `logs` and a required
  `description` of up to 2000 characters, stored as `<name>.txt` beside the ZIP.
- **Limits:** 2 MiB each, up to 5 at once and then one every 10 seconds per address, 500 MB in
  all. The logs service applies the per-address limit using Symfony’s token bucket
  and returns HTTP 429 for excess requests. A full store refuses new logs with HTTP 507.
- **Kept for 30 days.** Each upload deletes older ones. `LOG_DAYS` in `.env` changes it.
- **Only ZIPs with files under `logs/`** are accepted. The server never unpacks them. Treat
  them as untrusted: anyone can send one.
- **Owner:** the service runs as user 1000. If another account owns `logs/`, set
  `LOGS_USER` to its `uid:gid` in `.env`.
- **nginx-proxy** in front has a limit of its own, 1 MB by default. Raise it for this
  host with `client_max_body_size 2100k;` in its `vhost.d/fw89.siepatch.dev`.

```sh
curl --data-binary @logs.zip -H 'Content-Type: application/zip' https://fw89.siepatch.dev/v1/logs
```

## Access logs

The web container writes a line of JSON per request to `access-logs/access.log`, with
the time, client address, path and query, status and request headers. The phone's store
client sends its FW89 commit and model as the user agent, as in `FW89/aea5a04 (EL71)`.
A `+` after the commit marks a build with local changes. Older firmware sends `FW89/0.1`
from every phone.

This counts the addresses seen per phone and commit (needs `jq`):

```sh
zcat -f access-logs/access*.log* | jq -r '.request
  | (.headers["User-Agent"][0] // "") as $agent | select($agent | startswith("FW89/"))
  | [.client_ip, $agent] | @tsv' | sort -u | cut -f2 | sort | uniq -c | sort -rn
```

Phones only appear when they contact the store. Addresses are an estimate of users: a
phone's can change between connections, and an operator can share one among many phones.

- **Kept for 365 days.** The log rotates at 20 MiB. Rotated files are compressed and deleted
  after `ACCESS_LOG_DAYS`, set in `.env`. The current file stays until it is full.
- **Private:** the entries hold visitors' addresses and search texts. Only the owner of
  `access-logs/` can read them, and no URL returns them. The web container runs as
  `LOGS_USER` to write there.
- **Upgrading:** create the directory with `install -d -m 700 access-logs` before
  `docker compose up -d --build`. Without it the web container doesn't start.
- Behind a proxy the address comes from `X-Real-IP`, see [Deploy over HTTPS](#deploy-over-https).

## Firmware discovery

Production endpoints use HTTPS at `fw89.siepatch.dev`. The channel index maps each
model to its available feeds under `channels`. Release lists return UTF-8 JSON with
`schema` set to 1 and an `updates` array. Replace
`{platform}` with the shared build identifier.

| Platform | Phones |
| --- | --- |
| `sgold2-240x320` | E71, EL71 |
| `sgold2-132x176` | S75, S68, C81 |
| `sgold` | S66, S65, SP65, CX65, CX70, M65, C65, C6V, C72, SL65, C75, ME75, CF75, CX75, M75, SK65 |

| Path | Result |
| --- | --- |
| `/v1/{platform}/channels.json` | Available channels by model. A `stable-plan` or `testing-plan` entry enables the matching automatic update action. |
| `/v1/{platform}/stable/latest.json` | Latest stable release per supported model |
| `/v1/{platform}/stable/history.json` | All stable releases, newest folder first |
| `/v1/{platform}/testing/latest.json` | Latest testing release per supported model |
| `/v1/{platform}/testing/history.json` | All testing releases, newest folder first |
| `/v1/{platform}/one-offs.json` | Public test builds with their filenames |
| `/v1/firmware.json` | Every release of every platform for the website, with the install files |

The website's downloads have the file's own name after the digest, as in
`/files/<sha256>.zip/FW89-abcdef1_SGOLD_Install.zip`. Caddy serves the same file for both.

Latest feeds normally contain a single shared release. If a newer build targets
only one phone, the feed also includes the previous release for the remaining
models. Each model appears at most once. History retains all target models.

Each update includes `release` (number, or else the folder or one-off label), `build`, `models`,
`name`, `version`, `description`, `images`, `header_id`, `size`, `sha256`, `url`
and optionally `apps` with its matching bundle. Check that `models` includes
the lowercase phone model before offering an update. The publisher supports
SGOLD2 core updates at offset 0x80000 and SGOLD updates, which have a `Layout` in the
manifest and their core at 0x840000. The header and manifest can restrict
a shared SGOLD2 image to specific phones.

Compare clean kit revisions for equality with the phone's commit. A different
Git hash by itself does not establish an upgrade.

## App catalog

FrankenPHP runs the Symfony catalog in the web container. It reads the generated
index for each request. Publishing requires no service restart.

```sh
curl 'https://fw89.siepatch.dev/v1/apps?platform=sgold2-240x320&q=chat&page=1&limit=25'
```

All parameters are optional. `sdk` is the phone's SDK version such as `0.90`. The
result then has the newest version of each app that runs on it, and leaves out
apps with none. Without `sdk` it has the newest version of each app. `q` is a case-insensitive substring of the
package name, display title or description. `name` selects one package by its exact name.
`lang=ru` answers with the translated title and description where there is one, sorts by it
and searches both languages. `platform` selects compatible
packages, including unrestricted ones. Omit it to browse all platforms.
The app catalog also accepts `platform=sgold`. Use `screen=130x130` to select
compatible releases before version selection and pagination. The supported
screen sizes are 128x160, 130x130, 132x176 and 240x320. A package can specify
`--screens 130x130,132x176`, or a `screens` array in its listing. With no
screen restriction the app is available on every panel for its platform.
Without a platform, different platform and screen combinations appear separately.
Exact `name` lookups also return a top-level `targets` array of platform and screen
restrictions across all builds of the app. This lets the website show compatible
phones even if the selected phone has no matching download.
Filtering happens before pagination. `q` searches only the versions on offer. `page` starts at 1 and defaults to 1.
`limit` defaults to 10 and accepts 1–50. Invalid parameters return HTTP 400.
`/v1/apps.json` accepts the same parameters.

Responses include `schema` (1), `page`, `limit`, `total` (matching packages
across all pages) and `apps` sorted by display title. Pages past the end are
empty.

| Field | Meaning |
| --- | --- |
| `name`, `title`, `version` | Package ID, display name, package version |
| `icon` | Numeric FW89 icon ID for native rendering |
| `description` | UTF-8 text, empty if unavailable |
| `platforms` | Supported platform IDs, empty for unrestricted packages |
| `screens` | Supported panel sizes in pixels, empty for all sizes |
| `sdk_min`, `sdk_max` | Oldest and newest SDK version it runs on, null if unlimited |
| `screenshots` | Ordered array of root-relative PNG URLs, empty if absent |
| `collection` | Whether the package bundles other packages |
| `url`, `size`, `sha256` | Root-relative download URL, bytes and digest |

### Versions of an app

Keep older packages under distinct names in the same app directory. For example, `uploads/apps/chat/` can hold
`chat-1.0.pkg89` and `chat-1.1.pkg89`. Packages with the same `name` in their manifest
are versions of one app. A phone gets the highest `version` compatible with its
platform, screen size and SDK. If two uploads have the same version, the one with the higher minimum wins, so
one version can have builds for old and new SDKs.

The oldest SDK comes from the package itself, from each module's
`FW89_REQUIRES("core", "0.71")`. A module without one needs the SDK it was built with.
Declare it in apps that also run on older firmware, or phones with that firmware won't
see the new version. A collection needs what its most demanding module needs.

There is no newest SDK unless you set one. Set it on the old version when a new SDK
breaks it and there is no newer version yet, or phones get a package they refuse to
install. Both limits can be in the package's manifest (`sdk-min=0.71`, `sdk-max=0.89`,
written by `fw89pkg pkg --sdk-min 0.71 --sdk-max 0.89`). An empty limit
clears an inferred bound. SDK versions compare numerically, so 0.100 is newer than 0.90.

### Adding app metadata

Use `--description`, `--icon` (0–99), `--platforms` and `--screens` (comma-separated lists)
with `fw89pkg pkg` or `collect`. Upload only the resulting package.
The publisher uses the package manifest first, then the first UI module's
metadata. The fallback icon is FW89_ICON_SQUARES_FOUR (62).

In Bash, `--description $'First paragraph.\n\nSecond paragraph.'` produces
these UTF-8 manifest records:

```ini
description=First paragraph.
description=
description=Second paragraph.
```

The API joins those lines with newline characters. The whole manifest is
limited to 8192 bytes. Collections have their own listing.

Existing scripts can use `--catalog listing.json` as input. Explicit flags
override those defaults. The SDK writes the fields into the manifest.
Older packages containing a root `catalog.json` keep their original precedence
over the manifest. A same-stem JSON file beside the package overrides individual
fields on the server. Both JSON inputs accept `description`, numeric `icon`,
`platforms` and `screens` arrays, and `sdk_min` and `sdk_max` strings or null.
The server's file also accepts `translations` for `lang=ru`, as well as `authors`,
`license`, `homepage` and `categories`.

Screenshots stay outside the archive. Add numbered PNGs in a matching
directory. The publisher sorts them by filename.

```text
uploads/apps/chat/
  chat.pkg89
  chat.json              # optional server override
  chat.screenshots/
    01.png
    02.png
```

```json
{
  "description": "Group and private messages.",
  "platforms": ["sgold2-240x320"],
  "sdk_max": "0.89",
  "translations": {
    "ru": {"title": "Чат", "description": "Группы и личные сообщения."}
  }
}
```

Run `docker compose -f compose.local.yml run --rm --build cli store:publish` after changing any files. Unknown platforms abort the
refresh. A package without restrictions is listed for every platform, so
set `platforms` explicitly for platform-specific builds.

The PHP [ELF reader](src/Package/Elf.php) follows the FW89 SDK reader, distributed under the [MIT license](licenses/FW89.txt).

## System updates

Build a clean FW89 kit and copy the same-stem `.upd89`, `.release.json` and `.exports.json` into a
dated stable or testing folder. A release manifest must cover the entire platform.
The three platforms remain unchanged. Keep the kit's `_Apps.pkg89` offline
unless you want a collection on the website.

Merge the kit's hash-named `packages/` files into `uploads/packages/` once.
A dated folder can also have a `packages/` subdirectory. All channels,
platforms and catalog entries share `public/files/<sha256>.pkg89`. An existing
public hash suffices, so later releases need only upload missing packages.
**Treat hash-named files as immutable.** Files with mode 0644 on the same
filesystem can be hard linked into the public pool. Use a fresh filename for new
bytes and never overwrite an upload in place. The publisher copies if linking
is unavailable. After successful publication the hash-named staging files can
be removed. Keep named inputs to the manual catalog in `uploads/apps/`.

Run `docker compose -f compose.local.yml run --rm --build cli store:publish`. It verifies the firmware revision, target and digest,
package hashes, index and decompressed block checksums. It fills in the channel
and stages downloads before publishing `/v1/PLATFORM/CHANNEL/release.json`.
The client requests `/files/<sha256>.exports.json` only for firmware changes.
Both JSON files support HTTP gzip. Hashes cover the uncompressed bytes.
Preserve historical `.json`, `.pkg89` and `.upd89` files under `public/files`
for devices resuming an approved release. A newest release without a manifest
disables that automatic feed. Use a trusted HTTPS server. The hashes provide
integrity checks and content addressing. The phone trusts the selected
publisher and has no independent signature or rollback counter.

Publication checks the ZIP member order, lengths and block hashes of prelinked
apps and resource packages using the same checks as system updates.
The manual catalog accepts v2 packages. Rebuild unpublished v1 uploads before
switching the publisher. A catalog item can include `newer_sdk` and
`newer_version` when a newer build for that display requires newer firmware.
The download on that item stays compatible with the requesting phone.
