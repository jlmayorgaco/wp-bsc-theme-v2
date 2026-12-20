# De la auditoría al producto conectado

[Inicio para Claude](../CLAUDE.md) · [Informe original](../historico/AUDITORIA-CLAUDE.md) · [Política de canales y API](CANALES.md) · [Plan completo](ROADMAP-PRODUCCION.md) · [Tablero](INDICE.md)

## Decisiones de alcance

- Entregar Web, WhatsApp e Instagram con una bandeja común dentro de WordPress. Incluir notas internas y traspaso. Abrir cada canal de forma gradual en supervisado. La meta incluye los tres canales y el ciclo comercial completo aunque un piloto se adelante a otro.
- Conservar el diseño existente, los casos de negocio, la demo aislada, voz, fotos, pantallazos, automatizaciones, campañas, fidelización, talleres, notificaciones, medición y posventa. El recorte a unas 35 fichas y la estimación de 5–6 semanas del informe no se adoptaron.
- DeepSeek es el primer proveedor de texto propuesto. Costes y capacidades se verifican antes de usarlo. Contraentrega se implementa y prueba con restricciones, pero queda apagada donde falte la regla comercial. No suponer que todas las personas o productos califican.
- La propuesta de olas 9–18 es un agrupamiento de temas. R0–R5, las dependencias y las reservas del tablero rigen el trabajo. No crear un segundo backlog ni interpretar la profundidad `wave` como una fecha o una autorización.

## Qué se comprobó al recibir el proyecto

Lectura del árbol local con cambios sin confirmar sobre `85139b1`. El informe de Claude se preserva como fuente de hallazgos. Su cifra de 80 frases carece del archivo de ejemplos y la estimación de unas 55 piezas desconectadas exige inventario. Las cifras de pruebas de distintos cortes no se suman.

| Situación | Evidencia, límite y trabajo por hacer | Fichas |
|---|---|---|
| Interfaz compartida | [index.jsx](../../../plugins/bsc-chat/app/src/index.jsx) monta las vistas de ocho secciones. [Nav.jsx](../../../plugins/bsc-chat/app/src/shell/Nav.jsx) y [Header.jsx](../../../plugins/bsc-chat/app/src/shell/Header.jsx) comparten navegación. Preservar menú WP, historial alto, Enviar móvil, selects, foco y filtros. Comprobar el paquete desde copia limpia antes de dar por aceptado el rediseño. | BLD01, UX01–11, QA08 |
| Mensajes y bolsa | La vista local recupera un borrador al volver y hay pruebas de bolsa tardía. Falta certificar edición durante envío, revocación, propietario, orden y ausencia de consultas repetidas para un hilo sin carrito. | MSG01–02, BOL01, SEC01, SEC03–04, CNX07, CAN05 |
| Inicio y legibilidad | Reproducir «Nada pendiente» frente a 13 en espera, alias técnicos, permisos sin traducir y 404 repetidos. Tratar nombre privado, dato ausente y permiso denegado por separado. | UX07–08, BOL01, PERF04 |
| Pausa | La cabecera local consulta de nuevo tras un acuse perdido y oculta la acción si el servidor niega el permiso. Falta probar respuesta indeterminada, éxito parcial, cambio de rol y alcance de Web. | SUP01–02 |
| Señales de compra | Reproducir negación, medicamento, varias cantidades, combinación, variante, orden de cotización y «sí» ambiguo. Guardar mensaje y propuesta en la secuencia correcta. | BAJA01, VENTA01–04, MSG02, IA34 |
| Pedido y pago | Widget Web, carrito y flujos del tema aportan una base. Reproducir desde checkout real en entorno de prueba, incluida identidad, Wompi, notificación, reversión y duplicados. No dar por probada la cadena completa con el CLI de demo. | VENTA05–08, PAGO01–02, QA06 |
| IA | Hay [clases de IA](../../../plugins/bsc-chat/src/Infrastructure/AI/) y ruta simulada. Probar clasificación, redacción, presupuesto y medios desde la composición real, incluidas respuestas para agradecimiento, horario y contraentrega. | IA26–35, IA10–11, IA22, IA24 |
| Canales | [Module::adapter](../../../plugins/bsc-chat/src/Module.php) contempla Web y limita los otros transportes a simulación. [Transport.php](../../../plugins/bsc-chat/src/Infrastructure/Meta/Transport.php) recibe un transporte inyectado. Faltan registro público, transporte de red efectivo, cuentas y prueba completa de recepción y salida. | CAN01–06, OPS13, CNX08, QA02 |
| Instalación | `Module::install()` ya existe. `Module::flag()` lee el entorno. [Schema.php](../../../plugins/bsc-chat/src/Infrastructure/Db/Schema.php) crea tablas si faltan. Probar evolución de tablas existentes y ofrecer un camino de instalación operable. | DB05, OPS12 |
| Cola y continuidad | Hay ganchos de Action Scheduler. Comprobar avance sin tráfico, administrador cerrado y sin ayudas locales. Restaurar datos y clave desde una copia. | OPS09, OPS11–12, OPS08, QA09 |
| Privacidad | Cifrado o nonce por sí solos no acreditan seguridad del conjunto. Validar secretos, permisos de objeto, sesiones, revocación, suscripciones, conservación y borrado completo. | SEC01–05, DAT01, REV02 |
| Clases desconectadas | Detectar referencias vía descriptores, inyección y trabajos. Clasificar y conectar o justificar la retirada por separado. No borrar por falta de coincidencias de texto. | CONTR01, QA12, REV01–02 |

