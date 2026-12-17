<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\Migrations\AdicionaChaveNumericaAosGrupos;
use App\Database\Migrations\CriarVinculosDeGruposComPermissoes;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\MigrationRunner;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Migrations;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class CriarVinculosDeGruposComPermissoesMigrationTest extends CIUnitTestCase
{
    private BaseConnection $banco;
    private CriarVinculosDeGruposComPermissoes $migracao;

    protected function setUp(): void
    {
        parent::setUp();

        $this->banco = Database::connect('tests', false);
        $migracoes = new MigrationRunner(new Migrations(), $this->banco);
        foreach (['CodeIgniter\Shield', 'CodeIgniter\Settings'] as $namespace) {
            $this->assertTrue($migracoes->setNamespace($namespace)->latest());
        }

        // Os testes exercitam o esquema com as duas versões da chave de grupo.
        $arquivos = [
            '2026-11-05-150507_CriarTabelaPermissoes.php',
            '2026-11-27-142942_CriarTabelaGrupos.php',
            '2026-11-27-153000_AmpliaIdentificadorGrupos.php',
            '2026-11-30-100000_AdicionarDadosDeCadastroAosGrupos.php',
            '2026-11-30-100100_CriarVinculosDeGruposComPermissoes.php',
            '2026-11-30-160000_AdicionaNomeNormalizadoAosGrupos.php',
            '2026-11-30-164200_AdicionaChaveNumericaAosGrupos.php',
        ];
        foreach ($arquivos as $arquivo) {
            $this->assertTrue($migracoes->force(APPPATH . 'Database/Migrations/' . $arquivo, 'App'));
        }

        $this->migracao = new CriarVinculosDeGruposComPermissoes(Database::forge($this->banco));
    }

    protected function tearDown(): void
    {
        $this->banco->close();
        parent::tearDown();
    }

    #[DataProvider('formatosDeChave')]
    public function testUpReaproveitaTabelaCompativelComVinculos(bool $chaveNumerica, bool $comMetadados): void
    {
        if (! $chaveNumerica) {
            $conversao = new AdicionaChaveNumericaAosGrupos(Database::forge($this->banco));
            $conversao->down();
        }

        if ($comMetadados) {
            $this->adicionarColunaUpdatedAt();
            $this->assertTrue(Database::forge($this->banco)->addColumn('grupos_permissoes', [
                'prioridade' => ['type' => 'INT', 'default' => 0],
            ]));
        }

        $this->banco->table('grupos')->insert(['identificador' => 'grupo_teste']);
        $grupoId = $chaveNumerica ? $this->banco->insertID() : 'grupo_teste';
        $this->banco->table('permissoes')->insert([
            'identificador' => 'teste.consultar',
            'descricao'     => 'Consultar registros de teste',
            'origem'        => 'customizada',
        ]);
        $vinculo = [
            'grupo_id'     => $grupoId,
            'permissao_id' => $this->banco->insertID(),
            'created_at'   => '2026-11-30 10:00:00',
        ];
        if ($comMetadados) {
            $vinculo['updated_at'] = '2026-11-30 10:30:00';
        }
        $this->banco->table('grupos_permissoes')->insert($vinculo);
        $vinculosAntes = $this->banco->table('grupos_permissoes')->get()->getResultArray();
        $this->assertCount(1, $vinculosAntes);

        $this->migracao->up();

        $this->assertSame($vinculosAntes, $this->banco->table('grupos_permissoes')->get()->getResultArray());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Reversão bloqueada: existem permissões vinculadas a grupos.');
        $this->migracao->down();
    }

    /** @return array<string, array{bool, bool}> */
    public static function formatosDeChave(): array
    {
        return [
            'identificador' => [false, false],
            'numérica' => [true, false],
            'numérica com metadados' => [true, true],
        ];
    }

    public function testUpRecusaColunaAdicionalObrigatoriaSemValorPadrao(): void
    {
        $forge = Database::forge($this->banco);
        $this->assertTrue($forge->addColumn('grupos_permissoes', [
            'origem' => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => false],
        ]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Coluna adicional obrigatória sem valor padrão em grupos_permissoes.');
        $this->migracao->up();
    }

    public function testUpRecusaMetadadosAntesDaConversaoDaChave(): void
    {
        $conversao = new AdicionaChaveNumericaAosGrupos(Database::forge($this->banco));
        $conversao->down();
        $this->adicionarColunaUpdatedAt();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A operação descartaria colunas adicionais da tabela grupos_permissoes.');
        $this->migracao->up();
    }

    public function testDownPreservaTabelaVaziaComMetadadosAdicionais(): void
    {
        $this->adicionarColunaUpdatedAt();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A operação descartaria colunas adicionais da tabela grupos_permissoes.');
        $this->migracao->down();
    }

    #[DataProvider('sentidosDeConversao')]
    public function testConversaoRecusaDescartarColunasAdicionais(bool $paraChaveNumerica): void
    {
        $conversao = new AdicionaChaveNumericaAosGrupos(Database::forge($this->banco));
        if ($paraChaveNumerica) {
            $conversao->down();
        }
        $this->adicionarColunaUpdatedAt();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A conversão descartaria colunas adicionais da tabela grupos_permissoes.');
        if ($paraChaveNumerica) {
            $conversao->up();
        } else {
            $conversao->down();
        }
    }

    /** @return array<string, array{bool}> */
    public static function sentidosDeConversao(): array
    {
        return ['para numérica' => [true], 'para identificador' => [false]];
    }

    #[DataProvider('restricoesAusentes')]
    public function testUpRecusaTabelaSemRestricoesDeVinculo(bool $temIndiceUnico): void
    {
        $this->migracao->down();
        $forge = Database::forge($this->banco);
        $forge->addField([
            'id'           => ['type' => 'INT', 'auto_increment' => true],
            'grupo_id'     => ['type' => 'INT'],
            'permissao_id' => ['type' => 'INT'],
            'created_at'   => ['type' => 'DATETIME'],
        ]);
        $forge->addPrimaryKey('id');
        if ($temIndiceUnico) {
            $forge->addUniqueKey(['grupo_id', 'permissao_id']);
        } else {
            $forge->addForeignKey('grupo_id', 'grupos', 'id', onDelete: 'RESTRICT');
            $forge->addForeignKey('permissao_id', 'permissoes', 'id', onDelete: 'RESTRICT');
        }
        $this->assertTrue($forge->createTable('grupos_permissoes'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Tabela grupos_permissoes existente sem as restrições de vínculo esperadas.');
        $this->migracao->up();
    }

    /** @return array<string, array{bool}> */
    public static function restricoesAusentes(): array
    {
        return ['sem índice único' => [false], 'sem chaves estrangeiras' => [true]];
    }

    public function testDownPodeSerReexecutadoETabelaPodeSerRecriada(): void
    {
        $this->migracao->down();
        $this->migracao->down();

        $this->assertFalse($this->banco->tableExists('grupos_permissoes'));

        $this->migracao->up();
        $this->migracao->up();

        $this->assertTrue($this->banco->tableExists('grupos_permissoes'));
    }

    private function adicionarColunaUpdatedAt(): void
    {
        $this->assertTrue(Database::forge($this->banco)->addColumn('grupos_permissoes', [
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]));
    }
}
