<?php

declare(strict_types=1);

namespace App\Models;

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
     * Persiste uma configuração do tipo array na tabela de settings.
     *
     * @param array<mixed> $valor
     */
    public function salvarArray(string $classe, string $chave, array $valor): void
    {
        $existente = $this->select('id')
            ->where('class', $classe)
            ->where('key', $chave)
            ->where('context', null)
            ->first();

        $dados = [
            'value'   => serialize($valor),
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
