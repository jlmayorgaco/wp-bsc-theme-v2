# CRM04 · Evidencia local

Estado: **parcial**. Requiere revisión independiente.

Versión: base `7c74ea58` más los cambios del lote sin confirmar. Resultado informado por la revisión posterior a la corrección para identidades sin cuenta: el lanzador vuelve a dar `CRM04 OK` (sin salida ni versión de PHP adjuntas).

## Cambio

Desvincular WhatsApp (`WhatsAppIdentityStore::unlink`) quitaba la cuenta de la identidad, pero dejaba activos los vínculos entre canales (`bsc_chat_thread_links`). Ahora los revoca y les quita la cuenta en la misma transacción, igual que el borrado de privacidad, **también si la identidad no tiene cuenta** (vínculo por código, verificación vencida o desvinculación anterior a este cambio, al repetir la orden).

## Criterio y prueba

| Criterio | Prueba | Alcance |
| --- | --- | --- |
| Desvincular | `tests/integration/CRM04.php` | Almacén y transacción reales sobre `wpdb` falso: éxito con y sin cuenta, fallo con reversión en ambos, reintento, versión vieja y otro equipo. No ejecuta SQL |
| Desvincular sobre MySQL | `tests/integration/WA09.php` | **Sin ejecutar**, no cuenta como prueba. Vínculo por código sin cuenta, con cuenta y de otra identidad intacto; `revoked_at`, `customer_id` nulo y fecha conservada al repetir. Necesita MySQL desechable |

## Sin verificar o pendiente

- Dos canales solo con identidad verificada, vista previa sin acceso y notas internas fuera de chat, prompt y segmentación: no se cambiaron ni se añadieron pruebas. Deben repetirse `CRM01`, `ADM09`, `ADM10` y `ADM19`.
- La ficha del asesor (`CustomerTab`) es de solo lectura: no hay botón ni ruta para desvincular desde ella.
- Falta `tests/e2e/smoke/bsc-chat-crm04.spec.js` y la revisión en 1366 × 768 y 390 × 844.
- Decisión de negocio: un vínculo revocado no revive al volver a verificar la identidad. Falta confirmar que así se quiere.

- Quien desvinculó antes de este cambio conserva el vínculo hasta que repita la orden; no hay limpieza retroactiva.
- La renovación de una verificación vencida (`issue`) no retira vínculos; solo lo hacen la desvinculación y el borrado de privacidad.

## Reversión

Restaurar `WhatsAppIdentityStore.php`. Los vínculos ya revocados no se restauran solos; conservarlos revocados es el lado seguro. La desvinculación requiere la tabla de la migración 018 aplicada antes de integrar.
