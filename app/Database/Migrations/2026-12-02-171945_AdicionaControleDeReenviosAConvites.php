<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AdicionaControleDeReenviosAConvites extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('convites', [
            'total_reenvios' => [
                'type'     => 'TINYINT',
                'constraint' => 3,
                'unsigned' => true,
                'default'  => 0,
                'after'    => 'grupos',
            ],
            'ultimo_reenvio_em' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
                'after'   => 'total_reenvios',
            ],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('convites', ['total_reenvios', 'ultimo_reenvio_em']);
    }
}
