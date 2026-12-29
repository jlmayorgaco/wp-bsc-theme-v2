# Índice de trabajo de Chat BSC

[Venta integral P0–P4](VENTA-INTEGRAL.md) · [Pruebas y pendientes de WhatsApp](../evidencia/aceptacion/VENTA-INTEGRAL.md)

[Plan completo](ROADMAP-PRODUCCION.md) · [Asignación](AGENTES.md) · [Simulación](SIMULACION.md) · [Pruebas adversariales](PRUEBAS-ADVERSARIALES.md)

La ola expresa profundidad de dependencias. Para repartir tareas compatibles consultar el tablero. Los cierres revisados se leen de estado.json y el registro local añade las reservas. Para retomar el trabajo, abrir la [guía de continuidad](../CLAUDE.md).

## R0 · Atención y protección (31)

| Ficha | Entrega | Entorno | Agente | Depende de |
|---|---|---|---|---|
| [SEC01](tickets/SEC01.md) | Autorizar la bolsa en cada lectura y escritura | Local | Sonnet | HTTP02, SALE01, QA07, APP06 |
| [BOL01](tickets/BOL01.md) | Aislar la bolsa al cambiar de conversación | Local | Sonnet | APP06 |
| [VENTA01](tickets/VENTA01.md) | Confirmación inequívoca ligada a una propuesta | Local | Sonnet | SALE08 |
| [BAJA01](tickets/BAJA01.md) | Dar prioridad al retiro de permiso | Local | Sonnet | OUT01, IA02 |
| [SUP01](tickets/SUP01.md) | Reconciliar una pausa de resultado incierto | Local | Sonnet | OPS01, APP04 |
| [MSG01](tickets/MSG01.md) | Mantener el texto escrito durante un envío | Local | Luna | APP02, IN04 |
| [CNX07](tickets/CNX07.md) | Estados de entrega y errores que permiten actuar | Local | Luna | SUP01, MSG01, BOL01 |
| [MSG02](tickets/MSG02.md) | Ordenar ráfagas y conservar la versión que se respondió | Local | Sonnet | MSG01, CNX07, META05 |
| [SEC03](tickets/SEC03.md) | Entregar responsable y ventana reales por hilo | Local | Sonnet | SEC01, META06 |
| [SEC04](tickets/SEC04.md) | Purgar datos al perder permisos durante la sesión | Local | Sonnet | SEC03, MSG01 |
| [SUP02](tickets/SUP02.md) | Mostrar el alcance exacto del interruptor | Local | Luna | SUP01, SEC03, UX01 |
| [DB05](tickets/DB05.md) | Migraciones pequeñas reanudables y compatibles | Local | Sonnet | DB01, DB02 |
| [OPS12](tickets/OPS12.md) | Instalar y actualizar sin depender del mu-plugin local | Local | Sonnet | DB05, F01, OPS03 |
| [PERF03](tickets/PERF03.md) | Paginar antes de leer y descifrar mensajes | Local | Sonnet | DB05, SEC03, IN03 |
| [UX12](tickets/UX12.md) | Buscar en toda la bandeja autorizada | Local | Luna | PERF03, APP02 |
| [PERF04](tickets/PERF04.md) | Reducir el coste del refresco sin perder avisos | Local | Sonnet | PERF03, SEC04 |
| [UX01](tickets/UX01.md) | Verificar la carga integrada en el administrador | Local | Haiku | APP01, APP02 |
| [UX02](tickets/UX02.md) | Controles y foco al cerrar paneles | Local | Luna | UX01 |
| [BLD01](tickets/BLD01.md) | Verificar una compilación reproducible de la interfaz | Local | Haiku | APP01 |
| [PERF01](tickets/PERF01.md) | Comprobar dependencias de WordPress por pantalla | Local | Luna | BLD01, UX01 |
| [PERF02](tickets/PERF02.md) | Ensayar latencia y caché con dos asesoras | Local | Luna | PERF04, PERF01, UX12 |
| [UX03](tickets/UX03.md) | Definir tokens BSC exclusivos de la app | Local | Haiku | UX01 |
| [UX04](tickets/UX04.md) | Separar los estilos sin cambiar el diseño | Local | Luna | UX03, UX02 |
| [UX05](tickets/UX05.md) | Cargas estables y recuperables | Local | Luna | UX04, CNX07 |
| [UX06](tickets/UX06.md) | Una entrada en BSC y navegación por tareas | Local | Luna | UX01, SUP02 |
| [UX07](tickets/UX07.md) | Mensajes breves con acción siguiente | Local | Haiku | CNX07, UX06 |
| [UX08](tickets/UX08.md) | Inicio que prioriza trabajo pendiente | Local | Haiku | UX06, UX07 |
| [UX09](tickets/UX09.md) | Dividir ajustes largos en pasos recuperables | Local | Luna | UX05, UX06 |
| [UX10](tickets/UX10.md) | Atajos, filtros propios y siguiente conversación | Local | Luna | UX12, UX02, MSG01, UX06 |
| [UX11](tickets/UX11.md) | Auditar pantallas, estados y anchos útiles | Local | Luna | UX10, UX09, UX08, PERF02 |
| [QA08](tickets/QA08.md) | Fijar referencias visuales aprobadas en WordPress | Local | Luna | UX11 |

## R1 · Venta y práctica (21)

