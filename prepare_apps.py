#!/usr/bin/env python3
"""Prepare the packages of an FW89 build for the store.

  prepare_apps.py --fw89 ../FW89 [--package telegram.pkg89 ...] [--out uploads/apps]

FW89 is a clean checkout whose three shared images are built, for example by its tools/kit.py
--flasher-only. Each package goes to OUT once per platform, with its description, translation and
screenshots from fw89.json or listings/apps.toml, but only if its contents or its listing changed. --package adds
one that is built elsewhere. Other versions in OUT stay, and so do builds for older SDKs. Look at the
result and then run publish.py. rebuild_apps.py does all of it, the build included.
"""
import argparse
import io
import json
import re
import shutil
import subprocess
import sys
import tempfile
import tomllib
from pathlib import Path
from zipfile import ZipFile

import catalog
from vendor import elf32

HERE = Path(__file__).resolve().parent
# The platform's screenshots: FW89's reference board and its screen.
PLATFORMS = {'sgold2-240x320': ('el71', '240x320'), 'sgold2-132x176': ('s75', '132x176'),
             'sgold': ('s75', '132x176')}


def packed(source, tool, work):
    """SOURCE as a .pkg89: a build has its single-module packages as a bare .elf or .so."""
    if source.suffix == '.pkg89':
        return source
    text = subprocess.run([sys.executable, tool, 'info', source], check=True, capture_output=True, text=True).stdout
    info = dict(re.findall(r'^(name|version|title): (.+)$', text, re.M))
    out = work / (source.stem + '.pkg89')
    subprocess.run([sys.executable, tool, 'pkg', '-o', out, '--name', info['name'], '--version', info['version'],
                    source], check=True, stdout=subprocess.DEVNULL)
    return out


def screenshots(patterns, fw89, platform):
    board, screen = PLATFORMS[platform]
    for pattern in patterns:
        name = pattern.format(b=board, s=screen)
        for path in (HERE / 'listings/screenshots' / name, fw89 / name):
            if path.is_file():
                yield path
                break


def project_listing(source, fw89, platform):
    """Prefer the source project's listing. A firmware app refers to the FW89 tree."""
    name = source.stem
    paths = [(source.parent / 'fw89.json', source.parent),
             (fw89 / 'apps' / name / 'fw89.json', fw89),
             (fw89 / 'apps/organizer' / name / 'fw89.json', fw89)]
    if name == 'agave':
        paths.append((fw89 / 'third_party/fw89-agave/fw89.json', fw89 / 'third_party/fw89-agave'))
    for path, root in paths:
        if not path.is_file():
            continue
        obj = json.loads(path.read_text('utf-8'))
        if obj.get('schema') != 1 or obj.get('name') != name:
            raise ValueError(f'{path}: expected schema 1 and name {name}')
        platforms = obj.get('platforms', [])
        if platforms and platform not in platforms:
            return {'not_on': [platform]}
        listing = {k: obj[k] for k in ('icon', 'screens', 'authors', 'license', 'homepage', 'categories')
                   if k in obj}
        listing['translations'] = {}
        for key in ('title', 'description'):
            value = obj.get(key, '')
            values = value if isinstance(value, dict) else {'en': value}
            if key == 'description':
                listing[key] = values['en']
            for lang, text in values.items():
                if lang in catalog.LANGUAGES:
                    listing['translations'].setdefault(lang, {})[key] = text
        shots = obj.get('screenshots', [])
        if isinstance(shots, dict):
            shots = shots.get(PLATFORMS[platform][1], shots.get('all', []))
        files = []
        for shot in shots:
            file = (root / shot).resolve()
            if (Path(shot).is_absolute() or not file.is_relative_to(root.resolve())
                    or not file.is_file() or not file.read_bytes().startswith(b'\x89PNG\r\n\x1a\n')):
                raise ValueError(f'{path}: invalid screenshot {shot}')
            files.append(file)
        return {'metadata': listing, 'pictures': files, 'version': obj['version']}
    return None


def module(data):
    """An ELF by its sections, as another length of the version moves the offsets in the file."""
    result = []
    for s in elf32.Elf(data).sections:
        body = s.data
        if s.name == '.fw89.manifest':
            body = re.sub(rb'(^|\0)(sdk|version)=[0-9.]+(?=\0)', rb'\1\2=', body)
        # Without file contents, as .bss, the size is all there is.
        result.append((s.name, s.type, s.flags, s.align, s.link, s.info, body or s.size))
    return result


def contents(package):
    """What a package holds, without the ZIP's own dates. A module says which SDK it was built with.
    That alone is no update, as the older build runs on a newer SDK too. Nor is another version number
    without any other change."""
    result = {}
    with ZipFile(package) as z:
        for member in z.namelist():
            data = z.read(member)
            if member.endswith('.pkg89'):
                result[member] = contents(io.BytesIO(data))
            elif data.startswith(b'\x7fELF'):
                result[member] = module(data)
            else:
                if member == 'manifest':
                    data = re.sub(rb'(?m)^version=.*$', b'version=', data)
                result[member] = data
    return result


def describe(package):
    with ZipFile(package) as z:
        records = catalog.manifest(z)
        return dict(records)['name'], dict(records)['version'], catalog.sdk_minimum(z, records)


