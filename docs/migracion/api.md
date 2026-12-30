# Contratos HTTP y casos de uso

[Índice](README.md) · [Registro PHP y callbacks](origen/acciones.md) · [Chat, método a método](origen/chat.md) · [Vistas](vistas.md)

## Convenciones del destino

Propuesta para Laravel, Rust o Next.js. Montar los recursos propios bajo `/api/v1`. Los nombres tras la flecha son el resultado lógico o la próxima vista. Los identificadores de ruta son públicos y opacos. En la capa de compatibilidad conservar nombres de campos, HTML, nonces, redirecciones y sobres `success/data` que espera el JS actual hasta cambiar cada cliente. El verbo en las tablas es el **nuevo**. Un hook `admin_post` tampoco determina por sí solo el verbo antiguo.

- **Visitante** permite acceso anónimo con límites. **Sesión** implica carrito propio o sesión anónima acotada. **Cuenta** requiere usuario y titularidad. **Equipo** exige el permiso de la fila y acceso al recurso. **Proveedor** usa un verificador por integración. Ningún ID del cuerpo decide el actor.
- En navegador, cookie de sesión y CSRF en mutaciones. En comandos repetibles, `Idempotency-Key` UUID ligado a actor o sesión, método, ruta y huella de entrada. Misma clave y cuerpo devuelve el resultado autorizado original. Con cuerpo distinto devolver 409. Usar `If-Match` sobre versión en escrituras compartidas, devolver 412 y la versión vigente si hay conflicto. Revalidar permiso antes de reproducir.
- JSON `{data, meta:{request_id, version?, next_cursor?}}`. Listados con orden total estable y límite acotado. 200 consulta o actualización, 201 creación, 202 trabajo aceptado, 204 vacío. Errores `{error:{code, fields?, request_id}}`. 400 forma, 401 sesión, 403 permiso, 404 ausente o ajeno, 409 conflicto de negocio, 422 validación, 429 frecuencia, 503 dependencia. Binarios, feeds, redirecciones y retos externos conservan su formato.
- Las cantidades son enteras positivas. Dinero en centavos con moneda explícita. El servidor recompone precios, impuestos, cupones, elegibilidad, inventario, cupos y tarifa. Únicamente la cotización vigente puede convertirse en pedido. Nunca confiar en un total ni en un estado de pago del navegador.

## Acciones existentes de la tienda

Cada primera columna remite al [handler actual](origen/acciones.md). El destino agrupa operaciones similares. Al migrar el último consumidor se retira el adaptador WP correspondiente.