| Ficha | Entrega | Entorno | Agente | Depende de |
|---|---|---|---|---|
| [SIM01](tickets/SIM01.md) | Aislar un mundo de ensayo por ejecución | Local | Sonnet | F02, META02, MVP01 |
| [SIM08](tickets/SIM08.md) | Generar una tienda ficticia coherente y reproducible | Local | Luna | SIM01, F02, MVP01 |
| [SIM02](tickets/SIM02.md) | Exponer escenarios y comandos de simulación | Local | Sonnet | SIM01, HTTP01 |
| [SIM09](tickets/SIM09.md) | Conectar las ocho secciones a una sesión demo aislada | Local | Sonnet | SIM02, SIM08, SEC04 |
| [SIM03](tickets/SIM03.md) | Abrir Practicar desde la bandeja integrada | Local | Luna | SIM02, UX06, SIM09 |
| [SIM04](tickets/SIM04.md) | Conducir la misma historia desde tres roles | Local | Luna | SIM03 |
| [VENTA02](tickets/VENTA02.md) | Respetar negación, riesgo y temas ajenos | Local | Sonnet | BAJA01, VENTA01, IA08, CON02 |
| [VENTA03](tickets/VENTA03.md) | Cotizar varias líneas, variantes y cantidades | Local | Sonnet | VENTA02, CAT03 |
| [VENTA04](tickets/VENTA04.md) | Recomendar dentro del presupuesto | Local | Luna | VENTA03, CAT06 |
| [VENTA05](tickets/VENTA05.md) | Validar y canjear la bolsa en WooCommerce | Local | Sonnet | VENTA04, BOL01, SEC01, SALE03 |
| [VENTA06](tickets/VENTA06.md) | Enlace accionable seguro en el widget Web | Local | Sonnet | VENTA05, WEB02 |
| [VENTA07](tickets/VENTA07.md) | Verificar identidad y pedido exacto | Local | Sonnet | SALE06, CON04 |
| [VENTA08](tickets/VENTA08.md) | Recoger envío y perfil opcional en checkout | Local | Sonnet | VENTA05, VENTA07, SALE04 |
| [PAGO01](tickets/PAGO01.md) | Conciliar cobros y devoluciones una sola vez | Local | Sonnet | VENTA08, SALE05, BI04 |
| [PAGO02](tickets/PAGO02.md) | Contraentrega, cancelación y pago tardío | Local | Sonnet | PAGO01 |
| [SIM05](tickets/SIM05.md) | Reproducir compra, cobro y entrega sin CLI | Local | Sonnet | SIM04, PAGO02, VENTA06 |
| [CONTR01](tickets/CONTR01.md) | Inventariar contratos activos y corregir diferencias | Local | Sonnet | SEC03, SIM02 |
| [SEC02](tickets/SEC02.md) | Secretos protegidos y rotación verificable | Local | Sonnet | F05, ADM20 |
| [SEC05](tickets/SEC05.md) | Privacidad de suscripciones y permisos de administración | Local | Sonnet | SEC02, QA07, DB05 |
| [IA32](tickets/IA32.md) | Limitar abuso y coste por visitante, contacto y cuenta | Local | Sonnet | IA02, IA03, IA05, BAJA01 |
| [ACC01](tickets/ACC01.md) | Accesibilidad completa de tienda y panel | Local | Luna | QA08, VENTA06, SIM04 |

## R2 · Canales y asistencia (32)

| Ficha | Entrega | Entorno | Agente | Depende de |
|---|---|---|---|---|
| [CAN01](tickets/CAN01.md) | Conectar WhatsApp mediante transporte inyectado | Local | Sonnet | SUP02, SEC02, META03, META05 |
| [CAN02](tickets/CAN02.md) | Conectar Instagram con identidad propia | Local | Sonnet | CAN01, META04 |
| [CAN03](tickets/CAN03.md) | Evitar envíos tardíos tras toma o pausa | Local | Sonnet | CAN02, SEC04, META07, MSG02 |
| [CAN04](tickets/CAN04.md) | Continuidad Web a WhatsApp con verificación | Local | Sonnet | CAN03, WEB05 |
| [CAN05](tickets/CAN05.md) | Recuperar mensajes, acuses y borradores al reconectar | Local | Sonnet | CAN03, PERF04, MSG02 |
| [CAN06](tickets/CAN06.md) | Mostrar capacidades por canal y degradar formatos con claridad | Local | Sonnet | CAN02, IA31, MSG02 |
| [IA26](tickets/IA26.md) | Conectar DeepSeek con presupuesto y salida estructurada | Local | Sonnet | VENTA02, SEC02, IA04, IA05, IA32 |
| [IA27](tickets/IA27.md) | Fuentes aprobadas y guiones Markdown por intención | Local | Luna | IA26, IA13 |
| [IA28](tickets/IA28.md) | Ensayar, comparar y publicar con confirmación | Local | Sonnet | IA27, SUP01, SIM03, IA21 |
| [IA29](tickets/IA29.md) | Copiloto de ventas y traspaso explicado | Local | Sonnet | IA28, CAN03, VENTA04 |
| [IA30](tickets/IA30.md) | Rutina voluntaria y compatibilidad de productos | Local | Luna | IA27, VENTA04 |
| [IA31](tickets/IA31.md) | Adjuntos de prueba con consentimiento y alternativa | Local | Sonnet | IA26, CAN02 |
| [IA33](tickets/IA33.md) | Leer pantallazos con OCR y revisar la interpretación | Local | Sonnet | IA31, IA32 |
| [IA34](tickets/IA34.md) | Probar límites de tema y autoridad en el flujo completo | Local | Sonnet | IA33, IA28, IA29 |
| [CX09](tickets/CX09.md) | Tarjetas de producto y ayuda visible en Web | Local | Luna | VENTA06, CAN04, IA30 |
| [SIM06](tickets/SIM06.md) | Ensayar caídas de proveedor y traspaso | Local | Luna | SIM05, IA29, IA31, CX09, IA34, CAN05, CAN06 |
| [OPS09](tickets/OPS09.md) | Medir salud y recuperar cola estancada | Local | Sonnet | DB05, CAN03, OPS12 |
| [OPS13](tickets/OPS13.md) | Guiar la conexión desde Ajustes y verificar cada cuenta | Local | Sonnet | OPS09, CAN05, CAN06, IA26, SEC02 |
| [OPS10](tickets/OPS10.md) | Escalar por turno, espera y disponibilidad | Local | Luna | SUP02, OPS09 |
| [CNX06](tickets/CNX06.md) | Avisos privados y resumen operativo | Local | Sonnet | SEC05, OPS10 |
| [UX13](tickets/UX13.md) | Buscar pedidos, productos y clientas con teclado | Local | Luna | UX10, VENTA07 |
| [UX14](tickets/UX14.md) | Bandeja instalable sin almacenar conversaciones | Local | Sonnet | CNX06, UX13 |
| [VT01](tickets/VT01.md) | Vincular una cuenta BSC desde WhatsApp | Local | Luna | VENTA07, CAN01, SEC02 |
| [VT02](tickets/VT02.md) | Elegir opciones y cantidades en español colombiano | Local | Luna | VENTA03, CAN01 |
| [VT03](tickets/VT03.md) | Corregir la selección sin perder líneas ni aceptar dudas | Local | Luna | VT02, MSG02 |
| [VT04](tickets/VT04.md) | Permitir invitada con factura de consumidor final autorizada | Local | Luna | VENTA08, CAN01 |
| [VT05](tickets/VT05.md) | Reutilizar el envío guardado sin exponer la dirección | Local | Luna | VT01, VT04 |
| [VT06](tickets/VT06.md) | Recuperar un intento de Wompi sin duplicar pedidos | Local | Luna | PAGO02, CAN01 |
| [VT07](tickets/VT07.md) | Reservar el último uso del cupón de WooCommerce | Local | Luna | VT04, VENTA05 |
| [VT08](tickets/VT08.md) | Practicar la compra completa como invitada y como miembro | Local | Luna | SIM09, VT04, VT05 |
| [VT09](tickets/VT09.md) | Caducar, revocar y limpiar el acceso a pedidos | Local | Luna | VT01, BAJA01 |
| [VT12](tickets/VT12.md) | Recibir fotos de producto por Instagram y Web | Local | Luna | IA33, CAN02, CAN06 |

