<?php

namespace App\Models;

use CodeIgniter\Model;

class PresupuestoModel extends Model
{
    protected $table         = 'presupuestos';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $useTimestamps = false;
    protected $allowedFields = [
        'codigo',
        'origen',
        'cliente_nombre',
        'nota',
        'tasa_aplicada',
        'tasa_fuente',
        'total_items',
        'total_usd',
        'total_ves',
        'estado',
        'venta_id',
        'facturado_por',
        'facturado_at',
        'ip_origen',
        'creado_en',
        'expira_en',
    ];

    /**
     * Calcula el estado efectivo y vigencia de un presupuesto (ventana de 24 horas).
     */
    public static function enriquecerEstado(array $row, ?int $nowTimestamp = null): array
    {
        $now       = $nowTimestamp ?? time();
        $expiraTs  = !empty($row['expira_en']) ? strtotime((string) $row['expira_en']) : 0;
        $estadoDb  = strtoupper((string) ($row['estado'] ?? 'ACTIVO'));
        $restante  = $expiraTs > $now ? ($expiraTs - $now) : 0;
        $vencido   = $estadoDb === 'ACTIVO' && $restante <= 0;

        $estadoEfectivo = $vencido ? 'VENCIDO' : $estadoDb;

        $row['id']                       = isset($row['id']) ? (int) $row['id'] : null;
        $row['total_items']              = (int) ($row['total_items'] ?? 0);
        $row['tasa_aplicada']            = round((float) ($row['tasa_aplicada'] ?? 0), 4);
        $row['total_usd']                = round((float) ($row['total_usd'] ?? 0), 2);
        $row['total_ves']                = round((float) ($row['total_ves'] ?? 0), 2);
        $row['venta_id']                 = !empty($row['venta_id']) ? (int) $row['venta_id'] : null;
        $row['facturado_por']            = !empty($row['facturado_por']) ? (int) $row['facturado_por'] : null;
        $row['estado']                   = $estadoDb;
        $row['estado_efectivo']          = $estadoEfectivo;
        $row['esta_vencido']             = $vencido;
        $row['puede_facturar']           = ($estadoDb === 'ACTIVO' && !$vencido);
        $row['tiempo_restante_segundos'] = ($estadoDb === 'ACTIVO' && !$vencido) ? $restante : 0;

        return $row;
    }
}
