#!/usr/bin/env python3
"""Publish an upload directory as static FW89 feeds."""
import fcntl
import hashlib
import json
import re
import shutil
from datetime import date
import sys
from pathlib import Path
from tempfile import TemporaryDirectory

from archives import metadata
from catalog import enrich


def stage(source, work):
    path = work / ('upload' + source.suffix)
    shutil.copyfile(source, path)
    entry = metadata(path)
    with path.open('rb') as f:
        digest = hashlib.file_digest(f, 'sha256').hexdigest()
    target = work / (digest + source.suffix)
    path.replace(target)
    entry.update(size=target.stat().st_size, sha256=digest, url='/files/' + target.name)
    return entry


def write_feed(path, key, entries):
    data = {'schema': 1, key: entries}
    if key == 'apps':
        data['platforms'] = list(APP_PLATFORMS)
    path.write_text(json.dumps(data, ensure_ascii=False, separators=(',', ':')) + '\n',
                    encoding='utf-8')
    path.chmod(0o644)


# The SGOLD2 kit names and supported OTA targets in FW89/tools/kit.py.
BUILDS = {
    'sgold2-240x320': ('e71', 'el71'),
    'sgold2-132x176': ('s75', 's68'),
}
APP_PLATFORMS = (*BUILDS, 'sgold')
CHANNELS = ('stable', 'testing')
FOLDERS = (*CHANNELS, 'one-offs', 'apps')


def identify_build(update, path):
    for build, models in BUILDS.items():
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


def scan(folder, work):
    entries = []
    paths = sorted(p for p in folder.rglob('*') if p.suffix in ('.upd89', '.pkg89'))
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
        update['release'] = label
        bundle = packages.pop(path.with_name(path.stem + '_Apps.pkg89'), None)
        if bundle:
            update['apps'] = bundle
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
    write_feed(folder / 'latest.json', 'updates', latest)
    write_feed(folder / 'history.json', 'updates', releases)


def build(uploads, public, work):
    for path in uploads.iterdir():
        if path.name not in FOLDERS and (path.is_dir() or path.suffix in ('.upd89', '.pkg89')):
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
                   [r for r in tests if r['build'] == platform])
    count = len(tests)
    for channel in CHANNELS:
        releases = scan(uploads / channel, work)
        count += len(releases)
        for platform in BUILDS:
            channel_feeds(feeds / platform / channel,
                          [r for r in releases if r['build'] == platform])

    # Make downloads available before publishing references to them.
    for path in work.iterdir():
        if path.is_file():
            path.chmod(0o644)
            path.replace(public / 'files' / path.name)
    for path in feeds.rglob('*.json'):
        target = public / path.relative_to(work)
        target.parent.mkdir(parents=True, exist_ok=True)
        target.parent.chmod(0o755)
        path.replace(target)
    return count, len(apps)


def publish(root):
    uploads = root / 'uploads'
    public = root / 'public'
    for name in FOLDERS:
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
