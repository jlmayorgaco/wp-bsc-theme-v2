# Chat BSC · Plan de producto y operación

[Venta integral P0–P4](VENTA-INTEGRAL.md) · [Pruebas y pendientes de WhatsApp](../evidencia/aceptacion/VENTA-INTEGRAL.md)

[Índice completo](INDICE.md) · [Reparto por agentes](AGENTES.md) · [Probar el recorrido](simulador.html) · [Auditoría por rol](PRUEBAS-ADVERSARIALES.md)

**Meta de aceptación** · Una clienta puede pasar de una duda a un pedido verificado, pedir atención humana, reservar un taller o resolver una entrega. El equipo puede intervenir, saber qué se hizo, detener el flujo y medir el resultado. La venta se mantiene operativa si la IA o Meta fallan.

## 1. Punto de partida comprobado

La base conserva 181 cierres H de desarrollo. La [revisión de la auditoría de Claude](ENTREGA.md) añade alcance de instalación, mensajes ordenados, reconexión, demo, OCR y límites de uso. Consultar `node docs/chat-bsc/plan/tablero.cjs resumen` para las cifras actuales. La [guía de continuidad](../CLAUDE.md) es el punto de partida.

La aplicación React ya ocupa el área de contenido de WordPress. La [auditoría técnica](../evidencia/REVISION-BANDEJA-VENTA.md) documenta diferencias entre clases existentes y conexiones de producción. Siguen pendientes, entre otras, la salida real de Meta, la inyección de DeepSeek, las cotizaciones completas, la automatización y la conciliación externa. Una pantalla verde con REST simulado acredita únicamente esa interacción.

## 2. Decisiones de arquitectura

- **WP Admin** conserva menú lateral, barra superior, roles, navegación nativa y avisos. Una entrada BSC → Chat BSC. [Diseño vigente](INTERFAZ.md). El widget público es otra superficie y nunca hereda permisos de administración.
- **Dominio** contiene dinero, estados, identidad, reglas de consentimiento, ventanas y transiciones. **Aplicación** coordina un proceso PHP por intención o comando, con entradas tipadas, puertos, reloj y resultados comprobables. **Infraestructura** conecta WooCommerce, Wompi, talleres, Meta, correo, DeepSeek, almacenamiento y colas. En `Module.php` se eligen adaptadores por entorno. Evitar seguir acumulando reglas dentro de su cableado.
- **HTTP y hooks** verifican ámbito, versión y procedencia antes de producir efectos. Persistir y deduplicar antes de acusar recibo. Revalidar al entregar. Los contratos nuevos se documentan con permiso, cuerpo, respuesta, errores y pruebas en CONTR01. Las 39 operaciones OpenAPI base son un subconjunto de las rutas.
- **IA** propone. PHP decide qué herramienta se permite y valida stock, precio, variante, tope, pago y contacto. Un prompt Markdown puede ajustar estilo, preguntas o explicaciones. No amplía permisos ni sustituye hechos de la tienda. La primera integración prevista es DeepSeek por API PHP con límites de coste. No se presupone acceso o crédito.
- **Operación** usa Action Scheduler y cron medido, sin proceso Node permanente. Los 30 chats diarios son una hipótesis de carga. Medir ráfagas y sondeos antes de invertir en infraestructura adicional.

## 3. Qué cambia del plan anterior

| Propuesta anterior | Resolución vigente |
|---|---|
| Fase A y UX10a/b | R0 separa la vuelta a Conversaciones, búsqueda UX12, borradores MSG01 y foco UX02. UX01, UX02, PERF01, PERF02 y BLD01 verifican 336b1b9, 922ed33, 85139b1 y 2acb60f contra el rediseño. Evitar repetir los cambios ya integrados. |
| SEC01a/b, PERF02a, A11Y01 | SEC01, SEC03–05, PERF03–04 y ACC01. El lector autorizado del hilo no recibe por ello permisos de venta. |
| Fases B y C, OPS07 repetido | OPS07 conserva el cierre histórico. OPS09–11 cubren salud, equipo y carga. CNX01–09 tienen ficha, rutas, pruebas y dependencias. Se separan ciclo de campaña, plantillas y medición. |
| Fases D y E | Las reglas comerciales quedan pendientes hasta confirmación. Se puede programar con datos sintéticos y salidas inhibidas. Pruebas externas separadas por cuenta y finalidad. |
| Fases F y G | R4 exige revisión independiente, paquete, carga, restauración y usuarios. R5 separa Web, WhatsApp, Instagram, automatizaciones y campañas. |
| Ideas posteriores | Copiloto IA29, rutina IA30, búsqueda UX13, ficha CRM04, tarjetas CX09, SLA OPS10, encuesta y experimentos BI16, instalación UX14. PERF02 evalúa otro transporte solo si las mediciones lo justifican. |

