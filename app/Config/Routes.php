<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */
$routes->group('', ['filter' => ['conta-ativa', 'session']], static function (RouteCollection $routes): void {
    $routes->get('/', 'Home::index', ['as' => 'dashboard']);

    // Alteração de senha pelo perfil autenticado.
    $routes->post('perfil/alterar-senha', 'RedefinirSenhaController::atualizarPeloPerfil', ['as' => 'atualizar-senha-perfil']);

    $routes->get('perfil', 'PerfilController::index', ['as' => 'perfil']);
    $routes->post('perfil', 'PerfilController::atualizar', ['as' => 'perfil.atualizar']);

    $routes->post('admin/contas/(:segment)/desativar', 'EstadoContaController::desativar/$1', [
        'as' => 'contas.desativar',
        'filter' => 'permission:contas.desativar',
    ]);
    $routes->post('admin/contas/(:segment)/reativar', 'EstadoContaController::reativar/$1', [
        'as' => 'contas.reativar',
        'filter' => 'permission:contas.reativar',
    ]);

    $routes->group('admin/permissoes-v2', static function (RouteCollection $routes): void {
        // Consultas (GET)
        $routes->get('grupos', 'PermissionController::listarGrupos', [
            'filter' => [
                'permissao-json:grupos.consultar',
                'permissao-json:contas.consultar',
                'permissao-json:permissoes.consultar',
            ]
        ]);
        $routes->get('permissoes', 'PermissionController::listarPermissoes', [
            'filter' => 'permissao-json:permissoes.consultar',
        ]);
        $routes->get('usuarios', 'PermissionController::listarUsuarios', [
            'filter' => [
                'permissao-json:grupos.consultar',
                'permissao-json:permissoes.consultar',
                'permissao-json:contas.consultar',
            ],
        ]);
        $routes->get('poderes', 'PermissionController::listarPoderesDoOperador', [
            'filter' => [
                'permissao-json:grupos.consultar',
                'permissao-json:permissoes.consultar',
            ],
        ]);
        // Alterações (POST)
        $routes->post('usuarios/(:num)/grupos', 'PermissionController::atualizarGruposDoUsuario/$1', [
            'filter' => [
                'permissao-json:grupos.consultar',
                'permissao-json:grupos.atribuir',
                'permissao-json:contas.consultar',
            ]
        ]);
        $routes->post('usuarios/(:num)/permissoes', 'PermissionController::atualizarPermissoesDoUsuario/$1', [
            'filter' => [
                'permissao-json:permissoes.consultar',
                'permissao-json:permissoes.atribuir',
                'permissao-json:contas.consultar',
            ]
        ]);
        $routes->post('usuarios/(:num)/grupos-permissoes', 'PermissionController::atualizarPermissoesEGruposDoUsuario/$1', [
            'filter' => [
                'permissao-json:grupos.consultar',
                'permissao-json:grupos.atribuir',
                'permissao-json:permissoes.consultar',
                'permissao-json:permissoes.atribuir',
                'permissao-json:contas.consultar',
            ]
        ]);
    });

    // A tela consome a listagem JSON; o AuditoriaService repete a autorização.
    $routes->group('admin/auditoria', static function (RouteCollection $routes): void {
        $routes->get('/', 'AuditoriaController::index', [
            'as'     => 'auditoria.index',
            'filter' => 'permission:acessos.administrar',
        ]);
        $routes->get('listar', 'AuditoriaController::listar', [
            'as'     => 'auditoria.listar',
            'filter' => 'permissao-json:acessos.administrar',
        ]);
    });

    $routes->group('admin/permissoes', static function (RouteCollection $routes): void {
        $routes->get('/', 'PermissaoController::index', [
            'as'     => 'permissoes.index',
            'filter' => 'permission:grupos.consultar',
        ]);
        $routes->get('listar', 'PermissaoController::listarGrupos', [
            'as'     => 'permissoes.grupos.listar',
            'filter' => 'permissao-grupos-json:listar_grupos',
        ]);
        $routes->get('grupos/(:segment)/editar', 'PermissaoController::editarGrupo/$1', [
            'as'     => 'permissoes.grupos.editar',
            'filter' => 'permission:grupos.editar',
        ]);
        $routes->get('grupos/(:segment)', 'PermissaoController::consultarGrupo/$1', [
            'as'     => 'permissoes.grupos.consultar',
            'filter' => 'permissao-grupos-json:consultar_grupo',
        ]);
        $routes->post('grupos/(:segment)/desativar', 'PermissaoController::desativarGrupo/$1', [
            'as'     => 'permissoes.grupos.desativar',
            'filter' => 'permission:grupos.desativar',
        ]);
        $routes->post('grupos/(:segment)/reativar', 'PermissaoController::reativarGrupo/$1', [
            'as'     => 'permissoes.grupos.reativar',
            'filter' => 'permission:grupos.reativar',
        ]);
        $routes->post('grupos/(:segment)', 'PermissaoController::atualizarGrupo/$1', [
            'as'     => 'permissoes.grupos.atualizar',
            'filter' => 'permissao-json:grupos.editar',
        ]);
    });

    $routes->group('admin/acessos', static function (RouteCollection $routes): void {
        $routes->get('/', 'AcessoController::index', [
            'as'     => 'acessos.index',
            'filter' => 'permission:contas.consultar,contas.criar',
        ]);
        $routes->get('listar', 'AcessoController::listar', [
            'as'     => 'acessos.listar',
            'filter' => 'permission:contas.consultar',
        ]);
        $routes->post('(:num)/solicitar-redefinicao-senha', 'RedefinirSenhaController::solicitarPeloAdmin/$1', [
            'as'        => 'acessos.solicitar_redefinicao_senha',
            'filter'    => 'permissao-json:contas.redefinir_senha',
        ]);
    });

    $routes->post('admin/convites', 'ConviteController::emitir', ['as' => 'convites.emitir', 'filter' => 'permission:contas.criar']);
    $routes->get('admin/convites/listar', 'ConviteController::listar', ['as' => 'convites.listar', 'filter' => 'permission:contas.criar,acessos.administrar']);
    $routes->post('admin/convites/(:num)/reenviar', 'ConviteController::reenviar/$1', ['as' => 'convites.reenviar', 'filter' => 'permission:contas.criar']);
    // A área de acessos consome estes endpoints JSON; Controller e Service repetem a autorização.
    $routes->get('admin/contas/(:num)', 'ContaController::consultar/$1', [
        'as' => 'contas.consultar',
        'filter' => 'permissao-json:contas.editar',
    ]);
    $routes->post('admin/contas/(:num)', 'ContaController::atualizar/$1', [
        'as' => 'contas.atualizar',
        'filter' => 'permissao-json:contas.editar',
    ]);
});

