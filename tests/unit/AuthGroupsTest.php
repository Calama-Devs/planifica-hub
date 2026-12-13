<?php

namespace Tests\Unit;

use CodeIgniter\Shield\Authorization\PermissionMatcher;
use CodeIgniter\Test\CIUnitTestCase;
use Config\AuthGroups;

final class AuthGroupsTest extends CIUnitTestCase
{
    public function testMatrixUsaApenasGruposEPermissoesDeclaradas(): void
    {
        $config = config(AuthGroups::class);
        $grupos = array_keys($config->groups);
        $permissoes = array_keys($config->permissions);

        foreach ($config->matrix as $chave => $valores) {
            $this->assertContains($chave, $grupos, "Grupo '$chave' na matrix não existe em \$grupos");
            foreach ($valores as $valor) {
                if (str_contains($valor, '*')) {
                    $existeValor = false;
                    foreach ($permissoes as $permissao) {
                        if (PermissionMatcher::matches($permissao, [$valor])) {
                            $existeValor = true;
                            break;
                        }
                    }
                    $this->assertTrue(
                        $existeValor,
                        "Curinga '$valor' do grupo '$chave' não existe para nenhuma permissão em \$permissoes"
                    );
                } else {
                    $this->assertContains(
                        $valor,
                        $permissoes,
                        "Permissão '$valor' do grupo '$chave' não existe em \$permissoes"
                    );
                }
            }
        }
    }

    public function testTodoGrupoTemPermissaoGerenciar(): void
    {
        $config = config(AuthGroups::class);
        foreach (array_keys($config->groups) as $grupo) {
            if ($grupo === 'superadmin') {
                continue;
            }
            $this->assertArrayHasKey(
                "gerenciar.$grupo",
                $config->permissions,
                "Grupo '$grupo' não tem 'gerenciar.$grupo' em \$permissions"
            );
        }
    }
}