def uploads(out, name, platform):
    """The app's packages in OUT for PLATFORM, as (version, SDK, path), oldest first."""
    pattern = re.compile(re.escape(name) + r'-([0-9.]+)-' + re.escape(platform) + r'-sdk([0-9.]+)')
    found = [(m[1], m[2], p) for p in out.glob('*.pkg89') if (m := pattern.fullmatch(p.stem))]
    return sorted(found, key=lambda f: [[int(x) for x in v.split('.')] for v in f[:2]])


def pictures(folder):
    return [p.read_bytes() for p in sorted(folder.glob('*.png'))]


def prepare(package, listing, platform, fw89, out, dry_run):
    """Brings one app's upload up to date. Returns what changed, or None."""
    name, version, sdk = describe(package)
    if 'version' in listing and listing['version'] != version:
        raise ValueError(f'{package}: version differs from fw89.json')
    # A build for a newer SDK goes beside the older one, which phones with older firmware still need.
    target = out / f'{name}-{version}-{platform}-sdk{sdk}.pkg89'
    new = contents(package)
    present = uploads(out, name, platform)
    if present and contents(present[-1][2]) == new:
        old, _, target = present[-1]
        change = None
        if old != version:
            print(f'{platform}: {name}: version {version} is the same as {old} but for the number, not published')
    else:
        if target.exists():
            raise ValueError(f'{target}: package contents changed. Increase the application version')
        if not present:
            change = f'new app, version {version}'
        elif version in [v for v, _, _ in present]:
            change = f'changed, but still version {version}'
        else:
            change = f'updated from version {present[-1][0]} to {version}'
        if not dry_run:
            shutil.copyfile(package, target)

    if 'metadata' in listing:
        sidecar = dict(listing['metadata'], platforms=[platform])
        files = listing['pictures']
    else:
        sidecar = dict(description=listing['en'], platforms=[platform],
                       translations=dict(ru=dict(title=listing['ru_title'], description=listing['ru'])))
        if 'icon' in listing:
            sidecar['icon'] = listing['icon']
        files = screenshots(listing.get('screenshots', ()), fw89, platform)
    text = json.dumps(sidecar, ensure_ascii=False, indent=2) + '\n'
    path, folder = target.with_suffix('.json'), target.with_suffix('.screenshots')
    shots = [p.read_bytes() for p in files]
    if not path.exists() or path.read_text('utf-8') != text or pictures(folder) != shots:
        change = change or 'new listing'
        if not dry_run:
            path.write_text(text, 'utf-8')
            shutil.rmtree(folder, ignore_errors=True)
            if shots:
                folder.mkdir()
            for n, data in enumerate(shots, 1):
                (folder / f'{n:02}.png').write_bytes(data)
    return change


def update(fw89, packages, out, dry_run=False):
    """Brings OUT up to date with a built FW89 checkout. Returns how many uploads changed."""
    listings = tomllib.loads((HERE / 'listings/apps.toml').read_text('utf-8'))
    tool = fw89 / 'tools/sdk/fw89pkg.py'
    out.mkdir(parents=True, exist_ok=True)
    changed = same = 0
    for platform in PLATFORMS:
        built = fw89 / 'build' / platform / 'packages'
        names = (built / 'packages.txt').read_text().split()
        # Built but not preinstalled on SGOLD.
        extra = ('cjkfont.so', 'ffmpeg-extra.pkg89', 'ssh.pkg89') if platform == 'sgold' else ()
        sources = {built / n for n in (*names, *extra)} | set(packages)
        if len({s.stem for s in sources}) != len(sources):
            raise ValueError(f'{platform}: duplicate package names in build inputs')
        resolved = {s: project_listing(s, fw89, platform) or listings.get(s.stem) for s in sources}
        unknown = sorted(s.name for s in sources if resolved[s] is None)
        if unknown:
            raise ValueError(f'no listing in listings/apps.toml for {", ".join(unknown)}')
        others = {p for p in built.iterdir() if p.suffix in ('.elf', '.so', '.pkg89')} - sources
        if others:
            print(f'{platform}: built, but not one of its default packages, so left out: '
                  + ', '.join(sorted(p.name for p in others)))
        offered = set()
        with tempfile.TemporaryDirectory() as work:
            for source in sorted(sources, key=lambda s: s.stem):
                listing = resolved[source]
                if platform in listing.get('not_on', ()):
                    continue
                package = packed(source, tool, Path(work))
                offered.add(describe(package)[0])
                change = prepare(package, listing, platform, fw89, out, dry_run)
                if change:
                    changed += 1
                    print(f'{platform}: {source.stem}: {change}')
                else:
                    same += 1
        gone = {p.name.rsplit(f'-{platform}-sdk', 1)[0].rpartition('-')[0]
                for p in out.glob(f'*-{platform}-sdk*.pkg89')} - offered
        if gone:
            print(f'{platform}: in the store but not built now, left as they are: {", ".join(sorted(gone))}')
    print(f'{changed} to change, {same} up to date' if dry_run else f'{changed} changed, {same} up to date')
    return changed


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--fw89', type=Path, required=True)
    parser.add_argument('--package', type=Path, action='append', default=[])
    parser.add_argument('--out', type=Path, default=HERE / 'uploads/apps')
    parser.add_argument('--dry-run', action='store_true', help='only say what would change')
    a = parser.parse_args()
    update(a.fw89, a.package, a.out, a.dry_run)


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, KeyError, subprocess.CalledProcessError) as exc:
        sys.exit(f'prepare_apps.py: {exc}')
