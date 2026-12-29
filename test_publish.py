import hashlib
import json
import struct
import tempfile
import unittest
from pathlib import Path
from zipfile import ZipFile, ZIP_DEFLATED

from publish import publish
import api
from unittest.mock import patch


def archive(path, manifest, **members):
    path.parent.mkdir(parents=True, exist_ok=True)
    with ZipFile(path, 'w', ZIP_DEFLATED) as z:
        z.writestr('manifest', manifest)
        for member, content in members.items():
            z.writestr(member, content)
    return path


def module(*fields):
    """An ELF with only the manifest section that the publisher reads."""
    data = b''.join(f.encode() + b'\0' for f in fields)
    names = b'\0.fw89.manifest\0.shstrtab\0'
    head = 52 + len(data) + len(names)
    ident = b'\x7fELF\x01\x01\x01' + bytes(9)
    header = ident + struct.pack('<HHIIIIIHHHHHH', 1, 40, 1, 0, 0, head, 0x5000000, 52, 0, 0,
                                 40, 3, 2)
    sections = [(0,) * 10, (1, 1, 0, 0, 52, len(data), 0, 0, 1, 0),
                (16, 3, 0, 0, 52 + len(data), len(names), 0, 0, 1, 0)]
    return header + data + names + b''.join(struct.pack('<10I', *s) for s in sections)


def app(path, version, *fields, extra='', name='chat'):
    return archive(path, f'fw89-package=1\nname={name}\nversion={version}\n{extra}elf=a.elf\n',
                   **{'a.elf': module(f'name={name}', 'kind=console', *fields)})


def package(path):
    return archive(path, 'fw89-package=1\nname=demo\nversion=1.0\ntitle=Demo\n'
                   'elf=demo.elf\nres=LICENSES.txt\n',
                   **{'demo.elf': b'module', 'share/LICENSES.txt': b''})


def update(folder, revision='abcdef1', targets='240x320'):
    image = bytearray(256)
    image[60:68] = b'CJKTFW89'
    image[84:91] = b'240x320'
    return archive(folder / f'FW89-{revision}_E71_EL71.upd89',
                   f'Name: FW89\nVersion: {revision}\nImage: {targets}\n'
                   'Description: One\nDescription: Two\nFile: 0x80000 core.bin\n',
                   **{'core.bin': image})


class PublishTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.uploads = self.root / 'uploads'
        self.public = self.root / 'public'
        publish(self.root)

    def feed(self, name):
        return json.loads((self.public / 'v1' / (name + '.json')).read_bytes())

    def test_catalog_and_removal(self):
        path = package(self.uploads / 'apps/demo.pkg89')
        publish(self.root)
        app, = self.feed('apps')['apps']
        data = path.read_bytes()
        self.assertEqual(app['title'], 'Demo')
        self.assertEqual(app['size'], len(data))
        self.assertEqual(app['sha256'], hashlib.sha256(data).hexdigest())
        path.unlink()
        publish(self.root)
        self.assertEqual(self.feed('apps')['apps'], [])
        self.assertEqual((self.public / app['url'][1:]).read_bytes(), data)

    def test_failed_refresh_preserves_catalog(self):
        path = package(self.uploads / 'apps/demo.pkg89')
        publish(self.root)
        before = self.feed('apps')
        path.write_bytes(b'partial')
        with self.assertRaisesRegex(ValueError, 'demo.pkg89'):
            publish(self.root)
        self.assertEqual(self.feed('apps'), before)

    def test_channels_and_kit_bundle(self):
        stable = update(self.uploads / 'stable/2026-12-21-01')
        update(self.uploads / 'testing/2026-12-22-01', 'bbbbbbb')
        inner = package(self.uploads / 'apps/demo.pkg89')
        archive(stable.with_name(stable.stem + '_Apps.pkg89'),
                'fw89-package=1\nname=fw89-apps\nversion=1.0\npkg=demo.pkg89\n',
                **{'demo.pkg89': inner.read_bytes()})
        self.assertEqual(publish(self.root), (2, 1))
        release, = self.feed('sgold2-240x320/stable/history')['updates']
        self.assertEqual(release['version'], 'abcdef1')
        self.assertEqual(release['apps']['name'], 'fw89-apps')
        self.assertEqual(release['description'], 'One\nTwo')
        self.assertEqual(release['header_id'], '240x320')
        other, = self.feed('sgold2-240x320/testing/history')['updates']
        self.assertNotIn('apps', other)
        self.assertEqual(other['version'], 'bbbbbbb')
        app, = self.feed('apps')['apps']
        self.assertEqual(app['name'], 'demo')

    def test_orphan_kit(self):
        package(self.uploads / 'stable/2026-12-21-01/foo_Apps.pkg89')
        with self.assertRaisesRegex(ValueError, 'missing matching'):
            publish(self.root)

    def test_latest_uses_folder_and_shared_build(self):
        update(self.uploads / 'stable/2026-12-24-02', '2222222')
        update(self.uploads / 'stable/2026-12-24-01', '1111111')
        update(self.uploads / 'one-offs/bt-fix', '3333333')
        publish(self.root)
        latest, = self.feed('sgold2-240x320/stable/latest')['updates']
        self.assertEqual(latest['models'], ['e71', 'el71'])
        self.assertEqual(latest['build'], 'sgold2-240x320')
        self.assertEqual(latest['version'], '2222222')
        self.assertEqual(len(self.feed('sgold2-240x320/stable/history')['updates']), 2)
        self.assertEqual(self.feed('sgold2-240x320/testing/latest')['updates'], [])
        test, = self.feed('sgold2-240x320/one-offs')['updates']
        self.assertEqual(test['release'], 'bt-fix')
        self.assertEqual(test['version'], '3333333')

    def test_latest_preserves_other_model(self):
        update(self.uploads / 'stable/2026-12-21-01', '1111111')
        update(self.uploads / 'stable/2026-12-22-01', '2222222', 'EL71')
        update(self.uploads / 'stable/2026-12-23-01', '3333333', 'EL71')
        publish(self.root)
        latest = self.feed('sgold2-240x320/stable/latest')['updates']
        self.assertEqual([(r['version'], r['models']) for r in latest],
                         [('3333333', ['el71']), ('1111111', ['e71'])])
        history = self.feed('sgold2-240x320/stable/history')['updates']
        self.assertEqual(history[-1]['models'], ['e71', 'el71'])
        self.assertEqual(len(history), 3)

    def test_bad_release_folder(self):
        update(self.uploads / 'testing/2026-02-30-01')
        with self.assertRaises(ValueError):
            publish(self.root)

    def test_one_off_file_and_two_builds(self):
        update(self.uploads / 'one-offs')
        folder = self.uploads / 'stable/2026-12-24-01'
        update(folder)
        image = bytearray(256)
        image[60:68] = b'CJKTFW89'
        image[84:91] = b'132x176'
        archive(folder / 'small.upd89',
                'Name: FW89\nVersion: abcdef1\nImage: S75,S68\nFile: 0x80000 small.bin',
                **{'small.bin': image})
        publish(self.root)
        for platform in ('sgold2-240x320', 'sgold2-132x176'):
            release, = self.feed(platform + '/stable/latest')['updates']
            self.assertEqual(release['build'], platform)
        self.assertEqual(self.feed('sgold2-132x176/one-offs')['updates'], [])
        test, = self.feed('sgold2-240x320/one-offs')['updates']
        self.assertEqual(test['release'], 'FW89-abcdef1_E71_EL71')

    def request(self, query, status='200 OK'):
        results = []
        with patch.object(api, 'INDEX', self.public / 'v1/apps.json'):
            body, = api.application({'REQUEST_METHOD': 'GET', 'QUERY_STRING': query},
                                    lambda code, headers: results.append(code))
        self.assertEqual(results, [status])
        return json.loads(body)

    def test_multiline_manifest_listing(self):
        app(self.uploads / 'apps/chat.pkg89', '1', 'sdk=0.90',
            extra='sdk-min=\ndescription=One\ndescription=\ndescription=name=Two\ndescription=\n')
        publish(self.root)
        entry, = self.request('sdk=0.80&q=two')['apps']
        self.assertEqual(entry['name'], 'chat')
        self.assertEqual(entry['description'], 'One\n\nname=Two\n')
        self.assertIsNone(entry['sdk_min'])

    def test_embedded_catalog(self):
        path = app(self.uploads / 'apps/chat.pkg89', '1', 'sdk=0.80',
                   extra='description=Manifest\nicon=7\n')
        info = dict(description='Bücher', icon=32, platforms=['sgold2-240x320'],
                    sdk_min='0.90', sdk_max='0.100')
        with ZipFile(path, 'a') as z:
            z.writestr('catalog.json', json.dumps(info))
        publish(self.root)
        entry, = self.request('sdk=0.100&q=b%C3%BCcher')['apps']
        self.assertEqual({k: entry[k] for k in info}, info)
        for query in ['sdk=0.89', 'sdk=0.101', 'platform=sgold2-132x176']:
            self.assertEqual(self.request(query)['apps'], [])
        path.with_suffix('.json').write_text('{"icon":12}')
        publish(self.root)
        entry, = self.request('')['apps']
        self.assertEqual(entry['icon'], 12)
        self.assertEqual(entry['description'], 'Bücher')

    def test_invalid_embedded_catalog_preserves_feed(self):
        path = package(self.uploads / 'apps/demo.pkg89')
        publish(self.root)
        before = self.feed('apps')
        for bad in ['{', '[]', '{"name":"other"}', '{"icon":true}', '{"platforms":["bad"]}',
                    '{"sdk_min":"0.100","sdk_max":"0.90"}', b'\xff']:
            with self.subTest(bad=bad):
                with ZipFile(package(path), 'a') as z:
                    z.writestr('catalog.json', bad)
                with self.assertRaises(ValueError):
                    publish(self.root)
                self.assertEqual(self.feed('apps'), before)

    def test_search_platform_and_pagination(self):
        apps = self.uploads / 'apps'
        package(apps / 'demo.pkg89')
        (apps / 'demo.json').write_text(json.dumps(dict(
            description='Read Bücher', icon=32, platforms=['sgold2-240x320'])))
        folder = apps / 'demo.screenshots'
        folder.mkdir()
        png = b'\x89PNG\r\n\x1a\nexample'
        (folder / '01.png').write_bytes(png)
        archive(apps / 'other.pkg89',
                'fw89-package=1\nname=other\nversion=2\ntitle=Books\n'
                'description=Read online\nicon=27\nelf=other.elf\n',
                **{'other.elf': b'module'})
        publish(self.root)
        result = self.request('q=READ&limit=1&page=2&platform=sgold2-240x320')
        self.assertEqual(result['total'], 2)
        app, = result['apps']
        self.assertEqual(app['name'], 'demo')
        self.assertEqual(app['icon'], 32)
        self.assertEqual((self.public / app['screenshots'][0][1:]).read_bytes(), png)
        self.assertEqual(self.request('q=B%C3%9CCHER')['apps'], [app])
        other, = self.request('platform=sgold2-132x176')['apps']
        self.assertEqual(other['title'], 'Books')
        self.assertEqual(other['icon'], 27)
        self.assertEqual(other['screenshots'], [])
        self.assertEqual(self.request('page=3&limit=1')['apps'], [])
        for q in ('page=0', 'limit=51', 'limit=x', 'platform=el71', 'page=1&page=2'):
            self.request(q, '400 Bad Request')

    def test_invalid_platform_fails_publication(self):
        package(self.uploads / 'apps/demo.pkg89')
        (self.uploads / 'apps/demo.json').write_text('{"platforms":["el71"]}')
        with self.assertRaisesRegex(ValueError, 'unsupported platforms'):
            publish(self.root)

    def versions(self, query=''):
        return [(a['name'], a['version']) for a in self.request(query)['apps']]

    def test_newest_version_for_the_sdk(self):
        apps = self.uploads / 'apps'
        app(apps / 'chat-1.9.pkg89', '1.9', 'sdk=0.71')
        app(apps / 'chat-1.10.pkg89', '1.10', 'sdk=0.90', 'requires=core>=0.80',
            'requires=emoji>=1.2')
        app(apps / 'chat-2.pkg89', '2.0', 'sdk=0.100')
        publish(self.root)
        self.assertEqual(self.versions('sdk=0.70'), [])
        self.assertEqual(self.versions('sdk=0.71'), [('chat', '1.9')])
        self.assertEqual(self.versions('sdk=0.9'), [])
        self.assertEqual(self.versions('sdk=0.85'), [('chat', '1.10')])
        self.assertEqual(self.versions('sdk=0.100'), [('chat', '2.0')])
        self.assertEqual(self.versions('sdk=1.0'), [('chat', '2.0')])
        self.assertEqual(self.versions(), [('chat', '2.0')])
        self.assertEqual(self.request('sdk=0.85')['total'], 1)
        for q in ('sdk=', 'sdk=90', 'sdk=0.x', 'sdk=0.9&sdk=0.8'):
            self.request(q, '400 Bad Request')

    def test_sdk_maximum_and_manifest_minimum(self):
        apps = self.uploads / 'apps'
        app(apps / 'old.pkg89', '1.0', 'sdk=0.71', extra='sdk-max=0.89\n')
        app(apps / 'new.pkg89', '1.0', 'sdk=0.95', extra='sdk-min=0.90\n')
        app(apps / 'side.pkg89', '3', 'sdk=0.95', name='side')
        (apps / 'side.json').write_text('{"sdk_min":"0.60","sdk_max":"0.80"}')
        publish(self.root)
        self.assertEqual(self.versions('sdk=0.80'), [('chat', '1.0'), ('side', '3')])
        self.assertEqual(self.request('sdk=0.89')['apps'][0]['sdk_max'], '0.89')
        self.assertEqual(self.request('sdk=0.90')['apps'][0]['sdk_min'], '0.90')
        (apps / 'side.json').write_text('{"sdk_min":"0.90","sdk_max":"0.80"}')
        with self.assertRaisesRegex(ValueError, 'newer than'):
            publish(self.root)
        (apps / 'side.json').write_text('{"sdk_min":"90"}')
        with self.assertRaisesRegex(ValueError, 'SDK version'):
            publish(self.root)

    def test_sdk_of_a_collection(self):
        inner = [app(self.root / f'{n}.pkg89', '1', f'sdk={v}', name=n, extra=extra)
                 for n, v, extra in (('one', '0.71', 'sdk-max=0.91\n'), ('two', '0.90', ''))]
        archive(self.uploads / 'apps/both.pkg89',
                'fw89-package=1\nname=both\nversion=1\npkg=one.pkg89\npkg=two.pkg89\n',
                **{p.name: p.read_bytes() for p in inner})
        publish(self.root)
        self.assertEqual(self.versions('sdk=0.89'), [])
        self.assertEqual(self.versions('sdk=0.90'), [('both', '1')])
        self.assertEqual(self.versions('sdk=0.92'), [])

    def test_versions_differ_by_screen(self):
        apps = self.uploads / 'apps'
        app(apps / 'old.pkg89', '1', 'sdk=0.71')
        app(apps / 'new.pkg89', '2', 'sdk=0.71', extra='platforms=sgold\nscreens=132x176,128x160\n')
        publish(self.root)
        for screen, version in [('130x130', '1'), ('132x176', '2'), ('128x160', '2')]:
            self.assertEqual(self.versions('platform=sgold&screen=' + screen), [('chat', version)])
        self.assertEqual(self.versions('platform=sgold2-132x176&screen=132x176'), [('chat', '1')])
        self.request('screen=bad', '400 Bad Request')
        (apps / 'new.json').write_text('{"screens":["bad"]}')
        with self.assertRaisesRegex(ValueError, 'unsupported screens'):
            publish(self.root)

    def test_versions_differ_by_platform(self):
        apps = self.uploads / 'apps'
        app(apps / 'chat-2.pkg89', '2.0', 'sdk=0.71', extra='platforms=sgold2-240x320\n')
        app(apps / 'chat-1.pkg89', '1.0', 'sdk=0.71', extra='description=First\n')
        publish(self.root)
        self.assertEqual(self.versions('platform=sgold2-240x320&sdk=0.90'), [('chat', '2.0')])
        self.assertEqual(self.versions('platform=sgold2-132x176&sdk=0.90'), [('chat', '1.0')])
        # An older version's text doesn't bring it back.
        self.assertEqual(self.versions('platform=sgold2-240x320&q=first'), [])
        self.assertEqual(len(self.versions()), 2)
