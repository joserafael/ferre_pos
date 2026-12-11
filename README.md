# FerrePOS — Sistema PDV, Estoque Fracionado e Faturamento Bimonetário (USD / VES)

Sistema completo de Ponto de Venda (PDV / POS), controle de estoque com suporte a unidades fracionadas e faturamento bimonetário (Dólares **USD** e Bolívares **VES**) desenvolvido para lojas de ferragens e materiais de construção. O projeto adota uma arquitetura desacoplada composta por uma API RESTful em **CodeIgniter 4 (PHP 8.6)**, banco de dados relacional **MySQL 8.0**, cache e controle de concorrência em **Redis** e um Frontend SPA em **Vue 3**, totalmente orquestrados com **Docker Compose** (desenvolvimento e produção via Coolify).

> Para consultar o guia operacional passo a passo (cobrança bimonetária, estoque fracionado, fechamento de caixa e kardex), acesse o [Manual do Usuário](./docs/MANUAL_DE_USUARIO.md).

---

## Arquitetura e Stack Tecnológica

1. **Separação Estrita (Desacoplada)**:
   - Backend e Frontend operam de forma independente, comunicando-se exclusivamente via JSON sobre HTTP REST (`/api`).
2. **Backend (`ferre_pos_api` — CodeIgniter 4.7 / PHP 8.6-FPM)**:
   - Controladores RESTful baseados em `ResourceController` e `ResponseTrait`.
   - Autenticação stateless via tokens **JWT (HS256)** com filtro dedicado (`JwtAuthFilter`) e suporte a CORS (`CorsFilter`).
   - Padronização das respostas JSON no formato `{"status": 200, "error": null, "messages": "...", "data": {...}}`.
   - Versionamento de esquema e carga inicial por meio de Migrations e Seeders do CodeIgniter 4.
3. **Banco de Dados (MySQL 8.0 / InnoDB)**:
   - Uso estrito de precisão exata (sem `FLOAT` ou `DOUBLE`) para evitar erros de arredondamento:
     - Valores monetários (`costo_usd`, `precio_venta_usd`, subtotais, impostos e totais): `DECIMAL(14,2)`.
     - Taxas de câmbio (`tasa_ves`, `tasa_aplicada`): `DECIMAL(12,4)`.
     - Quantidades e estoque (`stock_actual`, `stock_minimo`, `factor_conversion`, `cantidad`): `DECIMAL(12,3)` para vendas fracionadas (metros, quilos, litros).
   - Transações ACID (`$db->transStart()` / `$db->transComplete()`) com bloqueio pessimista (`FOR UPDATE`) em compras, ajustes e vendas.
4. **Cache em Memória, Concorrência e Segurança (Redis + Predis)**:
   - Cliente Redis dual centralizado em `RedisService`: utiliza `phpredis` quando disponível e alterna automaticamente para **`predis/predis`** (PHP puro, 100% compatível com PHP 8.6 em produção).
   - Cache de baixa latência para taxa de câmbio ativa, categorias, unidades, métodos de pagamento e páginas do catálogo de produtos, com invalidação automática ao alterar estoque ou taxas.
   - Reservas temporárias de estoque multi-caixa e travas atômicas distribuídas (Mutex `SET NX EX` + scripts Lua) durante o checkout.
   - Controle de tráfego com `RateLimitFilter` (15 req/min no login, 180 req/min na API) e lista negra (*Blacklist*) de tokens JWT para logout e revogação imediata de sessões.
5. **Frontend (`ferre_pos_web` — Vue 3 + Vite + Pinia)**:
   - Vue 3 com Composition API (`<script setup>`), Pinia (`auth`, `tasa`, `pos`, `caja`), Vue Router e Axios.
   - Busca **Autocomplete** em tempo real no PDV (com suporte a teclado e leitor de código de barras), paginação no servidor (`PaginationBar`) e seletor inteligente de produtos (`ProductAutocomplete`).
   - Exibição simultânea de preços, subtotais, impostos, pagamentos mistos e trocos em USD e VES calculados em tempo real conforme a taxa ativa.

---

## Principais Regras de Negócio