## R3 · Operación y fidelización (27)

| Ficha | Entrega | Entorno | Agente | Depende de |
|---|---|---|---|---|
| [CNX01](tickets/CNX01.md) | Resolver hechos reales y programar contactos | Local | Sonnet | BAJA01, CAN03, OPS09, OUT02 |
| [CRM04](tickets/CRM04.md) | Ficha verificada, preferencias y notas internas | Local | Sonnet | CNX01, VENTA07 |
| [CRM05](tickets/CRM05.md) | Puntos, regalos, encargos y apartado en tienda | Local | Luna | CRM04, VENTA05 |
| [CNX03](tickets/CNX03.md) | Conectar reservas y espera de talleres | Local | Sonnet | PAGO02, TAL02 |
| [TAL05](tickets/TAL05.md) | Registrar asistencia y entregar kit sin duplicar | Local | Sonnet | CNX03, DB05 |
| [ENV01](tickets/ENV01.md) | Preparar despacho y conciliar guía | Local | Sonnet | PAGO02, VENTA08, POS04 |
| [CNX04](tickets/CNX04.md) | Verificar entrega, atender incidencias y pedir reseña | Local | Luna | ENV01, CNX01 |
| [SEG01](tickets/SEG01.md) | Recuperar compra y recompra sin duplicar | Local | Luna | CNX01, CNX04 |
| [SEG02](tickets/SEG02.md) | Activar reposición y cumpleaños consentidos | Local | Luna | CNX01, CRM05 |
| [MKT14](tickets/MKT14.md) | Convivencia entre canales y grupo de control | Local | Sonnet | CNX01, SEG01, SEG02 |
| [CNX02](tickets/CNX02.md) | Completar ciclo y coste de campaña | Local | Luna | MKT14, APP05 |
| [MKT15](tickets/MKT15.md) | Calendario, disparadores y secuencias consentidas | Local | Luna | CNX02 |
| [MKT16](tickets/MKT16.md) | Ofertas, contexto de respuesta y plantillas simuladas | Local | Sonnet | CNX02, IA28 |
| [BI14](tickets/BI14.md) | Unificar eventos, ingresos y atribución sin duplicados | Local | Sonnet | PAGO01, CNX04, CRM04 |
| [BI15](tickets/BI15.md) | Ensayar Pixel, CAPI, GA4 e inversión | Local | Sonnet | BI14, MKT14 |
| [CNX05](tickets/CNX05.md) | Reportes de ventas, demoras y retención | Local | Luna | BI14, MKT15 |
| [BI16](tickets/BI16.md) | Medir satisfacción y ensayos de guion | Local | Luna | CNX05, BI15, IA29 |
| [DAT01](tickets/DAT01.md) | Retirar vínculos, exportar y borrar por finalidad | Local | Sonnet | BI16, SEC05, CRM04 |
| [SIM07](tickets/SIM07.md) | Simular ciclo de vida y comparar métricas | Local | Luna | SIM06, DAT01, TAL05, MKT16 |
| [VT10](tickets/VT10.md) | Ofrecer el alta voluntaria tras una primera compra | Local | Luna | VT04, VT09 |
| [VT11](tickets/VT11.md) | Canjear Bubble Points desde la conversación | Local | Luna | VT05, VT07, CRM05 |
| [VT13](tickets/VT13.md) | Competir por un único descuento y comprobar rollback | Local | Luna | VT07 |
| [VT14](tickets/VT14.md) | Cambiar destino y gestionar incidencias con trazabilidad | Local | Luna | VT05, ENV01, CNX04 |
| [VT15](tickets/VT15.md) | Detectar retrasos y confirmar recepción sin duplicar avisos | Local | Luna | CNX04, ENV01 |
| [VT16](tickets/VT16.md) | Despachar campañas y automatizaciones con control de contacto | Local | Luna | SEG01, SEG02, MKT15, MKT16 |
| [VT17](tickets/VT17.md) | Atribuir venta del chat a la campaña correcta | Local | Luna | VT16, BI14, BI15 |
| [VT18](tickets/VT18.md) | Ensayar la venta y posventa ante cortes de servicio | Local | Luna | VT06, VT08, VT09, VT13, OPS09, SIM06 |

## R4 · Validación y entornos (21)

