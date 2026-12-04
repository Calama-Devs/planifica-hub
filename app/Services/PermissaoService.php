<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\IdentificadorGrupoInvalidoException;
use App\Models\EventoAuditoriaModel;
use App\Models\GrupoModel;
use App\Models\GrupoUsuarioModel;
use App\Models\PermissaoModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Settings\Config\Settings as SettingsConfig;
use CodeIgniter\Shield\Authorization\AuthorizationException;
use CodeIgniter\Shield\Entities\User;
use Config\AuthGroups;
use Config\Services;
use RuntimeException;
use Throwable;

class PermissaoService
{
    /**
     * Grupos nativos protegidos contra bloqueio/exclusão, independentemente de alterações no grupo padrão.
     */
    private const GRUPOS_PROTEGIDOS = ['superadmin', 'user'];

    private GrupoModel $grupoModel;
    private const METADADOS_CATEGORIAS = [
        'contas'  => ['titulo' => 'Contas e acesso', 'icone' => 'mdi-key-outline'],
        'acessos' => ['titulo' => 'Acessos e segurança', 'icone' => 'mdi-shield-account-outline'],
    ];

    private PermissaoModel $permissaoModel;
    private GrupoUsuarioModel $grupoUsuarioModel;
    private AuditoriaService $auditoria;

