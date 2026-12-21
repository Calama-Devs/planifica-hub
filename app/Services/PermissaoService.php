<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\IdentificadorGrupoInvalidoException;
use App\Models\ConfiguracaoGrupoModel;
use App\Models\ConfiguracaoModel;
use App\Models\EventoAuditoriaModel;
use App\Models\GrupoUsuarioModel;
use App\Models\PermissaoModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Shield\Authorization\AuthorizationException;
use CodeIgniter\Shield\Entities\User;
use Config\AuthGroups;
use Config\Services;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

class PermissaoService
{
    /**
     * Grupos nativos protegidos contra bloqueio/exclusão, independentemente de alterações no grupo padrão.
     */
    private const GRUPOS_PROTEGIDOS = ['superadmin', 'user'];

    private const PERMISSOES_DELEGAVEIS = [
        'grupos.permissoes_contas' => [
            'contas.consultar',
            'contas.criar',
            'contas.editar',
            'contas.desativar',
            'contas.reativar',
        ],
        'grupos.permissoes_acessos' => [
            'acessos.administrar',
        ],
        'grupos.permissoes_grupos' => [
            'grupos.consultar',
            'grupos.criar',
            'grupos.editar',
            'grupos.desativar',
            'grupos.reativar',
        ],
    ];

    private const METADADOS_CATEGORIAS = [
        'contas'  => ['titulo' => 'Contas e acesso', 'icone' => 'mdi-key-outline'],
        'acessos' => ['titulo' => 'Acessos e segurança', 'icone' => 'mdi-shield-account-outline'],
    ];

    private PermissaoModel $permissaoModel;
    private GrupoUsuarioModel $grupoUsuarioModel;
    private ConfiguracaoModel $configuracaoModel;
    private AuditoriaService $auditoria;
    private BaseConnection $banco;

    public function __construct(
        ?PermissaoModel $permissaoModel = null,
        ?GrupoUsuarioModel $grupoUsuarioModel = null,
        ?AuditoriaService $auditoria = null,
        ?ConfiguracaoModel $configuracaoModel = null
    ) {
        $this->banco             = db_connect();
        $this->permissaoModel    = $permissaoModel ?? new PermissaoModel($this->banco);
        $this->grupoUsuarioModel = $grupoUsuarioModel ?? new GrupoUsuarioModel($this->banco);
        $this->auditoria         = $auditoria ?? new AuditoriaService(new EventoAuditoriaModel($this->banco));
        $this->configuracaoModel = $configuracaoModel ?? new ConfiguracaoModel($this->banco);
    }

    /**
     * Retorna a mensagem de erro do nome, ou null se o nome for válido.
     *
     * @return string | null
     */
    private function validarNomeGrupo(
        string $novoNome,
        string $identificador,
        array $grupoAtual,
        array $gruposExistentes,
        bool $protegido
    ): ?string {
        if ($protegido) {
            return $novoNome === $grupoAtual['title'] ? null : 'Nome do grupo não pode ser editado.';
        }

        if (mb_strlen($novoNome) < 3 || mb_strlen($novoNome) > 80) {
            return 'Tamanho do nome de grupo é inválido.';
        }

        foreach ($gruposExistentes as $outroIdentificador => $outrosDados) {
            if ($outroIdentificador === $identificador || ! is_string($outrosDados['title'] ?? null)) {
                continue;
            }

            if (mb_strtolower(trim($outrosDados['title'])) === mb_strtolower($novoNome)) {
                return 'Já existe outro grupo cadastrado com este nome.';
            }
        }

        return null;
    }

    /**
     * Retorna a mensagem de erro da descrição, ou null se a descrição for válida.
     */
    private function validarDescricaoGrupo(string $novaDescricao): ?string
    {
        if (mb_strlen($novaDescricao) > 255) {
            return 'A descrição deve ter no máximo 255 caracteres.';
        }

        return null;
    }

    /**
     * Retorna a mensagem de erro das permissões, ou null se forem válidas.
     *
     * @param list<string> $permissoesAtuais
     */
    private function validarPermissoesGrupo(mixed $permissoesRecebidas, array $permissoesAtuais, User $user): ?string
    {
        if (! is_array($permissoesRecebidas)) {
            return 'Lista de permissões inválida.';
        }

        $catalogo = array_keys(config(AuthGroups::class)->permissions);

        foreach ($permissoesRecebidas as $permissao) {
            if (! is_string($permissao) || ! in_array($permissao, $catalogo, true)) {
                return 'Uma ou mais permissões informadas não existem.';
            }

            if (! $user->can($permissao) && ! in_array($permissao, $permissoesAtuais, true)) {
                return 'Você não pode conceder uma permissão que não possui.';
            }
        }

        return null;
    }

