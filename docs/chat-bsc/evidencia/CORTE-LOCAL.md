# Corte local de Chat BSC: estado comprobable

Base `7c74ea58832b92363d6d1c265c102d26e42da61d` (MVP2). **Ejecutado en local; resultado `bloqueado`. Pendiente de revisión independiente.** No cierra FIN01.

## Cómo se obtiene el corte

Desde la raíz del tema:

```sh
# Sin MySQL: las suites que lo exigen quedan «omitido».
bash tools/chat-test.sh --php tests/lote-14-ensayo.php --semilla=14

# Con el MySQL desechable.
bash tools/chat-env.sh up
bash tools/chat-env.sh php tests/lote-14-ensayo.php --semilla=14
```

La salida es un JSON con versión del tema, commit, huella del código, semilla, comandos, actas por canal y un elemento por comprobación o requisito. No escribe archivos. Para conservarla, redirigirla a un archivo fuera del repositorio y revisarla antes de adjuntarla.

| Salida | Significado |
|---|---|
| 0 (`verde`) | Todo ejecutado o cerrado con revisión en el tablero. No equivale a cerrar fichas. |
| 1 (`fallo`) | Alguna comprobación falla. |
| 2 (`bloqueado`) | Falta un requisito o se omitió una prueba. |
| 3 (`por_revisar`) | Nada falta, pero hay requisitos con evidencia solo `declarado`, que alguien debe leer. |
| 64 | Entrada rechazada: cuenta no sintética, variable del chat en el entorno, base que no es desechable u opción no admitida. |

Con los requisitos actuales **ninguna ficha llega a `verde`**: cada una tiene requisitos que el ensayo no ejecuta ni puede leer del tablero (`BOT-02`, `BOT-03`, `OPS-01`, las decisiones y las verificaciones externas). Como máximo quedan en `por_revisar`.

## Resultado observado sobre esta base

Con PHP 8.2.29 local y MySQL 8.0.35 aislado, semilla 14:

- Prueba local: 58/58.
- Ensayo sin DB: `bloqueado`, sin elementos en `fallo`; las suites que exigen MySQL quedan `omitido`.
- Ensayo con DB desechable: `bloqueado`, sin elementos en `fallo`; esas suites quedan `ok`.

Los totales, la huella y lo que no se recibió están en [FIN01](aceptacion/FIN01.md#resultados-observados). No hubo muestra ni acceso externo.

El bloqueo concuerda con lo que muestra el repositorio y repite el informe:

- `estado.json` no registra cierre de REV01, REV02, OPS11, FIN01, STG01, QA05, QA06, VT19 ni LAN01 a LAN04.
- La [matriz de QA12](aceptacion/QA12.md) está declarada como parcial.
- La sonda REV02-A1 describe que bajar la autonomía no retira mensajes ya encolados.
- No hay en este árbol una salida de preflight de una copia de ensayo, ni turnos, tiempos, topes o muestra acordados.

Un 1 en una repetición es un fallo que hay que investigar, incluido [`BI09`](aceptacion/FIN01.md#bi09).

## Identificación de funciones sujetas a cuentas

El ensayo no las valida. Requieren autorización y entorno propios: envío y recepción por WhatsApp e Instagram, publicación web en un sitio real, DeepSeek, lectura de imagen y transcripción, plantillas de Meta, Wompi, transportadora y campañas. La lista de comprobaciones previas está en [preflight de salida](../operacion/preflight-salida.md).

## Repetición sobre MVP2 integrado

Este corte ensaya solo el árbol donde se ejecuta. Hay que repetirlo cuando MVP2 contenga los lotes 9 a 13. La huella del informe cubre los PHP de `plugins/bsc-chat` (`src`, `generated`, `migrations`, `tests`), `inc/analytics`, la sonda de privacidad y el propio ensayo; no cubre el resto del tema.
