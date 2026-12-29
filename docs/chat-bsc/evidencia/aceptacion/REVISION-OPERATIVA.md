# Chat BSC · Revisión operativa del 21 de diciembre de 2026

**Estado de salida** · Apto para práctica interna con datos sintéticos en LocalWP. El piloto con clientas sigue pendiente. Las cuentas y los proveedores de producción no participaron en estos ensayos. La revisión se hizo sobre el árbol de trabajo de `MVP2`, con cambios locales acumulados.

## Nueva comprobación de integraciones

El [procedimiento de salida](../../operacion/preflight-salida.md) reúne los comandos, los límites del piloto y los ajustes por proveedor. Los 17 ensayos con dobles pasaron en procesos sin las credenciales del sitio. Las 212 suites PHP por código pasaron con MySQL desechable disponible. QA04 restauró las 15 tablas del ensayo, verificó la coincidencia de su contenido y vació la cola. Las ráfagas en memoria de 30 y 120 clientes conservaron un evento por entrada y no reenviaron las llamadas de resultado incierto. Estas pruebas no miden capacidad del alojamiento real.

El piloto de navegador recorrió las tres historias con el panel de WordPress. El chequeo de Campañas detectó que la barra de acciones quedaba fuera de la pantalla. Se incluyó el parcial de pasos en Sass y se agruparon las opciones no disponibles en un detalle desplegable. El conjunto posterior de formularios y seguridad terminó con 126 pruebas aprobadas. En el sitio local, el diagnóstico confirmó esquema completo, cero trabajos inciertos o vencidos y cero incidencias. La comprobación de activación integral falló de la forma prevista porque los conectores son simulados.

### Navegación y estabilidad local

Los diálogos de demostración se abren dentro del área de Chat BSC. La interfaz de fondo del chat queda inactiva, mientras el menú y la barra de WordPress conservan su navegación. El selector se mantiene al cerrar el menú móvil. Escape vuelve al control de entrada incluso si una respuesta deshabilitó el botón activo. La batería de la demo pasó las 12 pruebas SIM09. La revisión recorrió las 15 rutas con cinco estados y tres anchos, para un total de 225 combinaciones.

Una recarga dio tres respuestas HTTP 502 en los cargadores de estilos y scripts del administrador. Nginx registró cortes de FastCGI y PHP cambió de proceso. Se desactivó la concatenación dinámica solo al encolar los recursos de esta pantalla en un entorno de WordPress `local`, respetando una constante explícita. Se repitieron cinco cargas reales con 120 recursos de JavaScript en total. Ninguna dependió de los dos cargadores PHP afectados. En la última compra por los tres canales se observaron 124 respuestas de la API sin errores HTTP, excepciones de página ni errores propios de consola. La prueba de navegador bloquea los recursos ajenos al sitio. El cambio reduce la exposición de la interfaz al reinicio del trabajador. La estabilidad de PHP y las llamadas dinámicas se deben monitorizar por separado.

## Recorridos comprobados

| Acción | Resultado observado | Pruebas de referencia |
| --- | --- | --- |
| Abrir Datos demo, entrar a Practicar, consultar, cotizar, ceder el chat, pagar y entregar en los tres canales | Se completó cada historia y se pudo salir. En la navegación local hubo 124 solicitudes de la aplicación y ningún error de página o de API. | WordPress local, SIM09, [práctica integrada](DEMO-INTEGRADA.md) |
| Recibir un mensaje retrasado de WhatsApp o Instagram | Se conserva la hora válida más reciente entre el lote y lo guardado. Las pruebas de WordPress usaron cuentas sintéticas y eliminaron sus opciones al finalizar. La comprobación del conector es distinta de la ventana por destinatario. | ChannelEvidence, CAN01–05, prueba local del bloqueo de escritura |
| Agotar un trabajo sin hilo | Salud del sitio y la CLI lo detectan. Se comprobó el reconocimiento de una versión exacta, el rechazo de una versión vieja y la negativa a archivar un envío incierto. | OPS12, [procedimiento de revisión](../../operacion/chat-web.md) |
| Publicar y corregir el asistente | Un borrador válido pasó 12 situaciones en 3 canales. El siguiente saludo se guardó como sugerencia. Un borrador inseguro identificó el campo y conservó la versión anterior. Las comprobaciones son deterministas y se repiten al publicar. | OPS12, IA21, IA25–27, APP03 |
| Presupuesto del asistente | La interfaz distingue simulación, límites ausentes, agotamiento, desconexión y errores de lectura. Usa las cuotas globales del servidor, incluidas reservas, en USD. El importe editorial antiguo en COP no controla el gasto. La cifra es una instantánea al abrir el panel. | IA32, APP03, comprobación local con proveedor inactivo |
| Mostrar una tarjeta web | La referencia procede de una única oferta disponible consultada por el redactor. El widget vuelve a consultar el catálogo. Los mensajes de la bandeja omiten el marcador. | IA14, CX09. Queda el ensayo abierto de catálogo real y pago en staging. |
| Dejar un teléfono fuera del horario publicado | Se probaron el texto y la huella del consentimiento, datos repetidos, cambio de preferencia, toma por una asesora, exclusión de la lista y retirada. El servidor usa el contacto para esta solicitud y lo guarda cifrado durante un máximo lógico de 30 días. El barrido elimina filas vencidas. | WEB01, WEB04, WEB05, APP02, WEB02 |
| Asignar un hilo | El permiso de responder no basta para asignar a una persona marcada como integrante de otro equipo. La matriz QA07 terminó sin hallazgos abiertos. Solo está operativa la estructura de equipo único. | [QA07](../QA07.md), SEC01–05 |

