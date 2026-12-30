# Qué va en Domain y qué va en Application

[Explorar siete casos sin conexión](capas.html) · [Ver la imagen](capas.png) · [Árbol completo](ARQUITECTURA.md) · [Método de cada endpoint](API.md) · [Ejemplo PHP y DeepSeek](DEEPSEEK.md)

**Domain decide lo que BSC permite. Application organiza los pasos necesarios para realizar una acción.** Los adaptadores hacen las consultas reales. Al cambiar el proveedor de IA, se conserva la regla que impide a un bot intervenir cuando una persona ya tomó el chat.

Ejemplo de una clienta que pregunta por una espuma de 125 ml.

| Pregunta de diseño | Dónde se resuelve |
|---|---|
| ¿Sigue autorizado el bot para contestar? | `Domain/Inbox/Conversation::acceptsBotReply` |
| ¿Qué acción corresponde al mensaje? | `Application/Assistant/ProcessTurn` usa reglas locales y, si hace falta, el clasificador |
| ¿Qué pasos requiere la consulta? | `Application/Actions/CheckStock` solicita coincidencias públicas, pide aclaración o prepara la respuesta |
| ¿Cómo se consulta el inventario de esta tienda? | `Infrastructure/Store/BscCatalog` usa WooCommerce, la variante exacta y el inventario BSC |
| ¿Cómo se redacta la respuesta? | `messages/es_CO/available.md` recibe producto y precio validados |
| ¿Se puede enviar todavía? | `Application/Inbox/DeliverMessage` relee el estado y evalúa la política. El adaptador del canal realiza la entrega |

## 1. Una acción por archivo PHP

Separar una capacidad cuando tenga **una entrada, una decisión o un efecto que se pueda probar por separado**. Las funciones auxiliares pequeñas se quedan con la clase que las usa. El nombre `ProcessTurn` se reserva para coordinar el turno completo.

```text
src/
├── Domain/                      Reglas y objetos
│   ├── Inbox/                   Identidad, conversación y entrega
│   ├── Assistant/               Intención, alcance y decisión
│   ├── Sales/                   Oferta, carrito, dinero, vínculo y enlace
│   └── Outreach/                Autorizaciones y contacto comercial
├── Application/
│   ├── Actions/                 Una acción conversacional por archivo
│   ├── Assistant/               Selección de la acción y configuración
│   ├── Inbox/                   Recepción, asignación y salida
│   ├── Sales/                   Casos de uso compartidos con la asesora
│   ├── Outreach/                Recordatorios, bajas y programación
│   ├── Operations/              Reconciliación, salud y pausas
│   └── Data/                    Datos del actor, eventos, tareas y cambios
├── Ports/                       Interfaces que necesita la aplicación
└── Infrastructure/              Implementaciones de esas interfaces
```

En el [demo actual](../../plugins/bsc-chat-demo/inbox.php), `Inbox::mutate` valida el actor, cambia un arreglo, llama al asistente y guarda en WordPress. La propuesta divide esas responsabilidades. La nueva interfaz HTTP debe pasar datos simples a Application. Por ejemplo, el adaptador de WooCommerce convierte `WC_Order` en hechos del pedido antes de invocar la operación correspondiente.

### Catálogo de capacidades

La [guía de venta consultiva](VENTAS.md) explica cómo decidir entre preguntar, recomendar, comparar por precio o por volumen y facilitar el cierre. En el paquete de ventas, `Application/Sales/Advise.php` y `Domain/Sales/SizeOptions.php` muestran una parte de este recorrido.

| Lo que hace el bot | Archivo bajo `src/Application/` | Entrada → resultado | Texto o instrucción |
|---|---|---|---|
| Saluda | `Actions/Greet.php` | Saludo → respuesta local | `greeting.md` |
| Comprueba disponibilidad | `Actions/CheckStock.php` | Producto y opción → disponible, agotado, aclarar o derivar | `available.md`, `sold-out.md`, `clarify.md` |
| Consulta precio | `Actions/GetPrice.php` | Producto y presentación → precio de la oferta vigente | Comparte la consulta de `CheckStock` y la ficha |
| Recomienda | `Actions/RecommendProducts.php` | Preferencias y presupuesto → selección de candidatos permitidos | `prompts/recommend.md` solo si se necesita comparar opciones |
| Arma un combo | `Actions/BuildBundle.php` | Selección autorizada → propuesta de líneas | `prompts/extract-cart.md` para texto ambiguo, `quote.md` para el resultado |
| Explica envíos o devoluciones | `Actions/ExplainShipping.php`, `Actions/ExplainReturns.php` | Destino o motivo → política aprobada o revisión | Política vigente de BSC |
| Redirige una pregunta ajena | `Actions/DeclineOffTopic.php` | Intención ajena → límite de alcance | `scope.md` |
| Solicita una asesora | `Inbox/Transfer.php` | Hilo y motivo → en espera y aviso interno | `handoff.md` |
| Cotiza, prepara y comparte | `Sales/QuoteCart.php`, `PrepareLink.php`, `ShareLink.php` | Carrito → oferta → enlace temporal → salida pendiente | `quote.md` y `checkout.md` |
| Avisa de pago y guía | `Sales/OnPaid.php`, `OnTracking.php` | Evento de tienda verificado → intención de notificación | `paid.md` y `tracking.md` |
| Hace seguimiento | `Outreach/ScheduleFollowup.php`, `CancelFollowup.php`, `WithdrawConsent.php` | Plazo y autorización vigentes → borrador, bloqueo o cancelación | `reminder.md` y plantilla aprobada cuando corresponda |

