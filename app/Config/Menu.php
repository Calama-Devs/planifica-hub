<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

class Menu extends BaseConfig
{
    /**
        * Catálogo centralizado dos itens do menu principal
        *
        * Campos de cada item:
        *categoria: (opcional) Título da seção exibido antes do item
        * titulo: Texto exibido no menu
        * rota: Nome da rota 'as' declarada em app/Config/Routes.php ou caminho relativo
        * padraoAtivo: Padrão (ou lista de padrões) avaliado por url_is() para destacar a página ativa
        * icone: Classes CSS Ícone
        * permissao: null para qualquer usuário logado, ou string/lista de permissões do Shield
        */
    public array $itens = [

        [
            'categoria'     => 'Menu',
            'titulo'        => 'Dashboard',
            'rota'          => 'dashboard',
            'padraoAtivo'   => '/',
            'icone'         => 'mdi mdi-home text-primary',
            'permissao'     => null,
        ],

        [
            'categoria'     => 'Administração',
            'titulo'        => 'Permissões',
            'rota'          => 'permissoes.index',
            'padraoAtivo'   => ['admin/permissoes', 'admin/permissoes/*'],
            'icone'         => 'mdi mdi-shield-key-outline text-warning',
            'permissao'     => 'grupos.consultar',
        ],

        [
            'categoria'     => 'Administração',
            'titulo'        => 'Permissões dos usuários',
            'rota'          => 'permissoes-v2.index',
            'padraoAtivo'   => 'admin/permissoes-v2*',
            'icone'         => 'mdi mdi-account-group text-warning',
            'permissao'     => 'grupos.consultar',
        ],

        [
            'categoria'     => 'Administração',
            'titulo'        => 'Acessos',
            'rota'          => 'acessos.index',
            'padraoAtivo'   => 'admin/acessos*',
            'icone'         => 'mdi mdi-account-key text-warning',
            'permissao'     => ['contas.consultar', 'contas.criar'],
        ],

        [
            'categoria'     => 'Administração',
            'titulo'        => 'Auditoria',
            'rota'          => 'auditoria.index',
            'padraoAtivo'   => 'admin/auditoria*',
            'icone'         => 'mdi mdi-history text-white',
            'permissao'     => 'acessos.administrar',
        ],
    ];
}
