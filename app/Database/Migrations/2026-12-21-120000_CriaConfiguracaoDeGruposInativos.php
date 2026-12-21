<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\Migration;
use CodeIgniter\Settings\Config\Settings;
use Config\AuthGroups;

/**
 * Cria a lista vazia de grupos inativos, para que a aplicação apenas a atualize. Sem o registro,
 * duas primeiras desativações simultâneas poderiam inserir linhas duplicadas.
 */
class CriaConfiguracaoDeGruposInativos extends Migration
{
    public function up(): void
    {
        if ($this->registro()->countAllResults() > 0) {
            return;
        }

        $agora = date('Y-m-d H:i:s');

        $this->db->table(config(Settings::class)->database['table'])->insert([
            'class'      => AuthGroups::class,
            'key'        => 'gruposInativos',
            'value'      => serialize([]),
            'type'       => 'array',
            'context'    => null,
            'created_at' => $agora,
            'updated_at' => $agora,
        ]);
    }

    public function down(): void
    {
        // Uma lista preenchida é dado de uso do sistema e não pode ser descartada.
        $this->registro()->where('value', serialize([]))->delete();
    }

    private function registro(): BaseBuilder
    {
        return $this->db->table(config(Settings::class)->database['table'])
            ->where('class', AuthGroups::class)
            ->where('key', 'gruposInativos')
            ->where('context', null);
    }
}
