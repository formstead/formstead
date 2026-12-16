#!/usr/bin/env python3
"""Build clean-install and update ZIPs without copying local private storage."""

from pathlib import Path
import argparse
import base64
import hashlib
import io
import json
import re
import zipfile

root = Path(__file__).resolve().parent.parent
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--from-0.1.0', dest='from_0_1_0', type=Path, metavar='INSTALL_ZIP',
                    help='also build the transition ZIP using the original published 0.1.0 install ZIP')
args = parser.parse_args()
bootstrap = (root / 'formstead/src/bootstrap.php').read_text()
version = re.search(r"const VERSION = '([^']+)'", bootstrap).group(1)
updater_paths = ['formstead/updater.php', 'public_html/update.php']
engine = int(re.search(r'const PROTOCOL = (\d+);', (root / updater_paths[0]).read_text()).group(1))
launcher_engine = int(re.search(r'const FORMSTEAD_UPDATE_PROTOCOL = (\d+);', (root / updater_paths[1]).read_text()).group(1))
if engine != launcher_engine:
    raise SystemExit('Updater and public launcher use different protocols.')
(root / 'dist').mkdir(exist_ok=True)

files = [root / name for name in (
    'LICENSE', 'THIRD-PARTY.md', 'INSTALL.md', 'UPGRADE.md',
    'public_html/.htaccess', 'public_html/index.php', 'public_html/update.php',
    'formstead/.htaccess', 'formstead/bin/formstead', 'formstead/updater.php',
)]
for pattern in ('formstead/src/*.php', 'formstead/views/*.php', 'public_html/assets/*.css', 'public_html/assets/*.js'):
    files.extend(root.glob(pattern))
phpmailer = root / 'formstead/vendor/phpmailer'
files.extend(phpmailer / name for name in ('LICENSE', 'src/Exception.php', 'src/PHPMailer.php', 'src/SMTP.php'))
entries = {path.relative_to(root).as_posix(): path.read_bytes() for path in sorted(files)}
manifest = {
    'format': 'formstead-release-v1', 'engine': engine, 'version': version, 'php': 80500,
    'schema': int(re.search(r'const SCHEMA_VERSION = (\d+)', bootstrap).group(1)),
}


def transition_entries(original_zip):
    original_zip_hash = '3083d129055fe44b9ccbe6093c70b431f6f52c645d7478b5aa0a699c855274fe'
    original_bytes = original_zip.read_bytes()
    if hashlib.sha256(original_bytes).hexdigest() != original_zip_hash:
        raise SystemExit('Use the original published Formstead 0.1.0 install ZIP for this transition.')
    with zipfile.ZipFile(io.BytesIO(original_bytes)) as original:
        original_engine, original_launcher = (original.read(path) for path in updater_paths)
    if engine != 1 or manifest['schema'] != 1 or original_launcher != entries[updater_paths[1]]:
        raise SystemExit('This transition requires the original launcher, protocol and schema.')
    new_engine = entries[updater_paths[0]]
    transition = (root / 'scripts/update-from-0-1-0.php').read_text().replace(
        '@ORIGINAL_UPDATER_HASH@', hashlib.sha256(original_engine).hexdigest()
    ).replace(
        '@NEW_UPDATER_HASH@', hashlib.sha256(new_engine).hexdigest()
    ).replace(
        '@NEW_UPDATER_BASE64@', base64.b64encode(new_engine).decode('ascii')
    )
    return entries | {
        updater_paths[0]: original_engine,
        'formstead/src/update-from-0-1-0.php': transition.encode(),
        'formstead/src/bootstrap.php': (
            bootstrap + "\nif (defined('FORMSTEAD_UPDATE_PROTOCOL')) {\n"
            "    require_once __DIR__ . '/update-from-0-1-0.php';\n}\n"
        ).encode(),
    }


def write_entry(archive, name, contents):
    # Fixed metadata makes a fresh checkout produce the same release checksums.
    entry = zipfile.ZipInfo(name)
    entry.create_system = 3
    entry.external_attr = 0o100644 << 16
    archive.writestr(entry, contents, compress_type=zipfile.ZIP_DEFLATED)


def write_checksum(destination):
    digest = hashlib.sha256(destination.read_bytes()).hexdigest()
    destination.with_suffix('.zip.sha256').write_text(f'{digest}  {destination.name}\n')
    print(destination)
    print('SHA256 ' + digest)


def build_package(package_type, contents):
    destination = root / 'dist' / f'formstead-{version}-{package_type}.zip'
    with zipfile.ZipFile(destination, 'w', compression=zipfile.ZIP_DEFLATED) as archive:
        package_manifest = manifest | {
            'files': {name: hashlib.sha256(contents[name]).hexdigest() for name in sorted(contents)},
        }
        write_entry(archive, 'manifest.json', json.dumps(package_manifest, indent=2))
        for name in sorted(contents):
            write_entry(archive, name, contents[name])
        if package_type == 'install':
            for folder in ('formstead/storage/', 'formstead/storage/sessions/'):
                info = zipfile.ZipInfo(folder)
                info.create_system = 3
                info.external_attr = (0o40700 << 16) | 0x10
                archive.writestr(info, '')

    write_checksum(destination)


packages = {'install': entries, 'update': entries}
if args.from_0_1_0 is not None:
    if args.from_0_1_0.resolve() == (root / 'dist' / f'formstead-{version}-install.zip').resolve():
        raise SystemExit('Keep the original 0.1.0 ZIP outside the build output directory.')
    packages['update-from-0.1.0'] = transition_entries(args.from_0_1_0)
for package_type, contents in packages.items():
    build_package(package_type, contents)
