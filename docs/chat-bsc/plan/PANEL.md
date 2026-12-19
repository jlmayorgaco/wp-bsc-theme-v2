# Panel de Chat BSC en BSC Admin

Especificación de la interfaz de administración del módulo. Complementa el [contrato visual](INTERFAZ.md), que fija medidas, color y accesibilidad, y el [sistema visual](../DESIGN.md). Aquí se define qué pantallas hay, cómo se navega y qué debe poder hacer cada persona. Cada pantalla nombra el ticket que la construye.

## 1. Principios

1. **Todo se controla desde aquí.** Ninguna tarea de operación exige editar código o variables de entorno. Los secretos son la única excepción: se configuran fuera y el panel solo informa si están presentes.
2. **Una entrada en el menú.** BSC Admin ya tiene veinte entradas. Chat BSC ocupa una sola y navega por dentro.
3. **El estado siempre a la vista.** En cualquier pantalla se ve si el bot está activo, pausado o en simulación, y cuántas personas esperan.
4. **Parar es fácil, enviar es deliberado.** Pausar toma un toque y una confirmación. Todo lo que escribe a clientas (campaña, automatización, subir autonomía) pide vista previa, prueba y confirmación.
5. **El panel explica.** Cuando algo está bloqueado dice por qué y qué falta. Cuando el bot decidió algo, se puede ver por qué.
6. **Borrador y publicado.** Guion, conocimiento y campañas se editan en borrador. Lo publicado no cambia hasta publicar.
7. **Móvil de verdad.** La bandeja, la pausa y los avisos funcionan completos en el celular. Las pantallas de configuración se pueden consultar en móvil y se editan mejor en escritorio.
8. **Sin ceros falsos.** Un dato que falta se muestra como «sin datos», con su frescura y su muestra.

## 2. Navegación

Una entrada «Chat BSC» bajo BSC. Dentro, una barra común (`views/partials/nav.php`, ADM01) con ocho secciones. Las tres pantallas actuales (Conversaciones, Asistente, Seguimiento) se conservan y pasan a vivir dentro de esta barra. Cada sección aparece solo si la persona tiene el permiso.

| Sección | Pantallas | Permiso | Tickets |
|---|---|---|---|
| Inicio | Centro de control | `bsc_chat_read` (pausa: `bsc_chat_configure`) | ADM01 |
| Conversaciones | Bandeja, hilo, compra | `bsc_chat_read`, `bsc_chat_reply`, `bsc_chat_sell` | UI03–06, CX05–07, SALE07 |
| Campañas | Calendario, lista, constructor, resultados | `bsc_chat_followup` | ADM15, ADM07, ADM16, ADM17 |
| Automatizaciones | Flujos, agenda de seguimiento | `bsc_chat_followup` | ADM08, OUT08 |
| Asistente | Personalidad, conocimiento, autonomía, campo de pruebas | `bsc_chat_configure` | ADM05, UI07, ADM03, ADM02, ADM06 |
| Informes | Atención, ventas, campañas, demanda perdida | `bsc_chat_monitor` | BI11, NEG09 |
| Equipo | Horarios, turnos, asignación, avisos | `bsc_chat_assign` | ADM11, ADM12 |
| Ajustes | Canales, auditoría y privacidad | `bsc_chat_configure`, `bsc_chat_privacy` | ADM14, ADM13 |

Fuera del módulo, tres pantallas existentes de BSC Admin reciben un punto de entrada: Editar Producto (ADM04), Clientes BSC (ADM09) y Pedidos BSC (ADM10).

### Cabecera común

```
┌──────────────────────────────────────────────────────────────────────────┐
│ ← BSC   Chat BSC      ● Supervisado   3 en espera · 12 min   [Pausar bot] │
├──────────────────────────────────────────────────────────────────────────┤
│ Inicio  Conversaciones  Campañas  Automatizaciones  Asistente  Informes … │
└──────────────────────────────────────────────────────────────────────────┘
```

- La píldora de modo dice Apagado, Simulación, Supervisado o Automático, con texto y no solo color.
- «En espera» lleva a la bandeja filtrada. El tiempo es el de la espera más antigua.
- «Pausar bot» abre una confirmación con alcance: todo, o un canal. En pausa el botón dice «Reanudar» y la cabecera cambia de fondo.
- En móvil la barra de secciones es un selector y la pausa sigue visible.

## 3. Pantallas

### Inicio · Centro de control (ADM01)

Responde «¿está todo bien y qué necesita mi atención?».