## Orden práctico

Las filas agrupan trabajo. Una fila no anula las dependencias de las fichas. Empezar por la base de la demo y riesgos de atención que estén libres. Si falta acceso externo, mantener su tarea bloqueada y avanzar trabajo local.

| Resultado observable | Camino | Se puede aceptar cuando… |
|---|---|---|
| Base reproducible | BLD01, UX01, DB05, OPS12 | Una copia sin ayudas de Local instala, conserva la tienda operativa y monta la UI con sus fuentes y compilados. |
| Demo con datos | SIM01 → SIM02 y SIM08 → SIM09 → SIM03 → SIM04 | Se puede pasar de Tienda a Datos demo, navegar por las ocho áreas, cambiar de rol y salir sin mezclar sesiones. También hace falta la rama de permisos, UX06 y SEC04. |
| Conversación fiable | SEC01, BOL01, SUP01, BAJA01, MSG01–02, CNX07, VENTA01–04 | Las bajas prevalecen, una propuesta es inequívoca, el permiso se revalida y un acuse tardío no borra la siguiente respuesta. |
| Operación completa con dobles | CAN01–06, IA26–34, OPS09–13, SIM05–07 y R3 | Los adaptadores se prueban desde el ingreso. Entrega, inventario, taller, consentimiento y medición son reconciliables. |
| Producto local demostrable | QA11, QA12, OPS11, REV01, REV02, FIN01 | Se ejecuta el paquete en una instalación desechable, con proveedores interceptados y toda la evidencia revisada. |
| Validación externa | STG01, tareas externas de R4 y QA05 | Titular, versión, cuenta permitida, presupuesto, retorno y permisos confirmados. Ensayo de carga, restauración y uso humano por rol. |
| Adopción escalonada | LAN01–02, IA11, LAN03, LAN04, LAN07, LAN05–06, FIN02 | Evaluar Web, WhatsApp, Instagram, seguimiento y campañas por separado. Aceptación del alcance completo y reversión demostrable. |

## Criterio de producto listo para configurar

En una copia limpia el responsable debe poder instalar sin editar el plugin, proporcionar secretos por el mecanismo protegido, identificar la cuenta, comprobar cada permiso y callback, ver una respuesta en la bandeja y autorizar el primer envío de ensayo. El panel indica qué falta, cómo resolverlo y qué sigue funcionando. No habilitar contacto automático por instalar o guardar una clave.

| Prueba de salida | Evidencia mínima |
|---|---|
| Ensamblaje | Por capacidad, registrar entrada → controlador o hook → proceso → almacenamiento → trabajo → efecto. Incluir versión, actor, comprobación negativa y punto de reversión. [QA12](tickets/QA12.md) verifica la matriz. |
| Mensajería | Dos asesoras, dos pestañas, mismo nombre, versiones iguales, 429, tiempo agotado, eco, retirada, caída antes y después de persistir. Ningún mensaje ajeno, duplicado o marcado como entregado sin evidencia. |
| Continuidad | Sin IA o con un canal caído, la bandeja conserva lo recibido y permite atender por rutas autorizadas. Pausar solo el alcance afectado, recuperar cola estancada y reanudar sin reenvío indiscriminado. |
| Datos y comercio | Probar borrado autorizado y revocación con un evento retrasado. Un cobro confirmado una vez, una reserva válida por cupo, stock conciliado y una conversión por destino. |
| Empaquetado | Comparar un paquete extraído con el árbol integrado. Excluir pruebas, docs, datos locales, dependencias de desarrollo y secretos. Verificar recursos, migraciones y textos compilados que necesita la ejecución. No incluir un mu-plugin de Local como dependencia implícita. |
| Rendimiento | Registrar p50 y p95 con volumen, cola y hardware frente a la tienda sin chat. Usar [los objetivos medibles](ROADMAP-PRODUCCION.md#5-indicadores-y-límites-de-salida). Un tiempo sintético del navegador no mide el servidor. |
| Operación | Designar quién recibe alertas y quién puede detener cada salida. Practicar restauración de clave y datos, recuperación con mensajes en vuelo y vuelta al modo supervisado. Revisar versiones y políticas de proveedores antes de habilitar y ante cada cambio. |

**Parada.** Un dato cruzado, baja ignorada, pago ambiguo, pérdida de mensaje, secreto expuesto o envío fuera de ámbito bloquea la capacidad afectada. Conservar el registro saneado, aislar el efecto, reproducir y revalidar antes de reanudar. Exigir pruebas repetibles y recuperación ante fallos en vez de prometer disponibilidad absoluta.