## 4. Definición de listo por capacidad

Probar desde la superficie de entrada hasta el efecto observable, incluyendo denegación de permiso, repetición, respuesta tardía, pérdida de conexión y retorno a un estado seguro. Cada PR o lote debe indicar datos sintéticos, versión, comandos, evidencia por criterio y reversión. Una capacidad sin ensamblar queda pendiente aunque sus clases pasen pruebas. [Reglas de calidad](CALIDAD.md).

## 5. Indicadores y límites de salida

Son umbrales de aceptación propuestos. Medir contra la misma tienda con chat apagado, en 30 aperturas calientes y con 1, 2 y 5 asesoras. Informar volumen, hardware y dispersión. Acuse p95 < 1 s, hilo utilizable en caliente p95 ≤ 1 s, novedades visibles p95 ≤ 5 s, hasta 12 GET por minuto por sesión ociosa visible y cero al ocultar sin otro consumidor. Sin consulta de pedidos con Venta cerrada. Checkout no se degrada más de 10 %. Medir memoria, SQL, cola, cron fallido, gasto por pedido y recuperación ante caída.

Cinco personas deben completar buscar, tomar, responder, anotar y revisar bolsa sin ayuda. Cero notas públicas, datos cruzados, ventas por negación, contactos tras baja o cobros duplicados. Las pruebas con agentes permiten preparar este ensayo humano y no lo sustituyen.

## 6. Decisiones que debe registrar BSC

Los siguientes valores son ejemplos de ensayo. El responsable registra regla, alcance, versión y fecha. Con dato ausente se inhibe la acción dependiente y se admite revisión humana.

| Área | Decisión pendiente | Comportamiento hasta aprobar |
|---|---|---|
| Operación | Equipos, turnos, festivos, escala y primera respuesta | Mantener pendientes visibles, sin prometer un plazo |
| Envío | Tarifas, umbral gratuito, tiempos, anticipo, contraentrega y fallo de entrega | Woo calcula datos y total antes de cobrar. Revisión para excepciones |
| Carrito | Espera de abandono, cupón, máximo, caducidad y tope semanal | Simular 60 min sin contacto real |
| Reposición | Cuándo marcar el aviso, tratamiento de incertidumbre | Esperar acuse y conciliar antes de reintentar |
| Precios | Vigencia, gracia, sustitutos, descuentos acumulables y autorizadores | Recotizar y solicitar conformidad si cambia |
| Cumpleaños y fidelización | 29 de febrero, cupón anual, referidos, vencimiento de puntos, aniversario y fechas especiales | Usar fixtures, sin duplicar premios del tema |
| Canales | Número, cuenta IG, finalidades, plantillas, fallback a correo y frecuencia | Sin autorización específica no enviar ni cambiar de canal |
| Talleres | Pago tardío, doble cobro para una plaza y devoluciones | Bloquear segunda reserva y conciliar con asesora |
| Perfil y medición | Identidad, retención, grupo mínimo, base de uso de datos y atribución Pixel/CAPI/GA4 | Datos mínimos y agregados sintéticos. Probar grupos de cinco |
| Asistente | Fuente autorizada de guiones, temas restringidos, proveedor, presupuesto, evaluación y publicación por intención | Solo ensayo y borradores. Escalar dudas y riesgos sin diagnosticar |

## 7. Alcance de la simulación

[Probar una historia local](simulador.html) permite revisar decisiones y excepciones sin credenciales. Es un prototipo documental. El [contrato de Datos demo](SIMULACION.md) exige casos PHP reales sobre datos segregados, captura de efectos, reloj, cambio de rol y reinicio. [La demo actual de la tienda](../PROBAR-LOCAL.md) tiene límites distintos y puede escribir en la base configurada.

## 8. Evidencia y revisión

[Pruebas adversariales](PRUEBAS-ADVERSARIALES.md) identifica estado observado, ficha que lo corrige y prueba de salida. Revisar primero P0. Un fallo de identidad, cobro, consentimiento o pausa bloquea la capacidad aunque haya métricas favorables. Registrar las verificaciones en la ruta de evidencia de cada ficha. Un informe histórico no cierra su sucesora.

## 9. Ensayos externos y piloto

