<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GrupoUsuarioModel;
use App\Models\PermissaoModel;
use CodeIgniter\Shield\Entities\User;
use Config\AuthGroups;

class PermissaoService
{
    /**
     * Grupos nativos protegidos contra bloqueio/exclusão, independentemente de alterações no grupo padrão.
     */
    private const GRUPOS_PROTEGIDOS = ['superadmin', 'user'];

    private const METADADOS_CATEGORIAS = [
        'contas'  => ['titulo' => 'Contas e acesso', 'icone' => 'mdi-key-outline'],
        'acessos' => ['titulo' => 'Acessos e segurança', 'icone' => 'mdi-shield-account-outline'],
    ];

    private PermissaoModel $permissaoModel;
    private GrupoUsuarioModel $grupoUsuarioModel;

    public function __construct(
        ?PermissaoModel $permissaoModel = null,
        ?GrupoUsuarioModel $grupoUsuarioModel = null,
    ) {
        $this->permissaoModel    = $permissaoModel ?? model(PermissaoModel::class);
        $this->grupoUsuarioModel = $grupoUsuarioModel ?? model(GrupoUsuarioModel::class);
    }

    /**
     * Lista os grupos configurados no sistema com contagem real de usuários vinculados,
     * busca por nome ou descrição e paginação no servidor (compatível com DataTables).
     *
     * @return array{
     *     grupos: list<array{
     *         identificador: string,
     *         nome: string,
     *         descricao: string,
     *         usuarios_vinculados: int,
     *         situacao: string,
     *         ativo: bool,
     *         protegido: bool
     *     }>,
     *     total: int,
     *     filtrados: int
     * }
     */
    public function listarGrupos(
        int $inicio = 0,
        int $limite = 10,
        string $pesquisa = '',
    ): array {
        $inicio   = max(0, $inicio);
        $limite   = max(1, min($limite, 100));
        $pesquisa = trim($pesquisa);

        $authGroups       = config(AuthGroups::class);
        $definidos        = setting('AuthGroups.groups');
        $definidos        = is_array($definidos) ? $definidos : [];
        $gruposProtegidos = array_values(array_unique([
            ...self::GRUPOS_PROTEGIDOS,
            (string) $authGroups->defaultGroup,
        ]));
        $contagens        = $this->grupoUsuarioModel->contarUsuariosPorGrupo();

        $todos = [];

        foreach ($definidos as $identificador => $dados) {
            $slug = (string) $identificador;

            $todos[] = [
                'identificador'       => $slug,
                'nome'                => (string) ($dados['title'] ?? $slug),
                'descricao'           => (string) ($dados['description'] ?? ''),
                'usuarios_vinculados' => $contagens[$slug] ?? 0,
                'situacao'            => 'ativo',
                'ativo'               => true,
                'protegido'           => in_array($slug, $gruposProtegidos, true),
            ];
        }

        usort(
            $todos,
            static fn (array $a, array $b): int => strcasecmp($a['nome'], $b['nome'])
        );

        $filtrados = $pesquisa === ''
            ? $todos
            : array_values(array_filter(
                $todos,
                static fn (array $grupo): bool => mb_stripos($grupo['nome'], $pesquisa) !== false
                    || mb_stripos($grupo['descricao'], $pesquisa) !== false
                    || mb_stripos($grupo['identificador'], $pesquisa) !== false
            ));

        $pagina = array_slice($filtrados, $inicio, $limite);

        return [
            'grupos'    => array_values($pagina),
            'total'     => count($todos),
            'filtrados' => count($filtrados),
        ];
    }