// Confirmação pública por link enviada ao novo endereço; o GET só mostra o formulário.
$routes->get('confirmar-troca-email', 'ConfirmacaoEmailContaController::formulario', [
    'as' => 'contas.email.confirmar.form',
]);
$routes->post('confirmar-troca-email', 'ConfirmacaoEmailContaController::confirmar', [
    'as' => 'contas.email.confirmar',
]);

service('auth')->routes($routes, ['except' => ['logout', 'magic-link']]);
$routes->get('login/magic-link', '\\CodeIgniter\\Shield\\Controllers\\MagicLinkController::loginView', ['as' => 'magic-link']);
$routes->post('login/magic-link', '\\CodeIgniter\\Shield\\Controllers\\MagicLinkController::loginAction');
$routes->get('login/verify-magic-link', '\\App\\Controllers\\MagicLinkController::verify', [
    'as'     => 'verify-magic-link',
    'filter' => 'auth-rates',
]);
$routes->post('logout', '\CodeIgniter\Shield\Controllers\LoginController::logoutAction', ['as' => 'logout']);

// Recuperação de senha por link temporário.
$routes->get('recuperar-senha', 'RedefinirSenhaController::solicitar', ['as' => 'solicitar-redefinicao']);
$routes->post('recuperar-senha', 'RedefinirSenhaController::enviar', ['as' => 'enviar-redefinicao', 'filter' => 'auth-rates']);
$routes->get('recuperar-senha/enviado', 'RedefinirSenhaController::confirmacao', ['as' => 'confirmacao-redefinicao']);
$routes->get('recuperar-senha/verificar', 'RedefinirSenhaController::verificar', ['as' => 'verificar-redefinicao']);
$routes->get('reset-password', 'RedefinirSenhaController::redefinir');
$routes->post('reset-password', 'RedefinirSenhaController::atualizar');
$routes->post('reset-password/cancelar', 'RedefinirSenhaController::cancelar');

// Finalização de cadastro por convite.
$routes->get('finalizar-cadastro', 'ConviteController::index', ['as' => 'finalizar_cadastro']);
$routes->post('finalizar-cadastro', 'ConviteController::concluir', ['as' => 'finalizar_cadastro.concluir', 'filter' => 'auth-rates']);
$routes->get('convite/finalizar', 'ConviteController::index', ['as' => 'convite.finalizar']);
