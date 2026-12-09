<?php

namespace App\Controllers\Api;

use App\Libraries\RedisService;
use App\Models\PresupuestoDetalleModel;
use App\Models\PresupuestoModel;
use App\Models\TasaCambioModel;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Gestión de Presupuestos Web (provenientes de ferreterialabajadita.com) dentro de FerrePOS.
 * Permite listar presupuestos activos (vigencia 24h), vencidos y facturados,
 * y preparar presupuestos activos para enviarlos directamente a facturación en el POS.
 */
class PresupuestoController extends ApiController
{
    private function buscarPresupuestoRow($identificador): ?array
    {
        $idStr = trim((string) $identificador);
        if ($idStr === '') {
            return null;
        }

        $db = \Config\Database::connect();
        $builder = $db->table('presupuestos p')
            ->select('p.*, v.numero_factura, u.nombre as facturado_por_nombre')
            ->join('ventas v', 'v.id = p.venta_id', 'left')
            ->join('usuarios u', 'u.id = p.facturado_por', 'left');

        if (ctype_digit($idStr)) {
            $builder->where('p.id', (int) $idStr);
        } else {
            $builder->where('p.codigo', strtoupper($idStr));
        }

        return $builder->get()->getRowArray() ?: null;
    }

    public function index(): ResponseInterface
    {
        $estado = strtoupper(trim((string) ($this->request->getGet('estado') ?? '')));
        $q      = trim((string) ($this->request->getGet('q') ?? ''));
        $nowSql = date('Y-m-d H:i:s');
        $nowTs  = time();

        $db = \Config\Database::connect();
        $crearBuilder = static function () use ($db, $estado, $q, $nowSql) {
            $b = $db->table('presupuestos p')
                ->select('p.*, v.numero_factura, u.nombre as facturado_por_nombre')
                ->join('ventas v', 'v.id = p.venta_id', 'left')
                ->join('usuarios u', 'u.id = p.facturado_por', 'left');

            if ($estado === 'ACTIVO') {
                $b->where('p.estado', 'ACTIVO')
                    ->where('p.expira_en >', $nowSql);
            } elseif ($estado === 'VENCIDO') {
                $b->where('p.estado', 'ACTIVO')
                    ->where('p.expira_en <=', $nowSql);
            } elseif (in_array($estado, ['FACTURADO', 'ANULADO'], true)) {
                $b->where('p.estado', $estado);
            }

            if ($q !== '') {
                $b->groupStart()
                    ->like('p.codigo', $q)
                    ->orLike('p.cliente_nombre', $q)
                    ->orLike('p.nota', $q)
                    ->orLike('v.numero_factura', $q)
                    ->groupEnd();
            }

            return $b;
        };

        // Resumen global de contadores por estado
        $resumenRow = $db->table('presupuestos')
            ->select(
                'COUNT(*) as total, ' .
                "SUM(CASE WHEN estado = 'ACTIVO' AND expira_en > " . $db->escape($nowSql) . ' THEN 1 ELSE 0 END) as activos, ' .
                "SUM(CASE WHEN estado = 'ACTIVO' AND expira_en <= " . $db->escape($nowSql) . ' THEN 1 ELSE 0 END) as vencidos, ' .
                "SUM(CASE WHEN estado = 'FACTURADO' THEN 1 ELSE 0 END) as facturados"
            )
            ->get()
            ->getRowArray() ?? [];

        $resumen = [
            'total'      => (int) ($resumenRow['total'] ?? 0),
            'activos'    => (int) ($resumenRow['activos'] ?? 0),
            'vencidos'   => (int) ($resumenRow['vencidos'] ?? 0),
            'facturados' => (int) ($resumenRow['facturados'] ?? 0),
        ];

        $paginar = $this->wantsPagination();
        if ($paginar) {
            [$page, $perPage] = $this->getPaginationParams(25);
            $total            = (int) $crearBuilder()->countAllResults();
            $meta             = $this->buildPaginationMeta($total, $page, $perPage);
            $offset           = ($meta['current_page'] - 1) * $perPage;
            $rows             = $crearBuilder()
                ->orderBy('p.id', 'DESC')
                ->limit($perPage, $offset)
                ->get()
                ->getResultArray();
        } else {
            $rows = $crearBuilder()
                ->orderBy('p.id', 'DESC')
                ->limit(100)
                ->get()
                ->getResultArray();
        }

        $items = array_map(
            static fn (array $r) => PresupuestoModel::enriquecerEstado($r, $nowTs),
            $rows
        );

        if ($paginar) {
            return $this->apiResponse([
                'items'      => $items,
                'pagination' => $meta,
                'resumen'    => $resumen,
            ], 'Listado paginado de presupuestos obtenido.');
        }

        return $this->apiResponse([
            'items'   => $items,
            'resumen' => $resumen,
        ], 'Listado de presupuestos obtenido.');
    }

