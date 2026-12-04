<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Traits\RespostaAdministrativaTrait;
use App\Exceptions\IdentificadorGrupoInvalidoException;
use App\Services\PermissaoService;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use Throwable;

/**
 * Tela de Grupos e permissões (listagem server-side e formulário de criação de grupo).
 *
 * A rota exige `session` e `permission:acessos.administrar`.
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

        return view('permissao/index', [
            'situacao'          => $situacao,
            'urlListar'         => url_to('permissoes.grupos.listar'),
            'urlReativar'       => url_to('permissoes.grupos.reativar', '999999999'),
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

        $categorias = $this->permissaoService->listarPermissoesPorCategoria(auth()->user());

        return view('permissao/criar_grupo', [
            'categoriasPermissoes'   => $categorias,
            'permissoesSelecionadas' => array_values(array_filter($selecionadas, 'is_string')),
            'errosCampos'            => session('errors') ?? [],
            'urlSalvar'              => url_to('permissoes.grupos.salvar'),
            'urlVoltar'              => url_to('permissoes.index'),
            'versaoCss'              => $this->versaoAsset('assets/css/permissao/formulario_grupo.css'),
            'versaoJs'               => $this->versaoAsset('assets/js/permissao/formulario_grupo.js'),
        ]);
    }

    public function salvarGrupo(): RedirectResponse
    {
        $resultado = $this->permissaoService->salvarGrupo([
            'nome'       => $this->request->getPost('nome'),
            'descricao'  => $this->request->getPost('descricao'),
            'permissoes' => $this->request->getPost('permissoes'),
        ]);

        if (! $resultado['sucesso']) {
            return redirect()->route('permissoes.grupos.novo')
                ->withInput()
                ->with('errors', $resultado['erros'] ?? [])
                ->with('error', $resultado['mensagem']);
        }

        return redirect()->route('permissoes.index')->with('success', $resultado['mensagem']);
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
     * Reativa um grupo previamente inativado.
     */
    public function reativarGrupo(string $identificador): ResponseInterface
    {
        $slug   = trim(rawurldecode($identificador));
        $regras = ['identificador' => 'required|string|max_length[255]|regex_match[/\A[a-zA-Z0-9._-]+\z/]'];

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

        if (! $operador->can('acessos.administrar')) {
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
