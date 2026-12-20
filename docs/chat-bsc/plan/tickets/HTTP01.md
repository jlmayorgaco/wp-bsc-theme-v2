# HTTP01 · Frontera REST segura y repetición de comandos

P0 · REST · ola 4 · revisión especializada · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de HTTP01 acredita su alcance original. Para continuar «Frontera REST segura y repetición de comandos» revisar [SEC01](SEC01.md) (Autorizar la bolsa en cada lectura y escritura), [SIM02](SIM02.md) (Exponer escenarios y comandos de simulación). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Solo lectura y un identificador ajeno dan denegación sin líneas, importe ni diferencia de existencia.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Definir registro explícito de rutas con callbacks registrados por el módulo, cookie, X-WP-Nonce, capacidad y validación del cuerpo. Guardar idempotencia por actor, ruta, método, clave y huella. Público solo el reto y webhook verificados.

Aplicar el contrato registrado. Probar cookie, nonce, capacidad efectiva, equipo, permiso de objeto e idempotencia según operación. Serializar únicamente campos permitidos.

## Entradas

- [F04](F04.md) Acceso por capacidad y equipo
- [DB02](DB02.md) Transacción y registro de entrada único
- [API](../../API.md), invariantes, ejemplos de comandos y errores. [Contrato HTTP](../../openapi.yaml).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Http/RequestGuard.php`
- `plugins/bsc-chat/src/Http/Errors.php`
- `plugins/bsc-chat/src/Http/Routes.php`
- `plugins/bsc-chat/tests/integration/HTTP01.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Una repetición idéntica devuelve el resultado autorizado anterior aunque cambie la versión. Error incluye código estable y referencia opaca.
- [ ] Clave idéntica con otro cuerpo da 409. Reintento con permiso revocado falla antes de leer el resultado. Nonce ausente y campos extra fallan.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php HTTP01` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [IA07](IA07.md), [META01](META01.md), [OUT01](OUT01.md), [UI02](UI02.md), [SALE01](SALE01.md), [SALE06](SALE06.md), [HTTP02](HTTP02.md), [OPS01](OPS01.md), [BI10](BI10.md).