| Acción WP | Destino propuesto | Acceso | Caso de uso y contrato resumido |
|---|---|---|---|
| bsc_refresh_ajax_nonce | GET /session | Sesión | RefreshSession → CSRF, expiración. Sin caché |
| bsc_filter_products | GET /products | Visitante | ListProducts por contexto, filtros, página y orden → tarjetas, facetas, totales |
| bsc_search_products | GET /search | Visitante | SuggestProducts por q → productos y sugerencias |
| bsc_add_to_cart | POST /cart/lines | Sesión | AddLine con producto, variante y cantidad → carrito recalculado |
| bsc_growth_add_bundle_to_cart | POST /cart/bundles | Sesión | AddBundle por bundle → líneas válidas e incidencias |
| bsc_growth_add_products_to_cart | POST /cart/selections | Sesión | AddSelection con hasta 12 referencias y run_id opcional → resultado por producto |
| bsc_get_cart_quantities | GET /cart | Sesión | ReadCart → claves, cantidades y límites |
| update_cart_quantity | PATCH /cart/lines/{line} | Sesión | SetQuantity con cantidad absoluta y versión → carrito. El adaptador antiguo traduce quantity como delta sobre la línea bloqueada |
| bsc_remove_cart_item | DELETE /cart/lines/{line} | Sesión | RemoveLine → carrito o vacío |
| apply_coupon | POST /cart/coupons | Sesión | ApplyCoupon con código → descuentos y nueva tarifa |
| get_applied_coupons | GET /cart/coupons | Sesión | ListAppliedCoupons → códigos y ahorro |
| remove_coupon | DELETE /cart/coupons/{use} | Sesión | RemoveCoupon → totales |
| bsc_reload_city_fields | GET /geo/states/{state}/cities | Visitante | ListCities → códigos y nombres de Colombia |
| bsc_get_review_summary | POST /checkout/quotes | Sesión | QuoteCheckout con destino y versión → desglose. Hoy devuelve HTML de resumen |
| bsc_capture_abandoned_cart | PUT /cart/recovery | Sesión | CaptureCart con contacto y contexto → vencimiento y próxima evaluación |
| bsc_redeem_points | POST /me/redemptions | Cuenta | RedeemPoints con puntos y clave → cupón, valor, saldo |
| bsc_newsletter_subscribe | POST /subscriptions | Visitante | Subscribe con email y origen → acuse deduplicado |
| bsc_contact_form_submit | POST /contacts | Visitante | SubmitContact con identidad y mensaje → acuse |
| bsc_creator_apply | POST /creator-applications | Visitante | ApplyCreator con perfil y redes → acuse |
| bsc_skin_quiz_recommend | POST /quiz/runs | Equipo · quiz.access | RecommendRoutine con respuestas → rutina, importe y disponibilidad |
| bsc_skin_quiz_ai_recommend | POST /quiz/analysis | Equipo · quiz.access | AnalyzeSkin con consentimiento, respuestas y foto multipart → análisis o alternativa local |
| bsc_skin_quiz_track | POST /quiz/events | Equipo · quiz.access | RecordQuizEvent con ejecución, evento y variante → acuse |
| bsc_skin_quiz_send_routine | POST /quiz/runs/{run}/email | Equipo · quiz.access | SendRoutine con titularidad o share_token válido y correo → aceptación |
| bsc_skin_quiz_get_private_image | GET /staff/quiz/runs/{run}/image | Equipo · quiz.private | ReadPrivateImage → stream privado vigente |
| bsc_skin_quiz_delete_run | DELETE /staff/quiz/runs/{run} | Equipo · quiz.erase | EraseRun → purga verificable |
| bsc_ga4_revoke_order_consent | POST /consents/analytics/withdraw | Recibo de consentimiento | WithdrawAnalytics → cancelar entregas futuras, incluso sin cuenta |
| bsc_meta_revoke_purchase_consent | POST /consents/ads/withdraw | Recibo de consentimiento | WithdrawAdvertising → suprimir Purchase pendiente, incluso sin cuenta |
| bsc_workshop_register | POST /workshops/{workshop}/registrations | Sesión | RegisterInterest con nombre, email y consentimiento sin turno o AddTicket con turno y cupos → espera o carrito |

Los filtros `facebook_release_signals` y `wc_facebook_update_signals_state` son guardias de consentimiento de un plugin opcional. No se convierten en permisos para publicar eventos. El tema también utiliza acciones estándar de Woo para actualizar checkout, validar y pagar. El [directorio](origen/codigo.md) permite localizar sus consumidores.

## Operación de la tienda

Prefijo adicional `/staff` para esta tabla. Los permisos son propuestas para políticas granulares. El mapa de acceso efectivo de origen está en [Operación](operacion.md).