```
┌ Canales ───────────────┐ ┌ Atención ─────────────┐ ┌ Gasto de IA hoy ──────┐
│ WhatsApp   ● Activo    │ │ En espera        3    │ │ $ 4.200 de $ 20.000   │
│ Instagram  ○ Sin activar│ │ Más antigua   12 min  │ │ ▓▓▓░░░░░░░  21 %      │
│ Web        ● Activo    │ │ Con asesora      2    │ │ Editar tope           │
└────────────────────────┘ └───────────────────────┘ └───────────────────────┘
┌ Requiere atención ─────────────────────────────────────────────────────────┐
│ ! Plantilla «recompra» pausada por Meta            Ver qué hacer           │
│ ! 14 preguntas sin respuesta esta semana           Convertir en respuestas │
└────────────────────────────────────────────────────────────────────────────┘
┌ Hoy ───────────────────────────────────────────────────────────────────────┐
│ Chats 31 · Resueltos sin asesora 58 % · Ventas desde chat 4 · $ 512.000    │
└────────────────────────────────────────────────────────────────────────────┘
```

- Cada alerta dice la causa y lleva a la pantalla donde se resuelve.
- Si la IA, Meta o la cola fallan, aparece arriba y se indica que la atención pasó a manual.
- Estados: cargando, sin canales activos (con acceso a Ajustes · Canales), error recuperable, sesión vencida.

### Conversaciones (UI03–06, CX05–07)

La distribución de tres columnas del contrato visual se mantiene. Se agregan:

- **Resumen al tomar** (CX05): tres líneas sobre qué pidió, qué se le ofreció y por qué espera.
- **Sugerencia editable** (CX05): un toque la inserta en el editor. Insertar no envía.
- **Herramientas** (CX06): respuestas rápidas con «/», adjuntar producto o cupón, etiquetas, posponer, filtros guardados, búsqueda y atajos de teclado.
- **Reloj de ventana** (CX07): cuánto falta para el cierre de 24 horas y qué se podrá enviar después.
- **Contexto web** (WEB03): producto que la visitante está viendo y su carrito.
- **Ficha de clienta**: pedidos, puntos, perfil de piel y autorizaciones, en un panel plegable.

### Campañas

**Calendario (ADM15).** Vista de mes con fechas comerciales, campañas y automatizaciones activas. Una fecha próxima sin campaña muestra «Preparar» y abre el constructor con la receta. Dos campañas para la misma audiencia el mismo día muestran advertencia. En móvil es una lista por fecha.

**Lista (ADM07).** Estado, canal, audiencia, próxima salida. Acciones: duplicar, pausar, reanudar, archivar. Una campaña activa no se edita, se duplica.

**Constructor (ADM16).** Cuatro pasos con resumen permanente a la derecha.

```
 1 Cuándo        2 A quién         3 Qué mensaje      4 Límites
 ───────────     ─────────────     ──────────────     ─────────────
 Receta          Segmento          Plantilla          Tope por persona
 Fecha o hecho   Audiencia: 214    Vista previa       Horario permitido
 Anticipación    Con permiso: 96   Oferta (opcional)  Grupo de control
                                   Enviarme prueba    Presupuesto

 ┌ Resumen ───────────────────────────────────────────┐
 │ Recompra · WhatsApp · 96 personas · costo aprox. $… │
 │ Falta: enviar prueba a tu número                    │
 │                         [Guardar borrador] [Programar] │
 └────────────────────────────────────────────────────┘
```

- La audiencia se recalcula al cambiar el segmento y separa total de personas con autorización.
- Solo se ofrecen los canales que la receta admite. Instagram no aparece para envíos fuera de ventana, con la explicación.
- «Programar» se habilita cuando hay plantilla aprobada, prueba enviada y audiencia mayor que cero. Lo que falta se lista.
- La redacción asistida (MKT09) propone texto dentro del paso 3. Siempre queda pendiente de aprobación humana.

**Resultados (ADM17).** Enviados, entregados, leídos, respuestas, ventas e ingresos frente al grupo de control, bajas, costo y retorno. Una muestra pequeña se marca como no concluyente.

### Automatizaciones (ADM08, OUT08)

Una tarjeta por flujo: carrito, pago fallido, recompra, no compró, bienvenida, reactivación, puntos por vencer, cumpleaños, reseña, reposición y contraentrega.

```
┌ Recompra ──────────────────────────────────── [ Encendida ● ] ┐
│ Sale según la duración del producto · WhatsApp · plantilla ✓   │
│ 30 días:  enviados 84 → respuestas 31 → ventas 12 · $ 1.340.000 │
│ Editar espera y mensaje · Ver agenda                            │
└────────────────────────────────────────────────────────────────┘
```

- Todas arrancan apagadas. Una automatización sin plantilla aprobada no se puede encender y dice qué falta.
- Apagar cancela lo agendado, con confirmación que indica cuántos contactos se cancelan.
- «Ver agenda» abre la pantalla de seguimiento actual, filtrada.

### Asistente

