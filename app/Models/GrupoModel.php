<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class GrupoModel extends Model
{
    protected $table            = 'grupos';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;
    protected $allowedFields    = ['identificador', 'nome', 'nome_normalizado', 'descricao', 'ativo'];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    public function temChavePrimariaNumerica(): bool
    {
        if (! $this->db->tableExists($this->table)) {
            return false;
        }

        foreach ($this->db->getFieldData($this->table) as $coluna) {
            if ($coluna->name === $this->primaryKey && $coluna->primary_key) {
                return true;
            }
        }

        return false;
    }

    /** @phpstan-impure */
    public function existeNomeNormalizado(string $nomeNormalizado): bool
    {
        return $this->where('nome_normalizado', $nomeNormalizado)->countAllResults() > 0;
    }

    public function existeIdentificador(string $identificador): bool
    {
        return $this->where('identificador', $identificador)->countAllResults() > 0;
    }

    /** @return array<string, array<string, mixed>> */
    public function obterMapaGrupos(): array
    {
        if (! $this->db->tableExists($this->table)) {
            return [];
        }

        return array_column($this->findAll(), null, 'identificador');
    }

    public function reativarPorIdentificador(string $identificador): bool
    {
        $gravado = $this->where('identificador', $identificador)
            ->where('ativo', false)
            ->update(null, ['ativo' => true]);

        return $gravado && $this->db->affectedRows() === 1;
    }
}