    /**
     * Consulta os dados atuais de um grupo para preenchimento da tela de edição,
     * sinalizando opções protegidas do grupo e permissões indisponíveis para o operador.
     *
     * @return array{
     *     sucesso: bool,
     *     tipo: string,
     *     codigo: string,
     *     mensagem: string,
     *     grupo?: array{
     *         identificador: string,
     *         nome: string,
     *         descricao: string,
     *         protegido: bool,
     *         campos_protegidos: list<string>,
     *         permissoes_vinculadas: list<string>,
     *         categorias_permissoes: list<array{
     *             chave: string,
     *             titulo: string,
     *             icone: string,
     *             permissoes: list<array{
     *                 identificador: string,
     *                 descricao: string,
     *                 habilitada: bool,
     *                 editavel: bool,
     *                 protegida: bool,
     *                 motivo_protecao: string|null
     *             }>
     *         }>
     *     }
     * }
     */
    public function consultarGrupoParaEdicao(string $identificador, ?User $operador = null): array
    {
        $slug = trim($identificador);

        if ($slug === '' || preg_match('/\A[a-zA-Z0-9._-]+\z/', $slug) !== 1) {
            return [
                'sucesso'  => false,
                'tipo'     => 'nao_encontrado',
                'codigo'   => 'GRUPO_NAO_ENCONTRADO',
                'mensagem' => 'Grupo não encontrado.',
            ];
        }

        $authGroups = config(AuthGroups::class);
        $definidos  = setting('AuthGroups.groups');
        if (! is_array($definidos)) {
            $definidos = is_array($authGroups->groups) ? $authGroups->groups : [];
        }

        if (! array_key_exists($slug, $definidos) || ! is_array($definidos[$slug])) {
            return [
                'sucesso'  => false,
                'tipo'     => 'nao_encontrado',
                'codigo'   => 'GRUPO_NAO_ENCONTRADO',
                'mensagem' => 'Grupo não encontrado.',
            ];
        }

        $dadosGrupo       = $definidos[$slug];
        $gruposProtegidos = array_values(array_unique([
            ...self::GRUPOS_PROTEGIDOS,
            (string) $authGroups->defaultGroup,
        ]));
        $grupoProtegido   = in_array($slug, $gruposProtegidos, true);
        $camposProtegidos = $grupoProtegido ? ['nome'] : [];

        $matriz = setting('AuthGroups.matrix');
        if (! is_array($matriz)) {
            $matriz = is_array($authGroups->matrix) ? $authGroups->matrix : [];
        }

        $vinculadasBrutas     = is_array($matriz[$slug] ?? null) ? $matriz[$slug] : [];
        $permissoesVinculadas = array_values(array_unique(array_filter(
            array_map(static fn (mixed $item): string => is_string($item) ? trim($item) : '', $vinculadasBrutas),
            static fn (string $item): bool => $item !== ''
        )));

        $permissoesBloqueadasNoGrupo = $slug === 'superadmin';
        $categorias                  = array_map(
            static function (array $categoria) use ($permissoesBloqueadasNoGrupo): array {
                $categoria['permissoes'] = array_map(
                    static function (array $permissao) use ($permissoesBloqueadasNoGrupo): array {
                        $operadorPode = (bool) $permissao['habilitada'];
                        $protegida    = $permissoesBloqueadasNoGrupo || ! $operadorPode;

                        $motivo = null;
                        if ($permissoesBloqueadasNoGrupo) {
                            $motivo = 'As permissões deste grupo protegido não podem ser alteradas.';
                        } elseif (! $operadorPode) {
                            $motivo = 'Permissão indisponível para o seu perfil.';
                        }

                        return [
                            'identificador'   => $permissao['identificador'],
                            'descricao'       => $permissao['descricao'],
                            'habilitada'      => ! $protegida,
                            'editavel'        => ! $protegida,
                            'protegida'       => $protegida,
                            'motivo_protecao' => $motivo,
                        ];
                    },
                    $categoria['permissoes'],
                );

                return $categoria;
            },
            $this->listarPermissoesPorCategoria($operador),
        );

        return [
            'sucesso'  => true,
            'tipo'     => 'sucesso',
            'codigo'   => 'GRUPO_CONSULTADO',
            'mensagem' => 'Grupo carregado com sucesso.',
            'grupo'    => [
                'identificador'         => $slug,
                'nome'                  => (string) ($dadosGrupo['title'] ?? $slug),
                'descricao'             => (string) ($dadosGrupo['description'] ?? ''),
                'protegido'             => $grupoProtegido,
                'campos_protegidos'     => $camposProtegidos,
                'permissoes_vinculadas' => $permissoesVinculadas,
                'categorias_permissoes' => $categorias,
            ],
        ];
    }