    /**
     * @param list<string> $permissoesRecebidas
     * @param list<string> $permissoesAtuais
     *
     * @return list<string>
     */
    private function montarPermissoesGrupo(array $permissoesRecebidas, array $permissoesAtuais, User $user): array
    {
        $permissoesFinais = [];
        foreach ($permissoesAtuais as $permissao) {
            if (! $user->can($permissao)) {
                $permissoesFinais[] = $permissao;
            }
        }
        foreach ($permissoesRecebidas as $permissao) {
            if ($user->can($permissao)) {
                $permissoesFinais[] = $permissao;
            }
        }

        return array_values(array_unique($permissoesFinais));
    }

    public function atualizarGrupo(array $grupo, int $userId): array
    {
        $identificador = is_string($grupo['identificador'] ?? null)
            ? trim($grupo['identificador'])
            : '';
        if (
            $identificador === ''
            || mb_strlen($identificador) > 255
            || preg_match('/\A[a-zA-Z0-9._-]+\z/', $identificador) !== 1
        ) {
            return [
                'sucesso'  => false,
                'tipo'     => 'validacao',
                'codigo'   => 'GRUPO_DADOS_INVALIDOS',
                'mensagem' => 'Identificador de grupo inválido.',
            ];
        }

        $user = $userId > 0 ? auth()->getProvider()->findById($userId) : null;
        if ($user === null || ! $user->active || $user->isBanned() || ! $user->can('grupos.editar')) {
            return [
                'sucesso'  => false,
                'tipo'     => 'permissao',
                'codigo'   => 'GRUPO_EDICAO_NAO_AUTORIZADA',
                'mensagem' => 'Você não tem permissão para editar grupos.',
            ];
        }

        $gruposExistentes = setting('AuthGroups.groups');
        $gruposExistentes = is_array($gruposExistentes) ? $gruposExistentes : [];

        if (! array_key_exists($identificador, $gruposExistentes)) {
            return [
                'sucesso'  => false,
                'tipo'     => 'nao_encontrado',
                'codigo'   => 'GRUPO_NAO_ENCONTRADO',
                'mensagem' => 'Grupo não encontrado.',
            ];
        }

        $grupoAtual = $gruposExistentes[$identificador] ?? [];
        if (
            ! is_array($grupoAtual)
            || ! isset($grupoAtual['title'])
            || ! is_string($grupoAtual['title'])
            || trim($grupoAtual['title']) === ''
        ) {
            log_message(
                'error',
                'Registro inconsistente em AuthGroups.groups para o grupo "{grupo}": campo title ausente ou inválido.',
                [
                'grupo' => $identificador,
                ]
            );
            return [
                'sucesso' => false,
                'tipo' => 'inesperado',
                'codigo' => 'ERRO_INTERNO',
                'mensagem' => 'Não foi possível carregar os dados atuais do grupo.',
            ];
        }

        $erros = [];
        $alteracoes = [];
        $nomeRecebido = $grupo['nome'] ?? null;
        $descricaoRecebida = $grupo['descricao'] ?? null;
        $permissaoRecebida = $grupo['permissoes'] ?? null;

        $protegido = $this->grupoProtegido($identificador);
        if ($nomeRecebido !== null) {
            $novoNome = is_string($nomeRecebido) ? trim($nomeRecebido) : '';
            $erroNome = $this->validarNomeGrupo(
                $novoNome,
                $identificador,
                $grupoAtual,
                $gruposExistentes,
                $protegido
            );
            if ($erroNome !== null) {
                $erros['nome'] = $erroNome;
            } else {
                $alteracoes['title'] = $novoNome;
            }
        }

        if ($descricaoRecebida !== null) {
            $novaDescricao = is_string($descricaoRecebida) ? trim($descricaoRecebida) : '';
            $erroDescricao = $this->validarDescricaoGrupo($novaDescricao);

            if ($erroDescricao !== null) {
                $erros['descricao'] = $erroDescricao;
            } else {
                $alteracoes['description'] = $novaDescricao;
            }
        }

        $novasPermissoes  = null;
        $permissoesAtuais = [];
        if ($permissaoRecebida !== null) {
            if ($identificador === 'superadmin') {
                $erros['permissoes'] = 'As permissões do grupo superadmin não podem ser alteradas.';
            } else {
                $permissoesAtuais = $this->obterPermissoesDoGrupo($identificador);
                $erroPermissoes   = $this->validarPermissoesGrupo($permissaoRecebida, $permissoesAtuais, $user);

                if ($erroPermissoes !== null) {
                    $erros['permissoes'] = $erroPermissoes;
                } else {
                    $novasPermissoes = $this->montarPermissoesGrupo($permissaoRecebida, $permissoesAtuais, $user);
                }
            }
        }

        if ($erros !== []) {
            return [
                'sucesso'  => false,
                'tipo'     => 'validacao',
                'codigo'   => 'GRUPO_DADOS_INVALIDOS',
                'mensagem' => 'Revise os dados informados.',
                'erros'    => $erros,
            ];
        }

        $mudancas = $this->descreverMudancasDoGrupo($grupoAtual, $alteracoes, $permissoesAtuais, $novasPermissoes);
        if ($mudancas === []) {
            // Nada mudou de fato: não há escrita a confirmar nem evento a registrar.
            return [
                'sucesso'  => true,
                'tipo'     => 'sucesso',
                'codigo'   => 'GRUPO_ATUALIZADO',
                'mensagem' => 'Grupo atualizado com sucesso.',
            ];
        }

        $banco = $this->banco;
        if (! $banco->transBegin()) {
            $erroBanco = $banco->error();
            log_message('error', 'Falha ao iniciar transação na edição de grupo: [{code}] {message}', [
                'code'    => $erroBanco['code'] ?? 'N/A',
                'message' => $erroBanco['message'] ?? 'Erro desconhecido ao iniciar transação',
            ]);
            return [
                'sucesso'  => false,
                'tipo'     => 'inesperado',
                'codigo'   => 'GRUPO_EDICAO_INDISPONIVEL',
                'mensagem' => 'Não foi possível atualizar o grupo. Tente novamente.',
            ];
        }

        try {
            if ($alteracoes !== []) {
                $this->configuracaoModel->atualizarArray(
                    AuthGroups::class,
                    'groups',
                    $gruposExistentes,
                    static function (array $grupos) use ($identificador, $grupoAtual, $alteracoes): array {
                        $base = isset($grupos[$identificador]) && is_array($grupos[$identificador])
                            ? $grupos[$identificador]
                            : $grupoAtual;

                        $grupos[$identificador] = [...$base, ...$alteracoes];

                        return $grupos;
                    }
                );
            }

            if ($novasPermissoes !== null) {
                $matrizPadrao = setting('AuthGroups.matrix');
                $matrizPadrao = is_array($matrizPadrao) ? $matrizPadrao : [];

                $this->configuracaoModel->atualizarArray(
                    AuthGroups::class,
                    'matrix',
                    $matrizPadrao,
                    static function (array $matriz) use ($identificador, $novasPermissoes): array {
                        $matriz[$identificador] = $novasPermissoes;

                        return $matriz;
                    }
                );
            }

            $nomeFinal = $alteracoes['title'] ?? $grupoAtual['title'];

            $this->auditoria->registrar([
                'modulo'        => 'permissoes',
                'acao'          => 'editar_grupo',
                'entidade_tipo' => 'grupo',
                'entidade_id'   => $this->identificadorParaAuditoria($identificador),
                'descricao'     => sprintf(
                    'Grupo %s (%s) atualizado: %s.',
                    $nomeFinal,
                    $identificador,
                    implode('; ', $mudancas)
                ),
                'resultado'     => 'concluida',
            ]);

            if ($banco->transStatus() === false || ! $banco->transCommit()) {
                $erroBanco = $banco->error();
                throw new RuntimeException(sprintf(
                    'Falha ao confirmar a transação de edição do grupo. Erro DB: [%s] %s',
                    $erroBanco['code'] ?? 'N/A',
                    $erroBanco['message'] ?? 'Sem detalhes'
                ));
            }

            Services::resetSingle('settings');

            return [
                'sucesso'  => true,
                'tipo'     => 'sucesso',
                'codigo'   => 'GRUPO_ATUALIZADO',
                'mensagem' => 'Grupo atualizado com sucesso.',
            ];
        } catch (Throwable $erro) {
            $banco->transRollback();
            $banco->resetTransStatus();

            log_message('error', 'Falha ao atualizar grupo ({tipo}): {mensagem} em {arquivo}:{linha}', [
                'tipo'     => $erro::class,
                'mensagem' => $erro->getMessage(),
                'arquivo'  => $erro->getFile(),
                'linha'    => $erro->getLine(),
            ]);

            return [
                'sucesso'  => false,
                'tipo'     => 'inesperado',
                'codigo'   => 'GRUPO_EDICAO_INDISPONIVEL',
                'mensagem' => 'Não foi possível atualizar o grupo. Tente novamente.',
            ];
        }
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

            return $resultado;
        } catch (Throwable $erro) {
            $this->registrarErroConsulta('listar_grupos', null, $erro);

            throw $erro;
        }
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
        $permissoes              = $this->listarPermissoes();
        $agrupadas               = [];
        $podeSelecionarPermissoes = $operador !== null && $operador->can('grupos.criar');

