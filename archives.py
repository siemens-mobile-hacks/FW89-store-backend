"""Read release metadata without extracting files or running package code."""
import re
from collections import defaultdict
from zipfile import ZipFile, ZIP_STORED, ZIP_DEFLATED


def required(fields, key):
    values = fields[key]
    if len(values) != 1 or not values[0].strip():
        raise ValueError(f'expected one nonempty {key}')
    return values[0]


def package(z, text):
    fields = defaultdict(list)
    for line in text.splitlines():
        key, sep, value = line.partition('=')
        if not sep:
            raise ValueError('expected key=value')
        fields[key].append(value)
    if not text.startswith('fw89-package=2\n') or required(fields, 'fw89-package') != '2':
        raise ValueError('unsupported fw89-package')
    name = required(fields, 'name')
    version = required(fields, 'version')
    if not re.fullmatch(r'[a-z0-9][a-z0-9._-]{0,30}', name):
        raise ValueError('invalid package name')
    if not re.fullmatch(r'[0-9]+(?:\.[0-9]+){0,2}', version):
        raise ValueError('invalid package version')
    for resource in fields['res']:
        z.getinfo('share/' + resource)
    members = fields['elf'] + fields['bin'] + fields['pkg']
    if (not members and not fields['res']) or any(not z.getinfo(m).file_size for m in members):
        raise ValueError('missing or empty package contents')
    title = required(fields, 'title') if fields['title'] else name
    return dict(name=name, version=version, title=title, collection=bool(fields['pkg']))


def firmware(z, text):
    fields = defaultdict(list)
    for line in text.splitlines():
        if not line.strip() or line.lstrip().startswith('#'):
            continue
        key, sep, value = line.partition(':')
        if not sep:
            raise ValueError('expected key: value')
        fields[key.strip().lower()].append(value.strip())
    if not 1 <= len(fields['file']) <= 16:
        raise ValueError('expected 1 to 16 File entries')
    for key, limit in [('name', 63), ('version', 31), ('image', 63), ('description', 511)]:
        if len(' '.join(fields[key]).encode()) > limit:
            raise ValueError(f'{key} exceeds {limit} bytes')
    end = 0x80000
    parts = []
    for line in fields['file']:
        offset, member = line.split(None, 1)
        parts.append((int(offset, 0), member))
    layouts = ' '.join(fields['layout']).split()
    # Without a Layout the file is for SGOLD2. SGOLD's small Start piece has a header of its own.
    core = 0x840000 if layouts else 0x80000
    if core not in dict(parts):
        raise ValueError(f'expected a firmware part at {core:#x}')
    header_id = None
    for offset, member in sorted(parts):
        size = z.getinfo(member).file_size
        if offset < end or offset % 2 or not size:
            raise ValueError('overlapping, unaligned or empty firmware part')
        end = offset + size
        if offset == core:
            with z.open(member) as f:
                header = f.read(256)
            if (len(header) < 256 or header[60:68] != b'CJKTFW89'
                    or int.from_bytes(header[92:96], 'little') > size):
                raise ValueError('invalid FW89 image header')
            header_id = header[84:92].rstrip(b'\0').decode('ascii')
    return dict(name=required(fields, 'name'), version=required(fields, 'version'),
                description='\n'.join(fields['description']),
                images=' '.join(fields['image']).replace(',', ' ').lower().split(), header_id=header_id,
                layouts=layouts)


def metadata(path):
    if path.suffix == '.pkg89' and path.stat().st_size > 8 << 20:
        raise ValueError('package exceeds FW89 limit of 8 MiB')
    with ZipFile(path) as z:
        if len(set(z.namelist())) != len(z.infolist()):
            raise ValueError('duplicate ZIP member')
        if any(i.flag_bits & 1 or i.compress_type not in (ZIP_STORED, ZIP_DEFLATED)
               for i in z.infolist()):
            raise ValueError('encrypted or unsupported ZIP member')
        if z.getinfo('manifest').file_size > 8192:
            raise ValueError('manifest too large')
        if sum(i.file_size for i in z.infolist()) > 128 << 20:
            raise ValueError('uncompressed archive exceeds 128 MiB')
        bad = z.testzip()
        if bad is not None:
            raise ValueError(f'corrupt member {bad}')
        read = firmware if path.suffix == '.upd89' else package
        return read(z, z.read('manifest').decode('utf-8-sig'))
