# FIN01 · Cerrar el producto local con evidencia reproducible

[Especificación](../../plan/tickets/FIN01.md) · Issue #261 · [Corte local](../CORTE-LOCAL.md)

**Estado: parcial. Ejecutado en local; el ensayo da `bloqueado`.** Depende de REV01, REV02 y OPS11, sin cierre en `estado.json`. Pendiente de revisión independiente.

## Qué añade

| Archivo | Función |
|---|---|
| `tests/lote-14-ensayo.php` | Comando único: reúne mocks, suites, sondas y preflight, y comprueba requisitos. |
| `tests/lote-14-escenarios.php` | Traspaso, caída, conciliación e interruptores sobre las clases reales, con almacenes y transporte en memoria. |
| `tests/lote-14-preflight.php` | Ejecuta `InstallCommand::preflight --check` sobre una salida guardada. |
| `tests/lote-14-local.php` | Pruebas del ensayo: rechazo, ausencia, omisión, fallo, reintento y éxito. |

## Criterios

| Criterio | Qué hace el ensayo | Estado |
|---|---|---|
| Matriz de QA12, instalación limpia, actualización y cola con el administrador cerrado | Los marca «omitido»; con un documento pasan a `declarado`, nunca a `ok`. No los ejecuta. | Pendiente |
| Versión, semilla, comandos, resultado y revisión; ninguna omisión en verde | El informe trae versión, semilla, comandos y estado por elemento. Una suite que sale en 0 declarando omisiones (`OPS09` sin MySQL) no cuenta. | Ejecutado en local: `OPS09` queda `omitido` sin MySQL y `ok` con él. Falta la revisión |
| Practicar sin clave; desactivar conserva datos | Solo evidencia declarada. | Pendiente |
| Repetir desde limpio y tras interrupción, sin duplicados ni datos personales | El ensayo no guarda estado. Sin rutas, claves ni valores del manifiesto en la salida. El reintento tras una caída no reenvía. | Parcial: pasan la repetición con la misma semilla, el reintento y la salida sin rutas. No se repitió desde una instalación limpia |

## Verificación a cargo del controlador

La prueba local **no necesita base de datos** y no debe quedar a la espera de un entorno con MySQL.

```sh
bash tools/chat-test.sh --php tests/lote-14-local.php
bash tools/chat-test.sh --php tests/lote-14-ensayo.php --semilla=14
bash tools/chat-env.sh up
bash tools/chat-env.sh php tests/lote-14-ensayo.php --semilla=14
bash tools/chat-test.sh --php plugins/bsc-chat/tests/run.php BI09
for f in tests/lote-14-*.php; do bash tools/chat-test.sh --php -l "$f"; done
npm run check
node docs/chat-bsc/plan/tablero.cjs check
git diff --check
```

La prueba local exige que las comprobaciones que corren sin base (mocks, escenarios, SUP01, SUP02, OPS09 y guardias REV02) no estén en fallo.

## Resultados observados

Salidas entregadas por quien ejecutó las pruebas con PHP 8.2.29 local y MySQL 8.0.35 aislado y desechable. Quien redacta no ejecutó nada. La versión de PHP consta en el informe; la de MySQL es la declarada al entregarlo.

| Ejecución | Resultado observado | Código numérico | Totales |
|---|---|---|---|
| `php tests/lote-14-local.php` | 58/58 comprobaciones, todas `PASS` | No figura en el texto recibido | 0 `FAIL` |
| `php tests/lote-14-ensayo.php --semilla=14`, sin DB | `bloqueado` | No figura en el texto recibido | 90 elementos: 50 `ok`, 14 `omitido`, 26 `pendiente`, 0 `fallo` |
| El mismo, con DB desechable | `bloqueado` | No figura en el texto recibido | 90 elementos: 55 `ok`, 9 `omitido`, 26 `pendiente`, 0 `fallo` |
| `BI09` por separado | Sin salida recibida | Sin dato | Sin dato |
| `php -l`, `npm run check`, `tablero.cjs check` y `git diff --check` | Sin salida recibida | Sin dato | Sin dato |

Según el código, `bloqueado` corresponde a 2 y una prueba local sin fallos a 0. Son valores deducidos, no observados.

Los totales se contaron sobre `items`. Identificación común a los dos ensayos:

