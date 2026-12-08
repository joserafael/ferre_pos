<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateEmpresaConfigTable extends Migration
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
            'nombre_establecimiento' => [
                'type'       => 'VARCHAR',
                'constraint' => 150,
                'default'    => 'FERRETERÍA POS VENEZUELA',
            ],
            'razon_social' => [
                'type'       => 'VARCHAR',
                'constraint' => 180,
                'default'    => '',
            ],
            'rif' => [
                'type'       => 'VARCHAR',
                'constraint' => 30,
                'default'    => '',
            ],
            'direccion' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'default'    => '',
            ],
            'email' => [
                'type'       => 'VARCHAR',
                'constraint' => 150,
                'null'       => true,
            ],
            'whatsapp' => [
                'type'       => 'VARCHAR',
                'constraint' => 30,
                'null'       => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'updated_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->createTable('configuracion_empresa', true);

        // Registro inicial por defecto para evitar respuestas vacías antes de configurar
        $now = date('Y-m-d H:i:s');
        $this->db->table('configuracion_empresa')->insert([
            'nombre_establecimiento' => 'FERRETERÍA POS VENEZUELA',
            'razon_social'           => '',
            'rif'                    => '',
            'direccion'              => '',
            'email'                  => null,
            'whatsapp'               => null,
            'created_at'             => $now,
            'updated_at'             => $now,
        ]);
    }

    public function down(): void
    {
        $this->forge->dropTable('configuracion_empresa', true);
    }
}
