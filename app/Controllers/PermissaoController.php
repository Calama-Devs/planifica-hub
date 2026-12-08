<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Traits\RespostaAdministrativaTrait;
use App\Exceptions\IdentificadorGrupoInvalidoException;
use App\Services\PermissaoService;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use Throwable;

/**
 * Tela de Grupos e permissões (listagem server-side e formulários de criação e edição de grupo).
 *
 * As rotas exigem `session` e a permissão de cada operação.
 */
class PermissaoController extends BaseController
{
    use RespostaAdministrativaTrait;

    private PermissaoService $permissaoService;

    public function __construct()
    {
        $this->permissaoService = service('permissaoService');
    }

    public function index(): string
    {
        $situacao = $this->request->getGet('situacao') === 'inativos' ? 'inativos' : 'ativos';
        $operador = auth()->user();

        $podeConsultarGrupo     = $operador?->can('grupos.consultar') ?? false;
        $podeCriarGrupo         = $operador?->can('grupos.criar') ?? false;
        $podeEditarGrupo        = $operador?->can('grupos.editar') ?? false;
        $podeDesativarGrupo     = $operador?->can('grupos.desativar') ?? false;
        $podeReativarGrupo      = $operador?->can('grupos.reativar') ?? false;
        $podeAdministrarAcessos = $operador?->can('acessos.administrar') ?? false;

        return view('permissao/index', [
            'situacao'               => $situacao,
            'urlListar'              => url_to('permissoes.grupos.listar'),
            'urlReativar'            => url_to('permissoes.grupos.reativar', '999999999'),
            'destinoCriarGrupo'      => url_to('permissoes.grupos.novo'),
            'podeConsultarGrupo'     => $podeConsultarGrupo,
            'podeCriarGrupo'         => $podeCriarGrupo,
            'podeEditarGrupo'        => $podeEditarGrupo,
            'podeDesativarGrupo'     => $podeDesativarGrupo,
            'podeReativarGrupo'      => $podeReativarGrupo,
            'podeAdministrarAcessos' => $podeAdministrarAcessos,
            'versaoCss'              => $this->versaoAsset('assets/css/permissao/index.css'),
            'versaoJs'               => $this->versaoAsset('assets/js/permissao/index.js'),
        ]);
    }

    public function criarGrupo(): string
    {
        $operador = auth()->user();
        $selecionadas = old('permissoes');
        if (! is_array($selecionadas)) {
            $selecionadas = [];
        }

        $categorias = array_merge(
            $this->permissaoService->listarPermissoesPorCategoria($operador),
            $this->categoriasComplementaresVisuais(),
        );

        return view('permissao/criar_grupo', [
            'categoriasPermissoes'   => $categorias,
            'permissoesSelecionadas' => array_values(array_filter($selecionadas, 'is_string')),
            'errosCampos'            => session('errors') ?? [],
            'urlSalvar'              => url_to('permissoes.grupos.salvar'),
            'urlVoltar'              => url_to($operador?->can('grupos.consultar') ? 'permissoes.index' : 'dashboard'),
            'versaoCss'              => $this->versaoAsset('assets/css/permissao/formulario_grupo.css'),
            'versaoJs'               => $this->versaoAsset('assets/js/permissao/formulario_grupo.js'),
        ]);
    }

