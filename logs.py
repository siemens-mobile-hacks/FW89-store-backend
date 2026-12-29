"""WSGI endpoint for the logs a phone sends. It only stores them: nothing here reads them back."""
import io
import json
import os
import re
import secrets
import time
import zipfile
from pathlib import Path

LOGS = Path(os.environ.get('LOGS', '/logs'))
DAYS = int(os.environ.get('LOG_DAYS', '30'))
MAX_BYTES = 2 * 1024 * 1024  # the phone's own limit
MAX_ENTRIES = 1000
MAX_TOTAL = 500 * 1024 * 1024
NAME = re.compile(r'[0-9]{8}-[0-9]{6}-[0-9a-f]{12}\.(zip|part)')


class Refused(Exception):
    def __init__(self, status, text):
        super().__init__(text)
        self.status = status


def check(data):
    try:
        with zipfile.ZipFile(io.BytesIO(data)) as z:
            names = z.namelist()
    except (zipfile.BadZipFile, ValueError, NotImplementedError, UnicodeDecodeError) as exc:
        raise Refused('400 Bad Request', 'Expected a ZIP') from exc
    if len(names) > MAX_ENTRIES or not any(not n.endswith("/") for n in names) or any(
            not n.startswith('logs/') or '\\' in n or '..' in n.split('/') for n in names):
        raise Refused('400 Bad Request', 'Expected files under logs/')


def room(size, now):
    """Drops what is too old to keep. A full store refuses, so nobody can push out others' logs."""
    total = size
    for path in LOGS.iterdir():
        if not NAME.fullmatch(path.name):
            continue
        try:
            info = path.stat()
            if now - info.st_mtime > DAYS * 86400:
                path.unlink()
            else:
                total += info.st_size
        except FileNotFoundError:
            continue
    if total > MAX_TOTAL:
        raise Refused('507 Insufficient Storage', 'No room for more logs')


def store(data):
    now = time.time()
    room(len(data), now)
    name = time.strftime('%Y%m%d-%H%M%S', time.gmtime(now)) + '-' + secrets.token_hex(6)
    part = LOGS / (name + '.part')
    try:
        with open(os.open(part, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), 'wb') as f:
            f.write(data)
            f.flush()
            os.fsync(f.fileno())
        part.rename(LOGS / (name + '.zip'))
    except OSError:
        part.unlink(missing_ok=True)
        raise
    return name


def receive(environ):
    if environ['REQUEST_METHOD'] != 'POST':
        raise Refused('405 Method Not Allowed', 'Use POST')
    if environ.get('CONTENT_TYPE', '').split(';')[0].strip().lower() != 'application/zip':
        raise Refused('415 Unsupported Media Type', 'Expected application/zip')
    length = environ.get('CONTENT_LENGTH', '')
    if not (length.isascii() and length.isdecimal()):
        raise Refused('411 Length Required', 'Expected Content-Length')
    if len(length) > 9 or int(length) > MAX_BYTES:
        raise Refused('413 Content Too Large', 'Larger than 2 MiB')
    data = environ['wsgi.input'].read(int(length))
    if len(data) != int(length):
        raise Refused('400 Bad Request', 'Incomplete')
    check(data)
    return store(data)


def application(environ, start_response):
    headers = [('Content-Type', 'application/json'), ('Cache-Control', 'no-store')]
    try:
        status, result = '200 OK', {'id': receive(environ)}
    except Refused as exc:
        status, result = exc.status, {'error': str(exc)}
        if status.startswith('405'):
            headers.append(('Allow', 'POST'))
    except OSError as exc:
        print(f'logs: cannot store: {exc}', flush=True)
        status, result = '503 Service Unavailable', {'error': 'Cannot store the logs'}
    body = json.dumps(result).encode()
    start_response(status, headers + [('Content-Length', str(len(body)))])
    return [body]
