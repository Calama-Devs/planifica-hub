<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\PermissaoService;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use Throwable;

/**
 * Tela de Grupos e permissões (listagem server-side e formulários de criação/edição de grupo).
 *
 * As rotas administrativas exigem `session` e permissão `acessos.administrar`.
 */
class PermissaoController extends BaseController
{
    private PermissaoService $permissaoService;

    public function __construct()
    {
        $this->permissaoService = service('permissaoService');
    }

    public function index(): string
    {
        return view('permissao/index', [
            'urlListar'         => url_to('permissoes.grupos.listar'),
            'destinoCriarGrupo' => url_to('permissoes.grupos.novo'),
            'versaoCss'         => $this->versaoAsset('assets/css/permissao/index.css'),
            'versaoJs'          => $this->versaoAsset('assets/js/permissao/index.js'),
        ]);
    }

    public function criarGrupo(): string
    {
        $selecionadas = old('permissoes');
        if (! is_array($selecionadas)) {
            $selecionadas = [];
        }

        return view('permissao/criar_grupo', [
            'categoriasPermissoes'   => $this->categoriasParaFormulario(),
            'permissoesSelecionadas' => array_values(array_filter($selecionadas, 'is_string')),
            'errosCampos'            => session('errors') ?? [],
            'urlSalvar'              => url_to('permissoes.grupos.salvar'),
            'urlVoltar'              => url_to('permissoes.index'),
            'versaoCss'              => $this->versaoAsset('assets/css/permissao/formulario_grupo.css'),
            'versaoJs'               => $this->versaoAsset('assets/js/permissao/formulario_grupo.js'),
        ]);
    }

    public function editarGrupo(string $identificador): string
    {
        $slug = rawurlencode($identificador);

        return view('permissao/editar_grupo', [
            'identificadorGrupo'     => $identificador,
            'modoEdicao'             => true,
            'rotuloBotaoSalvar'      => 'Salvar alterações',
            'categoriasPermissoes'   => $this->categoriasParaFormulario(),
            'permissoesSelecionadas' => [],
            'errosCampos'            => [],
            'urlConsultar'           => site_url('admin/permissoes/grupos/' . $slug),
            'urlSalvar'              => site_url('admin/permissoes/grupos/' . $slug),
            'metodoSalvar'           => 'POST',
            'urlVoltar'              => url_to('permissoes.index'),
            'versaoCss'              => $this->versaoAsset('assets/css/permissao/formulario_grupo.css'),
            'versaoJs'               => $this->versaoAsset('assets/js/permissao/formulario_grupo.js'),
        ]);
    }

    public function salvarGrupo(): RedirectResponse
    {
        $entrada = [
            'nome'       => $this->request->getPost('nome'),
            'descricao'  => $this->request->getPost('descricao'),
            'permissoes' => $this->request->getPost('permissoes'),
        ];

        $erros = $this->validarDadosGrupo($entrada);

        if ($erros !== []) {
            return redirect()->back()
                ->withInput()
                ->with('errors', $erros)
                ->with('error', 'Verifique os campos destacados antes de continuar.');
        }

        // A gravação definitiva no banco pertence à entrega de back-end (PLAN-60/PLAN-62).
        return redirect()->back()
            ->withInput()
            ->with(
                'warning',
                'Os dados foram validados, mas o salvamento de grupos ainda aguarda integração com o servidor.'
            );
    }

    public function consultarGrupo(string $identificador): ResponseInterface
    {
        $operador = $this->obterOperadorAutorizadoJson();
        if ($operador instanceof ResponseInterface) {
            return $operador;
        }

        try {
            $resultado = $this->permissaoService->consultarGrupoParaEdicao($identificador, $operador);
            $status    = match ($resultado['tipo']) {
                'sucesso'        => 200,
                'nao_encontrado' => 404,
                'permissao'      => 403,
                default          => 500,
            };

            return $this->responderJsonComCsrf($resultado, $status);
        } catch (Throwable $erro) {
            log_message('error', 'Falha ao consultar grupo para edição ({tipo}).', [
                'tipo' => $erro::class,
            ]);

            return $this->responderJsonComCsrf([
                'sucesso'  => false,
                'tipo'     => 'inesperado',
                'codigo'   => 'GRUPO_CONSULTA_INDISPONIVEL',
                'mensagem' => 'Não foi possível carregar os dados do grupo. Tente novamente.',
            ], 500);
        }
    }

