<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\IdentificadorGrupoInvalidoException;
use App\Models\EventoAuditoriaModel;
use App\Models\GrupoUsuarioModel;
use App\Models\PermissaoModel;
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
                ->whereIn('acao', [
                    'listar_grupos',
                    'consultar_grupo',
                    'desativar_grupo',
                    'reativar_grupo',
                    'editar_grupo',
                    'registrar_permissao_nativa',
                ])
                ->delete();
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

    public function testSincronizarCatalogoAuditaSomentePermissoesNativasAusentes(): void
    {
        $this->service->sincronizarCatalogo();
        $this->seeNumRecords(0, 'eventos_auditoria', ['acao' => 'registrar_permissao_nativa']);

        $authGroups = config(AuthGroups::class);
        $authGroups->permissions['auditoria.teste_nativa'] = 'Permissão usada no teste do catálogo';

        try {
            $catalogo = $this->service->sincronizarCatalogo();
        } finally {
            unset($authGroups->permissions['auditoria.teste_nativa']);
        }

        $this->assertArrayHasKey('auditoria.teste_nativa', $catalogo);
        $this->seeNumRecords(1, 'eventos_auditoria', ['acao' => 'registrar_permissao_nativa']);
        $this->seeInDatabase('eventos_auditoria', [
            'modulo'        => 'permissoes',
            'entidade_tipo' => 'permissao',
            'entidade_id'   => 'auditoria.teste_nativa',
            'resultado'     => 'concluida',
        ]);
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

    public function testConsultaIndividualRetornaDadosPersistidosSemEventoDeAuditoria(): void
    {
        setting('AuthGroups.gruposInativos', ['admin']);

        $grupo = $this->service->buscarGrupoPorIdentificador('admin');
        $listagem = $this->service->listarGrupos(0, 10, '', 'inativos');
        $grupoListagem = array_column($listagem['grupos'], null, 'identificador')['admin'];

        $this->assertNotNull($grupo);
        $this->assertSame([
            ...$grupoListagem,
            'permissoes'            => [
                'contas.*',
                'acessos.*',
                'grupos.*',
                'permissoes.*',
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
        // Leituras não são auditadas (docs/auditoria.md).
        $this->seeNumRecords(0, 'eventos_auditoria', ['acao' => 'consultar_grupo']);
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

    public function testConsultaNaoDependeDaAuditoria(): void
    {
        $auditoria = new class extends AuditoriaService {
            public function registrar(array $evento): void
            {
                throw new RuntimeException('Falha simulada de auditoria.');
            }
        };
        $service = new PermissaoService($this->model, auditoria: $auditoria);

        $resultado = $service->listarGrupos();

        $this->assertNotSame([], $resultado['grupos']);
        $this->seeNumRecords(0, 'eventos_auditoria', []);
    }

    public function testFalhaNaConsultaPropagaExcecaoSemEvento(): void
    {
        $grupoUsuarioModel = new class extends GrupoUsuarioModel {
            public function contarUsuariosPorGrupo(): array
            {
                throw new RuntimeException('Falha simulada na consulta.');
            }
        };
        $service = new PermissaoService($this->model, $grupoUsuarioModel);

        try {
            $service->listarGrupos();
            $this->fail('A falha de consulta deveria ser propagada.');
        } catch (RuntimeException $erro) {
            $this->assertSame('Falha simulada na consulta.', $erro->getMessage());
        }

        $this->seeNumRecords(0, 'eventos_auditoria', []);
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
        $this->seeNumRecords(0, 'eventos_auditoria', ['acao' => 'consultar_grupo']);
    }

    public function testListarGruposFiltraAtivosEInativosEReativaGrupoComSucesso(): void
    {
        $this->assertFalse($this->db->tableExists('grupos'));
        service('settings')->set('AuthGroups.groups', [
            'alfa' => ['title' => 'Grupo Alfa', 'description' => 'Primeiro'],
            'beta' => ['title' => 'Grupo Beta', 'description' => 'Segundo'],
        ]);
        service('settings')->set('AuthGroups.gruposInativos', ['beta']);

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
        $tabela = $this->db->escapeIdentifiers($this->db->prefixTable('settings'));
        $this->db->query(
            "CREATE TRIGGER falha_grupos_inativos BEFORE UPDATE ON $tabela "
            . "WHEN NEW.key = 'gruposInativos' BEGIN SELECT RAISE(ABORT, 'falha'); END"
        );

        try {
            $resultado = $this->service->reativarGrupo('beta', $this->usuarioId);
        } finally {
            $this->db->query('DROP TRIGGER falha_grupos_inativos');
        }

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('inesperado', $resultado['tipo']);
        $this->assertSame('GRUPO_REATIVACAO_INDISPONIVEL', $resultado['codigo']);

        $this->seeInDatabase('settings', [
            'class' => AuthGroups::class,
            'key'   => 'gruposInativos',
            'value' => serialize(['beta']),
        ]);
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

    public function testDesativarGrupoAtualizaAListaVaziaNaPrimeiraDesativacao(): void
    {
        $this->configurarGruposAlfaEBeta();
        $this->prepararAtorComPermissao('grupos.desativar', 'grupos.consultar');
        $this->assertInativosGravados([]);

        $resultado = $this->service->desativarGrupo('beta', $this->usuarioId);

        $this->assertTrue($resultado['sucesso'], $resultado['mensagem']);
        $this->assertSame('sucesso', $resultado['tipo']);
        $this->assertSame('GRUPO_DESATIVADO', $resultado['codigo']);
        $this->assertInativosGravados(['beta']);
        $this->assertSame(['beta'], setting('AuthGroups.gruposInativos'));

        $ativos = $this->service->listarGrupos(0, 10, '', 'ativos');
        $this->assertSame(['alfa'], array_column($ativos['grupos'], 'identificador'));

        $this->seeInDatabase('eventos_auditoria', [
            'modulo'        => 'permissoes',
            'acao'          => 'desativar_grupo',
            'entidade_tipo' => 'grupo',
            'entidade_id'   => 'beta',
            'resultado'     => 'concluida',
        ]);
    }

    public function testDesativarGrupoPreservaOutrosGruposInativos(): void
    {
        $this->configurarGruposAlfaEBeta(['alfa']);
        $this->prepararAtorComPermissao('grupos.desativar');

        $resultado = $this->service->desativarGrupo('beta', $this->usuarioId);

        $this->assertTrue($resultado['sucesso'], $resultado['mensagem']);
        $this->assertInativosGravados(['alfa', 'beta']);
    }

    public function testReativarGrupoPreservaOutrosGruposInativos(): void
    {
        $this->configurarGruposAlfaEBeta(['alfa', 'beta']);
        $this->prepararAtorComPermissao('grupos.reativar');

        $resultado = $this->service->reativarGrupo('alfa', $this->usuarioId);

        $this->assertTrue($resultado['sucesso'], $resultado['mensagem']);
        $this->assertInativosGravados(['beta']);
    }

    public function testDesativarGrupoRecusaGrupoInexistenteOuJaInativo(): void
    {
        $this->configurarGruposAlfaEBeta(['beta']);
        $this->prepararAtorComPermissao('grupos.desativar');

        $inexistente = $this->service->desativarGrupo('nao-existe', $this->usuarioId);
        $this->assertFalse($inexistente['sucesso']);
        $this->assertSame('nao_encontrado', $inexistente['tipo']);
        $this->assertSame('GRUPO_NAO_ENCONTRADO', $inexistente['codigo']);

        $jaInativo = $this->service->desativarGrupo('beta', $this->usuarioId);
        $this->assertFalse($jaInativo['sucesso']);
        $this->assertSame('regra_negocio', $jaInativo['tipo']);
        $this->assertSame('GRUPO_JA_INATIVO', $jaInativo['codigo']);

        $this->assertInativosGravados(['beta']);
        $this->dontSeeInDatabase('eventos_auditoria', ['acao' => 'desativar_grupo']);
    }

    /** @return array<string, array{string, string, string, list<string>}> */
    public static function operacoesDeSituacaoDoGrupo(): array
    {
        return [
            'desativação' => ['desativar', 'reativar', 'DESATIVACAO', []],
            'reativação'  => ['reativar', 'desativar', 'REATIVACAO', ['beta']],
        ];
    }

    /** @param list<string> $inativos */
    #[DataProvider('operacoesDeSituacaoDoGrupo')]
    public function testAlterarSituacaoDoGrupoRecusaIdentificadorVazio(
        string $operacao,
        string $outraOperacao,
        string $sufixoCodigo,
        array $inativos
    ): void {
        $this->configurarGruposAlfaEBeta($inativos);
        $this->prepararAtorComPermissao('grupos.' . $operacao);

        $resultado = $this->executarOperacao($operacao, '   ', $this->usuarioId);

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('validacao', $resultado['tipo']);
        $this->assertSame('GRUPO_IDENTIFICADOR_INVALIDO', $resultado['codigo']);
    }

    /** @param list<string> $inativos */
    #[DataProvider('operacoesDeSituacaoDoGrupo')]
    public function testAlterarSituacaoDoGrupoRecusaAtorNaoAutorizado(
        string $operacao,
        string $outraOperacao,
        string $sufixoCodigo,
        array $inativos
    ): void {
        $this->configurarGruposAlfaEBeta($inativos);
        $codigo = 'GRUPO_' . $sufixoCodigo . '_NAO_AUTORIZADA';

        $ator = $this->prepararAtorComPermissao('grupos.' . $outraOperacao);
        $this->assertOperacaoNaoAutorizada($operacao, 0, $codigo);
        $this->assertOperacaoNaoAutorizada($operacao, $this->usuarioId, $codigo);

        $ator->addPermission('grupos.' . $operacao);
        $ator->deactivate();
        $this->assertOperacaoNaoAutorizada($operacao, $this->usuarioId, $codigo);

        $ator->activate();
        $ator->ban('Bloqueio de teste.');
        $this->assertOperacaoNaoAutorizada($operacao, $this->usuarioId, $codigo);

        $this->assertInativosGravados($inativos);
        $this->dontSeeInDatabase('eventos_auditoria', ['acao' => $operacao . '_grupo']);

        // Recarrega o ator: a instância anterior não percebe que o status mudou.
        $atorBanido = auth()->getProvider()->findById($this->usuarioId);
        $this->assertInstanceOf(User::class, $atorBanido);
        $this->assertTrue($atorBanido->isBanned());
        $atorBanido->unBan();
        $autorizado = $this->executarOperacao($operacao, 'beta', $this->usuarioId);
        $this->assertTrue($autorizado['sucesso'], $autorizado['mensagem']);
    }

    /** @param list<string> $inativos */
    #[DataProvider('operacoesDeSituacaoDoGrupo')]
    public function testAlterarSituacaoDoGrupoNaoSobrescreveAlteracaoConcorrente(
        string $operacao,
        string $outraOperacao,
        string $sufixoCodigo,
        array $inativos
    ): void {
        $this->configurarGruposAlfaEBeta($inativos);
        $this->prepararAtorComPermissao('grupos.' . $operacao);
        $this->assertSame($inativos, setting('AuthGroups.gruposInativos'));

        // Altera o banco sem passar pelo Settings, que mantém em memória o valor já lido.
        $concorrente = ['alfa', ...$inativos];
        $this->db->table('settings')
            ->where('class', AuthGroups::class)
            ->where('key', 'gruposInativos')
            ->update(['value' => serialize($concorrente)]);

        $resultado = $this->executarOperacao($operacao, 'beta', $this->usuarioId);

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('inesperado', $resultado['tipo']);
        $this->assertSame('GRUPO_' . $sufixoCodigo . '_INDISPONIVEL', $resultado['codigo']);
        $this->assertInativosGravados($concorrente);
        $this->dontSeeInDatabase('eventos_auditoria', ['acao' => $operacao . '_grupo']);
    }

    /** @return array<string, array{string, string}> */
    public static function operacoesEmGruposProtegidos(): array
    {
        return [
            'desativar superadmin' => ['desativar', 'superadmin'],
            'desativar user'       => ['desativar', 'user'],
            'reativar superadmin'  => ['reativar', 'superadmin'],
            'reativar user'        => ['reativar', 'user'],
        ];
    }

    #[DataProvider('operacoesEmGruposProtegidos')]
    public function testAlterarSituacaoRecusaGrupoProtegido(string $operacao, string $grupo): void
    {
        $inativos = $operacao === 'reativar' ? [$grupo] : [];
        service('settings')->set('AuthGroups.gruposInativos', $inativos);
        $this->prepararAtorComPermissao('grupos.' . $operacao);

        $resultado = $this->executarOperacao($operacao, $grupo, $this->usuarioId);

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('regra_negocio', $resultado['tipo']);
        $this->assertSame('GRUPO_PROTEGIDO', $resultado['codigo']);
        $this->assertInativosGravados($inativos);
        $this->dontSeeInDatabase('eventos_auditoria', ['acao' => $operacao . '_grupo']);
    }

    public function testGrupoProtegidoContinuaAtivoMesmoNaListaDeInativos(): void
    {
        service('settings')->set('AuthGroups.gruposInativos', ['superadmin', 'user']);

        $inativos = $this->service->listarGrupos(0, 100, '', 'inativos');
        $this->assertSame([], $inativos['grupos']);

        $ativos = array_column($this->service->listarGrupos(0, 100, '', 'ativos')['grupos'], 'identificador');
        $this->assertContains('superadmin', $ativos);
        $this->assertContains('user', $ativos);
    }

    public function testDesativarGrupoReverteAlteracaoQuandoAuditoriaFalha(): void
    {
        $this->configurarGruposAlfaEBeta([]);
        $this->prepararAtorComPermissao('grupos.desativar');

        $auditoriaComFalha = $this->createMock(AuditoriaService::class);
        $auditoriaComFalha->expects($this->once())
            ->method('registrar')
            ->willThrowException(new RuntimeException('Falha simulada na auditoria.'));

        $servicoComFalha = new PermissaoService(auditoria: $auditoriaComFalha);
        $resultado       = $servicoComFalha->desativarGrupo('beta', $this->usuarioId);

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('inesperado', $resultado['tipo']);
        $this->assertSame('GRUPO_DESATIVACAO_INDISPONIVEL', $resultado['codigo']);
        $this->assertStringNotContainsString('Falha simulada', $resultado['mensagem']);
        $this->assertInativosGravados([]);
    }

    /** @param list<string>|null $inativos */
    private function configurarGruposAlfaEBeta(?array $inativos = null): void
    {
        service('settings')->set('AuthGroups.groups', [
            'alfa' => ['title' => 'Grupo Alfa', 'description' => 'Primeiro'],
            'beta' => ['title' => 'Grupo Beta', 'description' => 'Segundo'],
        ]);

        if ($inativos !== null) {
            service('settings')->set('AuthGroups.gruposInativos', $inativos);
        }
    }

    private function prepararAtorComPermissao(string ...$permissoes): User
    {
        $ator = auth()->getProvider()->findById($this->usuarioId);
        $this->assertInstanceOf(User::class, $ator);
        $ator->removeGroup('superadmin');
        $ator->addPermission(...$permissoes);

        return $ator;
    }

    /** @return array{sucesso: bool, tipo: string, codigo: string, mensagem: string} */
    private function executarOperacao(
        string $operacao,
        string $identificador,
        int $atorId
    ): array {
        return $operacao === 'desativar'
            ? $this->service->desativarGrupo($identificador, $atorId)
            : $this->service->reativarGrupo($identificador, $atorId);
    }

    private function assertOperacaoNaoAutorizada(string $operacao, int $atorId, string $codigo): void
    {
        $resultado = $this->executarOperacao($operacao, 'beta', $atorId);

        $this->assertFalse($resultado['sucesso']);
        $this->assertSame('permissao', $resultado['tipo']);
        $this->assertSame($codigo, $resultado['codigo']);
    }

    /** @param list<string> $esperados */
    private function assertInativosGravados(array $esperados): void
    {
        $this->seeInDatabase('settings', [
            'class' => AuthGroups::class,
            'key'   => 'gruposInativos',
            'value' => serialize($esperados),
        ]);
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

    public function testEditarGrupoConfiguradoSemTabelaLegadaGravaEmSettingsEAudita(): void
    {
        $this->assertFalse($this->db->tableExists('grupos'));
        $identificador = 'coordenacao';
        $grupos = setting('AuthGroups.groups');
        $grupos[$identificador] = ['title' => 'Coordenação', 'description' => 'Anterior'];
        service('settings')->set('AuthGroups.groups', $grupos);

        $resultado = $this->service->atualizarGrupo([
            'identificador' => $identificador,
            'nome'          => 'Coordenação de curso',
            'descricao'     => 'Atualizada',
        ], $this->usuarioId);

        $this->assertTrue($resultado['sucesso']);
        $grupo = setting('AuthGroups.groups')[$identificador];
        $this->assertSame('Coordenação de curso', $grupo['title']);
        $this->assertSame('Atualizada', $grupo['description']);
        $this->seeInDatabase('eventos_auditoria', [
            'acao'        => 'editar_grupo',
            'entidade_id' => $identificador,
            'resultado'   => 'concluida',
        ]);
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

    public function testAtualizarGrupoDescreveAntesEDepoisENaoAuditaSemMudanca(): void
    {
        $this->service->atualizarGrupo([
            'identificador' => 'developer',
            'nome'          => 'Desenvolvimento',
            'permissoes'    => ['contas.consultar'],
        ], $this->usuarioId);

        $this->seeInDatabase('eventos_auditoria', [
            'acao'        => 'editar_grupo',
            'entidade_id' => 'developer',
            'descricao'   => 'Grupo Desenvolvimento (developer) atualizado: nome de "Desenvolvedor" para '
                . '"Desenvolvimento"; permissões de [] para [contas.consultar].',
        ]);

        $semMudanca = $this->service->atualizarGrupo([
            'identificador' => 'developer',
            'nome'          => 'Desenvolvimento',
            'permissoes'    => ['contas.consultar'],
        ], $this->usuarioId);

        $this->assertTrue($semMudanca['sucesso']);
        $this->seeNumRecords(1, 'eventos_auditoria', ['acao' => 'editar_grupo']);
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
        $this->assertContains('contas.*', $matriz['admin']);
        $this->assertContains('acessos.*', $matriz['admin']);
        $this->assertContains('contas.consultar', $matriz['admin']);

        // Tentar conceder gerenciar.admin (que o operador não tem e o grupo não tinha) deve falhar.
        $recusa = $this->service->atualizarGrupo([
            'identificador' => 'admin',
            'permissoes'    => ['contas.consultar', 'gerenciar.admin'],
        ], $operadorLimitado->id);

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
