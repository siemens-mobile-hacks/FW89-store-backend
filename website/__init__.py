"""The website's pages, made from templates (website/README.md). They are the same for every
release: their script reads the feeds that publish.py writes."""
import hashlib
import json
import re
import shutil
import tomllib
from pathlib import Path

HERE = Path(__file__).resolve().parent
LANGUAGES = ('en', 'ru')
PAGES = ('index', 'firmware', 'apps', 'app', 'install', 'logs', '404')
PLACEHOLDER = re.compile(r'\{\{\s*([a-z0-9_.]+)\s*\}\}')


def strings(language):
    """{'section.key': text}. Texts are trusted HTML, except js.* which the script inserts as text."""
    result = {}

    def walk(table, prefix):
        if table.keys() == set(LANGUAGES):
            result[prefix] = table[language]
            return
        for key, value in table.items():
            name = f'{prefix}.{key}' if prefix else key
            if not isinstance(value, dict):
                raise ValueError(f'website/strings.toml: {name} needs {" and ".join(LANGUAGES)}')
            walk(value, name)
    walk(tomllib.loads((HERE / 'strings.toml').read_text('utf-8')), '')
    return result


def render(text, values, source):
    def value(match):
        try:
            return values[match[1]]
        except KeyError:
            raise ValueError(f'{source}: no text for {match[1]}') from None
    return PLACEHOLDER.sub(value, text)


def build(out):
    static = sorted(p for p in (HERE / 'static').rglob('*') if p.is_file())
    version = hashlib.sha256(b''.join(p.read_bytes() for p in static)).hexdigest()[:12]
    shutil.copytree(HERE / 'static', out / 'static')
    layout = (HERE / 'layout.html').read_text('utf-8')
    phones = json.loads((HERE / 'phones.json').read_text('utf-8'))
    for language in LANGUAGES:
        texts = strings(language)
        script = {k[len('js.'):]: v for k, v in texts.items() if k.startswith('js.')}
        root = '' if language == 'en' else '/' + language
        folder = out / root.lstrip('/')
        folder.mkdir(exist_ok=True)
        for page in PAGES:
            path = '' if page == 'index' else page
            values = texts | dict(
                lang=language, root=root, version=version, page=page,
                title=texts[f'title.{page}'], about=texts[f'about.{page}'],
                url_en=f'/{path}', url_ru=f'/ru/{path}',
                data=json.dumps(dict(lang=language, root=root, page=page, text=script, phones=phones),
                                ensure_ascii=False).replace('<', '\\u003c'))
            for name in ('firmware', 'apps', 'install', 'logs'):
                here = page == name or (page, name) == ('app', 'apps')
                values[f'here.{name}'] = ' aria-current="page"' if here else ''
            for name in LANGUAGES:
                values[f'is.{name}'] = ' aria-current="true"' if name == language else ''
            source = f'website/pages/{page}.html'
            values['body'] = render((HERE / 'pages' / f'{page}.html').read_text('utf-8'), values, source)
            (folder / f'{page}.html').write_text(render(layout, values, 'website/layout.html'), 'utf-8')
