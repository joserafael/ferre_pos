<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreatePresupuestosTables extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'codigo' => [
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'origen' => [
                'type'       => 'VARCHAR',
                'constraint' => 40,
                'default'    => 'WEB',
            ],
            'cliente_nombre' => [
                'type'       => 'VARCHAR',
                'constraint' => 120,
                'null'       => true,
            ],
            'nota' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'tasa_aplicada' => [
                'type'       => 'DECIMAL',
                'constraint' => '12,4',
                'default'    => '1.0000',
            ],
            'tasa_fuente' => [
                'type'       => 'VARCHAR',
                'constraint' => 80,
                'null'       => true,
            ],
            'total_items' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'default'    => 0,
            ],
            'total_usd' => [
                'type'       => 'DECIMAL',
                'constraint' => '14,2',
                'default'    => '0.00',
            ],
            'total_ves' => [
                'type'       => 'DECIMAL',
                'constraint' => '14,2',
                'default'    => '0.00',
            ],
            'estado' => [
                'type'       => 'ENUM',
                'constraint' => ['ACTIVO', 'FACTURADO', 'ANULADO'],
                'default'    => 'ACTIVO',
            ],
            'venta_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
            ],
            'facturado_por' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
            ],
            'facturado_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'ip_origen' => [
                'type'       => 'VARCHAR',
                'constraint' => 45,
                'null'       => true,
            ],
            'creado_en' => [
                'type' => 'DATETIME',
            ],
            'expira_en' => [
                'type' => 'DATETIME',
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('codigo');
        $this->forge->addKey(['estado', 'expira_en']);
        $this->forge->addKey('creado_en');
        $this->forge->addForeignKey('venta_id', 'ventas', 'id', 'SET NULL', 'RESTRICT');
        $this->forge->addForeignKey('facturado_por', 'usuarios', 'id', 'SET NULL', 'RESTRICT');
        $this->forge->createTable('presupuestos', true);

        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'presupuesto_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'producto_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'sku' => [
                'type'       => 'VARCHAR',
                'constraint' => 60,
                'null'       => true,
            ],
            'nombre' => [
                'type'       => 'VARCHAR',
                'constraint' => 180,
            ],
            'categoria_nombre' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
            ],
            'unidad_venta_codigo' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'null'       => true,
            ],
            'unidad_venta_nombre' => [
                'type'       => 'VARCHAR',
                'constraint' => 60,
                'null'       => true,
            ],
            'permite_decimales' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
            ],
            'exento_iva' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
            ],
            'porcentaje_iva' => [
                'type'       => 'DECIMAL',
                'constraint' => '5,2',
                'default'    => '16.00',
            ],
            'cantidad' => [
                'type'       => 'DECIMAL',
                'constraint' => '12,3',
            ],
            'precio_final_usd' => [
                'type'       => 'DECIMAL',
                'constraint' => '14,2',
            ],
            'precio_final_ves' => [
                'type'       => 'DECIMAL',
                'constraint' => '14,2',
            ],
            'subtotal_usd' => [
                'type'       => 'DECIMAL',
                'constraint' => '14,2',
            ],
            'subtotal_ves' => [
                'type'       => 'DECIMAL',
                'constraint' => '14,2',
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey('presupuesto_id');
        $this->forge->addKey('producto_id');
        $this->forge->addForeignKey('presupuesto_id', 'presupuestos', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('producto_id', 'productos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('presupuesto_detalles', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('presupuesto_detalles', true);
        $this->forge->dropTable('presupuestos', true);
    }
}