    private function construirDetallePresupuesto(array $row): array
    {
        $presupuesto = PresupuestoModel::enriquecerEstado($row);

        $db = \Config\Database::connect();
        $detalles = $db->table('presupuesto_detalles d')
            ->select(
                'd.*, pr.stock_actual as stock_actual_vivo, pr.precio_venta_usd as precio_base_actual_usd, ' .
                'pr.activo as producto_activo, pr.exento_iva as exento_iva_actual, pr.porcentaje_iva as porcentaje_iva_actual'
            )
            ->join('productos pr', 'pr.id = d.producto_id', 'left')
            ->where('d.presupuesto_id', (int) $row['id'])
            ->get()
            ->getResultArray();

        $items = [];
        foreach ($detalles as $d) {
            $prodId     = (int) $d['producto_id'];
            $stockVivo  = $d['stock_actual_vivo'] !== null ? round((float) $d['stock_actual_vivo'], 3) : 0.000;
            $reservado  = RedisService::getReservedStock($prodId);
            $disponible = max(0.000, round($stockVivo - $reservado, 3));

            $items[] = [
                'id'                  => (int) $d['id'],
                'producto_id'         => $prodId,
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
                'producto_activo'     => (int) ($d['producto_activo'] ?? 0) === 1,
                'stock_disponible'    => $disponible,
                'stock_suficiente'    => $disponible >= round((float) $d['cantidad'], 3),
            ];
        }

        $presupuesto['items'] = $items;

        return $presupuesto;
    }

    public function show($identificador = null): ResponseInterface
    {
        $row = $this->buscarPresupuestoRow($identificador);
        if (!$row) {
            return $this->apiError('Presupuesto no encontrado.', 404, 'NOT_FOUND');
        }

        return $this->apiResponse($this->construirDetallePresupuesto($row), 'Detalle del presupuesto obtenido.');
    }