    public function __construct(
        ?PermissaoModel $permissaoModel = null,
        ?GrupoUsuarioModel $grupoUsuarioModel = null,
        ?GrupoModel $grupoModel = null,
        ?AuditoriaService $auditoria = null,
    ) {
        $this->permissaoModel    = $permissaoModel ?? model(PermissaoModel::class);
        $this->grupoUsuarioModel = $grupoUsuarioModel ?? model(GrupoUsuarioModel::class);
        $this->grupoModel        = $grupoModel ?? model(GrupoModel::class);
        $this->auditoria         = $auditoria ?? new AuditoriaService(
            new EventoAuditoriaModel($this->grupoModel->db)
        );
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
        string $situacao = 'ativos',
    ): array {
        $this->exigirPermissaoConsulta('listar_grupos');

        try {
            $inicio   = max(0, $inicio);
            $limite   = max(1, min($limite, 100));
            $pesquisa = trim($pesquisa);
            $ativos   = $situacao !== 'inativos';
            $todos    = array_values(array_filter(
                $this->obterGrupos(),
                static fn (array $grupo): bool => $grupo['ativo'] === $ativos
            ));

            usort(
                $todos,
                static fn (array $a, array $b): int =>
                    strcasecmp($a['nome'], $b['nome'])
                    ?: strcmp($a['identificador'], $b['identificador'])
            );

            $filtrados = $pesquisa === ''
                ? $todos
                : array_values(array_filter(
                    $todos,
                    static fn (array $grupo): bool =>
                        mb_stripos($grupo['nome'], $pesquisa) !== false
                        || mb_stripos($grupo['descricao'], $pesquisa) !== false
                        || mb_stripos($grupo['identificador'], $pesquisa) !== false
                ));

            $resultado = [
                'grupos'    => array_slice($filtrados, $inicio, $limite),
                'total'     => count($todos),
                'filtrados' => count($filtrados),
            ];

            $this->auditoria->registrar([
                'modulo'        => 'permissoes',
                'acao'          => 'listar_grupos',
                'entidade_tipo' => 'grupo',
                'descricao'     => 'Listagem de grupos consultada.',
                'resultado'     => 'concluida',
            ]);

            return $resultado;
        } catch (Throwable $erro) {
            $this->registrarErroConsulta('listar_grupos', null, $erro);

            throw $erro;
        }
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

    /**
     * @return list<array{
     *     identificador: string,
     *     nome: string,
     *     descricao: string,
     *     usuarios_vinculados: int,
     *     situacao: string,
     *     ativo: bool,
     *     protegido: bool
     * }>
     */
    private function obterGrupos(): array
    {
        $authGroups = config(AuthGroups::class);

        $definidos = setting('AuthGroups.groups');

        $definidos = is_array($definidos) ? $definidos : [];

        $gruposProtegidos = array_values(array_unique([
            ...self::GRUPOS_PROTEGIDOS,
            (string) $authGroups->defaultGroup,
        ]));

        $contagens = $this->grupoUsuarioModel
            ->contarUsuariosPorGrupo();

        $metadados = $this->grupoModel
            ->obterMapaGrupos();

        $inativos = $this->obterGruposInativos();
        $todos    = [];

        foreach ($definidos as $identificador => $dados) {
            if (! is_array($dados)) {
                throw new \UnexpectedValueException('Configuração de grupo inválida.');
            }

            $slug = (string) $identificador;
            $ativo = (bool) ($metadados[$slug]['ativo'] ?? true) && ! in_array($slug, $inativos, true);

            $todos[] = [
                'identificador'       => $slug,
                'nome'                => (string) ($dados['title'] ?? $slug),
                'descricao'           => (string) ($dados['description'] ?? ''),
                'usuarios_vinculados' => $contagens[$slug] ?? 0,
                'situacao'            => $ativo ? 'ativo' : 'bloqueado',
                'ativo'               => $ativo,
                'protegido'           => in_array($slug, $gruposProtegidos, true),
            ];
        }

        return $todos;
    }

    /**
     * @return array{
     *     identificador: string,
     *     nome: string,
     *     descricao: string,
     *     usuarios_vinculados: int,
     *     situacao: string,
     *     ativo: bool,
     *     protegido: bool
     * }|null
     */
    public function buscarGrupoPorIdentificador(
        string $identificador
    ): ?array {
        $this->exigirPermissaoConsulta('consultar_grupo');

        if (
            trim($identificador) === ''
            || mb_strlen($identificador) > 255
            || preg_match('/[\x00-\x1F\x7F]/', $identificador) === 1
        ) {
            $this->registrarRecusaConsultaDeGrupos(
                'consultar_grupo',
                null,
                'Consulta recusada: identificador de grupo inválido.'
            );

            throw new IdentificadorGrupoInvalidoException('Identificador de grupo inválido.');
        }

        try {
            foreach ($this->obterGrupos() as $grupo) {
                if ($grupo['identificador'] !== $identificador) {
                    continue;
                }

                $this->auditoria->registrar([
                    'modulo'        => 'permissoes',
                    'acao'          => 'consultar_grupo',
                    'entidade_tipo' => 'grupo',
                    'entidade_id'   => $this->identificadorParaAuditoria($identificador),
                    'descricao'     => 'Grupo consultado.',
                    'resultado'     => 'concluida',
                ]);

                return $grupo;
            }

            $this->registrarRecusaConsultaDeGrupos(
                'consultar_grupo',
                $this->identificadorParaAuditoria($identificador),
                'Consulta recusada: grupo não encontrado.'
            );

            return null;
        } catch (Throwable $erro) {
            $this->registrarErroConsulta('consultar_grupo', $identificador, $erro);

            throw $erro;
        }
    }

    /**
     * Registra uma recusa de consulta sem alterar a resposta funcional da requisição.
     */
    public function registrarRecusaConsultaDeGrupos(
        string $acao,
        ?string $identificador,
        string $descricao
    ): void {
        if (! in_array($acao, ['listar_grupos', 'consultar_grupo'], true)) {
            throw new \InvalidArgumentException('Ação de consulta inválida.');
        }

        try {
            $this->auditoria->registrar([
                'modulo'        => 'permissoes',
                'acao'          => $acao,
                'entidade_tipo' => 'grupo',
                'entidade_id'   => $this->identificadorParaAuditoria($identificador),
                'descricao'     => $descricao,
                'resultado'     => 'recusada',
            ]);
        } catch (Throwable $erro) {
            log_message(
                'warning',
                'Não foi possível auditar a recusa de consulta de grupos ({tipo}).',
                ['tipo' => $erro::class]
            );
        }
    }

    private function exigirPermissaoConsulta(string $acao): void
    {
        $operador = auth()->user();

        if ($operador instanceof User && $operador->can('acessos.administrar')) {
            return;
        }

        $descricao = $operador instanceof User
            ? 'Consulta recusada: operador sem permissão.'
            : 'Consulta recusada: autenticação necessária.';

        $this->registrarRecusaConsultaDeGrupos($acao, null, $descricao);

        throw new AuthorizationException('Consulta de grupos não autorizada.');
    }

    private function registrarErroConsulta(
        string $acao,
        ?string $identificador,
        Throwable $erro
    ): void {
        log_message(
            'error',
            'Falha na consulta de grupos ({acao}, {tipo}).',
            ['acao' => $acao, 'tipo' => $erro::class]
        );

        try {
            $this->auditoria->registrar([
                'modulo'        => 'permissoes',
                'acao'          => $acao,
                'entidade_tipo' => 'grupo',
                'entidade_id'   => $this->identificadorParaAuditoria($identificador),
                'descricao'     => 'Falha técnica ao consultar grupos.',
                'resultado'     => 'erro',
            ]);
        } catch (Throwable $erroAuditoria) {
            log_message(
                'error',
                'Falha ao registrar auditoria da consulta de grupos ({tipo}).',
                ['tipo' => $erroAuditoria::class]
            );
        }
    }

    private function identificadorParaAuditoria(?string $identificador): ?string
    {
        return $identificador !== null && mb_strlen($identificador) <= 100
            ? $identificador
            : null;
    }

    /**
     * Reativa um grupo previamente inativado, registrando o evento na auditoria centralizada.
     *
     * @return array{sucesso: bool, tipo: string, codigo: string, mensagem: string}
     */
    public function reativarGrupo(string $identificador, int $atorId): array
    {
        $slug = trim($identificador);
        if ($slug === '') {
            return [
                'sucesso'  => false,
                'tipo'     => 'validacao',
                'codigo'   => 'GRUPO_IDENTIFICADOR_INVALIDO',
                'mensagem' => 'Identificador de grupo inválido.',
            ];
        }

        $ator = $atorId > 0 ? auth()->getProvider()->findById($atorId) : null;
        if ($ator === null || ! $ator->active || $ator->isBanned() || ! $ator->can('acessos.administrar')) {
            return [
                'sucesso'  => false,
                'tipo'     => 'permissao',
                'codigo'   => 'GRUPO_REATIVACAO_NAO_AUTORIZADA',
                'mensagem' => 'Você não tem permissão para reativar grupos.',
            ];
        }

        $definidos = setting('AuthGroups.groups');
        $definidos = is_array($definidos) ? $definidos : [];

        if (! array_key_exists($slug, $definidos)) {
            return [
                'sucesso'  => false,
                'tipo'     => 'nao_encontrado',
                'codigo'   => 'GRUPO_NAO_ENCONTRADO',
                'mensagem' => 'Grupo não encontrado.',
            ];
        }

        $inativos = $this->obterGruposInativos();
        $inativoNoShield = in_array($slug, $inativos, true);
        $grupoPersistido = $this->grupoModel->find($slug);
        $bloqueado = $grupoPersistido !== null && ! (bool) $grupoPersistido['ativo'];
        if (! $inativoNoShield && ! $bloqueado) {
            return [
                'sucesso'  => false,
                'tipo'     => 'regra_negocio',
                'codigo'   => 'GRUPO_JA_ATIVO',
                'mensagem' => 'Este grupo já está ativo.',
            ];
        }

        $novosInativos = array_values(array_filter(
            $inativos,
            static fn (string $item): bool => $item !== $slug
        ));

        $nomeGrupo = (string) ($definidos[$slug]['title'] ?? $slug);
        $banco     = $this->grupoModel->db;

        if (! $banco->transBegin()) {
            return [
                'sucesso'  => false,
                'tipo'     => 'inesperado',
                'codigo'   => 'GRUPO_REATIVACAO_INDISPONIVEL',
                'mensagem' => 'Não foi possível reativar o grupo. Tente novamente.',
            ];
        }

        try {
            if ($inativoNoShield) {
                $this->persistirGruposInativos($banco, $novosInativos);
            }

            if ($bloqueado && ! $this->grupoModel->update($slug, ['ativo' => true])) {
                throw new RuntimeException('Falha ao atualizar a situação persistida do grupo.');
            }

            $this->auditoria->registrar([
                'modulo'        => 'permissoes',
                'acao'          => 'reativar_grupo',
                'entidade_tipo' => 'grupo',
                'entidade_id'   => $this->identificadorParaAuditoria($slug),
                'descricao'     => sprintf(
                    'Grupo %s (%s) reativado: situação alterada de inativo para ativo.',
                    $nomeGrupo,
                    $slug
                ),
                'resultado'     => 'concluida',
            ]);

            if ($banco->transStatus() === false || ! $banco->transCommit()) {
                throw new RuntimeException('Falha ao confirmar a transação de reativação do grupo.');
            }

            Services::resetSingle('settings');

            return [
                'sucesso'  => true,
                'tipo'     => 'sucesso',
                'codigo'   => 'GRUPO_REATIVADO',
                'mensagem' => 'Grupo reativado com sucesso.',
            ];
        } catch (Throwable $erro) {
            $banco->transRollback();

            log_message('error', 'Falha ao reativar grupo ({tipo}).', [
                'tipo' => $erro::class,
            ]);

            return [
                'sucesso'  => false,
                'tipo'     => 'inesperado',
                'codigo'   => 'GRUPO_REATIVACAO_INDISPONIVEL',
                'mensagem' => 'Não foi possível reativar o grupo. Tente novamente.',
            ];
        }
    }

    /**
     * Persiste a lista de grupos inativos diretamente na conexão transacional informada.
     *
     * @param BaseConnection<object, object> $banco
     * @param list<string>                   $gruposInativos
     */
    private function persistirGruposInativos(BaseConnection $banco, array $gruposInativos): void
    {
        $configSettings = config(SettingsConfig::class);
        $tabela         = $configSettings instanceof SettingsConfig
            ? (string) ($configSettings->database['table'] ?? 'settings')
            : 'settings';
        $agora          = date('Y-m-d H:i:s');
        $builder   = $banco->table($tabela);
        $existente = $builder
            ->select('id')
            ->where('class', AuthGroups::class)
            ->where('key', 'gruposInativos')
            ->where('context', null)
            ->get()
            ->getRowArray();

        $dados = [
            'value'      => serialize(array_values($gruposInativos)),
            'type'       => 'array',
            'context'    => null,
            'updated_at' => $agora,
        ];

        if ($existente !== null) {
            $ok = $banco->table($tabela)
                ->where('id', $existente['id'])
                ->update($dados);
        } else {
            $ok = $banco->table($tabela)->insert([
                ...$dados,
                'class'      => AuthGroups::class,
                'key'        => 'gruposInativos',
                'created_at' => $agora,
            ]);
        }

        if (! $ok) {
            throw new RuntimeException('Não foi possível atualizar os grupos inativos.');
        }
    }

    /**
     * Retorna a lista de identificadores de grupos inativos.
     *
     * @return list<string>
     */
    private function obterGruposInativos(): array
    {
        $inativos = setting('AuthGroups.gruposInativos');
        if (! is_array($inativos)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $item): string => trim((string) $item), $inativos),
            static fn (string $item): bool => $item !== ''
        ));
    }
}
