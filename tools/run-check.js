'use strict';

// Un único punto de entrada: compila y valida todo, y se detiene en el primer error.
// Uso: npm run check
const { spawnSync } = require('child_process');

const steps = [
  ['compile:css', 'compilar Sass a CSS (sass/ -> CSS versionado)'],
  ['build:app', 'compilar la app React del chat (app.js)'],
  ['build:chat-copy', 'regenerar el catálogo de textos del chat (generated/copy.php)'],
  ['lint', 'todos los lint:* (codificación, URLs, JS, SCSS, Stylelint, CSS/app/copia sincronizados, PHP)'],
];

for (const [index, [script, label]] of steps.entries()) {
  console.log(`\n[check ${index + 1}/${steps.length}] npm run ${script} - ${label}`);
  const result = spawnSync(`npm run ${script}`, { stdio: 'inherit', shell: true });
  if (result.status !== 0) {
    console.error(`\nnpm run check FALLÓ en el paso ${index + 1}/${steps.length}: npm run ${script}.`);
    console.error('Corrige el error de arriba y vuelve a ejecutar npm run check. No se ejecutaron los pasos siguientes.');
    process.exit(result.status || 1);
  }
}

console.log('\nnpm run check: todos los pasos pasaron.');
