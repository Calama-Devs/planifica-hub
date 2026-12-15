<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Models\EventoAuditoriaModel;
use App\Services\AuditoriaService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Migration;
use CodeIgniter\Settings\Config\Settings;
use Config\AuthGroups;
use RuntimeException;
use Throwable;

class RemoveArquivosLegadosDeGrupos extends Migration
{
    public function up(): void
    {
        /** @var BaseConnection $banco */
        $banco = $this->db;
        $configuracao = config(Settings::class);
        $tabela = $configuracao->database['table'];
        $grupo = $configuracao->database['group'];

        if ($banco->transDepth !== 0 || ($grupo !== null && db_connect($grupo) !== $banco)) {
            throw new RuntimeException('A limpeza de grupos precisa usar a conexão da migration fora de transação.');
        }

        // No MySQL, DROP TABLE faz commit implícito; a limpeza de Settings usa uma transação própria.
        foreach (['grupos_permissoes_arquivo', 'grupos_arquivo'] as $arquivo) {
            if (! $this->forge->dropTable($arquivo, true)) {
                throw new RuntimeException("Não foi possível remover a tabela {$arquivo}.");
            }
        }

        if ($banco->tableExists($tabela)) {
            $this->removerConfiguracoesMigradas($banco, $tabela);
        }
    }

    public function down(): void
    {
        // As tabelas de arquivo e as cópias descartadas só podem ser recuperadas a partir do backup.
    }

    private function removerConfiguracoesMigradas(BaseConnection $banco, string $tabela): void
    {
        if (! $banco->transBegin()) {
            throw new RuntimeException('Não foi possível iniciar a limpeza das configurações de grupos.');
        }

        try {
            $removido = $banco->table($tabela)
                ->where('class', AuthGroups::class)
                ->where('key', 'gruposMigrados')
                ->where('context IS NOT NULL')
                ->delete();

            if (! $removido) {
                throw new RuntimeException('Não foi possível remover as configurações de grupos migrados.');
            }

            if ($banco->affectedRows() > 0) {
                (new AuditoriaService(new EventoAuditoriaModel($banco)))->registrar([
                    'modulo'        => 'permissoes',
                    'acao'          => 'remover_configuracoes_grupos_migrados',
                    'entidade_tipo' => 'configuracao',
                    'entidade_id'   => 'AuthGroups.gruposMigrados',
                    'descricao'     => 'Cópias das configurações dos grupos legados removidas.',
                    'resultado'     => 'concluida',
                ]);
            }

            if (! $banco->transStatus() || ! $banco->transCommit()) {
                throw new RuntimeException('Não foi possível confirmar a limpeza das configurações de grupos.');
            }
        } catch (Throwable $erro) {
            $banco->transRollback();
            $banco->resetTransStatus();
            throw $erro;
        }
    }
}
