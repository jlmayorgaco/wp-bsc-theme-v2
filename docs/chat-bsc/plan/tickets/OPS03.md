# OPS03 · Conectar el módulo supervisado y sus hooks

P1 · Operación · ola 11 · revisión especializada · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de OPS03 acredita su alcance original. Para continuar «Conectar el módulo supervisado y sus hooks» revisar [PERF04](PERF04.md) (Reducir el coste del refresco sin perder avisos). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Instrumentar 60 s en reposo y una ráfaga. 304 sin descifrado, cero pedidos con panel cerrado y actualización visible en p95 ≤5 s con red local.

Hay rutas históricas retiradas o ausentes. No recrearlas. El alcance de edición y las pruebas vigentes están en las fichas anteriores. La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Componer dependencias, rutas iniciales, carga condicional de assets y tareas de ARQUITECTURA §5. Usar fuente de prompts compilada. Activar solo servicios presentes. Conservar el simulador independiente.

Conectar mediante inyección y registro explícito. Comprobar que apagar la función mantiene la tienda y permite conciliar. Documentar reversión sin borrar datos.

## Entradas

- [F07](F07.md) Inventario de capacidades y módulos instalados
- [IA09](IA09.md) Evaluación de ventas y seguridad en español
- [IA08](IA08.md) Coordinador de turno supervisado
- [IA07](IA07.md) Configuración versionada y simulación sin efectos
- [CAT04](CAT04.md) Políticas comerciales, envío y devoluciones
- [CAT05](CAT05.md) Venta consultiva y manejo de objeciones
- [CAT06](CAT06.md) Recomendación y combo dentro del presupuesto
- [OUT02](OUT02.md) Motor de contacto y agenda cancelable
- [UI07](UI07.md) Editar y comparar instrucciones del bot
- [UI06](UI06.md) Recorrido móvil y tableta
- [OPS01](OPS01.md) Observabilidad, pausa, reintento y recuperación
- [OPS02](OPS02.md) Exportación, borrado y política de conservación
- [ARQUITECTURA](../../ARQUITECTURA.md), §5 y §9, arranque, integración y recuperación. [Contratos](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/generated/copy.php`
- `plugins/bsc-chat/bootstrap.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/assets/js/app.js`
- `plugins/bsc-chat/src/Http/Routes.php`
- `plugins/bsc-chat/tests/integration/OPS03.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Arranque en entorno de ensayo permite un evento sintético → hilo → sugerencia → traspaso → respuesta de asesora a transporte falso. Recarga sin doble registro.
- [ ] Desactivar módulo elimina superficie operativa sin borrar datos. Ningún transporte real se activa al instalar. Falta de dependencia no bloquea caja ni portada.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php OPS03` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [QA01](QA01.md), [OPS04](OPS04.md).
