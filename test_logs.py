import io
import os
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch
from zipfile import ZipFile

import logs


def archive(*names):
    data = io.BytesIO()
    with ZipFile(data, 'w') as z:
        for name in names:
            z.writestr(name, 'line\n')
    return data.getvalue()


class LogsTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.dir = Path(tmp.name)
        p = patch.object(logs, 'LOGS', self.dir)
        p.start()
        self.addCleanup(p.stop)

    def post(self, data, **change):
        environ = {'REQUEST_METHOD': 'POST', 'CONTENT_TYPE': 'application/zip',
                   'CONTENT_LENGTH': str(len(data)), 'wsgi.input': io.BytesIO(data), **change}
        results = []
        body, = logs.application(environ, lambda code, headers: results.append((code, dict(headers))))
        (status, headers), = results
        self.assertEqual(headers['Content-Length'], str(len(body)))
        return int(status[:3])

    def test_stored_whole_and_private(self):
        data = archive('logs/dmesg.log', 'logs/crash/crash-1.log')
        self.assertEqual(self.post(data), 200)
        self.assertEqual(self.post(data), 200)
        paths = list(self.dir.iterdir())
        self.assertEqual(len(paths), 2)
        for path in paths:
            self.assertRegex(path.name, r'^\d{8}-\d{6}-[0-9a-f]{12}\.zip$')
            self.assertEqual(path.read_bytes(), data)
            self.assertEqual(path.stat().st_mode & 0o777, 0o600)

    def test_refused(self):
        good = archive('logs/a')
        for data, change, status in (
                (good, {'REQUEST_METHOD': 'GET'}, 405),
                (good, {'CONTENT_TYPE': 'text/plain'}, 415),
                (good, {'CONTENT_LENGTH': ''}, 411),
                (good, {'CONTENT_LENGTH': '-1'}, 411),
                (good, {'CONTENT_LENGTH': str(logs.MAX_BYTES + 1)}, 413),
                (good, {'CONTENT_LENGTH': str(len(good) + 1)}, 400),
                (b'', {}, 400), (b'no zip', {}, 400), (archive(), {}, 400),
                (archive('logs/'), {}, 400),
                (archive('logs/a', 'other'), {}, 400), (archive('logs/../a'), {}, 400)):
            with self.subTest(status=status, change=change):
                self.assertEqual(self.post(data, **change), status)
        self.assertEqual(list(self.dir.iterdir()), [])

    def test_old_ones_go_and_a_full_store_refuses(self):
        data = archive('logs/a')
        self.assertEqual(self.post(data), 200)
        old, = self.dir.iterdir()
        os.utime(old, (0, 0))
        note = self.dir / 'notes.txt'
        note.write_text('mine')
        os.utime(note, (0, 0))
        self.assertEqual(self.post(data), 200)
        self.assertFalse(old.exists())
        self.assertTrue(note.exists())
        with patch.object(logs, 'MAX_TOTAL', len(data) + 1):
            self.assertEqual(self.post(data), 507)
        self.assertEqual(len(list(self.dir.iterdir())), 2)

    def test_no_directory(self):
        with patch.object(logs, 'LOGS', self.dir / 'missing'):
            self.assertEqual(self.post(archive('logs/a')), 503)


if __name__ == '__main__':
    unittest.main()
