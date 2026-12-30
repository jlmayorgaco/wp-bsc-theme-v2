# Demo de Chat BSC en WordPress

La [guía de práctica](../../PROBAR-LOCAL.md) reproduce estos casos con una cuenta de administración. La comprobación inicial se hizo sobre `13d7cc8` y la de operación sobre el árbol de trabajo de MVP2 con base `2e98cb7`. No modifica el estado de las fichas del plan.

## Verificación del 21 de diciembre de 2026

En LocalWP se abrieron la bandeja y una tienda demo. Para WhatsApp, Instagram y Chat web se consultaron precios, se añadieron dos productos, se confirmó la compra y se pidió atención. Una asesora tomó el hilo, dejó una nota privada, respondió y devolvió el control. Se comprobó que la clienta no veía la nota. Después se probaron pago rechazado, pago aceptado, avisos duplicado y tardío, envío y entrega. En cada canal se observó una sola confirmación. Se cerró la ejecución y se volvió a los datos de la tienda. El último recorrido completó 121 solicitudes de la API sin errores de página. Se usaron cuentas y pagos simulados.

En una prueba independiente el servidor de práctica aplicó la orden de pago y se sustituyó su respuesta por HTTP 502. La segunda petición usó el mismo identificador y cuerpo. El historial registró un solo pago. Pasaron los 11 casos SIM09 de navegador y la comprobación estricta de los 26 contratos. La matriz QA07 verificó 133 filas y 105 rutas registradas, con el límite multiequipo QA07-H03 aún abierto. Véanse [capacidad y estado de la cola](../../operacion/chat-web.md).

La revisión de operación también pasó 29 de 29 casos del ensayo de clienta y 41 grupos PHP. Para repetirlos, usar la base desechable de pruebas y las variables del entorno de ensayo. Desde la raíz del tema se pueden ejecutar por grupo con `php plugins/bsc-chat/tests/run.php NOMBRE`.

| Área | Grupos PHP |
| --- | --- |
| Operación, datos y seguridad | OPS01, OPS02, OPS12, DB02, SEC01, SEC02, SEC03, SEC05 |
| Asistente y simulación | IA26, IA27, IA31, IA32, SIM02, SIM04, SIM08, SIM09 |
| Web, tarjetas y talleres | WEB01, WEB03, WEB04, WEB05, CX09, TAL05 |
| Canales | CAN01, CAN02, CAN03, CAN04, CAN05, CAN06, META01, META02, META03, META04, META05, META06, META07 |
| Compra | VENTA02, VENTA03, VENTA04, VENTA06, VENTA07, VENTA08 |

En la última ejecución conjunta pasaron **208 de 208 pruebas de navegador**, en 4,1 minutos, con dos trabajadores y sin reintentos de prueba.

```sh
node node_modules/@playwright/test/cli.js test 'bsc-chat-(can04|can05|can06|cx09|sec02|sec04|sim09|venta06|web02|adm07|adm08|adm15|adm16|adm17).spec.js' --project=desktop --workers=2 --retries=0
```

## Comprobaciones anteriores

- En LocalWP, tras la copia de seguridad y las migraciones, se verificaron 52 tablas en la primera revisión y 56 tras los descriptores 026 y 027. El esquema está listo y la ruta REST del módulo devuelve HTTP 200. El permiso de práctica se concedió al rol de administración. El indicador de ejecuciones se configuró en el complemento local de WordPress, fuera del tema.
- En la instalación local con sesión iniciada se recorrieron las ocho secciones, incluida la entrada por **Datos demo**. Se comprobó el retorno a la tienda, la reapertura del hilo desde la bandeja y el cierre de un diálogo con Escape conservando el hilo. Se probaron anchos de 1440, 1366, 390 y 320 píxeles.
- El recorrido de dos productos suma $80.000 COP. Se ensayaron pago rechazado, duplicado, tardío, seguimiento, entrega, nota privada y traspaso a una persona. Los escenarios de fallo del transporte distinguen rechazo definitivo, espera y resultado incierto. Véase [qué entra al doble de Meta](../META-SANDBOX.md).
- La prueba de privacidad QA07 pasó dos veces consecutivas en MySQL desechable con 129 filas y 103 rutas registradas. Comprueba el remitente, texto y el identificador del hilo ajeno completos. Sigue vigente la limitación [QA07-H03](../QA07.md) para un futuro servicio con varios equipos.

## Cómo repetir las comprobaciones

Desde la raíz del tema, con PHP 8.2, las dependencias del proyecto y Chromium de Playwright. Las integraciones que requieran persistencia usan exclusivamente la base desechable de pruebas. Nunca dirigirlas a la base de la tienda.

```powershell
node tools/check-app-build-sync.js
node tools/check-css-build-sync.js
node docs/chat-bsc/evidencia/ensayos/cliente.cjs --exigir
node node_modules/@playwright/test/cli.js test 'bsc-chat-(sim09|ux06|app06|venta06|ia27|ux10|app04|sec02).spec.js' --project=desktop --workers=2 --retries=0
php plugins/bsc-chat/tests/run.php SIM04
php plugins/bsc-chat/tests/run.php VENTA03
php plugins/bsc-chat/tests/run.php VENTA04
php plugins/bsc-chat/tests/run.php QA07
```

Resultado local de la selección de navegador, 134 pruebas aprobadas. El ensayo de clienta pasó 29 de 29. En la revisión se sustituyeron los auxiliares antiguos que omitían la propuesta por versiones, el tope original y el número de pedido. El ensayo exige que solo se apruebe la v2 tras retirar el tónico, que se pida presentación para ambos productos, que $48.000 entre y $62.000 quede fuera de «menos de $50.000» y que pedir 5678 no devuelva 1234. El texto de una URL es inerte. Solo el botón generado por el servidor abre el pago, con una confirmación y una navegación.

## Qué falta para activar

La práctica guiada opera con dos productos, frases acotadas y estados comerciales simulados. El ensayo del motor de venta es adicional y usa otras existencias y precios ficticios. Los adaptadores Meta reciben eventos firmados de prueba y usan transporte en memoria. No se validaron cuentas, entregas en dispositivos, DeepSeek, cobros, pedidos o envíos reales. Falta probar esos servicios con autorización y completar la homologación por canal, incluidas las plantillas que se necesiten. La [guía para activar Meta](../../META-ACTIVACION.md) detalla restricciones, verificación y autonomía. El [tablero](../../plan/INDICE.md) mantiene por separado las aceptaciones locales y las que dependen de terceros.