- Tema `2.1.3`.
- Commit base `7c74ea58832b92363d6d1c265c102d26e42da61d`. El lote no está confirmado en ese commit.
- Huella `1360a60b38d59b9baebefb84a9b99d901c37d3f916ef63ade0e3c00f50c4d477`.

Diferencias entre los dos ensayos:

| Suite | Sin DB | Con DB desechable |
|---|---|---|
| `SUP01`, `SUP02` | `ok` | `ok` |
| `OPS09` | `omitido` | `ok` |
| `CAN01`, `CAN03`, `IA15`, `CON04` | `omitido` | `ok` |

En los dos, `mocks` (28 contratos con dobles) y `rev02:guardias` quedan en `ok`, y `rev02:A1` en `pendiente`. Las tres fichas quedan `bloqueado`. La captura con DB muestra los acentos mal codificados; los estados se leen sin ambigüedad.

Omitidos en ambos: `activos`, `suites_completas`, `playwright`, `matriz_qa12`, `instalacion_limpia`, `actualizacion_cola`, `desactivacion`, `revision_independiente` y `preflight`.

La revisión anterior pidió corregir (preflight con BOM y falta de ejecución). Los casos de preflight con BOM y de más de 64 KB pasan, y ninguno de los dos ensayos trae elementos en `fallo`. No consta todavía una nueva revisión que lo apruebe.

## BI09

En este árbol (base `7c74ea58` más el lote), `mocks` quedó en `ok` en los dos ensayos e incluye `BI09`. No se recibió su salida por separado ni una ejecución en una copia limpia de la base. Los registros anteriores del repositorio no coinciden:

- En verde: [PAGO01](PAGO01.md) (base `8965e92`) y [VENTA-INTEGRAL](VENTA-INTEGRAL.md) (base `2e98cb7`, lanzador de conectores 27/27).
- En rojo: [QA12](QA12.md) (base `f289cc19`) y [DAT01](DAT01.md) (base `babc0a9`, motivo «Pixel»).

Forma parte de `mocks.php`, así que si vuelve a fallar el ensayo sale con 1 y la prueba local también. En ese caso hay que adjuntar el mensaje exacto y repetir en una copia limpia de `7c74ea58`, sin el lote:

```sh
bash tools/chat-test.sh --php plugins/bsc-chat/tests/integration/BI09.php
```

Solo si falla igual allí es un límite ajeno al lote. La comprobación no se relaja. Cualquier otro fallo hay que corregirlo.

## Evidencia declarada

El manifiesto admite `cuentas` (`sintetica-…`) y `evidencias`: requisito y ruta `docs/….md`. El documento debe contener una línea con la palabra «Requisito», dos puntos y el identificador exacto. El ensayo comprueba esa línea, **no el contenido**: el requisito queda `declarado`, aunque el documento diga «pendiente», y el resultado no pasa de `por_revisar` (salida 3). La aceptación sigue siendo de quien revisa. `cuentas` es solo una barrera de entrada: rechaza identificadores reales y ningún escenario los usa.

La [ficha](../../plan/tickets/FIN01.md) pide repetir `CON04` y el recorrido `bsc-chat-app01.spec.js`. `CON04` está en las suites del ensayo (requiere MySQL). El recorrido Playwright queda pendiente.

## Límites

- No hubo acceso externo: ni cuentas, ni proveedores, ni una copia de ensayo para el preflight.
- No hay muestra acordada ni datos de piloto. Nada de lo anterior mide calidad, tiempos, costo ni conversión.
- Los almacenes de los escenarios son memoria. La reserva SQL y las carreras dependen de CAN03 y OPS09, que quedaron en `ok` solo con la DB desechable.
- La huella cubre PHP; un cambio en un fixture JSON no la altera.
- La suite completa, Playwright y `npm run check` no forman parte del ensayo.
- El ensayo no limita el tiempo de cada proceso: una suite colgada lo detiene.
- El bloqueo de cURL y sockets alcanza a los procesos que lanza el ensayo, no a la suite que `run.php` abre aparte. No es un aislamiento de red: las suites dependen de sus dobles y del entorno sin credenciales.
- Una variable `BSC_CHAT_*` en el entorno (salvo `BSC_CHAT_TEST_DB_*`) hace que se rechace la ejecución, aunque sea inocua.

## Reversión

Borrar los cuatro `tests/lote-14-*.php` y este corte (`CORTE-LOCAL.md`, `FIN01.md`, `BOT-03.md`, `BOT-04.md`). No hay cambios en código de producción, esquema, banderas ni datos.
