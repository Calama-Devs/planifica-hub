<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class CriarVinculosDeGruposComPermissoes extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'           => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'grupo_id'     => ['type' => 'VARCHAR', 'constraint' => 255],
            'permissao_id' => ['type' => 'INT', 'unsigned' => true],
            'created_at'   => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['grupo_id', 'permissao_id']);
        $this->forge->addForeignKey('grupo_id', 'grupos', 'identificador', onDelete: 'RESTRICT');
        $this->forge->addForeignKey('permissao_id', 'permissoes', 'id', onDelete: 'RESTRICT');
        $this->forge->createTable('grupos_permissoes');
    }

    public function down(): void
    {
        if ($this->db->table('grupos_permissoes')->countAllResults() > 0) {
            throw new RuntimeException('Reversão bloqueada: existem permissões vinculadas a grupos.');
        }

        $this->forge->dropTable('grupos_permissoes');
    }
}
