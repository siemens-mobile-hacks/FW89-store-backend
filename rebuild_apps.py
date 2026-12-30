#!/usr/bin/env python3
"""Build FW89's apps from its main branch and publish those that changed.

  rebuild_apps.py [--dry-run] [--ref main] [--fw89 ../FW89] [--telegram ../fw89-telegram | --no-telegram]
                  [--app TRUSTED_REPO] [--package OTHER.pkg89]

Builds in checkouts of its own under .build/, from commits only: uncommitted work never gets into the
store. The one optional local file it takes is Telegram's .env, whose API ID and hash the store's package has
built in. An app counts as changed if its contents or its listing in
fw89.json or listings/apps.toml did. Everything else in uploads/apps/ stays, and so do the firmware releases.
"""
import argparse
import fcntl
import json
import os
import shutil
import subprocess
import sys
from pathlib import Path

import prepare_apps
from publish import publish

HERE = Path(__file__).resolve().parent
BUILD = HERE / '.build'


def run(*command, cwd):
    print('+', *command, flush=True)
    subprocess.run([str(c) for c in command], cwd=cwd, check=True)


def output(*command, cwd):
    return subprocess.run(command, cwd=cwd, check=True, capture_output=True, text=True).stdout.strip()


def checkout(repo, ref):
    """A worktree of FW89 at REF. It stays for the next run, which then builds only what changed."""
    tree = BUILD / 'FW89'
    commit = output('git', 'rev-parse', '--verify', ref + '^{commit}', cwd=repo)
    if not tree.exists():
        run('git', 'worktree', 'prune', cwd=repo)
        run('git', 'worktree', 'add', '--detach', tree, commit, cwd=repo)
    elif output('git', 'status', '--porcelain', '--untracked-files=no', '--ignore-submodules=none', cwd=tree):
        raise ValueError(f'{tree} has changes. It is only for this script: remove them first')
    run('git', 'checkout', '--quiet', '--detach', commit, cwd=tree)
    run('scripts/worktree-setup.sh', cwd=tree)
    print('FW89', output('git', 'log', '-1', '--format=%h %cs %s', cwd=tree), flush=True)
    return tree


def build(fw89):
    """The images side by side, as FW89's tools/kit.py builds them."""
    jobs = {}
    for platform in prepare_apps.PLATFORMS:
        path = BUILD / f'{platform}.log'
        print(f'Building {platform}, log in {path}', flush=True)
        with path.open('w') as log:
            jobs[platform] = subprocess.Popen(
                [sys.executable, 'tools/fw89.py', 'build', '--board', platform,
                 '-j', str(max(1, os.cpu_count() // len(prepare_apps.PLATFORMS)))],
                cwd=fw89, stdout=log, stderr=subprocess.STDOUT)
    failed = [platform for platform, job in jobs.items() if job.wait()]
    if failed:
        raise ValueError(f'{", ".join(failed)} did not build, see the log in {BUILD}')


def build_app(repo, fw89, folder, telegram=False):
    """Build only explicitly trusted checkouts. Their custom commands run as this user."""
    tree = BUILD / folder
    shutil.rmtree(tree, ignore_errors=True)
    run('git', 'clone', '--quiet', '--no-hardlinks', repo.resolve(), tree, cwd=BUILD)
    print(repo.name, output('git', 'log', '-1', '--format=%h %cs %s', cwd=tree), flush=True)
    if not (tree / 'fw89.json').is_file():
        raise ValueError(f'{repo}: missing fw89.json')
    if telegram and (repo / '.env').is_file():
        shutil.copyfile(repo / '.env', tree / '.env')
    run(sys.executable, fw89 / 'tools/sdk/fw89pkg.py', 'build', '.', '--sdk',
        fw89 / 'build/sgold2-240x320/sdk', cwd=tree)
    name = json.loads((tree / 'fw89.json').read_text())['name']
    return tree / f'{name}.pkg89'


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--fw89', type=Path, default=HERE.parent / 'FW89', help='the FW89 repository')
    parser.add_argument('--ref', default='main', help='the FW89 commit or branch to build')
    parser.add_argument('--telegram', type=Path, default=HERE.parent / 'fw89-telegram')
    parser.add_argument('--app', type=Path, action='append', default=[],
                        help='also build a trusted local Git repository with fw89.json')
    parser.add_argument('--no-telegram', action='store_true')
    parser.add_argument('--package', type=Path, action='append', default=[],
                        help='also offer this .pkg89, built elsewhere for all platforms')
    parser.add_argument('--dry-run', action='store_true', help='build, but only say what would change')
    a = parser.parse_args()
    BUILD.mkdir(exist_ok=True)
    with (BUILD / 'lock').open('w') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise ValueError('another rebuild_apps.py is running') from None
        fw89 = checkout(a.fw89, a.ref)
        build(fw89)
        packages = [p.resolve() for p in a.package]
        if not a.no_telegram:
            packages.append(build_app(a.telegram, fw89, 'telegram', telegram=True))
        for i, repo in enumerate(a.app):
            packages.append(build_app(repo, fw89, f'app-{i}'))
        if prepare_apps.update(fw89, packages, HERE / 'uploads/apps', a.dry_run) and not a.dry_run:
            firmware, apps = publish(HERE)
            print(f'Published {firmware} firmware updates and {apps} catalog packages')


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, KeyError, subprocess.CalledProcessError) as exc:
        sys.exit(f'rebuild_apps.py: {exc}')
