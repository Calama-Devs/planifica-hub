<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Migration;
use RuntimeException;

class AdicionaNomeNormalizadoAosGrupos extends Migration
{
    private const INDICE_NOME = 'grupos_nome_normalizado_unico';

    public function up(): void
    {
        $grupos = $this->db->table('grupos')
            ->select('identificador, nome')
            ->where('nome IS NOT NULL')
            ->get()
            ->getResultArray();

        $nomes = [];
        $atualizacoes = [];
        foreach ($grupos as $grupo) {
            $nomeNormalizado = mb_convert_case(trim($grupo['nome']), MB_CASE_FOLD, 'UTF-8');
            if (isset($nomes[$nomeNormalizado])) {
                throw new RuntimeException('Existem grupos cadastrados com o mesmo nome normalizado.');
            }

            $nomes[$nomeNormalizado] = true;
            $atualizacoes[] = [
                'identificador'    => $grupo['identificador'],
                'nome_normalizado' => $nomeNormalizado,
            ];
        }

        $this->adicionarColunaEIndice();

        if ($atualizacoes !== [] && $this->db->table('grupos')->updateBatch($atualizacoes, 'identificador') === false) {
            throw new RuntimeException('Não foi possível preencher os nomes normalizados dos grupos.');
        }
    }

    private function adicionarColunaEIndice(): void
    {
        /** @var BaseConnection $banco */
        $banco = $this->db;

        // Comparação binária preserva a distinção entre acentos. A normalização pode expandir cada caractere.
        if (
            ! $banco->fieldExists('nome_normalizado', 'grupos')
            && ! $this->forge->addColumn('grupos', [
                'nome_normalizado' => ['type' => 'VARBINARY', 'constraint' => 960, 'null' => true],
            ])
        ) {
            throw new RuntimeException('Não foi possível adicionar o nome normalizado aos grupos.');
        }

        if (! isset($banco->getIndexData('grupos')[self::INDICE_NOME])) {
            $this->forge->addUniqueKey('nome_normalizado', self::INDICE_NOME);
            if (! $this->forge->processIndexes('grupos')) {
                throw new RuntimeException('Não foi possível criar o índice único dos nomes de grupos.');
            }
        }
    }

    public function down(): void
    {
        /** @var BaseConnection $banco */
        $banco = $this->db;
        if (
            isset($banco->getIndexData('grupos')[self::INDICE_NOME])
            && ! $this->forge->dropKey('grupos', self::INDICE_NOME, false)
        ) {
            throw new RuntimeException('Não foi possível remover o índice de nomes dos grupos.');
        }

        // No SQLite, a reconstrução da tabela pelo Forge pode alterar a referência dos vínculos.
        $tabela = $banco->escapeIdentifiers($banco->prefixTable('grupos'));
        $removeuColuna = $banco->DBDriver === 'SQLite3'
            ? $banco->query('ALTER TABLE ' . $tabela . ' DROP COLUMN nome_normalizado') !== false
            : $this->forge->dropColumn('grupos', 'nome_normalizado');
        if (! $removeuColuna) {
            throw new RuntimeException('Não foi possível remover o nome normalizado dos grupos.');
        }
    }
}
