<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Model;
use CodeIgniter\Settings\Config\Settings;
use Config\AuthGroups;
use RuntimeException;

/**
 * @phpstan-type GrupoMigrado array{nome: ?string, descricao: ?string, ativo: bool, ids_permissoes: list<int>}
 */
class ConfiguracaoGrupoModel extends Model
{
    private const CHAVE_GRUPOS_MIGRADOS = 'gruposMigrados';

    protected $table = 'settings';
    protected $returnType = 'array';

    /** @return array<string, GrupoMigrado> */
    public function obterGruposMigrados(?string $identificador = null): array
    {
        if (! $this->db->tableExists($this->tabelaConfiguracoes())) {
            return [];
        }

        $consulta = $this->consultarGruposMigrados();
        if ($identificador !== null) {
            $consulta->where('context', $identificador);
        }

        $grupos = [];
        foreach ($consulta->select('context, value')->orderBy('context')->get()->getResultArray() as $linha) {
            $grupos[$linha['context']] = $this->lerGrupoMigrado($linha['value']);
        }

        return $grupos;
    }

    /** @param array<string, GrupoMigrado> $grupos */
    public function gravarGruposMigrados(array $grupos): void
    {
        $this->removerGruposMigrados();
        $agora = date('Y-m-d H:i:s');
        foreach ($grupos as $identificador => $grupo) {
            $gravado = $this->db->table($this->tabelaConfiguracoes())->insert([
                'class'      => AuthGroups::class,
                'key'        => self::CHAVE_GRUPOS_MIGRADOS,
                'context'    => (string) $identificador,
                'type'       => 'array',
                'value'      => serialize($grupo),
                'created_at' => $agora,
                'updated_at' => $agora,
            ]);
            if (! $gravado) {
                throw new RuntimeException('Não foi possível gravar todos os grupos migrados.');
            }
        }
    }

    public function removerGruposMigrados(): void
    {
        if (! $this->consultarGruposMigrados()->delete()) {
            throw new RuntimeException('Não foi possível remover as configurações de grupos migrados.');
        }
    }

    /** @param array{nome?: string, descricao?: string, ativo?: bool} $alteracoes */
    public function atualizarGrupoMigrado(string $identificador, array $alteracoes, bool $somenteInativo = false): bool
    {
        $linha = $this->consultarGruposMigrados()->where('context', $identificador)->get()->getRowArray();
        if ($linha === null) {
            return false;
        }

        $grupo = $this->lerGrupoMigrado($linha['value']);
        if ($somenteInativo && $grupo['ativo']) {
            return false;
        }

        $atualizado = array_replace($grupo, $alteracoes);
        if ($atualizado === $grupo) {
            return true;
        }

        // A comparação binária no MySQL evita aceitar uma escrita concorrente que só difira em caixa ou acento.
        $valorAnterior = $this->db->DBDriver === 'MySQLi' ? 'CAST(value AS BINARY)' : 'value';
        $gravado = $this->consultarGruposMigrados()
            ->where('id', $linha['id'])
            ->where($valorAnterior, $linha['value'])
            ->update(['value' => serialize($atualizado), 'updated_at' => date('Y-m-d H:i:s')]);

        return $gravado && $this->db->affectedRows() === 1;
    }

    private function consultarGruposMigrados(): BaseBuilder
    {
        return $this->db->table($this->tabelaConfiguracoes())
            ->where('class', AuthGroups::class)
            ->where('key', self::CHAVE_GRUPOS_MIGRADOS)
            ->where('context IS NOT NULL');
    }

    private function tabelaConfiguracoes(): string
    {
        $configuracao = config(Settings::class);
        $grupo = $configuracao->database['group'];
        if ($grupo !== null && db_connect($grupo) !== $this->db) {
            throw new RuntimeException('As configurações dos grupos precisam usar a mesma conexão.');
        }

        return $configuracao->database['table'];
    }

    /** @return GrupoMigrado */
    private function lerGrupoMigrado(string $valor): array
    {
        $grupo = @unserialize($valor, ['allowed_classes' => false]);
        if (
            ! is_array($grupo)
            || ! array_key_exists('nome', $grupo)
            || ($grupo['nome'] !== null && ! is_string($grupo['nome']))
            || ! array_key_exists('descricao', $grupo)
            || ($grupo['descricao'] !== null && ! is_string($grupo['descricao']))
            || ! is_bool($grupo['ativo'] ?? null)
            || ! is_array($grupo['ids_permissoes'] ?? null)
            || ! array_is_list($grupo['ids_permissoes'])
            || array_filter($grupo['ids_permissoes'], 'is_int') !== $grupo['ids_permissoes']
        ) {
            throw new RuntimeException('Configuração de grupo migrado inválida.');
        }

        return $grupo;
    }

    /**
     * @param array<mixed> $anteriores
     * @param list<mixed>  $atuais
     */
    public function atualizarInativos(array $anteriores, array $atuais): bool
    {
        $configuracao = config(Settings::class);
        $grupo = $configuracao->database['group'];
        if ($grupo !== null && db_connect($grupo) !== $this->db) {
            return false;
        }

        // Compara com o valor lido para não sobrescrever outra reativação concorrente.
        $gravado = $this->builder($configuracao->database['table'])
            ->where('class', AuthGroups::class)
            ->where('key', 'gruposInativos')
            ->where('context', null)
            ->where('value', serialize($anteriores))
            ->update(['value' => serialize($atuais), 'updated_at' => date('Y-m-d H:i:s')]);

        return $gravado && $this->db->affectedRows() === 1;
    }
}