    /**
     * Edita un presupuesto (activo o vencido): permite agregar/quitar productos,
     * ajustar cantidades, actualizar cliente/nota y actualizar a la tasa de cambio vigente
     * renovando la vigencia por 24 horas para poder facturarlo.
     */
    public function update($identificador = null): ResponseInterface
    {
        $row = $this->buscarPresupuestoRow($identificador);
        if (!$row) {
            return $this->apiError('Presupuesto no encontrado.', 404, 'NOT_FOUND');
        }

        $presupuesto = PresupuestoModel::enriquecerEstado($row);

        if ($presupuesto['estado_efectivo'] === 'FACTURADO') {
            return $this->apiError(
                'Este presupuesto ya fue facturado' . (!empty($presupuesto['numero_factura']) ? " ({$presupuesto['numero_factura']})" : '') . ' y no puede editarse.',
                409,
                'PRESUPUESTO_ALREADY_BILLED'
            );
        }

        if ($presupuesto['estado_efectivo'] === 'ANULADO') {
            return $this->apiError('Este presupuesto se encuentra anulado y no puede editarse.', 422, 'PRESUPUESTO_CANCELLED');
        }

        $payload = $this->getRequestPayload();

        $clienteNombre = array_key_exists('cliente_nombre', $payload)
            ? trim((string) ($payload['cliente_nombre'] ?? ''))
            : (string) ($row['cliente_nombre'] ?? '');
        $nota = array_key_exists('nota', $payload)
            ? trim((string) ($payload['nota'] ?? ''))
            : (string) ($row['nota'] ?? '');

        $clienteNombreLimpio = $clienteNombre !== '' ? mb_substr($clienteNombre, 0, 80) : null;
        $notaLimpia          = $nota !== '' ? mb_substr($nota, 0, 240) : null;

        $estabaVencido  = (bool) $presupuesto['esta_vencido'];
        $actualizarTasa = $estabaVencido || !empty($payload['actualizar_tasa']);

        if ($actualizarTasa) {
            $tasaActiva = (new TasaCambioModel())->getActiva();
            $tasaVes    = $tasaActiva ? round((float) $tasaActiva['tasa_ves'], 4) : 1.0000;
            $tasaFuente = $tasaActiva ? (string) ($tasaActiva['fuente'] ?? 'BCV Oficial') : 'Referencial';
        } else {
            $tasaVes    = round((float) $row['tasa_aplicada'], 4);
            $tasaFuente = (string) ($row['tasa_fuente'] ?? 'BCV Oficial');
        }

        $detalleModel = new PresupuestoDetalleModel();
        if (array_key_exists('items', $payload)) {
            $itemsInput = $payload['items'];
            if (!is_array($itemsInput) || empty($itemsInput)) {
                return $this->apiError('El presupuesto debe contener al menos un producto.', 422, 'EMPTY_QUOTE');
            }
            if (count($itemsInput) > 100) {
                return $this->apiError('El presupuesto no puede exceder 100 productos.', 422, 'TOO_MANY_ITEMS');
            }
        } else {
            $itemsInput = $detalleModel->where('presupuesto_id', (int) $row['id'])->findAll();
            if (empty($itemsInput)) {
                return $this->apiError('El presupuesto no contiene productos.', 422, 'EMPTY_QUOTE');
            }
        }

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

        $db  = \Config\Database::connect();
        $ids = array_keys($cantidadesPorId);

        $prodRows = $db->table('productos p')
            ->select('p.*, c.nombre as categoria_nombre, uv.codigo as unidad_venta_codigo, uv.nombre as unidad_venta_nombre, uv.permite_decimales')
            ->join('categorias c', 'c.id = p.categoria_id', 'left')
            ->join('unidades_medida uv', 'uv.id = p.unidad_venta_id', 'left')
            ->whereIn('p.id', $ids)
            ->where('p.activo', 1)
            ->where('p.precio_venta_usd >', 0)
            ->get()
            ->getResultArray();

        $productosPorId = [];
        foreach ($prodRows as $pr) {
            $productosPorId[(int) $pr['id']] = $pr;
        }

        $itemsCalculados = [];
        $totalUsd        = 0.00;
        $totalVes        = 0.00;

        foreach ($cantidadesPorId as $productoId => $cantidad) {
            if (!isset($productosPorId[$productoId])) {
                return $this->apiError(
                    "El producto ID {$productoId} no existe o no está activo para presupuesto.",
                    422,
                    'PRODUCT_NOT_FOUND'
                );
            }

            $p              = $productosPorId[$productoId];
            $permiteDec     = (int) ($p['permite_decimales'] ?? 0) === 1;
            $cantidadFinal  = $permiteDec ? max(0.001, round($cantidad, 3)) : (float) max(1, (int) round($cantidad));
            $precioBaseUsd  = round((float) $p['precio_venta_usd'], 2);
            $exentoIva      = (int) ($p['exento_iva'] ?? 0) === 1;
            $porcentajeIva  = $exentoIva ? 0.00 : round((float) ($p['porcentaje_iva'] ?? 16.00), 2);
            $ivaUsd         = round($precioBaseUsd * ($porcentajeIva / 100), 2);
            $precioFinalUsd = round($precioBaseUsd + $ivaUsd, 2);
            $precioFinalVes = round($precioFinalUsd * $tasaVes, 2);
            $subtotalUsd    = round($precioFinalUsd * $cantidadFinal, 2);
            $subtotalVes    = round($subtotalUsd * $tasaVes, 2);

            $totalUsd += $subtotalUsd;
            $totalVes += $subtotalVes;

            $itemsCalculados[] = [
                'presupuesto_id'      => (int) $row['id'],
                'producto_id'         => (int) $p['id'],
                'sku'                 => (string) ($p['sku'] ?? ''),
                'nombre'              => (string) $p['nombre'],
                'categoria_nombre'    => (string) ($p['categoria_nombre'] ?? 'General'),
                'unidad_venta_codigo' => (string) ($p['unidad_venta_codigo'] ?? 'UND'),
                'unidad_venta_nombre' => (string) ($p['unidad_venta_nombre'] ?? 'Unidad'),
                'permite_decimales'   => $permiteDec ? 1 : 0,
                'exento_iva'          => $exentoIva ? 1 : 0,
                'porcentaje_iva'      => $porcentajeIva,
                'cantidad'            => $cantidadFinal,
                'precio_final_usd'    => $precioFinalUsd,
                'precio_final_ves'    => $precioFinalVes,
                'subtotal_usd'        => $subtotalUsd,
                'subtotal_ves'        => $subtotalVes,
            ];
        }

        $now        = time();
        $ttlSeconds = 86400;
        $expiraEn   = ($estabaVencido || $actualizarTasa || !empty($payload['renovar_vigencia']))
            ? date('Y-m-d H:i:s', $now + $ttlSeconds)
            : (string) $row['expira_en'];

        $db->transStart();

        (new PresupuestoModel())->update((int) $row['id'], [
            'cliente_nombre' => $clienteNombreLimpio,
            'nota'           => $notaLimpia,
            'tasa_aplicada'  => $tasaVes,
            'tasa_fuente'    => $tasaFuente,
            'total_items'    => count($itemsCalculados),
            'total_usd'      => round($totalUsd, 2),
            'total_ves'      => round($totalVes, 2),
            'estado'         => 'ACTIVO',
            'expira_en'      => $expiraEn,
        ]);

        $detalleModel->where('presupuesto_id', (int) $row['id'])->delete();
        foreach ($itemsCalculados as $itCalc) {
            $detalleModel->insert($itCalc);
        }

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->apiError(
                'No se pudo actualizar el presupuesto en este momento.',
                500,
                'DB_TRANSACTION_ERROR'
            );
        }

