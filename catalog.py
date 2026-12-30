"""Catalog metadata for a standalone FW89 package."""
import hashlib
import io
import json
import re
import struct
import zlib
from pathlib import Path
from zipfile import ZipFile

from vendor import elf32


def binary_fields(data):
    """The module manifest in a prelinked FW89APP3 record."""
    if len(data) < 208 or data[4:12] != b'FW89APP3':
        raise ValueError('invalid binary header')
    h = struct.unpack_from('<49I', data, 12)
    if (zlib.crc32(data[4:204]) != h[48] or not 4096 <= h[13] <= h[2] <= h[1] <= 8 << 20
            or len(data) != h[2] - 1020 + h[19]*8 or h[22] < 1280 or h[22] + h[23] > h[13]):
        raise ValueError('invalid binary metadata')
    at = h[22] - 1020
    return elf32.records(data[at:at + h[23]]), h


def module_info(z, members):
    """Use the first UI module's entry symbol, as in FW89 sdk/src/store.c."""
    for member in members:
        if member.endswith('.bin'):
            data = z.read(member)
            fields, h = binary_fields(data)
            info = dict(fields)
            if info.get('kind') != 'ui':
                continue
            if h[10] < 3 and 'fw89_app_def:1' in info.get('abi', '').split(','):
                at = h[(13, 15, 16)[h[10]]] - 1020 + h[19]*8 + h[11] + 12
                if at + 2 <= len(data):
                    icon = struct.unpack_from('<H', data, at)[0] & 0x3ff
                    if icon < 100:
                        info.setdefault('icon', icon)
            return info
        if not member.endswith('.elf'):
            continue
        data = z.read(member)
        if not data.startswith(b'\x7fELF'):
            continue
        elf = elf32.Elf(data)
        section = elf.section('.fw89.manifest')
        if not section:
            continue
        records = elf32.records(section.data)
        info = dict(records)
        if info.get('kind') != 'ui':
            continue
        # ARM fw89_app_def v1 starts with three pointers followed by uint16_t icon.
        symbol = elf.globals().get(info.get('entry'))
        if symbol and symbol.size >= 14 and 'fw89_app_def:1' in info.get('abi', '').split(','):
            body = elf.sections[symbol.shndx].data
            icon, = struct.unpack_from('<H', body, symbol.value + 12)
            if (icon & 0x3ff) < 100:
                info.setdefault('icon', icon & 0x3ff)
        return info
    return {}


def sdk_version(text):
    if not isinstance(text, str) or not re.fullmatch(r'[0-9]{1,5}\.[0-9]{1,5}', text):
        raise ValueError(f'expected an SDK version such as 0.90, got {text!r}')
    return tuple(int(x) for x in text.split('.'))


def sdk_minimum(z, records):
    """The oldest SDK that runs every module: what a module requires of the core, otherwise the
    SDK it was built with. None if no module says."""
    versions = [v for k, v in records if k == 'sdk-min']
    explicit = bool(versions)
    for key, member in records:
        if key == 'pkg':
            with ZipFile(io.BytesIO(z.read(member))) as inner:
                versions.append(sdk_minimum(inner, manifest(inner)))
        if key == 'bin':
            fields, _ = binary_fields(z.read(member))
        elif key == 'elf':
            data = z.read(member)
            section = data.startswith(b'\x7fELF') and elf32.Elf(data).section('.fw89.manifest')
            if not section:
                continue
            fields = elf32.records(section.data)
        else:
            continue
        needs = [v[len('core>='):] for k, v in fields
                 if k == 'requires' and v.startswith('core>=')]
        # Core requirements use module versions. The SDK feed uses major.minor.
        needs = [re.sub(r'^([0-9]+\.[0-9]+)\.0+$', r'\1', v) if '.' in v else v + '.0'
                 for v in needs]
        versions += needs + [v for k, v in fields if k == 'sdk-min']
        if not needs and not explicit and not any(k == 'sdk-min' for k, _ in fields):
            versions += [v for k, v in fields if k == 'sdk']
    return max(filter(None, versions), key=sdk_version, default=None)


def sdk_maximum(z, records):
    """The newest SDK the package declares, or the oldest of its packages' ones."""
    versions = [v for k, v in records if k == 'sdk-max']
    for key, member in records:
        if key == 'bin':
            fields, _ = binary_fields(z.read(member))
            versions += [v for k, v in fields if k == 'sdk-max']
        if key == 'elf':
            data = z.read(member)
            section = data.startswith(b'\x7fELF') and elf32.Elf(data).section('.fw89.manifest')
            if section:
                versions += [v for k, v in elf32.records(section.data) if k == 'sdk-max']
    for member in [v for k, v in records if k == 'pkg']:
        with ZipFile(io.BytesIO(z.read(member))) as inner:
            versions.append(sdk_maximum(inner, manifest(inner)))
    return min(filter(None, versions), key=sdk_version, default=None)


