# BSC Conversaciones · Revisión de la segunda ola

**Ocho tickets aprobados para continuar en local.** Revisión del 18 de diciembre de 2026. Se ejecutó un agente `gpt-6-luna` por ticket, con hasta tres trabajadores simultáneos y un coordinador. Se aislaron los cambios en ocho worktrees con HEAD separado. Los resultados se revisaron y probaron antes de copiarlos al tema en `MVP2` y se volvieron a probar después de integrarlos.

El módulo sigue apagado. Los datos de prueba son sintéticos. El sitio de la tienda se usó para comprobaciones anónimas de lectura. Las instalaciones, cambios de permisos, sesiones y escrituras de prueba se hicieron en una instancia desechable de MySQL, ya detenida.

## Resultados y decisiones para la siguiente ola

| Ticket | Qué se verificó | Qué debe respetar la integración |
|---|---|---|
| [DB01](../plan/tickets/DB01.md) | Las 13 tablas coinciden con el DDL. Se interrumpió la instalación tras una tabla y se reanudó. Dos conexiones comprobaron la exclusión mutua. Repetirla conservó pedidos, hilos y consentimientos. Retirar un índice, cambiar el ámbito de opciones o usar un destino sin guardas provocó rechazo. | `Schema::migrate()` es explícito. La versión se publica tras validar estructura e índices. `ready()` realiza una inspección completa. OPS03 debe bloquear servicios incompletos y evitar esta inspección en cada visita de la tienda. |
| [F04](../plan/tickets/F04.md) | Las diez capacidades coinciden con OpenAPI. WordPress real verificó sesiones, revocación, pertenencia, roles y concesiones repetidas. Se separó el permiso para tomar una espera del permiso para responder en un chat ya asignado. | Usar `can_take()`, `can_assign()` y `allows()` con datos persistidos. El adaptador recibe una función de membresía vigente. UI01 debe contemplar el menú `bsc-dashboard`, su permiso `read` y el filtro de accesos internos. |
| [F05](../plan/tickets/F05.md) | Cifrado autenticado con Sodium, rotación, contexto incorrecto, manipulación, huella HMAC binaria de 32 bytes por cuenta, ocultación de claves y envío de un único UUID a la cola. El límite se comprobó con un doble y un contador de prueba compartido entre dos conexiones MySQL, incluida su caducidad. | Cargar claves independientes fuera del tema. Incluir tipo y referencia de la fila en el contexto. El almacén atómico usado para probar límites es de ensayo. Falta conectar el contador persistente del sitio al montar los servicios. |
| [F06](../plan/tickets/F06.md) | Las 27 fuentes previstas coinciden con el inventario. Generación determinista, huellas, comillas, Unicode, referencias con `{{marcador}}`, rutas inválidas, enlaces, archivos vacíos y UTF-8 inválido. El control de vigencia no escribe en disco. | El catálogo inicial está vacío y protegido. El comando `node tools/build-bsc-chat-copy.cjs --check` debe fallar mientras falten las fuentes. Se comprobó el éxito con el conjunto sintético completo. IA06 consumirá `sha256` y `text` por ruta relativa. |
| [CAT01](../plan/tickets/CAT01.md) | 69.900 COP equivalen a 6.990.000 centavos. Se probaron cero autorizado, falta de stock, variantes, duplicados, moneda distinta, desbordamiento, cantidades y máximo de 20 líneas. El flete queda pendiente del checkout. | CAT02 debe obtener datos públicos vigentes de Woo, confirmar variante y origen del stock. La oferta sola no reserva inventario. |
| [IA01](../plan/tickets/IA01.md) | Once etiquetas estables. Se rechazaron campos extra, claves duplicadas, nombres de clases, importes, respuestas mal formadas, contexto vacío y objetos. Una intención de compra requiere revisión. | Rutas y motivos tienen enums propios. Se añadieron dos archivos al alcance documentado de IA01 para cumplir la regla de un tipo por archivo y facilitar la autocarga. IA03 debe depurar los datos antes de construir `SafeContext`. |
| [IN01](../plan/tickets/IN01.md) | Espera sin reiniciar el reloj, responsable exclusivo, reasignación, resolución, reapertura y devolución al bot. Se probaron respuestas obsoletas, entrega leída seguida de enviada, diez estados de entrega, notas privadas y mensajes de hasta 2.000 caracteres. | Conservar `reason=awaiting_event` y llamar a `receive_event()` solo al recibir una entrada legítima. Validar versión y generación al reservar una respuesta. Un evento interno de sistema y una nota privada tienen distinta visibilidad. |
| [BI01](../plan/tickets/BI01.md) | Un pedido pendiente y una visita de confirmación aportan cero a caja. Se deduplicó Wompi y se contrastaron COD, dos abonos, reembolso parcial y total por día de Bogotá. La muestra genera 210.000 COP cobrados, 80.000 devueltos y 130.000 netos. | [Reglas de medición](../../../plugins/bsc-chat/tests/fixtures/analytics/kpis.md). El archivo de prueba almacena centavos. Separar fecha de creación, movimiento de caja, líneas, episodio y gasto. Los cambios simultáneos de analítica del tema se revisaron y quedaron fuera de esta entrega. |

