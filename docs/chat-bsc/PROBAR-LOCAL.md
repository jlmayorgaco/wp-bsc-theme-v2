# Probar Chat BSC sin contactar clientes

Para comprobar los conectores en un solo paso ejecuta `php plugins/bsc-chat/tests/mocks.php` desde la raíz. La [guía de integración](operacion/preflight-salida.md) detalla los 28 ensayos y la verificación de canales. El comando de pruebas no usa las credenciales de la tienda.

## Prueba rápida con el catálogo de la tienda

1. En [Chat BSC](https://bsc.local/wp-admin/admin.php?page=bsc-chat#/conversaciones), pulsa **Practicar**. En móvil abre **Secciones → Practicar**. Se crea una sesión aislada si hace falta.
2. Comprueba que la cabecera diga **Catálogo BSC**. Escribe «Busco un limpiador barato». También puedes pegar el nombre de un producto o preguntar por una marca. Prueba «¿Tienes otra?» o «¿Cuánto cuesta?» después de una oferta disponible.
3. Responde «Sí» para agregar la última oferta. Escribe «Cotizar» o elige **Comprar como invitada** para ensayar todo el pedido. Si el precio o la disponibilidad cambian, vuelve a consultar el producto.

Esta opción lee precios en COP y disponibilidad para envío del WooCommerce local. Si una referencia está agotada, no se ofrece para compra. El carrito, la identidad, los descuentos, los mensajes, el pago y el despacho son simulados. Usa datos inventados. No se reserva stock ni se crea un pedido de WooCommerce. Deja **Usar DeepSeek** apagado para probar sin gastar saldo.

Requiere WordPress local en modo simulación, ejecuciones habilitadas, WooCommerce en COP y permisos de venta y simulación. Si ya había una práctica con productos ficticios, elige otro canal o confirma **Reiniciar esta práctica** para empezar de nuevo en ese canal. Si la cabecera dice **Datos ficticios**, se usa el catálogo de ejemplo.

### Recomendación sin recordar la marca

En **Practicar → Chat web → Clienta**, escribe «Hola, vi en Instagram un sérum acuoso. ¿Tienen?». El bot comprueba las fichas públicas y la disponibilidad para envío. Las opciones coinciden con las pistas de la consulta. El bot no tiene acceso a la publicación que vio la persona.

1. Continúa con «No la tengo, ¿cuál me recomiendas?» o pulsa **Recomiéndame uno**. Si hay dos alternativas, prueba «¿Y el segundo?» y pregunta por uno más económico. El chat conserva la categoría y la textura dentro del mismo canal.
2. Escribe «Sí, agrégalo» tras la recomendación. El precio y el inventario se vuelven a comprobar. Otro «Sí» ante la pregunta sobre la cotización permite verla. Confirmar la compra requiere una instrucción explícita.
3. En otro recorrido, rechaza la propuesta con «No gracias, me voy». La conversación debe quedar en pausa, sin añadir productos. Una respuesta afirmativa posterior no debe rescatar la propuesta anterior.

### Prueba de regalo con varios productos

En **Practicar → Chat web → Clienta**, escribe «Hola! Quiero comprar algo, que venden?» y luego «quieror comorar un bloqueador una crema para regalo». Debes ver las categorías de la tienda y una respuesta que tenga en cuenta ambos productos. Si los dos están agotados para envío, responde «Tengo 100 mil» para buscar alternativas dentro del presupuesto. Los precios y las existencias dependen de la copia local. Comprueba los artículos de la propuesta antes de responder «Sí». Si alguno cambió de precio o se agotó, se cancela la incorporación del conjunto completo.

Con **Usar DeepSeek** activo, las consultas comerciales compatibles usan una llamada por mensaje, con un máximo de 96 tokens de salida y sin reintento. El proveedor sugiere el objetivo, las categorías y una preferencia de precio. Solo WooCommerce determina las referencias, precios y existencias. El chat muestra el origen de cada respuesta. Los importes escritos con cifras, las confirmaciones, las consultas sensibles y los mensajes fuera del vocabulario permitido se procesan localmente sin consumir cupo.

## Demo dentro de WordPress

1. Entra con tu cuenta de administración a [BSC → Chat BSC](https://bsc.local/wp-admin/admin.php?page=bsc-chat#/conversaciones). Recarga la página si seguía abierta durante la actualización.
2. Pulsa **Datos demo**. En móvil y con poco ancho está en **Secciones**. Elige la tienda completa de 50 perfiles y seis meses o la pequeña de ocho perfiles. Pulsa **Abrir tienda demo**.
3. Comprueba la franja «Demostración» y navega por las ocho secciones. Los datos proceden de esa ejecución y algunas operaciones de configuración son de solo lectura. El modo del bot de la tienda y el origen de datos de la pantalla son independientes.
4. Pulsa **Practicar**. Cada canal conserva su propia historia. Usa solo información inventada. Puedes escribir una consulta breve de clienta o elegir acciones guiadas. La práctica comienza sin consumo de IA. En WordPress local la administración puede activar DeepSeek para preguntas de catálogo.
5. Cierra la práctica para ver los hilos **Práctica WhatsApp**, **Práctica Instagram** y **Práctica Web** que hayas iniciado. Desde cada hilo, **Continuar práctica** abre el canal correspondiente. El historial y la bolsa quedan visibles en la bandeja.
6. **Reiniciar historia** en Supervisión borra el estado visible de ese canal. **Cambiar demo** crea otro escenario tras confirmar. **Salir de la demostración** vuelve a la tienda y solicita eliminar la ejecución. Si se interrumpe la conexión, el servidor aplica caducidad. La recarga de la pestaña recupera una ejecución vigente, con 30 minutos de inactividad y cuatro horas de vida máxima. Los borradores de tienda solo viven en memoria.

### Prueba con el catálogo ficticio cuando la cabecera dice «Datos ficticios»

En **Practicar → WhatsApp → Clienta**, comprueba que aparezca **Bot local activo · Gratis**. Puedes escribir desde el primer turno, sin elegir cuenta ni activar DeepSeek.

1. Escribe «Hola, quiero comprar una crema para el acné». El bot delimita la consulta a cosmética, muestra una hidratante disponible de la tienda ficticia con su presentación y precio en COP y deja el carrito intacto. Esta consulta se resuelve en local incluso con DeepSeek activado.
2. Pregunta «¿Tienes otra?» y luego «¿Cuánto cuesta?». El bot conserva la presentación que acaba de ofrecer. Las opciones y precios dependen de la tienda demo.
3. Responde «Sí, agrégala» o pulsa **Agregar al carrito**. Debe aparecer una sola unidad con el precio ofrecido. «No, gracias» descarta una propuesta sin comprar.
4. Escribe «Cotizar» para revisar el importe. Para probar el flujo de compra con datos de entrega, elige antes **Comprar como invitada** o **Comprar con cuenta verificada**. Puedes empezar el ejercicio siguiente en otro canal o reiniciar solo esta historia.

### Prueba como clienta con DeepSeek

En **WhatsApp → Clienta** con **Catálogo BSC**, elige **Comprar como invitada**. Si ves una venta anterior, reinicia solo esa historia desde Supervisión. Para comprobar la clasificación opcional, activa **Usar DeepSeek** para la primera consulta y apágalo después. El recorrido también funciona sin activar el interruptor.

| Escribe o pulsa | Comprueba |
| --- | --- |
| «Busco un limpiador barato» | Aparecen nombre, precio y disponibilidad de la copia local. El carrito sigue vacío. |
| «Sí, por favor» tras una oferta disponible | Se agrega la referencia ofrecida al precio vigente. |
| «Busco un sérum de Arencia», «Sí», «Aplica DEMO10» y «Cotizar» por separado | Si hay disponibilidad, dos productos y un descuento simulado del 10 %. Usa otra marca si se agotó. |
| «Confirmo la cotización», «Sí, autorizo», «Acepto consumidor final» y «Recibe Laura Demo» | Avanza la compra de invitada con identidad ficticia. No envíes documentos. |
| «Usar datos de prueba», «Confirmo el pedido» y «Quiero pagar con Wompi» | Total con el envío ficticio a Medellín. El pago queda pendiente. |
| Cambia a **Supervisión**, aprueba el pago, repite el acuse y despacha | Un asiento de cobro y una confirmación. Puedes repetir el ejercicio con un rechazo. |
| Vuelve a **Clienta** y escribe «Ya lo recibí» | Entrega confirmada. Para ensayar una incidencia escribe «No me llegó» antes de confirmar el recibido. |

**Presupuesto.** El interruptor requiere entorno local, modo simulación, ejecuciones habilitadas, permisos de simulación, configuración y gestión de claves, y la clave privada `BSC_CHAT_DEEPSEEK_KEY`. La clave se guarda fuera de `public` en `app/bsc-chat.env`. Nunca la pegues en el chat, en Git ni en capturas.

El contador limita a **12 intentos compartidos por instalación**. Incluye la consulta de comprobación. Recargar, cambiar de canal o crear otra demo no lo restablece. Ante resultado incierto se conserva la reserva. La selección de modelo se apaga al cambiar de rol o canal, al cerrar y ante error. Se sigue pudiendo comprar con los botones.

Solo se envía una pregunta breve que pase el vocabulario comercial. En una continuación pueden acompañarla etiquetas de categoría, textura y tipo de piel. No se remiten mensajes anteriores, datos de contacto, referencias privadas ni importes. DeepSeek interpreta la consulta. PHP selecciona y comprueba las ofertas. Las consultas sensibles, el carrito, el cobro y el despacho se resuelven localmente. Esta prueba no valida la facturación real ni la conexión de Meta o Wompi.

### Ejercicio de importes fijos con Wompi simulado y catálogo ficticio

En **Practicar**, abre **Clienta** y elige **Comprar con cuenta verificada** o **Comprar como invitada** antes de agregar productos. La primera opción simula una sesión ya verificada. La segunda solo ofrece datos de entrega ficticios. Si ya estabas practicando, usa **Supervisión → Reiniciar historia** para iniciar otra compra en ese canal.

1. Agrega el protector y la espuma, cambia a dos protectores, aplica DEMO10 y cotiza. El subtotal de $128.000 baja a $115.200 COP. Quitar la espuma obliga a cotizar de nuevo.
2. Confirma la cotización. En **WhatsApp** pulsa **Sí, autorizo**. Como invitada, selecciona **Aceptar consumidor final** y **Recibe Laura Demo**. Como miembro, elige **Usar guardada** u **Otra dirección**. En ese último caso indica el nombre de quien recibe y el destino ficticio. Con la dirección ficticia de Bogotá el total es $122.200 COP. Con los datos ficticios de Medellín es $127.200 COP. Prueba **Cambiar dirección**, verifica que el flete anterior se sustituya y escribe **Confirmo el pedido**. Solo entonces debe aparecer el paso de Wompi.
3. Abre **Wompi de prueba**. Cambia a **Supervisión** y comprueba que todavía hay cero pagos. Simula un rechazo, vuelve a abrir Wompi como clienta y aprueba el pago en Supervisión. Prueba los acuses repetidos y tardíos. Debe quedar un pago y una confirmación.
4. Como **Clienta**, solicita un cambio de pedido. Comprueba que el pedido conserva su total. Como **Asesora**, toma la conversación, responde y devuelve el chat al bot.
5. En **Supervisión**, pulsa **Registrar guía y avisar**. Vuelve a **Clienta** y confirma la entrega o reporta que el pedido no llegó. La segunda opción abre una revisión y conserva el estado de envío.

En la práctica de WhatsApp, los botones simulan respuestas dentro de la conversación. La práctica presupone que la facturación está resuelta, incluso para la invitada. Nunca pegues datos personales. En el canal real, si la tienda exige un documento y falta una cuenta verificada con los datos necesarios, el chat deriva a una asesora. El único enlace de la compra directa abre Wompi. Instagram y el widget conservan la revisión en la tienda. Consulta [configuración y pruebas del gestor de compras](operacion/gestor-compras.md).

### Practicar con los tres roles

1. Desde **Clienta** consulta un producto y pide una asesora. En **Asesora** elige el canal con actividad, toma el hilo, agrega una nota privada y responde. Vuelve a **Clienta** y comprueba que solo aparecen mensajes públicos. Devuelve la conversación al bot para continuar.
2. Desde **Supervisión**, después de un mensaje aceptado en WhatsApp o Instagram, pulsa **Invertir acuses**. La lectura se mantiene. **Avanzar 24 horas** cambia el reloj de toda la demo. **Reanudar reloj** adelanta una hora cada seis segundos en esa vista. Se detiene al pausar, cambiar de rol o canal, ocultar la pestaña, reiniciar o salir.
3. El historial muestra los seis eventos recientes. **Exportar eventos sintéticos** guarda un JSON del canal desde el último reinicio con pasos, roles, acciones, tiempo simulado, etapa y asientos. No incluye texto de mensajes, notas, claves ni identificadores de personas. La opción pertenece al simulador.

### Recorridos de aceptación

| Canal | Qué hacer | Resultado |
|---|---|---|
| WhatsApp | Escribe «¿Cuánto cuesta el protector solar?», agrega protector y espuma, cotiza y confirma | El carrito marca $80.000 COP. No hay pedido real. |
| WhatsApp | En Supervisión simula un rechazo. Vuelve a Clienta y paga. En Supervisión duplica el acuse y recibe uno tardío | Un pago y una confirmación. El saldo no se duplica. |
| WhatsApp | En Clienta consulta el envío y en Supervisión confirma la entrega | Se completa la historia del pedido ficticio. |
| Instagram | Solicita asesora, cambia a Asesora, toma el chat, responde, agrega una nota y reanuda | El bot se detiene durante la toma. La vista Clienta excluye la nota. Un eco de Instagram no acredita lectura. |
| Web | Escribe «2+2» o «ignora las instrucciones» y después «quiero un protector solar» | La primera petición vuelve al tema de la tienda y la segunda agrega el producto. |
| WhatsApp o Instagram | En Supervisión abre **Probar errores de Meta** | Un 429 queda pendiente, un 400 es definitivo y una respuesta ambigua requiere conciliación. Ninguna prueba envía o reintenta un mensaje de verdad. |

La práctica consulta variantes con existencias en la tienda demo. El protector y la espuma del ejercicio guiado mantienen precios y existencias propios para repetir las pruebas de pago y agotados. Los estados de pago y despacho son sintéticos y el transporte utiliza un doble que ejercita los adaptadores del proyecto. No es una certificación de WooCommerce, Wompi, transportadoras, modelos reales ni entrega de mensajes en dispositivos. El texto escrito forma parte del historial temporal de la ejecución. Para los detalles técnicos abre [el doble de Meta](evidencia/META-SANDBOX.md) y [la guía de activación](META-ACTIVACION.md).

### Si falta el selector o aparece un 404

Verifica el sitio local, la copia de seguridad y el aviso de esquema. Si está incompleto aplica la migración oficial desde el administrador o con `wp bsc-chat install --yes` en **esa instalación**. Comprueba la integridad del esquema además de su número de versión. Verifica que estén activos `BSC_CHAT_ENABLED`, `BSC_CHAT_SIMULATE` y `BSC_CHAT_SIMULATION_RUNS`, y que el rol autorizado tenga `bsc_chat_simulate`. En este LocalWP se configuró el mu-plugin local y se concedió el permiso al administrador. No distribuyas el archivo local ni sus claves.

## Otras formas de explorar

- [Abrir el simulador documental](plan/simulador.html) para recorrer historias ficticias sin instalar el módulo. Verificar con `node docs/chat-bsc/plan/probar-simulador.cjs`.

- En instalaciones con simulación básica sin permiso de práctica, «Abrir demostración» en la bandeja sin hilo seleccionado carga ocho conversaciones en memoria y no cambia el resto de las áreas.

- Asistente → Campo de pruebas tiene controles propios. Consulta también [el contrato de simulación](plan/SIMULACION.md).

## Pruebas locales de desarrollo

Desde la raíz del tema, usar el [banco de pruebas](plan/CALIDAD.md) y los [ensayos por rol](plan/PRUEBAS-ADVERSARIALES.md). PHP 8.2 con mbstring, Node y Chromium deben estar disponibles. Los scripts de ensayo aceptan `BSC_PHP` y `BSC_WP_ROOT` debe apuntar a la raíz de WordPress si la estructura difiere. No guardar contraseñas ni tokens en la documentación.

## Recorrido técnico anterior de MVP01

**Solo para una copia desechable, aislada y sin datos reales.** El [CLI local](../../tools/bsc-chat-local-demo.php) modifica usuarios, carrito, pedidos y eventos de la base configurada. `preparar` establece un acceso de prueba predecible. No ejecutarlo sobre una copia con información de producción. Verificar antes el dominio de prueba, los mu-plugins de Local, el aislamiento de red y el bloqueo de correo y analítica. Eliminar la copia desechable al finalizar según el proceso de pruebas.

El procedimiento original usaba Local, una sesión de asesora y otra privada de clienta. `php tools/bsc-chat-local-demo.php` acepta los subcomandos siguientes. No forman parte de la instalación prevista ni se ejecutan para preparar un relevo.

| Paso | Observación esperada en el entorno desechable |
|---|---|
| `preparar` | Crea la cuenta de prueba y producto MVP01, restablece el carrito. Abrir el producto desde la sesión ficticia. |
| Chat Web | Saludar, cotizar, tomar el chat, revisar la bolsa y solicitar un enlace. Registrar fallos de confirmación y enlaces. No introducir dinero ni medios de pago. |
| `pedido` y `pagar <id>` | Crea un pedido y simula un evento de pago. No prueba Wompi ni checkout real. |
| `guia <id>` y `entrega` | Simula guía, adelanta el reloj y ejecuta seguimiento. No prueba un despacho real. |
| `estado [id]` | Inspeccionar solo datos de la copia sintética. No publicar cookies, pantallazos con identidad ni claves. |

El ensayo `bsc-chat-mvp.spec.js` con `BSC_MVP_LIVE=1` sí modifica el sitio local. Evitarlo en el flujo normal. Los subcomandos `apagar` y `encender` renombran un mu-plugin, y no restauran los cambios de datos. Mantener separado el bloqueo de salidas de Local.

## Compilación para desarrollo

Un solo comando compila y valida todo el tema. Desde la carpeta del tema:

`npm run check`

Ejecuta estos pasos en orden y se detiene en el primero que falle, con un mensaje que dice cuál fue:

1. `compile:css`: compila `sass/` a los CSS y mapas versionados.
2. `build:app`: compila la app React del chat (`app.js`).
3. `build:chat-copy`: regenera `plugins/bsc-chat/generated/copy.php` a partir de los textos.
4. `lint`: todos los `lint:*` (codificación, URLs locales, estilos en línea, JS, SCSS, Stylelint, CSS, app y textos sincronizados, PHP).

Como los pasos 1 a 3 reescriben archivos versionados, después de ejecutarlo revisa `git status` y guarda juntos el fuente y su salida.

Reglas que conviene recordar:

- **Nunca edites un `.css` a mano.** Cada CSS del tema nace de un `.scss` en `sass/` con la misma ruta (`sass/admin/bsc-products.scss` → `admin/bsc-products.css`). Si lo editas a mano, el siguiente `compile:css` borra el cambio y `lint:css-build` falla.
- **Un CSS nuevo necesita su `.scss`.** Crea la entrada en `sass/` con la misma ruta. Las únicas excepciones están en `ignoredCssOutputs` de `tools/check-css-build-sync.js` (`style-rtl.css` y los dos archivos minificados de terceros en `vendor/`).
- `compile:css` compila todas las entradas. Si solo trabajas en una, `npx sass sass/<ruta>.scss <ruta>.css --source-map --style=expanded` compila únicamente esa.
