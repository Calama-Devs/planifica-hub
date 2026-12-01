<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\PermissaoModel;
use App\Services\PermissaoService;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\AuthGroups;

final class PermissaoServiceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace = null;

    private PermissaoService $service;
    private PermissaoModel $model;
    private int $usuarioId;

    protected function setUp(): void
    {
        $this->resetServices();
        parent::setUp();

        $this->model   = model(PermissaoModel::class);
        $this->service = new PermissaoService($this->model);

        $this->seed(\App\Database\Seeds\PermissoesSeeder::class);

        $usuarios = model(UserModel::class);
        $usuarios->save(new User(['username' => 'admin.teste']));
        $this->usuarioId = (int) $usuarios->getInsertID();

        /** @var User $usuario */
        $usuario = $usuarios->findById($this->usuarioId);
        $usuario->addGroup('superadmin');
    }

    public function testSincronizarCatalogoGarantePermissoesDeCodigoNoBancoESemPoluirSettings(): void
    {
        $catalogo = $this->service->sincronizarCatalogo();

        $this->assertArrayHasKey('contas.consultar', $catalogo);
        $this->assertArrayHasKey('contas.criar', $catalogo);
        $this->assertArrayHasKey('acessos.administrar', $catalogo);

        $this->dontSeeInDatabase('settings', ['key' => 'permissions']);

        $authGroups = config(AuthGroups::class);
        $this->assertArrayHasKey('contas.consultar', $authGroups->permissions);
    }

    public function testListarPermissoesRetornaTodasAtivasESincronizaComCodigo(): void
    {
        $permissoes = $this->service->listarPermissoes();

        $this->assertNotEmpty($permissoes);
        $identificadores = array_column($permissoes, 'identificador');

        $this->assertContains('contas.consultar', $identificadores);
        $this->assertContains('contas.criar', $identificadores);
        $this->assertContains('acessos.administrar', $identificadores);
    }

    public function testBuscarPorIdRetornaRegistroCorretoOuNulo(): void
    {
        $registro = $this->model->buscarPorIdentificador('contas.consultar');
        $this->assertNotNull($registro);

        $encontrado = $this->service->buscarPorId((int) $registro['id']);
        $this->assertNotNull($encontrado);
        $this->assertSame('contas.consultar', $encontrado['identificador']);

        $naoEncontrado = $this->service->buscarPorId(999999);
        $this->assertNull($naoEncontrado);
    }

    public function testSincronizacaoCatalogoExecutaComSegurancaSemLancarExcecao(): void
    {
        $catalogo = $this->service->sincronizarCatalogo();
        $this->assertNotEmpty($catalogo);

        setting('AuthGroups.permissions', ['dummy.permissao' => 'Teste']);
        $this->seeInDatabase('settings', ['key' => 'permissions']);

        $catalogoAposLimpeza = $this->service->sincronizarCatalogo();
        $this->assertNotEmpty($catalogoAposLimpeza);
        $this->dontSeeInDatabase('settings', ['key' => 'permissions']);
    }

    public function testAuthGroupsCarregaPermissaoAtivaDoBancoMesmoComOrigemSistema(): void
    {
        $this->model->insert([
            'identificador' => 'auditoria.consultar',
            'descricao'     => 'Permite consultar logs de auditoria institucional',
            'origem'        => 'sistema',
            'created_by'    => $this->usuarioId,
            'updated_by'    => $this->usuarioId,
        ]);

        $authGroups = new AuthGroups();
        $this->assertArrayHasKey('auditoria.consultar', $authGroups->permissions);
        $this->assertSame(
            'Permite consultar logs de auditoria institucional',
            $authGroups->permissions['auditoria.consultar']
        );
    }

    public function testAuthGroupsNuncaSobrescreveDescricaoDePermissaoNativaVersionada(): void
    {
        $registro = $this->model->buscarPorIdentificador('contas.consultar');
        $this->assertNotNull($registro);

        $this->model->update((int) $registro['id'], [
            'descricao' => 'Tentativa de sobrescrever descrição nativa pelo banco',
        ]);

        $authGroups = new AuthGroups();
        $this->assertSame(
            'Consultar a lista e os dados das contas de usuário',
            $authGroups->permissions['contas.consultar']
        );
    }

    public function testListarGruposRetornaContagemDeUsuariosVinculadosEIndicacaoDeProtecao(): void
    {
        $usuarios = model(UserModel::class);
        $usuarios->save(new User(['username' => 'operador.admin']));
        /** @var User $admin */
        $admin = $usuarios->findById($usuarios->getInsertID());
        $admin->addGroup('admin');

        $resultado = $this->service->listarGrupos(0, 10);

        $this->assertSame(5, $resultado['total']);
        $this->assertSame(5, $resultado['filtrados']);
        $this->assertCount(5, $resultado['grupos']);

        $porSlug = array_column($resultado['grupos'], null, 'identificador');
        $this->assertSame(1, $porSlug['superadmin']['usuarios_vinculados']);
        $this->assertTrue($porSlug['superadmin']['protegido']);
        $this->assertTrue($porSlug['user']['protegido']);
        $this->assertSame(1, $porSlug['admin']['usuarios_vinculados']);
        $this->assertFalse($porSlug['admin']['protegido']);
        $this->assertSame('ativo', $porSlug['admin']['situacao']);
    }

    public function testListarGruposAplicaBuscaEPaginacaoCorretamente(): void
    {
        $buscaNome = $this->service->listarGrupos(0, 10, 'beta');
        $this->assertSame(5, $buscaNome['total']);
        $this->assertSame(1, $buscaNome['filtrados']);
        $this->assertSame('beta', $buscaNome['grupos'][0]['identificador']);

        $semResultado = $this->service->listarGrupos(0, 10, 'grupo-inexistente-xyz');
        $this->assertSame(5, $semResultado['total']);
        $this->assertSame(0, $semResultado['filtrados']);
        $this->assertSame([], $semResultado['grupos']);

        $pagina = $this->service->listarGrupos(1, 2);
        $this->assertSame(5, $pagina['total']);
        $this->assertSame(5, $pagina['filtrados']);
        $this->assertCount(2, $pagina['grupos']);
    }

    public function testListarPermissoesPorCategoriaAgrupaERespeitaPermissoesDoOperador(): void
    {
        $usuarios = model(UserModel::class);
        $usuarios->save(new User(['username' => 'operador.restrito', 'active' => true]));
        /** @var User $operador */
        $operador = $usuarios->findById($usuarios->getInsertID());
        $operador->addPermission('acessos.administrar');

        $categorias = $this->service->listarPermissoesPorCategoria($operador);

        $this->assertNotEmpty($categorias);
        $porChave = array_column($categorias, null, 'chave');
        $this->assertArrayHasKey('contas', $porChave);
        $this->assertArrayHasKey('acessos', $porChave);

        $permissoesContas  = array_column($porChave['contas']['permissoes'], null, 'identificador');
        $permissoesAcessos = array_column($porChave['acessos']['permissoes'], null, 'identificador');

        $this->assertFalse($permissoesContas['contas.criar']['habilitada']);
        $this->assertTrue($permissoesAcessos['acessos.administrar']['habilitada']);
    }

    public function testConsultarGrupoParaEdicaoRetornaDadosEPermissoesAtuais(): void
    {
        $usuarios = model(UserModel::class);
        /** @var User $superadmin */
        $superadmin = $usuarios->findById($this->usuarioId);

        $resultado = $this->service->consultarGrupoParaEdicao('admin', $superadmin);

        $this->assertTrue($resultado['sucesso']);
        $this->assertSame('GRUPO_CONSULTADO', $resultado['codigo']);
        $this->assertArrayHasKey('grupo', $resultado);

        $grupo = $resultado['grupo'];
        $this->assertSame('admin', $grupo['identificador']);
        $this->assertSame('Administrador de contas', $grupo['nome']);
        $this->assertFalse($grupo['protegido']);
        $this->assertSame([], $grupo['campos_protegidos']);
        $this->assertContains('contas.consultar', $grupo['permissoes_vinculadas']);
        $this->assertContains('contas.editar', $grupo['permissoes_vinculadas']);
    }

    public function testConsultarGrupoParaEdicaoDiferenciaOpcoesProtegidas(): void
    {
        $usuarios = model(UserModel::class);
        $usuarios->save(new User(['username' => 'operador.restrito.edicao', 'active' => true]));
        /** @var User $operador */
        $operador = $usuarios->findById($usuarios->getInsertID());
        $operador->addPermission('acessos.administrar');

        $consultaAdmin = $this->service->consultarGrupoParaEdicao('admin', $operador);
        $this->assertTrue($consultaAdmin['sucesso']);

        $porCategoria      = array_column($consultaAdmin['grupo']['categorias_permissoes'], null, 'chave');
        $permissoesContas  = array_column($porCategoria['contas']['permissoes'], null, 'identificador');
        $permissoesAcessos = array_column($porCategoria['acessos']['permissoes'], null, 'identificador');

        $this->assertTrue($permissoesContas['contas.criar']['protegida']);
        $this->assertFalse($permissoesContas['contas.criar']['editavel']);
        $this->assertFalse($permissoesAcessos['acessos.administrar']['protegida']);
        $this->assertTrue($permissoesAcessos['acessos.administrar']['editavel']);

        /** @var User $superadmin */
        $superadmin         = $usuarios->findById($this->usuarioId);
        $consultaSuperadmin = $this->service->consultarGrupoParaEdicao('superadmin', $superadmin);
        $this->assertTrue($consultaSuperadmin['sucesso']);
        $this->assertTrue($consultaSuperadmin['grupo']['protegido']);
        $this->assertContains('nome', $consultaSuperadmin['grupo']['campos_protegidos']);

        $catSuper = array_column($consultaSuperadmin['grupo']['categorias_permissoes'], null, 'chave');
        $permSuper = array_column($catSuper['acessos']['permissoes'], null, 'identificador');
        $this->assertTrue($permSuper['acessos.administrar']['protegida']);
        $this->assertFalse($permSuper['acessos.administrar']['editavel']);
    }

    public function testConsultarGrupoParaEdicaoRetornaNaoEncontradoParaSlugInexistenteOuInvalido(): void
    {
        $inexistente = $this->service->consultarGrupoParaEdicao('grupo-que-nao-existe');
        $this->assertFalse($inexistente['sucesso']);
        $this->assertSame('nao_encontrado', $inexistente['tipo']);
        $this->assertSame('GRUPO_NAO_ENCONTRADO', $inexistente['codigo']);

        $invalido = $this->service->consultarGrupoParaEdicao('grupo invalido!');
        $this->assertFalse($invalido['sucesso']);
        $this->assertSame('GRUPO_NAO_ENCONTRADO', $invalido['codigo']);
    }
}