## Pruebas reproducidas por coordinación

- **PHP 8.2.27 y 8.2.29.** Los 53 archivos PHP del módulo pasaron la comprobación de sintaxis en cada versión. Las tres suites anteriores y las ocho nuevas se ejecutaron en ambos órdenes. Son 44 ejecuciones correctas por ciclo completo de verificación. Se probaron también cuatro configuraciones de destino rechazadas por DB01 en cada versión.
- **WordPress 7.1.2 y MySQL 8.0.35.** Con directorio de contenido y base aislados se usaron `wpdb`, roles y tokens de sesión reales, además de las pruebas autónomas de los tickets. El acceso a red y el correo se bloquearon en el ensayo de WordPress. Las pruebas no usaron pedidos ni usuarios de la tienda.
- **Calidad.** PHPCS pasó en 38 archivos de ejecución. PHPStan pasó con la configuración del tema y en nivel 6 sobre el código de ejecución. Pasaron la prueba de límites entre capas, la comprobación de JavaScript, UTF-8, `git diff --check` y la validación de 104 fichas, 18 olas y 39 operaciones.
- **Regresiones.** 54 comprobaciones del asistente de referencia, 63 de estados de pago y 105 de conciliación Wompi. Pasaron además las pruebas sin red del transporte DeepSeek, Meta Purchase, seguridad HTTP de Wompi, stock, REST por lotes y el ejemplo analítico.
- **Tienda local.** Portada, checkout vacío e índice REST devolvieron HTTP 200 antes y después. El ejecutor web devolvió 403. El catálogo PHP no emitió contenido. No aparecieron rutas nuevas del chat.
- **Incidencia externa al módulo.** El control global de URL locales detecta una referencia previa en `.Codex/tmp/checkout-ui-auth.php`, archivo temporal ignorado por Git. No se cambió ese archivo ni la regla. El mismo control pasó sobre una copia limpia del árbol integrado.

## Repetir la verificación

El paquete incluye `revision/verify.py`. Ejecutarlo desde la raíz del tema con Python 3.10 o superior, PyYAML, Node, PHP 8.2 y los módulos mysqli, mbstring y sodium. El primer argumento es la raíz del tema. Describir cada consola de PHP mediante un par de argumentos con el ejecutable y el archivo de configuración correspondiente. La variable PHPRC se propaga a los procesos hijos.

Preparar una instancia MySQL desechable. Usar `BSC_CHAT_TEST_DB_DISPOSABLE=1`, `BSC_CHAT_TEST_DB_HOST` con loopback IPv4 y puerto, `BSC_CHAT_TEST_DB_NAME` con prefijo `bsc_chat_test_`, `BSC_CHAT_TEST_DB_USER` restringido a esa base y `BSC_CHAT_TEST_DB_PASSWORD` en el entorno. No usar la base de la tienda. DB01 crea sus tablas con un prefijo aleatorio y las retira al terminar.

```powershell
python <ruta-a-verify.py> . <ruta-a-php.exe> <ruta-a-php.ini>
php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist plugins/bsc-chat
php tools/php-vendor/bin/phpstan analyse -c phpstan.neon --level=6 plugins/bsc-chat/src plugins/bsc-chat/migrations plugins/bsc-chat/generated plugins/bsc-chat/index.php plugins/bsc-chat/bootstrap.php
node docs/chat-bsc/plan/tablero.cjs check
```

El verificador reproduce las suites del módulo y sus contratos. Las pruebas adicionales de WordPress real se hicieron con un entorno efímero independiente. El ZIP no contiene esa instalación, claves ni datos de MySQL.

## Entrega y reversión

- Commit del tema de partida `f50d2459d4b0f8217242790f31ebd1ce3a331677`. Árbol de la primera ola `262c2945eddf20c6c11414eb20000145a26d0f67`. Árbol integrado de esta revisión `9e6af4f946e5e963982f05bcdcb33aab4d9c01e4`.
- El árbol añade 39 archivos y registra los dos ajustes del inventario de IA01. Se usó un índice temporal sin crear un commit ni cambiar el índice de trabajo del usuario. El informe se guarda por separado para evitar una autorreferencia. El SHA de árbol puede caducar si Git lo recolecta antes de integrarlo en la historia.
- El paquete de traspaso incluye los archivos acumulados, el plan y las referencias bajo `base/`. Para futuros agentes, usar esa carpeta sobre un worktree separado del commit de partida y verificar el manifiesto. El tablero vivo se conserva únicamente en el clon de trabajo. El ZIP es material de desarrollo y no se instala como plugin.
- Mantener `BSC_CHAT_ENABLED=0` durante la reversión. Conservar registros y consentimientos. Si algún entorno de pruebas recibió permisos, revertir solo las concesiones explícitas. Para retroceder el código, cotejar los archivos con el manifiesto y restituir el inventario anterior de IA01, preservando cambios ajenos. Congelar el reparto mientras se reconcilia el tablero.

No se inició la ola 3. Siguen pendientes el montaje en el administrador, la persistencia de conversaciones, las reglas de intención y minimización, las fuentes de texto, el catálogo real y los adaptadores de canal. La prueba de compra con pago, las operaciones de producción y las llamadas facturables a proveedores quedan para las fases correspondientes.
