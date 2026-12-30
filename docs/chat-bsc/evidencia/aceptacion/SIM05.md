# SIM05 · Evidencia local

## Entorno

MVP2, HEAD 2e98cb7 con cambios locales. PHP 8.2 de Local, PHPRC en `.git/bsc-chat-local/php`. Semilla 42 y reloj fijo en 2026-12-20T12:00:00Z. Playwright usa el controlador PHP en memoria y WordPress mínimo con destinos externos bloqueados.

## Resultado

| Recorrido | Observado |
| --- | --- |
| Cotización | Dos líneas por $80.000 COP mediante QuoteCart con catálogo y almacén efímeros. |
| Precio y stock | El cambio eleva la cotización a $82.000 y exige recotizar. El agotamiento retira la espuma y deja $50.000. |
| Wompi | Rechazo sin asiento. Reintento aprobado con envío por $62.000. Acuse repetido y tardío conservan un asiento y una confirmación. |
| Entrega y devolución | Entrega confirmada y devolución ficticia única. Una segunda devolución se rechaza. |
| Reinicio | Se vacía el canal seleccionado y se conserva el otro canal. |
| Interfaz | Dos recorridos a 1366 × 768 y 390 × 844 completados sin solicitudes externas ni escrituras reales observadas por el doble. |

## Reproducción

Con `BSC_PHP` y `PHPRC` apuntando al PHP 8.2 local y su configuración:

```text
php plugins/bsc-chat/tests/integration/SIM05.php
php plugins/bsc-chat/tests/integration/SIM04.php
php plugins/bsc-chat/tests/integration/Practice.php
npx --no-install playwright test tests/e2e/smoke/bsc-chat-sim05.spec.js --project=desktop --workers=1 --retries=0 --output=.git/bsc-chat-local/play-sim05
```

Las tres suites PHP y la comprobación de sintaxis de los tres archivos PHP modificados pasan. Playwright pasó 2/2. El escenario inicial ya tenía controles de precio y pago. Se añadió la devolución y la cotización mediante el caso de uso real.

## Límites y reversión

La aprobación, el rechazo, la devolución y la entrega son eventos sintéticos. No se verificaron firmas de Wompi, conciliación sobre la base real, WooCommerce completo ni proveedores reales. La suite SALE04 requiere base desechable y no se ejecutó por la restricción de Docker. La prueba de interfaz usa WordPress mínimo y recursos compilados para la prueba. La revisión independiente del límite debe completarse antes de integrar.

Ante regresión, revertir los cambios de SIM05 y recompilar los recursos compartidos. Conservar datos y permisos.

La referencia APP06 pasó 26/26 en desktop sin reintentos después del cambio. No se ejecutó la referencia antes del cambio.

## Verificación de integración

El cotizador está en Application/Simulation/SalesScenario.php. El validador de aislamiento comprueba también QuoteCart y restringe su uso a ese adaptador con catálogo efímero. Se verificaron el orden inverso de productos, agotamiento del único artículo y el ejercicio de WhatsApp con secuencia de pago en texto y un único asiento. Las pruebas no generan cobros ni envíos a clientes.
