# Canales · Conectar, probar y recuperar

[Entrega](ENTREGA.md) · [Flujo de datos demo](SIMULACION.md) · [Protección de la IA](ASISTENTE.md) · [Fichas](INDICE.md)

**Especificación pendiente de implementación y prueba.** Abrir Ajustes → Canales debe bastar para que el titular sepa qué falta y pueda verificar cada conexión. Pegar claves por sí solo no acredita titularidad, aprobación, permisos, políticas, capacidad ni funcionamiento del webhook. El trabajo local usa dobles. Solo el titular habilita un ensayo externo delimitado.

## 1. Configuración del producto

1. **Preparar.** Instalar el paquete en una copia saneada, comprobar versión de PHP, WordPress y WooCommerce, HTTPS, clave de cifrado recuperable, migraciones, privilegios, tareas programadas y reloj. Separar variables y dominios de local, staging y producción. La primera apertura queda sin envíos. Ver [OPS12](tickets/OPS12.md).
2. **Elegir cuenta.** Registrar sitio, canal, nombre visible, entorno, titular, aplicación, versión de API fijada y último día para revisar esa versión. Solicitar solo las capacidades necesarias y confirmar el nivel de acceso de la app. Guardar referencias protegidas a secretos y mostrar estado, caducidad y últimos dígitos de identificadores cuando proceda. No copiar tokens en enlaces del panel, chats, capturas o trazas.
3. **Verificar por pasos.** Distinguir configuración local, comprobación remota de lectura autorizada, suscripción, recepción, salida a destino de ensayo autorizado y acuse. Mostrar la evidencia más reciente por paso, fallo traducido y una acción de recuperación. Volver a validar al rotar token, cambiar permisos, número, app, sitio o versión. [OPS13](tickets/OPS13.md) resuelve el asistente de configuración.
4. **Activar deliberadamente.** Iniciar con borradores y revisión humana por cuenta. Una clave válida no activa envío, campañas, automatización ni IA de otro canal. Si un servicio falla, indicar la parte afectada. Ofrecer desconexión, revocación, rotación, pausa de automatizaciones y bloqueo total de salida como acciones separadas.

## 2. Webhooks de Meta

Los siguientes endpoints son el contrato objetivo del [OpenAPI base](../openapi.yaml). El controlador existe en [WebhookController.php](../../../plugins/bsc-chat/src/Http/WebhookController.php). Antes de anunciarlos, probar su registro público efectivo en el paquete. No asumir que un descriptor genérico los registra.

| Proveedor | URL propuesta sobre dominio HTTPS público | Ámbito del evento |
|---|---|---|
| WhatsApp | `/wp-json/bsc-chat/v1/webhooks/whatsapp` | App, cuenta empresarial y número registrados |
| Instagram | `/wp-json/bsc-chat/v1/webhooks/instagram` | App, cuenta profesional e identidad acotada a la plataforma |