    /**
     * Página de edição de grupo. Os dados atuais são carregados pelo JS na rota de consulta,
     * e o envio usa a rota de atualização; as duas repetem a autorização no servidor.
     */
    public function editarGrupo(string $identificador): string
    {
        $slug = trim(rawurldecode($identificador));
        if (preg_match('/\A[a-zA-Z0-9._-]{1,100}\z/', $slug) !== 1) {
            throw PageNotFoundException::forPageNotFound();
        }

        $operador       = auth()->user();
        $slugCodificado = rawurlencode($slug);

        return view('permissao/editar_grupo', [
            'identificadorGrupo'   => $slug,
            'modoEdicao'           => true,
            'rotuloBotaoSalvar'    => 'Salvar alterações',
            'categoriasPermissoes' => $this->permissaoService->listarPermissoesPorCategoria($operador),
            'urlConsultar'         => url_to('permissoes.grupos.consultar', $slugCodificado),
            'urlSalvar'            => url_to('permissoes.grupos.atualizar', $slugCodificado),
            'urlVoltar'            => url_to($operador?->can('grupos.consultar') ? 'permissoes.index' : 'dashboard'),
            'versaoCss'            => $this->versaoAsset('assets/css/permissao/formulario_grupo.css'),
            'versaoJs'             => $this->versaoAsset('assets/js/permissao/formulario_grupo.js'),
        ]);
    }

    public function salvarGrupo(): RedirectResponse
    {
        $regras = [
            'nome'      => 'required|string|min_length[3]|max_length[80]',
            'descricao' => 'permit_empty|string|max_length[255]',
        ];

        $mensagens = [
            'nome' => [
                'required'   => 'Informe o nome do grupo.',
                'min_length' => 'O nome do grupo deve ter pelo menos 3 caracteres.',
                'max_length' => 'O nome do grupo pode ter no máximo 80 caracteres.',
            ],
            'descricao' => [
                'max_length' => 'A descrição pode ter no máximo 255 caracteres.',
            ],
        ];

        $entrada = $this->request->getPost();
        if (is_string($entrada['descricao'] ?? null)) {
            $entrada['descricao'] = str_replace("\r\n", "\n", $entrada['descricao']);
        }
        $valido = $this->validateData($entrada, $regras, $mensagens);
        $erros  = $valido ? [] : $this->validator->getErrors();

        $erroPermissoes = $this->validarPermissoesSelecionadas($this->request->getPost('permissoes'));
        if ($erroPermissoes !== null) {
            $erros['permissoes'] = $erroPermissoes;
        }

        if ($erros !== []) {
            return redirect()->back()
                ->withInput()
                ->with('errors', $erros)
                ->with('error', 'Verifique os campos destacados antes de continuar.');
        }

        // Persistência definitiva no banco será integrada quando a entrega de back-end (PLAN-60) entrar em homolog.
        return redirect()->back()
            ->withInput()
            ->with(
                'warning',
                'Os dados foram validados, mas o salvamento de grupos ainda aguarda integração com o servidor.'
            );
    }

