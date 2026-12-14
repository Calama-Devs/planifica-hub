<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\IdentificadorGrupoInvalidoException;
use App\Models\PermissaoModel;
use App\Models\EventoAuditoriaModel;
use App\Models\GrupoModel;
use App\Models\GrupoUsuarioModel;
use App\Services\AuditoriaService;
use App\Services\PermissaoService;
use CodeIgniter\Shield\Authorization\AuthorizationException;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\AuthGroups;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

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
        $usuarios->save(new User(['username' => 'admin.teste', 'active' => true]));
        $this->usuarioId = (int) $usuarios->getInsertID();

        /** @var User $usuario */
        $usuario = $usuarios->findById($this->usuarioId);
        $usuario->addGroup('superadmin');
        auth()->login($usuario);
    }

    protected function tearDown(): void
    {
        auth()->logout();

        if ($this->db->tableExists('eventos_auditoria')) {
            $this->db->table('eventos_auditoria')
                ->where('modulo', 'permissoes')
                ->whereIn('acao', ['listar_grupos', 'consultar_grupo', 'reativar_grupo', 'editar_grupo'])
                ->delete();
        }

        if ($this->db->tableExists('grupos')) {
            $this->db->table('grupos')->emptyTable();
        }

        parent::tearDown();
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
            'Consultar a lista de contas de usuário e seus dados',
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

        $this->assertSame(7, $resultado['total']);
        $this->assertSame(7, $resultado['filtrados']);
        $this->assertCount(7, $resultado['grupos']);

        $porSlug = array_column($resultado['grupos'], null, 'identificador');
        $this->assertSame(1, $porSlug['superadmin']['usuarios_vinculados']);
        $this->assertTrue($porSlug['superadmin']['protegido']);
        $this->assertTrue($porSlug['user']['protegido']);
        $this->assertSame(0, $porSlug['developer']['usuarios_vinculados']);
        $this->assertSame(1, $porSlug['admin']['usuarios_vinculados']);
        $this->assertFalse($porSlug['admin']['protegido']);
        $this->assertSame('ativo', $porSlug['admin']['situacao']);
    }

    public function testListarGruposAplicaBuscaEPaginacaoCorretamente(): void
    {
        $buscaNome = $this->service->listarGrupos(0, 10, 'beta');
        $this->assertSame(7, $buscaNome['total']);
        $this->assertSame(1, $buscaNome['filtrados']);
        $this->assertSame('beta', $buscaNome['grupos'][0]['identificador']);

        $semResultado = $this->service->listarGrupos(0, 10, 'grupo-inexistente-xyz');
        $this->assertSame(7, $semResultado['total']);
        $this->assertSame(0, $semResultado['filtrados']);
        $this->assertSame([], $semResultado['grupos']);

        $pagina = $this->service->listarGrupos(1, 2);
        $this->assertSame(7, $pagina['total']);
        $this->assertSame(7, $pagina['filtrados']);
        $this->assertCount(2, $pagina['grupos']);
    }

    public function testConsultaIndividualRetornaDadosPersistidosEAuditaOperador(): void
    {
        $grupoModel = model(GrupoModel::class);
        $grupoModel->insert(['identificador' => 'admin', 'ativo' => false]);

        $grupo = $this->service->buscarGrupoPorIdentificador('admin');
        $listagem = $this->service->listarGrupos(0, 10, '', 'inativos');
        $grupoListagem = array_column($listagem['grupos'], null, 'identificador')['admin'];

        $this->assertNotNull($grupo);
        $this->assertSame([
            ...$grupoListagem,
            'permissoes'            => [
                'contas.consultar',
                'contas.criar',
                'contas.editar',
                'contas.redefinir_senha',
                'grupos.consultar',
                'grupos.atribuir',
                'permissoes.consultar',
                'permissoes.atribuir',
                'gerenciar.refeicoes',
                'gerenciar.horarios',
                'gerenciar.developer',
                'gerenciar.user',
                'gerenciar.beta',
            ],
            'campos_protegidos'     => [],
            'categorias_permissoes' => $this->service->listarPermissoesPorCategoria(auth()->user()),
        ], $grupo);
        $this->assertSame('admin', $grupo['identificador']);
        $this->assertSame('bloqueado', $grupo['situacao']);
        $this->assertFalse($grupo['ativo']);
        $this->assertArrayHasKey('usuarios_vinculados', $grupo);
        $this->assertArrayHasKey('protegido', $grupo);
        $this->seeInDatabase('eventos_auditoria', [
            'modulo'        => 'permissoes',
            'acao'          => 'consultar_grupo',
            'entidade_tipo' => 'grupo',
            'entidade_id'   => 'admin',
            'usuario_id'    => $this->usuarioId,
            'resultado'     => 'concluida',
        ]);
    }

    public function testGrupoInexistenteRetornaNuloEAuditaRecusa(): void
    {
        $this->assertNull($this->service->buscarGrupoPorIdentificador('inexistente'));

        $this->seeInDatabase('eventos_auditoria', [
            'acao'          => 'consultar_grupo',
            'entidade_tipo' => 'grupo',
            'entidade_id'   => 'inexistente',
            'resultado'     => 'recusada',
        ]);
    }

    public function testListagemContaUsuariosDistintosEIgnoraSoftDelete(): void
    {
        $usuarios = model(UserModel::class);
        $usuarios->save(new User(['username' => 'admin.vinculo.ativo']));
        /** @var User $usuarioAtivo */
        $usuarioAtivo = $usuarios->findById($usuarios->getInsertID());
        $usuarioAtivo->addGroup('admin');

        $this->db->table('auth_groups_users')->insert([
            'user_id'    => $usuarioAtivo->id,
            'group'      => 'admin',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $usuarios->save(new User(['username' => 'admin.vinculo.removido']));
        $usuarioRemovidoId = (int) $usuarios->getInsertID();
        /** @var User $usuarioRemovido */
        $usuarioRemovido = $usuarios->findById($usuarioRemovidoId);
        $usuarioRemovido->addGroup('admin');
        $usuarios->delete($usuarioRemovidoId);

        $resultado = $this->service->listarGrupos();
        $porIdentificador = array_column($resultado['grupos'], null, 'identificador');

        $this->assertSame(1, $porIdentificador['admin']['usuarios_vinculados']);
    }

    public function testOrdenacaoPorNomeEmpatadoUsaIdentificador(): void
    {
        /** @var array<string, array<string, string>> $grupos */
        $grupos = setting('AuthGroups.groups');
        $grupos['zeta-personalizado'] = [
            'title'       => 'Grupo repetido',
            'description' => 'Grupo personalizado de teste.',
        ];
        $grupos['alfa-personalizado'] = [
            'title'       => 'Grupo repetido',
            'description' => 'Outro grupo personalizado de teste.',
        ];
        setting('AuthGroups.groups', $grupos);

        $resultado = $this->service->listarGrupos();
        $ids = array_column($resultado['grupos'], 'identificador');
        $posicaoAlfa = array_search('alfa-personalizado', $ids, true);
        $posicaoZeta = array_search('zeta-personalizado', $ids, true);

        $this->assertIsInt($posicaoAlfa);
        $this->assertIsInt($posicaoZeta);
        $this->assertLessThan($posicaoZeta, $posicaoAlfa);
    }

    public function testRecusaConsultaSemPermissaoEAuditaOperador(): void
    {
        auth()->logout();

        $usuarios = model(UserModel::class);
        $usuarios->save(new User(['username' => 'usuario.sem.permissao', 'active' => true]));
        /** @var User $usuario */
        $usuario = $usuarios->findById($usuarios->getInsertID());
        $usuario->addGroup('user');
        $usuario->addPermission('acessos.administrar');
        auth()->login($usuario);

        try {
            $this->service->listarGrupos();
            $this->fail('A consulta sem permissão deveria ser recusada.');
        } catch (AuthorizationException) {
            $this->seeInDatabase('eventos_auditoria', [
                'acao'       => 'listar_grupos',
                'usuario_id' => $usuario->id,
                'resultado'  => 'recusada',
            ]);
        }
    }

    public function testFalhaAoAuditarConsultaNaoRetornaSucesso(): void
    {
        $auditoria = new class extends AuditoriaService {
            public function registrar(array $evento): void
            {
                throw new RuntimeException('Falha simulada de auditoria.');
            }
        };
        $service = new PermissaoService(
            $this->model,
            model(GrupoUsuarioModel::class),
            model(GrupoModel::class),
            $auditoria
        );

        try {
            $service->listarGrupos();
            $this->fail('A falha de auditoria deveria impedir o sucesso.');
        } catch (RuntimeException $erro) {
            $this->assertSame('Falha simulada de auditoria.', $erro->getMessage());
        }

        $this->seeNumRecords(0, 'eventos_auditoria', []);
    }

    public function testFalhaNaConsultaGeraEventoErroEAExcecao(): void
    {
        $grupoUsuarioModel = new class extends GrupoUsuarioModel {
            public function contarUsuariosPorGrupo(): array
            {
                throw new RuntimeException('Falha simulada na consulta.');
            }
        };
        $service = new PermissaoService(
            $this->model,
            $grupoUsuarioModel,
            model(GrupoModel::class)
        );

        try {
            $service->listarGrupos();
            $this->fail('A falha de consulta deveria ser propagada.');
        } catch (RuntimeException $erro) {
            $this->assertSame('Falha simulada na consulta.', $erro->getMessage());
        }

        $this->seeInDatabase('eventos_auditoria', [
            'acao'       => 'listar_grupos',
            'usuario_id' => $this->usuarioId,
            'resultado'  => 'erro',
        ]);
    }

    #[DataProvider('provedorIdentificadoresInvalidos')]
    public function testIdentificadorInvalidoEhRecusadoEAuditado(string $identificador): void
    {
        try {
            $this->service->buscarGrupoPorIdentificador($identificador);
            $this->fail('O identificador inválido deveria ser recusado.');
        } catch (IdentificadorGrupoInvalidoException) {
            $this->seeInDatabase('eventos_auditoria', [
                'acao'       => 'consultar_grupo',
                'usuario_id' => $this->usuarioId,
                'resultado'  => 'recusada',
            ]);
        }
    }

    public static function provedorIdentificadoresInvalidos(): array
    {
        return [
            'somente espaços'       => ['   '],
            'acima do limite'       => [str_repeat('a', 256)],
            'caractere de controle' => ["grupo\x7F"],
        ];
    }

    public function testIdentificadorPersonalizadoCompativelComShieldNaoEhAlterado(): void
    {
        /** @var array<string, array<string, string>> $grupos */
        $grupos = setting('AuthGroups.groups');
        $identificador = str_repeat('grupo-', 30);
        $grupos[$identificador] = [
            'title'       => 'Grupo personalizado longo',
            'description' => 'Identificador compatível com a coluna do Shield.',
        ];
        setting('AuthGroups.groups', $grupos);

        $grupo = $this->service->buscarGrupoPorIdentificador($identificador);

        $this->assertNotNull($grupo);
        $this->assertSame($identificador, $grupo['identificador']);
        $this->seeInDatabase('eventos_auditoria', [
            'acao'        => 'consultar_grupo',
            'entidade_id' => null,
            'resultado'   => 'concluida',
        ]);
    }

    public function testListarGruposFiltraAtivosEInativosEReativaGrupoComSucesso(): void
    {
        service('settings')->set('AuthGroups.groups', [
            'alfa' => ['title' => 'Grupo Alfa', 'description' => 'Primeiro'],
            'beta' => ['title' => 'Grupo Beta', 'description' => 'Segundo'],
        ]);
        service('settings')->set('AuthGroups.gruposInativos', ['beta']);
        model(GrupoModel::class)->insert(['identificador' => 'beta', 'ativo' => false]);

        $ativos = $this->service->listarGrupos(0, 10, '', 'ativos');
        $this->assertCount(1, $ativos['grupos']);
        $this->assertSame('alfa', $ativos['grupos'][0]['identificador']);

        $inativos = $this->service->listarGrupos(0, 10, '', 'inativos');
        $this->assertCount(1, $inativos['grupos']);
        $this->assertSame('beta', $inativos['grupos'][0]['identificador']);
        $this->assertFalse($inativos['grupos'][0]['ativo']);

        $ator = auth()->getProvider()->findById($this->usuarioId);
        $this->assertNotNull($ator);
        $ator->activate();
        $ator->removeGroup('superadmin');
        $ator->addPermission('grupos.reativar');

        $resultado = $this->service->reativarGrupo('beta', $this->usuarioId);
        $this->assertTrue($resultado['sucesso'], $resultado['mensagem'] ?? '');
        $this->assertSame('sucesso', $resultado['tipo']);
        $this->assertSame('GRUPO_REATIVADO', $resultado['codigo']);

        $inativosApos = $this->service->listarGrupos(0, 10, '', 'inativos');
        $this->assertCount(0, $inativosApos['grupos']);
        $this->assertSame([], setting('AuthGroups.gruposInativos'));
        $this->seeInDatabase('grupos', ['identificador' => 'beta', 'ativo' => true]);

        $ativosApos = $this->service->listarGrupos(0, 10, '', 'ativos');
        $this->assertCount(2, $ativosApos['grupos']);

        $this->seeInDatabase('eventos_auditoria', [
            'modulo'        => 'permissoes',
            'acao'          => 'reativar_grupo',
            'entidade_tipo' => 'grupo',
            'entidade_id'   => 'beta',
            'resultado'     => 'concluida',
        ]);
    }

    public function testReativarGrupoReverteAlteracaoQuandoAuditoriaFalha(): void
    {
        service('settings')->set('AuthGroups.groups', [
            'alfa' => ['title' => 'Grupo Alfa', 'description' => 'Primeiro'],
            'beta' => ['title' => 'Grupo Beta', 'description' => 'Segundo'],
        ]);
        service('settings')->set('AuthGroups.gruposInativos', ['beta']);
        model(GrupoModel::class)->insert(['identificador' => 'beta', 'ativo' => false]);

        $ator = auth()->getProvider()->findById($this->usuarioId);
        $this->assertNotNull($ator);
        $ator->activate();
        $ator->removeGroup('superadmin');
        $ator->addPermission('grupos.reativar');

        $auditoriaComFalha = $this->createMock(\App\Services\AuditoriaService::class);
        $auditoriaComFalha->expects($this->once())
            ->method('registrar')
            ->willThrowException(new \RuntimeException('Falha simulada na auditoria.'));

        $servicoComFalha = new PermissaoService(auditoria: $auditoriaComFalha);
        $resultado       = $servicoComFalha->reativarGrupo('beta', $this->usuarioId);

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('inesperado', $resultado['tipo']);
        $this->assertSame('GRUPO_REATIVACAO_INDISPONIVEL', $resultado['codigo']);

        $this->seeInDatabase('settings', [
            'class' => AuthGroups::class,
            'key'   => 'gruposInativos',
            'value' => serialize(['beta']),
        ]);
        $this->seeInDatabase('grupos', ['identificador' => 'beta', 'ativo' => false]);
        $this->dontSeeInDatabase('eventos_auditoria', [
            'modulo'      => 'permissoes',
            'acao'        => 'reativar_grupo',
            'entidade_id' => 'beta',
            'resultado'   => 'concluida',
        ]);
    }

    public function testReativarGrupoReverteAlteracaoQuandoGravacaoFalha(): void
    {
        service('settings')->set('AuthGroups.gruposInativos', ['beta']);
        model(GrupoModel::class)->insert(['identificador' => 'beta', 'ativo' => false]);

        $grupos = $this->getMockBuilder(GrupoModel::class)
            ->setConstructorArgs([$this->db])
            ->onlyMethods(['reativarPorIdentificador'])
            ->getMock();
        $grupos->expects($this->once())
            ->method('reativarPorIdentificador')
            ->with('beta')
            ->willReturn(false);

        $servico = new PermissaoService(grupoModel: $grupos);
        $resultado = $servico->reativarGrupo('beta', $this->usuarioId);

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('inesperado', $resultado['tipo']);
        $this->assertSame('GRUPO_REATIVACAO_INDISPONIVEL', $resultado['codigo']);

        $this->seeInDatabase('settings', [
            'class' => AuthGroups::class,
            'key'   => 'gruposInativos',
            'value' => serialize(['beta']),
        ]);
        $this->seeInDatabase('grupos', ['identificador' => 'beta', 'ativo' => false]);
        $this->dontSeeInDatabase('eventos_auditoria', [
            'modulo'      => 'permissoes',
            'acao'        => 'reativar_grupo',
            'entidade_id' => 'beta',
            'resultado'   => 'concluida',
        ]);
    }

    public function testReativarGrupoFalhaSemPermissaoOuParaGrupoJaAtivo(): void
    {
        service('settings')->set('AuthGroups.groups', [
            'alfa' => ['title' => 'Grupo Alfa', 'description' => 'Primeiro'],
        ]);
        service('settings')->set('AuthGroups.gruposInativos', []);

        $semPermissao = $this->service->reativarGrupo('alfa', 0);
        $this->assertFalse($semPermissao['sucesso']);
        $this->assertSame('permissao', $semPermissao['tipo']);
        $this->assertSame('GRUPO_REATIVACAO_NAO_AUTORIZADA', $semPermissao['codigo']);

        $ator = auth()->getProvider()->findById($this->usuarioId);
        $this->assertNotNull($ator);
        $ator->activate();
        $ator->removeGroup('superadmin');
        $ator->addPermission('acessos.administrar');

        $semPermissaoEspecifica = $this->service->reativarGrupo('alfa', $this->usuarioId);
        $this->assertFalse($semPermissaoEspecifica['sucesso']);
        $this->assertSame('GRUPO_REATIVACAO_NAO_AUTORIZADA', $semPermissaoEspecifica['codigo']);

        $ator->addPermission('grupos.reativar');

        $jaAtivo = $this->service->reativarGrupo('alfa', $this->usuarioId);
        $this->assertFalse($jaAtivo['sucesso']);
        $this->assertSame('regra_negocio', $jaAtivo['tipo']);
        $this->assertSame('GRUPO_JA_ATIVO', $jaAtivo['codigo']);

        $inexistente = $this->service->reativarGrupo('nao-existe', $this->usuarioId);
        $this->assertFalse($inexistente['sucesso']);
        $this->assertSame('nao_encontrado', $inexistente['tipo']);
        $this->assertSame('GRUPO_NAO_ENCONTRADO', $inexistente['codigo']);
    }

    public function testListarPermissoesPorCategoriaAgrupaERespeitaPermissoesDoOperador(): void
    {
        $usuarios = model(UserModel::class);
        $usuarios->save(new User(['username' => 'operador.restrito', 'active' => true]));
        /** @var User $operador */
        $operador = $usuarios->findById($usuarios->getInsertID());
        $operador->addPermission('grupos.criar', 'contas.consultar');

        $categorias = $this->service->listarPermissoesPorCategoria($operador);

        $this->assertNotEmpty($categorias);
        $porChave = array_column($categorias, null, 'chave');
        $this->assertArrayHasKey('contas', $porChave);
        $this->assertArrayHasKey('acessos', $porChave);

        $permissoesContas  = array_column($porChave['contas']['permissoes'], null, 'identificador');
        $permissoesAcessos = array_column($porChave['acessos']['permissoes'], null, 'identificador');

        $this->assertTrue($permissoesContas['contas.consultar']['habilitada']);
        $this->assertFalse($permissoesContas['contas.criar']['habilitada']);
        $this->assertFalse($permissoesAcessos['acessos.administrar']['habilitada']);

        $operador->addPermission('grupos.permissoes_contas');
        $catalogo = array_column($this->service->listarPermissoesPorCategoria($operador), null, 'chave');
        $contas = array_column($catalogo['contas']['permissoes'], 'habilitada', 'identificador');
        $grupos = array_column($catalogo['grupos']['permissoes'], 'habilitada', 'identificador');
        $acessos = array_column($catalogo['acessos']['permissoes'], 'habilitada', 'identificador');

        $this->assertTrue($contas['contas.criar']);
        $this->assertFalse($grupos['grupos.permissoes_contas']);
        $this->assertFalse($acessos['acessos.administrar']);

        $operador->removePermission('grupos.criar');
        $catalogo = array_column($this->service->listarPermissoesPorCategoria($operador), null, 'chave');
        $contas = array_column($catalogo['contas']['permissoes'], 'habilitada', 'identificador');
        $this->assertFalse($contas['contas.consultar']);
        $this->assertFalse($contas['contas.criar']);
    }

    public function testEditarGruposLegadosPreservaMetadadosDoBancoEAudita(): void
    {
        $grupos = setting('AuthGroups.groups');
        $identificadores = ['legado_sem_linha', 'legado_sem_nome'];
        foreach ($identificadores as $identificador) {
            $this->assertFalse(config(AuthGroups::class)->identificadorNativo($identificador));
            $grupos[$identificador] = ['title' => 'Grupo ' . $identificador, 'description' => 'Anterior'];
        }
        service('settings')->set('AuthGroups.groups', $grupos);
        model(GrupoModel::class)->insert(['identificador' => 'legado_sem_nome', 'ativo' => true]);

        $modelo = $this->getMockBuilder(GrupoModel::class)
            ->setConstructorArgs([$this->db])
            ->onlyMethods(['atualizarMetadadosCadastrados'])
            ->getMock();
        $modelo->expects($this->never())->method('atualizarMetadadosCadastrados');
        $servico = new PermissaoService(grupoModel: $modelo);

        foreach ($identificadores as $identificador) {
            $resultado = $servico->atualizarGrupo([
                'identificador' => $identificador,
                'nome'          => 'Novo ' . $identificador,
                'descricao'     => 'Atualizada',
            ], $this->usuarioId);

            $this->assertTrue($resultado['sucesso']);
            $grupo = setting('AuthGroups.groups')[$identificador];
            $this->assertSame('Novo ' . $identificador, $grupo['title']);
            $this->assertSame('Atualizada', $grupo['description']);
            $this->seeInDatabase('eventos_auditoria', [
                'acao'        => 'editar_grupo',
                'entidade_id' => $identificador,
                'resultado'   => 'concluida',
            ]);
        }
        $this->dontSeeInDatabase('grupos', ['identificador' => 'legado_sem_linha']);
        $this->seeInDatabase('grupos', ['identificador' => 'legado_sem_nome', 'nome' => null]);
    }

    public function testAtualizarGrupoEditaDadosPermissoesPreservandoIdentificadorEVinculos(): void
    {
        $totalGruposAntes = $this->service->listarGrupos(0, 1)['total'];
        $resultado = $this->service->atualizarGrupo([
            'identificador' => 'developer',
            'nome'          => 'Desenvolvedor Pleno',
            'descricao'     => 'Equipe técnica com leitura de contas.',
            'permissoes'    => ['contas.consultar', 'contas.consultar'],
        ], $this->usuarioId);

        $this->assertTrue($resultado['sucesso']);
        $this->assertSame('GRUPO_ATUALIZADO', $resultado['codigo']);

        $atualizado = $this->service->buscarGrupoPorIdentificador('developer');
        $this->assertSame($totalGruposAntes, $this->service->listarGrupos(0, 1)['total']);
        $this->assertNotNull($atualizado);
        $this->assertSame('Desenvolvedor Pleno', $atualizado['nome']);
        $this->assertSame('Equipe técnica com leitura de contas.', $atualizado['descricao']);
        $this->assertSame(['contas.consultar'], $atualizado['permissoes']);

        $this->seeInDatabase('eventos_auditoria', [
            'modulo'        => 'permissoes',
            'acao'          => 'editar_grupo',
            'entidade_tipo' => 'grupo',
            'entidade_id'   => 'developer',
            'resultado'     => 'concluida',
        ]);
    }

    public function testAtualizarGrupoPreservaPermissoesForaDoEscopoERecusaEscalonamento(): void
    {
        $usuarios = model(UserModel::class);
        $operadorLimitado = new User(['username' => 'operador.limitado', 'active' => true]);
        $usuarios->save($operadorLimitado);
        $operadorLimitado = $usuarios->findById((int) $usuarios->getInsertID());
        $this->assertInstanceOf(User::class, $operadorLimitado);
        $operadorLimitado->addPermission('grupos.editar', 'contas.consultar');

        // Grupo 'admin' já possui contas.consultar, contas.criar e contas.editar.
        // O operador envia apenas contas.consultar: criar e editar devem ser preservadas.
        $sucesso = $this->service->atualizarGrupo([
            'identificador' => 'admin',
            'permissoes'    => ['contas.consultar'],
        ], (int) $operadorLimitado->id);

        $this->assertTrue($sucesso['sucesso']);

        $matriz = setting('AuthGroups.matrix');
        $this->assertContains('contas.criar', $matriz['admin']);
        $this->assertContains('contas.editar', $matriz['admin']);
        $this->assertContains('contas.consultar', $matriz['admin']);

        // Tentar conceder contas.desativar (que o operador não tem e o grupo não tinha) deve falhar.
        $recusa = $this->service->atualizarGrupo([
            'identificador'          => 'admin',
            'permissoes'    => ['contas.consultar', 'contas.desativar'],
        ], (int) $operadorLimitado->id);

        $this->assertFalse($recusa['sucesso']);
        $this->assertSame('GRUPO_DADOS_INVALIDOS', $recusa['codigo']);
        $this->assertArrayHasKey('permissoes', $recusa['erros']);
    }

    public function testAtualizarGrupoValidaNomeDuplicadoProtegidoEInexistente(): void
    {
        $duplicado = $this->service->atualizarGrupo([
            'identificador' => 'developer',
            'nome'          => 'administrador',
        ], $this->usuarioId);
        $this->assertFalse($duplicado['sucesso']);
        $this->assertArrayHasKey('nome', $duplicado['erros']);

        $protegido = $this->service->atualizarGrupo([
            'identificador' => 'user',
            'nome'          => 'Outro Nome',
        ], $this->usuarioId);
        $this->assertFalse($protegido['sucesso']);
        $this->assertArrayHasKey('nome', $protegido['erros']);

        $inexistente = $this->service->atualizarGrupo([
            'identificador' => 'nao-existe',
            'nome'          => 'Qualquer',
        ], $this->usuarioId);
        $this->assertFalse($inexistente['sucesso']);
        $this->assertSame('nao_encontrado', $inexistente['tipo']);
    }

    public function testAtualizarGrupoRecusaAlteracaoDePermissoesDoSuperadmin(): void
    {
        $grupoAntes = $this->service->buscarGrupoPorIdentificador('superadmin');
        $this->assertNotNull($grupoAntes);

        $resultado = $this->service->atualizarGrupo([
            'identificador' => 'superadmin',
            'permissoes'    => ['contas.consultar'],
        ], $this->usuarioId);

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('validacao', $resultado['tipo']);
        $this->assertSame('GRUPO_DADOS_INVALIDOS', $resultado['codigo']);
        $this->assertSame(
            'As permissões do grupo superadmin não podem ser alteradas.',
            $resultado['erros']['permissoes'] ?? null
        );

        $grupoDepois = $this->service->buscarGrupoPorIdentificador('superadmin');
        $this->assertNotNull($grupoDepois);
        $this->assertSame($grupoAntes['permissoes'], $grupoDepois['permissoes']);
    }
}
