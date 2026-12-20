# Atención de dos ventas desde wp-admin

**Se corrigió un cruce de bolsas entre dos conversaciones.** Como asesora pude guardar productos de Daniela en la bolsa ficticia de María José cuando una lectura llegó tarde. Después de la corrección se mantienen el tónico de María y su subtotal de $89.000. Quedan pendientes cuatro problemas de escritura o venta y uno de foco.

## Recorrido de la asesora

| Caso | Pasos y evidencia | Criterio para aceptar |
| --- | --- | --- |
| OPE-1 · P0 corregido en el navegador | Cerré y reabrí la bolsa de Daniela y retuve su lectura. Abrí la de María y liberé la respuesta de Daniela. Antes aparecieron dos Centella por $169.800 bajo el nombre de María. Con ambas versiones en 1, el doble REST aceptó guardar los productos 11 y 12 en el hilo de María. | Aceptar solo la última lectura del hilo y visita vigentes. Ignorar éxitos y errores anteriores. Rechazar bolsas de otro hilo, incluso antes de mostrar sus líneas. Guardar dos unidades de María solo envía el producto 13 a su hilo. |
| OPE-2 · P1 abierto | Envié A1 y escribí A2 antes de recibir el acuse. El editor quedó vacío al confirmarse A1. A2 reapareció al salir del chat y volver. | Borrar únicamente la revisión enviada del borrador. Si hay texto posterior, conservar contenido, posición y modo sin exigir un cambio de chat. |
| OPE-3 · P1 abierto | Con otra respuesta de Daniela pendiente, abrí María y pulsé Enviar sobre B1. El botón estaba habilitado. No se emitió una petición para B1 ni apareció explicación. | Cada conversación indica si está ocupada. B1 debe originar una única solicitud para María o mostrar el bloqueo antes del clic y conservar el texto. |
| OPE-4 · P1 abierto | Perdí la respuesta del servidor después de compartir el enlace. Reintenté. Tras el 202, el panel dijo «Enlace enviado a la clienta», el historial decía «Pendiente» y podía preparar otro. Hubo dos solicitudes y un solo efecto simulado. | Mostrar «En cola» en todas las superficies hasta recibir confirmación. Ante incertidumbre, comprobar el estado de la operación antes de ofrecer otro envío. Cubrir también salida y vuelta al chat. |
| OPE-5 · P1 abierto | En móvil escribí cuatro líneas, abrí Bolsa y volví. El borrador seguía allí. Fui a Inicio desde Secciones y pulsé Atrás. El campo quedó vacío. | Mantener borradores separados por sesión, persona, hilo y modo al cambiar de sección, o advertir antes de descartarlos. Vaciar el contenido al cerrar sesión o perder el permiso. |
| OPE-6 · P2 abierto | Cancelé Resolver con Escape. Tras dos repintados el foco quedó en `BODY`. También sucedió al volver desde Inicio. Volver de Bolsa sí enfocó el encabezado del chat. | Devolver el foco al control de acciones al cancelar y al chat adecuado tras navegar. Verificar el siguiente Tab y que la barra de WordPress no oculte el destino. |

## Qué se verificó

- [Inbox.jsx](../../../plugins/bsc-chat/app/src/sections/conversations/Inbox.jsx) invalida la lectura anterior por visita y petición. [Cart.jsx](../../../plugins/bsc-chat/app/src/sections/conversations/Cart.jsx) comprueba la identidad y evita iniciar una escritura que aún esperaba validar la titularidad cuando cambió el chat. Una orden ya recibida por el servidor requiere conciliación aparte.
- Seis regresiones en [APP06](../../../tests/e2e/smoke/bsc-chat-app06.spec.js) cubren respuestas tardías 200, 403 y 404, dos lecturas del mismo hilo, una bolsa de otro hilo y un guardado pendiente al salir y volver. Las tres probadas antes del arreglo fallaron entonces. Tras el cambio pasaron APP02 y APP06 sin reintentos en los proyectos Chromium de escritorio, tableta y móvil, 37 casos por proyecto, 111 ejecuciones en total. Algunas pruebas fijan su propio ancho. La comprobación del paquete compilado pasó.
- Respuesta y nota conservaron borradores distintos entre chats. El reintento de la nota tras perder el acuse mantuvo la clave, produjo un solo efecto y cero envíos públicos en el doble. Esta prueba no verifica la lectura posterior de notas privadas desde una cuenta distinta.
- Con un aviso de WordPress y cuatro líneas escritas, reduje el área de 390 × 844 a 390 × 570. El historial conservó 121 px, Enviar siguió visible y no hubo desbordamiento horizontal. La reducción aproxima el espacio del teclado. Falta comprobar el teclado virtual en un teléfono real y probar con lectores de pantalla.

## Cómo repetirlo

Desde la raíz del tema en `MVP2`, con WordPress local, PHP 8.2, dependencias del proyecto y Chromium de Playwright instalados, ejecutar en PowerShell

```powershell
$env:BSC_PHP = Join-Path $env:APPDATA 'Local/lightning-services/php-8.2.29+0/bin/win64/php.exe'
node tools/check-app-build-sync.js
node docs/chat-bsc/evidencia/ensayos/operaria.cjs
npx playwright test tests/e2e/smoke/bsc-chat-app02.spec.js tests/e2e/smoke/bsc-chat-app06.spec.js --retries=0 --project=desktop --project=tablet --project=mobile
```

El [ensayo](ensayos/operaria.cjs) imprime observaciones y la carpeta temporal de las capturas de venta, envío, enlace y móvil. Marca un fallo si se interrumpe o reaparece el cruce de productos. Los demás resultados deben compararse con la tabla. Depende de la preparación y selectores de APP06.

Se usó Playwright directamente sobre la copia de trabajo basada en `85139b1`. La pestaña «Conversaciones ‹ Chat BSC ‹ Sitio de prueba — WordPress» usa `https://example.invalid/wp-admin/admin.php?page=bsc-chat#/conversaciones/…`, la vista PHP y los recursos locales dentro de una carcasa de wp-admin simulada. El menú lateral permaneció en escritorio. Sin pantallas en blanco, capas de error ni excepciones de la aplicación. Los dos errores de red del ensayo fueron las pérdidas inducidas de nota y enlace. Los datos y el servidor REST son sintéticos, con tráfico externo bloqueado. Quedan fuera las credenciales reales, la entrega de Meta, los cobros y la persistencia en WooCommerce.

<!-- Registro de la herramienta de pruebas. Browser plugin not available -->
