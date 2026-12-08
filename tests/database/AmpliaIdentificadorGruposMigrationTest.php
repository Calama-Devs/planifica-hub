<?php

declare(strict_types=1);

namespace Tests\Database;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\MigrationRunner;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Migrations;
use RuntimeException;

final class AmpliaIdentificadorGruposMigrationTest extends CIUnitTestCase
{
    private const MIGRATION = APPPATH . 'Database/Migrations/2026-11-27-153000_AmpliaIdentificadorGrupos.php';

    private BaseConnection $banco;
    private MigrationRunner $migracoes;

    protected function setUp(): void
    {
        parent::setUp();

        $this->banco = Database::connect('tests', false);
        $this->migracoes = new MigrationRunner(new Migrations(), $this->banco);
        $this->assertTrue($this->migracoes->force(
            APPPATH . 'Database/Migrations/2026-11-27-142942_CriarTabelaGrupos.php',
            'App',
        ));
        $this->assertTrue($this->migracoes->force(self::MIGRATION, 'App'));
    }

    protected function tearDown(): void
    {
        $this->banco->close();
        parent::tearDown();
    }

    public function testRollbackBloqueiaPerdaDeMetadadosPersistidos(): void
    {
        $this->assertTrue($this->banco->table('grupos')->insert([
            'identificador' => 'admin',
            'ativo'         => false,
        ]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Reversão bloqueada: ela removeria os metadados dos grupos.');
        $this->migracoes->force(self::MIGRATION, 'App');
    }

    public function testRollbackComTabelaVaziaMantemOsDadosSemMetadados(): void
    {
        $this->assertTrue($this->migracoes->force(self::MIGRATION, 'App'));

        $this->assertTrue($this->banco->tableExists('grupos'));
        $this->assertSame(0, $this->banco->table('grupos')->countAllResults());
    }
}
