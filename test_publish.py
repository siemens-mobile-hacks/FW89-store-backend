from unittest.mock import patch
import hashlib
import json
import re
import struct
import tempfile
import unittest
import zlib
from pathlib import Path
from zipfile import ZipFile, ZIP_DEFLATED

from publish import BUILDS, publish
import api
import website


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
    return archive(path, f'fw89-package=2\nname={name}\nversion={version}\n{extra}elf=a.elf\n',
                   **{'a.elf': module(f'name={name}', 'kind=console', *fields)})


def package(path):
    return archive(path, 'fw89-package=2\nname=demo\nversion=1.0\ntitle=Demo\n'
                   'elf=demo.elf\nres=LICENSES.txt\n',
                   **{'demo.elf': b'module', 'share/LICENSES.txt': b''})


def system_binary(name, bundle, *fields):
    """Build a prelinked record carrying the module metadata used in a plan."""
    manifest = '\0'.join((f'name={name}', 'version=1', 'kind=library', *fields, '')).encode()
    strings = '\0'.join((name, '1', bundle, '')).encode()
    metadata = 1280
    manifest_offset = metadata + len(strings)
    header = [0] * 49
    header[1] = header[2] = header[13] = header[15] = header[16] = 4096
    header[4] = 3
    header[20:24] = [metadata, len(strings), manifest_offset, len(manifest)]
    for index in (24, 26, 28, 30):
        header[index] = manifest_offset + len(manifest)
    header[40] = 1
    wire = bytearray(header[2] - 1020)
    wire[4:12] = b'FW89APP3'
    struct.pack_into('<49I', wire, 12, *header)
    struct.pack_into('<I', wire, 204, zlib.crc32(wire[4:204]))
    wire[metadata - 1020:manifest_offset - 1020] = strings
    wire[manifest_offset - 1020:manifest_offset - 1020 + len(manifest)] = manifest
    return wire


def update(folder, revision='abcdef1', targets='240x320'):
    image = bytearray(256)
    image[60:68] = b'CJKTFW89'
    image[84:91] = b'240x320'
    return archive(folder / f'FW89-{revision}_E71_EL71.upd89',
                   f'Name: FW89\nVersion: {revision}\nImage: {targets}\n'
                   'Description: One\nDescription: Two\nFile: 0x80000 core.bin\n',
                   **{'core.bin': image})


GROUP_A = 'S66-S65-SP65-CX65-CX70-M65-C65-C6V-C72-SL65'
GROUP_B = 'C75-ME75-CF75-CX75-M75-SK65'


def image(target, fill=0):
    data = bytearray(255) + bytes([fill])
    data[60:68] = b'CJKTFW89'
    data[84:92] = target.ljust(8, '\0').encode()
    return bytes(data)


