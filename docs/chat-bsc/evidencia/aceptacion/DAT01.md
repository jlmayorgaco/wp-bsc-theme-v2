# DAT01 · Retirar vínculos, exportar y borrar por finalidad

Base `babc0a9` (MVP2), rama `ticket/DAT01-finalidad-datos`. Datos sintéticos (`dat01-<n>@example.invalid`), MySQL desechable de Docker con prefijo aleatorio que se elimina al final, sin red, sin credenciales y sin servicios externos.

## Resultado inicial

- Ya existían un exportador y un borrador únicos `bsc-chat` (OPS02, `Retention` + `PrivacyStore`). El borrador es completo: compacta la identidad, borra mensajes y deja la identidad sin cuenta. No había forma de exportar ni de borrar una sola finalidad.
- WhatsApp ya permitía desvincular la cuenta desde el chat («desvincular mi cuenta», `WhatsAppIdentityStore::unlink`), pero solo para un hilo y sin retirar los vínculos entre canales (`thread_links`).
- El borrado completo dejaba el último permiso de marketing en `granted` sin evidencia. La audiencia de campañas ya lo excluía porque exige evidencia, pero no quedaba registrada ninguna baja.

## Cambio

| Archivo | Cambio |
|---|---|
| `src/Ports/PurposeStore.php` (nuevo) | Contrato con `export`, `erase` y `unlink` por finalidad. |
| `src/Application/Operations/PrivacyJobs.php` (nuevo) | Valida el correo, la finalidad (`venta`, `seguimiento`, `analitica`) y la página. Define las páginas de 50 y el texto de lo que se conserva en cada finalidad. |
| `src/Infrastructure/Db/PurposeStore.php` (nuevo) | Consultas por finalidad, limitadas a identidades con `verified_at` vigente. Cada borrado corre en una sola transacción. Nunca escribe en `orders` ni en tablas de WooCommerce. |
| `src/Admin/PrivacyPurposes.php` (nuevo) | Registra `bsc-chat-venta`, `bsc-chat-seguimiento` y `bsc-chat-analitica` en las herramientas de privacidad de WordPress y exige `manage_privacy_options`. |
| `src/Module.php` | Añade los exportadores y los borradores por finalidad. Los borradores se ejecutan **antes** que `bsc-chat`, porque ese borrador deja la identidad sin cuenta. Añade `Module::privacy_unlink( $email )`, con el mismo permiso, y la fábrica `privacy_jobs()`, que reutiliza `CampaignStore::release_identity` y `EraseSubject::unlink` de OPS05. |
| `tests/integration/DAT01.php` (nuevo) | Cuatro casos en memoria y ocho sobre MySQL desechable. |

### Qué hace cada finalidad

| Finalidad | Exporta | Borra o anonimiza | Conserva |
|---|---|---|---|
| Atención (`bsc-chat`, sin cambios) | Mensajes, rutina, perfil de piel y modo sombra | Todo lo de OPS02 | Huella seudónima, bajas y referencias contables |
| Venta | Pedidos creados en el chat, carritos, solicitudes de dirección y encargos | Carritos sin pedido y sus líneas, enlaces de pago, solicitudes de dirección y encargos sin anticipo | El pedido, su enlace con el chat, el carrito pagado y el encargo con anticipo (este último anonimizado: sin teléfono, sin texto y sin cuenta) |
| Seguimiento comercial | Permisos de marketing, campañas, avisos de reposición y seguimientos programados | Añade una decisión `withdrawn` (`privacy_erasure`, sin evidencia), borra la evidencia de marketing, cancela la campaña y el seguimiento comercial (y vacía su plan), y borra los avisos de reposición | La supresión mínima. Los avisos de pedido (`order_updates`) no cambian |
| Analítica | Episodios aún vinculados | Corta los vínculos de episodios, señales y toques (OPS05) | Cobros, créditos y episodios anónimos |

El retiro de vínculos deja `customer_id` y `verified_at` en NULL en las identidades de la cuenta. También invalida los desafíos `identity` y `wa_identity`, retira los `thread_links` (con `revoked_at` y sin cuenta) y suelta la identidad de las campañas. Pedidos y mensajes no cambian. El vínculo solo vuelve si la persona completa un desafío de verificación nuevo, porque `ChatStore::identity()` nunca asigna una cuenta.

## Criterios

