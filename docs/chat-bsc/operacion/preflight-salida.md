# Verificar el chat antes de abrir los canales

## Repetir el ensayo local

Para validar la compra con cuenta o invitada, el cupón, el flete y los eventos de Wompi, sigue la [práctica completa](../PROBAR-LOCAL.md#compra-completa-con-wompi-simulado). Antes de habilitar enlaces automáticos, comprueba el [gestor de compras](gestor-compras.md) en el entorno de pruebas de la tienda.

En [Chat BSC](https://bsc.local/wp-admin/admin.php?page=bsc-chat#/conversaciones) abre **Datos demo → Abrir tienda demo → Practicar**. Alterna WhatsApp, Instagram y Chat web. En **Clienta**, consulta precios, agrega dos artículos y pide una asesora. En **Asesora**, toma el hilo, añade una nota privada, responde y devuelve el hilo al bot. Comprueba desde **Clienta** que la nota nunca aparece. En **Supervisión** rechaza el primer pago. Reintenta como clienta, duplica el acuse, simula un aviso tardío y completa el envío. Debe quedar un solo pago confirmado.

Desde la raíz del tema, con PHP 8.2, mbstring y sodium disponibles, ejecuta los ensayos de contrato.

```sh
php plugins/bsc-chat/tests/mocks.php
php plugins/bsc-chat/tests/mocks.php --json
```

El lanzador separa los procesos, limita las variables heredadas, bloquea las funciones habituales de transporte HTTP y ejecuta 28 ensayos con dobles. No carga el WordPress de la tienda ni requiere MySQL. Un error produce código de salida 1. Para depurar, ejecuta el archivo indicado bajo `plugins/bsc-chat/tests/`. Las pruebas de [base desechable](../PROBAR-LOCAL.md) se ejecutan por separado.

| Superficie | Cómo se evalúa |
| --- | --- |
| Módulo y canales | CONNECT01 crea en memoria las opciones y el transporte HTTP de WordPress. Recorre el cableado supervisado de WhatsApp e Instagram, la consulta de plantilla, la rotación de credenciales y el bloqueo de visión sin presupuesto. |
| Recepción y salida | MetaSandbox, ChannelEvidence y channel-outbound-local comprueban firmas, eventos repetidos, pausas, destinatarios y acuses. IA94 comprueba la [publicación en el canal web](evidencia-web.md). |
| Modelos | IA04 comprueba el contrato de DeepSeek. IA90–93 cubren [fotos y gasto](vision.md), ambigüedad, cobros inventados y la derivación humana de adjuntos de Instagram. |
| Contactos | OUT97–99 verifican [plantillas, consentimiento y destinatario](consentimiento-campanas.md). MKT01 añade registros cifrados y bajas en MySQL desechable. |
| Compra por WhatsApp | WA01–07, WA10, WA11 y WA14 validan selección, cotización, cierre, reintentos y confirmación de cuenta. WA09, WA12 y WA13 se ejecutan aparte con MySQL para verificar caducidad y concurrencia. |
| Compra y operación | Practice, PracticeAdvice, venta-local y BI09 cubren [venta, guía, devolución y atribución](ensayo-venta.md). El [ensayo de concurrencia](../../../plugins/bsc-chat/tests/performance/concurrency-memory.md) intercala trabajos para 30 y 120 personas. QA04 agrega concurrencia y restauración en MySQL. |

## Configurar una copia de ensayo

Mantén LocalWP en simulación. En un sitio de ensayo HTTPS con WooCommerce, instala el módulo integrado en el tema, confirma las migraciones y los permisos, configura una clave maestra estable y asegura la ejecución de la cola aunque no haya visitas. Conserva una copia protegida de la clave maestra. No la reemplaces en una instalación con conversaciones cifradas.

En el servidor define los valores de la [tabla de conexión](../META-ACTIVACION.md). Las credenciales de proveedor pueden configurarse en **Ajustes → Proveedores** cuando la instalación tiene almacenamiento externo habilitado. Las banderas, identificadores y límites se configuran en el servidor. Nunca pegues claves en el repositorio, en los prompts ni en las conversaciones.

| Acción | Configuración adicional |
| --- | --- |
| Habilitar el widget | `BSC_CHAT_WEB_ENABLED=1`. Verificar cookies, acceso de visitante, mensaje entrante, respuesta y pausa. |
| Activar el modelo de texto | `BSC_CHAT_DEEPSEEK_ENABLED=1`, `BSC_CHAT_DEEPSEEK_KEY` y dos topes. El adaptador usa por defecto `deepseek-flash`. Consultar [modelos y precios](https://api-docs.deepseek.com/quick_start/pricing/). |
| Autorizar gasto | `BSC_CHAT_AI_DAILY_CAP_MICRO` y `BSC_CHAT_AI_MONTHLY_CAP_MICRO` son importes en millonésimas de dólar. Acordar ambos y revisar consumo, reservas inciertas y facturación del proveedor. |
| Reconocer productos de WhatsApp | `BSC_CHAT_VISION_ENABLED=1`, `BSC_CHAT_GEMINI_KEY`, modelo opcional `BSC_CHAT_GEMINI_MODEL`, credenciales de WhatsApp, topes y permiso de la persona. La política de respuesta automática debe permitir pedir permiso. |
| Transcribir voz de WhatsApp | `BSC_CHAT_VOICE_ENABLED=1`, `BSC_CHAT_TRANSCRIBER_KEY`, `BSC_CHAT_TRANSCRIBER_URL` base HTTPS y `BSC_CHAT_TRANSCRIBER_MODEL`. El adaptador añade `/v1/audio/transcriptions`. Aplican permiso y presupuesto. |
| Avisar cupos | Fijar `BSC_CHAT_SEAT_TEMPLATE_ID` y consultar la [plantilla de la WABA](https://developers.facebook.com/docs/graph-api/reference/whats-app-business-account/message_templates/) con el permiso de gestión. Ejecutar `wp bsc-chat sync-templates` únicamente en supervisado. La consulta es de lectura y no envía mensajes. Para mantener el permiso, repetirla antes de los cinco minutos. |

## Comprobaciones de salida

```sh
wp bsc-chat status --check
wp bsc-chat preflight
wp bsc-chat preflight --check
```

Los tres comandos son locales y no transmiten pruebas. El primero evalúa el servicio. El segundo imprime JSON sin claves, IDs ni mensajes. El último exige servicio operativo, modo supervisado, los tres canales verificados y ningún proveedor habilitado bloqueado. Se espera que falle en simulación. Si solo se habilita un canal, revisa su entrada en JSON. La comprobación integral también exige una plantilla de cupos válida para WhatsApp.

1. En **Ajustes → Canales**, verifica URL pública y configuración. Con la salida pausada, completa el reto y recibe un mensaje firmado de una cuenta de prueba por cada canal Meta.
2. Reanuda solo en el entorno de ensayo y responde al destinatario autorizado. Una aceptación nativa de Graph deja una fecha ligada a esa conexión. Las entradas y salidas caducan en 24 horas. El cambio de token invalida la evidencia del canal afectado. Una respuesta retenida, incierta o dirigida a otra persona no acredita la salida.
3. Verifica entrega en el dispositivo, pausa, reanudación y acuses. El registro local de aceptación no demuestra lectura. Ante un resultado incierto, concilia con el proveedor antes de repetir. En web comprueba la respuesta publicada en el navegador de la visitante.
4. Prueba checkout e inventario con la pasarela en sandbox, una aprobación tardía, un reembolso y una guía del proveedor contratado. Corrobora un solo movimiento y que los reintentos no generen compras ni mensajes duplicados. Concilia atribución y exclusión de la demo.
5. Mantén las campañas automáticas desactivadas. El control de permiso y la plantilla de cupos no constituyen un despachador de campañas comerciales. Las fotos del chat web y el análisis automático de multimedia de Instagram siguen pendientes. El estado de transporte externo requiere integración con la transportadora.

Si hay discrepancias, pausa el canal afectado, conserva la cola y revisa `wp bsc-chat incidents`. No borres evidencias ni reproceses a ciegas pagos o envíos inciertos. Usa el [procedimiento de reversión](../META-ACTIVACION.md) y el [flujo de despliegue del tema](../../../DEPLOYMENT.md).