### 1. Gestão Bimonetária (USD / VES)
- **Moeda âncora:** Dólar americano (USD).
- Entradas de estoque / compras podem ser lançadas em USD ou VES, sempre convertendo o custo para USD e congelando a taxa aplicada no documento.
- O preço em Bolívares é calculado dinamicamente (`precio_venta_usd * tasa_activa`) no PDV, e cada venda emitida congela os valores nas duas moedas junto com `tasa_cambio_id` e `tasa_aplicada` do momento da transação.

### 2. Categorias, Unidades de Medida e Fator de Conversão
- Catálogo de categorias de ferragem (Elétrica, Hidráulica, Parafusos e Fixação, Construção, Ferramentas, Tintas e Químicos).
- Unidades de medida (`UND`, `M`, `KG`, `L`, `CAJA`, `ROLLO`) com indicador booleano `permite_decimales`.
- Suporte a `factor_conversion` nos produtos para converter automaticamente unidades de compra em unidades de venda ao registrar notas de fornecedores (ex.: compra de `1 ROLLO` equivalente a `100.000 M` para venda fracionada no varejo por metro).

### 3. Kardex Imutável
- Nenhuma alteração em `productos.stock_actual` ocorre sem gerar um registro auditável em `movimientos_inventario`.
- Tipos de movimentação suportados:
  - `ENTRADA_COMPRA`
  - `SALIDA_VENTA`
  - `ANULACION_VENTA`
  - `AJUSTE_POSITIVO`
  - `AJUSTE_NEGATIVO`

### 4. Faturamento e Pagamento Misto (`venta_pagos`)
- Métodos de pagamento pré-configurados:
  - `EFECTIVO_VES` (VES — sem referência obrigatória)
  - `EFECTIVO_USD` (USD — sem referência obrigatória)
  - `PUNTO_DEBITO` (VES — exige referência/lote)
  - `PUNTO_CREDITO` (VES — exige referência/lote)
  - `BINANCE` (USD — exige referência/Order ID)
  - `ZELLE` (USD — exige referência)
  - `PAGO_MOVIL` (VES — exige referência)
- Uma mesma venda aceita múltiplos pagamentos combinando USD e VES, calculando o equivalente em USD de cada parcela e registrando o troco entregue em USD e/ou VES.

### 5. Abertura, Conferência e Fechamento de Caixa Bimonetário (`caja_sesiones`)
- Todo operador precisa abrir o turno de caixa (informando fundo de troco inicial em USD e VES) antes de emitir vendas no PDV.
- Durante o turno, o sistema calcula em tempo real o dinheiro esperado em gaveta (`Fundo Inicial + Vendas em Dinheiro - Trocos`) e o resumo por forma de pagamento.
- No encerramento do turno, o operador informa a contagem física em USD e VES para gerar o comprovante de fechamento e auditar sobras ou faltas.

### 6. Faturamento Fiscal Legal SENIAT (Venezuela — SNAT/2024/000102 e SNAT/2024/000121)
- **Arquitetura Strategy (`app/Libraries/Fiscal/`):** Delega a emissão fiscal a uma **Imprenta Digital Autorizada** via API REST (The Factory HKA, Unidigital, CG Imprenta ou REST genérica) ou a uma **Impressora Fiscal homologada** via Spooler HTTP local (TFHKA, Bixolon, Hasar), sem conexão direta aos servidores do SENIAT.
- **Modo Sandbox / Simulador integrado:** Permite testar todo o fluxo fiscal (número de fatura fiscal, número de controle, serial de máquina fiscal e nota de crédito) sem credenciais de produção.
- **Controle flexível:** Ativável em **Ajustes do Estabelecimento** (`configuracion_empresa`) com opção de permitir ao caixa escolher por venda no PDV entre `Nota / No Fiscal`, `Imprenta Digital` e `Impresora Fiscal`.
- **Tributação em VES e IGTF (3%):** Calcula `base_imponible_ves`, `monto_exento_ves`, `monto_iva_ves` e **IGTF (3%)** em tempo real exclusivamente sobre a parcela paga em divisas/cripto (`EFECTIVO_USD`, `ZELLE`, `BINANCE`), não incidindo sobre métodos em Bolívares.
- **Validação fiscal e anulação:** Exige RIF/Cédula no formato venezuelano (`^[VEJPG]-[0-9]{7,9}(-[0-9])?$`), Razão Social, Endereço Fiscal e Telefone do cliente (com limite opcional para Consumidor Final). Ao anular uma fatura fiscal emitida, gera obrigatoriamente uma **Nota de Crédito Fiscal** antes de estornar o Kardex, além de suportar reenvio administrativo para emissões com `estado_fiscal = ERROR`.

