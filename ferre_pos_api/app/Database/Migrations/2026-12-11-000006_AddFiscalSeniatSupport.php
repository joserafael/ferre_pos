<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddFiscalSeniatSupport extends Migration
{
    public function up(): void
    {
        // 1. Columnas fiscales SENIAT en tabla `ventas` (SNAT/2024/000102 y SNAT/2024/000121)
        $this->forge->addColumn('ventas', [
            'tipo_emision' => [
                'type'       => 'ENUM',
                'constraint' => ['NO_FISCAL', 'IMPRENTA_DIGITAL', 'IMPRESORA_FISCAL'],
                'default'    => 'NO_FISCAL',
                'after'      => 'estado',
            ],
            'estado_fiscal' => [
                'type'       => 'ENUM',
                'constraint' => ['PENDIENTE', 'EMITIDA', 'ERROR', 'ANULADA'],
                'null'       => true,
                'default'    => null,
                'after'      => 'tipo_emision',
            ],
            'numero_factura_fiscal' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
                'after'      => 'estado_fiscal',
            ],
            'numero_control_fiscal' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
                'after'      => 'numero_factura_fiscal',
            ],
            'serial_maquina_fiscal' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
                'after'      => 'numero_control_fiscal',
            ],
            'numero_nota_credito_fiscal' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
                'after'      => 'serial_maquina_fiscal',
            ],
            'base_imponible_ves' => [
                'type'       => 'DECIMAL',
                'constraint' => '14,2',
                'default'    => '0.00',
                'after'      => 'numero_nota_credito_fiscal',
            ],
            'monto_exento_ves' => [
                'type'       => 'DECIMAL',
                'constraint' => '14,2',
                'default'    => '0.00',
                'after'      => 'base_imponible_ves',
            ],
            'monto_iva_ves' => [
                'type'       => 'DECIMAL',
                'constraint' => '14,2',
                'default'    => '0.00',
                'after'      => 'monto_exento_ves',
            ],
            'base_igtf_ves' => [
                'type'       => 'DECIMAL',
                'constraint' => '14,2',
                'default'    => '0.00',
                'after'      => 'monto_iva_ves',
            ],
            'monto_igtf_ves' => [
                'type'       => 'DECIMAL',
                'constraint' => '14,2',
                'default'    => '0.00',
                'after'      => 'base_igtf_ves',
            ],
            'monto_igtf_usd' => [
                'type'       => 'DECIMAL',
                'constraint' => '14,2',
                'default'    => '0.00',
                'after'      => 'monto_igtf_ves',
            ],
            'url_pdf_fiscal' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'after'      => 'monto_igtf_usd',
            ],
            'respuesta_fiscal_raw' => [
                'type' => 'JSON',
                'null' => true,
                'after' => 'url_pdf_fiscal',
            ],
        ]);

        // 2. Configuración del modo fiscal SENIAT en `configuracion_empresa`
        $this->forge->addColumn('configuracion_empresa', [
            'modo_fiscal_activo' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'after'      => 'whatsapp',
            ],
            'tipo_emision_default' => [
                'type'       => 'ENUM',
                'constraint' => ['NO_FISCAL', 'IMPRENTA_DIGITAL', 'IMPRESORA_FISCAL'],
                'default'    => 'NO_FISCAL',
                'after'      => 'modo_fiscal_activo',
            ],
            'permitir_elegir_modo_pos' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 1,
                'after'      => 'tipo_emision_default',
            ],
            'fiscal_sandbox' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 1,
                'after'      => 'permitir_elegir_modo_pos',
            ],
            'imprenta_proveedor' => [
                'type'       => 'VARCHAR',
                'constraint' => 60,
                'default'    => 'THE_FACTORY_HKA',
                'after'      => 'fiscal_sandbox',
            ],
            'imprenta_api_url' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'after'      => 'imprenta_proveedor',
            ],
            'imprenta_api_token' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'after'      => 'imprenta_api_url',
            ],
            'impresora_spooler_url' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'default'    => 'http://127.0.0.1:8123',
                'after'      => 'imprenta_api_token',
            ],
            'impresora_serial' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
                'after'      => 'impresora_spooler_url',
            ],
            'igtf_activo' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 1,
                'after'      => 'impresora_serial',
            ],
            'igtf_porcentaje' => [
                'type'       => 'DECIMAL',
                'constraint' => '5,2',
                'default'    => '3.00',
                'after'      => 'igtf_activo',
            ],
            'limite_consumidor_final_ves' => [
                'type'       => 'DECIMAL',
                'constraint' => '14,2',
                'default'    => '0.00',
                'after'      => 'igtf_porcentaje',
            ],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('ventas', [
            'tipo_emision',
            'estado_fiscal',
            'numero_factura_fiscal',
            'numero_control_fiscal',
            'serial_maquina_fiscal',
            'numero_nota_credito_fiscal',
            'base_imponible_ves',
            'monto_exento_ves',
            'monto_iva_ves',
            'base_igtf_ves',
            'monto_igtf_ves',
            'monto_igtf_usd',
            'url_pdf_fiscal',
            'respuesta_fiscal_raw',
        ]);

        $this->forge->dropColumn('configuracion_empresa', [
            'modo_fiscal_activo',
            'tipo_emision_default',
            'permitir_elegir_modo_pos',
            'fiscal_sandbox',
            'imprenta_proveedor',
            'imprenta_api_url',
            'imprenta_api_token',
            'impresora_spooler_url',
            'impresora_serial',
            'igtf_activo',
            'igtf_porcentaje',
            'limite_consumidor_final_ves',
        ]);
    }
}
