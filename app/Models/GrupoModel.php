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

    public function possuiMetadadosCadastrados(string $identificador): bool
    {
        return $this->db->tableExists($this->table)
            && $this->where('identificador', $identificador)
                ->where('nome !=', null)
                ->countAllResults() > 0;
    }

    /** @param array<string, string> $dados */
    public function atualizarMetadadosCadastrados(string $identificador, array $dados): bool
    {
        return $this->where('identificador', $identificador)
            ->where('nome !=', null)
            ->update(null, $dados);
    }
}
