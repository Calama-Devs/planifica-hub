<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\Migrations\RemoveArquivosLegadosDeGrupos;
use App\Database\Migrations\RemoveTabelasLegadasDeGrupos;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\AuthGroups;
use Config\Database;

final class RemoveTabelasLegadasDeGruposMigrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const ACAO_LIMPEZA = 'remover_configuracoes_grupos_migrados';

    protected $namespace = null;

    private RemoveTabelasLegadasDeGrupos $migracao;
    private RemoveArquivosLegadosDeGrupos $limpeza;

    protected function setUp(): void
    {
        $this->resetServices();
        parent::setUp();

        $forge = Database::forge($this->db);
        $this->migracao = new RemoveTabelasLegadasDeGrupos($forge);
        $this->limpeza = new RemoveArquivosLegadosDeGrupos($forge);
        $this->migracao->down();
    }

    protected function tearDown(): void
    {
        try {
            $this->migracao->up();
            $this->limpeza->up();
        } finally {
            // A migration de auditoria bloqueia o rollback enquanto houver eventos.
            $this->db->table('eventos_auditoria')->where('acao', self::ACAO_LIMPEZA)->delete();
            parent::tearDown();
        }
    }

    public function testUpApagaAsTabelasSemCriarArquivosOuAfetarOsVinculosDoShield(): void
    {
        $this->criarGrupoLegado();
        $usuarios = model(UserModel::class);
        $usuarios->insert(new User(['username' => 'usuario.teste', 'active' => true]));
        $vinculo = [
            'user_id'    => $usuarios->getInsertID(),
            'group'      => 'beta',
            'created_at' => '2026-11-30 12:00:00',
        ];
        $this->db->table('auth_groups_users')->insert($vinculo);
        $this->seeInDatabase('grupos', ['identificador' => 'grupo_teste']);
        $this->assertArrayNotHasKey('grupo_teste', (new AuthGroups())->groups);

        $this->migracao->up();
        $this->migracao->up();

        $this->assertFalse($this->db->tableExists('grupos'));
        $this->assertFalse($this->db->tableExists('grupos_permissoes'));
        $this->assertFalse($this->db->tableExists('grupos_arquivo'));
        $this->assertFalse($this->db->tableExists('grupos_permissoes_arquivo'));
        $this->assertArrayNotHasKey('grupo_teste', (new AuthGroups())->groups);
        $this->seeInDatabase('auth_groups_users', $vinculo);
        $this->seeInDatabase('permissoes', ['identificador' => 'contas.consultar']);
    }

    public function testDownRecriaOEsquemaEAsChavesEstrangeirasSemRestaurarDados(): void
    {
        $this->criarGrupoLegado();
        $this->migracao->up();
        $this->migracao->down();

        $this->assertSame(0, $this->db->table('grupos')->countAllResults());
        $this->assertSame(0, $this->db->table('grupos_permissoes')->countAllResults());
        $colunas = $this->db->getFieldNames('grupos');
        $this->assertContains('identificador', $colunas);
        $this->assertContains('nome_normalizado', $colunas);
        $referencias = array_column($this->db->getForeignKeyData('grupos_permissoes'), 'foreign_table_name');
        $this->assertEqualsCanonicalizing([
            $this->db->prefixTable('grupos'),
            $this->db->prefixTable('permissoes'),
        ], $referencias);
    }

    public function testLimpezaApagaArquivosAnterioresESoRemoveAsConfiguracoesCopiadas(): void
    {
        $this->criarGrupoLegado();
        $forge = Database::forge($this->db);
        $this->assertTrue($forge->renameTable('grupos', 'grupos_arquivo'));
        $this->assertTrue($forge->renameTable('grupos_permissoes', 'grupos_permissoes_arquivo'));

        $this->db->table('settings')->insert([
            'class'      => AuthGroups::class,
            'key'        => 'gruposMigrados',
            'context'    => 'grupo_teste',
            'type'       => 'array',
            'value'      => serialize(['nome' => 'Grupo de teste']),
            'created_at' => '2026-11-30 12:00:00',
            'updated_at' => '2026-11-30 12:00:00',
        ]);
        setting('AuthGroups.gruposInativos', ['beta']);

        $this->limpeza->up();
        $this->limpeza->up();

        $this->assertFalse($this->db->tableExists('grupos_arquivo'));
        $this->assertFalse($this->db->tableExists('grupos_permissoes_arquivo'));
        $this->dontSeeInDatabase('settings', ['class' => AuthGroups::class, 'key' => 'gruposMigrados']);
        $this->seeInDatabase('settings', [
            'class' => AuthGroups::class,
            'key'   => 'gruposInativos',
            'value' => serialize(['beta']),
        ]);
        $this->seeInDatabase('permissoes', ['identificador' => 'contas.consultar']);
        $evento = [
            'modulo'        => 'permissoes',
            'acao'          => self::ACAO_LIMPEZA,
            'entidade_tipo' => 'configuracao',
            'entidade_id'   => 'AuthGroups.gruposMigrados',
            'usuario_id'    => null,
            'resultado'     => 'concluida',
        ];
        $this->seeNumRecords(1, 'eventos_auditoria', $evento);
    }

    private function criarGrupoLegado(): void
    {
        $this->db->table('grupos')->insert([
            'identificador' => 'grupo_teste',
            'nome'          => 'Grupo de teste',
        ]);
        $grupoId = $this->db->insertID();

        $this->db->table('permissoes')->insert([
            'identificador' => 'contas.consultar',
            'descricao'     => 'Consultar contas',
            'origem'        => 'sistema',
        ]);
        $this->db->table('grupos_permissoes')->insert([
            'grupo_id'     => $grupoId,
            'permissao_id' => $this->db->insertID(),
            'created_at'   => '2026-11-30 12:00:00',
        ]);
    }
}