**Un archivo por función comercial, una sola lógica de tienda.** `BuildBundle` puede proponer líneas. Tanto esa acción como la edición desde el panel utilizan `QuoteCart` para volver a calcular. Esto evita que la asesora y el bot obtengan dos totales distintos. En el ejemplo inicial se agrupan precio y disponibilidad en una sola acción porque comparten la misma consulta.

## 2. Domain por dentro

Cada método opera con valores recibidos. El reloj, los datos de la tienda y las decisiones del canal entran como parámetros. Así es posible probar las reglas en PHP sin iniciar WordPress.

| Objeto | Estado mínimo y métodos propuestos | Regla que protege |
|---|---|---|
| `Identity` | Canal, cuenta, remitente, vínculo verificado. `isVerifiedAt(now)` | Una coincidencia de nombre no vincula cuentas |
| `Conversation` y `ConversationState` | Estado, responsable, versión, generación y espera. `requestHuman`, `take`, `assign`, `resume`, `resolve`, `acceptsBotReply` | Una toma válida tiene un solo responsable. Una respuesta anterior al traspaso queda obsoleta |
| `Message` y `Delivery` | Autor, clase, secuencia, entrega. `isInternal`, `applyReceipt` | Una nota queda dentro del equipo. Un acuse tardío no deshace una lectura |
| `SafeContext` | Texto depurado y referencias públicas estrictamente necesarias | Solo el contexto aprobado cruza el límite del modelo |
| `Intent`, `AssistantPolicy` y `Decision` | `local` y `decide` evalúan intención, temas activos y evidencia disponible. Devuelven ruta, motivo y referencia de respuesta | El modelo sugiere una categoría. La lista de acciones y los permisos son del servidor |
| `ProductOffer` | Identificador público, presentación, disponibilidad y precio | No exponer cantidades por bodega, margen o costo |
| `Money` y `CartLine` | Centavos, moneda, cantidad y variante. `plus`, `times`, `subtotal` | Importes coherentes y cantidades enteras positivas |
| `Cart` | Hilo, estado, líneas y revisión. `replaceLines`, `exceedsBudget`, `cancel` | Una edición exige una nueva cotización y deja obsoletos los enlaces previos |
| `SecureLink` | Propósito, revisión, caducidad y canje. `canRedeem` | Un enlace caducado o de otra revisión nunca modifica el carrito |
| `OrderLink` | Hilo, pedido y referencia verificada. `recordPayment` | Repetir la misma transacción conserva el resultado. Una transacción aprobada distinta exige revisión |
| `Consent` y `ContactPolicy` | Identidad, finalidad, decisión y evidencia. `evaluate` | Una baja bloquea el contacto comercial aunque el recordatorio siga en cola |

**Tres números diferentes.** `version` protege una edición concurrente. `generation` invalida trabajo automático cuando cambia quién atiende. `sequence_no` ordena el historial y sirve para marcar la lectura. Leer el chat no debería invalidar la respuesta de otra asesora.

## 3. Application por dentro

