# SPDX-License-Identifier: MIT
"""Check a complete plan and stage each immutable package once."""
import hashlib
import json
import os
import re
import shutil
from zipfile import BadZipFile, ZipFile

from archives import metadata
from catalog import binary_fields, manifest


def version(text):
    if not re.fullmatch(r'[0-9]+(?:\.[0-9]+){0,2}', text):
        raise ValueError('invalid version')
    parts = tuple(map(int, text.split('.')))
    return parts + (0,) * (3 - len(parts))


def check_module(data, row):
    fields, h = binary_fields(data)
    mod = dict(fields)
    identity = [mod['name'], mod['version'], row[1]]
    start = h[20] - 1020
    if (h[20] < 1280 or h[20] + h[21] > h[13] or
            data[start:start + h[21]].split(b'\0')[:3] != [v.encode() for v in identity]):
        raise ValueError('binary identity mismatch')
    requirements = [v for k, v in fields if k == 'requires']
    minimum = [v[6:] for v in requirements if v.startswith('core>=')]
    if 'sdk-min' in mod:
        minimum.insert(0, mod['sdk-min'])
    low = max(minimum or [mod['sdk']], key=version)
    deps = ','.join(v for v in requirements if v != 'core' and not v.startswith('core>='))
    if ([mod['name'], mod['version'], h[4], h[1], h[9], h[7], h[13], data[188:204].hex(),
         low, mod.get('sdk-max', '-'), deps or '-'] !=
            [row[2], row[3], *map(int, row[4:9]), *row[9:13]]):
        raise ValueError('binary metadata mismatch')


def verify(path, bundle, rows):
    index = rows[0][-1]
    if metadata(path)['name'] != bundle:
        raise ValueError('package name mismatch')
    with ZipFile(path) as z:
        fields = manifest(z)
        names = [v for k, v in fields if k == 'bin']
        files = ['share/' + v for k, v in fields if k == 'res']
        lengths = [int(v) for k, v in fields if k == 'length']
        members = names + files
        if (z.namelist() != ['manifest', 'checksums', *members]
                or names != [f'modules/{r[2]}.bin' for r in rows if r[4] != '4']
                or len(rows) != len(names) + bool(files)
                or (files and rows[-1][4] != '4')
                or any(n > 8 << 20 for n in lengths)
                or lengths != [z.getinfo(m).file_size for m in members]):
            raise ValueError('package inventory mismatch')
        if (z.infolist()[0].header_offset or any(i.compress_type for i in z.infolist()[:2])
                or any(i.flag_bits & ~2048 or i.extra or len(i.filename.encode()) > 95
                       for i in z.infolist())):
            raise ValueError('expected sequential ZIP')
        checks = z.read('checksums')
        if len(checks) > 16384 or hashlib.sha256(z.read('manifest') + checks).hexdigest() != index:
            raise ValueError('package index mismatch')
        actual = bytearray()
        receipt = hashlib.sha256()
        padded = 0
        for i, member in enumerate(members):
            data = z.read(member)
            if i < len(names):
                check_module(data, rows[i])
            else:
                name = member[6:]
                if not name or '/' in name:
                    raise ValueError('invalid resource name')
                receipt.update(name.encode() + b'\0' + hashlib.sha256(data).digest())
                padded += (len(data) + 3) & ~3
            for start in range(0, len(data), 32768):
                actual.extend(hashlib.sha256(data[start:start + 32768]).digest())
        if files:
            row = rows[-1]
            # Mirror appstore.c plan() for a factory resource record.
            strings = 2 * len(bundle) + 4 + sum(len(f[6:].encode()) + 1 for f in files)
            header = 1280 + ((strings + 3) & ~3) + 16 * 36 + 12 * len(files)
            meta = (header + (1024 if padded >= 65536 else 0) + 4095) & ~4095
            size = meta + ((padded + 4095) & ~4095)
            if (len(files) > 32 or int(row[8]) != meta
                    or row[2:8] != [bundle, '1', '4', str(size), '0', '0']
                    or row[9:13] != [receipt.hexdigest()[:32], '0', '-', '-']):
                raise ValueError('resource metadata mismatch')
        if actual != checks:
            raise ValueError('block checksum mismatch')


def stage(path, bundle, rows, work):
    digest, size, index = rows[0][-3:]
    if (not re.fullmatch('[0-9a-f]{64}', digest) or not 0 < int(size) <= 8 << 20
            or any(r[-3:] != [digest, size, index] for r in rows)):
        raise ValueError('invalid package reference')
    filename = digest + '.pkg89'
    target = work / filename
    public = work.parent / 'files' / filename
    sources = (path.parent / 'packages' / filename, path.parents[2] / 'packages' / filename,
               target, public)
    source = next((p for p in sources if p.exists()), None)
    if not source or source.is_symlink() or not source.is_file() or source.stat().st_size != int(size):
        raise ValueError(f'{filename}: missing or wrong size')
    if hashlib.sha256(source.read_bytes()).hexdigest() != digest:
        raise ValueError(f'{filename}: wrong hash')
    verify(source, bundle, rows)
    if source not in (target, public) and not target.exists():
        if public.exists() and hashlib.sha256(public.read_bytes()).hexdigest() == digest:
            return
        # Hash-named uploads are immutable. Hard link only publishable files
        # so installation never changes the uploader's permissions.
        if source.stat().st_mode & 0o777 == 0o644:
            try:
                os.link(source, target)
                return
            except OSError:
                pass
        shutil.copyfile(source, target)


def unsigned(text, bits=32, address=False):
    if not re.fullmatch(r'(?:0|[1-9][0-9]*)' + (r'|0x[0-9a-fA-F]+' if address else ''), text):
        raise ValueError('invalid integer in plan')
    value = int(text, 0)
    if value >= 1 << bits:
        raise ValueError('integer exceeds device limit')
    return value