Abrir accesos y validar disponibilidad en paralelo cuando el titular lo autorice. Mantener los adaptadores en falso hasta tener identidad del entorno, cuenta de ensayo, presupuesto, sumidero y alcance. IA10 no es requisito para probar Meta. QA05 prepara el paquete y LAN02 produce la base de evaluación para IA11. IA11 precede al piloto Web. No hay dependencia circular entre corpus y acceso al piloto interno.

## 10. Reversión y cierre

Ante incidente congelar solo el alcance afectado, preservar la tienda, marcar entregas inciertas para conciliación y recuperar el último modo supervisado seguro. Retirar llaves y revocar las autorizaciones según el ensayo. Nunca volver a enviar una cola entera a ciegas. Una capacidad pendiente de validación externa impide declarar FIN02 aunque FIN01 esté aprobado.

## 11. Orden de ejecución recalibrado

Los cortes ordenan la prioridad. Las tareas independientes se pueden preparar en paralelo si el tablero las ofrece. Para entregar la demo con permisos correctos, usar `next --objetivo=SIM05` y consultar la evidencia de SIM01 a SIM04 antes de ampliar la práctica. En paralelo avanzar controles de hilo, envío y pausa. BOL01, BAJA01 y VENTA01 siguen siendo bloqueos de salida. Cada ficha tiene entradas explícitas en el [índice](INDICE.md).

### R0 · Atender bien antes de abrir canales

Aislamiento, consentimiento y pausa primero. Luego cargar y responder con permisos y ventanas vigentes, recuperar borradores, buscar en todos los hilos autorizados y corregir saturación, foco y tiempo de respuesta.

[SEC01](tickets/SEC01.md) · [BOL01](tickets/BOL01.md) · [VENTA01](tickets/VENTA01.md) · [BAJA01](tickets/BAJA01.md) · [SUP01](tickets/SUP01.md) · [MSG01](tickets/MSG01.md) · [CNX07](tickets/CNX07.md) · [MSG02](tickets/MSG02.md) · [SEC03](tickets/SEC03.md) · [SEC04](tickets/SEC04.md) · [SUP02](tickets/SUP02.md) · [DB05](tickets/DB05.md) · [OPS12](tickets/OPS12.md) · [PERF03](tickets/PERF03.md) · [UX12](tickets/UX12.md) · [PERF04](tickets/PERF04.md) · [UX01](tickets/UX01.md) · [UX02](tickets/UX02.md) · [BLD01](tickets/BLD01.md) · [PERF01](tickets/PERF01.md) · [PERF02](tickets/PERF02.md) · [UX03](tickets/UX03.md) · [UX04](tickets/UX04.md) · [UX05](tickets/UX05.md) · [UX06](tickets/UX06.md) · [UX07](tickets/UX07.md) · [UX08](tickets/UX08.md) · [UX09](tickets/UX09.md) · [UX10](tickets/UX10.md) · [UX11](tickets/UX11.md) · [QA08](tickets/QA08.md)

### R1 · Vender y practicar

Construir una selección verificable, revisar el total, enlazar checkout, verificar identidad y completar envío o cuenta de forma segura. Probar pagos y recuperación sin tocar Wompi. El pedido ya pagado no se recalcula silenciosamente al pedir datos de entrega.

[SIM01](tickets/SIM01.md) · [SIM08](tickets/SIM08.md) · [SIM02](tickets/SIM02.md) · [SIM09](tickets/SIM09.md) · [SIM03](tickets/SIM03.md) · [SIM04](tickets/SIM04.md) · [VENTA02](tickets/VENTA02.md) · [VENTA03](tickets/VENTA03.md) · [VENTA04](tickets/VENTA04.md) · [VENTA05](tickets/VENTA05.md) · [VENTA06](tickets/VENTA06.md) · [VENTA07](tickets/VENTA07.md) · [VENTA08](tickets/VENTA08.md) · [PAGO01](tickets/PAGO01.md) · [PAGO02](tickets/PAGO02.md) · [SIM05](tickets/SIM05.md) · [CONTR01](tickets/CONTR01.md) · [SEC02](tickets/SEC02.md) · [SEC05](tickets/SEC05.md) · [IA32](tickets/IA32.md) · [ACC01](tickets/ACC01.md)

### R2 · Canales y asistencia

Aplicar el [contrato por canal](CANALES.md) y el [control del asistente](ASISTENTE.md). Separar transporte, copiloto y publicación. Permitir toma humana aunque falle el modelo, ensayar fotos y notas de voz con permiso y medir capacidad operativa de cada canal.

