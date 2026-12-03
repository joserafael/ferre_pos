<?php

namespace App\Controllers\Api;

use App\Libraries\RedisService;
use App\Models\PresupuestoDetalleModel;
use App\Models\PresupuestoModel;
use App\Models\TasaCambioModel;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Endpoints públicos de solo lectura para el catálogo y presupuestos web.
 * No expone costos internos, márgenes ni movimientos de inventario.
 * Incluye el precio final al cliente (con IVA aplicado) en USD y VES.
 */
class CatalogoPublicoController extends ApiController
{
    private const MAX_PRESUPUESTOS_POR_HORA = 3;
    private const MAX_FALLOS_CAPTCHA        = 5;
    private const BLOQUEO_SEGUNDOS          = 3600; // 1 hora

    private function obtenerIpCliente(): string
    {
        $forwarded = $this->request->getHeaderLine('X-Forwarded-For');
        if ($forwarded !== '') {
            $parts = explode(',', $forwarded);
            $first = trim($parts[0]);
            if (filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }

        $realIp = trim($this->request->getHeaderLine('X-Real-IP'));
        if ($realIp !== '' && filter_var($realIp, FILTER_VALIDATE_IP)) {
            return $realIp;
        }

        return (string) $this->request->getIPAddress();
    }

    private function formatearEspera(int $segundos): string
    {
        $minutos = max(1, (int) ceil($segundos / 60));
        return $minutos === 1 ? '1 minuto' : "{$minutos} minutos";
    }

    private function obtenerTasaActiva(): array
    {
        $tasa = (new TasaCambioModel())->getActiva();

        return [
            'tasa_ves' => $tasa ? round((float) $tasa['tasa_ves'], 4) : 1.0000,
            'fuente'   => $tasa ? (string) ($tasa['fuente'] ?? 'BCV Oficial') : 'Referencial',
        ];
    }

    private function formatearProductoPublico(array $p, float $tasaVes): array
    {
        $precioBaseUsd  = round((float) $p['precio_venta_usd'], 2);
        $exentoIva      = (int) ($p['exento_iva'] ?? 0) === 1;
        $porcentajeIva  = $exentoIva ? 0.00 : round((float) ($p['porcentaje_iva'] ?? 16.00), 2);
        $ivaUsd         = round($precioBaseUsd * ($porcentajeIva / 100), 2);
        $precioFinalUsd = round($precioBaseUsd + $ivaUsd, 2);
        $precioFinalVes = round($precioFinalUsd * $tasaVes, 2);

        $reservado       = RedisService::getReservedStock((int) $p['id']);
        $stockDisponible = max(0.000, round((float) $p['stock_actual'] - $reservado, 3));

        return [
            'id'                  => (int) $p['id'],
            'sku'                 => (string) $p['sku'],
            'codigo_barra'        => $p['codigo_barra'] ?? null,
            'nombre'              => (string) $p['nombre'],
            'categoria_id'        => (int) $p['categoria_id'],
            'categoria_nombre'    => (string) ($p['categoria_nombre'] ?? 'General'),
            'unidad_venta_codigo' => (string) ($p['unidad_venta_codigo'] ?? 'UND'),
            'unidad_venta_nombre' => (string) ($p['unidad_venta_nombre'] ?? 'Unidad'),
            'permite_decimales'   => (int) ($p['permite_decimales'] ?? 0) === 1,
            'exento_iva'          => $exentoIva,
            'porcentaje_iva'      => $porcentajeIva,
            'precio_base_usd'     => $precioBaseUsd,
            'precio_final_usd'    => $precioFinalUsd,
            'precio_final_ves'    => $precioFinalVes,
            'stock_disponible'    => $stockDisponible,
            'disponible'          => $stockDisponible > 0,
        ];
    }

    private function buildPublicQuery(?string $search = null, ?int $categoriaId = null)
    {
        $builder = \Config\Database::connect()->table('productos p')
            ->select('p.*, c.nombre as categoria_nombre, uv.codigo as unidad_venta_codigo, uv.nombre as unidad_venta_nombre, uv.permite_decimales')
            ->join('categorias c', 'c.id = p.categoria_id', 'left')
            ->join('unidades_medida uv', 'uv.id = p.unidad_venta_id', 'left')
            ->where('p.activo', 1)
            ->where('p.precio_venta_usd >', 0);

        if ($categoriaId) {
            $builder->where('p.categoria_id', $categoriaId);
        }

        if (!empty($search)) {
            $builder->groupStart()
                ->like('p.nombre', $search)
                ->orLike('p.sku', $search)
                ->orLike('p.codigo_barra', $search)
                ->groupEnd();
        }

        return $builder;
    }

    public function productos(): ResponseInterface
    {
        $search       = trim((string) ($this->request->getGet('q') ?? ''));
        $categoriaId  = $this->request->getGet('categoria_id') ? (int) $this->request->getGet('categoria_id') : null;
        $pageParam    = $this->request->getGet('page');
        $perPageParam = $this->request->getGet('per_page');

        $tasaInfo = $this->obtenerTasaActiva();
        $tasaVes  = $tasaInfo['tasa_ves'];

        if ($pageParam !== null || $perPageParam !== null) {
            $page    = max(1, (int) ($pageParam ?? 1));
            $perPage = max(5, min(60, (int) ($perPageParam ?? 12)));

            $cacheKey = null;
            if ($search === '') {
                $cacheKey = sprintf(
                    'productos:publico:v2:page_%d:pp_%d:cat_%s',
                    $page,
                    $perPage,
                    $categoriaId ?? 'all'
                );
                $cached = RedisService::getCached($cacheKey);
                if ($cached !== null && isset($cached['items'])) {
                    $items = array_map(
                        fn (array $p) => $this->formatearProductoPublico($p, $tasaVes),
                        $cached['items']
                    );

                    return $this->apiResponse([
                        'items'       => $items,
                        'pagination'  => $cached['pagination'],
                        'tasa_cambio' => $tasaInfo,
                    ], 'Catálogo público de productos obtenido (caché).');
                }
            }

            $total    = (int) $this->buildPublicQuery($search !== '' ? $search : null, $categoriaId)->countAllResults();
            $lastPage = max(1, (int) ceil($total / $perPage));
            $page     = min($page, $lastPage);
            $offset   = ($page - 1) * $perPage;

            $rows = $this->buildPublicQuery($search !== '' ? $search : null, $categoriaId)
                ->orderBy('p.nombre', 'ASC')
                ->limit($perPage, $offset)
                ->get()
                ->getResultArray();

            $resultado = [
                'items'      => $rows,
                'pagination' => [
                    'total'        => $total,
                    'per_page'     => $perPage,
                    'current_page' => $page,
                    'last_page'    => $lastPage,
                    'from'         => $total > 0 ? $offset + 1 : 0,
                    'to'           => min($offset + $perPage, $total),
                ],
            ];

            if ($cacheKey !== null) {
                RedisService::setCached($cacheKey, $resultado, 600);
            }

            $items = array_map(
                fn (array $p) => $this->formatearProductoPublico($p, $tasaVes),
                $resultado['items']
            );

            return $this->apiResponse([
                'items'       => $items,
                'pagination'  => $resultado['pagination'],
                'tasa_cambio' => $tasaInfo,
            ], 'Catálogo público de productos obtenido.');
        }

        $cacheKey = null;
        if ($search === '') {
            $cacheKey = 'productos:publico:v2:cat_' . ($categoriaId ?? 'all');
            $cached   = RedisService::getCached($cacheKey);
            if ($cached !== null) {
                $items = array_map(
                    fn (array $p) => $this->formatearProductoPublico($p, $tasaVes),
                    $cached
                );

                return $this->apiResponse([
                    'items'       => $items,
                    'tasa_cambio' => $tasaInfo,
                ], 'Catálogo público de productos obtenido (caché).');
            }
        }

        $productos = $this->buildPublicQuery($search !== '' ? $search : null, $categoriaId)
            ->orderBy('p.nombre', 'ASC')
            ->get()
            ->getResultArray();

        if ($cacheKey !== null) {
            RedisService::setCached($cacheKey, $productos, 600);
        }

        $items = array_map(
            fn (array $p) => $this->formatearProductoPublico($p, $tasaVes),
            $productos
        );

        return $this->apiResponse([
            'items'       => $items,
            'tasa_cambio' => $tasaInfo,
        ], 'Catálogo público de productos obtenido.');
    }

    public function producto($id = null): ResponseInterface
    {
        $productoId = (int) $id;
        if ($productoId <= 0) {
            return $this->apiError('ID de producto inválido.', 400, 'INVALID_ID');
        }

        $tasaInfo = $this->obtenerTasaActiva();
        $tasaVes  = $tasaInfo['tasa_ves'];

        $row = \Config\Database::connect()->table('productos p')
            ->select('p.*, c.nombre as categoria_nombre, uv.codigo as unidad_venta_codigo, uv.nombre as unidad_venta_nombre, uv.permite_decimales')
            ->join('categorias c', 'c.id = p.categoria_id', 'left')
            ->join('unidades_medida uv', 'uv.id = p.unidad_venta_id', 'left')
            ->where('p.id', $productoId)
            ->where('p.activo', 1)
            ->where('p.precio_venta_usd >', 0)
            ->get()
            ->getRowArray();

        if (!$row) {
            return $this->apiError('Producto no encontrado.', 404, 'NOT_FOUND');
        }

        $producto                = $this->formatearProductoPublico($row, $tasaVes);
        $producto['tasa_cambio'] = $tasaInfo;

        return $this->apiResponse($producto, 'Detalle público del producto obtenido.');
    }

    public function categorias(): ResponseInterface
    {
        $cacheKey = 'categorias:publico:v2:activas';
        $cached   = RedisService::getCached($cacheKey);
        if ($cached !== null) {
            return $this->apiResponse($cached, 'Categorías públicas obtenidas (caché).');
        }

        $rows = \Config\Database::connect()->table('categorias c')
            ->select('c.id, c.nombre, COUNT(p.id) as total_productos')
            ->join('productos p', 'p.categoria_id = c.id AND p.activo = 1 AND p.precio_venta_usd > 0', 'left')
            ->where('c.activo', 1)
            ->groupBy('c.id')
            ->having('total_productos >', 0)
            ->orderBy('c.nombre', 'ASC')
            ->get()
            ->getResultArray();

        foreach ($rows as &$r) {
            $r['id']              = (int) $r['id'];
            $r['total_productos'] = (int) $r['total_productos'];
        }

        RedisService::setCached($cacheKey, $rows, 1800);

        return $this->apiResponse($rows, 'Categorías públicas obtenidas.');
    }

    /**
     * Genera un CAPTCHA de suma simple almacenado en Redis (válido 10 minutos).
     */
    public function captcha(): ResponseInterface
    {
        $ip          = $this->obtenerIpCliente();
        $bloqueoRest = RedisService::getIpBlockRemaining('presupuestos', $ip);

        if ($bloqueoRest > 0) {
            return $this->apiError(
                'Has alcanzado el límite de presupuestos. Intenta nuevamente en ' . $this->formatearEspera($bloqueoRest) . '.',
                429,
                'IP_BLOCKED',
                ['retry_after' => $bloqueoRest]
            );
        }

        $a         = random_int(2, 12);
        $b         = random_int(1, 12);
        $answer    = $a + $b;
        $captchaId = bin2hex(random_bytes(12));

        if (!RedisService::saveCaptcha($captchaId, $answer, $ip, 600)) {
            return $this->apiError(
                'No se pudo generar la verificación de seguridad en este momento.',
                503,
                'REDIS_UNAVAILABLE'
            );
        }

        return $this->apiResponse([
            'captcha_id' => $captchaId,
            'pregunta'   => "¿Cuánto es {$a} + {$b}?",
            'expira_seg' => 600,
        ], 'CAPTCHA generado.');
    }

    /**
     * Crea un presupuesto público temporal almacenado en Redis por 24 horas (86400s).
     * Protegido con CAPTCHA de suma y bloqueo de 1 hora por IP ante abuso.
     */
    public function crearPresupuesto(): ResponseInterface
    {
        $ip          = $this->obtenerIpCliente();
        $bloqueoRest = RedisService::getIpBlockRemaining('presupuestos', $ip);
        if ($bloqueoRest > 0) {
            return $this->apiError(
                'Tu conexión se encuentra temporalmente bloqueada por 1 hora para evitar envíos repetitivos. Intenta nuevamente en ' . $this->formatearEspera($bloqueoRest) . '.',
                429,
                'IP_BLOCKED',
                ['retry_after' => $bloqueoRest]
            );
        }

        $payload          = $this->getRequestPayload();
        $captchaId        = trim((string) ($payload['captcha_id'] ?? ''));
        $captchaRespuesta = $payload['captcha_respuesta'] ?? null;

        if ($captchaId === '' || $captchaRespuesta === null || $captchaRespuesta === '' || !is_numeric($captchaRespuesta)) {
            return $this->apiError(
                'Por favor resuelve la suma de verificación antes de generar el presupuesto.',
                422,
                'INVALID_CAPTCHA'
            );
        }

        $captchaData = RedisService::consumeCaptcha($captchaId);
        if ($captchaData === null || (int) $captchaData['answer'] !== (int) $captchaRespuesta) {
            $failLimit = RedisService::checkRateLimit('captcha_fail:' . hash('sha256', $ip), self::MAX_FALLOS_CAPTCHA, 600);
            if (!$failLimit['allowed']) {
                RedisService::blockIp('presupuestos', $ip, self::BLOQUEO_SEGUNDOS);
                return $this->apiError(
                    'Demasiados intentos fallidos de verificación. Bloqueado por 1 hora.',
                    429,
                    'IP_BLOCKED',
                    ['retry_after' => self::BLOQUEO_SEGUNDOS]
                );
            }

            return $this->apiError(
                'La respuesta de la suma es incorrecta o expiró. Intenta con la nueva suma.',
                422,
                'INVALID_CAPTCHA'
            );
        }

        $rateLimit = RedisService::checkRateLimit(
            'presupuesto_create:' . hash('sha256', $ip),
            self::MAX_PRESUPUESTOS_POR_HORA,
            self::BLOQUEO_SEGUNDOS
        );

        if (!$rateLimit['allowed']) {
            RedisService::blockIp('presupuestos', $ip, self::BLOQUEO_SEGUNDOS);
            return $this->apiError(
                'Has alcanzado el límite de presupuestos permitidos por hora. Intenta nuevamente en 1 hora.',
                429,
                'IP_BLOCKED',
                ['retry_after' => self::BLOQUEO_SEGUNDOS]
            );
        }

        $clienteNombre = trim((string) ($payload['cliente_nombre'] ?? ''));
        $nota          = trim((string) ($payload['nota'] ?? ''));
        $itemsInput    = $payload['items'] ?? [];

        if (!is_array($itemsInput) || empty($itemsInput)) {
            return $this->apiError('Debes agregar al menos un producto para generar el presupuesto.', 422, 'EMPTY_QUOTE');
        }

        if (count($itemsInput) > 100) {
            return $this->apiError('El presupuesto no puede exceder 100 productos.', 422, 'TOO_MANY_ITEMS');
        }

        // Agrupar cantidades por producto_id si llegan repetidos
        $cantidadesPorId = [];
        foreach ($itemsInput as $idx => $it) {
            $productoId = (int) ($it['producto_id'] ?? $it['id'] ?? 0);
            $cantidad   = isset($it['cantidad']) ? round((float) $it['cantidad'], 3) : 0.0;

            if ($productoId <= 0 || $cantidad <= 0) {
                return $this->apiError(
                    'Ítem #' . ($idx + 1) . ': producto y cantidad deben ser válidos y mayores a cero.',
                    422,
                    'VALIDATION_ERROR'
                );
            }

            $cantidadesPorId[$productoId] = round(($cantidadesPorId[$productoId] ?? 0.0) + $cantidad, 3);
        }

        $ids = array_keys($cantidadesPorId);

        $rows = \Config\Database::connect()->table('productos p')
            ->select('p.*, c.nombre as categoria_nombre, uv.codigo as unidad_venta_codigo, uv.nombre as unidad_venta_nombre, uv.permite_decimales')
            ->join('categorias c', 'c.id = p.categoria_id', 'left')
            ->join('unidades_medida uv', 'uv.id = p.unidad_venta_id', 'left')
            ->whereIn('p.id', $ids)
            ->where('p.activo', 1)
            ->where('p.precio_venta_usd >', 0)
            ->get()
            ->getResultArray();

        $productosPorId = [];
        foreach ($rows as $row) {
            $productosPorId[(int) $row['id']] = $row;
        }

        $tasaInfo = $this->obtenerTasaActiva();
        $tasaVes  = $tasaInfo['tasa_ves'];

        $itemsCalculados = [];
        $totalUsd        = 0.00;
        $totalVes        = 0.00;

        foreach ($cantidadesPorId as $productoId => $cantidad) {
            if (!isset($productosPorId[$productoId])) {
                return $this->apiError(
                    "El producto ID {$productoId} no existe o no está disponible para presupuesto.",
                    404,
                    'PRODUCT_NOT_FOUND'
                );
            }

            $prod = $this->formatearProductoPublico($productosPorId[$productoId], $tasaVes);

            if (!$prod['permite_decimales']) {
                $cantidad = max(1, (int) round($cantidad));
            } else {
                $cantidad = max(0.1, round($cantidad, 3));
            }

            $subtotalUsd = round($prod['precio_final_usd'] * $cantidad, 2);
            $subtotalVes = round($subtotalUsd * $tasaVes, 2);

            $totalUsd += $subtotalUsd;
            $totalVes += $subtotalVes;

            $itemsCalculados[] = [
                'producto_id'         => $prod['id'],
                'sku'                 => $prod['sku'],
                'nombre'              => $prod['nombre'],
                'categoria_nombre'    => $prod['categoria_nombre'],
                'unidad_venta_codigo' => $prod['unidad_venta_codigo'],
                'unidad_venta_nombre' => $prod['unidad_venta_nombre'],
                'permite_decimales'   => $prod['permite_decimales'],
                'exento_iva'          => $prod['exento_iva'],
                'porcentaje_iva'      => $prod['porcentaje_iva'],
                'cantidad'            => $cantidad,
                'precio_final_usd'    => $prod['precio_final_usd'],
                'precio_final_ves'    => $prod['precio_final_ves'],
                'subtotal_usd'        => $subtotalUsd,
                'subtotal_ves'        => $subtotalVes,
                'disponible'          => $prod['disponible'],
            ];
        }

        $ttlSeconds = 86400; // 24 horas
        $now        = time();
        $creadoSql  = date('Y-m-d H:i:s', $now);
        $expiraSql  = date('Y-m-d H:i:s', $now + $ttlSeconds);
        $codigo     = strtoupper(bin2hex(random_bytes(4)));

        $clienteNombreLimpio = $clienteNombre !== '' ? mb_substr($clienteNombre, 0, 80) : null;
        $notaLimpia          = $nota !== '' ? mb_substr($nota, 0, 240) : null;
        $totalUsdRedondeado  = round($totalUsd, 2);
        $totalVesRedondeado  = round($totalVes, 2);

        // Persistir en MySQL para consulta histórica en FerrePOS (vigencia 24h y leyenda de vencido)
        $db = \Config\Database::connect();
        $db->transStart();

        $presupuestoModel = new PresupuestoModel();
        $detalleModel     = new PresupuestoDetalleModel();

        $presupuestoId = $presupuestoModel->insert([
            'codigo'         => $codigo,
            'origen'         => 'WEB',
            'cliente_nombre' => $clienteNombreLimpio,
            'nota'           => $notaLimpia,
            'tasa_aplicada'  => $tasaVes,
            'tasa_fuente'    => $tasaInfo['fuente'] ?? 'BCV Oficial',
            'total_items'    => count($itemsCalculados),
            'total_usd'      => $totalUsdRedondeado,
            'total_ves'      => $totalVesRedondeado,
            'estado'         => 'ACTIVO',
            'ip_origen'      => $ip,
            'creado_en'      => $creadoSql,
            'expira_en'      => $expiraSql,
        ], true);

        foreach ($itemsCalculados as $itCalc) {
            $detalleModel->insert([
                'presupuesto_id'      => $presupuestoId,
                'producto_id'         => $itCalc['producto_id'],
                'sku'                 => $itCalc['sku'],
                'nombre'              => $itCalc['nombre'],
                'categoria_nombre'    => $itCalc['categoria_nombre'],
                'unidad_venta_codigo' => $itCalc['unidad_venta_codigo'],
                'unidad_venta_nombre' => $itCalc['unidad_venta_nombre'],
                'permite_decimales'   => $itCalc['permite_decimales'] ? 1 : 0,
                'exento_iva'          => $itCalc['exento_iva'] ? 1 : 0,
                'porcentaje_iva'      => $itCalc['porcentaje_iva'],
                'cantidad'            => $itCalc['cantidad'],
                'precio_final_usd'    => $itCalc['precio_final_usd'],
                'precio_final_ves'    => $itCalc['precio_final_ves'],
                'subtotal_usd'        => $itCalc['subtotal_usd'],
                'subtotal_ves'        => $itCalc['subtotal_ves'],
            ]);
        }

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->apiError(
                'No se pudo almacenar el presupuesto en este momento.',
                500,
                'DB_TRANSACTION_ERROR'
            );
        }

        $presupuesto = [
            'id'                    => (int) $presupuestoId,
            'codigo'                => $codigo,
            'cliente_nombre'        => $clienteNombreLimpio,
            'nota'                  => $notaLimpia,
            'creado_en'             => date('c', $now),
            'expira_en'             => date('c', $now + $ttlSeconds),
            'ttl_segundos'          => $ttlSeconds,
            'ttl_restante_segundos' => $ttlSeconds,
            'tasa_cambio'           => $tasaInfo,
            'total_items'           => count($itemsCalculados),
            'total_usd'             => $totalUsdRedondeado,
            'total_ves'             => $totalVesRedondeado,
            'items'                 => $itemsCalculados,
        ];

        // También cachear en Redis con TTL de 24h para consultas públicas rápidas
        RedisService::savePresupuesto($codigo, $presupuesto, $ttlSeconds);

        return $this->apiResponse($presupuesto, 'Presupuesto generado y almacenado por 24 horas.', 201);
    }

