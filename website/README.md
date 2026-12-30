# Website

Static pages in English (`/`) and Russian (`/ru/`) are generated into `public/site/`
by the [website publisher](../src/Publishing/Website.php).

| File | What it holds |
| --- | --- |
| `strings.toml` | Every text, both languages side by side |
| `phones.json` | The phones: screen, flash size, install group, regions to restore, whether tried on a real phone |
| `layout.html`, `pages/` | Templates. `{{section.key}}` is a text from `strings.toml` |
| `static/site.js` | Fills the pages from `/v1/firmware.json` and `/v1/apps` for the chosen phone |
| `static/style.css`, `static/fonts/`, `static/img/` | Look. Fonts and colours are those of FW89's 240x320 build |
| `static/icons.svg` | The icons of the app catalog by their `FW89_ICON_*` number |

Run these commands from the backend checkout after editing the website. The tests
check translations, template placeholders and phone coverage. Caddy applies a strict
Content Security Policy that allows only same-origin assets and external scripts.

```sh
docker compose -f compose.local.yml run --rm --build test
docker compose -f compose.local.yml run --rm --build cli store:publish
```

`group` in `phones.json` is for SGOLD: `a` has room for all apps in the install files, `b` gets only
Agave and FFmpeg there, so its owner installs `_Apps.pkg89` and `_Java.pkg89` on the phone.
`restore` is what the install overwrites, as address and size, in the order to write it back.

A new language needs a column in `strings.toml`, support in `Website`, `Listing` and
`Search`, a link in `layout.html`, routing in `Caddyfile` and localized pictures.

## Sources

- Fonts: Noto Sans, SIL Open Font License 1.1 (`static/fonts/OFL-NotoSans.txt`), cut down to the
  letters the site needs. The narrow one has digits only.
- Icons: Phosphor Icons 2.1.1 bold, MIT License (`static/icons.LICENSE`).
- Album art in `music-*.png`: "Directionless EP" by Broke For Free, CC BY 3.0. Keep the credit.
- V_KLay pictures: V_KLay itself, running in Wine.

## Browser regression test

With the generated site running locally and Playwright for Node.js and its Chromium
installed, run the following from the store checkout. Set `CHROMIUM` to use a local
browser executable. The test supplies two sample builds in the browser and simulates
a failed catalog request. It works with an empty store and writes no uploads.

```sh
node tests/browser.cjs http://127.0.0.1:8089
```