[CAN01](tickets/CAN01.md) · [CAN02](tickets/CAN02.md) · [CAN03](tickets/CAN03.md) · [CAN04](tickets/CAN04.md) · [CAN05](tickets/CAN05.md) · [CAN06](tickets/CAN06.md) · [IA26](tickets/IA26.md) · [IA27](tickets/IA27.md) · [IA28](tickets/IA28.md) · [IA29](tickets/IA29.md) · [IA30](tickets/IA30.md) · [IA31](tickets/IA31.md) · [IA33](tickets/IA33.md) · [IA34](tickets/IA34.md) · [CX09](tickets/CX09.md) · [SIM06](tickets/SIM06.md) · [OPS09](tickets/OPS09.md) · [OPS13](tickets/OPS13.md) · [OPS10](tickets/OPS10.md) · [CNX06](tickets/CNX06.md) · [UX13](tickets/UX13.md) · [UX14](tickets/UX14.md)

[VT01](tickets/VT01.md) · [VT02](tickets/VT02.md) · [VT03](tickets/VT03.md) · [VT04](tickets/VT04.md) · [VT05](tickets/VT05.md) · [VT06](tickets/VT06.md) · [VT07](tickets/VT07.md) · [VT08](tickets/VT08.md) · [VT09](tickets/VT09.md) · [VT12](tickets/VT12.md)

### R3 · Operación y fidelización

Talleres, despacho, recepción, posventa, puntos, cumpleaños, remarketing, cohortes y atribución con control. Verificar el recorrido de un mes con reloj acelerado y la supresión al retirar permisos.

[CNX01](tickets/CNX01.md) · [CRM04](tickets/CRM04.md) · [CRM05](tickets/CRM05.md) · [CNX03](tickets/CNX03.md) · [TAL05](tickets/TAL05.md) · [ENV01](tickets/ENV01.md) · [CNX04](tickets/CNX04.md) · [SEG01](tickets/SEG01.md) · [SEG02](tickets/SEG02.md) · [MKT14](tickets/MKT14.md) · [CNX02](tickets/CNX02.md) · [MKT15](tickets/MKT15.md) · [MKT16](tickets/MKT16.md) · [BI14](tickets/BI14.md) · [BI15](tickets/BI15.md) · [CNX05](tickets/CNX05.md) · [BI16](tickets/BI16.md) · [DAT01](tickets/DAT01.md) · [SIM07](tickets/SIM07.md)

[VT10](tickets/VT10.md) · [VT11](tickets/VT11.md) · [VT13](tickets/VT13.md) · [VT14](tickets/VT14.md) · [VT15](tickets/VT15.md) · [VT16](tickets/VT16.md) · [VT17](tickets/VT17.md) · [VT18](tickets/VT18.md)

### R4 · Cierre local y ensayos autorizados

QA11, QA12, REV01, REV02 y OPS11 cierran la preparación para FIN01. Después de esa aceptación se valida staging y se distingue cada integración en entorno de ensayo del producto instalado.

[QA11](tickets/QA11.md) · [QA12](tickets/QA12.md) · [REV01](tickets/REV01.md) · [REV02](tickets/REV02.md) · [OPS11](tickets/OPS11.md) · [FIN01](tickets/FIN01.md) · [STG01](tickets/STG01.md) · [OPS08](tickets/OPS08.md) · [QA09](tickets/QA09.md) · [QA10](tickets/QA10.md) · [CNX08](tickets/CNX08.md) · [CNX09](tickets/CNX09.md) · [IA10](tickets/IA10.md) · [IA22](tickets/IA22.md) · [IA24](tickets/IA24.md) · [IA35](tickets/IA35.md) · [QA02](tickets/QA02.md) · [POS06](tickets/POS06.md) · [QA06](tickets/QA06.md) · [QA05](tickets/QA05.md)

[VT19](tickets/VT19.md)

### R5 · Piloto y aceptación completa

Entrenamiento, borrador interno, evaluación con corpus aprobado, exposición gradual por canal y seguimiento por finalidad. FIN02 exige evidencia trazable para todo el producto, incluida cada integración externa.

[LAN01](tickets/LAN01.md) · [LAN02](tickets/LAN02.md) · [LAN03](tickets/LAN03.md) · [LAN04](tickets/LAN04.md) · [LAN07](tickets/LAN07.md) · [LAN05](tickets/LAN05.md) · [LAN06](tickets/LAN06.md) · [FIN02](tickets/FIN02.md) · [IA11](tickets/IA11.md)
