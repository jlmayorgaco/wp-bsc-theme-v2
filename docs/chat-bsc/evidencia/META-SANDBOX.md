# Práctica local de Meta

`BSC\Chat\Infrastructure\Simulation\MetaSandbox::exchange($channel, $incoming, $reply, $eventId)`
acepta `whatsapp` o `instagram`, textos UTF-8 y un UUID como identificador.
Devuelve `channel`, `incoming`, `reply`, `status`, `receipt` y `endpoint`.
La ruta omite el identificador de cuenta. Los identificadores y las claves son sintéticos.
Un texto vacío en `incoming` simula solo el envío. Un texto vacío en `reply`
simula solo la recepción y devuelve `received` sin acuse ni ruta. Ambos vacíos
se rechazan.

El lote se firma con un secreto local y pasa por el verificador y el adaptador
de cada canal. El evento se reconstruye con EventCodec. El envío utiliza Transport
y GraphHttp con un POST inyectado en memoria. WhatsApp produce un acuse
`status.read`; Instagram produce un eco `message.echo`. Un eco confirma la
aceptación del mensaje y no demuestra lectura.

La variante `scenario(..., $scenario)` admite `ok`, `rate_limit`, `rejected`,
`timeout` y `server_error`. El resultado clasifica la entrega como
`accepted`, `pending`, `failed` o `uncertain`. El texto devuelto en un error
representa el intento recibido por el doble. No hay reintentos automáticos.

## Validación

Ejecutar con PHP 8.2 o posterior desde la raíz del tema

```text
php plugins/bsc-chat/tests/integration/MetaSandbox.php
```

La prueba comprueba ambos canales, repetibilidad, errores, firma alterada y canal
inválido. No inicia WordPress ni conecta a Meta o a una base de datos.
La repetición conserva la identidad sintética. La deduplicación persistente,
la conciliación de recibos y las rutas REST se verifican en CAN01 y CAN02.

## Integración real y límites

WhatsApp requiere una cuenta empresarial y número habilitados, token autorizado,
versión de Graph, suscripción de webhooks y secreto de aplicación para verificar
la firma sobre el cuerpo original. El envío libre depende de la ventana de atención;
fuera de ella se requieren plantillas aprobadas según la política aplicable.
Instagram requiere cuenta profesional, aplicación y permisos de mensajería
correspondientes al método de inicio de sesión, token y webhooks configurados.
La ventana depende del origen del contacto. El uso por terceros puede requerir
revisión de la aplicación y acceso avanzado.

Este doble cubre texto y los acuses indicados. No verifica permisos reales,
aprobación de plantillas, ventanas, límites efectivos, facturación, adjuntos,
entrega real ni comportamiento de red. No persiste datos ni simula una bandeja
completa. Nunca usar credenciales o conversaciones reales en la práctica.

## Fuentes de Meta

- [WhatsApp: mensajes de webhook](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages)
- [WhatsApp: API de mensajes](https://developers.facebook.com/documentation/business-messaging/whatsapp/reference/whatsapp-business-phone-number/message-api)
- [Instagram: envío con Instagram Login](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-instagram-login/messaging-api)
- [Configuración general de webhooks](https://developers.facebook.com/docs/graph-api/webhooks/getting-started)
