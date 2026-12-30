# SUP01 · Reconciliar una pausa de resultado incierto

Base `1139530` (rama MVP2), árbol compartido con otros ejecutores. Ejecutor: `sonnet-sup01`. Datos sintéticos, sin red externa ni proveedores.

## Resultado inicial
La cabecera ya consultaba de nuevo tras un acuse perdido (APP01). Faltaba: lectura posterior también perdida (se reabría el envío), timeout propio, éxito parcial explicado, permiso retirado dentro del diálogo, alcance por canal visible y el alcance de Web.

## Cambios
- `src/Application/Operations/PauseChannel.php`: pausar un canal que ya está en pausa es idempotente (no escribe ni audita, aunque la versión sea otra). Reanudar sigue exigiendo versión vigente y conciliación: nunca reanuda a ciegas.
- `app/src/api.js`: opción `timeout` en escrituras; al vencer lanza `ApiError(0, timeout)` (resultado incierto).
- `app/src/shell/Header.jsx` (diálogo de pausa, diseño rosa intacto): lista «Estado por canal» (WhatsApp, Instagram y línea de Chat web «esta pausa no lo cubre»); «Comprobando» / «Sin confirmar»; si la lectura también falla, el envío se bloquea (incluso al cerrar y reabrir) y solo queda «Comprobar de nuevo»; tras 403/409 refresca sin pedir confirmación; con `can_pause=false` o sesión caída cierra y avisa; no escribe más canales tras perder el permiso; la clave de idempotencia incluye la cuenta (`config.userId`), canal, versión y acción. Timeout de 15 s.
- `Channels.jsx`: sin cambios; ya declara que la pausa del Centro de control no cubre Web.

## Pruebas
| Comando | Resultado |
|---|---|
| `bash tools/chat-test.sh SUP01 OPS01` | 2 de 2 en verde |
| `bash tools/chat-test.sh APP04` | falla solo `App build sync` (el bundle versionado no coincide con las fuentes; el coordinador recompila; MSG01 también cambia fuentes) |
| `playwright test tests/e2e/smoke/bsc-chat-sup01.spec.js --project=desktop` (bundle compilado en carpeta temporal, `assets/` intacto) | 9 de 9 |
| Copia temporal de `bsc-chat-app01.spec.js` con el mismo bundle (ya eliminada) | 16 de 16 |
| `php -l` PauseChannel.php, SUP01.php | sin errores |

Observado frente a esperado: acuse perdido → «Comprobando» y luego «Activo», una escritura; lectura perdida → sin botón de envío, ni tras reabrir, hasta leer; timeout → comprueba y no reenvía; parcial → «Se aplicó a 1 de 2», alcance «Todos» sin cambiar, reintento con la misma clave; versión vieja → refresca y la siguiente acción usa la versión vigente; 403 con permiso retirado → diálogo cerrado, aviso, botón oculto; sin `can_pause` sin botón; 1366×768 y 390×844 con barra nativa, teclado (Enter/Escape y retorno de foco), sin desborde y cero solicitudes fuera del origen.

## Límites sin verificar
- El recibo de idempotencia real (`RequestGuard`) no se ejercita aquí; el e2e usa un doble con recibos por clave.
- «Cambio de rol» se cubre como retirada de `can_pause` (política y 403), no con roles de WordPress reales.
- Web no se pausa desde este control (el servidor solo admite WhatsApp e Instagram); se informa, no se extiende.
- `.bsc-app__scope` no tiene estilo propio (usa la lista base); un retoque SCSS queda para integración.
- No se probó con navegador real contra bsc.local.

## Reversión
Revertir `PauseChannel.php`, `api.js` y `Header.jsx` a `1139530` y recompilar el bundle; no hay datos ni migraciones.

## Integración del coordinador

La suite completa detectó que OPS07 exige conflicto ante una versión inexistente. Se ajustó: pausar un canal ya en pausa es idempotente con una versión igual o anterior a la vigente; una versión posterior se rechaza como conflicto. SUP01 cubre ambos casos.