        $rowActualizada = $this->buscarPresupuestoRow((int) $row['id']);
        $detalleActualizado = $this->construirDetallePresupuesto($rowActualizada);

        // Sincronizar caché en Redis con la vigencia restante
        $ttlRestante = (int) ($detalleActualizado['tiempo_restante_segundos'] ?? 0);
        if ($ttlRestante > 0 && !empty($detalleActualizado['codigo'])) {
            RedisService::savePresupuesto((string) $detalleActualizado['codigo'], [
                'id'                    => (int) $detalleActualizado['id'],
                'codigo'                => (string) $detalleActualizado['codigo'],
                'cliente_nombre'        => $detalleActualizado['cliente_nombre'],
                'nota'                  => $detalleActualizado['nota'],
                'creado_en'             => date('c', strtotime((string) $detalleActualizado['creado_en'])),
                'expira_en'             => date('c', strtotime((string) $detalleActualizado['expira_en'])),
                'ttl_segundos'          => $ttlSeconds,
                'ttl_restante_segundos' => $ttlRestante,
                'tasa_cambio'           => [
                    'tasa_ves' => $tasaVes,
                    'fuente'   => $tasaFuente,
                ],
                'total_items'           => (int) $detalleActualizado['total_items'],
                'total_usd'             => (float) $detalleActualizado['total_usd'],
                'total_ves'             => (float) $detalleActualizado['total_ves'],
                'items'                 => $detalleActualizado['items'],
            ], $ttlRestante);
        }

