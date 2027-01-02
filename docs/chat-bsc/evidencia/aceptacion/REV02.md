# REV02 · Revisión independiente de privacidad y autonomía

- **Base:** `babc0a9` (MVP2), rama `ticket/REV02-privacidad-autonomia`.
- **Entorno:** WordPress local `bsc.local` (PHP 8.2, WooCommerce con HPOS). Las suites del chat corren sobre MySQL desechable en Docker.
- **Aislamiento:** correo bloqueado con `pre_wp_mail` y red bloqueada con `pre_http_request`. Datos sintéticos con centinelas aleatorios del tipo `rev02c<hex>@example.invalid`.
- **Lo que se muestra de datos reales:** solo conteos.

El inventario completo y la tabla de hallazgos están en [revision-privacidad.md](../../pruebas/revision-privacidad.md).

## Resultado inicial (antes del cambio)

- `bash tools/chat-test.sh QA07 SEC01 SEC02 SEC03 SEC05`: pasan 5 de 5. La matriz REST del chat no tiene fugas conocidas.
- `privacy-review-integration.php`, con `inc/privacy-data.php` tal como está en la base: **6 FAIL**.
  - Faltan los exportadores y borradores del contacto, el boletín, las creadoras y las bolsas guardadas: 2 FAIL.
  - Faltan los de las notas del CRM: 1 FAIL.
  - La cédula no se exporta, no se borra de la cuenta y no se anonimiza en el pedido: 3 FAIL.
  - El resto pasa: AJAX público, carga automática y avisos de PHP.

## Cambio

| Archivo | Cambio |
|---|---|
| `inc/privacy-data.php` | Agrega exportadores y borradores de WordPress para `bsc_contact_messages`, `bsc_newsletter_subscribers`, `bsc_creator_applications`, `bsc_abandoned_carts` y `bsc_growth_customer_notes`. Cada fila coincide solo por su propio correo, sin distinguir mayúsculas. Escribe bajo el mismo bloqueo que los formularios y las bolsas, y nunca carga la opción en cada petición. Si no consigue el bloqueo, informa `items_retained` y pide repetir. Agrega también los filtros de privacidad de WooCommerce para `_billing_cedula` (pedido) y `billing_cedula`/`_billing_cedula` (cuenta). |
| `tests/privacy-review-integration.php` (nuevo) | 22 aserciones contra WordPress local con valores centinela. Limpia todo aunque falle (`finally` y función de cierre), y elimina el pedido con `delete( true )`. |
| `tests/privacy-review-probes.php` (nuevo) | Sondas sin WordPress. 6 guardias de autonomía que fallan si desaparecen y 5 hallazgos abiertos que se imprimen como CONFIRMADO o DESCARTADO. |
| `docs/chat-bsc/pruebas/revision-privacidad.md` (nuevo) | Inventario, superficie revisada y tabla de hallazgos. |

No se tocaron archivos del chat (`plugins/bsc-chat`) ni archivos de los PR abiertos #405, #409, #410, #411 y #412.

## Criterios

| Criterio | Esperado | Observado |
|---|---|---|
| Acceso directo a REST frente a controles visibles, lectoras, asesoras y supervisión | Sin permiso no se lee nada; el permiso se exige antes de validar el cuerpo o el objeto | QA07 y SEC01, SEC02, SEC03 y SEC05: 5 de 5. `/wp/v2/users` responde 404. Los 29 manejadores AJAX públicos del tema, sin nonce, no devuelven el centinela. La consulta de radicado con un correo ajeno no da estado. |
| Cero texto privado en trazas, prompts o exportaciones indebidas | Los avisos de PHP no llevan correo, nombre, teléfono ni mensaje. Una exportación no trae datos de otra persona | Los 2 avisos del tema por fallo de correo son textos fijos (PASS). Exportar a la persona centinela trae 4 registros y las 2 notas del CRM, y nada de la otra persona (PASS). Una línea del entorno local (REV02-E1, fuera del repositorio) sí registra el nombre en el asunto. |
| Una fuga o acción fuera de alcance bloquea el paso; solo IDs sintéticos en el informe | Las guardias fallan si desaparecen | `privacy-review-probes.php` cubre seis guardias. El chat no emite reembolsos fuera de la simulación. Los cupones de campaña automáticos no están conectados. Solo 4 intenciones admiten respuesta automática. Al enviar, solo la finalidad de servicio cuenta como permitida. Un mensaje comercial pasa por `CommercialDeliveryGuard`. Hay un único lector de banderas. Resultado: 6 PASS. En el informe solo hay centinelas e IDs de hallazgo. |
| Repetir desde estado limpio y tras interrupción, sin efectos duplicados | Borrar dos veces no cambia nada. Una salida a mitad de la prueba limpia igual | Borrar de nuevo informa «nada que quitar» en los 4 almacenes (PASS). Las filas de otra persona quedan intactas (PASS). La función de cierre limpia aunque un manejador termine el proceso; se comprobó con un manejador de un plugin de terceros que salía sin `wp_die`. Después, la prueba se limitó a los manejadores del tema. Al final no queda ninguna fila, nota, cuenta ni pedido centinela (PASS). |

## Comandos y resultados

