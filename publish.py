#!/usr/bin/env python3
"""Publish an upload directory as static FW89 feeds."""
import fcntl
import hashlib
import json
import re
import shutil
import zipfile
from datetime import date
import sys
from pathlib import Path
from tempfile import TemporaryDirectory

import releases
import website
from archives import metadata
from catalog import enrich


def stage(source, work):
    path = work / ('upload' + source.suffix)
    shutil.copyfile(source, path)
    entry = metadata(path)
    entry.update(keep(path, work))
    return entry


def keep(path, work):
    """Moves a checked file to its public name."""
    with path.open('rb') as f:
        digest = hashlib.file_digest(f, 'sha256').hexdigest()
    target = work / (digest + path.suffix)
    path.replace(target)
    return dict(size=target.stat().st_size, sha256=digest, url='/files/' + target.name)


def write_feed(path, key, entries):
    data = {'schema': 1, key: entries}
    if key == 'apps':
        data['platforms'] = list(APP_PLATFORMS)
    path.write_text(json.dumps(data, ensure_ascii=False, separators=(',', ':')) + '\n',
                    encoding='utf-8')
    path.chmod(0o644)


# The images and their phones in FW89/tools/targets.py.
BUILDS = {
    'sgold2-240x320': ('e71', 'el71'),
    'sgold2-132x176': ('s75', 's68', 'c81'),
    'sgold': ('s66', 's65', 'sp65', 'cx65', 'cx70', 'm65', 'c65', 'c6v', 'c72', 'sl65', 'c75', 'me75',
              'cf75', 'cx75', 'm75', 'sk65'),
}
APP_PLATFORMS = tuple(BUILDS)
CHANNELS = ('stable', 'testing')
FOLDERS = (*CHANNELS, 'one-offs', 'apps')


def identify_build(update, path):
    if update.pop('layouts'):
        # One file for every SGOLD phone. The phone compares the flash layouts itself.
        if update['header_id'] != 's66full':
            raise ValueError(f'{path}: unsupported or conflicting image targets')
        update.update(build='sgold', models=list(BUILDS['sgold']))
        return
    for build, models in BUILDS.items():
        if build == 'sgold':
            continue
        image = build.split('-')[1]
        matches = []
        for model in models:
            valid = {model, image}
            if update['header_id'] not in valid:
                continue
            if update['images'] and valid.isdisjoint(update['images']):
                continue
            matches.append(model)
        if matches:
            update['build'] = build
            update['models'] = matches
            return
    raise ValueError(f'{path}: unsupported or conflicting image targets')


# The kit's files for a cable flasher: the end of the name, and the update's part they start with.
# The core and the apps area as separate files are left out, as the Full file holds both.
FLASHER = {
    'full': (r'_Full_From_0008\.bin', 0x80000),
    'firmware': (r'_Firmware_From_0084\.bin', 0x840000),
    'apps': (r'_(?:Apps|Agave-FFmpeg)-only_(?P<phones>[A-Z0-9-]+)_From_(?:0100|00E0)\.bin', None),
}
START = r'FW89_SGOLD_Start-[0-9]+_From_0008\.bin'
# Packages for the phone beside the bundle. The rest of the kit's packages are in the app catalog.
EXTRAS = {'java': '_Java.pkg89'}
KIT_EXTRAS = ('_SSH_server.pkg89', '_Extra_video_codecs.pkg89')


def number(folder):
    """The release's number from its VERSION file. Without one a release goes by its folder."""
    path = folder / 'VERSION'
    if not path.exists():
        return None
    text = path.read_text('utf-8').strip()
    if not re.fullmatch(r'[0-9]+\.[0-9]+\.[0-9]+', text):
        raise ValueError(f'{path}: expected MAJOR.MINOR.PATCH')
    return text


def public_name(name, update):
    """The kit names files after the commit. A numbered release has its number there."""
    return name.replace('FW89-' + update['version'], 'FW89-' + update['site']['number'], 1) \
        if update['site']['number'] else name


def flasher_file(path, kind, part, update_path, phones):
    address = int(re.search(r'_From_([0-9A-F]{4})\.bin$', path.name)[1], 16) << 16
    data = path.read_bytes()
    size = len(data)
    if not size or size % 0x10000 or address + size > 64 << 20:
        raise ValueError(f'{path}: expected whole 64 KiB blocks that fit the flash')
    if part is not None:
        with zipfile.ZipFile(update_path) as z:
            members = dict(line.split(':', 1)[1].split(None, 1)[::-1]
                           for line in z.read('manifest').decode('utf-8-sig').splitlines()
                           if line.lower().startswith('file:'))
            member, = [m for m, at in members.items() if int(at, 0) == part]
            if not data.startswith(z.read(member)):
                raise ValueError(f'{path}: another build than {update_path.name}')
    return dict(kind=kind, name=path.name, address=address, size=size, phones=phones), data