| Ficha | Entrega | Entorno | Agente | Depende de |
|---|---|---|---|---|
| [QA11](tickets/QA11.md) | Validar el simulador de extremo a extremo | Local | Sonnet | SIM07, ACC01, CONTR01 |
| [QA12](tickets/QA12.md) | Demostrar conexión de cada capacidad desde el arranque real | Local | Sonnet | SIM07, OPS13, CONTR01, IA34, VT03, VT11, VT12, VT14, VT15, VT17, VT18, VT10 |
| [REV01](tickets/REV01.md) | Revisión independiente de cobros y concurrencia | Local | Sonnet | QA11, QA12 |
| [REV02](tickets/REV02.md) | Revisión independiente de privacidad y autonomía | Local | Sonnet | QA11, UX14, QA12 |
| [OPS11](tickets/OPS11.md) | Medir carga y recuperar el entorno local | Local | Sonnet | QA11, OPS09 |
| [FIN01](tickets/FIN01.md) | Cerrar el producto local con evidencia reproducible | Local | Sonnet | REV01, REV02, OPS11 |
| [STG01](tickets/STG01.md) | Preparar staging saneado y cerrado | Autorizado | Sonnet | FIN01 |
| [OPS08](tickets/OPS08.md) | Ensayar respaldo, apagado y restauración | Autorizado | Sonnet | STG01 |
| [QA09](tickets/QA09.md) | Medir capacidad en servidor equivalente | Autorizado | Sonnet | STG01, OPS11 |
| [QA10](tickets/QA10.md) | Prueba de aceptación por rol en staging | Autorizado | Luna | STG01, ACC01 |
| [CNX08](tickets/CNX08.md) | Conciliar plantillas de Meta en cuenta de ensayo | Autorizado | Sonnet | QA02, MKT16 |
| [CNX09](tickets/CNX09.md) | Conciliar inversión y conversiones de prueba | Autorizado | Sonnet | QA06, BI15 |
| [IA10](tickets/IA10.md) | Prueba de conectividad real de DeepSeek | Autorizado | Sonnet | IA04, IA05, IA09, IA26, STG01 |
| [IA22](tickets/IA22.md) | Reconocer un producto por foto | Autorizado | Sonnet | IA16, CAT02, IA31, STG01 |
| [IA24](tickets/IA24.md) | Prueba real de transcripción de voz | Autorizado | Sonnet | IA23, IA31, STG01 |
| [IA35](tickets/IA35.md) | Validar OCR con un proveedor autorizado en ensayo | Autorizado | Sonnet | IA33, IA34, STG01 |
| [QA02](tickets/QA02.md) | Ensayo de Meta con cuentas de prueba | Autorizado | Sonnet | QA01, CAN03, STG01 |
| [POS06](tickets/POS06.md) | Preparación, despacho y transportadora conectada en pruebas | Autorizado | Sonnet | POS04, POS05, ENV01, STG01 |
| [QA06](tickets/QA06.md) | Pagar en Wompi de pruebas y conciliar Meta | Autorizado | Sonnet | QA03, BI09, PAGO01, STG01, QA02 |
| [QA05](tickets/QA05.md) | Auditoría de paquete y publicación gradual | Autorizado | Sonnet | QA04, QA01, QA07, QA02, QA06, OPS08, QA09, QA10 |
| [VT19](tickets/VT19.md) | Validar facturación de invitada y correo del comercio | Autorizado | Luna | QA06, VT04, VT10 |

## R5 · Piloto y aceptación (9)

| Ficha | Entrega | Entorno | Agente | Depende de |
|---|---|---|---|---|
| [LAN01](tickets/LAN01.md) | Capacitar al equipo en Practicar | Autorizado | Haiku | QA05 |
| [LAN02](tickets/LAN02.md) | Supervisar borradores en piloto interno | Autorizado | Sonnet | LAN01, IA10 |
| [LAN03](tickets/LAN03.md) | Evaluar acceso Web limitado | Autorizado | Sonnet | LAN02, IA11 |
| [LAN04](tickets/LAN04.md) | Ampliar Web y atender WhatsApp supervisado | Autorizado | Sonnet | LAN03, QA02 |
| [LAN07](tickets/LAN07.md) | Habilitar Instagram de forma independiente | Autorizado | Sonnet | LAN04 |
| [LAN05](tickets/LAN05.md) | Activar seguimiento por finalidad y canal | Autorizado | Sonnet | LAN07, CNX08, POS06 |
| [LAN06](tickets/LAN06.md) | Medir primera campaña con control | Autorizado | Sonnet | LAN05, CNX09 |
| [FIN02](tickets/FIN02.md) | Cerrar alcance completo y aceptar operación | Autorizado | Sonnet | LAN06, IA22, IA24, QA05, IA35, VT19 |
| [IA11](tickets/IA11.md) | Corpus de objeciones y evaluación supervisada | Autorizado | Sonnet | IA09, CAT05, CAT06, IA10, LAN02 |

## H0 · Base histórica (62)

