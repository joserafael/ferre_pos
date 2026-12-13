# Guía de Contribución a FerrePOS

¡Gracias por tu interés en contribuir a **FerrePOS**! Toda ayuda es bienvenida, ya sea reportando errores, sugiriendo mejoras, mejorando la documentación o enviando código.

Al participar en este proyecto, aceptas cumplir con nuestro [Código de Conducta](./CODE_OF_CONDUCT.md).

---

## Formas de contribuir

- **Reportar errores:** Si encuentras un fallo, abre un *issue* usando la plantilla de **Reporte de Error (Bug Report)**.
- **Sugerir mejoras:** Si tienes una idea para una nueva funcionalidad o mejora, abre un *issue* usando la plantilla de **Solicitud de Funcionalidad (Feature Request)**.
- **Documentación:** Correcciones, ejemplos o mejoras en el [README.md](./README.md) o en el [Manual de Usuario](./docs/MANUAL_DE_USUARIO.md).
- **Código:** Correcciones de errores, pruebas automatizadas o nuevas funcionalidades mediante *Pull Requests*.

> Para cambios grandes o modificaciones de arquitectura, abre primero un *issue* para discutir la propuesta antes de invertir tiempo en la implementación.

---

## Configuración del entorno de desarrollo

### Prerrequisitos
- Docker y Docker Compose
- Git

### 1. Haz un Fork y clona el repositorio
```bash
git clone https://github.com/<tu-usuario>/ferre_pos.git
cd ferre_pos
```

### 2. Levanta los contenedores
```bash
docker compose up -d --build
```

### 3. Ejecuta las migraciones y el seeder inicial
```bash
docker exec ferre_pos_app php spark migrate --all
docker exec ferre_pos_app php spark db:seed InitialFerrePosSeeder
```

Para más detalles sobre puertos, credenciales locales y variables de entorno, consulta el [README.md](./README.md).

---

## Pruebas automatizadas

Antes de enviar un *Pull Request*, asegúrate de que todas las pruebas pasen:

### Backend (PHPUnit 10)
```bash
# Con Docker:
docker exec -t ferre_pos_app ./vendor/bin/phpunit

# O en local:
cd ferre_pos_api && ./vendor/bin/phpunit
```

### Frontend (Vitest y Vue Test Utils)
```bash
# Con Docker:
docker exec -t ferre_pos_web npm run test

# O en local:
cd ferre_pos_web && npm run test
```

---

## Convenciones técnicas del proyecto

Para mantener la consistencia e integridad del sistema:

1. **Precisión numérica en base de datos:** Nunca uses `FLOAT` ni `DOUBLE` para montos, tasas o cantidades. Usa `DECIMAL(14,2)` para dinero, `DECIMAL(12,4)` para tasas de cambio y `DECIMAL(12,3)` para cantidades fraccionadas.
2. **Kardex inmutable:** Cualquier cambio en `productos.stock_actual` debe registrar su correspondiente movimiento en `movimientos_inventario` dentro de una transacción ACID.
3. **Arquitectura desacoplada:** El backend (`ferre_pos_api`, CodeIgniter 4 / PHP 8.6) y el frontend (`ferre_pos_web`, Vue 3 + Pinia) se comunican exclusivamente mediante JSON sobre HTTP REST (`/api`).
4. **Facturación fiscal SENIAT:** Toda lógica fiscal debe respetar la arquitectura Strategy en `app/Libraries/Fiscal/` y mantener compatibilidad con el modo Sandbox.

---

## Flujo para enviar un Pull Request

1. Crea una rama descriptiva a partir de `main`:
   ```bash
   git checkout -b feat/nombre-de-tu-funcionalidad
   # o
   git checkout -b fix/descripcion-del-error
   ```
2. Realiza cambios enfocados y atómicos.
3. Usa mensajes de commit claros siguiendo [Conventional Commits](https://www.conventionalcommits.org/es/) (por ejemplo: `feat: ...`, `fix: ...`, `docs: ...`, `test: ...`, `refactor: ...`).
4. Agrega o actualiza pruebas unitarias/integración cuando corresponda.
5. Sube tu rama y abre un **Pull Request** contra `main`, completando la plantilla correspondiente.
