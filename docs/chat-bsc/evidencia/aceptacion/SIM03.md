# SIM03 · Evidencia local

## Entorno

- Rama MVP2, HEAD 2e98cb7 y cambios locales sin confirmar.
- PHP 8.2.27 con PHPRC de `.git/bsc-chat-local/php`.
- Playwright con Chromium local, proyecto WordPress mínimo y controlador de simulación PHP real en memoria. La tienda se sustituye por un doble y se bloquea todo destino externo.
- Semilla predeterminada 42. SIM03 congela el reloj al iniciar cada proceso y permite avanzar el desplazamiento para probar caducidad.

## Resultados

| Recorrido | Observado |
| --- | --- |
| 320 × 740, 390 × 844 y 1366 × 768 | Selector accesible por teclado, indicador de demostración, Practicar, cancelación y confirmación de reemplazo, salida en un paso. El modo de la cabecera muestra Simulación durante la demo. |
| Hilo A y borrador | Se recuperan la URL del hilo y el borrador al salir sin recargar. El texto no aparece en las peticiones de demo ni en almacenamiento local o de sesión. Al recargar se pierde el borrador en memoria, según el comportamiento de la aplicación. |
| Acuse pendiente | Salir mientras queda pendiente la respuesta de una acción de práctica no produce escrituras en la tienda. |
| Caducidad y permiso retirado | La caducidad se anuncia sin leer la tienda hasta elegir volver. Un 403 cierra la demo y devuelve la vista autorizada. |
| Ocho secciones y aislamiento | SIM09 verifica navegación, vuelta a tienda, respuesta tardía, cambio de persona y ausencia de tráfico externo. |

## Reproducción

Definir `BSC_PHP` y `PHPRC` como en el entorno anterior y ejecutar

```text
npx --no-install playwright test tests/e2e/smoke/bsc-chat-sim03.spec.js --workers=1 --retries=0
npx --no-install playwright test tests/e2e/smoke/bsc-chat-sim09.spec.js --project=desktop --workers=1 --retries=0
npx --no-install playwright test tests/e2e/smoke/bsc-chat-app03.spec.js --project=desktop --workers=1 --retries=0
php plugins/bsc-chat/tests/run.php APP03
node docs/chat-bsc/plan/tablero.cjs check
git diff --check
```

SIM03 obtuvo 21 aprobadas en 41,2 s. Integración repitió SIM03 y SIM09 en desktop con el último caso de reemplazo y obtuvo 22 aprobadas en 59,6 s. APP03 obtuvo 28 aprobadas en 38,0 s y la suite PHP respondió `APP03 OK`. El tablero validó 322 fichas y el chequeo de diferencias terminó sin errores, con avisos de finales de línea.

La primera ejecución detectó una aserción incorrecta del test sobre el indicador de modo y otra sobre las lecturas de hilo por POST. Se ajustaron ambas y se repitieron las pruebas.

## Límites y reversión

No se verificaron una instalación WordPress completa ni proveedores reales. La interfaz se compiló en memoria desde las fuentes. Para revertir, restaurar el componente afectado y recompilar el bundle compartido, conservando datos y permisos.