| Acción WP | Destino propuesto | Permiso | Caso de uso y contrato resumido |
|---|---|---|---|
| bsc_adjust_stock | POST /stock/movements | stock.adjust | AdjustStock con variante, sede, delta, motivo → saldos y revisión |
| bsc_update_product_stock | PUT /products/{id}/stock/{location} | stock.adjust | SetLocationBalance con unidades y versión → saldo |
| bsc_update_product_stocks | PUT /products/{id}/stock | stock.adjust | SetBalances con ambas sedes → cambio atómico |
| bsc_get_stock_log | GET /products/{id}/movements | stock.read | ListMovements → actor, antes, variación y después |
| bsc_get_product_variant_matrix | GET /products/{id}/variants | products.read | ReadMatrix → filas y revisión |
| bsc_save_product_variant_matrix | PUT /products/{id}/variants | products.write | SaveMatrix con filas y revisión → revisión nueva |
| bsc_apply_product_discount | POST /product-discounts | products.price | ApplyDiscount con selección y regla → resultados, autorizar cada producto |
| bsc_update_product_status | PATCH /products/{id}/visibility | products.publish | ChangeVisibility → estado |
| bsc_trash_product | DELETE /products/{id} | products.delete | TrashProduct → baja lógica |
| bsc_product_category_create | POST /categories | terms.write | CreateCategory con nombre y padre → término |
| bsc_product_category_delete | DELETE /categories/{id} | terms.delete | RemoveCategory → referencias afectadas |
| bsc_product_category_update | PATCH /categories/{id} | terms.write | UpdateCategory → árbol validado |
| bsc_header_menu_create_category | POST /menus/{menu}/categories | menus.write + terms.write | CreateMenuCategory → término seleccionable |
| bsc_header_menu_search_categories | GET /menus/{menu}/categories | menus.read | SearchTerms con q → candidatos |
| bsc_theme_importer_download_categories | GET /imports/categories/export | imports.read | ExportCategories → archivo privado |
| bsc_update_order_status | POST /orders/{id}/transitions | orders.write | TransitionOrder con estado, versión y confirmaciones → historial |
| bsc_pack_order_item_stock | POST /orders/{id}/lines/{line}/pack | orders.pack | MarkPacked → actor, fecha y origen de stock |
| bsc_save_tracking | PUT /orders/{id}/shipment | orders.ship | SaveTracking con guía, enlace, notas y dirección validada → revisión de envío |
| bsc_order_labels_pdf | POST /order-labels | orders.print | RenderLabels por selección → PDF privado |
| bsc_showroom_search | GET /showroom/products | showroom.sell | FindSaleItems → disponibilidad por sede y variante |
| bsc_showroom_coupon | POST /showroom/quotes | showroom.sell | QuoteShowroom con líneas, cliente, cupón y destino → desglose |
| bsc_register_showroom_sale | POST /showroom/orders | showroom.sell | RegisterSale con origen, líneas, medios, abonos y request_id → pedido único |
| bsc_showroom_final_payment | POST /showroom/orders/{id}/settlement | showroom.settle | SettleBalance con saldo esperado, medio si hay deuda, comentario y confirmación de despacho → cierre o conflicto |
| bsc_bp_inline_adjust | POST /wallets/{id}/adjustments | loyalty.adjust | AdjustPoints desde lista con delta, motivo y clave → movimiento |
| bsc_bp_manual_adjust | POST /wallets/{id}/adjustments | loyalty.adjust | Mismo caso desde ficha. Auditar operador |
| bsc_workshop_save | PUT /workshops/{id} | workshops.write | SaveWorkshop con turnos y aforo → agenda |
| bsc_workshop_save_gallery | PUT /workshops/gallery | workshops.write | SaveGallery con medios ordenados → galería |
| bsc_workshop_save_hero | PUT /workshops/hero | workshops.write | SetHero con medio → cabecera |
| bsc_workshop_booking | POST /bookings/{id}/commands | workshops.manage | ManageBooking con comando permitido → reserva y correo debido |
| bsc_workshops_video_poster | POST /media/{id}/poster | workshops.write | SavePoster → referencia de portada |
| bsc_business_report | GET /business/reports/{format} | business.export | ExportSnapshot con periodo → CSV o JSON |
| bsc_business_movements | GET /business/movements | business.export | ExportMovements → detalle restringido |
| bsc_business_finance | POST /business/inputs | finance.write | RecordInput con tipo, vigencia, valores y referencia → registro auditado |
| bsc_preview_email | POST /emails/previews | emails.manage | RenderPreview con plantilla y fixture → HTML privado |
| bsc_chat_release_shipping | POST /orders/{id}/shipping-release | orders.release | ReleaseShipping con revisión justificada → desbloqueo |
| bsc_chat_demo | POST /sandbox/scenarios | simulation.run | Simulador aislado, sin tráfico real |
| bsc_chat_migrate | CLI chat:migrate | Operación de despliegue | Migración de esquema en entorno controlado, retirar acción web |

