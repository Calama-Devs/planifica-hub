<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\Migrations\RemoveTabelasLegadasDeGrupos;
use App\Models\ConfiguracaoGrupoModel;
use CodeIgniter\Config\Factories;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Shield\Test\AuthenticationTesting;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\AuthGroups;
use Config\Database;
use Config\Services;
use RuntimeException;

final class RemoveTabelasLegadasDeGruposMigrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use AuthenticationTesting;

    protected $namespace = null;

    private RemoveTabelasLegadasDeGrupos $migracao;

    protected function setUp(): void
    {
        $this->resetServices();
        parent::setUp();

        $this->migracao = new RemoveTabelasLegadasDeGrupos(Database::forge($this->db));
        $this->migracao->down();
    }

    protected function tearDown(): void
    {
        try {
            $this->migracao->down();
            $this->db->table('grupos_permissoes')->emptyTable();
            $this->db->table('grupos')->emptyTable();
            $this->db->table('eventos_auditoria')->where('entidade_id', 'coordenacao')->delete();
            $this->migracao->up();
        } finally {
            $_SESSION = [];
            parent::tearDown();
        }
    }

    public function testPreservaGrupoVinculosEPermissoesEfetivasNoShieldENaApiV2(): void
    {
        $consulta = $this->criarPermissao('contas.consultar');
        $excluida = $this->criarPermissao('contas.editar', excluida: true);
        $identificador = 'grupo_1234abcd5678';
        $this->criarGrupo($identificador, [$consulta, $excluida]);
        $integrante = $this->criarIntegrante($identificador);
        $superadmin = $this->criarIntegrante('superadmin');

        $config = $this->recarregarAutorizacao();
        $matrizNativa = $config->matrix['superadmin'];
        $this->assertTrue($integrante->can('contas.consultar'));
        $this->assertFalse($integrante->can('contas.editar'));

        $this->migracao->up();
        $this->migracao->up();
        $config = $this->recarregarAutorizacao();

        $this->assertFalse($this->db->tableExists('grupos'));
        $this->assertFalse($this->db->tableExists('grupos_permissoes'));
        $this->assertSame($matrizNativa, $config->matrix['superadmin']);
        $this->seeInDatabase('auth_groups_users', ['user_id' => $integrante->id, 'group' => $identificador]);
        $this->assertTrue($integrante->can('contas.consultar'));
        $this->assertFalse($integrante->can('contas.editar'));

        $grupos = $this->actingAs($superadmin)->get('admin/permissoes-v2/grupos');
        $grupos->assertOK();
        $this->assertSame('Coordenação', json_decode($grupos->getJSON(), true)['grupos'][$identificador]['title']);
        $permissoes = $this->get("admin/permissoes-v2/grupo-permissoes/$identificador");
        $permissoes->assertOK();
        $this->assertSame(['contas.consultar'], array_keys(json_decode($permissoes->getJSON(), true)['permissoes']));
    }

    public function testGrupoMigradoInativoMantemEscopoDeReativacaoEAuditoria(): void
    {
        $consulta = $this->criarPermissao('contas.consultar');
        $this->criarGrupo('coordenacao', [$consulta], ativo: false);
        $integrante = $this->criarIntegrante('coordenacao');
        $operador = $this->criarIntegrante('user');
        $operador->addPermission('grupos.reativar');
        $superadmin = $this->criarIntegrante('superadmin');

        $this->migracao->up();
        $this->recarregarAutorizacao();
        $servico = service('permissaoService');
        $this->assertFalse($integrante->can('contas.consultar'));
        $this->assertSame('GRUPO_REATIVACAO_NAO_AUTORIZADA', $servico->reativarGrupo(
            'coordenacao',
            (int) $operador->id
        )['codigo']);
        $this->assertFalse($integrante->can('contas.consultar'));

        auth()->login($superadmin);
        $tabela = $this->db->escapeIdentifiers($this->db->prefixTable('eventos_auditoria'));
        $this->db->query(
            "CREATE TRIGGER falha_auditoria_reativacao_migrada BEFORE INSERT ON $tabela "
            . "WHEN NEW.acao = 'reativar_grupo' BEGIN SELECT RAISE(ABORT, 'falha'); END"
        );
        try {
            $this->assertFalse($servico->reativarGrupo('coordenacao', (int) $superadmin->id)['sucesso']);
            $this->assertFalse($integrante->can('contas.consultar'));
            $this->dontSeeInDatabase('eventos_auditoria', [
                'entidade_id' => 'coordenacao',
                'acao'        => 'reativar_grupo',
                'resultado'   => 'concluida',
            ]);
        } finally {
            $this->db->query('DROP TRIGGER falha_auditoria_reativacao_migrada');
        }

        $this->assertTrue($servico->reativarGrupo('coordenacao', (int) $superadmin->id)['sucesso']);
        $this->assertTrue($integrante->can('contas.consultar'));
        $this->seeInDatabase('eventos_auditoria', [
            'usuario_id'  => $superadmin->id,
            'entidade_id' => 'coordenacao',
            'acao'        => 'reativar_grupo',
            'resultado'   => 'concluida',
        ]);
    }

    public function testDownRestauraRegistrosEChavesESoRemoveConfiguracoesDaMigracao(): void
    {
        $consulta = $this->criarPermissao('contas.consultar');
        $excluida = $this->criarPermissao('contas.editar', excluida: true);
        $this->criarGrupo('coordenacao', [$consulta, $excluida], ativo: false);
        setting('AuthGroups.gruposInativos', ['beta']);
        $grupoAntes = $this->db->table('grupos')->get()->getResultArray();
        $vinculosAntes = $this->db->table('grupos_permissoes')->orderBy('id')->get()->getResultArray();

        $this->migracao->up();
        $this->migracao->down();
        $this->migracao->down();

        $this->assertSame($grupoAntes, $this->db->table('grupos')->get()->getResultArray());
        $vinculosRestaurados = $this->db->table('grupos_permissoes')->orderBy('id')->get()->getResultArray();
        $this->assertSame($vinculosAntes, $vinculosRestaurados);
        $chaves = $this->db->getForeignKeyData('grupos_permissoes');
        $this->assertContains($this->db->prefixTable('grupos'), array_column($chaves, 'foreign_table_name'));
        $this->assertSame([], (new ConfiguracaoGrupoModel($this->db))->obterGruposMigrados());
        Services::resetSingle('settings');
        $this->assertSame(['beta'], setting('AuthGroups.gruposInativos'));
    }

    public function testFalhaDeCopiaMantemTabelasOriginaisENaoPersisteGruposParciais(): void
    {
        $this->criarGrupo('coordenacao', []);
        $this->criarGrupo('secretaria', []);
        $tabela = $this->db->escapeIdentifiers($this->db->prefixTable('settings'));
        $this->db->query(
            "CREATE TRIGGER falha_grupo_migrado BEFORE INSERT ON $tabela "
            . "WHEN NEW.key = 'gruposMigrados' AND NEW.context = 'secretaria' "
            . "BEGIN SELECT RAISE(ABORT, 'falha de cópia'); END"
        );

        try {
            $this->migracao->up();
            $this->fail('Uma cópia incompleta não pode arquivar as tabelas legadas.');
        } catch (RuntimeException $erro) {
            $this->assertSame('Não foi possível gravar todos os grupos migrados.', $erro->getMessage());
        } finally {
            $this->db->query('DROP TRIGGER falha_grupo_migrado');
        }

        $this->assertTrue($this->db->tableExists('grupos'));
        $this->assertTrue($this->db->tableExists('grupos_permissoes'));
        $this->assertFalse($this->db->tableExists('grupos_arquivo'));
        $this->assertSame(2, $this->db->table('grupos')->countAllResults());
        $this->assertSame([], (new ConfiguracaoGrupoModel($this->db))->obterGruposMigrados());
    }

    private function criarPermissao(string $identificador, bool $excluida = false): int
    {
        $this->db->table('permissoes')->insert([
            'identificador' => $identificador,
            'descricao'     => 'Permissão para teste de migração',
            'origem'        => 'sistema',
            'deleted_at'    => $excluida ? '2026-11-30 13:00:00' : null,
        ]);

        return (int) $this->db->insertID();
    }

    /** @param list<int> $permissoes */
    private function criarGrupo(string $identificador, array $permissoes, bool $ativo = true): void
    {
        $this->db->table('grupos')->insert([
            'identificador'    => $identificador,
            'nome'             => 'Coordenação',
            'descricao'        => 'Grupo para teste de migração',
            'ativo'            => $ativo,
            'created_at'       => '2026-11-30 10:00:00',
        ]);
        $id = $this->db->insertID();
        foreach ($permissoes as $permissao) {
            $this->db->table('grupos_permissoes')->insert([
                'grupo_id'     => $id,
                'permissao_id' => $permissao,
                'created_at'   => '2026-11-30 12:00:00',
            ]);
        }
    }

    private function criarIntegrante(string $grupo): User
    {
        $usuarios = model(UserModel::class);
        $usuarios->insert(new User(['username' => 'integrante.' . $grupo, 'active' => true]));
        $id = $usuarios->getInsertID();
        $this->db->table('auth_groups_users')->insert([
            'user_id'    => $id,
            'group'      => $grupo,
            'created_at' => '2026-11-30 12:00:00',
        ]);
        $integrante = $usuarios->findById($id);
        $this->assertInstanceOf(User::class, $integrante);

        return $integrante;
    }

    private function recarregarAutorizacao(): AuthGroups
    {
        $config = new AuthGroups();
        Factories::injectMock('config', AuthGroups::class, $config);
        Services::resetSingle('settings');

        return $config;
    }
}