Las baterías anteriores de navegador finalizaron con **236**, **123** y **80** pruebas aprobadas. Hay escenarios repetidos entre baterías. Se repitieron las suites de cada área después de sus últimas modificaciones. El registro de contratos comprende 26 archivos y 134 operaciones. El tablero conserva sus criterios de aceptación independientes.

## Qué falta antes de abrir a clientas

1. **Mensajería**. Usar [la guía de activación](../../META-ACTIVACION.md) por canal en un dominio de ensayo. Verificar permisos, reto, firma, entrada, salida con destinatario de prueba, acuses, pausa, caducidad, reintentos y recuperación. La práctica interna usa un doble de transporte.
2. **IA y adjuntos**. Comprobar DeepSeek con un presupuesto acordado, evaluar costo y calidad sobre preguntas representativas. Se conectó Gemini para WhatsApp bajo permiso, límites y comprobación de catálogo. Queda evaluar calidad y costo con una cuenta de ensayo, completar los adjuntos del widget y ampliar la cobertura de Instagram. Probar voz autorizada y casos dudosos con transferencia humana. Una captura no confirma un pago.
3. **Compra y posventa**. Probar productos y variaciones publicadas en la copia de WooCommerce, precio cambiado, stock, cupón, flete y dos compradoras concurrentes. Conciliar en sandbox de la pasarela rechazos, confirmaciones tardías, repetición, caída y reembolso. Comprobar un pedido y un movimiento de inventario por transacción. Validar transportadora, guía, entrega y devolución.
4. **Campañas**. La [validación de contacto](../../operacion/consentimiento-campanas.md) comprueba identidad, consentimiento, baja, compras e incidencias. El despacho comercial automático sigue pendiente, igual que las plantillas comerciales por cuenta. Antes de activarlo, hay que demostrar la cancelación ante una compra o revocación hasta el último instante de salida. Probar talleres, reposición, cumpleaños y reseñas por separado.
5. **Analítica y operación**. Conciliar compras y devoluciones entre WooCommerce, Pixel, CAPI y GA4, excluir datos de demostración y validar gasto. Medir concurrencia contra el hosting de ensayo con cron sin visitas, caché y checkout. Ejecutar y documentar restauración y reversión. Una instalación nueva del módulo en MySQL desechable no demuestra una restauración del sitio.
6. **Entrega**. El ZIP de revisión contiene el módulo integrado en el tema, sus fuentes, estilos, migraciones, pruebas y contratos. No instalarlo como plugin autónomo. El árbol de trabajo tiene fuentes nuevas pendientes de seguimiento. Incorporarlas de forma explícita al revisar los cambios antes del flujo de [despliegue](../../../../DEPLOYMENT.md).

## Cómo repetir la comprobación local

Desde la raíz del tema y con dependencias de desarrollo instaladas, usar una base desechable y las protecciones de [pruebas locales](../../PROBAR-LOCAL.md). El lanzador de MySQL nuevo evita acumular registros binarios en el disco temporal. No se cambió la configuración de MySQL de la tienda.

```sh
node tools/check-app-build-sync.js
node tools/check-css-build-sync.js
node tools/check-chat-contracts.cjs --strict
node tools/check-chat-assets.cjs
node docs/chat-bsc/plan/tablero.cjs check
php plugins/bsc-chat/tests/integration/ChannelEvidence.php
bash tools/chat-test.sh OPS12 WEB01 WEB04 WEB05 QA07 IA14 IA32 CX09 CAN04
```

La verificación estricta de recursos en el repositorio también comprueba qué archivos sigue Git. El resultado debe ser limpio antes de distribuir desde una rama. En una extracción sin Git solo se comprueba el contenido de los recursos.
