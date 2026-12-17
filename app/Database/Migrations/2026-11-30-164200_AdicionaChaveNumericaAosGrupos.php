<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Migration;
use RuntimeException;
use Throwable;

class AdicionaChaveNumericaAosGrupos extends Migration
{
    private const GRUPOS_ANTERIORES = 'grupos_chave_anterior';
    private const VINCULOS_ANTERIORES = 'grupos_permissoes_chave_anterior';
    private const COLUNAS_VINCULOS = ['id', 'grupo_id', 'permissao_id', 'created_at'];

    public function up(): void
    {
        $this->converterChave(true);
    }

    public function down(): void
    {
        $this->converterChave(false);
    }

    private function converterChave(bool $numerica): void
    {
        /** @var BaseConnection $banco */
        $banco = $this->db;
        $temId = in_array('id', array_column($banco->getFieldData('grupos'), 'name'), true);

        // No MySQL, uma interrupção após a troca atômica pode deixar só a limpeza pendente.
        if ($temId === $numerica) {
            $this->removerTabelas($banco, self::GRUPOS_ANTERIORES, self::VINCULOS_ANTERIORES);
            return;
        }

        $colunasVinculos = array_column($banco->getFieldData('grupos_permissoes'), 'name');
        if (array_diff($colunasVinculos, self::COLUNAS_VINCULOS) !== []) {
            throw new RuntimeException('A conversão descartaria colunas adicionais da tabela grupos_permissoes.');
        }

        $grupos = $numerica ? 'grupos_por_id' : 'grupos_por_identificador';
        $vinculos = $numerica ? 'grupos_permissoes_por_id' : 'grupos_permissoes_por_identificador';
        $sqlite = $banco->DBDriver === 'SQLite3';

        if ($sqlite && ! $banco->transBegin()) {
            throw new RuntimeException('Não foi possível iniciar a conversão das chaves dos grupos.');
        }

        try {
            $this->removerTabelas($banco, $grupos, $vinculos);
            $this->criarTabelas($grupos, $vinculos, $numerica);
            $this->copiarETrocarTabelas($banco, $grupos, $vinculos, $numerica);
            $this->removerTabelas($banco, self::GRUPOS_ANTERIORES, self::VINCULOS_ANTERIORES);

            if ($sqlite && (! $banco->transStatus() || ! $banco->transCommit())) {
                throw new RuntimeException('Não foi possível confirmar a conversão das chaves dos grupos.');
            }
        } catch (Throwable $erro) {
            if ($sqlite) {
                $banco->transRollback();
                $banco->resetTransStatus();
            }

            throw $erro;
        }
    }

    private function criarTabelas(string $grupos, string $vinculos, bool $numerica): void
    {
        $id = ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true];
        $identificador = ['type' => 'VARCHAR', 'constraint' => 255];
        if ($numerica) {
            $this->forge->addField(['id' => $id]);
            $this->forge->addPrimaryKey('id');
            $this->forge->addUniqueKey('identificador');
        } else {
            $this->forge->addPrimaryKey('identificador');
        }

        $this->forge->addField([
            'identificador'    => $identificador,
            'ativo'            => ['type' => 'BOOLEAN', 'default' => true],
            'created_at'       => ['type' => 'DATETIME', 'null' => true],
            'updated_at'       => ['type' => 'DATETIME', 'null' => true],
            'nome'             => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
            'descricao'        => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'nome_normalizado' => ['type' => 'VARBINARY', 'constraint' => 960, 'null' => true],
        ]);
        $indiceNome = $numerica ? 'grupos_por_id_nome_normalizado_unico' : 'grupos_nome_normalizado_unico';
        $this->forge->addUniqueKey('nome_normalizado', $indiceNome);
        if (! $this->forge->createTable($grupos)) {
            throw new RuntimeException('Não foi possível preparar a tabela de grupos para a conversão.');
        }

        $idGrupo = $numerica ? ['type' => 'INT', 'unsigned' => true] : $identificador;
        $this->forge->addField([
            'id'           => $id,
            'grupo_id'     => $idGrupo,
            'permissao_id' => ['type' => 'INT', 'unsigned' => true],
            'created_at'   => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['grupo_id', 'permissao_id']);
        $this->forge->addForeignKey('grupo_id', $grupos, $numerica ? 'id' : 'identificador', onDelete: 'RESTRICT');
        $this->forge->addForeignKey('permissao_id', 'permissoes', 'id', onDelete: 'RESTRICT');
        if (! $this->forge->createTable($vinculos)) {
            throw new RuntimeException('Não foi possível preparar os vínculos de grupos para a conversão.');
        }
    }