## APIs implícitas y formularios

Estas operaciones sustituyen funciones de WP, Woo, plantillas, formularios en la misma URL y tareas administrativas. Son recursos propuestos. En grupos CRUD se listan los verbos permitidos sobre colección e ítem. No exponer asignación masiva de propiedades.

| Recursos bajo /api/v1 | Actor y entrada | Resultado y regla |
|---|---|---|
| POST /auth/register, /auth/login, /auth/logout | Visitante o sesión, nombre, email, contraseña, recordar | Cuenta, cookie rotada o revocada, destino local permitido |
| POST /auth/forgot, /auth/reset, /auth/verify | Visitante, email o prueba de un uso y nueva contraseña cuando aplique | Acuse genérico, invalidar prueba y sesiones según acción |
| GET y PATCH /me, PUT /me/password, GET y PUT /me/addresses/{kind} | Cuenta, perfil o dirección validada | Perfil y direcciones propias, reautenticación para cambios sensibles |
| GET /me/orders, /me/orders/{id}, /me/wallet, /me/coupons, /me/repurchase | Cuenta, cursor | Historial, proyección de entrega, saldo, cupones y recomendaciones |
| POST /me/order-claims, /me/order-claims/confirm | Cuenta, verificación de email | Asociar compras previamente invitadas, reconciliar puntos una vez |
| GET /pages/{slug}, /navigation, /home, /categories/{slug}, /products/{slug}, /products/{slug}/related, /bundles, /workshops | Visitante | Contenido y medios públicos, SEO y disponibilidad actual |
| GET /cart/recovery/{token}, POST /cart/restore | Portador, prueba y sesión | Pantalla segura, luego revalidar y restaurar, sin duplicar líneas |
| POST /orders | Sesión, quote_id, datos de facturación y envío, método, aceptación, alta opcional | Pedido con reserva y siguiente acción de pago |
| GET /orders/{ref}, POST /orders/{ref}/payments, POST /orders/{ref}/cancel | Titular o prueba limitada de invitado | Vista sanitizada, intento o cancelación en estado válido |
| POST /webhooks/wompi, GET /payments/wompi/return | Proveedor o navegador con referencia | Recibo verificable o estado consultado. Conservar alias Woo `?wc-api=wc_wompi` y retorno legado durante transición |
| PUT /consents/{purpose}, POST /privacy/requests | Sesión, sujeto y versión de política | Historial de decisiones, exportación o borrado tras probar identidad |
| GET /staff/orders, /staff/orders/{id}, POST /staff/orders/batch, /staff/orders/{id}/refunds | Equipo autorizado por orden, IDs, operación, líneas e importe | Fichas y resultados por ID, nunca reembolsar solo por cambiar estado |
| GET, POST /staff/products, PATCH /staff/products/{id}, POST /staff/assets | Catálogo, atributos, medios y datos de edición | Producto y activos validados |
| POST /staff/imports, /staff/imports/{id}/preview, /staff/imports/{id}/commit | Importador, archivo y revisión aceptada | Informe de altas, errores y conflictos. Reset de pruebas solo en CLI aislada |
| GET, POST /staff/coupons, PATCH y DELETE /staff/coupons/{id} | Gestor de descuentos, reglas y vigencia | Cupón, usos y baja sin romper históricos |
| GET /staff/customers, /staff/contacts, /staff/subscriptions, /staff/creator-applications, POST /staff/contacts/{id}/notes, PATCH /staff/submissions/{id} | Equipo por módulo, filtros, estado y notas | Bandejas, ficha y seguimiento. Control separado para exportar y borrar |
| PATCH /staff/customers/{id}, PATCH /staff/subscriptions/{id}, DELETE /staff/submissions/{id} | Gestor del área, campos permitidos, motivo y revisión | Ficha, perfil, estado de contacto o baja con auditoría |
| POST /staff/exports/{resource} | Permiso de exportación por recurso, filtros y selección | Pedidos, contactos, suscripciones o creators en CSV privado con escape de fórmulas. Los formularios actuales se procesan en admin_init o la página |
| PUT /cart/workshop-terms | Sesión, versión de carrito y aceptación de condiciones | Aceptación ligada al contexto de compra. Revisar antes de permitir checkout |
| GET y PUT /staff/menus/{id}, /staff/pages/{id}, /staff/slides/{id}, /staff/bundles/{id}, /staff/settings/{scope} | Editor o administrador, contenido validado | Nueva versión, invalidación selectiva. Secretos fuera de respuestas |
| GET /staff/quiz/runs, /staff/reports, /staff/business, /staff/health, /staff/audit | Lector del área y quiz.access para ejecuciones | Filtros y proyecciones con alcance de rol |
| GET y PUT /staff/roles/{id}/permissions, POST /staff/emails/test, /staff/notifications/{id}/retry | Administrador autorizado | Cambios auditados, prueba o reintento con destinatario controlado |
| GET /staff/backups, POST /staff/backups/{id}/retry, /staff/recoveries/preview, /staff/recoveries/{id}/commit | Recuperación, copia cifrada, confirmación y autorización reforzada | Detección de colisión y ejecución transaccional sin disparar venta nueva |
| POST /staff/bookings/{id}/attendance, /staff/bookings/{id}/kit, /staff/bookings/{id}/kit/reversal | Equipo de taller, presentes, cantidades y motivo | Asistencia y entrega auditables con bloqueo por reserva |