    /**
     * Agrupa as permissões ativas do catálogo por categoria (contexto antes do ponto),
     * indicando quais opções estão habilitadas para o operador.
     *
     * @return list<array{
     *     chave: string,
     *     titulo: string,
     *     icone: string,
     *     permissoes: list<array{
     *         identificador: string,
     *         descricao: string,
     *         habilitada: bool
     *     }>
     * }>
     */
    public function listarPermissoesPorCategoria(?User $operador = null): array
    {
        $permissoes = $this->listarPermissoes();
        $agrupadas  = [];

        foreach ($permissoes as $permissao) {
            $identificador = (string) ($permissao['identificador'] ?? '');
            if ($identificador === '') {
                continue;
            }

            $partes   = explode('.', $identificador, 2);
            $contexto = $partes[0] !== '' ? $partes[0] : 'geral';

            if (! isset($agrupadas[$contexto])) {
                $meta                 = self::METADADOS_CATEGORIAS[$contexto] ?? [
                    'titulo' => ucfirst(str_replace('_', ' ', $contexto)),
                    'icone'  => 'mdi-folder-outline',
                ];
                $agrupadas[$contexto] = [
                    'chave'      => $contexto,
                    'titulo'     => $meta['titulo'],
                    'icone'      => $meta['icone'],
                    'permissoes' => [],
                ];
            }

            $agrupadas[$contexto]['permissoes'][] = [
                'identificador' => $identificador,
                'descricao'     => (string) ($permissao['descricao'] ?? $identificador),
                'habilitada'    => $operador === null || $operador->can($identificador),
            ];
        }

        return array_values($agrupadas);
    }

    /**
     * Retorna todas as permissões ativas ordenadas por identificador,
     * sincronizando automaticamente o catálogo de código com a base.
     *
     * @return list<array<string, mixed>>
     */
    public function listarPermissoes(): array
    {
        $this->sincronizarCatalogo();

        return $this->permissaoModel->listarTodasAtivas();
    }

    /**
     * Busca uma permissão ativa pelo seu ID.
     *
     * @return array<string, mixed>|null
     */
    public function buscarPorId(int $id): ?array
    {
        return $this->permissaoModel->find($id);
    }

    /**
     * Sincroniza as permissões de código (AuthGroups.php) com o banco de dados
     * e garante a mescla transparente em memória sem sobrescrever settings.
     *
     * @return array<string, string> Mapa consolidado [identificador => descricao]
     */
    public function sincronizarCatalogo(): array
    {
        $permissoesCodigo = config(AuthGroups::class)->permissions;

        foreach ($permissoesCodigo as $identificador => $descricao) {
            $existente = $this->permissaoModel->buscarPorIdentificador($identificador);

            if ($existente === null) {
                $this->permissaoModel->insert([
                    'identificador' => $identificador,
                    'descricao'     => $descricao,
                    'origem'        => 'sistema',
                ]);
            }
        }

        $settings = setting();
        if (is_object($settings)) {
            if (method_exists($settings, 'forget')) {
                $settings->forget('AuthGroups.permissions');
            } elseif (method_exists($settings, 'delete')) {
                $settings->delete('AuthGroups.permissions');
            }
        }

        $authGroups = config(AuthGroups::class);
        if ($authGroups instanceof AuthGroups) {
            $authGroups->carregarPermissoes();
        }

        return $this->permissaoModel->obterMapaCatalogo();
    }
}