| Ficha | Entrega | Entorno | Agente | Depende de |
|---|---|---|---|---|
| [F01](tickets/F01.md) | Arranque inerte y límites de configuración | Histórico | — |  |
| [F02](tickets/F02.md) | Banco de pruebas aislado y reloj controlable | Histórico | — |  |
| [F03](tickets/F03.md) | Contratos mínimos del núcleo y mapa de dependencias | Histórico | — |  |
| [F07](tickets/F07.md) | Inventario de capacidades y módulos instalados | Histórico | — |  |
| [F08](tickets/F08.md) | Contrato de vistas y datos simulados del panel | Histórico | — |  |
| [DB01](tickets/DB01.md) | Migración reanudable del chat | Histórico | — | F01, F02 |
| [F04](tickets/F04.md) | Acceso por capacidad y equipo | Histórico | — | F03 |
| [F05](tickets/F05.md) | Cifrado, seudónimos y redacción | Histórico | — | F01, F02 |
| [F06](tickets/F06.md) | Distribución de prompts Markdown sin exposición | Histórico | — | F01 |
| [CAT01](tickets/CAT01.md) | Dinero, variante y oferta comercial | Histórico | — | F02 |
| [IA01](tickets/IA01.md) | Contrato estricto de intención y decisión | Histórico | — | F02 |
| [IN01](tickets/IN01.md) | Estado del hilo, mensajes y entrega | Histórico | — | F02 |
| [BI01](tickets/BI01.md) | Conciliar métricas existentes y contratos de medición | Histórico | — | F02 |
| [DB02](tickets/DB02.md) | Transacción y registro de entrada único | Histórico | — | DB01, F03, F05 |
| [CAT02](tickets/CAT02.md) | Lectura de catálogo y stock dual BSC | Histórico | — | CAT01 |
| [IA02](tickets/IA02.md) | Reglas locales de seguridad e intención | Histórico | — | IA01 |
| [IA03](tickets/IA03.md) | Minimización del contexto y salida protegida | Histórico | — | IA01, F05 |
| [IA06](tickets/IA06.md) | Mensajes aprobados y límites de tema | Histórico | — | IA01, F06 |
| [META02](tickets/META02.md) | Contrato de canal y transporte de prueba | Histórico | — | F03, IN01 |
| [UI01](tickets/UI01.md) | Base visual BSC y navegación del administrador | Histórico | — | F08, F01, F04 |
| [TAL01](tickets/TAL01.md) | Consultar horario y cotizar grupo | Histórico | — | CAT01 |
| [BI02](tickets/BI02.md) | Seis tablas de analítica y retención | Histórico | — | BI01, DB01 |
| [DB03](tickets/DB03.md) | Cola duradera y reservas de trabajo | Histórico | — | DB02 |
| [HTTP01](tickets/HTTP01.md) | Frontera REST segura y repetición de comandos | Histórico | — | F04, DB02 |
| [CAT03](tickets/CAT03.md) | Precio, disponibilidad y aclaración | Histórico | — | CAT02, IA06 |
| [CAT04](tickets/CAT04.md) | Políticas comerciales, envío y devoluciones | Histórico | — | IA06 |
| [DB04](tickets/DB04.md) | Historial y cambios incrementales | Histórico | — | DB02, IN01 |
| [IA04](tickets/IA04.md) | Cliente PHP de DeepSeek y simulador HTTP | Histórico | — | IA01, IA03 |
| [META03](tickets/META03.md) | Adaptador de WhatsApp | Histórico | — | META02 |
| [META04](tickets/META04.md) | Adaptador de Instagram | Histórico | — | META02 |
| [META06](tickets/META06.md) | Política de salida y vencimiento del canal | Histórico | — | META02 |
| [BI06](tickets/BI06.md) | Inversión publicitaria por CSV | Histórico | — | BI02 |
| [CAT05](tickets/CAT05.md) | Venta consultiva y manejo de objeciones | Histórico | — | CAT03, IA02 |
| [CAT06](tickets/CAT06.md) | Recomendación y combo dentro del presupuesto | Histórico | — | CAT03, IA03 |
| [IA05](tickets/IA05.md) | Límites por conversación y presupuesto | Histórico | — | IA04, DB02 |
| [IA07](tickets/IA07.md) | Configuración versionada y simulación sin efectos | Histórico | — | IA04, IA06, HTTP01, DB02 |
| [IN02](tickets/IN02.md) | Toma, traspaso, asignación y cierre | Histórico | — | DB04, F04, DB03 |
| [IN03](tickets/IN03.md) | Listas, historial, agentes y lecturas | Histórico | — | DB04, F04 |
| [META01](tickets/META01.md) | Verificación de webhooks y reto literal | Histórico | — | HTTP01 |
| [OUT01](tickets/OUT01.md) | Permisos, retiro y supresión por finalidad | Histórico | — | HTTP01, DB04 |
| [UI02](tickets/UI02.md) | Cliente REST, estado y sincronización | Histórico | — | HTTP01 |
| [SALE01](tickets/SALE01.md) | Carrito asociado y consultas de venta | Histórico | — | CAT02, DB04, HTTP01 |
| [BI07](tickets/BI07.md) | Lector de Ads Insights con paginación | Histórico | — | BI06, F05 |
| [IN04](tickets/IN04.md) | Respuesta de asesora y nota privada | Histórico | — | IN02 |
| [META05](tickets/META05.md) | Ingreso confirmado y procesamiento ordenado | Histórico | — | META01, META03, META04, DB03, DB04, IN02, OUT01 |
| [OPS02](tickets/OPS02.md) | Exportación, borrado y política de conservación | Histórico | — | OUT01, F05, DB04 |
| [OUT02](tickets/OUT02.md) | Motor de contacto y agenda cancelable | Histórico | — | OUT01, META06, DB03 |
| [UI07](tickets/UI07.md) | Editar y comparar instrucciones del bot | Histórico | — | UI01, UI02, IA07 |
| [SALE06](tickets/SALE06.md) | Identidad comprobada y perfil opcional | Histórico | — | SALE01, HTTP01 |
| [HTTP02](tickets/HTTP02.md) | Controladores REST de la bandeja | Histórico | — | HTTP01, IN03, IN04 |
| [META07](tickets/META07.md) | Entregar con protección de generación | Histórico | — | META05, META06, IN04 |
| [CRM01](tickets/CRM01.md) | Ficha de cliente verificado y rutina voluntaria | Histórico | — | SALE06, CAT06 |
| [CRM02](tickets/CRM02.md) | Bubble Points y encargos del showroom | Histórico | — | SALE06 |
| [OUT05](tickets/OUT05.md) | Aviso de reposición por variante | Histórico | — | OUT02, CAT02 |
| [OUT08](tickets/OUT08.md) | Panel de seguimiento y motivos de bloqueo | Histórico | — | OUT02, UI02, UI01 |
| [BI03](tickets/BI03.md) | Interacciones, comentarios y tiempos de atención | Histórico | — | BI02, META05, IN04 |
| [IA08](tickets/IA08.md) | Coordinador de turno supervisado | Histórico | — | IA02, IA05, IA06, META07, IN02 |
| [OPS01](tickets/OPS01.md) | Observabilidad, pausa, reintento y recuperación | Histórico | — | DB03, META07, HTTP01 |
| [UI03](tickets/UI03.md) | Cola de conversaciones y filtros | Histórico | — | UI01, UI02, HTTP02 |
| [UI04](tickets/UI04.md) | Historial y continuidad de lectura | Histórico | — | UI01, UI02, HTTP02 |
| [SALE02](tickets/SALE02.md) | Enlace temporal y envío confirmado | Histórico | — | SALE01, META07 |
| [CRM03](tickets/CRM03.md) | Regalos, fidelización y recomendaciones compartibles | Histórico | — | CRM01, OUT02 |