    private function copiarETrocarTabelas(BaseConnection $banco, string $grupos, string $vinculos, bool $numerica): void
    {
        if ($banco->DBDriver === 'SQLite3') {
            $this->copiarDados($banco, $grupos, $vinculos, $numerica);
            $this->trocarTabelas($banco, $grupos, $vinculos);
            return;
        }

        // No MySQL, o bloqueio mantém a origem estável até a troca atômica dos nomes.
        $tabelas = [$this->tabelaSql($banco, 'permissoes') . ' READ'];
        foreach (['grupos', 'grupos_permissoes', $grupos, $vinculos] as $tabela) {
            $tabelas[] = $this->tabelaSql($banco, $tabela) . ' WRITE';
        }
        $this->executar($banco, 'LOCK TABLES ' . implode(', ', $tabelas));

        try {
            $this->copiarDados($banco, $grupos, $vinculos, $numerica);
            $this->trocarTabelas($banco, $grupos, $vinculos);
        } finally {
            $this->executar($banco, 'UNLOCK TABLES');
        }
    }

    private function copiarDados(BaseConnection $banco, string $grupos, string $vinculos, bool $numerica): void
    {
        $campos = ['identificador', 'ativo', 'created_at', 'updated_at', 'nome', 'descricao', 'nome_normalizado'];
        $origem = $banco->table('grupos')->select($campos)->orderBy('identificador');
        $total = $banco->table('grupos')->countAllResults();
        if ($banco->table($grupos)->setQueryAsData($origem, columns: $campos)->insertBatch() !== $total) {
            throw new RuntimeException('Nem todos os grupos puderam ser copiados.');
        }

        $campoGrupo = $numerica ? "$grupos.id" : 'grupos.identificador';
        $origem = $banco->table('grupos_permissoes')
            ->select("grupos_permissoes.id, $campoGrupo AS grupo_id")
            ->select('grupos_permissoes.permissao_id, grupos_permissoes.created_at');
        if ($numerica) {
            $origem->join($grupos, "$grupos.identificador = grupos_permissoes.grupo_id");
        } else {
            $origem->join('grupos', 'grupos.id = grupos_permissoes.grupo_id');
        }

        $total = $banco->table('grupos_permissoes')->countAllResults();
        $destino = $banco->table($vinculos)->setQueryAsData($origem, columns: self::COLUNAS_VINCULOS);
        if ($destino->insertBatch() !== $total) {
            throw new RuntimeException('Nem todos os vínculos de permissões puderam ser convertidos.');
        }
    }

    private function trocarTabelas(BaseConnection $banco, string $grupos, string $vinculos): void
    {
        $renomes = [
            'grupos'            => self::GRUPOS_ANTERIORES,
            'grupos_permissoes' => self::VINCULOS_ANTERIORES,
            $grupos             => 'grupos',
            $vinculos           => 'grupos_permissoes',
        ];
        $pares = [];
        foreach ($renomes as $origem => $destino) {
            if ($banco->DBDriver === 'SQLite3') {
                if (! $this->forge->renameTable($origem, $destino)) {
                    throw new RuntimeException('Não foi possível trocar as tabelas de grupos.');
                }
                continue;
            }

            $pares[] = $this->tabelaSql($banco, $origem) . ' TO ' . $this->tabelaSql($banco, $destino);
        }

        if ($pares !== []) {
            $this->executar($banco, 'RENAME TABLE ' . implode(', ', $pares));
        }
    }

    private function removerTabelas(BaseConnection $banco, string $grupos, string $vinculos): void
    {
        $this->executar($banco, 'DROP TABLE IF EXISTS ' . $this->tabelaSql($banco, $vinculos));
        $this->executar($banco, 'DROP TABLE IF EXISTS ' . $this->tabelaSql($banco, $grupos));
    }

    private function tabelaSql(BaseConnection $banco, string $tabela): string
    {
        return $banco->escapeIdentifiers($banco->prefixTable($tabela));
    }

    private function executar(BaseConnection $banco, string $sql): void
    {
        if ($banco->query($sql) === false) {
            throw new RuntimeException('Não foi possível converter as chaves dos grupos.');
        }
    }
}
