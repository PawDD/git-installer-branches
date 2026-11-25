const fs = require('fs');
const archiver = require('archiver');
const pkg = require('../package.json');
const prefix = `${pkg.name}/`;

fs.mkdirSync('releases', { recursive: true });
const output = fs.createWriteStream(`releases/${pkg.name}-${pkg.version}.zip`);
const archive = archiver('zip', { zlib: { level: 9 } });
output.on('close', () =>
  console.log(`Installer created: ${output.path} (${archive.pointer()} bytes)`)
);
output.on('error', (err) => {
  throw err;
});
archive.on('warning', (err) => {
  throw err;
});
archive.on('error', (err) => {
  throw err;
});
archive.pipe(output);

for (const file of [
  'LICENSE',
  'THIRD-PARTY-LICENSES.txt',
  'readme.txt',
  'git-installer.php',
  'assets/react.production.min.js',
  'assets/react-dom.production.min.js',
]) {
  archive.file(file, { name: prefix + file });
}
for (const directory of ['assets/dist', 'assets/fonts', 'src', 'public']) {
  archive.directory(directory, prefix + directory);
}
archive.finalize().catch((err) => {
  throw err;
});