## H1 · Base histórica (14)

| Ficha | Entrega | Entorno | Agente | Depende de |
|---|---|---|---|---|
| [IA09](tickets/IA09.md) | Evaluación de ventas y seguridad en español | Histórico | — | IA08 |
| [UI05](tickets/UI05.md) | Tomar chat, responder y guardar notas | Histórico | — | UI03, UI04 |
| [UI06](tickets/UI06.md) | Recorrido móvil y tableta | Histórico | — | UI05 |
| [OPS03](tickets/OPS03.md) | Conectar el módulo supervisado y sus hooks | Histórico | — | F07, IA09, IA08, IA07, CAT04, CAT05, CAT06, OUT02, UI07, UI06, OPS01, OPS02 |
| [QA01](tickets/QA01.md) | Regresión visual y accesibilidad de bandeja | Histórico | — | OPS03 |
| [F09](tickets/F09.md) | Puntos de extensión por descriptor | Histórico | — | HTTP01, UI01, DB01 |
| [ADM01](tickets/ADM01.md) | Centro de control y navegación del módulo | Histórico | — | UI01, UI02, OPS01, IA05, F09 |
| [ADM11](tickets/ADM11.md) | Equipo, horarios y asignación | Histórico | — | IN02, F04, ADM01 |
| [ADM12](tickets/ADM12.md) | Avisos al equipo y resumen diario | Histórico | — | OPS01, IN02, ADM01 |
| [CX05](tickets/CX05.md) | Resumen y sugerencia editable | Histórico | — | UI05, IA08 |
| [CX06](tickets/CX06.md) | Productividad de la bandeja | Histórico | — | UI05, F09 |
| [CX07](tickets/CX07.md) | Ventana de 24 horas visible | Histórico | — | UI05, META06 |
| [OPS07](tickets/OPS07.md) | Conectar el Centro de control, el equipo, los avisos y las herramientas de bandeja | Histórico | — | OPS03, ADM01, ADM11, ADM12, CX06 |
| [UI08](tickets/UI08.md) | Sesión, reintento y navegación de la bandeja | Histórico | — | QA01, UI06, OPS03 |

## H2 · Base histórica (8)

| Ficha | Entrega | Entorno | Agente | Depende de |
|---|---|---|---|---|
| [WEB01](tickets/WEB01.md) | Adaptador del canal web y sesión firmada | Histórico | — | META02, HTTP01, DB02, F05, F09 |
| [WEB02](tickets/WEB02.md) | Widget de chat en la tienda | Histórico | — | WEB01, UI02 |
| [WEB03](tickets/WEB03.md) | Contexto de página, carrito y sesión | Histórico | — | WEB02, SALE01, CAT02 |
| [WEB04](tickets/WEB04.md) | Fuera de horario y continuidad a WhatsApp | Histórico | — | WEB02, OUT01 |
| [CX01](tickets/CX01.md) | Tarjetas de producto y respuestas rápidas | Histórico | — | META02, CAT03, WEB02 |
| [CX02](tickets/CX02.md) | Salida a asesora siempre disponible | Histórico | — | IA08, WEB02 |
| [CX03](tickets/CX03.md) | Proactividad con señal en la web | Histórico | — | WEB03 |
| [WEB05](tickets/WEB05.md) | Conectar el canal web al núcleo | Histórico | — | WEB01, WEB02, OPS07 |

## H3 · Base histórica (20)

| Ficha | Entrega | Entorno | Agente | Depende de |
|---|---|---|---|---|
| [IA12](tickets/IA12.md) | Memoria del hilo y estado de la venta | Histórico | — | IA08, IA03, DB04 |
| [IA13](tickets/IA13.md) | Base de conocimiento con fuente | Histórico | — | IA06, HTTP01, DB02, F09 |
| [IA14](tickets/IA14.md) | Respuesta redactada con herramientas de lectura | Histórico | — | IA12, IA13, CAT03, CAT04, IA05 |
| [IA15](tickets/IA15.md) | Niveles de autonomía por intención | Histórico | — | IA08, IA07, IN04 |
| [IA16](tickets/IA16.md) | Mensajes que no son texto | Histórico | — | IA08, META05 |
| [IA17](tickets/IA17.md) | Asesoría de rutina guiada | Histórico | — | IA12, CAT06 |
| [IA18](tickets/IA18.md) | Perfil de piel persistente | Histórico | — | CRM01, IA12, OUT01 |
| [IA20](tickets/IA20.md) | Compatibilidad y orden de uso | Histórico | — | IA13, CAT02 |
| [IA21](tickets/IA21.md) | Puerta de publicación con corpus | Histórico | — | IA09, IA07 |
| [ADM02](tickets/ADM02.md) | Autonomía por intención y canal | Histórico | — | IA15, ADM01 |
| [ADM03](tickets/ADM03.md) | Conocimiento y preguntas sin respuesta | Histórico | — | IA13, ADM01 |
| [ADM04](tickets/ADM04.md) | Ficha de producto para el bot | Histórico | — | CAT02, IA13 |
| [ADM05](tickets/ADM05.md) | Personalidad, horario y vista previa por canal | Histórico | — | UI07, ADM01 |
| [ADM06](tickets/ADM06.md) | Campo de pruebas con explicación | Histórico | — | IA14, IA21, ADM01 |
| [NEG01](tickets/NEG01.md) | Sustituto para producto agotado | Histórico | — | CAT03, ADM04 |
| [NEG02](tickets/NEG02.md) | Completar rutina y umbral de envío gratis | Histórico | — | CAT06, SALE01, IA17 |
| [IA23](tickets/IA23.md) | Transcripción de notas de voz | Histórico | — | IA16, IA05, IA12, META05, OPS02 |
| [ADM18](tickets/ADM18.md) | Guías de venta por tipo de pregunta | Histórico | — | ADM05, IA14, IA15, UI07 |
| [IA25](tickets/IA25.md) | Conectar el asistente: voz, redacción y estilo | Histórico | — | WEB05, IA14, IA17, IA23, ADM05, ADM18 |
| [ADM19](tickets/ADM19.md) | Conectar las pantallas del asistente y la privacidad del perfil | Histórico | — | IA25, IA13, ADM02, ADM03, IA18 |