def check_part(row, sdk):
    if (len(row) != 16 or any(not re.fullmatch('[a-z0-9._-]{1,31}', n) for n in row[1:3])
            or len(row[3]) > 15 or row[4] not in ('1', '2', '3', '4')
            or not re.fullmatch('[0-9a-f]{32}', row[9]) or len(row[12]) >= 768):
        raise ValueError('invalid package record')
    version(row[3])
    size, hot, data, meta = map(unsigned, row[5:9])
    if not 4096 <= meta <= size <= 32 << 20 or size % 4096 or meta % 4096:
        raise ValueError('invalid record allocation')
    if version(row[10]) > sdk or (row[11] != '-' and version(row[11]) < sdk):
        raise ValueError('incompatible SDK in plan')
    unsigned(row[14])


def unique(pairs):
    obj = dict(pairs)
    if len(obj) != len(pairs):
        raise ValueError('duplicate JSON key')
    return obj


def read_json(path):
    if path.is_symlink() or not path.is_file() or path.stat().st_size > 65536:
        raise ValueError(f'{path}: invalid release file')
    data = path.read_bytes()
    return data, json.loads(data.decode(), object_pairs_hook=unique)


def fields(obj, names):
    if not isinstance(obj, dict) or set(obj) != set(names.split()):
        raise ValueError(f'expected fields {names}')
    return (obj[name] for name in names.split())


def integer(n):
    if type(n) is not int:
        raise ValueError('expected integer')
    return str(n)


def exports(path, digest, work):
    data, table = read_json(path)
    if hashlib.sha256(data).hexdigest() != digest:
        raise ValueError('wrong export table digest')
    abi, public, private = fields(table, 'structures exports internalExports')
    if (not all(isinstance(rows, list) for rows in (abi, public, private))
            or len(abi) > 64 or not 1 <= len(public) + len(private) <= 1536):
        raise ValueError('invalid export counts')
    for name, version_id, minimum in abi:
        if not isinstance(name, str) or not name or '\0' in name:
            raise ValueError('invalid structure')
        unsigned(integer(version_id), 16)
        unsigned(integer(minimum), 16)
    for row in public + private:
        if (not isinstance(row, list) or len(row) not in (3, 4)
                or not all(isinstance(x, str) and x and '\0' not in x for x in row)):
            raise ValueError('invalid export')
        unsigned(row[1], address=True)
        unsigned(row[2], 64)
        if len(row) == 4:
            unsigned(row[3], address=True)
    (work / (digest + '.exports.json')).write_bytes(data)


def inspect(path, update, channel, work):
    try:
        return validate(path, update, channel, work)
    except (TypeError, KeyError, RecursionError, BadZipFile) as exc:
        raise ValueError(f'{path}: invalid release metadata') from exc


def validate(path, update, channel, work):
    _, release = read_json(path)
    tag, platform, feed, commit, sdk, firmware, packages, rules = fields(
        release, 'format platform channel commit sdk firmware packages migrations')
    size, sha, digest = fields(firmware, 'bytes sha256 exportsSha256')
    if ([tag, platform, feed, commit, integer(size), sha] !=
            ['FW89/2', update['build'], None, update['version'], str(update['size']), update['sha256']]
            or not re.fullmatch(r'\d+\.\d+', sdk) or not re.fullmatch('[0-9a-f]{7,15}', commit)):
        raise ValueError(f'{path}: metadata does not match platform or firmware')
    exports(path.with_name(path.name.removesuffix('.release.json') + '.exports.json'), digest, work)
    groups = {}
    seen = set()
    if not isinstance(packages, list) or not packages or not isinstance(rules, list) or len(rules) > 96:
        raise ValueError('invalid inventory')
    for package in packages:
        bundle, root, length, index, parts = fields(package, 'id sha256 bytes indexSha256 parts')
        if (bundle in groups or not isinstance(parts, list) or not parts
                or not re.fullmatch('[0-9a-f]{64}', index)):
            raise ValueError('invalid package')
        rows = groups[bundle] = []
        for part in parts:
            name, ver, kind, flash, hot, data, meta, receipt, low, high, deps = fields(
                part, 'name version kind flash hot data metadata receipt sdkMin sdkMax requires')
            if (not isinstance(deps, list) or any(not dep or ',' in dep or '\0' in dep for dep in deps)
                    or high == '-'):
                raise ValueError('invalid dependencies or SDK')
            row = ['P', bundle, name, ver, *map(integer, (kind, flash, hot, data, meta)), receipt,
                   low, '-' if high is None else high, ','.join(deps) or '-', root, integer(length), index]
            check_part(row, version(sdk))
            identity = (name, kind == 4)
            if identity in seen or len(seen) >= 96:
                raise ValueError('duplicate or excessive package records')
            seen.add(identity)
            rows.append(row)
    retired = set()
    for rule in rules:
        if (not isinstance(rule, list) or len(rule) != 2 or rule[0] in retired or rule[0] in groups
                or not re.fullmatch('[a-z0-9._-]{1,31}', rule[0])
                or (rule[1] is not None and rule[1] not in groups)):
            raise ValueError('invalid migration')
        retired.add(rule[0])
    release['channel'] = channel
    data = (json.dumps(release, separators=(',', ':')) + '\n').encode()
    if len(data) > 65536:
        raise ValueError('oversized release')
    for bundle, parts in groups.items():
        stage(path, bundle, parts, work)
    (work / (hashlib.sha256(data).hexdigest() + '.json')).write_bytes(data)
    return data