        return $this->apiResponse(
            $detalleActualizado,
            $estabaVencido
                ? 'Presupuesto actualizado con la tasa vigente y reactivado por 24 horas.'
                : 'Presupuesto actualizado correctamente.'
        );
    }

    /**
     * Valida que un presupuesto esté activo (dentro del plazo de 24 horas) y devuelve
     * los productos actualizados en el formato requerido por el POS para facturar.
     */
    public function prepararFacturacion($identificador = null): ResponseInterface
    {
        $row = $this->buscarPresupuestoRow($identificador);
        if (!$row) {
            return $this->apiError('Presupuesto no encontrado.', 404, 'NOT_FOUND');
        }

        $presupuesto = PresupuestoModel::enriquecerEstado($row);

        if ($presupuesto['estado_efectivo'] === 'FACTURADO') {
            return $this->apiError(
                'Este presupuesto ya fue facturado' . (!empty($presupuesto['numero_factura']) ? " ({$presupuesto['numero_factura']})" : '') . '.',
                409,
                'PRESUPUESTO_ALREADY_BILLED'
            );
        }

        if ($presupuesto['estado_efectivo'] === 'ANULADO') {
            return $this->apiError('Este presupuesto se encuentra anulado y no puede facturarse.', 422, 'PRESUPUESTO_CANCELLED');
        }

        if ($presupuesto['esta_vencido'] || !$presupuesto['puede_facturar']) {
            return $this->apiError(
                'Este presupuesto está vencido (superó el plazo de 24 horas) y no puede enviarse a facturación.',
                422,
                'PRESUPUESTO_EXPIRED'
            );
        }

        $detalles = (new PresupuestoDetalleModel())
            ->where('presupuesto_id', (int) $row['id'])
            ->findAll();

        if (empty($detalles)) {
            return $this->apiError('El presupuesto no contiene productos para facturar.', 422, 'EMPTY_QUOTE');
        }

        $productoIds = array_values(array_unique(array_map(static fn ($d) => (int) $d['producto_id'], $detalles)));

        $db = \Config\Database::connect();
        $prodRows = $db->table('productos p')
            ->select(
                'p.*, c.nombre as categoria_nombre, ' .
                'uc.codigo as unidad_compra_codigo, uc.nombre as unidad_compra_nombre, ' .
                'uv.codigo as unidad_venta_codigo, uv.nombre as unidad_venta_nombre, uv.permite_decimales'
            )
            ->join('categorias c', 'c.id = p.categoria_id', 'left')
            ->join('unidades_medida uc', 'uc.id = p.unidad_compra_id', 'left')
            ->join('unidades_medida uv', 'uv.id = p.unidad_venta_id', 'left')
            ->whereIn('p.id', $productoIds)
            ->get()
            ->getResultArray();

        $prodsById = [];
        foreach ($prodRows as $pr) {
            $prodsById[(int) $pr['id']] = $pr;
        }

        $itemsPos     = [];
        $advertencias = [];

        foreach ($detalles as $det) {
            $prodId     = (int) $det['producto_id'];
            $solicitada = round((float) $det['cantidad'], 3);

            if (!isset($prodsById[$prodId]) || (int) $prodsById[$prodId]['activo'] !== 1) {
                $advertencias[] = "El producto \"{$det['nombre']}\" ya no está activo y fue omitido.";
                continue;
            }

            $prod       = $prodsById[$prodId];
            $stockFis   = round((float) $prod['stock_actual'], 3);
            $reservado  = RedisService::getReservedStock($prodId);
            $disponible = max(0.000, round($stockFis - $reservado, 3));

            if ($disponible <= 0) {
                $advertencias[] = "Sin stock disponible para \"{$prod['nombre']}\" (solicitado: {$solicitada}).";
                continue;
            }

            $permiteDec = (int) ($prod['permite_decimales'] ?? 0) === 1;
            $aCargar    = min($solicitada, $disponible);
            if (!$permiteDec) {
                $aCargar = (float) floor($aCargar);
            } else {
                $aCargar = round($aCargar, 3);
            }

            if ($aCargar <= 0) {
                $advertencias[] = "Stock insuficiente para \"{$prod['nombre']}\" (disponible: {$disponible}).";
                continue;
            }

            if ($aCargar < $solicitada) {
                $advertencias[] = "Cantidad ajustada para \"{$prod['nombre']}\": presupuestado {$solicitada}, disponible {$aCargar}.";
            }

            $prodFormateado = [
                'id'                   => (int) $prod['id'],
                'codigo_barra'         => $prod['codigo_barra'],
                'sku'                  => $prod['sku'],
                'nombre'               => $prod['nombre'],
                'categoria_id'         => (int) $prod['categoria_id'],
                'categoria_nombre'     => $prod['categoria_nombre'] ?? 'General',
                'unidad_compra_id'     => (int) $prod['unidad_compra_id'],
                'unidad_venta_id'      => (int) $prod['unidad_venta_id'],
                'unidad_venta_codigo'  => $prod['unidad_venta_codigo'] ?? 'UND',
                'unidad_venta_nombre'  => $prod['unidad_venta_nombre'] ?? 'Unidad',
                'permite_decimales'    => (int) ($prod['permite_decimales'] ?? 0),
                'factor_conversion'    => (float) $prod['factor_conversion'],
                'costo_usd'            => (float) $prod['costo_usd'],
                'precio_venta_usd'     => (float) $prod['precio_venta_usd'],
                'porcentaje_iva'       => (float) $prod['porcentaje_iva'],
                'exento_iva'           => (int) $prod['exento_iva'],
                'stock_actual'         => $disponible,
                'stock_minimo'         => (float) $prod['stock_minimo'],
                'activo'               => (int) $prod['activo'],
            ];

            $itemsPos[] = [
                'producto'            => $prodFormateado,
                'cantidad_solicitada' => $solicitada,
                'cantidad_disponible' => $disponible,
                'cantidad_a_cargar'   => $aCargar,
            ];
        }

        if (empty($itemsPos)) {
            return $this->apiError(
                'Ninguno de los productos de este presupuesto tiene stock disponible actualmente.',
                422,
                'NO_STOCK_FOR_QUOTE',
                ['advertencias' => $advertencias]
            );
        }

        return $this->apiResponse([
            'presupuesto'  => $presupuesto,
            'items_pos'    => $itemsPos,
            'advertencias' => $advertencias,
        ], 'Presupuesto listo para cargar en el Punto de Venta.');
    }
}