    /**
     * Recupera un presupuesto temporal desde Redis (o respaldo MySQL si aún está dentro de 24h) por su código.
     */
    public function verPresupuesto(?string $codigo = null): ResponseInterface
    {
        $clean = strtoupper(trim((string) $codigo));
        if ($clean === '' || !preg_match('/^[A-Z0-9_-]{4,32}$/', $clean)) {
            return $this->apiError('Código de presupuesto inválido.', 400, 'INVALID_CODE');
        }

        $presupuesto = RedisService::getPresupuesto($clean);
        if ($presupuesto !== null) {
            return $this->apiResponse($presupuesto, 'Presupuesto obtenido exitosamente.');
        }

        // Respaldo desde MySQL si aún está activo y dentro de las 24 horas
        $row = (new PresupuestoModel())->where('codigo', $clean)->first();
        if ($row) {
            $enriquecido = PresupuestoModel::enriquecerEstado($row);
            if ($enriquecido['puede_facturar']) {
                $detalles = (new PresupuestoDetalleModel())
                    ->where('presupuesto_id', (int) $row['id'])
                    ->findAll();

                $items = array_map(static function (array $d): array {
                    return [
                        'producto_id'         => (int) $d['producto_id'],
                        'sku'                 => (string) ($d['sku'] ?? ''),
                        'nombre'              => (string) $d['nombre'],
                        'categoria_nombre'    => (string) ($d['categoria_nombre'] ?? 'General'),
                        'unidad_venta_codigo' => (string) ($d['unidad_venta_codigo'] ?? 'UND'),
                        'unidad_venta_nombre' => (string) ($d['unidad_venta_nombre'] ?? 'Unidad'),
                        'permite_decimales'   => (int) $d['permite_decimales'] === 1,
                        'exento_iva'          => (int) $d['exento_iva'] === 1,
                        'porcentaje_iva'      => round((float) $d['porcentaje_iva'], 2),
                        'cantidad'            => round((float) $d['cantidad'], 3),
                        'precio_final_usd'    => round((float) $d['precio_final_usd'], 2),
                        'precio_final_ves'    => round((float) $d['precio_final_ves'], 2),
                        'subtotal_usd'        => round((float) $d['subtotal_usd'], 2),
                        'subtotal_ves'        => round((float) $d['subtotal_ves'], 2),
                    ];
                }, $detalles);

                $presupuestoDb = [
                    'id'                    => (int) $row['id'],
                    'codigo'                => (string) $row['codigo'],
                    'cliente_nombre'        => $row['cliente_nombre'],
                    'nota'                  => $row['nota'],
                    'creado_en'             => date('c', strtotime((string) $row['creado_en'])),
                    'expira_en'             => date('c', strtotime((string) $row['expira_en'])),
                    'ttl_segundos'          => 86400,
                    'ttl_restante_segundos' => $enriquecido['tiempo_restante_segundos'],
                    'tasa_cambio'           => [
                        'tasa_ves' => round((float) $row['tasa_aplicada'], 4),
                        'fuente'   => (string) ($row['tasa_fuente'] ?? 'BCV Oficial'),
                    ],
                    'total_items'           => (int) $row['total_items'],
                    'total_usd'             => round((float) $row['total_usd'], 2),
                    'total_ves'             => round((float) $row['total_ves'], 2),
                    'items'                 => $items,
                ];

                if ($enriquecido['tiempo_restante_segundos'] > 0) {
                    RedisService::savePresupuesto($clean, $presupuestoDb, $enriquecido['tiempo_restante_segundos']);
                }

                return $this->apiResponse($presupuestoDb, 'Presupuesto obtenido exitosamente.');
            }
        }

        return $this->apiError(
            'El presupuesto no existe o expiró (vigencia máxima de 24 horas).',
            404,
            'PRESUPUESTO_NOT_FOUND'
        );
    }
}
