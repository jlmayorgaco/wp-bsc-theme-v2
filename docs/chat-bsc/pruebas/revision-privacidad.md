# Revisión de privacidad y autonomía (REV02)

Esta es una revisión independiente de los datos personales que guardan el tema y el chat, y de lo que el bot puede hacer sin que una persona lo apruebe. Cada hallazgo tiene una prueba local que lo confirma o lo descarta. Solo se usan datos sintéticos y nunca se imprimen valores de clientes.

## Cómo repetirla

| Prueba | Comando | Qué mira |
|---|---|---|
| Almacenes del tema en el laboratorio aislado | `powershell -File tools/test-payment-lab.ps1 -Woo tests/privacy-review-integration.php` | Exportación y borrado de WordPress y WooCommerce, AJAX público con centinela, carga automática de opciones, avisos de PHP |
| Sondas del chat sin WordPress | `php tests/privacy-review-probes.php` (con `--strict`, un hallazgo abierto también falla) | Guardias de autonomía que deben seguir existiendo y hallazgos abiertos del chat |
| Matriz de acceso REST del chat | `powershell -File tools/test-payment-lab.ps1 -Suites QA07,SEC01,SEC02,SEC03,SEC05` | Roles sintéticos contra cada ruta `bsc-chat/v1`, con base MySQL desechable |
| Roles y autonomía con el módulo real | `powershell -File tools/test-payment-lab.ps1 -Woo tests/privacy-review-roles-integration.php` | Peticiones REST con sesión y nonce por rol, y un mensaje del bot encolado al bajar el nivel o pausar el canal |

La prueba de integración siembra valores centinela del tipo `rev02c<hex>@example.invalid` en el contacto, el boletín, las creadoras, las bolsas guardadas y las notas del CRM. También crea una cuenta y un pedido sintéticos con cédula. Al terminar quita todo, aunque falle. Lo que muestra de los registros reales son solo conteos.

## Superficie revisada

- **REST del chat.** Todas las rutas pasan por `Routes::prepare`. Una ruta privada exige sesión, nonce, capacidad y ámbito del hilo. Una ruta pública exige guardia propia: sesión web firmada y límite de frecuencia. Los webhooks verifican la firma `X-Hub-Signature-256` antes de leer el lote. La matriz de QA07 cubre las 137 operaciones.
- **REST del tema.** `/wp/v2/users` está retirado y responde 404. `bsc-mcp` exige TLS, ninguna cabecera `Origin` y una credencial propia.
- **AJAX público del tema.** Son 29 manejadores `wp_ajax_nopriv_*` propios. Sin nonce, ninguno devuelve el centinela. La consulta de radicado con un correo ajeno no da ni estado ni datos. Los dos únicos sin nonce que escriben solo revocan un consentimiento: `bsc_ga4_revoke_order_consent` y `bsc_meta_revoke_purchase_consent`.
- **Almacenamiento del chat.** Los mensajes, perfiles, eventos, consentimientos, vínculos y la piel se guardan cifrados (`*_cipher`). Las columnas de texto en claro guardan texto redactado (`autonomy_examples`, `corpus_cases`, `knowledge_gaps`) o plantillas del equipo.
- **Opciones del tema.** Las listas con correo no se cargan en cada petición. Tienen retención de 730 días (formularios) o de 14 días (bolsas guardadas).
- **Analítica.** GA4 recibe `client_id` y totales, sin datos personales. Meta CAPI recibe IP, agente, `_fbp` y `_fbc`, y solo con consentimiento.
- **Registros de PHP.** Los avisos del tema por fallo de correo son textos fijos. Wompi, GA4 y Meta registran solo identificadores técnicos.

## Hallazgos

| ID | Riesgo | Evidencia | Estado |
|---|---|---|---|
| REV02-T1 | Alto | Ni «Exportar» ni «Borrar datos personales» de WordPress veían el contacto, el boletín, las creadoras ni las bolsas guardadas. Antes del cambio fallan 2 aserciones de `privacy-review-integration.php` | Corregido en `inc/privacy-data.php` |
| REV02-T2 | Medio | Las notas libres del CRM (`bsc_growth_customer_notes`) no tenían exportación ni borrado. Antes del cambio falla 1 aserción | Corregido: claves `user-<id>` y `email-<md5>` |
| REV02-T3 | Alto | La cédula del checkout (`_billing_cedula` en el pedido y `billing_cedula` en la cuenta) quedaba fuera de la exportación y sobrevivía al borrado y a la anonimización de WooCommerce. Antes del cambio fallan 3 aserciones | Corregido con los filtros de privacidad de WooCommerce |
| REV02-C1 | Medio | `PrivacyEraser::register_retention()` no tiene llamador. Los mensajes y eventos del chat, cifrados, se guardan sin plazo | Abierto. Exige decidir el plazo de conservación |
| REV02-C2 | Medio | Con el módulo apagado, `privacy_exporters` y `privacy_erasers` no hacen nada (`Module.php:1694,1763`), aunque las tablas sigan guardadas | Abierto. Para atenderlo con el módulo apagado hace falta la clave de cifrado |
| REV02-C3 | Medio | El borrado del chat busca la cuenta por correo (`PrivacyStore.php:320`). Las identidades de WhatsApp o Instagram sin cuenta no se alcanzan por correo | Abierto. DAT01 (#410) agrega finalidades, pero no este caso |
| REV02-A1 | Bajo | Al enviar, un mensaje del bot se aprueba sin volver a mirar el nivel (`Module.php:3422`). Bajar el nivel no retira lo que ya estaba en cola; la pausa del canal sí lo retira | Abierto. Documentado |
| REV02-A2 | Medio | El cierre de compra automático usa `AutonomyLevel::Drafted` por banderas y ajustes publicados, sin el umbral de aceptación (`Module.php:6686`). La pantalla de autonomía no lo muestra | Abierto. Decisión de producto |
| REV02-E1 | Bajo (entorno) | En `bsc.local`, un gancho de correo fuera del repositorio registra el asunto descartado, que incluye el nombre de quien escribe al contacto. Se detectó 1 línea con el centinela; no se leyó el gancho | Fuera del repositorio. Revisar ese gancho local |
| REV02-N1 | Bajo | `Privacy_list` y `Privacy_withdraw` están declaradas (y en la matriz de QA07), pero `Module.php` no conecta `PrivacyController`: responden 404 a todos, también a supervisión. No hay fuga; la retirada por esta vía no existe | Abierto. Exige `Module.php`, que hoy modifica el PR #444 (que tampoco la conecta) |
| REV02-D1 | — | Reembolsos, cupones de campaña automáticos, escritura de puntos y envío comercial sin consentimiento | Descartado. Las guardias quedan fijadas en `privacy-review-probes.php` |

## Límite de las líneas citadas

Las líneas de `Module.php` y `PrivacyStore.php` de la tabla son de la revisión inicial. `php tests/privacy-review-probes.php` imprime la ubicación vigente.
