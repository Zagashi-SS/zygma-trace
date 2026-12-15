# ZygmaTrace

Trazabilidad de actividad para sistemas Laravel. Contesta, de un usuario: qué
cambió, qué eliminó, qué actualizó, qué presionó y desde dónde, y deja prueba
de que nadie alteró ese registro.

Corre en Postgres 16 y en MySQL 8.4, con PHP 8.5 y Laravel 13.

## Instalar

Los pasos están en [INSTALL.md](INSTALL.md). Antes de cada versión, esa guía se
ejecuta tal cual sobre una instalación limpia, en los dos motores.

## Lo que este repo cita y no trae

Se genera desde un repo privado, y su texto nombra tres cosas de allá que no
viajan:

- **Tickets como `DTR-31`.** Son de un tracker privado que no puedes abrir. La
  frase que acompaña a cada uno dice lo que hace falta saber.
- **`bin/probar-con-base.sh` y `bin/probar-instalacion.sh`.** Los guiones que
  corren las pruebas contra un motor de verdad y ejecutan la guía antes de cada
  versión. Las pruebas de `tests/Database` leen dónde está su motor de las
  variables `PRUEBA_DB_*`.
- **`docs/plan.md` y `tests/Fixtures`.** El plan de diseño y los vectores de
  hash de la app de la que salió el paquete. Los de la batería de aceptación sí
  viajan, en `src/Testing`.