**Personalidad (ADM05, UI07).** Tono, saludo, emojis, horario y mensaje fuera de horario. Vista previa del mismo mensaje como WhatsApp, Instagram y chat web. Borrador, comparación y publicación por versión.

**Conocimiento (ADM03).** Dos pestañas. «Respuestas»: tema, texto, fuente, vigencia y estado. «Preguntas sin respuesta»: agrupadas por similitud y con conteo, cada una con «Crear respuesta». Prueba «pregúntale» sobre el borrador.

**Autonomía (ADM02).**

```
 Intención            WhatsApp          Web               Aceptación (30 d)
 Saludo               Automático ▾      Automático ▾      98 % · 212
 Precio y stock       Automático ▾      Automático ▾      94 % · 180
 Envíos               Sugerencia ▾      Automático ▾      91 % ·  67
 Asesoría de rutina   Sugerencia ▾      Sugerencia ▾      72 % ·  25   muestra insuficiente
 Reclamo / salud      Siempre asesora   Siempre asesora   —
```

- Subir de nivel muestra tres ejemplos recientes y pide confirmación.
- Las intenciones de reclamo y salud no tienen selector.
- Historial de cambios con quién y cuándo.

**Campo de pruebas (ADM06).** A la izquierda el chat como clienta. A la derecha, por cada turno: intención, nivel, herramientas usadas, fuente, guardias y costo. Selector de borrador o publicado. «Guardar como caso» lo agrega al corpus.

### Informes (BI11, NEG09)

Cuatro vistas con selector de periodo y canal: atención (tiempos, resueltos sin asesora, calificación), ventas desde chat, campañas y automatizaciones, y demanda perdida con objeciones. Cada cifra indica muestra y frescura.

### Equipo (ADM11, ADM12)

Horario por persona, disponibilidad, asignación automática opcional y tiempo máximo de espera antes de avisar a supervisión. Cada persona elige cómo recibe avisos (celular, navegador, correo) y puede silenciarlos. Resumen diario para la dueña.

### Ajustes

**Canales (ADM14).** Lista de pasos por canal con estado comprobado.

```
 WhatsApp
 ✓ Configuración presente
 ✓ Webhook verificado
 ! Plantillas aprobadas          2 de 5 · ver cuáles faltan
 ○ Mensaje de prueba recibido
 ○ Mensaje de prueba enviado
                                         [Activar canal]  (faltan 3 pasos)
```

**Auditoría y privacidad (ADM13).** Registro de cambios y accesos con filtros. Exportar o borrar los datos de una clienta, con permiso específico y doble confirmación.

## 4. Puntos de entrada en BSC Admin

| Pantalla existente | Qué se agrega | Ticket |
|---|---|---|
| Editar Producto | Sección «Para el asistente»: tipo de piel, ingredientes clave, paso de rutina, duración, sustitutos, advertencias. Indicador de ficha completa | ADM04 |
| Productos | Filtro de fichas incompletas para el asistente | ADM04 |
| Clientes BSC | Pestaña Chat: conversaciones, perfil de piel, autorizaciones, puntos, próxima recompra | ADM09 |
| Pedidos BSC | Enlace a la conversación y botón «Escribir a la clienta» | ADM10 |

Los cambios en esas pantallas son mínimos y se hacen con el patrón que ya usa cada una.

## 5. Patrones comunes

- **Estados obligatorios** en toda pantalla: cargando, vacío con explicación y siguiente paso, error recuperable, sesión vencida, éxito, permiso retirado.
- **Mutaciones:** protegidas contra doble clic, respuesta demorada y conflicto de versión. Ante conflicto se conserva lo editado.
- **Confirmaciones** en lenguaje claro: qué va a pasar, a cuántas personas afecta y si se puede deshacer.
- **Bloqueos explicados:** un botón deshabilitado siempre tiene al lado el motivo.
- **Texto de la interfaz:** español de Colombia, trato de tú, frases cortas, sin jerga técnica. «Asistente» para el bot y «asesora» para la persona.
- **Datos personales:** se muestran solo donde hacen falta y según permiso. Nunca en avisos, alertas ni informes.
- **Registro de pantallas:** cada pantalla nueva se declara con su descriptor (F09) y sus estilos viven en `sass/plugins/bsc-chat/`. Sin bibliotecas de interfaz nuevas ni estilos en línea.

## 6. Orden de construcción

| Hito | Pantallas |
|---|---|
| H1 | Navegación, Centro de control, bandeja completa con resumen, herramientas y reloj, Equipo y avisos |
| H2 | Widget de la tienda y contexto web en la bandeja |
| H3 | Asistente: personalidad, conocimiento, autonomía, campo de pruebas. Ficha de producto |
| H4 | Ajustes · Canales |
| H5 | Pedidos BSC |
| H6 | Campañas, Automatizaciones, pestaña en Clientes BSC |
| H7 | Informes, Auditoría y privacidad |