## Ejemplo de contrato de compra

`POST /api/v1/checkout/quotes` recibe una versión de carrito y un destino. Ejemplo ficticio de dos unidades a 150.000 COP sin descuentos, tasas adicionales ni otros cargos.

```json
{"cart_version":7,"destination":{"country":"CO","state":"DC","city":"Bogotá"}}
```

```json
{"data":{"id":"q_demo","currency":"COP","subtotal_minor":30000000,"discount_minor":0,"tax_minor":0,"shipping_minor":0,"total_minor":30000000,"expires_at":"2030-01-01T12:10:00Z"},"meta":{"version":7,"request_id":"demo-1"}}
```

`POST /api/v1/orders` con clave única, `quote_id=q_demo`, método, contacto, direcciones y aceptación responde 201 con `public_ref`, `payment_state=pending`, `reservation_expires_at` y `next_action`. Una tarifa o matriz modificada invalida la cotización y devuelve 409 `quote_changed`. Si Wompi envía dos veces el mismo aprobado, la segunda entrega confirma el recibo sin duplicar el cobro, el correo ni los puntos.

## Conversaciones y canales

El [inventario completo](origen/chat.md) separa los cuatro verbos/ruta de verificación e ingreso de Meta de las operaciones de `Routes`. Conservar provisionalmente `/wp-json/bsc-chat/v1` como alias hacia un único receptor. En origen, las privadas combinan cookie WP, `X-WP-Nonce`, capacidad y ámbito. Las escrituras privadas requieren `Idempotency-Key`. `Assistant_simulate` valida UUID sin persistir recibo. Algunas lecturas admiten ETag/304. El canal web usa guardia propia, sesión firmada en el cuerpo y claves por mensaje. Un endpoint público de webhook valida reto o firma, cuenta y deduplicación, independientemente del acceso de WordPress.

Comparar las definiciones de [Routes](../../plugins/bsc-chat/src/Http/Routes.php), [descriptores](../../plugins/bsc-chat/routes), [Module](../../plugins/bsc-chat/src/Module.php) y [OpenAPI de chat](../chat-bsc/openapi.yaml) con las rutas registradas en un entorno de ensayo por combinación de banderas. La especificación de diseño por sí sola no acredita disponibilidad. Congelar ejemplos sin datos personales de petición, respuesta, código de error, alcance denegado y repetición antes de portar cada operación.