## H4 · Base histórica (11)

| Ficha | Entrega | Entorno | Agente | Depende de |
|---|---|---|---|---|
| [IA19](tickets/IA19.md) | Modo sombra | Histórico | — | IA14, IA15 |
| [ADM14](tickets/ADM14.md) | Activación guiada de canales | Histórico | — | META01, OPS01, ADM01 |
| [CX04](tickets/CX04.md) | Continuidad entre canales | Histórico | — | WEB04, SALE06, META05 |
| [MKT03](tickets/MKT03.md) | Origen del chat por anuncio | Histórico | — | META05, BI03 |
| [ADM20](tickets/ADM20.md) | Claves de proveedores desde wp-admin | Histórico | — | IA25, ADM14, ADM19 |
| [ADM21](tickets/ADM21.md) | Sección única «Chat BSC» en BSC Admin | Histórico | — | ADM01, F09, ADM20 |
| [APP01](tickets/APP01.md) | Base de la aplicación de Chat BSC en wp-admin | Histórico | — | ADM21 |
| [APP02](tickets/APP02.md) | Conversaciones en la aplicación | Histórico | — | APP01 |
| [APP03](tickets/APP03.md) | Asistente en la aplicación | Histórico | — | APP01 |
| [APP04](tickets/APP04.md) | Ajustes y Equipo en la aplicación | Histórico | — | APP01 |
| [APP05](tickets/APP05.md) | Automatizaciones en la aplicación y retiro de vistas PHP | Histórico | — | APP02, APP03, APP04 |

## H5 · Base histórica (20)

| Ficha | Entrega | Entorno | Agente | Depende de |
|---|---|---|---|---|
| [SALE03](tickets/SALE03.md) | Canje seguro en el navegador de la tienda | Histórico | — | SALE02 |
| [SALE04](tickets/SALE04.md) | Vincular checkout y pedido con reservas existentes | Histórico | — | SALE03 |
| [SALE05](tickets/SALE05.md) | Confirmación única del pago Wompi | Histórico | — | SALE04, DB03 |
| [SALE07](tickets/SALE07.md) | Panel de compra, cotización y confirmación | Histórico | — | UI06, SALE02, SALE06 |
| [SALE08](tickets/SALE08.md) | Cierre conversacional con aprobación explícita | Histórico | — | SALE05, CAT05, CAT06, IA08 |
| [OUT03](tickets/OUT03.md) | Evitar duplicar contacto con correo | Histórico | — | OUT02, SALE05 |
| [POS01](tickets/POS01.md) | Guía y avisos de despacho | Histórico | — | SALE05 |
| [OUT04](tickets/OUT04.md) | Recuperar cotización, carrito o intento fallido | Histórico | — | OUT03 |
| [POS02](tickets/POS02.md) | Confirmar recepción y resolver novedades | Histórico | — | POS01, IN02 |
| [ADM10](tickets/ADM10.md) | Vínculo entre Pedidos BSC y el chat | Histórico | — | SALE04, IN04 |
| [NEG03](tickets/NEG03.md) | Autoservicio del pedido | Histórico | — | SALE06, SALE05, POS01, IA14 |
| [NEG04](tickets/NEG04.md) | Confirmación de contraentrega | Histórico | — | SALE04, OUT02, META06 |
| [NEG05](tickets/NEG05.md) | Bubble Points en el chat | Histórico | — | CRM02, SALE06, IA14 |
| [NEG06](tickets/NEG06.md) | Encargos estructurados | Histórico | — | CRM02, IA12 |
| [CON01](tickets/CON01.md) | Catálogo de textos completo y regenerado | Histórico | — | SALE08, NEG03, POS02 |
| [CON02](tickets/CON02.md) | Asistente simulado y herramientas conectadas | Histórico | — | CON01 |
| [CON03](tickets/CON03.md) | Venta conectada: carrito, aprobación, enlace y pedido | Histórico | — | CON02 |
| [APP06](tickets/APP06.md) | Bolsa y enlace de pago en Conversaciones | Histórico | — | APP02, CON03 |
| [CON04](tickets/CON04.md) | Pago, guía, entrega y pedido conectados | Histórico | — | CON03 |
| [MVP01](tickets/MVP01.md) | Cierre del MVP simulado en local | Histórico | — | CON04, APP06 |

## H6 · Base histórica (31)

