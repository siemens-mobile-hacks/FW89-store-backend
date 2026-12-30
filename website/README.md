# Website

Static pages in English (`/`) and Russian (`/ru/`), made by `publish.py` with
[`__init__.py`](__init__.py) into `public/site/`. There is no build step or package manager.

| File | What it holds |
| --- | --- |
| `strings.toml` | Every text, both languages side by side |
| `phones.json` | The phones: screen, flash size, install group, regions to restore, whether tried on a real phone |
| `layout.html`, `pages/` | Templates. `{{section.key}}` is a text from `strings.toml` |
| `static/site.js` | Fills the pages from `/v1/firmware.json` and `/v1/apps` for the chosen phone |
| `static/style.css`, `static/fonts/`, `static/img/` | Look. Fonts and colours are those of FW89's 240x320 build |
| `static/icons.svg` | The icons of the app catalog by their `FW89_ICON_*` number |

After a change run `../publish.py` and `python3 -m unittest` in the parent folder. The tests fail
for a text without a translation, an unused or missing text, and a phone that `publish.py` doesn't
know. nginx sends a strict Content-Security-Policy: no inline scripts, styles or outside files.

`group` in `phones.json` is for SGOLD: `a` has room for all apps in the install files, `b` gets only
Agave and FFmpeg there, so its owner installs `_Apps.pkg89` and `_Java.pkg89` on the phone.
`restore` is what the install overwrites, as address and size, in the order to write it back.

A new language needs a column in `strings.toml`, its code in `LANGUAGES` here and in `catalog.py`
and `api.py`, a link in `layout.html`, a location in `default.conf`, and pictures `*-<code>.png`.

## Sources

- Fonts: Noto Sans, SIL Open Font License 1.1 (`static/fonts/OFL-NotoSans.txt`), cut down to the
  letters the site needs. The narrow one has digits only.
- Icons: Phosphor Icons 2.1.1 bold, MIT License (`static/icons.LICENSE`).
- Album art in `music-*.png`: "Directionless EP" by Broke For Free, CC BY 3.0. Keep the credit.
- V_KLay pictures: V_KLay itself, running in Wine.