def flasher_files(update_path, update, work):
    """The install files beside an update, in the order they are written, and the one ZIP that
    offers them. The flashers take the address from the .bin's name, which a ZIP keeps."""
    found = []
    for kind, (pattern, part) in FLASHER.items():
        for path in sorted(update_path.parent.glob(update_path.stem + '_*.bin')):
            match = re.fullmatch(re.escape(update_path.stem) + pattern, path.name)
            if not match:
                continue
            phones = match.groupdict().get('phones')
            phones = phones.lower().split('-') if phones else update['models']
            if set(phones) - set(update['models']):
                raise ValueError(f'{path}: unknown phones in the name')
            found.append(flasher_file(path, kind, part, update_path, phones))
    if update['build'] == 'sgold' and found:
        starts = [p for p in update_path.parent.glob('*.bin') if re.fullmatch(START, p.name)]
        if len(starts) != 1:
            raise ValueError(f'{update_path}: expected one SGOLD Start file beside the install files')
        found.append(flasher_file(starts[0], 'start', 0x80000, update_path, update['models']))
        for phone in update['models']:
            kinds = [f['kind'] for f, _ in found if phone in f['phones']]
            if kinds != ['firmware', 'apps', 'start']:
                raise ValueError(f'{update_path}: {phone} needs a firmware, an apps and a Start file, '
                                 f'found {kinds}')
    if not found:
        return [], None
    archive = work / 'upload.zip'
    with zipfile.ZipFile(archive, 'w') as z:
        for file, data in found:
            file['name'] = public_name(file['name'], update)
            # Fixed dates: publishing again makes the same file.
            info = zipfile.ZipInfo(file['name'], (2026, 1, 1, 0, 0, 0))
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = 0o644 << 16
            z.writestr(info, data)
    name = public_name(update_path.stem + '_Install.zip', update)
    return [f for f, _ in found], download('install', name, keep(archive, work))


def scan(folder, work):
    entries = []
    paths = sorted(p for p in folder.rglob('*') if p.suffix in ('.upd89', '.pkg89')
                   and not (folder.name in CHANNELS and p.parent.name == 'packages'
                            and re.fullmatch('[0-9a-f]{64}', p.stem)))
    packages = {}
    for path in paths:
        if path.is_symlink() or not path.is_file():
            raise ValueError(f'{path}: expected a regular file')
        try:
            packages[path] = stage(path, work)
            if folder.name == 'apps' and path.suffix == '.pkg89':
                enrich(packages[path], path, work, APP_PLATFORMS)
        except Exception as exc:
            raise ValueError(f'{path}: {exc}') from exc

    for path in paths:
        if path.suffix != '.upd89':
            continue
        if folder.name == 'apps':
            raise ValueError(f'{path}: put firmware under a firmware feed')
        update = packages.pop(path)
        # What the website shows and the phones' feeds leave out.
        site = update['site'] = dict(packages=[], number=None)
        identify_build(update, path)
        label = path.parent.name
        if folder.name == 'one-offs' and path.parent == folder:
            label = path.stem
        elif path.parent.parent != folder:
            raise ValueError(f'{path}: expected one release folder under {folder}')
        if folder.name in CHANNELS:
            if not re.fullmatch(r'[0-9]{4}-[0-9]{2}-[0-9]{2}-[0-9]{2}', label):
                raise ValueError(f'{path}: expected YYYY-MM-DD-NN')
            date.fromisoformat(label[:10])
            site['number'] = number(path.parent)
        update['release'] = label
        plan = path.with_suffix('.release.json')
        if plan.exists():
            if folder.name not in CHANNELS or update['models'] != list(BUILDS[update['build']]):
                raise ValueError(f'{plan}: expected a full-platform stable or testing release')
            site['plan'] = releases.inspect(plan, update, folder.name, work)
        site['name'] = public_name(path.name, update)
        site['files'], site['zip'] = flasher_files(path, update, work)
        bundle = packages.pop(path.with_name(path.stem + '_Apps.pkg89'), None)
        if bundle:
            update['apps'] = bundle
            site['packages'].append(download('apps', public_name(path.stem + '_Apps.pkg89', update), bundle))
        for kind, suffix in EXTRAS.items():
            extra = packages.pop(path.with_name(path.stem + suffix), None)
            if extra:
                site['packages'].append(download(kind, public_name(path.stem + suffix, update), extra))
        for suffix in KIT_EXTRAS:
            packages.pop(path.with_name(path.stem + suffix), None)
        if folder.name == 'one-offs':
            update['filename'] = path.name
        entries.append(update)

    for path in packages:
        if path.name.endswith('_Apps.pkg89'):
            raise ValueError(f'{path}: missing matching .upd89')
        if folder.name != 'apps':
            raise ValueError(f'{path}: put standalone packages in apps/')
    if folder.name == 'apps':
        return sorted(packages.values(), key=lambda app: app['title'].casefold())
    return sorted(entries, key=lambda r: r['release'], reverse=True)