    public function atualizarGrupo(string $identificador): ResponseInterface
    {
        $operador = $this->obterOperadorAutorizadoJson();
        if ($operador instanceof ResponseInterface) {
            return $operador;
        }

        try {
            $consulta = $this->permissaoService->consultarGrupoParaEdicao($identificador, $operador);
            if (! $consulta['sucesso']) {
                $status = $consulta['tipo'] === 'permissao' ? 403 : 404;

                return $this->responderJsonComCsrf($consulta, $status);
            }

            $dados = $this->extrairPayloadAtualizacao();
            if ($dados === null) {
                return $this->responderJsonComCsrf([
                    'sucesso'  => false,
                    'tipo'     => 'validacao',
                    'codigo'   => 'DADOS_GRUPO_INVALIDOS',
                    'mensagem' => 'Os dados enviados para atualização não são válidos.',
                ], 400);
            }

            $erros = $this->validarDadosGrupo($dados);
            if ($erros !== []) {
                return $this->responderJsonComCsrf([
                    'sucesso'  => false,
                    'tipo'     => 'validacao',
                    'codigo'   => 'DADOS_GRUPO_INVALIDOS',
                    'mensagem' => 'Verifique os campos destacados antes de continuar.',
                    'erros'    => $erros,
                ], 422);
            }

            // A persistência definitiva e auditoria de atualização pertencem à entrega de back-end (PLAN-64).
            return $this->responderJsonComCsrf([
                'sucesso'  => false,
                'tipo'     => 'regra_negocio',
                'codigo'   => 'ATUALIZACAO_GRUPO_PENDENTE_INTEGRACAO',
                'mensagem' => 'Os dados foram validados, mas o salvamento das alterações '
                    . 'ainda aguarda integração com o back-end.',
            ], 409);
        } catch (Throwable $erro) {
            log_message('error', 'Falha ao processar atualização de grupo ({tipo}).', [
                'tipo' => $erro::class,
            ]);

            return $this->responderJsonComCsrf([
                'sucesso'  => false,
                'tipo'     => 'inesperado',
                'codigo'   => 'ATUALIZACAO_GRUPO_INDISPONIVEL',
                'mensagem' => 'Não foi possível atualizar o grupo. Tente novamente.',
            ], 500);
        }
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
        $pesquisa = $this->extrairTermoBusca();
        if ($pesquisa === null) {
            return $this->erroValidacaoListagem();
        }

        $entrada = [
            'draw'     => $this->request->getGet('draw'),
            'start'    => $this->request->getGet('start'),
            'length'   => $this->request->getGet('length'),
            'pesquisa' => $pesquisa,
        ];

        foreach (['draw', 'start', 'length'] as $campo) {
            if ($entrada[$campo] !== null && ! is_string($entrada[$campo])) {
                return $this->erroValidacaoListagem();
            }
        }

        $regras = [
            'draw'     => 'permit_empty|is_natural|less_than_equal_to[999999999]',
            'start'    => 'permit_empty|is_natural|less_than_equal_to[999999999]',
            'length'   => 'permit_empty|is_natural_no_zero|less_than_equal_to[100]',
            'pesquisa' => 'permit_empty|string|max_length[100]',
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

            $listagem = $this->permissaoService->listarGrupos($inicio, $limite, $termo);
            $grupos   = array_map(
                static function (array $grupo): array {
                    $slug              = rawurlencode($grupo['identificador']);
                    $grupo['pode_editar'] = true;
                    $grupo['destinos']    = [
                        'editar'      => site_url('admin/permissoes/grupos/' . $slug . '/editar'),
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
        $searchParam = $this->request->getGet('search');

        if (is_array($searchParam)) {
            if (! array_key_exists('value', $searchParam)) {
                return '';
            }

            return is_string($searchParam['value']) ? $searchParam['value'] : null;
        }

        if (is_string($searchParam)) {
            return $searchParam;
        }

        if ($searchParam !== null) {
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
        return $this->response->setStatusCode(422)->setJSON([
            'sucesso'  => false,
            'tipo'     => 'validacao',
            'codigo'   => 'LISTAGEM_GRUPOS_INVALIDA',
            'mensagem' => 'Parâmetros de listagem inválidos.',
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function categoriasParaFormulario(): array
    {
        return array_merge(
            $this->permissaoService->listarPermissoesPorCategoria(auth()->user()),
            $this->categoriasComplementaresVisuais(),
        );
    }

    /**
     * @param array<string, mixed> $entrada
     *
     * @return array<string, string>
     */
    private function validarDadosGrupo(array $entrada): array
    {
        $nome      = $entrada['nome'] ?? '';
        $descricao = $entrada['descricao'] ?? '';

        if (! is_string($nome)) {
            $nome = '';
        }

        if (! is_string($descricao)) {
            return ['descricao' => 'A descrição informada é inválida.'];
        }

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

        $dados = [
            'nome'      => trim($nome),
            'descricao' => $descricao,
        ];

        $valido = $this->validateData($dados, $regras, $mensagens);
        $erros  = $valido ? [] : $this->validator->getErrors();

        $erroPermissoes = $this->validarPermissoesSelecionadas($entrada['permissoes'] ?? null);
        if ($erroPermissoes !== null) {
            $erros['permissoes'] = $erroPermissoes;
        }

        return $erros;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function extrairPayloadAtualizacao(): ?array
    {
        $corpoBruto = $this->request->getBody();

        if (is_string($corpoBruto) && trim($corpoBruto) !== '') {
            $json = json_decode($corpoBruto, true);
            if (is_array($json)) {
                return $json;
            }

            if (str_contains($this->request->getHeaderLine('Content-Type'), 'application/json')) {
                return null;
            }
        }

        $post = $this->request->getPost();

        return is_array($post) ? $post : null;
    }

    private function obterOperadorAutorizadoJson(): User|ResponseInterface
    {
        $operador = auth()->user();

        if (! $operador instanceof User) {
            return $this->responderJsonComCsrf([
                'sucesso'  => false,
                'tipo'     => 'permissao',
                'codigo'   => 'AUTENTICACAO_NECESSARIA',
                'mensagem' => 'Entre novamente para continuar.',
            ], 401);
        }

        if (! $operador->can('acessos.administrar')) {
            return $this->responderJsonComCsrf([
                'sucesso'  => false,
                'tipo'     => 'permissao',
                'codigo'   => 'ACESSO_NEGADO',
                'mensagem' => 'Você não possui permissão para editar grupos.',
            ], 403);
        }

        return $operador;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function responderJsonComCsrf(array $payload, int $status): ResponseInterface
    {
        $hash                 = csrf_hash();
        $payload['csrf']      = ['nome' => csrf_token(), 'hash' => $hash];
        $payload['csrf_hash'] = $hash;

        return $this->response->setStatusCode($status)
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON($payload);
    }
}