---

## Capturas de Tela

### 1. Ponto de Venda (PDV) Bimonetário
Interface ágil de balcão com exibição simultânea de preços em USD e VES conforme a taxa ativa, atalhos de fracionamento rápido (`+0.25`, `+0.50`, `+2.50`), filtro por categorias e cupom interativo.

![Ponto de Venda (PDV) Bimonetário](./imagenes/2.png)

---

### 2. Cobrança com Pagamento Misto (USD / VES) e Troco
Modal de finalização que congela a taxa de câmbio da venda e permite combinar diferentes meios de pagamento na mesma operação, calculando equivalências e troco em tempo real.

![Cobrança com Pagamento Misto](./imagenes/3.png)

---

### 3. Dashboard Operacional Bimonetário
Painel com indicadores em tempo real: vendas do dia em USD e VES, faturamento acumulado, valorização do estoque a preço de custo, taxa BCV vigente, receita por forma de pagamento e alertas de estoque mínimo.

![Dashboard Operacional Bimonetário](./imagenes/5.png)

---

### 4. Atualização e Histórico da Taxa de Câmbio
Controle da taxa oficial BCV ativa em todo o sistema, mantendo histórico auditável com data, hora exata e usuário responsável por cada atualização.

![Atualização da Taxa de Câmbio](./imagenes/1.png)

---

### 5. Kardex Imutável e Rastreabilidade de Estoque
Consulta completa de todas as movimentações de estoque com precisão de 3 casas decimais, saldo anterior vs. resultante, custos unitários bimonetários e vínculo com documentos/vendas.

![Kardex de Estoque](./imagenes/4.png)

---

## Estrutura do Projeto

```text
ferre_pos/
├── docs/                                    # Documentação operacional, manuais e coleção Postman
│   ├── FerrePOS_API.postman_collection.json # Coleção oficial Postman v2.1
│   └── MANUAL_DE_USUARIO.md
├── docker/
│   └── nginx/
│       ├── default.conf                     # Nginx para ambiente de desenvolvimento
│       └── prod.conf                        # Nginx de produção (Vue SPA em / + FastCGI /api)
├── ferre_pos_api/                           # Backend RESTful API em CodeIgniter 4
│   ├── app/
│   │   ├── Controllers/Api/                 # Auth, Caja, Cajero, Catalogo, Categoria, Cliente, Configuracion, Dashboard, Inventario, Pos, Presupuesto, Producto, TasaCambio, Venta
│   │   ├── Database/
│   │   │   ├── Migrations/                  # Esquema completo MySQL 8 InnoDB (inclui suporte fiscal SENIAT)
│   │   │   └── Seeds/                       # Carga inicial (InitialFerrePosSeeder)
│   │   ├── Filters/                         # JwtAuthFilter (blacklist Redis), CorsFilter e RateLimitFilter
│   │   ├── Libraries/                       # JwtLib (HS256), RedisService, AsistenteIaService e Fiscal/ (Strategy SENIAT)
│   │   └── Models/                          # Modelos de dados e paginação
│   └── composer.json                        # Dependências PHP (CodeIgniter 4 + predis/predis)
├── ferre_pos_web/                           # Frontend SPA em Vue 3 + Vite + Pinia
│   ├── src/
│   │   ├── components/                      # Componentes reutilizáveis (EmpresaFacturaHeader, PaginationBar, ProductAutocomplete)
│   │   ├── layouts/                         # Layout principal com barra superior de taxa ativa
│   │   ├── router/                          # Rotas protegidas da aplicação
│   │   ├── services/                        # Cliente HTTP Axios com interceptores JWT
│   │   ├── stores/                          # Stores Pinia (auth, tasa, pos, caja, config)
│   │   └── views/                           # Login, Pos, Caja, Productos, Categorias, Inventario, Ventas, Presupuestos, Configuracion, Cajeros, Dashboard
│   └── vite.config.js                       # Configuração do Vite e proxy de desenvolvimento
├── Dockerfile.php                           # Imagem PHP-FPM para desenvolvimento
├── Dockerfile.php.prod                      # Imagem PHP 8.6-FPM otimizada para produção (Composer --no-dev + migração automática)
├── Dockerfile.web                           # Imagem Node 20 Alpine para desenvolvimento (Vite dev server)
├── Dockerfile.web.prod                      # Build multi-stage (Node 20 build + Nginx Alpine estático)
├── docker-compose.yml                       # Orquestração de desenvolvimento local
└── docker-compose.prod.yml                  # Orquestração de produção (pronta para Coolify)
```