def download(kind, name, entry):
    return dict(kind=kind, name=name, size=entry['size'], sha256=entry['sha256'], url=entry['url'])


def phone_entry(update):
    """The phone shows RELEASE as the title and compares VERSION with its own commit."""
    entry = {k: v for k, v in update.items() if k != 'site'}
    entry['release'] = update['site']['number'] or update['release']
    return entry


def site_entry(update, channel):
    site = update['site']
    return dict(channel=channel, release=update['release'], number=site['number'], platform=update['build'],
                models=update['models'], version=update['version'], description=update['description'],
                update=download('update', site['name'], update), packages=site['packages'],
                files=site['files'], zip=site['zip'])


def channel_feeds(folder, releases):
    dates = set()
    latest = []
    covered = set()
    for release in releases:
        if release['release'] in dates:
            raise ValueError(f"duplicate {release['build']} in {release['release']}")
        dates.add(release['release'])
        # Releases arrive newest first. A model-specific update can leave
        # the other phone on this platform using an older shared release.
        models = [m for m in release['models'] if m not in covered]
        if models:
            latest.append(dict(release, models=models))
            covered.update(models)
    folder.mkdir()
    if releases and 'plan' in releases[0]['site']:
        (folder / 'release.json').write_bytes(releases[0]['site']['plan'])
    write_feed(folder / 'latest.json', 'updates', [phone_entry(r) for r in latest])
    write_feed(folder / 'history.json', 'updates', [phone_entry(r) for r in releases])


def build(uploads, public, work):
    for path in uploads.iterdir():
        if path.name not in (*FOLDERS, 'packages') and (path.is_dir() or path.suffix in ('.upd89', '.pkg89')):
            raise ValueError(f'{path}: expected one of {FOLDERS}')
    feeds = work / 'v1'
    feeds.mkdir()
    apps = scan(uploads / 'apps', work)
    write_feed(feeds / 'apps.json', 'apps', apps)
    tests = scan(uploads / 'one-offs', work)
    for platform in BUILDS:
        directory = feeds / platform
        directory.mkdir()
        write_feed(directory / 'one-offs.json', 'updates',
                   [phone_entry(r) for r in tests if r['build'] == platform])
    count = len(tests)
    site = [site_entry(r, 'one-offs') for r in tests]
    for channel in CHANNELS:
        releases = scan(uploads / channel, work)
        count += len(releases)
        site += [site_entry(r, channel) for r in releases]
        for platform in BUILDS:
            channel_feeds(feeds / platform / channel,
                          [r for r in releases if r['build'] == platform])

    write_feed(feeds / 'firmware.json', 'releases', site)
    website.build(work / 'site')

    # Make downloads available before publishing references to them.
    for path in work.iterdir():
        if path.is_file():
            target = public / 'files' / path.name
            if path.suffix == '.pkg89' and target.is_file():
                with target.open('rb') as f:
                    if hashlib.file_digest(f, 'sha256').hexdigest() == path.stem:
                        continue
            if path.stat().st_mode & 0o777 != 0o644:
                path.chmod(0o644)
            path.replace(target)
    # A page only refers to the files of its own build, so the pages come after them.
    pages = sorted((p for p in (work / 'site').rglob('*') if p.is_file()), key=lambda p: p.suffix == '.html')
    for platform in BUILDS:
        for channel in CHANNELS:
            plan = Path('v1') / platform / channel / 'release.json'
            if not (work / plan).exists():
                (public / plan).unlink(missing_ok=True)
    for path in [*feeds.rglob('*.json'), *pages]:
        target = public / path.relative_to(work)
        target.parent.mkdir(parents=True, exist_ok=True)
        for directory in target.relative_to(public).parents:
            (public / directory).chmod(0o755)
        path.chmod(0o644)
        path.replace(target)
    return count, len(apps)


def publish(root):
    uploads = root / 'uploads'
    public = root / 'public'
    for name in (*FOLDERS, 'packages'):
        (uploads / name).mkdir(parents=True, exist_ok=True)
    for directory in (public, public / 'files', public / 'v1'):
        directory.mkdir(exist_ok=True)
        directory.chmod(0o755)
    with (public / '.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        with TemporaryDirectory(dir=public) as temp:
            return build(uploads, public, Path(temp))


if __name__ == '__main__':
    try:
        counts = publish(Path(__file__).resolve().parent)
    except (ValueError, OSError) as exc:
        sys.exit(f'Publish failed: {exc}')
    print('Published %d firmware updates and %d catalog packages' % counts)
