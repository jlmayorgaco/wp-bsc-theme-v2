# MKT16 · Evidencia local

Issue #242. Base: MVP2, `7c74ea58`. Estado: **parcial**. No hay motor de descuento ni conexión del contexto de campaña al asistente.

## Pasos

1. `php plugins/bsc-chat/tests/integration/MKT16.php`
2. Tras recompilar: `npx --no-install playwright test tests/e2e/smoke/bsc-chat-mkt16.spec.js --workers=1 --retries=0`

## Esperado y observado

La revisión encontró que, sin motor de descuento, una oferta vigente se cotizaba a precio pleno. Corregido. El lanzador externo informa después `MKT16` y contratos en verde, sin salida adjunta (la sesión de implementación no ejecuta comandos). **`MKT13.php`, modificada por este cambio, no tiene resultado.** Informa además 64 pruebas de Playwright pasadas, sin desglose por archivo.

Esperado:

- Plantilla idéntica: `exists`. Mismo nombre con otro texto, idioma, variables, categoría o borrador: `conflict`.
- La respuesta se asocia por mensaje, identidad y versión; otra identidad u otro mensaje no ven la oferta. Un envío sin identidad no vale para quien sí la tiene, y al revés.
- Campaña con oferta y sin motor, o motor que no puede aplicar: `offer_not_applicable`, sin precio normal. Sin motor ni siquiera se arma la cotización.
- Campaña sin oferta: cotiza a precio vigente.
- Sin stock, vencida o con versión cambiada no se cobra.
- La interfaz rechaza `[[ ]]`, `{{ }}` y el texto sin BAJA, y explica el bloqueo por plantilla.

## Integración pendiente

- `CampaignContext` no se construye en `Module`. Quien lo conecte debe pasar `$apply`: `fn( string $thread_id, mixed $cart, array $context ): mixed` (cotización con descuento, o null). **Sin `$apply` ninguna campaña con oferta se cotiza.**
- **Cambio de comportamiento en `MKT13.php`:** sus casos con oferta esperaban una cotización sin motor. Ahora usan un motor simulado que autoriza y devuelve la cotización sin tocarla, y siguen comprobando que la clase no calcula descuentos.
- Las filas de `$deliveries` necesitan `identity` cuando quien llama la pasa, y `message` cuando se informa el mensaje contestado. `version` y `current_version` solo se comparan si la fila trae `current_version`.
- `SubmitTemplate` no tiene transporte conectado y nadie llama `link_campaign`.

## Reversión

Revertir el cambio. No hay datos nuevos.
