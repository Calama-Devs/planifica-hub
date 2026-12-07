<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Database\ConnectionInterface;
use CodeIgniter\Model;
use CodeIgniter\Settings\Config\Settings as SettingsConfig;
use CodeIgniter\Validation\ValidationInterface;
use RuntimeException;

class ConfiguracaoModel extends Model
{
    protected $table            = 'settings';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;
    protected $allowedFields    = [
        'class',
        'key',
        'value',
        'type',
        'context',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    public function __construct(?ConnectionInterface $db = null, ?ValidationInterface $validation = null)
    {
        parent::__construct($db, $validation);

        $configSettings = config(SettingsConfig::class);
        if ($configSettings instanceof SettingsConfig) {
            $tabela = ($configSettings->database['table'] ?? 'settings');
            if (is_string($tabela) && $tabela !== '') {
                $this->table = $tabela;
            }
        }
    }

    /**
     * Lê a configuração atual sob lock transacional (quando suportado),
     * aplica a transformação informada e persiste o resultado.
     *
     * @param array<mixed>                         $padrao
     * @param callable(array<mixed>): array<mixed> $mutador
     */
    public function atualizarArray(string $classe, string $chave, array $padrao, callable $mutador): void
    {
        $nomeTabela = $this->db->prefixTable($this->table);
        $tabela    = $this->db->escapeIdentifiers($nomeTabela);
        $colunaKey = $this->db->escapeIdentifiers('key');

        $sql = sprintf(
            'SELECT id, value FROM %s WHERE class = ? AND %s = ? AND context IS NULL LIMIT 1',
            is_string($tabela) ? $tabela : $nomeTabela,
            is_string($colunaKey) ? $colunaKey : 'key'
        );

        if ($this->db->DBDriver === 'MySQLi') {
            $sql .= ' FOR UPDATE';
        }

        $query = $this->db->query($sql, [$classe, $chave]);
        if (! $query instanceof ResultInterface) {
            throw new RuntimeException('Não foi possível consultar a configuração.');
        }

        $existente = $query->getRowArray();
        $atual     = $padrao;

        if (is_array($existente) && isset($existente['value']) && is_string($existente['value'])) {
            $desserializado = @unserialize($existente['value'], ['allowed_classes' => false]);
            if (is_array($desserializado)) {
                $atual = $desserializado;
            }
        }

        $dados = [
            'value'   => serialize($mutador($atual)),
            'type'    => 'array',
            'context' => null,
        ];

        if (is_array($existente) && isset($existente['id'])) {
            $ok = $this->update($existente['id'], $dados);
        } else {
            $ok = $this->insert([
                ...$dados,
                'class' => $classe,
                'key'   => $chave,
            ], false);
        }

        if (! $ok) {
            throw new RuntimeException('Não foi possível atualizar a configuração.');
        }
    }
}