- **GET de verificación.** Comparar el modo de suscripción y el token de verificación configurado. Responder con el valor del reto sin comillas ni envoltorio REST. Probar la normalización de parámetros con puntos en PHP y el recorrido real por proxy, WordPress y caché.
- **POST de eventos.** Verificar `X-Hub-Signature-256` contra los bytes originales y el secreto de la aplicación asociada al endpoint, antes de interpretar la carga. Distinguir el secreto de app, el token del reto y el token de API. Rechazar firma ausente, cuerpo inválido, tamaño excesivo y cuenta ajena. Los callbacks públicos tienen autenticación de proveedor. Los permisos y nonces de administración siguen en las rutas internas. [Verificación de Meta](https://developers.facebook.com/docs/graph-api/webhooks/getting-started) y [endpoint de WhatsApp](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/create-webhook-endpoint).
- **Persistir y acusar.** Separar todos los eventos de un lote, registrar los válidos una sola vez y aislar formatos desconocidos con motivo saneado. Dar éxito tras persistencia duradera o duplicado reconocido. Ante caída de almacenamiento devolver un error recuperable. Nunca esperar a la IA, al catálogo ni a una descarga en el webhook. Probar lotes parciales repetidos.
- **Programar.** Procesar con cola y reloj independientes de la sesión de WordPress. Medir retraso, fallos y último acuse por cuenta. Comprobar la ruta desde Internet en staging autorizado. Un callback local o una validación GET aislada no demuestra que llegue un mensaje real.

## 3. WhatsApp Business Platform

Ruta elegida para BSC, **Cloud API de Meta**, sin puente de WhatsApp Web. [Inicio oficial](https://developers.facebook.com/documentation/business-messaging/whatsapp/get-started) · [colección de Cloud API mantenida por Meta](https://www.postman.com/meta/whatsapp-business-platform/documentation/wlk6lh4/whatsapp-cloud-api).

1. En la app de Meta asociar la empresa y WhatsApp. Distinguir ID de la app, ID de la cuenta de WhatsApp Business (WABA), ID del número y número visible. Empezar con activos y destinatarios de prueba. Antes de tocar un número en uso, confirmar compatibilidad, coexistencia o migración, acceso del equipo y reversión. No desconectar el número de atención para ensayar.
2. Asegurar acceso al activo para la identidad técnica y revisar permisos efectivos. Validar `whatsapp_business_messaging` para mensajería y `whatsapp_business_management` para las gestiones necesarias. Solicitar permisos empresariales adicionales solo si los requiere la operación elegida. Consultar `GET /{WABA_ID}/phone_numbers` y verificar la pertenencia del número. Completar registro y verificación del número por el flujo que corresponda.
3. Configurar callback, objeto `whatsapp_business_account` y campo `messages`. Suscribir la app a la WABA mediante `POST /{WABA_ID}/subscribed_apps` y confirmar la suscripción. Probar mensajes y estados para el número correcto. [Suscripción de WABA](https://www.postman.com/meta/whatsapp-business-platform/request/ju40fld/subscribe-app-to-waba-s-webhooks) · [eventos disponibles](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/overview).
4. Usar `https://graph.facebook.com/{VERSION}/{PHONE_NUMBER_ID}/messages` con POST autenticado en el servidor. En texto llevar `messaging_product=whatsapp`, destinatario, tipo y cuerpo. En plantilla validar nombre, idioma, componentes, categoría y estado vigentes. Conservar el ID externo devuelto y conciliar los eventos posteriores. [Envío de mensajes](https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages).
5. Probar recepción de texto y medios, respuesta humana, plantilla válida y bloqueada, duplicados y estados fuera de orden. [CAN01](tickets/CAN01.md) implementa el transporte con HTTP inyectable. [CNX08](tickets/CNX08.md) verifica plantillas. [QA02](tickets/QA02.md) verifica el circuito externo aprobado.

### Autorización al enviar por WhatsApp

Aplicar la [política de mensajería de WhatsApp](https://business.whatsapp.com/policy) y las [reglas de la ventana de atención](https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages#customer-service-windows) vigentes en la fecha del ensayo. En BSC el cálculo conservador parte del último mensaje entrante válido. Cualquier otro disparador requiere soporte explícito y prueba propia.

| Situación | Decisión del producto |
|---|---|
| Consulta iniciada por la clienta y ventana de 24 h abierta | Permitir respuesta pertinente dentro del ámbito autorizado. Mantener acceso directo a persona. No inferir permiso comercial permanente. |
| Fuera de ventana o contacto iniciado por la empresa | Exigir una plantilla permitida y aprobada, finalidad correcta y el permiso de contacto aplicable. Bloquear texto libre, incluso el que apruebe una asesora. |
| Mensaje promocional | Verificar consentimiento por canal y finalidad, exclusiones, frecuencia, horario aprobado y categoría correspondiente. Una oferta no se disfraza de aviso de pedido. |
| Baja en chat, web u otro canal verificado | Aplicar al alcance solicitado antes de clasificar, cancelar pendientes y comprobar de nuevo al despachar. Si el alcance es ambiguo inhibir la promoción y remitir a revisión. |
| Ventana incierta, calidad deteriorada, límite, plantilla pausada o token revocado | Suspender la salida que depende de ese dato, explicar el motivo y alertar. No encadenar reintentos para eludir restricciones. |

### Catálogo y datos sensibles

Comprobar la elegibilidad del producto, país y modalidad antes de mostrar fichas, recomendar o enlazar una compra. La existencia en WooCommerce no prueba elegibilidad en WhatsApp. Poner los artículos regulados o dudosos en revisión y no derivar a otro canal para eludir una restricción. No solicitar números completos de tarjeta, cuenta financiera o documento de identidad por WhatsApp. Los datos necesarios para facturar, identificar o pagar se recogen en el flujo protegido de la tienda. Redactar los identificadores que lleguen espontáneamente antes del contexto de IA, avisos o telemetría. [Secciones sobre protección de datos y actividad restringida en la política de WhatsApp](https://business.whatsapp.com/policy).

## 4. Instagram profesional

La variante de referencia es **Instagram API con Instagram Login**. Si la instalación usa Facebook Login, revisar y documentar esa variante por separado antes de vincularla. No intercambiar scopes, hosts, tokens ni identificadores entre flujos.

1. Confirmar una cuenta profesional, su titular y el acceso concedido a la app. Configurar redirección exacta HTTPS y autorización con estado ligado a la sesión. Canjear el código en servidor, custodiar el token y registrar expiración y renovación. Si se revoca, solicitar nueva autorización. [Business Login para Instagram](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-instagram-login/business-login).
2. Comprobar `instagram_business_basic` y `instagram_business_manage_messages`. Para comentarios verificar también `instagram_business_manage_comments`. Revisar permisos y nivel de acceso en el panel de la cuenta elegida. Separar aprobación de la aplicación de tener un token válido.
3. Configurar callback y suscripción de la app y del activo profesional según la modalidad. Habilitar `messages` y, cuando proceda, `messaging_postbacks`, `messaging_reactions`, `messaging_seen`, `messaging_referrals` y los campos de comentarios admitidos. Verificar cada evento con ID sintético y después con una cuenta de prueba autorizada. [Configuración de webhooks](https://developers.facebook.com/documentation/instagram-platform/webhooks/setup) · [campos y permisos](https://developers.facebook.com/documentation/instagram-platform/webhooks/fields).
4. Para respuesta privada en una conversación válida usar `POST https://graph.instagram.com/{VERSION}/{IG_ID}/messages`. El destinatario `recipient.id` es el IGSID de la persona recibido del webhook. Nunca deducirlo de un nombre, teléfono, seguidor o comentario. Verificar el ID de la cuenta profesional receptora y diferenciar ecos, respuestas a historias y mensajes nuevos. [API de mensajería](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-instagram-login/messaging-api).
5. Usar la ventana estándar de 24 h para la atención ordinaria. Excepciones de anuncios y asistencia humana requieren elegibilidad y reglas específicas. Por defecto permanecen apagadas. El uso de agente humano queda reservado a una respuesta efectivamente humana de soporte. Excluir cualquier secuencia promocional automática en esa ampliación. [Cambios de Meta en mensajería](https://developers.facebook.com/documentation/business-messaging/instagram-messaging/changelog/).
6. Tratar el comentario público como flujo independiente. Cuando el activo sea elegible, admitir una sola respuesta privada al comentario dentro de siete días o, para un directo, durante la emisión. Continuar únicamente si la persona responde y según su ventana. Evitar exponer datos de pedido en público. [Reglas de respuestas privadas](https://developers.facebook.com/documentation/instagram-platform/private-replies).

## 5. Web e interfaz interna

- El widget de tienda y la bandeja de WordPress comparten el historial autorizado del canal Web. La vista de clienta no hereda las capacidades de wp-admin. Notas, asignaciones y sugerencias internas son privadas. Una conversación de equipo independiente queda fuera de este canal.
- Probar visitante, sesión identificada, cambio de cuenta, abandono de pestaña y expiración. Verificar identidad antes de mostrar pedidos. La misma persona visible en Web, Instagram y WhatsApp conserva identidades distintas hasta vinculación verificada y revocable.
- El servidor controla alcance, posesión del hilo y venta. Al perder permiso, purgar datos y cachés de ese hilo en todas las pestañas. Los borradores de respuesta y nota se separan por identidad, canal, hilo y tipo. No guardar contenido personal en almacenamiento persistente del navegador.
- Cubrir texto, enlaces a checkout generados por la tienda y adjuntos permitidos. Definir formatos por canal y dirección. Si faltan permiso, soporte, origen fiable o ventana, mostrar una alternativa de atención. No activar una función porque otro canal la soporte.

## 6. Cobertura objetivo por superficie

Esta matriz expresa pruebas por implementar. Cada adaptador declara si puede recibir, mostrar, enviar y reconciliar cada formato, con el permiso y versión efectivos. Verificar [tipos de WhatsApp](https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages) y [formatos de Instagram](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-instagram-login/messaging-api) antes de activar controles.

| Función | Web de BSC | WhatsApp | Instagram | Asesora en WordPress |
|---|---|---|---|---|
| Hilo | Sesión, historial propio y enlace de checkout | Conversación con número empresarial y remitente verificado | DM ligado al IGSID y cuenta profesional | Canal, cuenta, dueño, hora, origen y enlace al mensaje citado |
| Contenido | Texto, tarjeta y adjunto autorizado | Texto, imagen, voz, documento y formatos interactivos elegibles | Texto, multimedia, reacciones, historia, anuncio y publicación compartida si están disponibles | Vista segura, transcripción revisable, OCR y alternativa por tipo no admitido |
| Venta | Carrito del sitio y checkout | Texto y enlace de la tienda, catálogo o botones si están habilitados | Enlace y presentación admitida por la modalidad de API | Selección, variantes, cotización, apartado, pago verificado y seguimiento |
| Respuesta diferida | Recuperar el hilo por sesión autorizada | Verificar plantilla y finalidad al salir de la ventana | Verificar ventana y origen. Sin reutilizar reglas de WhatsApp | Programación con estado, razón de bloqueo, transferencia y cancelación |
| Eventos | Reconexión, cierre y pérdida de sesión | Acuses y fallos, con ID de proveedor | Eco, lectura o retirada cuando el proveedor lo notifique | Mostrar solo estados demostrables, separar mensajes del sistema y notas privadas |
| Campañas | Origen y consentimiento por finalidad | Plantilla aprobada, segmentación y exclusiones | Entrada por anuncio, DM o comentario permitido, sin envío masivo a seguidores | Previsualización, destinatarios elegibles y excluidos, ensayo y autorización |

Si un evento no aporta el contenido, mostrar el tipo disponible y pedir a la persona que lo vuelva a compartir cuando proceda. Si falta una función saliente, no convertirla en texto libre por fuera de la ventana permitida.

## 7. Orden, sincronización y recuperación

| Evento | Regla de aceptación |
|---|---|
| Duplicado o lote invertido | Una entrada por sitio, canal, cuenta, tipo e identificador estable de evento. Varios acuses del mismo mensaje son eventos distintos. Probar igual ID en dos cuentas. |
| Mensajes en ráfaga | Guardar cada uno. Agrupar solo el turno de decisión con demora y máximo configurados. Una corrección invalida una propuesta vieja. Una baja, pausa o toma interrumpe el turno. |
| Dos asesoras, dos pestañas o respuesta desde la aplicación nativa | Validar versión y titular antes de escribir. Un solo dueño. Un eco reconcilia la salida y no dispara IA. Si no se puede determinar quién respondió, exigir revisión. |
| Envío incierto | Mostrar «Por confirmar». Reconciliar antes de permitir otro intento. Una respuesta HTTP aceptada indica recepción del comando. Mostrar envío, entrega y lectura solo con evidencia disponible. |
| Corte tras guardar o antes del acuse | Recuperar desde registro duradero, con cursor por ámbito, sin perder mensajes pendientes, foco, posición de lectura ni texto escrito después del envío. Un acuse solo limpia la versión que envió. |
| Borrado, edición o retirada | Distinguir mensaje retirado, conversación cerrada, revocación de acceso y solicitud de privacidad. Registrar una marca mínima cuando proceda, invalidar copias y evitar que un evento viejo restaure contenido. Mostrar «Retirado» solo si se recibió un evento aplicable. Nunca prometer borrado remoto sin confirmación. |
| API lenta, sin cuota o caída | Reintentos limitados con espera creciente y dispersión para operaciones seguras. Respetar espera del proveedor. Separar rechazos definitivos, incertidumbre, caducidad y cola de revisión. Sin repetición masiva al reanudar. |
| Caída de la IA | Conservar el mensaje original y el turno humano. El resto de canales, el carrito y el checkout deben seguir funcionando. |

**Salida.** Ejecutar [MSG02](tickets/MSG02.md), [CAN03](tickets/CAN03.md), [CAN05](tickets/CAN05.md) y [CAN06](tickets/CAN06.md). Registrar por canal qué se recibe, muestra, envía y concilia con la versión elegida. Una función ausente o retirada se explica en el panel. No completar acuses por inferencia.

Antes de abrir cada canal, volver a consultar las fuentes enlazadas, registrar fecha, versión, país, permisos efectivos y revisión de tratamiento de datos de BSC. Los requisitos del proveedor pueden cambiar. Ninguna prueba local sustituye esa validación.
