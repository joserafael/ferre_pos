<?php

namespace App\Controllers\Api;

use App\Libraries\RedisService;
use App\Models\PresupuestoDetalleModel;
use App\Models\PresupuestoModel;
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

    public function show($identificador = null): ResponseInterface
    {
        $row = $this->buscarPresupuestoRow($identificador);
        if (!$row) {
            return $this->apiError('Presupuesto no encontrado.', 404, 'NOT_FOUND');
        }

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

        return $this->apiResponse($presupuesto, 'Detalle del presupuesto obtenido.');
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
