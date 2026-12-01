"""Build the release zip of the Goede Hosting plugin.

    python bin/build-zip.py [out.zip]

Default output: dist/goede-hosting.zip (the asset name the updater looks for in a
GitHub Release). The zip holds one folder, goede-hosting/, with the plugin files that git
tracks (git ls-files); development files (bin, dist, tests, phpcs.xml.dist, .gitignore) are left out.
Checks that the Version header and GOEDE_HOSTING_VERSION match.

Then signs the zip (bin/sign-zip.php, needs PHP): <out.zip>.sig next to it. Upload both to the
GitHub Release as goede-hosting.zip and goede-hosting.zip.sig; sites install nothing without a valid
signature. Without the signing key the zip is built anyway, with a warning.
"""
import re
import subprocess
import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SKIP_TOP = {'.git', 'bin', 'dist', 'tests', '.gitignore', '.gitattributes', 'phpcs.xml.dist'}

main = (ROOT / 'goede-hosting.php').read_text(encoding='utf-8')
header = re.search(r'^\s*\*\s*Version:\s*(\S+)', main, re.M)
const = re.search(r"define\(\s*'GOEDE_HOSTING_VERSION',\s*'([^']+)'", main)
if not header or not const or header.group(1) != const.group(1):
	raise SystemExit('Version header and GOEDE_HOSTING_VERSION differ: %s / %s' % (header and header.group(1), const and const.group(1)))
version = header.group(1)

# Only files git knows: a stray local file (.env, notes, backups) is never shipped and signed.
git = subprocess.run(['git', '-C', str(ROOT), 'ls-files', '-z'], capture_output=True, text=True, encoding='utf-8')
if git.returncode != 0:
	raise SystemExit('git ls-files failed: ' + git.stderr.strip())
tracked = sorted(n for n in git.stdout.split('\0') if n)
dirty = subprocess.run(['git', '-C', str(ROOT), 'status', '--porcelain', '--', '.', ':!dist'], capture_output=True, text=True, encoding='utf-8').stdout.strip()
if dirty:
	# The zip holds the committed file list: a new file that is not committed would be missing.
	raise SystemExit('Not built: the plugin has uncommitted changes. Commit first:\n' + dirty)

out = Path(sys.argv[1]) if len(sys.argv) > 1 else ROOT / 'dist' / 'goede-hosting.zip'
out.parent.mkdir(parents=True, exist_ok=True)
count = 0
with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as z:
	for name in tracked:
		rel = Path(name)
		f = ROOT / rel
		if f.is_file() and rel.parts[0] not in SKIP_TOP:
			z.write(f, 'goede-hosting/' + rel.as_posix())
			count += 1
print('plugin %s: %s (%d files, %d KB)' % (version, out, count, out.stat().st_size // 1024))

sign = subprocess.run(['php', '-d', 'extension=sodium', str(ROOT / 'bin' / 'sign-zip.php'), str(out)], capture_output=True, text=True)
if sign.returncode == 0:
	print(sign.stdout.strip())
else:
	print('WARNING: not signed, sites will refuse this zip as an update: ' + (sign.stderr or sign.stdout).strip())