---

## Esquema do Banco de Dados

O banco relacional `ferre_pos_db` é composto pelas seguintes tabelas:

- `usuarios`: Operadores do sistema com perfis `ADMIN` e `CAJERO`.
- `tasas_cambio`: Histórico de taxas USD/VES com indicador de taxa `activa`.
- `categorias`: Classificação do catálogo de produtos.
- `unidades_medida`: Unidades inteiras e fracionadas (`permite_decimales`).
- `metodos_pago`: Formas de pagamento em `USD` e `VES` e exigência de código de referência.
- `productos`: Catálogo com `unidad_compra_id`, `unidad_venta_id`, `factor_conversion`, custos/preços em USD, alíquota de IVA e estoque fracionado.
- `clientes`: Cadastro de clientes por documento (Cédula/RIF) e contato opcional.
- `caja_sesiones`: Turnos de abertura e fechamento de caixa, fundos iniciais, dinheiro esperado, contagem física e diferenças.
- `entradas_inventario` e `entrada_detalles`: Cabeçalho e itens de compras de fornecedores em USD ou VES.
- `movimientos_inventario`: Kardex imutável com saldo anterior, quantidade, saldo resultante e custos unitários nas duas moedas.
- `ventas`, `venta_detalles` e `venta_pagos`: Notas/vendas emitidas (vinculadas a `caja_sesion_id`), colunas fiscais SENIAT (`tipo_emision`, `estado_fiscal`, `numero_factura_fiscal`, `numero_control_fiscal`, `serial_maquina_fiscal`, `numero_nota_credito_fiscal`, bases/impostos em VES, IGTF 3% e auditoria JSON), itens vendidos e detalhamento dos pagamentos mistos.
- `configuracion_empresa`: Dados fiscais do estabelecimento (Razão Social, RIF, endereço) e parâmetros do módulo fiscal SENIAT (modo ativo, Imprenta Digital, Impressora Fiscal, Sandbox e IGTF).

---

## Execução Local (Desenvolvimento com Docker)

### Pré-requisitos
- Docker
- Docker Compose

### 1. Subir os contêineres
Na raiz do projeto, execute:

```bash
docker compose up -d --build
```

### 2. Executar migrations e seeder inicial (primeira vez)
```bash
docker exec ferre_pos_app php spark migrate --all
docker exec ferre_pos_app php spark db:seed InitialFerrePosSeeder
```

### 3. Serviços e Portas (Desenvolvimento)

| Serviço | Contêiner | URL / Porta no Host | Descrição |
| :--- | :--- | :--- | :--- |
| Frontend SPA (Vue 3) | `ferre_pos_web` | `http://localhost:5173` | Interface web (PDV e Administração) |
| Backend API (Nginx + PHP) | `ferre_pos_nginx` / `ferre_pos_app` | `http://localhost:8080/api` | API RESTful em CodeIgniter 4 |
| MySQL 8.0 | `ferre_pos_mysql` | `127.0.0.1:33061` | Banco `ferre_pos_db` (usuário: `user` / senha: `password`) |
| Redis | `ferre_pos_redis` | `127.0.0.1:63791` | Cache em memória, locks e blacklist JWT |
| Redis Commander | `ferre_pos_redis_commander` | `http://localhost:8081` | Interface web para inspecionar o Redis |
| MailHog | `ferre_pos_mailhog` | `http://localhost:8025` | Interface web de testes de e-mail (SMTP na porta `1025`) |

### Credenciais Iniciais do Seeder (Ambiente Local)
Após rodar `InitialFerrePosSeeder`:
- **Administrador:** `admin` / `admin123`
- **Caixa:** `cajero` / `cajero123`

