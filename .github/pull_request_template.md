## Descripción de los cambios
Describe de forma clara y concisa qué cambia este Pull Request y por qué.

## Issue relacionado
<!-- Ejemplo: Closes #12 -->
Closes #

## Tipo de cambio
- [ ] Corrección de error (`fix`)
- [ ] Nueva funcionalidad (`feat`)
- [ ] Refactorización o mejora interna (`refactor`)
- [ ] Documentación (`docs`)
- [ ] Pruebas (`test`)
- [ ] Configuración / Docker / CI (`chore`)

## Cómo se probó
Describe las pruebas realizadas (endpoints probados, flujo en el POS, modo Sandbox fiscal, etc.):
- [ ] Backend (`./vendor/bin/phpunit`)
- [ ] Frontend (`npm run test`)

## Lista de verificación (Checklist)
- [ ] Mi código sigue las convenciones del proyecto (ver [CONTRIBUTING.md](../CONTRIBUTING.md)).
- [ ] No se utilizan `FLOAT`/`DOUBLE` para montos, tasas ni cantidades; se respeta el Kardex inmutable.
- [ ] Agregué o actualicé las pruebas automatizadas correspondientes.
- [ ] Actualicé la documentación si era necesario (`README.md`, Postman, Manual de Usuario).
- [ ] No se incluyen credenciales, tokens JWT, claves ni datos sensibles en el commit.