| Entrada | Coordinador | Dependencias y efecto |
|---|---|---|
| Webhook ya verificado | `IngestBatch::handle` | Normalizar con `ChannelAdapter`. Registrar cada evento único y su trabajo antes de devolver el acuse |
| `bsc_chat_process_event` | `ProcessEvent::handle` | Distinguir entrada, eco, entrega y baja. Priorizar solicitud humana. Guardar secuencia y agendar turno si corresponde |
| `bsc_chat_process_turn` | `ProcessTurn::handle` | Verificar estado, aplicar reglas locales, consultar `IntentClassifier` en caso ambiguo y escoger una acción de un mapa cerrado |
| Botón Tomar chat | `Transfer::take` | Comprobar equipo e idempotencia, ejecutar la regla y persistir solo si sigue vigente la versión esperada |
| Editor y notas | `SendReply::handle`, `AddNote::handle` | La respuesta crea una salida pendiente. La nota solo se guarda en la bandeja |
| `bsc_chat_deliver` | `DeliverMessage::handle` | Comprobar dueño, generación, políticas y destino justo antes de llamar a `ChannelAdapter::send` |
| Formulario de compra | `RedeemCart`, `VerifyCustomer`, `BindOrder` | Verificar enlace, sesión y alcance, aplicar líneas de forma repetible y vincular la orden al hilo |
| Pago, reembolso o guía | `OnPaid`, `Reconcile`, `OnTracking` | Leer hechos confirmados, aplicar reglas de `OrderLink`, cancelar campañas y guardar la intención de aviso |
| Consentimiento y recordatorio | `RecordConsent`, `WithdrawConsent`, `ScheduleFollowup` | Guardar evidencia, programar tarea, volver a comprobar en el vencimiento y antes del envío |
| Configuración | `SaveDraft`, `Simulate`, `PublishConfig` | Validar borrador, probar con datos sintéticos y publicar una versión concreta |
| Lectura del panel | `InboxQueries`, `SalesQueries`, `ConfigQueries`, `OutreachQueries`, `HealthQueries` | Devolver vistas autorizadas y paginadas. Consultar la bandeja no invoca la IA |

Los objetos de `Application/Data` describen quién opera (`Actor`), qué llegó (`InboundEvent`), qué trabajo queda (`Job`) y qué debe refrescar el panel (`Change`). Se almacenan o transportan según el caso. La [matriz HTTP](API.md) concreta qué método recibe cada petición.

### Qué es un puerto

Un puerto es una interfaz PHP que expresa lo que el caso de uso necesita. `CheckStock` acepta cualquier catálogo que cumpla `Catalog::find`. Las pruebas usan un catálogo en memoria y la tienda usaría `BscCatalog`.

| Contrato bajo `Ports/` | Adaptador previsto |
|---|---|
| `IntentClassifier` | `DeepSeekClassifier` con transporte HTTP inyectado |
| `Catalog` y `Checkout` | `BscCatalog` y `WooCheckout` |
| `ReplyComposer` | `MarkdownReplies` carga plantillas autorizadas y reemplaza variables |
| `ConversationStore` y `UnitOfWork` | `ChatStore` y la transacción corta de BSC |
| `JobQueue` | `Outbox` registra el trabajo durable y el adaptador de Action Scheduler despierta al trabajador después del commit |
| `ChannelAdapter` | `WhatsApp` o `Instagram` a partir de la identidad del hilo |

## 4. El mismo caso desde dos capas

Una clienta espera y Laura intenta tomar el chat. Este es el núcleo del ejemplo PHP incluido en el paquete.

**Domain aplica la transición** desde espera o bot activo.

```php
public function take(int $agent): self {
    if (!in_array($this->state, ['bot', 'waiting'], true)) {
        throw new \DomainException('not_claimable');
    }
    return new self($this->id, 'human', $agent, $this->version + 1, $this->generation + 1);
}
```

**Application carga, comprueba y guarda** con una segunda protección contra escrituras simultáneas.

```php
public function take(string $id, int $version, int $actor): Conversation {
    $current = $this->threads->get($id);
    if ($current->version !== $version) {
        throw new \DomainException('stale_thread');
    }
    return $this->commit($current->take($actor), $version);
}

private function commit(Conversation $next, int $expected): Conversation {
    if (!$this->threads->saveIfVersion($next, $expected)) {
        throw new \DomainException('stale_thread');
    }
    return $next;
}
```

Si dos asesoras ven la versión 7, las dos pueden intentar escribir. La implementación SQL de `saveIfVersion` debe exigir `WHERE id = ? AND version = 7` y comprobar que cambió una fila. Solo la ganadora obtiene la versión 8. La otra recibe `409`. Aplicar la misma comprobación de ámbito y transacción al cambio, al aviso y a la cancelación de trabajos. El ejemplo simula el conflicto en memoria. El mecanismo real de concurrencia requiere una prueba de integración.

## 5. El flujo de un turno

1. «Hola» se procesa con `Greet` y una plantilla. Cero llamadas a DeepSeek.
2. «¿Tienen espuma de 125 ml?» pasa por `CheckStock` y consulta el catálogo. Si hay varias presentaciones, se pide aclaración.
3. «¿Les queda la de 125?» puede requerir clasificación. DeepSeek devuelve una intención. En producción hay que asociar «la de 125» a un artículo confirmado en el mismo hilo. Si no se puede, pedir el nombre. El ejemplo usa un catálogo ficticio muy pequeño.
4. «Quiero una asesora» tiene prioridad. Se detiene el bot, se conserva la selección y se avisa al equipo.
5. Si llega tarde una respuesta automática, la generación ya cambió. No se autoriza su salida.

El [paquete de referencia](DEEPSEEK.md) cubre una parte de este diseño. Los métodos de venta, contacto comercial persistente y transporte a Meta siguen siendo propuestas.
