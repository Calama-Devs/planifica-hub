<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Índices da consulta da tela de Auditoria: ordenação por data e filtros por módulo e ação.
 */
class AdicionaIndicesEventosAuditoria extends Migration
{
    public function up(): void
    {
        $this->forge->addKey('created_at', false, false, 'idx_eventos_auditoria_created_at');
        $this->forge->addKey(['modulo', 'acao'], false, false, 'idx_eventos_auditoria_modulo_acao');
        $this->forge->processIndexes('eventos_auditoria');
    }

    public function down(): void
    {
        $this->forge->dropKey('eventos_auditoria', 'idx_eventos_auditoria_created_at', false);
        $this->forge->dropKey('eventos_auditoria', 'idx_eventos_auditoria_modulo_acao', false);
    }
}
