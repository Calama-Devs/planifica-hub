<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class AdicionarDadosDeCadastroAosGrupos extends Migration
{
    public function up(): void
    {
        // Grupos nativos podem ter apenas metadados de situação nesta tabela.
        $this->forge->addColumn('grupos', [
            'nome'      => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
            'descricao' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
        ]);
    }

    public function down(): void
    {
        if ($this->db->table('grupos')->where('nome IS NOT NULL')->countAllResults() > 0) {
            throw new RuntimeException('Reversão bloqueada: existem grupos cadastrados.');
        }

        $this->forge->dropColumn('grupos', ['nome', 'descricao']);
    }
}
