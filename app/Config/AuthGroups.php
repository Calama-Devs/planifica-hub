<?php

declare(strict_types=1);

/**
 * This file is part of CodeIgniter Shield.
 *
 * (c) CodeIgniter Foundation <admin@codeigniter.com>
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Config;

use CodeIgniter\Shield\Config\AuthGroups as ShieldAuthGroups;
// uses Legado:
use App\Models\GrupoModel;
use App\Models\GrupoPermissaoModel;
use Throwable;

class AuthGroups extends ShieldAuthGroups
{
    /**
     * --------------------------------------------------------------------
     * Default Group
     * --------------------------------------------------------------------
     * The group that a newly registered user is added to.
     */
    public string $defaultGroup = 'user';

    /**
     * --------------------------------------------------------------------
     * Groups
     * --------------------------------------------------------------------
     * An associative array of the available groups in the system, where the keys
     * are the group names and the values are arrays of the group info.
     *
     * Whatever value you assign as the key will be used to refer to the group
     * when using functions such as:
     *      $user->addGroup('superadmin');
     *
     * @var array<string, array<string, string>>
     *
     * @see https://codeigniter4.github.io/shield/quick_start_guide/using_authorization/#change-available-groups for more info
     */
    public array $groups = [
        'superadmin' => [
            'title'       => 'Superadministrador',
            'description' => 'Acesso total ao sistema. Único que gerencia o grupo Administrador. Criado apenas via seeder.',
        ],
        'admin' => [
            'title'       => 'Administrador',
            'description' => 'Gerencia contas de usuário e vincula grupos e permissões avulsas, exceto o grupo Administrador.',
        ],
        'developer' => [
            'title'       => 'Desenvolvedor',
            'description' => 'Sem permissões administrativas configuradas.',
        ],
        'user' => [
            'title'       => 'Usuário',
            'description' => 'Grupo padrão, sem permissões administrativas.',
        ],
        'beta' => [
            'title'       => 'Usuário beta',
            'description' => 'Sem permissões configuradas no momento.',
        ],
        'refeicoes' => [
            'title'       => 'Refeições',
            'description' => 'Equipe responsável pelas funcionalidades de refeições (RIF).',
        ],
        'horarios' => [
            'title'       => 'Gestão de horários',
            'description' => 'Equipe responsável pela montagem e manutenção dos horários de aula.',
        ],
    ];

    /**
     * Catálogo fixo de permissões do sistema (não é editável pela interface).
     *
     * Identificadores no formato `contexto.acao`, em minúsculas e sem acento.
     * Depois de integrados não devem ser renomeados: os vínculos gravados em
     * `auth_permissions_users` dependem deles.
     *
     * Todo grupo de `$groups` (exceto `superadmin`) precisa de um `gerenciar.<grupo>`.
     */
    public array $permissions = [
        // Contas
        'contas.consultar' => 'Consultar a lista de contas de usuário e seus dados',
        'contas.criar'     => 'Criar contas de usuário',
        'contas.editar'    => 'Editar o nome de outras contas e solicitar troca de e-mail '
            . '(com justificativa e confirmação no novo endereço)',
        'contas.desativar' => 'Desativar contas de usuário',
        'contas.reativar'  => 'Reativar contas de usuário desativadas',
        'contas.redefinir_senha'    => 'Solicitar envio de link para redefinição de senha de outras contas',

        // Permissões Legado:
        'acessos.administrar' => 'Conceder e remover grupos e permissões nas telas antigas de acessos',
        'grupos.criar'        => 'Permissão histórica usada na seleção do catálogo de grupos',
        'grupos.editar'       => 'Editar o nome e a descrição de grupos',                       
        'grupos.desativar'    => 'Desativar grupos ativos',
        'grupos.reativar'     => 'Reativar grupos inativos',
        'grupos.permissoes_contas'  => 'Habilitar a seleção de permissões de contas no catálogo de grupos',
        'grupos.permissoes_acessos' => 'Habilitar a seleção de permissões de acessos no catálogo de grupos',
        'grupos.permissoes_grupos'  => 'Habilitar a seleção de permissões de grupos no catálogo de grupos',

        // Grupos e permissões
        'grupos.consultar'     => 'Consultar os grupos do sistema e as permissões de cada um',
        'grupos.atribuir'      => 'Vincular e desvincular grupos de usuários (somente dos grupos que gerencia)',
        'permissoes.consultar' => 'Consultar o catálogo de permissões e as permissões de cada usuário',
        'permissoes.atribuir'  => 'Conceder e retirar permissões avulsas (somente as dos grupos que gerencia)',

        // Gerenciamento por grupo (não existe gerenciar.superadmin)
        'gerenciar.admin'     => 'Incluir e remover integrantes do grupo Administrador e conceder ou retirar suas permissões como avulsas',
        'gerenciar.refeicoes' => 'Incluir e remover integrantes do grupo Refeições e conceder ou retirar suas permissões como avulsas',
        'gerenciar.horarios'  => 'Incluir e remover integrantes do grupo Gestão de horários e conceder ou retirar suas permissões como avulsas',
        'gerenciar.developer' => 'Incluir e remover integrantes do grupo Desenvolvedor',
        'gerenciar.user'      => 'Incluir e remover integrantes do grupo Usuário',
        'gerenciar.beta'      => 'Incluir e remover integrantes do grupo Testador beta',
    ];

    /**
     * --------------------------------------------------------------------
     * Permissions Matrix
     * --------------------------------------------------------------------
     * Permissões concedidas a cada grupo.
     *
     */
    public array $matrix = [
        'superadmin' => [
            'contas.*',
            'acessos.*',
            'grupos.*',
            'permissoes.*',
            'gerenciar.*'
        ],
        'admin' => [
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
        'developer' => [],
        'refeicoes' => [],
        'horarios' => [],
        'user'      => [],
        'beta'      => [],
    ];

    // CODIGO LEGADO 
    // (está ai para não quebrar o sistema ate a integração com o novo back end):
    /** @var array<string, true> */
    private array $identificadoresNativos;

    public function __construct()
    {
        parent::__construct();

        $this->identificadoresNativos = array_fill_keys([...array_keys($this->groups), ...array_keys($this->matrix)], true);
        $this->carregarPermissoes();
        $this->carregarGruposCadastrados();
    }

    public function identificadorNativo(string $identificador): bool
    {
        return isset($this->identificadoresNativos[$identificador]);
    }

    public function carregarGruposCadastrados(): void
    {
        try {
            $banco = db_connect();
            if (! $banco->tableExists('grupos_permissoes')) {
                return;
            }

            $grupoModel = new GrupoModel($banco);
            $grupos = $grupoModel->obterMapaGrupos();
            $matriz = (new GrupoPermissaoModel($banco))
                ->mapearPermissoesAtivasPorGrupo($grupoModel->temChavePrimariaNumerica());

            foreach ($grupos as $identificador => $grupo) {
                if (
                    ($grupo['nome'] ?? null) === null
                    || ! $grupo['ativo']
                    || isset($this->groups[$identificador])
                    || isset($this->matrix[$identificador])
                ) {
                    continue;
                }

                $this->groups[$identificador] = [
                    'title'       => $grupo['nome'],
                    'description' => $grupo['descricao'] ?? '',
                ];
                $this->matrix[$identificador] = $matriz[$identificador] ?? [];
            }
        } catch (Throwable $erro) {
            log_message('error', 'Falha ao carregar os grupos do Shield ({tipo}).', ['tipo' => $erro::class]);
        }
    }

    /**
     * Identificadores de permissões nativas versionadas em código (imutáveis via banco).
     */
    private const PERMISSOES_NATIVAS = [
        'contas.consultar',
        'contas.criar',
        'contas.editar',
        'contas.desativar',
        'contas.reativar',
        'acessos.administrar',
        'grupos.consultar',
        'grupos.criar',
        'grupos.editar',
        'grupos.desativar',
        'grupos.reativar',
        'contas.redefinir_senha',
        'grupos.permissoes_contas',
        'grupos.permissoes_acessos',
        'grupos.permissoes_grupos',
    ];

    /**
     * Mescla dinamicamente permissões ativas da tabela `permissoes`
     * sem sobrescrever as permissões nativas versionadas em código (precedência de código).
     */
    public function carregarPermissoes(): void
    {
        try {
            $db = db_connect();

            if ($db->tableExists('permissoes')) {
                $permissoesAtivas = $db->table('permissoes')
                    ->select('identificador, descricao')
                    ->where('deleted_at', null)
                    ->get()
                    ->getResultArray();

                foreach ($permissoesAtivas as $permissao) {
                    $identificador = (string) $permissao['identificador'];

                    if (in_array($identificador, self::PERMISSOES_NATIVAS, true)) {
                        continue;
                    }

                    $this->permissions[$identificador] = (string) $permissao['descricao'];
                }
            }
        } catch (\Throwable $e) {
            log_message('warning', '[AuthGroups] Não foi possível carregar permissões do banco: ' . $e->getMessage());
        }
    }
}
