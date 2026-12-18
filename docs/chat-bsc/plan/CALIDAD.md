# Calidad de código y verificación

## Acuerdo de arquitectura

- **Domain** debe poder ejecutarse con PHP 8.2 sin WordPress, HTTP o MySQL. Contiene invariantes, identificadores, dinero y transiciones. Usar enums para estados cerrados, tipos de retorno y objetos inmutables cuando representen valores. Evitar arrays sin forma para dinero, identidad o permisos.
- **Application** coordina una operación por caso de uso con entrada, resultado y motivos tipados. Inyectar solo los puertos necesarios. Un manejador de turno despacha casos conocidos. Cálculos, decisiones de contacto y permisos deben funcionar sin modelo. No crear una clase por línea de código ni capas vacías.
- **Ports** define contratos mínimos propiedad del núcleo. **Infrastructure** encapsula consultas preparadas, WooCommerce CRUD, reloj, cifrado y proveedores. **Http** y **Admin** son adaptadores de entrada. Validan permisos y datos, llaman a Application y serializan una lista explícita. **Module** conecta los objetos. El registro de servicios se resuelve en el arranque.
- Respetar las reglas del repositorio, PHP 8.2 y compatibilidad de CI con 8.3. Tipar las interfaces, documentar formas de colecciones, usar nombres de negocio y comentarios que expliquen una decisión. Una responsabilidad y una causa de cambio por unidad. Evitar estado global mutable, capturas de errores vacías y consultas por cada fila de una lista. Sin excepciones de lint o baseline nuevas para encubrir deuda.
- **Cambios de contrato.** Validar operación, parámetros, autorización, respuesta y errores contra OpenAPI. Registrar ampliaciones en contratos nuevos y versionados. Conservar fixtures de consumidores anteriores. Migraciones compatibles y reanudables, con plan de reversión. No borrar datos al desactivar.

## Garantías obligatorias

- Aplicar permisos de WordPress, alcance por cuenta y equipo, propietario del recurso, nonce donde corresponda y huella de comando. Revalidar autorización antes de devolver resultados repetidos. Webhook público con firma y límites propios. Escape en el destino y consultas preparadas.
- Un hecho recibido tiene una clave estable. Intención de salida y cambio de estado se confirman juntos. El transporte sucede fuera de la transacción. Resultados ambiguos van a conciliación. Verificar carrera con dos conexiones reales en una base desechable. Los dobles en memoria cubren reglas, no certifican comportamiento transaccional.
- Dinero en unidad menor y moneda. Reserva, autorización, cobro, reembolso, despacho y recepción son hechos distintos. Woo controla disponibilidad, impuestos, descuentos, envío y pedido. Bloquear ofertas que cambiaron sin aceptación de la persona.
- Redactar errores por lista permitida. Nunca registrar claves, tokens, cuerpos de webhook, mensajes, direcciones o datos sensibles. Limitar exportaciones, retención y datos remitidos al proveedor. Configuración sin secretos en HTML, JavaScript, fixtures, rutas y reportes.
- Frontend modular con eventos y estado por hilo, lectura cancelable y estilos acotados. Sin HTML de clientes interpretado, sin estilos inline nuevos, sin bibliotecas de interfaz o servidores permanentes salvo decisión documentada.

## Comprobaciones que ya se pueden ejecutar

Desde la raíz del tema, con PHP 8.2+ y Node de desarrollo disponibles en PATH.

```powershell
node docs/chat-bsc/plan/tablero.cjs check
php tests/bsc-chat-reference/tests/run.php
php tests/bsc-chat-reference/tests/deepseek.php
php tests/bsc-chat-reference/analytics/demo.php --csv
```

La referencia vive bajo tests, excluido del bundle. En el ZIP independiente sustituir `tests/bsc-chat-reference/` por `BSC/referencia-php/`. El tablero dentro de `BSC/docs/chat-bsc/plan/` admite check, plan y show fuera de Git. Para reservas se necesita el repositorio real.

## DeepSeek

El [inicio rápido](https://api-docs.deepseek.com/), el [modo JSON](https://api-docs.deepseek.com/guides/json_mode/) y el [control de razonamiento](https://api-docs.deepseek.com/guides/thinking_mode/) son referencias del adaptador. Verificar contrato y tarifa antes de la prueba facturable. Modelo inicial `deepseek-flash`, endpoint HTTPS fijo `/chat/completions`, dos roles, sin streaming, razonamiento desactivado y JSON de una propiedad `intent`. El modo JSON puede devolver espacios incluso con finalización normal. Un éxito HTTP no es una clasificación válida por sí solo.

1. Sin argumentos, `tests/deepseek.php` usa un transporte falso, comprueba la forma de la solicitud, límite de respuesta, timeout y etiqueta final. La prueba llama al clasificador directamente para no saltarse la verificación por las reglas locales.
2. Con una clave de pruebas en la variable de proceso `BSC_CHAT_DEEPSEEK_KEY` y cURL con CA válida, el responsable autorizado puede ejecutar `php tests/bsc-chat-reference/tests/deepseek.php --live`. Una sola petición facturable con una consulta fija de precio. El programa no acepta texto del usuario ni la clave por argumento. No desactivar TLS. Salidas 0 válida, 1 fallo de integración, 2 falta de configuración. No pegar la clave en chat.
3. El ensayo no carga el tema. IA04 integra el cliente WordPress y su doble. IA10 valida el entorno del módulo y IA11 mide calidad semántica de un corpus aparte, con volumen limitado y costo registrado. No confundir un ejemplo correcto con una evaluación de ventas. Desactivar una intención si falla una barrera crítica.

## Pruebas que deben implementar los tickets

F02 crea `php plugins/bsc-chat/tests/run.php ID`. Antes de F02, F01 y F03 prueban de forma autónoma. El runner busca ID en unit o integration, valida la selección y nunca descubre live automáticamente. DB, Woo y WP se ejecutan en entorno desechable identificado por una configuración independiente. El banco aislado bloquea solicitudes reales. Probar rutas con sesión autorizada, falta de capacidad y equipo incorrecto. La prueba visual usa Playwright y datos de ensayo, sin actualizar automáticamente baselines. Todo skip exige motivo en el informe.

| Cambio | Verificación antes de integrar |
|---|---|
| PHP | `php -l` en los archivos propios, runner por ID y revisión WPCS y PHPStan en el alcance tocado |
| JS, CSS y accesibilidad | `npm run lint:js`, `npm run lint:inline-styles`, comprobación CSS que corresponda y Playwright local por archivo. Si hay Sass regenerar solo en un árbol aislado y revisar diff |
| Contrato o esquema | Validar OpenAPI 3.1, permisos y ejemplos. Instalar, interrumpir y reanudar en MySQL de prueba. Examinar índices y plan de consultas |
| Integración de fase | `git diff --check`, `npm run lint` y `composer run lint:quality` con dependencias instaladas. Separar fallos previos con reproducción sobre la base. Verificar que el paquete excluye tests y contiene las respuestas compiladas |
| Salida a piloto | Verificar manualmente WP, Woo, Meta, Wompi sandbox, costos y reversión. Comparar checkout sin chat y con 10 conversaciones simultáneas. Objetivos de acuse p95 < 1 s y degradación de checkout p95 ≤ 10 %. Documentar muestras y excepciones |

Cierre de cada ficha con diff limitado, criterios demostrados, salida de pruebas, riesgos y evidencia revisada por otro responsable. El tablero no reemplaza CI, revisión, permisos ni el flujo de DEPLOYMENT.md.