| Ficha | Entrega | Entorno | Agente | Depende de |
|---|---|---|---|---|
| [OPS06](tickets/OPS06.md) | Acciones y pantallas adicionales con contrato explícito | Histórico | — | IA07, UI06, SALE06, TAL01, OUT02 |
| [TAL02](tickets/TAL02.md) | Reserva por carrito y confirmación del taller | Histórico | — | TAL01, SALE05 |
| [OUT06](tickets/OUT06.md) | Cumpleaños y cupón anual | Histórico | — | OUT03, SALE06 |
| [OUT07](tickets/OUT07.md) | Recompra parcial y reactivación | Histórico | — | OUT03, SALE06, CAT02 |
| [POS04](tickets/POS04.md) | Contrato de transportadora y piloto sin despachos | Histórico | — | POS01 |
| [TAL03](tickets/TAL03.md) | Lista de espera y recordatorio de asistencia | Histórico | — | TAL02, OUT02 |
| [TAL04](tickets/TAL04.md) | Asistencia por QR y kit de la sesión | Histórico | — | TAL02, SALE08 |
| [POS03](tickets/POS03.md) | Guía de uso y reseña voluntaria | Histórico | — | POS02, OUT02 |
| [POS05](tickets/POS05.md) | Unificar estado de entrega visible | Histórico | — | POS02 |
| [OPS04](tickets/OPS04.md) | Integrar compra, posventa, talleres y fidelización | Histórico | — | OPS06, OPS03, SALE07, SALE08, POS03, POS04, POS05, TAL03, TAL04, OUT04, OUT05, OUT06, OUT07, OUT08, CRM02, CRM03 |
| [QA03](tickets/QA03.md) | Compra y taller de extremo a extremo | Histórico | — | OPS04 |
| [ADM07](tickets/ADM07.md) | Campañas: lista y ciclo de vida | Histórico | — | MKT01, ADM01 |
| [ADM08](tickets/ADM08.md) | Automatizaciones con interruptor y embudo | Histórico | — | OUT08, MKT07, ADM01 |
| [ADM09](tickets/ADM09.md) | Pestaña de chat en Clientes BSC | Histórico | — | CRM01, IA18, IN03 |
| [ADM15](tickets/ADM15.md) | Calendario de campañas | Histórico | — | ADM07, MKT06 |
| [ADM16](tickets/ADM16.md) | Constructor de campañas | Histórico | — | ADM07, MKT10, MKT12 |
| [ADM17](tickets/ADM17.md) | Resultados de campaña | Histórico | — | ADM07, MKT10 |
| [MKT01](tickets/MKT01.md) | Segmentos y campaña programable | Histórico | — | OUT02, OUT03, SALE06, F09 |
| [MKT02](tickets/MKT02.md) | Recompra por duración del producto | Histórico | — | OUT07, ADM04 |
| [MKT04](tickets/MKT04.md) | Reseña y referida tras la entrega | Histórico | — | POS03, CRM03 |
| [MKT05](tickets/MKT05.md) | Aviso a quien preguntó por un producto | Histórico | — | OUT05, MKT01 |
| [MKT06](tickets/MKT06.md) | Calendario comercial y campañas de temporada | Histórico | — | MKT01 |
| [MKT07](tickets/MKT07.md) | Disparadores por comportamiento | Histórico | — | MKT01, OUT04, SALE05 |
| [MKT08](tickets/MKT08.md) | Secuencias de dos pasos | Histórico | — | MKT07 |
| [MKT09](tickets/MKT09.md) | Redacción asistida y plantillas de Meta | Histórico | — | MKT01, IA14, META06 |
| [MKT10](tickets/MKT10.md) | Convivencia, topes y grupo de control | Histórico | — | MKT01 |
| [MKT11](tickets/MKT11.md) | Respaldo por correo | Histórico | — | MKT10, OUT03 |
| [MKT12](tickets/MKT12.md) | Oferta de campaña | Histórico | — | MKT01, SALE05 |
| [MKT13](tickets/MKT13.md) | Respuesta con contexto de campaña | Histórico | — | MKT10, IA12 |
| [NEG07](tickets/NEG07.md) | Modo regalo | Histórico | — | CRM03, IA17 |
| [NEG08](tickets/NEG08.md) | Cupón de recuperación por regla | Histórico | — | MKT12, OUT04 |

## H7 · Base histórica (14)

| Ficha | Entrega | Entorno | Agente | Depende de |
|---|---|---|---|---|
| [BI05](tickets/BI05.md) | Origen de compra por anuncio, sesión y episodio | Histórico | — | BI03, SALE04, OUT01 |
| [BI04](tickets/BI04.md) | Libro de cobros, devoluciones y líneas | Histórico | — | BI02, SALE05 |
| [BI08](tickets/BI08.md) | Atribución y retorno verificable | Histórico | — | BI04, BI05, BI06 |
| [BI09](tickets/BI09.md) | Validar compra única Pixel, servidor y GA4 | Histórico | — | BI04, OUT01 |
| [BI10](tickets/BI10.md) | Consultas de reportes y exportación agregada | Histórico | — | BI08, HTTP01 |
| [BI11](tickets/BI11.md) | Panel de campañas y experiencia de atención | Histórico | — | BI10, UI02, UI01 |
| [BI12](tickets/BI12.md) | Recompra, cohortes, objeciones y pruebas de guion | Histórico | — | BI10, CRM01, IA07 |
| [BI13](tickets/BI13.md) | Preguntas sobre datos y resumen operativo | Histórico | — | BI10, IA05 |
| [OPS05](tickets/OPS05.md) | Conectar medición y retiro de vínculos | Histórico | — | OPS04, BI07, BI09, BI11, BI12, BI13 |
| [QA04](tickets/QA04.md) | Ensayo de carga y restauración | Histórico | — | OPS05, QA03 |
| [QA07](tickets/QA07.md) | Control de permisos y aislamiento de datos | Histórico | — | OPS05 |
| [ADM13](tickets/ADM13.md) | Auditoría y privacidad desde la interfaz | Histórico | — | OPS02, ADM01 |
| [CX08](tickets/CX08.md) | Calificación al cerrar | Histórico | — | IN02, META07 |
| [NEG09](tickets/NEG09.md) | Demanda perdida y objeciones | Histórico | — | BI10, IA13 |

## H8 · Base histórica (1)

| Ficha | Entrega | Entorno | Agente | Depende de |
|---|---|---|---|---|
| [NEG10](tickets/NEG10.md) | Showroom: existencia y apartado | Histórico | — | CAT02, SALE06, CRM02 |