> **Atenção:** Em produção, altere imediatamente as senhas padrão após o primeiro acesso.

---

## Deploy em Produção (Docker Compose + Coolify)

O projeto conta com uma configuração dedicada de produção ([docker-compose.prod.yml](./docker-compose.prod.yml)) projetada para deploy automático a partir do GitHub via **Coolify** (com HTTPS automático via Traefik / Let's Encrypt):

- **Arquitetura de domínio único (sem CORS):** o serviço `web` ([Dockerfile.web.prod](./Dockerfile.web.prod) + [docker/nginx/prod.conf](./docker/nginx/prod.conf)) serve o build estático do Vue 3 em `/` e encaminha `/api` diretamente via FastCGI para o contêiner `app` (PHP 8.6-FPM).
- **Migrations automáticas:** o contêiner `app` ([Dockerfile.php.prod](./Dockerfile.php.prod)) aguarda o healthcheck do MySQL e do Redis e executa `php spark migrate --all` ao iniciar.
- **Persistência:** volumes dedicados para MySQL (`mysql_data`), Redis (`redis_data`), uploads (`api_uploads`) e logs (`api_logs`).

### Variáveis de Ambiente Necessárias (Coolify)

```env
APP_BASE_URL=https://pos.seudominio.com/
MYSQL_DATABASE=ferre_pos_db
MYSQL_USER=ferre_user
MYSQL_PASSWORD=sua_senha_segura_mysql
MYSQL_ROOT_PASSWORD=sua_senha_segura_root
JWT_SECRET=sua_chave_jwt_aleatoria_com_pelo_menos_32_caracteres
JWT_TTL=86400
# Opcional — fallback de variáveis fiscais SENIAT (também configurável via UI em Ajustes)
FISCAL_DRIVER=none
FISCAL_SANDBOX=true
```

### Passo a passo resumido no Coolify
1. Crie um novo recurso **Docker Compose** apontando para este repositório (branch `main`) e defina **Docker Compose Location** como `/docker-compose.prod.yml`.
2. Associe o domínio público (ex.: `https://pos.seudominio.com`) apenas ao serviço **`web`**.
3. Preencha as variáveis de ambiente acima na aba **Environment Variables** e clique em **Deploy**.
4. *(Opcional)* Para deploy contínuo a cada `git push`, configure o Webhook do GitHub (ou conecte uma GitHub App no Coolify).

---

## Principais Endpoints da API (`/api`)

> Uma coleção completa pronta para importar está disponível em [docs/FerrePOS_API.postman_collection.json](./docs/FerrePOS_API.postman_collection.json), organizada por pastas e com captura automática do token JWT após o login.

- `POST /api/auth/login` | `GET /api/auth/me` | `POST /api/auth/logout`: Autenticação JWT, consulta da sessão e revogação imediata na blacklist do Redis.
- `GET /api/caja/actual` | `POST /api/caja/abrir` | `POST /api/caja/cerrar` | `GET /api/caja/historial` | `GET /api/caja/{id}`: Gestão completa de abertura, conferência bimonetária e fechamento de caixa.
- `POST /api/pos/reservar-stock` | `POST /api/pos/liberar-stock` | `GET /api/pos/stock-disponible/{id}`: Reservas temporárias e disponibilidade em tempo real multi-caixa no Redis.
- `GET /api/dashboard`: Resumo de indicadores (vendas do dia em USD/VES, alertas de estoque baixo, taxa atual e últimas vendas).
- `GET /api/tasas/activa`: Consulta pública da taxa de câmbio vigente (em cache no Redis).
- `GET /api/tasas` | `POST /api/tasas`: Histórico e cadastro de nova taxa de câmbio USD/VES.
- `GET /api/categorias` | `POST /api/categorias` | `PUT /api/categorias/{id}` | `DELETE /api/categorias/{id}`: CRUD de categorias (`?page=&per_page=&q=`).
- `GET /api/unidades-medida` | `POST /api/unidades-medida`: Catálogo de unidades de medida.
- `GET /api/metodos-pago`: Catálogo de métodos de pagamento ativos.
- `GET /api/productos` | `GET /api/productos/{id}` | `POST /api/productos` | `PUT /api/productos/{id}` | `DELETE /api/productos/{id}`: Gestão de produtos com paginação e cache por página no Redis (`?page=&per_page=&q=&categoria_id=`).
- `GET /api/inventario/entradas` | `GET /api/inventario/entradas/{id}` | `POST /api/inventario/entradas`: Registro e consulta paginada de compras de fornecedores com conversão de unidades.
- `POST /api/inventario/ajustes`: Ajustes positivos e negativos de estoque.
- `GET /api/inventario/kardex`: Consulta paginada do Kardex imutável com filtros por produto, tipo e busca (`?page=&per_page=&q=`).
- `GET /api/ventas` | `GET /api/ventas/{id}` | `POST /api/ventas` | `POST /api/ventas/{id}/anular` | `POST /api/ventas/{id}/reintentar-fiscal`: Emissão de vendas bimonetárias (No Fiscal ou Fiscal SENIAT com IGTF 3%), trava distribuída no Redis, Nota de Crédito Fiscal na anulação com estorno no Kardex e reenvio fiscal em caso de erro.
- `GET /api/presupuestos` | `GET /api/presupuestos/{id_o_codigo}` | `PUT /api/presupuestos/{id_o_codigo}` | `POST /api/presupuestos/{id_o_codigo}/preparar-facturacion`: Gestão de orçamentos web (listagem, detalhe, edição de itens, atualização de taxa com renovação de 24h e envio ao PDV).
- `GET /api/configuracion/empresa` | `PUT /api/configuracion/empresa` | `POST /api/configuracion/fiscal/probar`: Consulta e atualização dos dados do estabelecimento, configuração do modo fiscal SENIAT e teste de conectividade com o provedor fiscal.
- `GET /api/cajeros` | `POST /api/cajeros` | `PUT /api/cajeros/{id}` | `GET /api/cajeros/{id}/ventas` | `POST /api/cajeros/{id}/revocar-sesiones`: Gestão de operadores, histórico e revogação em massa de sessões JWT.
- `GET /api/publico/productos` | `GET /api/publico/productos/{id}` | `GET /api/publico/categorias` | `GET /api/publico/captcha` | `POST /api/publico/presupuestos` | `GET /api/publico/presupuestos/{codigo}`: Catálogo público de leitura e geração de orçamentos web com validade de 24h.
- `GET /api/publico/asistente/info` | `POST /api/publico/asistente/chat` | `POST /api/publico/asistente/voz` | `POST /api/publico/asistente/reiniciar`: Assistente virtual IA público (Google Gemini) integrado ao estoque e orçamentos.

---

## Comandos Úteis de Manutenção

```bash
# Ver o status de todos os contêineres
docker compose ps

# Acompanhar logs em tempo real
docker compose logs -f

# Executar comandos Spark do CodeIgniter dentro do contêiner PHP
docker exec ferre_pos_app php spark routes

# Parar os contêineres mantendo os dados do MySQL e Redis
docker compose down

# Parar os contêineres e remover os volumes de dados
docker compose down -v
```

---

## Testes Automatizados

### Backend (PHPUnit 10)
```bash
# No Docker:
docker exec -t ferre_pos_app ./vendor/bin/phpunit

# Ou localmente:
cd ferre_pos_api && ./vendor/bin/phpunit
```

### Frontend (Vitest & Vue Test Utils)
```bash
# No Docker:
docker exec -t ferre_pos_web npm run test

# Ou localmente:
cd ferre_pos_web && npm run test
```

---

## Contribuições

Contribuições são bem-vindas! Para colaborar com melhorias, correções ou novas funcionalidades:

1. Faça um **Fork** do repositório.
2. Crie uma branch para sua alteração (`git checkout -b feature/nova-funcionalidade`).
3. Implemente suas mudanças e confirme que os testes passam (`phpunit` e `npm run test`).
4. Faça commit das alterações (`git commit -m 'feat: adicionar nova funcionalidade'`).
5. Envie para sua branch (`git push origin feature/nova-funcionalidade`).
6. Abra um **Pull Request**.

Para mudanças maiores ou sugestões arquiteturais, abra primeiro uma *issue* para discussão.

---

## Licença

Este projeto está sob a Licença MIT. Consulte o arquivo [LICENSE](./LICENSE) para mais detalhes.
