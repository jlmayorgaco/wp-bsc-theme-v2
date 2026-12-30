# BOL01 · Aislar la bolsa al cambiar de conversación — evidencia

Base `12b324b` (MVP2), alias `sonnet-bol01`. Solo fuentes: el bundle se compiló en el scratchpad (`tools/build-bsc-chat-app.cjs`, `build()` en memoria); `assets/app/*` no se tocó.

## Resultado inicial (antes del cambio, bundle de `assets/app`)
- `bsc-chat-app06.spec.js` base: verde. Los tres casos nuevos de reordenación A→B→A ya pasaban (la lectura por visita con id+generación existía): quedan como regresión.
- Fallaban (rojo antes, verde después): buscador activo sin tomar el chat; sondeo de la bolsa vacía o negada cada 10 s; hilo reasignado que seguía en lista/historial/bolsa; 404 al releer el historial.

## Cambios
- `store.js`: `dropThreads`, `reconcileThreads` (una primera página sin `next_cursor` es la lista visible completa: lo ausente se retira), `shouldPollCart`; `windowState` lee `thread.window` (SEC03) antes que `window_until`.
- `Inbox.jsx`: la lista reconcilia con `reconcileThreads`; `dropThread` (404 del hilo, de `/messages` o de `/cart`, o hilo ausente de la lista completa) retira el hilo, deja «Conversación no disponible», limpia historial y bolsa y borra solo los borradores/órdenes de ese hilo. Un 404 de la bolsa ya NO se toma por bolsa vacía (SEC01: vacía = 200 con `version 0`). El sondeo de 10 s solo corre con una bolsa cargada de este hilo y con contenido. 422 `bsc_chat_window_closed`: relee el hilo, avisa que la ventana cerró y conserva el borrador (no dice «No se confirmó el envío»).
- `Cart.jsx`: buscador y «Buscar» desactivados con explicación (`data-state="catalog-locked"`, `aria-describedby`) si no eres titular en `human` o no hay permiso; no consulta `products`.
- `api.js` (fuera de la lista de la ficha, cambio mínimo): `ApiError.code` se rellena con el `code` del cuerpo de error (necesario para el 422).
- `live.js`: un tema detenido por 401/403 se reactiva cuando una vista vuelve a suscribirse (si no, al volver a Conversaciones no había sondeo de la lista).
- `InboxController.php` / `InboxQueries.php`: NO tocados. No se emite `remove` en el servidor: `/changes` solo omite lo no visible y emitir `remove` para hilos que la persona nunca vio filtraría su existencia; la app además no usa `/changes` (usa `threads`). El retiro se resuelve en cliente.
- Specs: `bsc-chat-app06.spec.js` (+8 casos, `BSC_BOL01_BUNDLE`, doble con 200 vacío, `state.hide`), `bsc-chat-app02.spec.js` y `bsc-chat-msg01.spec.js` (doble de «sin bolsa» ahora 200 vacío). `msg01` caso 403: ahora espera a que la bandeja bloqueada se desmonte antes de `page.goBack()` (la URL cambia antes que la vista).

## Comandos y resultados (bundle compilado en scratchpad)
Entorno: `BSC_WP_ROOT` con barras invertidas de Windows (con `/` el doble de WordPress devuelve 404 a los assets por `startsWith`).
- `app06 --project=desktop`: 25 passed. `--project=mobile`: 25 passed (viewport 390 incluido en el caso móvil existente).
- `msg01 desktop`: 10 passed; caso 403 8/8 consecutivas tras el arreglo (antes ~3/6 fallaban).
- `sec03 desktop`: 9 passed.
- `app02 desktop` (usa el bundle de `assets/app`, sin variable de bundle): 19 passed, 1 failed («fuera de ventana», depende de la ventana SEC03 aún sin compilar en `assets/app`); no relacionado con estos cambios.
- Casos nuevos contra el bundle antiguo: 6 rojos, 2 verdes; contra el nuevo: todos verdes (3 ejecuciones consecutivas estables).
- Cero solicitudes fuera de `example.invalid`.

## Límites sin verificar
- Lista con más de una página: un hilo reasignado que sale de la primera página solo se retira al abrirlo (404) o al paginar; no hay `remove` del servidor.
- 1366×768 solo cubierto por el layout de escritorio 1440; no se hizo prueba visual dedicada.
- Sin prueba contra WordPress real ni la API PHP; los dobles reflejan SEC01/SEC03.

## Reversión
Revertir los archivos listados y recompilar `assets/app`. No hay migraciones ni datos.
