# fw89-swouta

Public firmware and app downloads for FW89 at https://fw89-store.siepatch.dev.
A Python 3.11+ script on the host reads the ZIP manifests, validates the uploads
and generates files for nginx. There is no database. Phones can
send their logs, which stay private ([Phone logs](#phone-logs)).

## Deploy

Point the hostname at the Docker host. Start [perk11/nginx-proxy](https://github.com/perk11/nginx-proxy)
and its Let's Encrypt companion as described in that project's README. They use
the external Docker network `nginx-proxy` and handle TLS on ports 80 and 443.
This service exposes no host ports.

```sh
cp .env.example .env
# Set LETSENCRYPT_EMAIL in .env to your address.
./publish.py
mkdir -m 700 logs
docker compose up -d --build
curl -fsS https://fw89-store.siepatch.dev/v1/apps
```

Run the first publish as the account that will maintain the uploads. Run
`python3 -m unittest` to run the tests in temporary directories.

## Publishing

Upload over SSH to the project directory. Finish all transfers before running
`./publish.py`. For transfers that may overlap a publish, upload with a `.part`
suffix and rename when complete. Only trusted maintainers should have write access.
The web container mounts only the generated output and its configuration, read-only.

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
  testing/2026-12-22-01/
    FW89-bbbbbbb_S75_S68.upd89
  one-offs/
    bluetooth-fix.upd89
  apps/
    documents.pkg89
```

Use one folder per release under `stable/` or `testing/`, named
`YYYY-MM-DD-NN` with a two-digit sequence for releases on the same day.
The highest folder name wins independently for each shared build, regardless
of file timestamps. Each folder can contain one update per shared build.
To promote a release, copy its folder from testing to stable and publish.

For a **public one-off test**, copy a file straight into `uploads/one-offs/`
or use a named subfolder there. For example, from your development machine,
assuming the project lives in the deployment user's home directory.

```sh
scp bluetooth-fix.upd89 user@fw89-store.siepatch.dev:fw89-swouta/uploads/one-offs/
ssh user@fw89-store.siepatch.dev 'cd fw89-swouta && ./publish.py'
```

Keep each optional `_Apps.pkg89` beside its matching firmware with the same
filename stem as produced by FW89's `tools/kit.py`. An orphan bundle aborts
publication. The kit uses version 1.0 for different app bundles, so always
use the link from the selected firmware release. Standalone packages go in
`uploads/apps/`. Keep older packages under distinct paths to retain them.

## Phone logs

`POST /v1/logs` takes the ZIP that **App store → Upload logs** on the phone sends and
stores it as `logs/YYYYMMDD-HHMMSS-<random>.zip` (UTC). The answer is HTTP 200 with the
name as `id`. The logs can hold personal data such as the IMEI and SIM numbers: they are
readable by the owner of `logs/` only, the web container doesn't see them, and no URL
returns them. Fetch them over SSH.

- **Limits:** 2 MiB each, up to 5 at once and then one every 10 seconds per address, 500 MB in
  all. When that is full, new logs are refused with HTTP 507 and none are removed for them.
- **Kept for 30 days.** Each upload deletes older ones. `LOG_DAYS` in `.env` changes it.
- **Only ZIPs with files under `logs/`** are accepted. The server never unpacks them. Treat
  them as untrusted: anyone can send one.
- **Owner:** the service runs as user 1000. If another account owns `logs/`, set
  `LOGS_USER` to its `uid:gid` in `.env`.
- **nginx-proxy** in front has a limit of its own, 1 MB by default. Raise it for this
  host with `client_max_body_size 2m;` in its `vhost.d/fw89-store.siepatch.dev`.

```sh
curl --data-binary @logs.zip -H 'Content-Type: application/zip' https://fw89-store.siepatch.dev/v1/logs
```

## Firmware discovery

All endpoints use HTTPS at `fw89-store.siepatch.dev`. Each firmware feed
returns UTF-8 JSON with `schema` set to 1 and an `updates` array. Replace
`{platform}` with the shared build identifier.

| Platform | Phones |
| --- | --- |
| `sgold2-240x320` | E71, EL71 |
| `sgold2-132x176` | S75, S68 |

| Path | Result |
| --- | --- |
| `/v1/{platform}/stable/latest.json` | Latest stable release per supported model |
| `/v1/{platform}/stable/history.json` | All stable releases, newest folder first |
| `/v1/{platform}/testing/latest.json` | Latest testing release per supported model |
| `/v1/{platform}/testing/history.json` | All testing releases, newest folder first |
| `/v1/{platform}/one-offs.json` | Public test builds with their filenames |

Latest feeds normally contain a single shared release. If a newer build targets
only one phone, the feed also includes the previous release for the remaining
models. Each model appears at most once. History retains all target models.

Each update includes `release` (folder or one-off label), `build`, `models`,
`name`, `version`, `description`, `images`, `header_id`, `size`, `sha256`, `url`
and optionally `apps` with its matching bundle. Check that `models` includes
the lowercase phone model before offering an update. The publisher supports
SGOLD2 core updates at offset 0x80000. The header and manifest can restrict
a shared image to specific phones. S66 uses a different build.

Compare clean kit revisions for equality with the phone's commit. A different
Git hash by itself does not establish an upgrade.

## App catalog

The shared catalog uses a small Python service behind nginx. It reads the
generated index for each request. Publishing requires no service restart.

```sh
curl 'https://fw89-store.siepatch.dev/v1/apps?platform=sgold2-240x320&q=chat&page=1&limit=10'
```

All parameters are optional. `sdk` is the phone's SDK version such as `0.90`. The
result then has the newest version of each app that runs on it, and leaves out
apps with none. Without `sdk` it has the newest version of each app. `q` is a case-insensitive substring of the
package name, display title or description. `platform` selects compatible
packages, including unrestricted ones. Omit it to browse all platforms.
Builds of one app for different platforms are then separate entries.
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
| `sdk_min`, `sdk_max` | Oldest and newest SDK version it runs on, null if unlimited |
| `screenshots` | Ordered array of root-relative PNG URLs, empty if absent |
| `collection` | Whether the package bundles other packages |
| `url`, `size`, `sha256` | Root-relative download URL, bytes and digest |

### Versions of an app

Keep an app's older packages in `uploads/apps/` under distinct names, for example
`chat-1.0.pkg89` and `chat-1.1.pkg89`. Packages with the same `name` in their manifest
are versions of one app. A phone gets the highest `version` whose SDK limits include its
own SDK. If two uploads have the same version, the one with the higher minimum wins, so
one version can have builds for old and new SDKs.

The oldest SDK comes from the package itself, from each module's
`FW89_REQUIRES("core", "0.71")`. A module without one needs the SDK it was built with.
Declare it in apps that also run on older firmware, or phones with that firmware won't
see the new version. A collection needs what its most demanding module needs.

There is no newest SDK unless you set one. Set it on the old version when a new SDK
breaks it and there is no newer version yet, or phones get a package they refuse to
install. Both limits can be in the package's manifest (`sdk-min=0.71`, `sdk-max=0.89`,
written by `fw89pkg.py pkg --sdk-min 0.71 --sdk-max 0.89`) or in the JSON file below
(`sdk_min`, `sdk_max`), which has precedence.

SDK versions compare as numbers, so 0.100 is newer than 0.90.

### Adding app metadata

The package alone is enough. The publisher reads the first UI module's
`fw89_app_def` v1 icon from the ARM ELF without running it. The fallback is
FW89_ICON_SQUARES_FOUR (62). The catalog also accepts `description`, numeric
`icon` and comma-separated `platforms` in the ELF or package manifest, with
package fields taking precedence. These are optional catalog conventions.
The current SDK does not emit all of them.

To supply missing fields or override them, add a JSON file with the same
stem. All keys are optional. To add screenshots, use numbered PNGs in a
matching directory. The publisher sorts them by filename.

```text
uploads/apps/
  chat.pkg89
  chat.json
  chat.screenshots/
    01.png
    02.png
```

```json
{
  "description": "Group and private messages.",
  "platforms": ["sgold2-240x320"],
  "sdk_max": "0.89"
}
```

Run `./publish.py` after changing any files. Unknown platforms abort the
refresh. A package without restrictions is listed for both platforms, so
set `platforms` explicitly for platform-specific builds.

The bundled ELF reader in `vendor/elf32.py` comes from FW89's
`tools/sdk/elf32.py` at 846ec2302 under the MIT license in `vendor/LICENSE`.
