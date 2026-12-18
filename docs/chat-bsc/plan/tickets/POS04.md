# POS04 · Contrato de transportadora y piloto sin despachos

P3 · Posventa · ola 13 · revisión especializada · trabajo local

## Resultado y alcance

Definir consulta, emisión, cancelación y conciliación con clave idempotente. Empezar con transporte falso. Documentar contrato, cobertura y campos que faltan para Envía e Interrapidísimo.

Separar cobro, preparación, despacho y entrega. Un caso abierto suspende promociones. Verificar titularidad antes de compartir datos de orden.

## Entradas

- [POS01](POS01.md) Guía y avisos de despacho
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), entrega, novedades y atención. [Compra y guía](../../ARQUITECTURA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Ports/CarrierGateway.php`
- `plugins/bsc-chat/src/Infrastructure/Store/CarrierSandbox.php`
- `plugins/bsc-chat/tests/integration/POS04.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Probar emisión ficticia, consulta y cancelación sin crear una guía real. El ingreso manual continúa disponible.
- [ ] Timeout incierto bloquea segunda emisión. Si falta contrato o acceso no presentar integración real como activa.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php POS04` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [OPS04](OPS04.md), [POS06](POS06.md).
