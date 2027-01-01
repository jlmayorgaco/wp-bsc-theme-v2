# CNX06 · Avisos privados y resumen operativo (#231)

Estado: **parcial**. No hay entrega push real. La sesión de implementación no tenía shell y no ejecutó nada.

## Resultados

- `CNX06`, sintaxis, tablero y contratos: correctos según el lanzador, antes de las correcciones de OPS10. Hay que repetirlos porque cambió el retiro de dispositivos.
- `SEC05`, `OPS07`, regresiones restantes y `bsc-chat-cnx06.spec.js`: pendientes, sin resultado. El spec requiere recompilar.
- El retiro de dispositivos espera a la asignación inicial del equipo; lo prueba `OPS10.php`.

## Criterios y pruebas

| Criterio | Dónde | Prueba prevista |
|---|---|---|
| Sin dueño y pasado el umbral: un aviso simulado; al tomar, ninguno | `AutoAssign`, `NotifyTeam` | `CNX06.php` |
| Aviso sin datos personales; reintento y respaldo por correo | `NotifyTeam`, `notify-worker.js` | `CNX06.php`, `bsc-chat-ux14.spec.js` |
| Resumen diario único en hora de tienda | `DailyDigest` (ya existía) | `CNX06.php` |
| Revocar permiso o equipo elimina los dispositivos | `Module::forget_if_revoked`, `forget_revoked_accounts` | `CNX06.php` |
| Retirar el permiso en el navegador borra el endpoint en la siguiente visita a Inicio, con reintento | `notify.js` (`prune`), `shell/Device.jsx` | `bsc-chat-cnx06.spec.js` |
| Sin push queda el aviso interno | `shell/Device.jsx`, Inicio y cabecera | `bsc-chat-cnx06.spec.js` |
| Ningún worker controla la tienda | `Admin/Manifest.php`: alcance `admin.php?page=bsc-chat` | `CNX06.php` |
| Suscripción voluntaria, teclado, recuperación, 1366×768 y 390×844 | `Device.jsx`, `notify.js` | `bsc-chat-cnx06.spec.js` |

## Pasos para verificar

1. `bash tools/chat-test.sh CNX06`, y también `ADM12`, `SEC05`, `F01`, `OPS07`, `APP01`, `PERF01`.
2. Recompilar la app y ejecutar `npx --no-install playwright test tests/e2e/smoke/bsc-chat-cnx06.spec.js --workers=1 --retries=0`.

## Límites

- `WebPush` no tiene transporte conectado: fuera de simulación el envío push devuelve «no entregado» y queda el correo. Falta decidir y configurar claves y transporte.
- Worker, permiso de avisos y notificaciones no se probaron en un navegador ni en un teléfono reales. El spec usa un navegador simulado.
- Los avisos ya mostrados se cierran cuando la aplicación abierta en ese dispositivo ve la cola vacía. Tomar el chat desde otro equipo no retira por push el aviso de un teléfono con la aplicación cerrada.
- Cerrar sesión cancela la suscripción del dispositivo: hay que activar los avisos de nuevo al volver. La fila del servidor queda hasta que el servicio de push responda 404/410, lo que requiere transporte conectado.
- Para el permiso retirado, el navegador guarda en `localStorage` su propio endpoint (se borra al desactivar, al cerrar sesión desde WordPress o tras borrarlo del servidor). Ese almacén lo comparte todo el origen, incluida la tienda; el endpoint no permite enviar sin la clave privada VAPID. Si la persona no vuelve a abrir Inicio, la fila permanece.
- Los ganchos de perfil, cambio de rol y worker se enganchan desde `action_scheduler_init` (`Module::connect_access`) para no cambiar la lista que fijan F01 y OPS07. El barrido periódico cubre las bajas hechas por otra vía.

## Reversión

Revertir los archivos y recompilar. Un worker ya instalado **no se desinstala solo** al revertir: se retira desde el navegador (datos del sitio) o publicando un worker que se anule. Las suscripciones guardadas y los permisos se conservan.