- `php -l` de `inc/privacy-data.php` y de las dos pruebas: sin errores.
- `privacy-review-integration.php` (con `rt2.sh`): 22 PASS, `EXIT=0`. Sin el cambio: 6 FAIL.
- `php tests/privacy-review-probes.php`: `Guardias fallidas: 0. Hallazgos abiertos: 5`, salida 0. Con `--strict`, salida 1.
- Sin regresiones en `public-forms-integration.php`, `privacy-policy-page-integration.php` y `cart-recovery-integration.php`: `EXIT=0`.
- `bash tools/chat-test.sh QA07 SEC05` después del cambio: 2 de 2.
- `node tools/check-css-build-sync.js`, `check-inline-styles.js`, `check-mojibake.js` y `check-js-syntax.js`: 0.
- `node docs/chat-bsc/plan/tablero.cjs check`: validación correcta.
- `git diff --check`: limpio.
- `npm run check` no se ejecutó en el árbol de trabajo: compila la app y el CSS y necesita `node_modules` propios. Este cambio no toca Sass, JS ni la app.

Conteos informativos sobre los registros locales: 51 archivos, 26 385 líneas, 23 con forma de correo o de celular. Hay 1 opción `bsc_*` autocargada con forma de correo. No se imprimió ningún valor.

## Límites sin verificar

- No se probó contra producción ni con proveedores reales. No se envió ningún correo ni mensaje.
- Los hallazgos C1, C2, C3, A1 y A2 quedan documentados con su sonda, sin corregir. C1 exige decidir el plazo de conservación del chat. C2 exige la clave de cifrado con el módulo apagado. C3 exige decidir cómo se identifica a una persona sin cuenta. A2 es una decisión de producto sobre el cierre automático.
- REV02-E1 viene de un gancho local fuera del repositorio, que no se leyó.
- No se revisó en detalle qué opción `bsc_*` autocargada tiene forma de correo; puede ser una dirección de configuración.
- No se repitió la exportación ni el borrado en producción. Allí conviene probar con una solicitud real de una persona del equipo.

## Reversión

Quitar el bloque REV02 de `inc/privacy-data.php`. Se pierden los exportadores, los borradores y los filtros de la cédula, y no cambia ningún dato guardado. Las pruebas y la documentación son archivos nuevos y se pueden quitar sin efecto. Lo ya borrado por una solicitud de privacidad no vuelve: así funciona un borrado de WordPress.

## Segunda entrega: laboratorio aislado, roles y mensaje encolado

Base `1ccde6a`, Windows 11, PHP 8.2.29, MySQL 8.0.35 temporal en `127.0.0.1:39519`, WooCommerce 11.1.2. Sustituye a `bsc.local`, que no se usó. No cambia código de producción propio de esta ficha. **La ficha sigue abierta.**

| Archivo | Cambio |
|---|---|
| `tests/privacy-review-integration.php` | Arranca en el laboratorio; las mismas 22 aserciones. |
| `tests/privacy-review-roles-integration.php` (nuevo) | Módulo real en simulación: anónima, clienta, lectora, asesora y supervisión contra las mismas rutas, y un mensaje del bot ya encolado. |

### Comandos y resultados

- `privacy-review-integration`: 22 de 22, con y sin HPOS. Los registros que cuenta son los del laboratorio, no los de un sitio.
- `privacy-review-roles-integration`: 55 de 55, con y sin HPOS.
- `php tests/privacy-review-probes.php`: 6 guardias en verde y 5 hallazgos abiertos.
- `QA07`, `SEC01`, `SEC02`, `SEC03` y `SEC05`: en verde dentro de la batería completa.
- Batería completa del chat en el laboratorio (`-Suites` con los 248 identificadores de `tests/unit` y `tests/integration`): 243 en verde y 5 en rojo. `ADM18`, `MKT02`, `NEG03`, `QA04` y `WA13` fallan con el mismo mensaje en una copia limpia de la base. `QA04` exige Docker; `WA13` busca WooCommerce en una ruta relativa al sitio y pasa desde una copia colocada como tema.

### Observado por rol

| Ruta | Anónima | Clienta | Lectora | Asesora responsable | Supervisión |
|---|---|---|---|---|---|
| Historial sin responsable | — | — | 200 | — | — |
| Historial con responsable | 401 | 403 | 403 | 200 | 200 |
| Bandeja | 401 | 403 | 200 sin el texto ajeno | 200 | 200 |
| Notas | 401 | 403 | 403 | 200 | 403 |
| Consentimientos | 404 | 404 | 404 | 404 | 404 (REV02-N1) |
| Autonomía y salud | 401 | 403 | 403 | 403 | 200 |

«—»: no probado. Las respuestas rechazadas no llevan el texto, la nota ni el teléfono centinela. Las escrituras rechazadas (responder, pausar, cambiar autonomía) no cambian hilos, mensajes ni pausas.

### Autonomía con un mensaje en cola

- Bajar `greeting` a sugerencia **no** retira el mensaje del bot ya encolado: sale por el transporte de prueba (REV02-A1 confirmado por conducta).
- Pausar el canal lo retiene, también al repetir el trabajo.

### Criterios

| Criterio | Estado |
|---|---|
| Acceso directo a REST frente a controles visibles, lectoras, asesoras y supervisión | REST por rol cumplido en local. **Abierto**: no se compararon los controles visibles en un navegador |
| Cualquier fuga o acción fuera de alcance bloquea el paso | **Abierto**: REV02-A1 es una acción posterior a retirar la autonomía. C1, C2, C3 y A2 siguen sin decisión; N1 espera `Module.php` |
| Repetir desde estado limpio y tras interrupción | Cumplido en local: cada laboratorio parte de cero y repetir el trabajo interrumpido no envía |
| Verificación de la ficha: `npm run check` | **Abierto**: no se ejecutó |

### Reversión

Quitar la prueba nueva y devolver el arranque anterior de `privacy-review-integration.php`. No hay datos ni migraciones.
