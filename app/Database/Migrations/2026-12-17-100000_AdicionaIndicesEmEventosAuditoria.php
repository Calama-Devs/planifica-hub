<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Índices da consulta de auditoria, conferidos com EXPLAIN no MySQL 8.4:
 *
 * - `created_at`: a ordenação padrão (mais recentes primeiro) e o filtro de período saem do índice, em vez de
 *   ordenar a tabela inteira a cada página. O InnoDB guarda o `id` no fim de todo índice, então o desempate
 *   `created_at, id` também é atendido por ele.
 * - `modulo, entidade_tipo, acao`: as combinações distintas que preenchem os filtros são lidas só do índice,
 *   e os filtros por esses campos (da esquerda para a direita) e suas contagens deixam de varrer a tabela.
 *
 * `usuario_id` já tem o índice da chave estrangeira, que atende ao filtro por usuário. `resultado` tem poucos
 * valores e `descricao` é procurada por trecho (`LIKE '%...%'`): nenhum índice comum ajuda, então ficam sem.
 */
class AdicionaIndicesEmEventosAuditoria extends Migration
{
    public function up(): void
    {
        $this->forge->addKey('created_at', false, false, 'idx_eventos_auditoria_created_at');
        $this->forge->addKey(
            ['modulo', 'entidade_tipo', 'acao'],
            false,
            false,
            'idx_eventos_auditoria_modulo_entidade_acao',
        );
        $this->forge->processIndexes('eventos_auditoria');
    }

    public function down(): void
    {
        $this->forge->dropKey('eventos_auditoria', 'idx_eventos_auditoria_created_at', false);
        $this->forge->dropKey('eventos_auditoria', 'idx_eventos_auditoria_modulo_entidade_acao', false);
    }
}
