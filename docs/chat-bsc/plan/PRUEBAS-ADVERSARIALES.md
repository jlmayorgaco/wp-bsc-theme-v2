# Pruebas adversariales de experiencia y negocio

Tres agentes distintos actuaron como [clienta](../evidencia/USABILIDAD-CLIENTA.md), [asesora](../evidencia/USABILIDAD-OPERARIA.md) y [supervisora](../evidencia/USABILIDAD-SUPERVISION.md). Los informes incluyen método, pasos, casos positivos, límites y condiciones de aceptación. Se ejecutaron con datos ficticios. Los ensayos no sustituyen el piloto observado con personas ni una prueba de producción.

## Revisión tras la unificación de la interfaz

En el corte posterior se informaron 242 pruebas de navegador en el proyecto desktop, con anchos móviles en la suite, y seis suites PHP (APP01–05 y MVP01). Se ejercitó el menú de las ocho áreas, navegación, permisos, borradores al volver y recuperación de una reanudación. Una medición de 30 cambios de informe con API ficticia dio una mediana de 33 ms. Estos resultados son locales. No sumarlos al corte inicial ni usarlos como evidencia de producción.

La prueba de navegación cubre parte de OPE-5. SUP-1 y SUP-2 tienen cambios en la cabecera y hay una regresión APP01 para el acuse perdido. El modo de cabecera toma el estado del servidor. Repetir MSG01, SUP01, SUP02 y SIM03 con revocación, respuesta parcial y cambio de ámbito antes de cerrarlos. Ver [matriz de continuidad](ENTREGA.md).

## Repetición al preparar el relevo

Se ejecutaron los tres programas de la sección «Cómo repetir» con datos ficticios, PHP 8.2 y Chromium local sobre el árbol de trabajo. Para el inventario de clienta se omitió `--exigir`. Que el programa haya terminado no significa que los casos estén aprobados. Este conjunto de 29 observaciones es independiente de las 80 frases mencionadas en el informe de Claude.

| Recorrido | Resultado de esta ejecución | Próxima verificación |
|---|---|---|
| Clienta | **12 de 29 conformes**. Fallaron cinco comprobaciones de confirmación o edición, tres bajas, tres negaciones comerciales, dos de presupuesto o varias líneas, una de pedido, una de tema y dos vistas del enlace | VENTA01–04, VENTA06–07, BAJA01 e IA34. Repetir con `--exigir` como criterio de salida. |
| Asesora | La carga anterior de la bolsa se canceló sin mezcla. El texto A2 quedó visible y volvió intacto. La nota produjo un solo efecto privado tras reintento. Atrás conservó el texto de cuatro líneas | Repetir con dos identidades y confirmar revocación antes de cerrar BOL01 y MSG01 |
| Asesora · pendiente | En otro hilo Enviar apareció activo, sin envío ni aviso. El enlace decía enviado pese a estado pendiente. Al cancelar Resolver y volver de Inicio el foco quedó en el documento | MSG01, CNX07 y UX02. La altura de historial fue 121 px en 390 × 570 con texto multilínea. Comprobar teclado real. |
| Supervisión | SUP-1 reconoció WhatsApp activo y desactivó reintento. SUP-2 ocultó el mando y no hizo escrituras. SUP-5 bloqueó prueba apagada y SUP-6 conservó las diferencias de datos | SUP01 aún necesita consulta posterior fallida y revocación durante la acción |
| Supervisión · pendiente | SUP-3 anunció «todos» con cambios solo en WhatsApp e Instagram. SUP-4 publicó sin ensayo con el doble REST. SUP-7 mostró «Supervisado» al obtener una respuesta de prueba | SUP02, IA28 y SIM03. Comprobar separación visual y autorización en PHP. |
| Simulador documental | En cada uno de los tres anchos se comprobaron 63 vistas de rol y 21 alternativas | No permite cerrar SIM01–09 ni QA11 |

## Hallazgos del ensayo original

