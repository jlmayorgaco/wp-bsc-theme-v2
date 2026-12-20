# MVP01 · Cierre del MVP simulado en local

P3 · Integración · ola 21 · revisión estándar · trabajo local · hito H5

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de MVP01 acredita su alcance original. Para continuar «Cierre del MVP simulado en local» revisar [SIM01](SIM01.md) (Aislar un mundo de ensayo por ejecución), [SIM07](SIM07.md) (Simular ciclo de vida y comparar métricas), [QA11](QA11.md) (Validar el simulador de extremo a extremo), [FIN01](FIN01.md) (Cerrar el producto local con evidencia reproducible). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Dos sesiones con los mismos IDs de pedido y canal jamás comparten eventos. Reiniciar cambia generación y descarta callbacks viejos.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Cerrar los huecos que impiden recorrer el MVP simulado de punta a punta en el sitio Local y dejar una guía para el usuario:

- El widget envía la sesión de WordPress (cookie y nonce, llamada a `/web/context`) para que una clienta con login quede verificada; sin sesión sigue como hoy.
- `GET /products` (catálogo de la bolsa) deja de responder 403 a quien tiene permiso de vender; la bolsa se puede ver en solo lectura antes de tomar el chat si el permiso de lectura lo permite.
- `ChangeAddress` y `ResendPayLink` se invocan desde el turno (intenciones «cambiar dirección» y «reenviar enlace de pago») en simulación.
- La spec de APP01 que falla con «No encontramos esta sección».
- Prueba de punta a punta `bsc-chat-mvp.spec.js` contra https://bsc.local: pregunta, recomendación, compra, «sí», asesora toma y envía enlace desde la aplicación, carrito y checkout (sin pagar), pago simulado, guía, pregunta de entrega, consulta del pedido.
- `docs/chat-bsc/PROBAR-LOCAL.md`: guía corta en español para el usuario, paso a paso, con qué escribir y qué esperar, cómo simular pago y guía, y cómo apagar la demo.

## Entradas

- [CON04](CON04.md)
- [APP06](APP06.md)

## Archivos propios

- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/assets/js/widget.js`
- `plugins/bsc-chat/src/Storefront/Widget.php`
- `plugins/bsc-chat/src/Http/WebChatController.php`
- `plugins/bsc-chat/src/Application/Assistant/ProcessTurn.php`
- `plugins/bsc-chat/src/Infrastructure/AI/SimulatedAssistant.php`
- `plugins/bsc-chat/app/src/sections/conversations/Cart.jsx`
- `plugins/bsc-chat/assets/app/app.js`
- `plugins/bsc-chat/assets/app/app.js.map`
- `plugins/bsc-chat/assets/app/app.asset.php`
- `tests/e2e/smoke/bsc-chat-app01.spec.js`
- `tests/e2e/smoke/bsc-chat-mvp.spec.js`
- `plugins/bsc-chat/src/Http/Routes.php`
- `plugins/bsc-chat/tests/integration/CON04.php`
- `tools/bsc-chat-local-demo.php`
- `plugins/bsc-chat/tests/integration/MVP01.php`
- `docs/chat-bsc/PROBAR-LOCAL.md`

El resto se consulta en lectura.

## Criterios de aceptación

- [ ] La prueba de punta a punta pasa dos veces seguidas en Local.
- [ ] La guía permite al usuario repetir el recorrido sin ayuda.
- [ ] La suite completa pasa.

## Verificación y entrega

Suite completa, Playwright MVP y APP01, lint. Evidencia en `docs/chat-bsc/evidencia/MVP01.md`.
