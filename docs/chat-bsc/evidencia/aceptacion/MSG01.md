# MSG01 · Mantener el texto escrito durante un envío

Base `1139530` (MVP2), ejecutor luna-msg01. Todo dato es sintético; cero solicitudes a proveedores reales (el spec lo comprueba).

## Cambios
- `sections/conversations/store.js`: `createSession(userId)` y `purgeSession`. Borradores y órdenes en curso (clave de idempotencia + cuerpo) viven solo en `Map` de memoria, por hilo y modo. Un `userId` no válido (0, vacío) usa mapas que no retienen nada.
- `shell/Shell.jsx`: una sesión de memoria por persona; al cambiar de persona o desmontar se purga. Se purga al perder el acceso (403); con sesión vencida (401) se conserva.
- `Inbox.jsx`: el envío en curso es por hilo (`busyIds`); un envío pendiente en A no bloquea a B. Tras el acuse sube `draftRev`.
- `Composer.jsx`: el editor relee el borrador al subir `draftRev` (un editor montado durante la espera ya no conserva el texto enviado). El fallo de una respuesta queda ligado a su modo y no lo borra guardar una nota ni lo pinta bajo la nota. Un acuse de texto ya no cierra paneles ajenos.
- Inbox: `purge()` vacía mapas y sube `draftRev`, así el editor deja de mostrar el texto; el aviso de sesión vencida conserva «Tus borradores siguen en esta pantalla».
- Ya existía y se conserva: acuse que solo borra el borrador si sigue igual al enviado; reintento con la misma clave si el texto es idéntico.

## Resultado inicial (antes)
Spec nuevo contra el bundle comprometido: 4 de 7 fallan (A2 tras acuse, acuse tardío con regreso al hilo, fallo/nota, recarga).

## Después (bundle compilado en scratchpad, no en `assets/`)
`BSC_MSG01_BUNDLE=<app.js> npx --no-install playwright test tests/e2e/smoke/bsc-chat-msg01.spec.js --project=desktop --workers=1 --retries=0` → 10/10.
Copia temporal de `bsc-chat-app02.spec.js` apuntando al mismo bundle → 20/20 (copia temporal borrada).

| Criterio | Esperado | Observado |
|---|---|---|
| A1, teclear A2, acuse | A2 visible, solo A1 enviado | Cumple |
| B1 con A pendiente | comando y clave propios | Cumple (claves distintas, efectos=2) |
| Fallo / acuse perdido, reintento | mismo texto, misma clave, un solo efecto | Cumple; texto distinto = clave nueva |
| Nota | nunca por `/messages`, fallo de respuesta no la contamina | Cumple |
| Cambiar de hilo y de sección | borradores (respuesta y nota) siguen | Cumple |
| Recargar | lo no enviado se descarta; nada en sessionStorage/localStorage | Cumple |
| Permiso retirado (403) | tras recuperarse y reabrir la sección: editor y nota vacíos, y el mismo texto usa clave de idempotencia nueva | Cumple. Con `purge()` anulado en una copia del bundle el caso falla (editor conserva el texto) |
| Sesión vencida (401) | borrador en el editor, storage vacío | Cumple |
| Otra persona / userId 0 | no ve borradores ajenos; 0 no retiene nada | Cumple |
| 1366×768 y 390×844 | barra y menú nativos, teclado (Ctrl+Enter), recuperación tras error | Cumple |

Nota: el spec acepta `BSC_MSG01_PLUGIN` (copia de las fuentes PHP de HEAD) porque el árbol tenía trabajo ajeno a medias que impedía renderizar la página. Una corrida completa falló una vez en el caso 403 (espera del título tras Atrás) y luego pasó 6 veces seguidas; posible carrera sin diagnosticar.

## Límites sin verificar
- Cambio de persona dentro de la misma carga de la app no se puede simular en e2e; se probó con cargas nuevas con otro id y con la purga en `Shell.jsx` por lectura.
- No se probó en WordPress real ni en otros navegadores.
- El spec es una copia del arnés de APP02 con un override del bundle (`BSC_MSG01_BUNDLE`).

## Reversión
Revertir los cuatro archivos fuente y recompilar. No se guarda nada en el navegador.
