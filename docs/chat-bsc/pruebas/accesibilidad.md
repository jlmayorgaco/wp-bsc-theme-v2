# Accesibilidad de tienda y panel

## Ensayo local

Ejecutar `tests/e2e/smoke/bsc-chat-acc01.spec.js` con Playwright, PHP 8.2 en `BSC_PHP` y el directorio de configuración PHP local en `PHPRC`. El ensayo usa el widget renderizado por PHP y el panel con el servidor sintético de SIM04. La fecha de la tienda queda fijada al 15 de enero de 2026 a las 15:00 UTC. Los datos y la ejecución de práctica son ficticios.

```powershell
npx --no-install playwright test tests/e2e/smoke/bsc-chat-acc01.spec.js --workers=1 --retries=0 --output=.git/bsc-chat-local/play-acc01 --reporter=list
```

Se recorren 1366 × 768, 390 × 844 y 320 × 640. En la tienda se abre el chat con Tab y Enter, se envía texto y se cierra con Escape. Se verifica el retorno al botón de apertura, el registro de mensajes y la ausencia de solicitudes externas. El error de marcado mantiene el foco en el mensaje y asocia su explicación al campo.

En el panel se recorren los pasos guiados de compra mediante Tab y Enter. El recorrido conversacional de Chat web consulta productos, compra como invitada, cotiza, confirma, aporta dirección ficticia, solicita pago y recibe aprobación sintética desde Supervisión. Después solicita una asesora y esta toma la conversación. Se comprueba que no haya escrituras en la tienda ni solicitudes externas.

## Límites

Los roles y nombres accesibles se verifican mediante Chromium. Las regiones vivas se pueden inspeccionar con automatización, pero la cantidad y el momento de anuncios requieren lector de pantalla real. Quedan pendientes NVDA o VoiceOver, zoom real al 200 %, orientación física y revisión visual integrada con WordPress. El ancho de 320 px aporta una comprobación parcial de reflujo. La carcasa de WordPress del panel es una fixture local.

Consultar [evidencia ACC01](../evidencia/aceptacion/ACC01.md) antes de aceptar la ficha.