| Criterio | Esperado | Observado (DAT01) |
|---|---|---|
| Cada finalidad tiene exportador y borrador | Registrados en WordPress | Claves `bsc-chat-venta`, `bsc-chat-seguimiento`, `bsc-chat-analitica` y después `bsc-chat`. Sin permiso responden `privacy_forbidden` y no consultan nada |
| Identidad sin verificar bloquea exportar | Nada de sus hilos | Ninguna finalidad exporta filas de identidad. Seguimiento y analítica no cambian nada, y venta no toca sus carritos ni su enlace de pago. Las solicitudes y los encargos con la cuenta de la titular sí se exportan, porque WordPress ya confirmó el correo |
| Separar contabilidad de marketing | El borrado comercial no toca la venta, y al revés | Tras borrar seguimiento siguen el pedido, los mensajes y los avisos de pedido. Tras borrar venta sigue la campaña. Otra persona sintética no cambia (huella sha256 igual) |
| Conservar supresión mínima | Baja sin evidencia | Versión 2 `withdrawn` sin evidencia. Repetir el borrado no duplica la baja |
| Borrado interrumpido dos veces | Sin estado a medias, sin restaurar campañas | Dos fallos simulados al soltar la campaña revierten todo (huella igual). El tercer intento termina, hay una sola baja y la campaña queda cancelada. Repetirlo no restaura nada. `last_reason='privacy_erasure'` permite seguir el trabajo por su ID opaco |
| Venta conserva lo legal | Pedido y anticipo conservados | `orders`, carrito pagado y sus líneas presentes. El carrito sin pedido se borró. Encargo con anticipo: `cipher=''`, `phone_fp` NULL, `customer_id` NULL |
| Retirar un vínculo | Desvincula sin borrar pedidos y deja de usarse | Dos identidades desvinculadas, desafío y `thread_links` retirados, pedido y mensajes presentes. Ninguna exportación de la cuenta devuelve filas del chat y la persona no entra en campañas |
| La baja sobrevive | Volver a escribir no recrea vínculo ni permiso | `ChatStore::identity()` con el mismo número devuelve la misma identidad sin cuenta. Tras la secuencia completa de WordPress (finalidades y después `bsc-chat`), la baja sigue en `withdrawn`. Aunque se forzara de nuevo la cuenta, la audiencia sigue sin incluirla |

## Comandos y resultados

- `php -l` de cada PHP tocado: sin errores. `git diff --check`: limpio. `node docs/chat-bsc/plan/tablero.cjs check`: validación correcta.
- `bash tools/chat-test.sh DAT01`: 12 de 12 casos (4 en memoria y 8 en MySQL), «DAT01 MySQL OK».
- `bash tools/chat-test.sh OPS02 OPS05 WEB05 OPS07 ADM13 ADM19 CAN04`: 7 de 7.
- Suite completa `bash tools/chat-test.sh`: 224 de 234. Las diez que fallan ya fallaban en un worktree limpio de `origin/MVP2` (`babc0a9`):
  - `APP01`–`APP05`: falta `esbuild` en el worktree.
  - `F01`: ganchos `bsc_routine_upload` de `ConsultationPdf`.
  - `BI09`: Pixel.
  - `MKT02`: agenda al comprar.
  - `NEG03`: falta `bsc_current_user_has_bsc_page_access`.
  - `QA03`: firma de pago.

  Ninguna toca los archivos de esta ficha.

## Límites sin verificar

- No hay interfaz. El retiro de vínculos por cuenta se expone como `Module::privacy_unlink()`, y `Privacy.jsx` y la prueba Playwright `bsc-chat-dat01.spec.js` (1366 × 768 y 390 × 844) quedan pendientes.
- No se probó restaurar una copia de seguridad ni volver a aplicar las restricciones antes de habilitar lecturas. Exige un procedimiento de respaldo que el repositorio no tiene.
- No se probó contra la base real ni contra WooCommerce real: el almacén no tiene sentencias sobre tablas de pedidos, lo que se comprueba por inspección en la prueba.
- Las solicitudes de dirección y los encargos se exportan con metadatos (pedido, producto, cantidad, anticipo y fecha), sin descifrar su texto.
- La conservación configurable (plazos por finalidad) y las excepciones autorizadas necesitan decisión del negocio.

## Reversión

Revertir el commit. No hay migraciones ni datos nuevos que deshacer. Las bajas `privacy_erasure` ya escritas son filas válidas de `consents` y deben quedarse.
