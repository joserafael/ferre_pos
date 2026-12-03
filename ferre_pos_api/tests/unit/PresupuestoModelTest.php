<?php

namespace Tests\Unit;

use App\Models\PresupuestoModel;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class PresupuestoModelTest extends TestCase
{
    public function testPresupuestoActivoDentroDe24HorasPuedeFacturar(): void
    {
        $now    = strtotime('2026-12-03 10:00:00');
        $row    = [
            'id'            => '12',
            'codigo'        => 'A1B2C3D4',
            'total_items'   => '3',
            'tasa_aplicada' => '45.5000',
            'total_usd'     => '25.00',
            'total_ves'     => '1137.50',
            'estado'        => 'ACTIVO',
            'creado_en'     => '2026-12-03 08:00:00',
            'expira_en'     => '2026-12-04 08:00:00',
        ];

        $enriquecido = PresupuestoModel::enriquecerEstado($row, $now);

        $this->assertSame('ACTIVO', $enriquecido['estado_efectivo']);
        $this->assertFalse($enriquecido['esta_vencido']);
        $this->assertTrue($enriquecido['puede_facturar']);
        $this->assertSame(79200, $enriquecido['tiempo_restante_segundos']);
    }

    public function testPresupuestoPasadas24HorasSeMarcaComoVencidoYNoPuedeFacturar(): void
    {
        $now = strtotime('2026-12-04 08:00:01');
        $row = [
            'id'            => '13',
            'codigo'        => 'DEADBEEF',
            'total_items'   => '1',
            'tasa_aplicada' => '45.5000',
            'total_usd'     => '10.00',
            'total_ves'     => '455.00',
            'estado'        => 'ACTIVO',
            'creado_en'     => '2026-12-03 08:00:00',
            'expira_en'     => '2026-12-04 08:00:00',
        ];

        $enriquecido = PresupuestoModel::enriquecerEstado($row, $now);

        $this->assertSame('VENCIDO', $enriquecido['estado_efectivo']);
        $this->assertTrue($enriquecido['esta_vencido']);
        $this->assertFalse($enriquecido['puede_facturar']);
        $this->assertSame(0, $enriquecido['tiempo_restante_segundos']);
    }

    public function testPresupuestoFacturadoMantieneEstadoFacturado(): void
    {
        $now = strtotime('2026-12-05 12:00:00');
        $row = [
            'id'            => '14',
            'codigo'        => 'CAFE1234',
            'total_items'   => '2',
            'tasa_aplicada' => '45.5000',
            'total_usd'     => '50.00',
            'total_ves'     => '2275.00',
            'estado'        => 'FACTURADO',
            'venta_id'      => '99',
            'creado_en'     => '2026-12-03 08:00:00',
            'expira_en'     => '2026-12-04 08:00:00',
        ];

        $enriquecido = PresupuestoModel::enriquecerEstado($row, $now);

        $this->assertSame('FACTURADO', $enriquecido['estado_efectivo']);
        $this->assertFalse($enriquecido['esta_vencido']);
        $this->assertFalse($enriquecido['puede_facturar']);
        $this->assertSame(99, $enriquecido['venta_id']);
    }
}
