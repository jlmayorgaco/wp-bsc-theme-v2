# SIM04 · Evidencia local

## Entorno

- MVP2, HEAD 2e98cb7 con cambios locales. PHP 8.2.27 y PHPRC de `.git/bsc-chat-local/php`.
- Playwright usa WordPress mínimo, tienda doble, controlador PHP real en memoria y destinos externos bloqueados.
- Semilla 42 y reloj virtual controlado. El bundle de prueba se compila en memoria.

## Recorridos

| Caso | Resultado observado |
| --- | --- |
| Roles y privacidad | Clienta escribe mientras la asesora consulta. La asesora toma el hilo, agrega una nota y devuelve al bot. La clienta no recibe la nota. Exportación limitada a campos sintéticos de eventos. |
| Compra y reloj | Cuenta verificada, cotización, autorización, dirección guardada, resumen y Wompi de prueba. Pago único, inversión de acuses, avance 24 horas, pausa y reinicio confirmado. |
| Canales | Se añadió un caso para la llegada de WhatsApp mientras la asesora consulta Instagram y el acceso al hilo recibido. Pendiente de la corrida final. |
| Interfaz | Recorridos a 390 × 844 y 1366 × 768. El caso de sondeo verificó la pausa con documento oculto; la prueba del 403 necesita aislar el doble del control global. |

Luna ventas implementó las vistas y Luna identidad amplió la regresión del controlador. Integración añadió el historial por rol, los contadores por canal y la inversión de acuses con el reductor de entregas del producto. El reloj avanza únicamente en la ejecución de prueba y se pausa al ocultar la pestaña. El historial de supervisión exporta solo seis campos permitidos por evento. La repetición con la misma semilla produjo el mismo JSON en dos ejecuciones.

La primera verificación ampliada detectó una carrera entre el cierre global del panel y el aviso de permiso de la práctica. Se corrigió el cierre ante pérdida de permiso y se probó una respuesta 403 limitada a la práctica. Se exige borrar la sesión, detener las lecturas periódicas y volver a pedir la vista autorizada. La prueba de canales exige que el contador entrante sea positivo antes de abrir WhatsApp desde Instagram. Las 15 ejecuciones de Playwright pasaron en los tres proyectos, sin reintentos, incluidos teclado, reloj, entrega invertida, recuperación y privacidad.

## Reproducción

```text
npx --no-install playwright test tests/e2e/smoke/bsc-chat-sim04.spec.js --workers=1 --retries=0
php plugins/bsc-chat/tests/run.php SIM04
php plugins/bsc-chat/tests/run.php APP02
npx --no-install playwright test tests/e2e/smoke/bsc-chat-app02.spec.js --project=desktop --workers=1 --retries=0
```

Definir `BSC_PHP` y `PHPRC` según el entorno anterior. Se reconstruyó el paquete y se repitieron con éxito APP02, APP03, SIM01, SIM02, SIM04, SIM08, SIM09 y WA06 con PHP.

## Límites y reversión

El reloj manual y los acuses invertidos actúan en el mundo sintético. Una prueba con Meta y una instalación completa de WordPress requieren otra evidencia. Ante regresión, restaurar los componentes afectados y recompilar los recursos compartidos, conservando datos y permisos.