    /**
     * Endpoint JSON server-side para a listagem de grupos.
     *
     * Retorna o envelope padronizado (`sucesso`, `tipo`, `codigo`, `mensagem`) junto às chaves
     * exigidas pelo contrato do DataTables (`draw`, `recordsTotal`, `recordsFiltered`, `data`).
     * Erros retornam 422 (`LISTAGEM_GRUPOS_INVALIDA`) ou 500 (`LISTAGEM_GRUPOS_INDISPONIVEL`).
     */
    public function listarGrupos(): ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'no-store');

        $operador = $this->obterOperadorAutorizado('listar_grupos');
        if ($operador instanceof ResponseInterface) {
            return $operador;
        }

        $pesquisa = $this->extrairTermoBusca();
        if ($pesquisa === null) {
            return $this->erroValidacaoListagem();
        }

        $entrada = [
            'draw'     => $this->request->getGet('draw'),
            'start'    => $this->request->getGet('start'),
            'length'   => $this->request->getGet('length'),
            'pesquisa' => $pesquisa,
            'situacao' => $this->request->getGet('situacao'),
        ];

        foreach (['draw', 'start', 'length', 'situacao'] as $campo) {
            if ($entrada[$campo] !== null && ! is_string($entrada[$campo])) {
                return $this->erroValidacaoListagem();
            }
        }

        $regras = [
            'draw'     => 'permit_empty|is_natural|less_than_equal_to[999999999]',
            'start'    => 'permit_empty|is_natural|less_than_equal_to[999999999]',
            'length'   => 'permit_empty|is_natural_no_zero|less_than_equal_to[100]',
            'pesquisa' => 'permit_empty|string|max_length[100]',
            'situacao' => 'permit_empty|in_list[ativos,inativos]',
        ];

        if (! $this->validateData($entrada, $regras)) {
            return $this->erroValidacaoListagem();
        }

        try {
            $validados = $this->validator->getValidated();
            $draw      = (int) ($validados['draw'] ?? 0);
            $inicio    = (int) ($validados['start'] ?? 0);
            $limite    = (int) ($validados['length'] ?? 10);
            $termo     = trim((string) ($validados['pesquisa'] ?? ''));
            $situacao  = (string) ($validados['situacao'] ?? 'ativos');

            $listagem = $this->permissaoService->listarGrupos($inicio, $limite, $termo, $situacao);
            $grupos   = array_map(
                static function (array $grupo): array {
                    $slug              = rawurlencode($grupo['identificador']);
                    $grupo['destinos'] = [
                        'editar'      => url_to('permissoes.grupos.editar', $slug),
                        'integrantes' => site_url('admin/permissoes/grupos/' . $slug . '/integrantes'),
                    ];

                    return $grupo;
                },
                $listagem['grupos'],
            );

            return $this->response->setJSON([
                'sucesso'         => true,
                'tipo'            => 'sucesso',
                'codigo'          => 'LISTAGEM_GRUPOS_OK',
                'mensagem'        => 'Grupos listados com sucesso.',
                'draw'            => $draw,
                'recordsTotal'    => $listagem['total'],
                'recordsFiltered' => $listagem['filtrados'],
                'data'            => $grupos,
            ]);
        } catch (Throwable $erro) {
            log_message('error', 'Falha ao listar grupos na página de permissões ({tipo}).', [
                'tipo' => $erro::class,
            ]);

            return $this->response->setStatusCode(500)->setJSON([
                'sucesso'  => false,
                'tipo'     => 'inesperado',
                'codigo'   => 'LISTAGEM_GRUPOS_INDISPONIVEL',
                'mensagem' => 'Não foi possível carregar os grupos. Tente novamente.',
            ]);
        }
    }

    public function atualizarGrupo(string $identificador): ResponseInterface
    {
        $dados = $this->request->getJSON(true);
        if (! is_array($dados)) {
            $dados = $this->request->getPost();
        }
        $dados = is_array($dados) ? $dados : [];

        $dados['identificador'] = trim(rawurldecode($identificador));
        $resultado = $this->permissaoService->atualizarGrupo($dados, (int) auth()->id());
        $statusFalha = match ($resultado['tipo']) {
            'permissao'                    => 403,
            'nao_encontrado'               => 404,
            'validacao', 'regra_negocio'   => 422,
            default                        => 500,
        };

        return $this->responderOperacaoAdministrativa($resultado, $statusFalha);
    }

    /**
     * Reativa um grupo previamente inativado.
     */
    public function reativarGrupo(string $identificador): ResponseInterface
    {
        $slug   = trim(rawurldecode($identificador));
        $regras = ['identificador' => 'required|string|max_length[100]|regex_match[/\A[a-zA-Z0-9._-]+\z/]'];

        if (! $this->validateData(['identificador' => $slug], $regras)) {
            return $this->responderOperacaoAdministrativa([
                'sucesso'  => false,
                'tipo'     => 'validacao',
                'codigo'   => 'GRUPO_IDENTIFICADOR_INVALIDO',
                'mensagem' => 'Identificador de grupo inválido.',
            ], 422);
        }

        $resultado = $this->permissaoService->reativarGrupo($slug, (int) auth()->id());

        $statusFalha = match ($resultado['tipo']) {
            'permissao'      => 403,
            'nao_encontrado' => 404,
            'validacao', 'regra_negocio' => 422,
            default          => 500,
        };

        return $this->responderOperacaoAdministrativa($resultado, $statusFalha);
    }

    /**
     * Categorias visuais complementares (sem vínculo com o catálogo do Shield)
     * para compor o protótipo enquanto os demais módulos são integrados.
     *
     * @return list<array{
     *     chave: string,
     *     titulo: string,
     *     icone: string,
     *     somenteVisual: bool,
     *     permissoes: list<array{identificador: string, descricao: string, habilitada: bool}>
     * }>
     */
    private function categoriasComplementaresVisuais(): array
    {
        $item = static fn (string $id, string $desc): array => [
            'identificador' => $id,
            'descricao'     => $desc,
            'habilitada'    => true,
        ];

        return [
            [
                'chave'         => 'modulos_sistemas',
                'titulo'        => 'Módulos e sistemas',
                'icone'         => 'mdi-apps',
                'somenteVisual' => true,
                'permissoes'    => [
                    $item('modulos.rif', 'RIF'),
                    $item('modulos.roboto', 'ROBOTO'),
                    $item('modulos.alunos_pwa', 'ALUNOS-PWA'),
                    $item('modulos.planifica_hub', 'PLANIFICA-HUB'),
                ],
            ],
            [
                'chave'         => 'participantes',
                'titulo'        => 'Participantes',
                'icone'         => 'mdi-account-multiple-outline',
                'somenteVisual' => true,
                'permissoes'    => [
                    $item('participantes.visualizar', 'Visualizar participantes'),
                    $item('participantes.adicionar', 'Adicionar participantes'),
                    $item('participantes.editar', 'Editar participantes'),
                    $item('participantes.remover', 'Remover participantes'),
                ],
            ],
            [
                'chave'         => 'configuracoes',
                'titulo'        => 'Configurações',
                'icone'         => 'mdi-cog-outline',
                'somenteVisual' => true,
                'permissoes'    => [
                    $item('configuracoes.visualizar', 'Visualizar configurações'),
                    $item('configuracoes.gerais', 'Alterar configurações gerais'),
                    $item('configuracoes.integracoes', 'Gerenciar integrações'),
                ],
            ],
            [
                'chave'         => 'code_review',
                'titulo'        => 'Code Review',
                'icone'         => 'mdi-code-tags',
                'somenteVisual' => true,
                'permissoes'    => [
                    $item('codereview.visualizar', 'Visualizar revisões'),
                    $item('codereview.comentar', 'Comentar revisões'),
                    $item('codereview.aprovar', 'Aprovar revisões'),
                ],
            ],
        ];
    }

    private function validarPermissoesSelecionadas(mixed $enviadas): ?string
    {
        if ($enviadas === null) {
            return null;
        }

        if (! is_array($enviadas)) {
            return 'A seleção de permissões informada é inválida.';
        }

        $habilitadas = [];
        foreach ($this->permissaoService->listarPermissoesPorCategoria(auth()->user()) as $categoria) {
            foreach ($categoria['permissoes'] as $permissao) {
                if ($permissao['habilitada']) {
                    $habilitadas[$permissao['identificador']] = true;
                }
            }
        }

        foreach ($enviadas as $item) {
            if (! is_string($item) || ! isset($habilitadas[$item])) {
                return 'Uma ou mais permissões selecionadas não estão disponíveis para o seu perfil.';
            }
        }

        return null;
    }

    private function extrairTermoBusca(): ?string
    {
        $parametroBusca = $this->request->getGet('search');

        if (is_array($parametroBusca)) {
            if (! array_key_exists('value', $parametroBusca) || ! is_string($parametroBusca['value'])) {
                return null;
            }

            if (
                isset($parametroBusca['regex'])
                && ! in_array(
                    $parametroBusca['regex'],
                    ['false', '0', false, 0],
                    true
                )
            ) {
                return null;
            }

            return $parametroBusca['value'];
        }

        if (is_string($parametroBusca)) {
            return $parametroBusca;
        }

        if ($parametroBusca !== null) {
            return null;
        }

        $buscaDireta = $this->request->getGet('search[value]');
        if ($buscaDireta === null) {
            return '';
        }

        return is_string($buscaDireta) ? $buscaDireta : null;
    }

    private function versaoAsset(string $caminhoRelativo): string
    {
        $caminho = FCPATH . $caminhoRelativo;

        if (! is_file($caminho)) {
            return '1';
        }

        $mtime = filemtime($caminho);

        return $mtime !== false ? (string) $mtime : '1';
    }

    private function erroValidacaoListagem(): ResponseInterface
    {
        $this->permissaoService->registrarRecusaConsultaDeGrupos(
            'listar_grupos',
            null,
            'Consulta recusada: parâmetros de listagem inválidos.'
        );

        return $this->response->setStatusCode(422)->setJSON([
            'sucesso'  => false,
            'tipo'     => 'validacao',
            'codigo'   => 'LISTAGEM_GRUPOS_INVALIDA',
            'mensagem' => 'Parâmetros de listagem inválidos.',
        ]);
    }

    public function consultarGrupo(
        string $identificador
    ): ResponseInterface {
        $this->response->setHeader('Cache-Control', 'no-store');

        $operador = $this->obterOperadorAutorizado('consultar_grupo');
        if ($operador instanceof ResponseInterface) {
            return $operador;
        }

        try {
            $grupo = $this->permissaoService->buscarGrupoPorIdentificador($identificador);

            if ($grupo === null) {
                return $this->response->setStatusCode(404)->setJSON([
                    'sucesso'  => false,
                    'tipo'     => 'regra_negocio',
                    'codigo'   => 'GRUPO_NAO_ENCONTRADO',
                    'mensagem' => 'Grupo não encontrado.',
                ]);
            }

            return $this->response->setJSON([
                'sucesso'  => true,
                'tipo'     => 'sucesso',
                'codigo'   => 'CONSULTA_GRUPO_OK',
                'mensagem' => 'Grupo consultado com sucesso.',
                'data'     => $grupo,
            ]);
        } catch (IdentificadorGrupoInvalidoException) {
            return $this->response->setStatusCode(422)->setJSON([
                'sucesso'  => false,
                'tipo'     => 'validacao',
                'codigo'   => 'CONSULTA_GRUPO_INVALIDA',
                'mensagem' => 'Identificador de grupo inválido.',
            ]);
        } catch (Throwable $erro) {
            log_message(
                'error',
                'Falha ao consultar grupo ({tipo}).',
                ['tipo' => $erro::class]
            );

            return $this->response->setStatusCode(500)->setJSON([
                'sucesso'  => false,
                'tipo'     => 'inesperado',
                'codigo'   => 'CONSULTA_GRUPO_INDISPONIVEL',
                'mensagem' => 'Não foi possível consultar o grupo.',
            ]);
        }
    }

    private function obterOperadorAutorizado(string $acao): User|ResponseInterface
    {
        $operador = auth()->user();

        if (! $operador instanceof User) {
            $this->permissaoService->registrarRecusaConsultaDeGrupos(
                $acao,
                null,
                'Consulta recusada: autenticação necessária.'
            );

            return $this->response->setStatusCode(401)->setJSON([
                'sucesso'  => false,
                'tipo'     => 'permissao',
                'codigo'   => 'AUTENTICACAO_NECESSARIA',
                'mensagem' => 'Entre novamente para continuar.',
            ]);
        }

        if (! $operador->can('grupos.consultar')) {
            $this->permissaoService->registrarRecusaConsultaDeGrupos(
                $acao,
                null,
                'Consulta recusada: operador sem permissão.'
            );

            return $this->response->setStatusCode(403)->setJSON([
                'sucesso'  => false,
                'tipo'     => 'permissao',
                'codigo'   => 'GRUPOS_SEM_PERMISSAO',
                'mensagem' => 'Sem permissão para consultar grupos.',
            ]);
        }

        return $operador;
    }
}
