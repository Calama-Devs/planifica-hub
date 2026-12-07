<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Migration;
use RuntimeException;

class CriarVinculosDeGruposComPermissoes extends Migration
{
    private const TABELA = 'grupos_permissoes';

    public function up(): void
    {
        /** @var BaseConnection $banco */
        $banco = $this->db;
        $chaveGrupo = $this->obterChaveDoGrupo();
        if ($banco->tableExists(self::TABELA)) {
            $this->validarTabelaExistente($chaveGrupo);
            return;
        }

        $this->forge->addField([
            'id'           => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'grupo_id'     => $chaveGrupo === 'id'
                ? ['type' => 'INT', 'unsigned' => true]
                : ['type' => 'VARCHAR', 'constraint' => 255],
            'permissao_id' => ['type' => 'INT', 'unsigned' => true],
            'created_at'   => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['grupo_id', 'permissao_id']);
        $this->forge->addForeignKey('grupo_id', 'grupos', $chaveGrupo, onDelete: 'RESTRICT');
        $this->forge->addForeignKey('permissao_id', 'permissoes', 'id', onDelete: 'RESTRICT');
        if (! $this->forge->createTable(self::TABELA)) {
            throw new RuntimeException('Não foi possível criar a tabela de vínculos dos grupos.');
        }
    }

    public function down(): void
    {
        /** @var BaseConnection $banco */
        $banco = $this->db;
        if (! $banco->tableExists(self::TABELA)) {
            return;
        }

        if ($banco->table(self::TABELA)->countAllResults() > 0) {
            throw new RuntimeException('Reversão bloqueada: existem permissões vinculadas a grupos.');
        }

        $this->validarTabelaExistente($this->obterChaveDoGrupo());
        if (! $this->forge->dropTable(self::TABELA)) {
            throw new RuntimeException('Não foi possível remover a tabela de vínculos dos grupos.');
        }
    }

    private function obterChaveDoGrupo(): string
    {
        /** @var BaseConnection $banco */
        $banco = $this->db;

        $colunas = array_column($banco->getFieldData('grupos'), 'name');

        return in_array('id', $colunas, true) ? 'id' : 'identificador';
    }

    private function validarTabelaExistente(string $chaveGrupo): void
    {
        /** @var BaseConnection $banco */
        $banco = $this->db;
        $colunas = array_column($banco->getFieldData(self::TABELA), null, 'name');
        $indices = $banco->getIndexData(self::TABELA);
        $indicesDeVinculo = array_filter(
            $indices,
            static fn (object $indice): bool => $indice->type === 'UNIQUE'
                && $indice->fields === ['grupo_id', 'permissao_id'],
        );

        $tiposInteiros = ['int', 'integer'];
        $tiposEsperados = [
            'id'           => $tiposInteiros,
            'grupo_id'     => $chaveGrupo === 'id' ? $tiposInteiros : ['varchar', 'varchar(255)'],
            'permissao_id' => $tiposInteiros,
            'created_at'   => ['datetime'],
        ];

        if (count($colunas) !== count($tiposEsperados) || ($indices['PRIMARY']->fields ?? []) !== ['id']) {
            throw new RuntimeException('Tabela grupos_permissoes com colunas ou chave primária incompatíveis.');
        }

        foreach ($tiposEsperados as $nome => $tipos) {
            $coluna = $colunas[$nome] ?? null;
            if ($coluna === null || ! in_array(strtolower($coluna->type), $tipos, true)) {
                throw new RuntimeException('A tabela grupos_permissoes existente tem colunas incompatíveis.');
            }

            if ($nome !== 'id' && $coluna->nullable) {
                throw new RuntimeException('A tabela grupos_permissoes existente tem colunas obrigatórias anuláveis.');
            }
        }

        if ($chaveGrupo === 'identificador' && ($colunas['grupo_id']->max_length ?? 255) !== 255) {
            throw new RuntimeException('Tabela grupos_permissoes existente com identificador de grupo incompatível.');
        }

        if ($indicesDeVinculo === [] || ! $this->possuiChavesEstrangeiras($banco, $chaveGrupo)) {
            throw new RuntimeException('Tabela grupos_permissoes existente sem as restrições de vínculo esperadas.');
        }
    }

    private function possuiChavesEstrangeiras(BaseConnection $banco, string $chaveGrupo): bool
    {
        $referencias = [
            'grupo_id'     => [$banco->prefixTable('grupos'), [$chaveGrupo]],
            'permissao_id' => [$banco->prefixTable('permissoes'), ['id']],
        ];
        foreach ($banco->getForeignKeyData(self::TABELA) as $chave) {
            $coluna = $chave->column_name[0] ?? null;
            if (
                isset($referencias[$coluna])
                && $chave->column_name === [$coluna]
                && [$chave->foreign_table_name, $chave->foreign_column_name] === $referencias[$coluna]
                && strtoupper($chave->on_delete) === 'RESTRICT'
            ) {
                unset($referencias[$coluna]);
            }
        }

        return $referencias === [];
    }
}
