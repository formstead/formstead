#!/usr/bin/env python3
"""Build clean-install and update ZIPs without copying local private storage."""

from pathlib import Path
import hashlib
import json
import re
import zipfile

root = Path(__file__).resolve().parent.parent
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
manifest = {
    'format': 'formstead-release-v1', 'engine': engine, 'version': version, 'php': 80500,
    'schema': int(re.search(r'const SCHEMA_VERSION = (\d+)', bootstrap).group(1)),
    'files': {path.relative_to(root).as_posix(): hashlib.sha256(path.read_bytes()).hexdigest() for path in sorted(files)},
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


for package_type in ('install', 'update'):
    destination = root / 'dist' / f'formstead-{version}-{package_type}.zip'
    with zipfile.ZipFile(destination, 'w', compression=zipfile.ZIP_DEFLATED) as archive:
        write_entry(archive, 'manifest.json', json.dumps(manifest, indent=2))
        for path in sorted(files):
            write_entry(archive, path.relative_to(root).as_posix(), path.read_bytes())
        if package_type == 'install':
            for folder in ('formstead/storage/', 'formstead/storage/sessions/'):
                info = zipfile.ZipInfo(folder)
                info.create_system = 3
                info.external_attr = (0o40700 << 16) | 0x10
                archive.writestr(info, '')

    write_checksum(destination)