def manifest(z):
    return [line.split('=', 1) for line in z.read('manifest').decode('utf-8-sig').splitlines()]


def embedded(path, builds):
    with ZipFile(path) as z:
        records = manifest(z)
        info = module_info(z, [v for k, v in records if k in ('elf', 'bin')])
        for field in ('icon', 'description', 'platforms', 'platform', 'screens'):
            values = [v for k, v in records if k == field]
            if values:
                info[field] = ('\n' if field == 'description' else ',').join(values)
        platforms = info.get('platforms', info.get('platform'))
        screens = info.get('screens')
        result = dict(screens=[s.strip() for s in screens.split(',')] if screens else [],
                      icon=int(info.get('icon', 62)), description=info.get('description', ''),
                      platforms=[p.strip() for p in platforms.split(',')] if platforms else [],
                      sdk_min=sdk_minimum(z, records), sdk_max=sdk_maximum(z, records))
        if 'catalog.json' in z.namelist():
            apply_metadata(result, z.read('catalog.json'), 'catalog.json')
            validate(result, 'catalog.json', builds)
        return result


def screenshot(path, work):
    if path.is_symlink() or not path.is_file():
        raise ValueError(f'{path}: expected regular screenshot')
    data = path.read_bytes()
    if not data.startswith(b'\x89PNG\r\n\x1a\n'):
        raise ValueError(f'{path}: expected PNG')
    name = hashlib.sha256(data).hexdigest() + '.png'
    (work / name).write_bytes(data)
    return '/files/' + name


LANGUAGES = ('ru',)


def check_translations(translations, source):
    if (not isinstance(translations, dict) or translations.keys() - set(LANGUAGES)
            or any(not isinstance(t, dict) or t.keys() - {'title', 'description'}
                   or any(not isinstance(v, str) or not v.strip() for v in t.values())
                   for t in translations.values())):
        raise ValueError(f'{source}: expected translations with a title and a description '
                         f'for {", ".join(LANGUAGES)}')


def apply_metadata(info, data, source):
    try:
        override = json.loads(data.decode('utf-8'))
    except (ValueError, RecursionError) as exc:
        raise ValueError(f'{source}: invalid catalog JSON: {exc}') from exc
    keys = set(info)
    if 'translations' in info:
        keys.update(('authors', 'license', 'categories', 'homepage'))
    if not isinstance(override, dict) or override.keys() - keys:
        raise ValueError(f'{source}: expected only {", ".join(sorted(keys))}')
    for key in ('license', 'homepage'):
        if key in override and not isinstance(override[key], str):
            raise ValueError(f'{source}: expected text for {key}')
    if 'categories' in override and (not isinstance(override['categories'], list)
            or any(not isinstance(c, str) for c in override['categories'])):
        raise ValueError(f'{source}: expected categories as a list of strings')
    if 'authors' in override and (not isinstance(override['authors'], list)
            or any(not isinstance(a, dict) or not a.get('name')
                   or a.keys() - {'name', 'email', 'homepage'}
                   or any(not isinstance(v, str) for v in a.values()) for a in override['authors'])):
        raise ValueError(f'{source}: expected named authors')
    info.update(override)


def validate(info, source, builds):
    platforms = info['platforms']
    if not isinstance(platforms, list) or any(not isinstance(p, str) or p not in builds for p in platforms):
        raise ValueError(f'{source}: unsupported platforms {platforms!r}')
    screens = info['screens']
    if not isinstance(screens, list) or any(
            s not in ('128x160', '130x130', '132x176', '240x320') for s in screens):
        raise ValueError(f'{source}: unsupported screens {screens!r}')
    if type(info['icon']) is not int or not 0 <= info['icon'] < 100:
        raise ValueError(f'{source}: expected a numeric FW89 icon')
    limits = [sdk_version(info[k]) for k in ('sdk_min', 'sdk_max') if info[k] is not None]
    if limits != sorted(limits):
        raise ValueError(f'{source}: sdk_min is newer than sdk_max')
    if not isinstance(info['description'], str):
        raise ValueError(f'{source}: expected a description string')


def enrich(app, source, work, builds):
    package = work / Path(app['url']).name
    info = dict(embedded(package, builds), translations={})
    sidecar = source.with_suffix('.json')
    if sidecar.exists():
        apply_metadata(info, sidecar.read_bytes(), sidecar)
    validate(info, source, builds)
    check_translations(info['translations'], source)
    folder = source.with_suffix('.screenshots')
    if folder.is_symlink():
        raise ValueError(f'{folder}: expected regular directory')
    app.update(info, screenshots=[screenshot(p, work) for p in sorted(folder.glob('*.png'))])
