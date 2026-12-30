# Venta integral · verificación local en MVP2

[Plan por prioridad](../../plan/VENTA-INTEGRAL.md) · [Índice de fichas](../../plan/INDICE.md) · [Tablero](../../plan/README.md) · [Abrir práctica](../../PROBAR-LOCAL.md)

Corte del 21 de diciembre de 2026 sobre la copia de trabajo de `MVP2`, base `2e98cb7`. Tres agentes Luna trabajaron en paralelo por áreas y la integración revisó el código, reprodujo fallos y repitió pruebas. El tablero es la referencia actual para asignaciones. Esta página registra una entrega local, sin permiso de lanzamiento.

## Qué se verificó

| Recorrido | Pruebas y resultado |
|---|---|
| Identidad y privacidad | [VT01](VT01.md) y [VT09](VT09.md). Confirmación por correo, destinatario limitado, revocación, limpieza y validación al leer pedidos. Se corrigió la mezcla de propietarios históricos al vencer una verificación. CX04 volvió a pasar con 54 comprobaciones. El plazo de acceso de 24 horas es una decisión interna de BSC independiente de la ventana para escribir por Meta. |
| Venta conversacional | [VT02](VT02.md) y [VT03](VT03.md). Selección múltiple desde opciones efectivamente entregadas, cantidades y errores de escritura. Pregunta, negación, ambigüedad o selección caducada no deben cambiar el carrito. Se corrigió además la pérdida de intención en memoria ante texto combinado con correo. |
| Invitada y cuenta existente | [VT04](VT04.md), [VT05](VT05.md) y [VT10](VT10.md). Consentimiento para la modalidad de facturación, dirección guardada o modificada, datos fiscales separados, alta voluntaria después del pago y bloqueo de cuentas privilegiadas. Se corrigió la lectura simultánea de dos pedidos del mismo correo y una bienvenida imprevista del tema. |
| Pago y cupón | [VT06](VT06.md), [VT07](VT07.md) y [VT13](VT13.md). Revalidación al entregar el enlace, reintento limitado a la reserva vigente y control del último uso del cupón. Se corrigió el doble cómputo de la reserva propia en WooCommerce. No se acepta un pantallazo como prueba de pago. |
| Práctica y operación | [VT08](VT08.md), [SIM03](SIM03.md), [QA08](QA08.md), [CAN06](CAN06.md), [CX09](CX09.md) y [TAL05](TAL05.md). Separación de demo y tienda, recuperación del borrador en la pestaña, comportamiento por canal, taller y atención. Se corrigió el solapamiento del nombre con el botón de siguiente chat y el recorte de un filtro. |

## Cierre de la práctica

[SIM04](SIM04.md) añadió cambios entre hilos con actividad nueva, historial reducido a datos sintéticos, reloj controlable y acuses invertidos. Se cerró la demostración ante un 403 exclusivo de la práctica y se comprobó que la asesora puede recibir un mensaje de WhatsApp desde la vista de Instagram. Las 15 pruebas específicas de roles pasaron en los tres proyectos de Playwright.

En una repetición de conjunto, una lectura tardía intentó escribir en la entrada del proceso PHP de prueba ya cerrado. La limpieza ahora espera la cola en curso, cierra la entrada y verifica el código de salida del proceso. Se repitieron los tres recorridos de VT08 tres veces, con nueve éxitos. En la última ejecución conjunta pasaron **96 de 96** pruebas de navegador con tres trabajadores y sin reintentos. El comando de reproducción incluye la bolsa de APP06 y emplea el proyecto de escritorio con casos que ajustan el tamaño a móvil. Las cifras siguientes corresponden también a verificaciones parciales de los mismos casos.

## Pruebas repetibles

Usar PHP 8.2 con las extensiones de [la guía local](../../PROBAR-LOCAL.md), base desechable para las suites SQL y la instalación local de WordPress para sus recursos. No usar la base de la tienda para el lanzador SQL. En Windows se puede ejecutar cada ID por separado con `php plugins/bsc-chat/tests/run.php WA01`. Las familias se solapan. No sumar los recuentos para inferir cobertura.

