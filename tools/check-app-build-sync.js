const fs = require('fs');
const path = require('path');
const { build } = require('./build-bsc-chat-app.cjs');

// Recompila en memoria y falla si lo versionado no coincide con las fuentes de plugins/bsc-chat/app/src.
const rootDir = path.resolve(__dirname, '..');

function normalize(value) {
  return String(value).replace(/\r\n/g, '\n');
}

build()
  .then((expected) => {
    let failed = false;
    for (const [relative, content] of Object.entries(expected)) {
      const target = path.join(rootDir, relative);
      if (!fs.existsSync(target)) {
        console.error(`App build sync failed: missing ${relative}.`);
        failed = true;
      } else if (normalize(fs.readFileSync(target, 'utf8')) !== content) {
        console.error(`App build sync failed: ${relative} does not match plugins/bsc-chat/app/src.`);
        failed = true;
      }
    }
    if (failed) {
      console.error('Run npm run build:app and commit the generated files.');
      process.exit(1);
    }
    console.log(`App build sync passed: ${Object.keys(expected).length} file(s) match plugins/bsc-chat/app/src.`);
  })
  .catch((error) => {
    console.error(`App build sync failed: ${error.message}`);
    process.exit(1);
  });