| Ensayo | Evidencia observada | Trabajo de salida |
|---|---|---|
| Clienta · aprobación | «Sí 👎», «¿Sí?» y una edición pendiente permiten aprobar la propuesta anterior | [VENTA01](tickets/VENTA01.md) |
| Clienta · baja | Se omiten tres variantes coloquiales | [BAJA01](tickets/BAJA01.md) |
| Clienta · intención y tema | Negaciones generan propuestas. Una pregunta de cálculo se trata como stock | [VENTA02](tickets/VENTA02.md) |
| Clienta · cesta y presupuesto | Se omiten líneas y se excede el máximo solicitado | [VENTA03](tickets/VENTA03.md), [VENTA04](tickets/VENTA04.md) |
| Clienta · pedido | Se responde con otro pedido de la misma cuenta | [VENTA07](tickets/VENTA07.md) |
| Clienta · pago | URL presentada como texto sin acción segura | [VENTA06](tickets/VENTA06.md) |
| OPE-1 | Bolsa tardía de Daniela sobre María. Cambio local y seis regresiones en APP06. Falta aceptación independiente de la integración | [BOL01](tickets/BOL01.md), [SEC01](tickets/SEC01.md) |
| OPE-2, 3 y 5 | Acuse borra texto reciente, envío de otro hilo parece disponible y Atrás pierde borrador | [MSG01](tickets/MSG01.md) |
| OPE-4 | Un 202 se presenta enviado antes de entrega | [CNX07](tickets/CNX07.md) |
| OPE-6 | Esc en Resolver y regreso desde Inicio dejan foco en el documento | [UX02](tickets/UX02.md) |
| SUP-1 y 2 | Timeout de reanudación contradice la fila y retirada de permiso permite intentar otra vez | [SUP01](tickets/SUP01.md) |
| SUP-3 | «Todos» deja Web fuera | [SUP02](tickets/SUP02.md) |
| SUP-4 | Interfaz permite pasar del borrador a publicar sin ensayo. El servidor actual puede bloquear por falta de corpus | [IA28](tickets/IA28.md) |
| SUP-5 y 6 | Correctos en la prueba, se conserva bloqueo supervisado y distinción de métricas sin dato y ocultas | [SIM03](tickets/SIM03.md), [CNX05](tickets/CNX05.md) |
| SUP-7 | Tienda y campo de pruebas pueden presentar modos contradictorios | [SIM03](tickets/SIM03.md) |

## Corte anterior a la navegación unificada

Se verificó el árbol local de MVP2 sobre la base 85139b1 con el rediseño y el cambio de aislamiento de la bolsa aún en el directorio de trabajo. Son comprobaciones de desarrollo. No acreditan la aceptación de los tickets R.

| Verificación | Resultado en esta revisión |
|---|---|
| PHP unitario e integración con MySQL desechable | 158 de 158 aprobadas con `bash tools/chat-test.sh`. En la ejecución directa sin entorno de base 42 suites detuvieron su ejecución como protección |
| Aplicación completa APP01–06 en Chromium de escritorio | 132 de 132 aprobadas sin reintentos |
| Conversaciones y bolsa APP02 y APP06 en los perfiles de escritorio, tableta y móvil | 37 por perfil, 111 de 111 aprobadas. El subconjunto de escritorio se superpone al anterior |
| Widget WEB02 | 45 de 45 aprobadas. Los casos nuevos del enlace siguen pendientes |
| Prueba adicional de clienta | 12 de 29 conformes. Siete grupos de defectos contienen 17 observaciones pendientes |
| Prueba de asesora | OPE-1 corregida en el cliente web. Al volver a ejecutar el caso se canceló la respuesta vieja y se mantuvo el subtotal de María de $89.000. OPE-2 a OPE-6 abiertos |
| Prueba de supervisión | Dos comportamientos conformes y cinco hallazgos, incluido un bloqueo por pausa incierta |
| Simulador documental | 63 combinaciones de paso y rol más 21 alternativas en cada uno de los tres anchos. No demuestra la integración de los procesos PHP |
| Calidad y tablero | `npm run lint`, sincronización del bundle y `git diff --check` correctos. 291 fichas validadas y 110 encargos legibles. FIN01 alcanzable sin credenciales en 31 tandas calculadas, sin estimar duración |

## Cómo repetir

Desde la raíz del tema, usar PHP 8.2 con mbstring en el PATH o en BSC_PHP, Node y Chromium de Playwright del proyecto. Los tres informes describen su preparación local.

```powershell
bash tools/chat-test.sh
node tools/check-app-build-sync.js
npx --no-install playwright test 'bsc-chat-app0[1-6].spec.js' --project=desktop --workers=3 --retries=0
node docs/chat-bsc/plan/probar-simulador.cjs
node docs/chat-bsc/evidencia/ensayos/cliente.cjs --exigir
node docs/chat-bsc/evidencia/ensayos/operaria.cjs
node docs/chat-bsc/evidencia/ensayos/supervision.cjs
npx --no-install playwright test bsc-chat-app06.spec.js --workers=1 --retries=0
```

La ejecución estricta de clienta falla si queda alguna observación sin resolver. El total incluye variantes y tamaños. Los scripts de operación y supervisión son observadores, su código de salida no certifica conformidad. Contrastar sus resultados con cada fila y convertir los casos en aserciones obligatorias al implementar las respectivas fichas. QA11 deberá exigir todas ellas sobre la [simulación integrada](SIMULACION.md).

No se pueden cerrar el lanzamiento ni la aceptación humana con este informe. Aún se requieren prueba física de teclado, lector, dos operadoras concurrentes en staging y ensayos autorizados de canal, cobro y despacho.
