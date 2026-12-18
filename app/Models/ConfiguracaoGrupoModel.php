<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;
use CodeIgniter\Settings\Config\Settings;
use Config\AuthGroups;

class ConfiguracaoGrupoModel extends Model
{
    protected $table = 'settings';
    protected $returnType = 'array';

    /**
     * @param array<mixed> $anteriores
     * @param list<mixed>  $atuais
     */
    public function atualizarListaInativos(array $anteriores, array $atuais): bool
    {
        $configuracao = config(Settings::class);
        $grupo = $configuracao->database['group'];
        if ($grupo !== null && db_connect($grupo) !== $this->db) {
            return false;
        }
        
        $tabela = $configuracao->database['table'];
        $agora  = date('Y-m-d H:i:s');

        $existe = $this->builder($tabela)
            ->where('class', AuthGroups::class)
            ->where('key', 'gruposInativos')
            ->where('context', null)
            ->countAllResults() > 0;

        if (! $existe) {
            if ($anteriores !== []) {
                return false;
            }

            $inserido = $this->builder($tabela)->insert([
                'class'      => AuthGroups::class,
                'key'        => 'gruposInativos',
                'value'      => serialize($atuais),
                'type'       => 'array',
                'context'    => null,
                'created_at' => $agora,
                'updated_at' => $agora,
            ]);

            return $inserido !== false && $this->db->affectedRows() === 1;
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
