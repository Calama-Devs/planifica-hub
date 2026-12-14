<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Migration;
use RuntimeException;

class RemoveTabelasLegadasDeGrupos extends Migration
{
    public function up(): void
    {
        foreach (['grupos_permissoes', 'grupos'] as $tabela) {
            if (! $this->forge->dropTable($tabela, true)) {
                throw new RuntimeException("Não foi possível remover a tabela {$tabela}.");
            }
        }
    }

    public function down(): void
    {
        $this->recriarGrupos();
        $this->recriarGruposPermissoes();

        /** @var BaseConnection $banco */
        $banco = $this->db;
        $banco->resetDataCache();
    }

    private function recriarGrupos(): void
    {
        $this->forge->addField([
            'id'               => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'identificador'    => ['type' => 'VARCHAR', 'constraint' => 255],
            'ativo'            => ['type' => 'BOOLEAN', 'default' => true],
            'created_at'       => ['type' => 'DATETIME', 'null' => true],
            'updated_at'       => ['type' => 'DATETIME', 'null' => true],
            'nome'             => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
            'descricao'        => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'nome_normalizado' => ['type' => 'VARBINARY', 'constraint' => 960, 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('identificador');
        $this->forge->addUniqueKey('nome_normalizado', 'grupos_por_id_nome_normalizado_unico');

        if (! $this->forge->createTable('grupos', true)) {
            throw new RuntimeException('Não foi possível recriar a tabela grupos.');
        }
    }

    private function recriarGruposPermissoes(): void
    {
        $this->forge->addField([
            'id'           => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'grupo_id'     => ['type' => 'INT', 'unsigned' => true],
            'permissao_id' => ['type' => 'INT', 'unsigned' => true],
            'created_at'   => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['grupo_id', 'permissao_id']);
        $this->forge->addForeignKey('grupo_id', 'grupos', 'id', onDelete: 'RESTRICT');
        $this->forge->addForeignKey('permissao_id', 'permissoes', 'id', onDelete: 'RESTRICT');

        if (! $this->forge->createTable('grupos_permissoes', true)) {
            throw new RuntimeException('Não foi possível recriar a tabela grupos_permissoes.');
        }
    }
}
