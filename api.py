"""Read-only WSGI catalog API. The publisher replaces the index atomically."""
import json
import os
import re
from pathlib import Path
from urllib.parse import parse_qs

INDEX = Path(os.environ.get('APP_INDEX', '/srv/fw89/v1/apps.json'))


def numbers(version):
    parts = [int(x) for x in version.split('.')]
    return parts + [0] * (3 - len(parts))


def runs_on(app, sdk):
    low, high = app.get('sdk_min'), app.get('sdk_max')
    return (not low or numbers(low) <= sdk) and (not high or sdk <= numbers(high))


def available(apps, platform, sdk, screen=None):
    """The newest version of each package that runs on the platform and SDK. Without a platform,
    builds of one package for different platforms are separate entries."""
    best = {}
    for app in apps:
        if platform and app['platforms'] and platform not in app['platforms']:
            continue
        if screen and app.get('screens') and screen not in app['screens']:
            continue
        if sdk and not runs_on(app, sdk):
            continue
        key = app['name'], () if platform else tuple(sorted(app['platforms']))
        rank = numbers(app['version']), numbers(app.get('sdk_min') or '0')
        if key not in best or rank > best[key][0]:
            best[key] = rank, app
    chosen = {id(app) for _, app in best.values()}
    return [app for app in apps if id(app) in chosen]


def listing(app, language):
    """The entry as answered: phones never see the translations, and their answer must stay small."""
    entry = {k: v for k, v in app.items() if k != 'translations'}
    return entry | app.get('translations', {}).get(language, {})


def search(query, index):
    params = parse_qs(query, keep_blank_values=True, max_num_fields=8, errors='strict')
    if params.keys() - {'q', 'name', 'lang', 'platform', 'screen', 'sdk', 'page', 'limit'} or any(len(v) != 1 for v in params.values()):
        raise ValueError('Use q, name, lang, platform, screen, sdk, page and limit at most once each')
    args = {k: v[0] for k, v in params.items()}
    page, limit = args.get('page', '1'), args.get('limit', '10')
    if not (page.isascii() and page.isdecimal() and 1 <= int(page) <= 1000000
            and limit.isascii() and limit.isdecimal() and 1 <= int(limit) <= 50):
        raise ValueError('Expected page 1-1000000 and limit 1-50')
    page, limit = int(page), int(limit)
    platform = args.get('platform')
    if platform is not None and platform not in index['platforms']:
        raise ValueError('Unknown platform')
    screen = args.get('screen')
    if screen is not None and screen not in ('128x160', '130x130', '132x176', '240x320'):
        raise ValueError('Unknown screen size')
    sdk = args.get('sdk')
    if sdk is not None and not re.fullmatch(r'[0-9]{1,5}\.[0-9]{1,5}', sdk):
        raise ValueError('Expected sdk as MAJOR.MINOR')
    language = args.get('lang')
    if language is not None and language not in ('en', 'ru'):
        raise ValueError('Unknown language')
    term = args.get('q', '').strip().casefold()
    matches = []
    newer = {}
    if sdk and platform:
        for candidate in available(index['apps'], platform, None, screen):
            if numbers(candidate.get('sdk_min') or '0') > numbers(sdk):
                newer[candidate['name']] = candidate
    for app in available(index['apps'], platform, sdk and numbers(sdk), screen):
        if args.get('name', app['name']) != app['name']:
            continue
        entry = listing(app, language)
        # A translated title doesn't hide the original one from the search.
        if term and not any(term in a[k].casefold() for a in (app, entry)
                            for k in ('name', 'title', 'description')):
            continue
        future = newer.get(app['name'])
        if future and numbers(future['version']) > numbers(app['version']):
            entry.update(newer_sdk=future['sdk_min'], newer_version=future['version'])
        matches.append(entry)
    if language:
        matches.sort(key=lambda a: a['title'].casefold())
    start = (page - 1) * limit
    return dict(schema=1, page=page, limit=limit, total=len(matches),
                apps=matches[start:start + limit])


def application(environ, start_response):
    status = '200 OK'
    headers = [('Content-Type', 'application/json'), ('Cache-Control', 'no-store')]
    method = environ['REQUEST_METHOD']
    if method not in ('GET', 'HEAD'):
        headers.append(('Allow', 'GET, HEAD'))
        status, result = '405 Method Not Allowed', {'error': 'Use GET or HEAD'}
    else:
        try:
            index = json.loads(INDEX.read_bytes())
            result = search(environ.get('QUERY_STRING', ''), index)
        except (OSError, json.JSONDecodeError, KeyError):
            status, result = '503 Service Unavailable', {'error': 'Catalog unavailable'}
        except ValueError as exc:
            status, result = '400 Bad Request', {'error': str(exc)}
    body = json.dumps(result, ensure_ascii=False, separators=(',', ':')).encode()
    start_response(status, headers + [('Content-Length', str(len(body)))])
    return [] if method == 'HEAD' else [body]