```sh
node docs/chat-bsc/plan/tablero.cjs check
node docs/chat-bsc/plan/tablero.cjs resumen
php plugins/bsc-chat/tests/mocks.php
php tests/wompi-reconciliation.php
bash tools/chat-test.sh WA01 WA02 WA03 WA04 WA05 WA06 WA07 WA09 WA10 WA11 WA12 WA13 WA14
bash tools/chat-test.sh SALE05 SALE06 IA12 CX04 CAN04 SIM01 SIM02 SIM04 SIM08 SIM09
npx --no-install playwright test tests/e2e/smoke/bsc-chat-app02.spec.js tests/e2e/smoke/bsc-chat-app06.spec.js tests/e2e/smoke/bsc-chat-ux10.spec.js tests/e2e/smoke/bsc-chat-sim03.spec.js tests/e2e/smoke/bsc-chat-sim04.spec.js tests/e2e/smoke/bsc-chat-sim09.spec.js tests/e2e/smoke/bsc-chat-qa08.spec.js --project=desktop --workers=3 --retries=0
npx --no-install playwright test tests/e2e/smoke/bsc-chat-sim04.spec.js --workers=2 --retries=0
npx --no-install playwright test tests/e2e/smoke/bsc-chat-qa08.spec.js --workers=1 --retries=0
node tools/check-chat-contracts.cjs --strict
node tools/build-bsc-chat-copy.cjs --check
node tools/check-chat-assets.cjs --allow-untracked
git diff --check
```

- Se ejecutaron 224 de 224 suites con identificador de letras y dos dígitos en `tests/unit` y `tests/integration` del módulo. Después se añadió WA14 y se repitieron las pruebas afectadas. El lanzador de conectores dio 27/27 y la regresión independiente de Wompi pasó 105 comprobaciones. El resto del tema y las combinaciones de todas las extensiones quedan fuera de ese recuento.
- APP02, UX10, SIM03 y SIM09 dieron 63/63 en Chromium. QA08 dio 6/6 en tres proyectos y dos tamaños explícitos. [Escritorio](../../../../tests/e2e/fixtures/bsc-chat-visual/desktop-hilo.png) y [móvil](../../../../tests/e2e/fixtures/bsc-chat-visual/mobile-hilo.png) se inspeccionaron visualmente. El servidor REST de la bandeja usa datos de ejemplo. La práctica ejecuta su controlador PHP en memoria.
- Se reprodujeron por separado compras locales con WooCommerce HPOS, un producto de prueba, cupón del 10 % de un solo uso y claves de ensayo ficticias. Hubo un descuento de $5.000 y total de $63.000 COP. En cada caso se generó una URL de Wompi sin abrirla, el segundo intento devolvió `cart_conflict` y quedó un pedido. Una prueba usó invitada y otra dos direcciones distintas. Una tercera comprobación de alta voluntaria se describe en [VT10](VT10.md). El ensayo manual usó tablas temporales, copias para subconsultas de MySQL y adaptadores simulados. WA13 ejercita aparte la contención por cupón.
- Contratos de API sin divergencias en 134 operaciones, incluidas cuatro de webhook. Las dos páginas privadas de verificación son rutas HTML de WordPress ajenas a REST. Los archivos de interfaz compilados coinciden en el árbol de trabajo. La comprobación estricta de Git detecta fuentes nuevas sin seguimiento y cambios sin confirmar. No publicar desde una copia limpia hasta incluir fuentes, pruebas, documentos y artefactos en la revisión de entrega.

## Decisión de salida

El diagnóstico de WordPress dio `service_ok=true` en simulación. WhatsApp, Instagram y Web siguen sin verificación externa. DeepSeek, visión y voz estaban inactivos. No se hicieron cobros, campañas, correos ni envíos reales. Las banderas nuevas de identidad, invitada y perfil quedan apagadas por defecto. [Activación y reversión](../../operacion/gestor-compras.md#identidad-y-facturación-en-whatsapp).

Quedan ocho fichas de la ampliación comercial. [VT11](../../plan/tickets/VT11.md) cubre puntos, [VT12](../../plan/tickets/VT12.md) imágenes en Instagram y Web, [VT14](../../plan/tickets/VT14.md) y [VT15](../../plan/tickets/VT15.md) incidencias y plazos, [VT16](../../plan/tickets/VT16.md) y [VT17](../../plan/tickets/VT17.md) campañas y atribución, [VT18](../../plan/tickets/VT18.md) cortes de proveedor y [VT19](../../plan/tickets/VT19.md) facturación y correo. El plan también conserva las dependencias operativas anteriores.

El piloto requiere verificar permisos, plantillas, firma y recepción de webhooks, pruebas de pago y reversión, correo, facturador, guía de transporte, funcionamiento de cron, consentimiento y restauración. Validar los [requisitos externos](../../operacion/preflight-salida.md) en una copia autorizada antes de habilitar cada canal.
