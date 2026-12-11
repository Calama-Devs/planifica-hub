<?php

declare(strict_types=1);

namespace Tests\Database;

use CodeIgniter\Database\MigrationRunner;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Migrations;

final class CriarTabelaGruposMigrationTest extends CIUnitTestCase
{
    public function testEstruturaDaTabelaPreservaIdentificadorDoShield(): void
    {
        $banco = Database::connect('tests', false);
        try {
            $migracoes = new MigrationRunner(new Migrations(), $banco);
            $this->assertTrue($migracoes->force(
                APPPATH . 'Database/Migrations/2026-11-27-142942_CriarTabelaGrupos.php',
                'App',
            ));

            $this->assertSame(
                ['identificador', 'ativo', 'created_at', 'updated_at'],
                $banco->getFieldNames('grupos')
            );
            $this->assertTrue($banco->table('grupos')->insert([
                'identificador' => 'grupo-personalizado',
                'ativo'         => true,
            ]));
            $grupo = $banco->table('grupos')->where('identificador', 'grupo-personalizado')->get()->getRowArray();
            $this->assertNotNull($grupo);
            $this->assertSame(1, (int) $grupo['ativo']);
        } finally {
            $banco->close();
        }
    }
}
