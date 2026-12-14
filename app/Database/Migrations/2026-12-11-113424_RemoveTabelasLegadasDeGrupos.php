<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Models\ConfiguracaoGrupoModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Migration;
use RuntimeException;
use Throwable;

/** @phpstan-import-type GrupoMigrado from ConfiguracaoGrupoModel */
class RemoveTabelasLegadasDeGrupos extends Migration
{
    private const TABELAS = [
        'grupos'            => 'grupos_arquivo',
        'grupos_permissoes' => 'grupos_permissoes_arquivo',
    ];

    public function up(): void
    {
        if ($this->tabelasArquivadas()) {
            return;
        }

        $this->migrarGrupos();
        $this->renomearTabelas(self::TABELAS);
    }

    public function down(): void
    {
        if ($this->tabelasArquivadas()) {
            $this->renomearTabelas(array_flip(self::TABELAS));
        }

        (new ConfiguracaoGrupoModel($this->db))->removerGruposMigrados();
    }

    private function tabelasArquivadas(): bool
    {
        /** @var BaseConnection $banco */
        $banco = $this->db;
        $originais = 0;
        $arquivos = 0;
        foreach (self::TABELAS as $original => $arquivo) {
            $originais += (int) $banco->tableExists($original);
            $arquivos += (int) $banco->tableExists($arquivo);
        }

        if ($originais === count(self::TABELAS) && $arquivos === 0) {
            return false;
        }
        if ($originais === 0 && $arquivos === count(self::TABELAS)) {
            return true;
        }

        throw new RuntimeException(
            'Esquema de grupos incompleto. Restaure as tabelas a partir do backup antes de prosseguir.'
        );
    }

    private function migrarGrupos(): void
    {
        /** @var BaseConnection $banco */
        $banco = $this->db;
        $configuracao = new ConfiguracaoGrupoModel($banco);
        if ($banco->transDepth !== 0 || ! $banco->transBegin()) {
            throw new RuntimeException('Não foi possível iniciar a migração dos grupos.');
        }

        try {
            $grupos = $this->obterGruposLegados();
            $configuracao->gravarGruposMigrados($grupos);
            $gravados = $configuracao->obterGruposMigrados();
            ksort($grupos);
            ksort($gravados);
            if ($grupos !== $gravados || ! $banco->transStatus() || ! $banco->transCommit()) {
                throw new RuntimeException('Não foi possível confirmar a cópia dos grupos para Settings.');
            }
        } catch (Throwable $erro) {
            $banco->transRollback();
            $banco->resetTransStatus();
            throw $erro;
        }
    }

    /** @return array<string, GrupoMigrado> */
    private function obterGruposLegados(): array
    {
        $grupos = [];
        $identificadores = [];
        $registros = $this->db->table('grupos')->select('id, identificador, nome, descricao, ativo')->get();
        foreach ($registros->getResultArray() as $registro) {
            $identificador = $registro['identificador'];
            $identificadores[$registro['id']] = $identificador;
            $grupos[$identificador] = [
                'nome'           => $registro['nome'],
                'descricao'      => $registro['descricao'],
                'ativo'          => (bool) $registro['ativo'],
                'ids_permissoes' => [],
            ];
        }

        $vinculos = $this->db->table('grupos_permissoes')
            ->select('grupos_permissoes.grupo_id, permissoes.id AS permissao_id')
            ->join('permissoes', 'permissoes.id = grupos_permissoes.permissao_id', 'left')
            ->orderBy('grupos_permissoes.permissao_id')
            ->get();
        foreach ($vinculos->getResultArray() as $vinculo) {
            $identificador = $identificadores[$vinculo['grupo_id']] ?? null;
            if ($identificador === null || $vinculo['permissao_id'] === null) {
                throw new RuntimeException('Há vínculos de grupos sem grupo ou permissão correspondente.');
            }

            $grupos[$identificador]['ids_permissoes'][] = (int) $vinculo['permissao_id'];
        }

        return $grupos;
    }

    /** @param array<string, string> $tabelas */
    private function renomearTabelas(array $tabelas): void
    {
        /** @var BaseConnection $banco */
        $banco = $this->db;
        if ($banco->DBDriver === 'MySQLi') {
            $pares = [];
            foreach ($tabelas as $origem => $destino) {
                $pares[] = $banco->escapeIdentifiers($banco->prefixTable($origem))
                    . ' TO ' . $banco->escapeIdentifiers($banco->prefixTable($destino));
            }
            if ($banco->query('RENAME TABLE ' . implode(', ', $pares)) === false) {
                throw new RuntimeException('Não foi possível renomear as tabelas legadas de grupos.');
            }
            $banco->resetDataCache();

            return;
        }

        if (! $banco->transBegin()) {
            throw new RuntimeException('Não foi possível iniciar a troca das tabelas de grupos.');
        }
        try {
            foreach ($tabelas as $origem => $destino) {
                if (! $this->forge->renameTable($origem, $destino)) {
                    throw new RuntimeException('Não foi possível renomear as tabelas legadas de grupos.');
                }
            }
            if (! $banco->transStatus() || ! $banco->transCommit()) {
                throw new RuntimeException('Não foi possível confirmar a troca das tabelas de grupos.');
            }
        } catch (Throwable $erro) {
            $banco->transRollback();
            $banco->resetTransStatus();
            throw $erro;
        } finally {
            $banco->resetDataCache();
        }
    }
}
