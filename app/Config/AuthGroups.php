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

use App\Models\GrupoModel;
use App\Models\GrupoPermissaoModel;
use CodeIgniter\Shield\Config\AuthGroups as ShieldAuthGroups;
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
            'title'       => 'Administrador geral',
            'description' => 'Pode executar as permissões administrativas cadastradas.',
        ],
        'admin' => [
            'title'       => 'Administrador de contas',
            'description' => 'Pode consultar, criar e editar dados de contas, mas não administrar grupos e permissões.',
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
    ];

    /**
     * --------------------------------------------------------------------
     * Permissions
     * --------------------------------------------------------------------
     * Catálogo de permissões do sistema, complementado pelas permissões
     * ativas da tabela `permissoes` no carregamento da configuração.
     *
     * Ao adicionar uma permissão nativa, declare o identificador e a descrição
     * em `$permissions` e inclua o mesmo identificador em `PERMISSOES_NATIVAS`
     * e em `$matrix['superadmin']`. O registro no banco só amplia o catálogo:
     * a concessão ao SuperAdmin vem da matriz, mesmo se o registro já existir.
     *
     * Identificadores no formato `contexto.acao`, em minúsculas e sem acento.
     * Depois de integrados, não devem ser renomeados: o código e os vínculos
     * gravados no banco dependem deles. Convenção e passo a passo para
     * acrescentar uma permissão: docs/padroes/permissoes.md.
     */
    public array $permissions = [
        'contas.consultar'    => 'Consultar a lista e os dados das contas de usuário',
        'contas.criar'        => 'Criar novas contas de usuário',
        'contas.editar'       => 'Editar nome de outras contas e solicitar troca excepcional do e-mail com justificativa, '
            . 'efetivada após confirmação no novo endereço',
        'contas.desativar'    => 'Desativar contas de usuário',
        'contas.reativar'     => 'Reativar contas de usuário',
        'contas.redefinir_senha'    => 'Solicitar envio de link para redefinição de senha de outras contas',
        'acessos.administrar' => 'Conceder e remover grupos e permissões das contas de usuário',
        'grupos.consultar'    => 'Consultar grupos e a quantidade de integrantes',
        'grupos.criar'        => 'Criar grupos de usuários',
        'grupos.editar'       => 'Editar o nome e a descrição de grupos',
        'grupos.desativar'    => 'Desativar grupos ativos',
        'grupos.reativar'     => 'Reativar grupos inativos',
        'grupos.permissoes_contas'  => 'Atribuir permissões de contas ao criar grupos de usuários',
        'grupos.permissoes_acessos' => 'Atribuir permissões de acessos ao criar grupos de usuários',
        'grupos.permissoes_grupos'  => 'Atribuir permissões de grupos ao criar grupos de usuários',
    ];

    /**
     * --------------------------------------------------------------------
     * Permissions Matrix
     * --------------------------------------------------------------------
     * Permissões concedidas a cada grupo.
     *
     * As concessões são explícitas, sem curinga (`*`), para que fique
     * verificável quem possui cada permissão administrativa.
     */
    public array $matrix = [
        'superadmin' => [
            'contas.consultar',
            'contas.criar',
            'contas.editar',
            'contas.desativar',
            'contas.reativar',
            'acessos.administrar',
            'grupos.consultar',
            'grupos.criar',
            'grupos.permissoes_contas',
            'grupos.permissoes_acessos',
            'grupos.permissoes_grupos',
            'grupos.editar',
            'grupos.desativar',
            'grupos.reativar',
            'contas.redefinir_senha',
        ],
        'admin' => [
            'contas.consultar',
            'contas.criar',
            'contas.editar',
            'contas.redefinir_senha',
        ],
        'developer' => [],
        'user'      => [],
        'beta'      => [],
    ];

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
