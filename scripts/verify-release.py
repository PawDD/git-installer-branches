#!/usr/bin/env python3
"""Verify the complete release inventory and create portable integrity records."""
import hashlib
import json
from pathlib import Path
import re
import subprocess
import zipfile

root = Path(__file__).resolve().parent.parent
package = json.loads((root / 'package.json').read_text())
lock = json.loads((root / 'package-lock.json').read_text())
version = package['version']
assert lock['version'] == lock['packages']['']['version'] == version
assert re.search(r'^Version: ' + re.escape(version) + r'$', (root / 'git-installer.php').read_text(), re.M)
assert re.search(r'^Stable tag: ' + re.escape(version) + r'$', (root / 'readme.txt').read_text(), re.M)
assert re.search(r'^## ' + re.escape(version) + r'$', (root / 'CHANGELOG.md').read_text(), re.M)
archive = root / 'releases' / f"{package['name']}-{version}.zip"
files = {root / name for name in ['LICENSE', 'THIRD-PARTY-LICENSES.txt', 'readme.txt', 'git-installer.php', 'assets/react.production.min.js', 'assets/react-dom.production.min.js']}
for directory in ['assets/dist', 'assets/fonts', 'src', 'public']:
    files.update(p for p in (root / directory).rglob('*') if p.is_file())
expected = {package['name'] + '/' + str(p.relative_to(root)): p for p in files}
with zipfile.ZipFile(archive) as z:
    assert z.testzip() is None, 'Corrupt ZIP'
    names = [entry.filename for entry in z.infolist() if not entry.is_dir()]
    assert len(names) == len(set(names)), 'Duplicate ZIP entries'
    assert set(names) == set(expected), 'Unexpected or missing packaged files'
    for name, path in expected.items():
        assert not path.is_symlink(), f'Symlink in release: {name}'
        assert z.read(name) == path.read_bytes(), f'Packaged file differs: {name}'
    assert z.read(package['name'] + '/public/fetchPackageZip.php') == (root / 'public/fetchPackageZip.php').read_bytes()
checksum = hashlib.sha256(archive.read_bytes()).hexdigest()
archive.with_suffix('.zip.sha256').write_text(f'{checksum}  {archive.name}\n')
manifest = {
    'version': version,
    'sourceCommit': subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=root, text=True).strip(),
    'archive': archive.name,
    'sha256': checksum,
    'files': {name: hashlib.sha256(path.read_bytes()).hexdigest() for name, path in sorted(expected.items())},
}
archive.with_suffix('.manifest.json').write_text(json.dumps(manifest, indent=2) + '\n')
print(f'Verified {archive.name}: version, integrity and {len(files)} source-identical files; SHA-256 and manifest written.')