def sgold(folder, revision='abcdef1'):
    """The kit's SGOLD files."""
    start, body = image('s66full'), image('s66full', 1)
    path = archive(folder / f'FW89-{revision}_SGOLD.upd89',
                   f'Name: FW89\nVersion: {revision}\nLayout: aaaa bbbb\n'
                   'File: 0x80000 start.bin\nFile: 0x840000 body.bin\n',
                   **{'start.bin': start, 'body.bin': body})
    for name, data in ((f'{path.stem}_Firmware_From_0084.bin', body), ('FW89_SGOLD_Start-1_From_0008.bin', start),
                       (f'{path.stem}_Apps-only_{GROUP_A}_From_0100.bin', b'a'),
                       (f'{path.stem}_Agave-FFmpeg-only_{GROUP_B}_From_00E0.bin', b'b')):
        (folder / name).write_bytes(data.ljust(0x10000, b'\xff'))
    return path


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

    def system_package(self, records, members):
        lengths = [f'length={len(data)}' for data in members.values()]
        manifest = ('\n'.join(['fw89-package=2', 'name=chat', 'version=1', *records, *lengths]) + '\n').encode()
        checks = b''.join(hashlib.sha256(data[i:i + 32768]).digest()
                          for data in members.values() for i in range(0, len(data), 32768))
        package = self.root / 'chat.pkg89'
        with ZipFile(package, 'w') as z:
            z.writestr('manifest', manifest)
            z.writestr('checksums', checks)
            for name, data in members.items():
                z.writestr(name, data, ZIP_DEFLATED)
        digest = hashlib.sha256(package.read_bytes()).hexdigest()
        index = hashlib.sha256(manifest + checks).hexdigest()
        upload = self.uploads / 'packages' / (digest + '.pkg89')
        package.rename(upload)
        upload.chmod(0o644)
        return upload, index

    def release(self, path, upload, index, parts, migrations):
        exports = path.with_suffix('.exports.json')
        exports.write_text(json.dumps(dict(structures=[], exports=[['demo', '0x100', '0']], internalExports=[])))
        digest = hashlib.sha256(exports.read_bytes()).hexdigest()
        firmware = dict(bytes=path.stat().st_size, sha256=hashlib.sha256(path.read_bytes()).hexdigest(),
                        exportsSha256=digest)
        pkg = dict(id='chat', bytes=upload.stat().st_size, sha256=upload.stem, indexSha256=index, parts=parts)
        data = dict(format='FW89/2', platform='sgold2-240x320', channel=None, commit='abcdef1',
                    sdk='0.104', firmware=firmware, packages=[pkg], migrations=migrations)
        sidecar = path.with_suffix('.release.json')
        sidecar.write_text(json.dumps(data))
        publish(self.root)
        feed = self.public / 'v1/sgold2-240x320/stable/release.json'
        self.assertEqual(json.loads(feed.read_bytes()), dict(data, channel='stable'))
        self.assertEqual((self.public / 'files' / (digest + '.exports.json')).read_bytes(), exports.read_bytes())
        return data, sidecar, feed

    def test_release(self):
        path = update(self.uploads / 'stable/2026-12-01-01')
        payload = b'example' * 6000
        receipt = hashlib.sha256(b'hello\0' + hashlib.sha256(payload).digest()).hexdigest()[:32]
        upload, index = self.system_package(['res=hello'], {'share/hello': payload})
        part = dict(name='chat', version='1', kind=4, flash=49152, hot=0, data=0, metadata=4096,
                    receipt=receipt, sdkMin='0', sdkMax=None, requires=[])
        body, sidecar, feed = self.release(path, upload, index, [part], [['old-chat', 'chat']])
        expected = feed.read_bytes()
        stored = self.public / 'files' / upload.name
        self.assertTrue(stored.samefile(upload))
        inode = stored.stat().st_ino
        upload.unlink()
        publish(self.root)
        self.assertEqual(stored.stat().st_ino, inode)
        exports = path.with_suffix('.exports.json')
        original = exports.read_bytes()
        exports.unlink()
        with self.assertRaises(ValueError):
            publish(self.root)
        for invalid in (b'{}', b'{"structures":[],"exports":[["demo"]],"internalExports":[]}',
                        b'{"structures":[["demo",1]],"exports":[],"internalExports":[]}'):
            exports.write_bytes(invalid)
            with self.assertRaises(ValueError):
                publish(self.root)
            bad = dict(body, firmware=dict(body['firmware'], exportsSha256=hashlib.sha256(invalid).hexdigest()))
            sidecar.write_text(json.dumps(bad))
            with self.assertRaises(ValueError):
                publish(self.root)
            sidecar.write_text(json.dumps(body))
        exports.write_bytes(original)
        pkg = body['packages'][0]
        invalid = [dict(body, firmware=dict(body['firmware'], sha256='1'*64)),
                   dict(body, packages=[dict(pkg, indexSha256='0'*64)])]
        for rules in ([['old']], [['old', 'missing']], [['chat', None]], [['old', 'chat'], ['old', None]]):
            invalid.append(dict(body, migrations=rules))
        for wrong in (dict(flash=0), dict(flash=45056), dict(receipt='0'*32), dict(flash=53248, metadata=8192)):
            invalid.append(dict(body, packages=[dict(pkg, parts=[dict(part, **wrong)])]))
        for bad in invalid:
            sidecar.write_text(json.dumps(bad))
            with self.assertRaises(ValueError):
                publish(self.root)
            self.assertEqual(feed.read_bytes(), expected)
        sidecar.unlink()
        publish(self.root)
        self.assertFalse(feed.exists())
        self.assertTrue((self.public / 'files' / (hashlib.sha256(expected).hexdigest() + '.json')).exists())

    def test_release_binary_compatibility(self):
        path = update(self.uploads / 'stable/2026-12-01-01')
        provider = system_binary('helper', 'chat', 'sdk=0.90')
        binary = system_binary('chat', 'chat', 'sdk=0.104', 'sdk-min=0.90', 'sdk-max=0.105',
                               'requires=core>=0.100', 'requires=helper>=1')
        members = {'modules/helper.bin': provider, 'modules/chat.bin': binary}
        upload, index = self.system_package([f'bin={name}' for name in members], members)
        provider = dict(name='helper', version='1', kind=3, flash=4096, hot=0, data=0, metadata=4096,
                        receipt='0'*32, sdkMin='0.90', sdkMax=None, requires=[])
        part = dict(provider, name='chat', sdkMin='0.100', sdkMax='0.105', requires=['helper>=1'])
        data, sidecar, feed = self.release(path, upload, index, [provider, part], [])
        expected = feed.read_bytes()
        for wrong in (dict(sdkMin='0.90'), dict(sdkMax='0.106'), dict(requires=[])):
            data['packages'][0]['parts'][1] = dict(part, **wrong)
            sidecar.write_text(json.dumps(data))
            with self.assertRaises(ValueError):
                publish(self.root)
            self.assertEqual(feed.read_bytes(), expected)

    def test_old_format_refused(self):
        archive(self.uploads / 'apps/old.pkg89', 'fw89-package=1\nname=old\nversion=1\nelf=a.elf\n',
                **{'a.elf': b'test'})
        with self.assertRaisesRegex(ValueError, 'unsupported fw89-package'):
            publish(self.root)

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
                'fw89-package=2\nname=fw89-apps\nversion=1.0\npkg=demo.pkg89\n',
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

    def test_sgold_install_files(self):
        folder = self.uploads / 'stable/2026-12-24-01'
        path = sgold(folder)
        for suffix in ('_Java', '_SSH_server'):
            package(path.with_name(path.stem + suffix + '.pkg89'))
        publish(self.root)
        entry, = self.feed('sgold/stable/latest')['updates']
        self.assertEqual(len(entry['models']), 16)
        self.assertFalse(entry.keys() & {'site', 'files', 'zip', 'layouts'})
        release, = self.feed('firmware')['releases']
        self.assertEqual([p['kind'] for p in release['packages']], ['java'])
        for phone, second in (('s66', 0x1000000), ('sk65', 0xE00000)):
            files = [f for f in release['files'] if phone in f['phones']]
            self.assertEqual([f['address'] for f in files], [0x840000, second, 0x80000])
        self.assertEqual(release['zip']['name'], 'FW89-abcdef1_SGOLD_Install.zip')
        with ZipFile(self.public / release['zip']['url'][1:]) as z:
            self.assertEqual(z.namelist(), [f['name'] for f in release['files']])
            for name in z.namelist():
                self.assertEqual(z.read(name), (folder / name).read_bytes())
        self.assertEqual([p for p in (self.public / 'files').iterdir() if p.suffix == '.bin'], [])
        publish(self.root)
        self.assertEqual(self.feed('firmware')['releases'], [release])

    def test_release_number(self):
        folder = self.uploads / 'stable/2026-12-24-01'
        sgold(folder)
        update(self.uploads / 'stable/2026-12-23-01')
        (folder / 'VERSION').write_text('0.2.0\n')
        publish(self.root)
        entry, = self.feed('sgold/stable/latest')['updates']
        self.assertEqual((entry['release'], entry['version']), ('0.2.0', 'abcdef1'))
        release, plain = self.feed('firmware')['releases']
        self.assertEqual((release['number'], release['release']), ('0.2.0', '2026-12-24-01'))
        self.assertEqual(release['update']['name'], 'FW89-0.2.0_SGOLD.upd89')
        self.assertEqual(release['zip']['name'], 'FW89-0.2.0_SGOLD_Install.zip')
        with ZipFile(self.public / release['zip']['url'][1:]) as z:
            self.assertEqual(z.namelist()[0], 'FW89-0.2.0_SGOLD_Firmware_From_0084.bin')
            self.assertEqual(z.namelist(), [f['name'] for f in release['files']])
        self.assertEqual((plain['number'], plain['update']['name']), (None, 'FW89-abcdef1_E71_EL71.upd89'))
        (folder / 'VERSION').write_text('v2')
        with self.assertRaisesRegex(ValueError, 'MAJOR'):
            publish(self.root)

    def test_wrong_install_files(self):
        folder = self.uploads / 'stable/2026-12-24-01'
        path = sgold(folder)
        firmware = path.with_name(path.stem + '_Firmware_From_0084.bin')
        good = firmware.read_bytes()
        for data, message in ((bytes(0x10000), 'another build'), (good + b'x', '64 KiB'), (b'', '64 KiB')):
            firmware.write_bytes(data)
            with self.subTest(message), self.assertRaisesRegex(ValueError, message):
                publish(self.root)
        firmware.unlink()
        with self.assertRaisesRegex(ValueError, 'needs a firmware'):
            publish(self.root)
        firmware.write_bytes(good)
        (folder / 'FW89_SGOLD_Start-1_From_0008.bin').unlink()
        with self.assertRaisesRegex(ValueError, 'one SGOLD Start'):
            publish(self.root)

    def test_full_file(self):
        path = update(self.uploads / 'testing/2026-12-24-01')
        with ZipFile(path) as z:
            core = z.read('core.bin')
        path.with_name(path.stem + '_Full_From_0008.bin').write_bytes(core.ljust(0x20000, b'\xff'))
        update(self.uploads / 'one-offs')
        publish(self.root)
        test, release = self.feed('firmware')['releases']
        self.assertEqual((test['channel'], test['files'], test['zip']), ('one-offs', [], None))
        self.assertEqual(release['channel'], 'testing')
        self.assertEqual([(f['kind'], f['address'], f['size']) for f in release['files']], [('full', 0x80000, 0x20000)])

    def test_website(self):
        used, given = set(), set(website.strings('en'))
        self.assertEqual(given, set(website.strings('ru')))
        for page in website.PAGES:
            used |= set(website.PLACEHOLDER.findall((website.HERE / f'pages/{page}.html').read_text('utf-8')))
            used |= {f'title.{page}', f'about.{page}'}
            for folder in ('', 'ru/'):
                text = (self.public / f'site/{folder}{page}.html').read_text('utf-8')
                self.assertNotIn('{{', text)
                self.assertNotRegex(text, r'<[^>]+ (style|on[a-z]+)=')
        used |= set(website.PLACEHOLDER.findall((website.HERE / 'layout.html').read_text('utf-8')))
        script = (website.HERE / 'static/site.js').read_text('utf-8')
        # Those ending in _ are put together from a kind or a channel.
        for prefix in set(re.findall(r'\bt\(`(\w+_)\$', script)):
            keys = {k for k in given if k.startswith('js.' + prefix)}
            self.assertTrue(keys, prefix)
            used |= keys
        used |= {'js.' + k for k in re.findall(r"'(\w+)'", script) if 'js.' + k in given}
        self.assertEqual(given - used, set())
        for name in set(re.findall(r"\bt\('(\w+)'", script)):
            self.assertIn('js.' + name, given)
        phones = {(p['name'].lower(), p['platform']) for p in
                  json.loads((website.HERE / 'phones.json').read_text('utf-8'))}
        self.assertEqual(phones, {(m, b) for b, models in BUILDS.items() for m in models})

    def test_project_metadata(self):
        path = package(self.uploads / 'apps/demo.pkg89')
        listing = dict(license='MIT', homepage='https://example.org',
                       authors=[dict(name='Alice')], categories=['Utilities'])
        sidecar = path.with_suffix('.json')
        sidecar.write_text(json.dumps(listing))
        publish(self.root)
        entry, = self.request('name=demo')['apps']
        for key, value in listing.items():
            self.assertEqual(entry[key], value)
        sidecar.write_text(json.dumps(dict(authors=['Alice'])))
        with self.assertRaisesRegex(ValueError, 'expected named authors'):
            publish(self.root)

    def test_translations(self):
        path = package(self.uploads / 'apps/demo.pkg89')
        app(self.uploads / 'apps/chat.pkg89', '1')
        sidecar = path.with_suffix('.json')
        sidecar.write_text(json.dumps(dict(description='A demo', translations=dict(
            ru=dict(title='Показ', description='Пример')))), 'utf-8')
        publish(self.root)
        plain, = self.request('name=demo')['apps']
        self.assertEqual((plain['title'], plain['description']), ('Demo', 'A demo'))
        self.assertNotIn('translations', plain)
        for query in ('q=%D0%BF%D0%BE%D0%BA%D0%B0%D0%B7', 'q=demo', 'name=demo'):
            entry, = self.request(query + '&lang=ru')['apps']
            self.assertEqual((entry['title'], entry['description']), ('Показ', 'Пример'))
        self.assertEqual(self.request('q=%D0%BF%D0%BE%D0%BA%D0%B0%D0%B7')['apps'], [])
        self.assertEqual(self.request('name=dem')['total'], 0)
        self.assertEqual(self.request('lang=ru')['total'], 2)
        self.request('lang=de', '400 Bad Request')
        for wrong in ([], dict(de=dict(title='x')), dict(ru=dict(title=1)), dict(ru=dict(name='x'))):
            sidecar.write_text(json.dumps(dict(translations=wrong)))
            with self.assertRaisesRegex(ValueError, 'translations'):
                publish(self.root)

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
                'fw89-package=2\nname=other\nversion=2\ntitle=Books\n'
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
        future = self.request('sdk=0.85&platform=sgold')['apps'][0]
        self.assertEqual((future['newer_sdk'], future['newer_version']), ('0.100', '2.0'))
        for q in ('sdk=', 'sdk=90', 'sdk=0.x', 'sdk=0.9&sdk=0.8'):
            self.request(q, '400 Bad Request')

    def test_core_requirement_with_zero_patch(self):
        app(self.uploads / 'apps/tools.pkg89', '1', 'sdk=0.104', 'requires=core>=0.90.0')
        publish(self.root)
        self.assertEqual(self.versions('sdk=0.89'), [])
        self.assertEqual(self.request('sdk=0.90')['apps'][0]['sdk_min'], '0.90')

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
                'fw89-package=2\nname=both\nversion=1\npkg=one.pkg89\npkg=two.pkg89\n',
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