        foreach ($permissoes as $permissao) {
            $identificador = (string) ($permissao['identificador'] ?? '');
            if (! $this->identificadorPermissaoValido($identificador)) {
                continue;
            }

            $partes   = explode('.', $identificador, 2);
            $contexto = $partes[0];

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
                'habilitada'    => $podeSelecionarPermissoes
                    && $this->podeAtribuirPermissaoNoCatalogo($operador, $identificador),
            ];
        }

        return array_values($agrupadas);
    }

    private function identificadorPermissaoValido(string $identificador): bool
    {
        return strlen($identificador) <= 100
            && preg_match('/\A[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\z/', $identificador) === 1;
    }

    private function podeAtribuirPermissaoNoCatalogo(User $operador, string $permissao): bool
    {
        if (isset(self::PERMISSOES_DELEGAVEIS[$permissao])) {
            return false;
        }

        if ($operador->can($permissao)) {
            return true;
        }

        foreach (self::PERMISSOES_DELEGAVEIS as $delegacao => $permissoes) {
            if (in_array($permissao, $permissoes, true) && $operador->can($delegacao)) {
                return true;
            }
        }

        return false;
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
        $this->registrarPermissoesNativasAusentes(config(AuthGroups::class)->permissions);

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
        $contagens = $this->grupoUsuarioModel->contarUsuariosPorGrupo();
        $todos = [];

        foreach ($this->obterGruposAdministraveis($this->obterGruposInativosLegados()) as $identificador => $dados) {
            $slug = (string) $identificador;
            $ativo = $dados['ativo'];

            $todos[] = [
                'identificador'       => $slug,
                'nome'                => $dados['nome'],
                'descricao'           => $dados['descricao'],
                'usuarios_vinculados' => $contagens[$slug] ?? 0,
                'situacao'            => $ativo ? 'ativo' : 'bloqueado',
                'ativo'               => $ativo,
                'protegido'           => $this->grupoProtegido($slug),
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
     *     protegido: bool,
     *     permissoes: list<string>,
     *     campos_protegidos: list<string>,
     *     categorias_permissoes: list<array<string, mixed>>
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

                $grupo['permissoes'] = $this->obterPermissoesDoGrupo($identificador);
                $grupo['campos_protegidos']  = $grupo['protegido'] ? ['nome'] : [];

                $categorias = $this->listarPermissoesPorCategoria(auth()->user());
                if ($identificador === 'superadmin') {
                    foreach ($categorias as $i => $categoria) {
                        foreach ($categoria['permissoes'] as $j => $permissao) {
                            $categorias[$i]['permissoes'][$j]['habilitada'] = false;
                        }
                    }
                }

                $grupo['categorias_permissoes'] = $categorias;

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

        if ($operador instanceof User && $operador->can('grupos.consultar')) {
            return;
        }

        $descricao = $operador instanceof User
            ? 'Consulta recusada: operador sem permissão.'
            : 'Consulta recusada: autenticação necessária.';

        $this->registrarRecusaConsultaDeGrupos($acao, null, $descricao);

        throw new AuthorizationException('Consulta de grupos não autorizada.');
    }

    /**
     * Cadastra no catálogo as permissões do código que ainda não estão na tabela, com um evento
     * por permissão na mesma transação. Sem ausentes, não há escrita nem evento.
     *
     * @param array<string, string> $permissoesCodigo
     */
    private function registrarPermissoesNativasAusentes(array $permissoesCodigo): void
    {
        $ausentes = [];
        foreach ($permissoesCodigo as $identificador => $descricao) {
            if ($this->permissaoModel->withDeleted()->buscarPorIdentificador($identificador) === null) {
                $ausentes[$identificador] = $descricao;
            }
        }

        if ($ausentes === []) {
            return;
        }

        $profundidade = $this->banco->transDepth;
        if (! $this->banco->transBegin()) {
            throw new RuntimeException('Não foi possível iniciar a transação do catálogo.');
        }

        try {
            $eventos = [];
            foreach ($ausentes as $identificador => $descricao) {
                $inserido = $this->permissaoModel->insert([
                    'identificador' => $identificador,
                    'descricao'     => $descricao,
                    'origem'        => 'sistema',
                ]);

                if ($inserido === false) {
                    throw new RuntimeException('Permissão nativa não registrada no catálogo.');
                }

                $eventos[] = [
                    'modulo'        => 'permissoes',
                    'acao'          => 'registrar_permissao_nativa',
                    'entidade_tipo' => 'permissao',
                    'entidade_id'   => $this->identificadorParaAuditoria((string) $identificador),
                    'descricao'     => sprintf(
                        'Permissão nativa %s registrada automaticamente no catálogo a partir do código.',
                        $identificador
                    ),
                    'resultado'     => 'concluida',
                ];
            }

            $this->auditoria->registrarVarios($eventos);

            if ($this->banco->transStatus() === false || ! $this->banco->transCommit()) {
                throw new RuntimeException('Falha ao confirmar o catálogo de permissões.');
            }
        } catch (Throwable $erro) {
            if ($this->banco->transDepth > $profundidade) {
                $this->banco->transRollback();
            }
            if ($profundidade === 0) {
                $this->banco->resetTransStatus();
            }
            throw $erro;
        }
    }

    /**
     * Leituras não geram evento de auditoria: a falha técnica de uma consulta vai só para o log.
     */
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
    }

    /**
     * Compara o estado persistido com o novo e descreve só o que mudou de fato.
     *
     * @param array<string, mixed> $grupoAtual
     * @param array<string, string> $alteracoes
     * @param list<string> $permissoesAtuais
     * @param list<string>|null $novasPermissoes
     *
     * @return list<string>
     */
    private function descreverMudancasDoGrupo(
        array $grupoAtual,
        array $alteracoes,
        array $permissoesAtuais,
        ?array $novasPermissoes
    ): array {
        $mudancas = [];

        $nomeAtual = (string) ($grupoAtual['title'] ?? '');
        if (isset($alteracoes['title']) && $alteracoes['title'] !== $nomeAtual) {
            $mudancas[] = sprintf('nome de "%s" para "%s"', $nomeAtual, $alteracoes['title']);
        }

        $descricaoAtual = (string) ($grupoAtual['description'] ?? '');
        if (isset($alteracoes['description']) && $alteracoes['description'] !== $descricaoAtual) {
            $mudancas[] = sprintf('descrição de "%s" para "%s"', $descricaoAtual, $alteracoes['description']);
        }

        if ($novasPermissoes !== null) {
            $antes  = array_values(array_unique($permissoesAtuais));
            $depois = array_values(array_unique($novasPermissoes));
            sort($antes);
            sort($depois);

            if ($antes !== $depois) {
                $mudancas[] = sprintf('permissões de [%s] para [%s]', implode(', ', $antes), implode(', ', $depois));
            }
        }

        return $mudancas;
    }

    private function identificadorParaAuditoria(?string $identificador): ?string
    {
        return $identificador !== null && mb_strlen($identificador) <= 100
            ? $identificador
            : null;
    }

    /**
     * Desativa um grupo previamente ativo, registrando o evento na auditoria centralizada.
     *
     * @return array{sucesso: bool, tipo: string, codigo: string, mensagem: string}
     */
    public function desativarGrupo(string $identificador, int $atorId): array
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
        if ($ator === null || ! $ator->active || $ator->isBanned() || ! $ator->can('grupos.desativar')) {
            return [
                'sucesso'  => false,
                'tipo'     => 'permissao',
                'codigo'   => 'GRUPO_DESATIVACAO_NAO_AUTORIZADA',
                'mensagem' => 'Você não tem permissão para desativar grupos.',
            ];
        }

        if ($this->grupoProtegido($slug)) {
            return [
                'sucesso'  => false,
                'tipo'     => 'regra_negocio',
                'codigo'   => 'GRUPO_PROTEGIDO',
                'mensagem' => 'Grupos protegidos do sistema não podem ser desativados.',
            ];
        }

        try {
            $gruposInativos = $this->obterGruposInativosLegados();
            $grupo = $this->obterGruposAdministraveis($gruposInativos)[$slug] ?? null;
            if ($grupo === null) {
                return [
                    'sucesso'  => false,
                    'tipo'     => 'nao_encontrado',
                    'codigo'   => 'GRUPO_NAO_ENCONTRADO',
                    'mensagem' => 'Grupo não encontrado.',
                ];
            }

            if ($grupo['ativo'] !== true) {
                return [
                    'sucesso'  => false,
                    'tipo'     => 'regra_negocio',
                    'codigo'   => 'GRUPO_JA_INATIVO',
                    'mensagem' => 'Este grupo já está inativo.',
                ];
            }

            $this->persistirDesativacao($slug, $gruposInativos);
            Services::resetSingle('settings');

            return [
                'sucesso'  => true,
                'tipo'     => 'sucesso',
                'codigo'   => 'GRUPO_DESATIVADO',
                'mensagem' => 'Grupo desativado com sucesso.',
            ];
        } catch (Throwable $erro) {
            log_message('error', 'Falha ao desativar grupo ({tipo}).', [
                'tipo' => $erro::class,
            ]);

            return [
                'sucesso'  => false,
                'tipo'     => 'inesperado',
                'codigo'   => 'GRUPO_DESATIVACAO_INDISPONIVEL',
                'mensagem' => 'Não foi possível desativar o grupo. Tente novamente.',
            ];
        }
    }

    /**
     * @param list<mixed> $gruposInativos
     */
    private function persistirDesativacao(string $slug, array $gruposInativos): void
    {
        if ($this->banco->transDepth !== 0 || ! $this->banco->transBegin()) {
            throw new RuntimeException('Não foi possível iniciar a transação de desativação do grupo.');
        }

        try {
            $novosInativos = array_values(array_unique([...$gruposInativos, $slug]));

            $configuracao = new ConfiguracaoGrupoModel($this->banco);
            if (! $configuracao->atualizarListaInativos($gruposInativos, $novosInativos)) {
                throw new RuntimeException('Os grupos inativos legados não puderam ser atualizados.');
            }

            $this->auditoria->registrar([
                'modulo'        => 'permissoes',
                'acao'          => 'desativar_grupo',
                'entidade_tipo' => 'grupo',
                'entidade_id'   => $this->identificadorParaAuditoria($slug),
                'descricao'     => 'Situação do grupo alterada de ativo para inativo.',
                'resultado'     => 'concluida',
            ]);

            if (! $this->banco->transStatus() || ! $this->banco->transCommit()) {
                throw new RuntimeException('Falha ao confirmar a transação de desativação do grupo.');
            }
        } catch (Throwable $erro) {
            $this->banco->transRollback();
            $this->banco->resetTransStatus();
            throw $erro;
        }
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
        if ($ator === null || ! $ator->active || $ator->isBanned() || ! $ator->can('grupos.reativar')) {
            return [
                'sucesso'  => false,
                'tipo'     => 'permissao',
                'codigo'   => 'GRUPO_REATIVACAO_NAO_AUTORIZADA',
                'mensagem' => 'Você não tem permissão para reativar grupos.',
            ];
        }

        if ($this->grupoProtegido($slug)) {
            return [
                'sucesso'  => false,
                'tipo'     => 'regra_negocio',
                'codigo'   => 'GRUPO_PROTEGIDO',
                'mensagem' => 'Grupos protegidos do sistema não podem ser reativados.',
            ];
        }

        try {
            $inativosLegados = $this->obterGruposInativosLegados();
            $grupo = $this->obterGruposAdministraveis($inativosLegados)[$slug] ?? null;
            if ($grupo === null) {
                return [
                    'sucesso'  => false,
                    'tipo'     => 'nao_encontrado',
                    'codigo'   => 'GRUPO_NAO_ENCONTRADO',
                    'mensagem' => 'Grupo não encontrado.',
                ];
            }

            if ($grupo['ativo']) {
                return [
                    'sucesso'  => false,
                    'tipo'     => 'regra_negocio',
                    'codigo'   => 'GRUPO_JA_ATIVO',
                    'mensagem' => 'Este grupo já está ativo.',
                ];
            }

            $this->persistirReativacao($slug, $inativosLegados);
            Services::resetSingle('settings');

            return [
                'sucesso'  => true,
                'tipo'     => 'sucesso',
                'codigo'   => 'GRUPO_REATIVADO',
                'mensagem' => 'Grupo reativado com sucesso.',
            ];
        } catch (Throwable $erro) {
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
     * @param array<mixed> $inativosLegados
     */
    private function persistirReativacao(string $slug, array $inativosLegados): void
    {
        if ($this->banco->transDepth !== 0 || ! $this->banco->transBegin()) {
            throw new RuntimeException('Não foi possível iniciar a transação de reativação do grupo.');
        }

        try {
            $restantes = array_filter(
                $inativosLegados,
                static fn (mixed $item): bool => ! is_scalar($item) || trim((string) $item) !== $slug,
            );
            $configuracao = new ConfiguracaoGrupoModel($this->banco);
            if (! $configuracao->atualizarListaInativos($inativosLegados, array_values($restantes))) {
                throw new RuntimeException('Os grupos inativos legados não puderam ser atualizados.');
            }

            $this->auditoria->registrar([
                'modulo'        => 'permissoes',
                'acao'          => 'reativar_grupo',
                'entidade_tipo' => 'grupo',
                'entidade_id'   => $this->identificadorParaAuditoria($slug),
                'descricao'     => 'Situação do grupo alterada de inativo para ativo.',
                'resultado'     => 'concluida',
            ]);

            if (! $this->banco->transStatus() || ! $this->banco->transCommit()) {
                throw new RuntimeException('Falha ao confirmar a transação de reativação do grupo.');
            }
        } catch (Throwable $erro) {
            $this->banco->transRollback();
            $this->banco->resetTransStatus();
            throw $erro;
        }
    }

    /**
     * @param array<mixed> $inativosLegados
     * @return array<string, array{nome: string, descricao: string, ativo: bool}>
     */
    private function obterGruposAdministraveis(array $inativosLegados): array
    {
        $definidos = setting('AuthGroups.groups');
        $inativos = [];
        foreach ($inativosLegados as $item) {
            if (is_scalar($item)) {
                $inativos[trim((string) $item)] = true;
            }
        }

        $grupos = [];
        foreach (is_array($definidos) ? $definidos : [] as $identificador => $grupo) {
            if (! is_array($grupo)) {
                throw new UnexpectedValueException('Configuração de grupo inválida.');
            }

            $grupos[$identificador] = [
                'nome'      => (string) ($grupo['title'] ?? $identificador),
                'descricao' => (string) ($grupo['description'] ?? ''),
                // Grupo protegido é sempre ativo, mesmo que conste na lista de inativos.
                'ativo'     => $this->grupoProtegido((string) $identificador) || ! isset($inativos[$identificador]),
            ];
        }

        return $grupos;
    }

    private function grupoProtegido(string $identificador): bool
    {
        return in_array($identificador, [...self::GRUPOS_PROTEGIDOS, config(AuthGroups::class)->defaultGroup], true);
    }

    /** @return array<mixed> */
    private function obterGruposInativosLegados(): array
    {
        $inativos = setting('AuthGroups.gruposInativos');

        return is_array($inativos) ? $inativos : [];
    }

    /**
     * Retorna a lista de permissões de um grupo a partir do seu identificador
     *
     * @return list<string>
     */
    private function obterPermissoesDoGrupo(string $identificador): array
    {
        $matriz = setting('AuthGroups.matrix');
        if (!is_array($matriz)) {
            return [];
        }
        $grupoPermissoes = $matriz[$identificador] ?? [];
        return is_array($grupoPermissoes)
            ? array_values(array_filter($grupoPermissoes, 'is_string'))
            : [];
    }
}
