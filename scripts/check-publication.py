#!/usr/bin/env python3
"""Check the public source inventory and fork-owned Git history for local files."""
from pathlib import Path, PurePosixPath
import re
import subprocess
import sys

root = Path(__file__).resolve().parent.parent

def git(*args):
    return subprocess.check_output(['git', *args], cwd=root)

def allowed(name):
    parts = PurePosixPath(name).parts
    filename = parts[-1]
    return not (
        filename in {'AGENTS.md', 'FORK-PREPARATION.md', 'wp-config.php'}
        or filename == '.env' or filename.startswith('.env.')
        or filename.endswith(('.pem', '.key', '.sql', '.log'))
        or parts[0] in {'node_modules', 'releases', '.codex', '.idea', '.vscode'}
    )

readme = (root / 'README.md').read_text(encoding='utf-8')
match = re.search(r'main commit\s+`([0-9a-f]{40})`', readme)
if not match:
    sys.exit('Could not identify the reviewed upstream base in README.md.')
upstream_base = match.group(1)
try:
    git('cat-file', '-e', f'{upstream_base}^{{commit}}')
except subprocess.CalledProcessError:
    sys.exit(f'Reviewed upstream base {upstream_base} is unavailable locally.')

checked = set()
for revision in git('rev-list', '--all', f'^{upstream_base}').decode().splitlines():
    names = git('ls-tree', '-r', '--name-only', '-z', revision).decode().split('\0')
    checked.update(name for name in names if name)
checked.update(name for name in git('ls-files', '-z').decode().split('\0') if name)
current = git('ls-tree', '-r', '--name-only', '-z', 'HEAD').decode().split('\0')
if any(PurePosixPath(name).name == '.DS_Store' for name in current if name):
    sys.exit('A .DS_Store file is present in the current publication tree.')
blocked = sorted(name for name in checked if not allowed(name))
if blocked:
    print('Local/private files found in publication history:', *blocked, sep='\n', file=sys.stderr)
    sys.exit(1)
assert (root / 'LICENSE').is_file(), 'Original license missing'
print(f'Publication inventory passed: {len(checked)} paths across all reachable commits and tracked files.')
print('This inventory check complements secret scanning; it is not a guarantee that no sensitive data exists.')
