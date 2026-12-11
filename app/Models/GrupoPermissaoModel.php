<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class GrupoPermissaoModel extends Model
{
    protected $table         = 'grupos_permissoes';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['grupo_id', 'permissao_id'];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = '';

    /** @return array<string, list<string>> */
    public function mapearPermissoesAtivasPorGrupo(bool $chaveNumerica, ?string $identificador = null): array
    {
        $chaveGrupo = $chaveNumerica ? 'grupos.id' : 'grupos.identificador';
        $consulta = $this->builder()->select('grupos.identificador AS grupo, permissoes.identificador AS permissao')
            ->join('grupos', $chaveGrupo . ' = grupos_permissoes.grupo_id')
            ->join('permissoes', 'permissoes.id = grupos_permissoes.permissao_id')
            ->where('permissoes.deleted_at', null)
            ->orderBy('permissoes.identificador');
        if ($identificador !== null) {
            $consulta->where('grupos.identificador', $identificador);
        }

        $mapa = [];
        foreach ($consulta->get()->getResultArray() as $vinculo) {
            $mapa[$vinculo['grupo']][] = $vinculo['permissao'];
        }

        return $mapa;
    }
}
