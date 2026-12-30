"""WSGI endpoint for the logs that a phone or the web site sends. It only stores them: nothing here
reads them back.

A phone sends the ZIP as the body. The web form sends multipart/form-data with the ZIP as "logs" and
the sender's text as "description", which is stored beside the ZIP as a .txt file."""
import io
import json
import os
import re
import secrets
import time
import zipfile
from email import policy
from email.parser import BytesParser
from pathlib import Path

LOGS = Path(os.environ.get('LOGS', '/logs'))
DAYS = int(os.environ.get('LOG_DAYS', '30'))
MAX_BYTES = 2 * 1024 * 1024  # the phone's own limit
MAX_TEXT = 2000  # characters, as in website/pages/logs.html
MAX_FORM = MAX_BYTES + 16 * 1024
MAX_ENTRIES = 1000
MAX_TOTAL = 500 * 1024 * 1024
NAME = re.compile(r'[0-9]{8}-[0-9]{6}-[0-9a-f]{12}\.(zip|txt|part)')


class Refused(Exception):
    def __init__(self, status, text):
        super().__init__(text)
        self.status = status


def check(data, web=False):
    """WEB: a Mac's ZIP can have __MACOSX/ entries beside the folder."""
    try:
        with zipfile.ZipFile(io.BytesIO(data)) as z:
            names = z.namelist()
    except (zipfile.BadZipFile, ValueError, NotImplementedError, UnicodeDecodeError) as exc:
        raise Refused('400 Bad Request', 'Expected a ZIP') from exc
    if len(names) > MAX_ENTRIES:
        raise Refused('400 Bad Request', 'Too many files in the ZIP')
    if web:
        names = [n for n in names if not n.startswith('__MACOSX/')]
    if not any(not n.endswith("/") for n in names) or any(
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


def write(path, data):
    with open(os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), 'wb') as f:
        f.write(data)
        f.flush()
        os.fsync(f.fileno())


def store(data, text=''):
    now = time.time()
    text = text.encode()
    room(len(data) + len(text), now)
    name = time.strftime('%Y%m%d-%H%M%S', time.gmtime(now)) + '-' + secrets.token_hex(6)
    part, note = LOGS / (name + '.part'), LOGS / (name + '.txt')
    try:
        write(part, data)
        if text:
            write(note, text)
        part.rename(LOGS / (name + '.zip'))
    except OSError:
        part.unlink(missing_ok=True)
        note.unlink(missing_ok=True)
        raise
    return name


def form(content_type, body):
    """The ZIP and the description of the web form."""
    # The value goes into a header of its own message: a line end would start another one.
    if '\r' in content_type or '\n' in content_type:
        raise Refused('400 Bad Request', 'Bad Content-Type')
    message = BytesParser(policy=policy.HTTP).parsebytes(
        b'Content-Type: ' + content_type.encode('latin-1') + b'\r\n\r\n' + body)
    fields = {}
    for part in message.iter_parts() if message.is_multipart() else ():
        name = part.get_param('name', header='content-disposition')
        if name not in ('logs', 'description') or name in fields:
            raise Refused('400 Bad Request', 'Expected logs and description once each')
        fields[name] = part.get_payload(decode=True) or b''
    try:
        text = fields.get('description', b'').decode().replace('\r\n', '\n').strip()
    except UnicodeDecodeError as exc:
        raise Refused('400 Bad Request', 'Expected UTF-8') from exc
    if not text:
        raise Refused('400 Bad Request', 'Expected a description')
    if len(text) > MAX_TEXT:
        raise Refused('413 Content Too Large', f'Description longer than {MAX_TEXT} characters')
    if len(fields.get('logs', b'')) > MAX_BYTES:
        raise Refused('413 Content Too Large', 'Larger than 2 MiB')
    return fields.get('logs', b''), text


def receive(environ):
    if environ['REQUEST_METHOD'] != 'POST':
        raise Refused('405 Method Not Allowed', 'Use POST')
    content_type = environ.get('CONTENT_TYPE', '')
    kind = content_type.split(';')[0].strip().lower()
    if kind not in ('application/zip', 'multipart/form-data'):
        raise Refused('415 Unsupported Media Type', 'Expected application/zip')
    web = kind == 'multipart/form-data'
    length = environ.get('CONTENT_LENGTH', '')
    if not (length.isascii() and length.isdecimal()):
        raise Refused('411 Length Required', 'Expected Content-Length')
    if len(length) > 9 or int(length) > (MAX_FORM if web else MAX_BYTES):
        raise Refused('413 Content Too Large', 'Larger than 2 MiB')
    data = environ['wsgi.input'].read(int(length))
    if len(data) != int(length):
        raise Refused('400 Bad Request', 'Incomplete')
    text = ''
    if web:
        data, text = form(content_type, data)
    check(data, web)
    return store(data, text)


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
