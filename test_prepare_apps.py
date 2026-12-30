import io
import json
import tempfile
import unittest
from contextlib import redirect_stdout
from pathlib import Path
from unittest.mock import patch
from zipfile import ZipFile, ZipInfo

import prepare_apps
from test_publish import module

PLATFORM = 'sgold2-240x320'


class PrepareTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.out = self.root / 'apps'
        self.built = self.root / f'fw89/build/{PLATFORM}/packages'
        self.built.mkdir(parents=True)
        (self.built / 'packages.txt').write_text('chat.pkg89\n')
        (self.root / 'fw89/shot.png').write_bytes(b'one')
        self.listing()
        for name, value in (('HERE', self.root), ('PLATFORMS', {PLATFORM: ('el71', '240x320')})):
            p = patch.object(prepare_apps, name, value)
            p.start()
            self.addCleanup(p.stop)

    def listing(self, text='Chats', extra=''):
        (self.root / 'listings').mkdir(exist_ok=True)
        (self.root / 'listings/apps.toml').write_text(
            f'[chat]\nen = "{text}"\nru = "Чаты"\nru_title = "Чат"\nscreenshots = ["shot.png"]\n{extra}', 'utf-8')

    def build(self, version='1.0', code='a', sdk='0.103', day=1):
        with ZipFile(self.built / 'chat.pkg89', 'w') as z:
            for name, data in (('manifest', f'fw89-package=2\nname=chat\nversion={version}\nelf=chat.elf\n'),
                               ('chat.elf', module('name=chat', 'kind=console', f'version={version}', f'sdk={sdk}', f'code={code}'))):
                z.writestr(ZipInfo(name, (2026, 1, day, 0, 0, 0)), data)

    def update(self, **more):
        with redirect_stdout(io.StringIO()) as text:
            count = prepare_apps.update(self.root / 'fw89', [], self.out, **more)
        self.text = text.getvalue()
        return count

    def files(self):
        return {str(p.relative_to(self.out)): p.read_bytes() for p in self.out.rglob('*') if p.is_file()}

    def test_manifest_listing(self):
        self.build()
        (self.root / 'listings/apps.toml').write_text('')
        png = b'\x89PNG\r\n\x1a\nimage'
        (self.built / 'shot.png').write_bytes(png)
        project = dict(schema=1, name='chat', version='1.0', title={'en': 'Chat', 'ru': 'Чат'},
                       description={'en': 'New', 'ru': 'Новый'}, license='MIT',
                       screenshots={'240x320': ['shot.png']})
        manifest = self.built / 'fw89.json'
        manifest.write_text(json.dumps(project))
        self.assertEqual(self.update(), 1)
        sidecar = json.loads(next(self.out.glob('*.json')).read_text())
        self.assertEqual(sidecar['description'], 'New')
        self.assertEqual(sidecar['license'], 'MIT')
        self.assertEqual(sidecar['translations']['ru']['title'], 'Чат')
        self.assertEqual(next(self.out.rglob('*.png')).read_bytes(), png)
        self.assertEqual(self.update(), 0)
        manifest.write_text(json.dumps(project | {'screenshots': ['../shot.png']}))
        with self.assertRaisesRegex(ValueError, 'invalid screenshot'):
            self.update()
        manifest.write_text(json.dumps(project | {'platforms': ['sgold']}))
        self.assertEqual(self.update(), 0)

    def test_only_changes_are_written(self):
        self.build()
        self.assertEqual(self.update(dry_run=True), 1)
        self.assertEqual(self.files(), {})
        self.assertEqual(self.update(), 1)
        first = self.files()
        stem = f'chat-1.0-{PLATFORM}-sdk0.103'
        self.assertEqual(set(first), {stem + '.pkg89', stem + '.json', stem + '.screenshots/01.png'})
        self.assertEqual(json.loads(first[stem + '.json'])['translations']['ru']['title'], 'Чат')
        # Another ZIP date, and another SDK with the same code, are no updates.
        for change in (dict(day=2), dict(sdk='0.104')):
            self.build(**change)
            self.assertEqual(self.update(), 0)
            self.assertEqual(self.files(), first)
        self.build(code='b', day=3)
        with self.assertRaisesRegex(ValueError, 'Increase the application version'):
            self.update()
        self.assertEqual(self.files(), first)

    def test_older_builds_stay(self):
        self.build()
        self.update()
        self.build(code='b', sdk='0.104')
        self.assertEqual(self.update(), 1)
        self.build('1.1', code='c', sdk='0.104')
        self.assertEqual(self.update(), 1)
        self.assertEqual(sorted(p.name for p in self.out.glob('*.pkg89')),
                         [f'chat-1.0-{PLATFORM}-sdk0.103.pkg89', f'chat-1.0-{PLATFORM}-sdk0.104.pkg89',
                          f'chat-1.1-{PLATFORM}-sdk0.104.pkg89'])
        self.assertEqual(self.update(), 0)

    def test_needless_version_bump(self):
        self.build()
        self.update()
        first = self.files()
        for version in ('1.1', '1.10'):
            self.build(version)
            self.assertEqual(self.update(), 0)
            self.assertIn('the same as 1.0 but for the number', self.text)
            self.assertEqual(self.files(), first)
        self.build('1.10', code='b')
        self.assertEqual(self.update(), 1)
        self.assertIn('updated from version 1.0 to 1.10', self.text)
        # The newest is 1.10, not 1.9.
        (self.out / f'chat-1.9-{PLATFORM}-sdk0.103.pkg89').write_bytes(first[f'chat-1.0-{PLATFORM}-sdk0.103.pkg89'])
        self.assertEqual(self.update(), 0)

    def test_listing(self):
        self.build()
        self.update()
        before = self.files()
        self.listing('Groups')
        self.assertEqual(self.update(), 1)
        (self.root / 'fw89/shot.png').write_bytes(b'two')
        self.assertEqual(self.update(), 1)
        self.assertIn('new listing', self.text)
        stem = f'chat-1.0-{PLATFORM}-sdk0.103'
        self.assertEqual(self.files()[stem + '.pkg89'], before[stem + '.pkg89'])
        self.assertEqual(self.files()[stem + '.screenshots/01.png'], b'two')

    def test_missing_ones(self):
        self.build()
        self.update()
        before = self.files()
        self.listing(extra=f'not_on = ["{PLATFORM}"]\n')
        self.assertEqual(self.update(), 0)
        self.assertIn('not built now, left as they are: chat', self.text)
        self.assertEqual(self.files(), before)
        (self.built / 'packages.txt').write_text('other.elf\n')
        with self.assertRaisesRegex(ValueError, 'no listing.*other'):
            self.update()


if __name__ == '__main__':
    unittest.main()
