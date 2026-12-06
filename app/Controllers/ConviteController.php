<?php

declare(strict_types=1);

namespace App\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

class ConviteController extends BaseController
{
    public function listar(): ResponseInterface
    {
        $pesquisaGet = $this->request->getGet('pesquisa');
        $searchParam = $this->request->getGet('search');
        $pesquisa    = '';

        if ($pesquisaGet !== null) {
            if (! is_string($pesquisaGet)) {
                return $this->erroValidacaoListagem();
            }
            $pesquisa = $pesquisaGet;
        } elseif (is_array($searchParam) && array_key_exists('value', $searchParam)) {
            if (! is_string($searchParam['value'])) {
                return $this->erroValidacaoListagem();
            }
            $pesquisa = $searchParam['value'];
        } elseif ($searchParam !== null) {
            return $this->erroValidacaoListagem();
        }

        $entrada = [
            'draw'     => $this->request->getGet('draw'),
            'start'    => $this->request->getGet('start'),
            'length'   => $this->request->getGet('length'),
            'situacao' => $this->request->getGet('situacao'),
            'pesquisa' => $pesquisa,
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
            'situacao' => 'permit_empty|string|in_list[pendente,expirado,consumido]',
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
            $situacao  = isset($validados['situacao']) && $validados['situacao'] !== ''
                ? (string) $validados['situacao']
                : '';
            $termo     = trim((string) ($validados['pesquisa'] ?? ''));

            $listagem = service('conviteService')->listarConvites($inicio, $limite, $termo, $situacao);

            return $this->response->setJSON([
                'draw'            => $draw,
                'recordsTotal'    => $listagem['total'],
                'recordsFiltered' => $listagem['filtrados'],
                'data'            => $listagem['convites'],
            ]);
        } catch (Throwable $erro) {
            log_message('error', 'Falha ao listar convites ({tipo}).', ['tipo' => $erro::class]);

            return $this->response->setStatusCode(500)->setJSON([
                'sucesso'  => false,
                'tipo'     => 'inesperado',
                'codigo'   => 'LISTAGEM_CONVITES_INDISPONIVEL',
                'mensagem' => 'Não foi possível carregar os convites. Tente novamente.',
            ]);
        }
    }

    public function reenviar(string $id): ResponseInterface
    {
        $conviteId = (int) $id;

        if ($conviteId <= 0) {
            return $this->responder([
                'sucesso'  => false,
                'tipo'     => 'validacao',
                'codigo'   => 'CONVITE_ID_INVALIDO',
                'mensagem' => 'Identificador de convite inválido.',
            ], 422);
        }

        $resultado  = service('conviteService')->reenviarConvite($conviteId);
        $statusHttp = $resultado['sucesso'] ? 200 : match ($resultado['tipo']) {
            'permissao'      => 403,
            'nao_encontrado' => 404,
            'inesperado'     => 500,
            default          => 422,
        };

        return $this->responder($resultado, $statusHttp);
    }

    public function index(): string
    {
        $token = $this->request->getGet('token');
        $resultado = service('conviteService')->validarConvite(is_string($token) ? $token : null);
        return view('finalizar_cadastro/index', [
            'estado'       => $resultado['estado'],
            'mensagem'     => $resultado['mensagem'],
            'dadosConvite' => $resultado['dados'],
        ]);
    }

    public function concluir(): RedirectResponse
    {
        $usuarios = model(\App\Models\UsuarioAutenticacaoModel::class);
        $senhas = new \CodeIgniter\Shield\Validation\ValidationRules();
        $dados = $this->request->getPost(['token', 'nome_completo', 'password', 'password_confirm']);
        if (is_string($dados['nome_completo'])) {
            $dados['nome_completo'] = trim($dados['nome_completo']);
        }
        $regras = $usuarios->getValidationRules(['only' => ['nome_completo']]);
        $regras += [
            'token' => 'required|regex_match[/^[a-zA-Z0-9_-]{8,128}$/]',
            'password' => $senhas->getPasswordRules(),
            'password_confirm' => $senhas->getPasswordConfirmRules(),
        ];
        if (
            ! $this->validateData($dados, $regras, $usuarios->getValidationMessages() + [
            'password_confirm' => ['matches' => 'As senhas informadas não correspondem.'],
            ])
        ) {
            $nomeCompleto = $dados['nome_completo'] ?? '';
            $this->request->setGlobal('post', [
                'nome_completo' => is_string($nomeCompleto) ? $nomeCompleto : '',
            ]);

            return redirect()->back()
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }
        $dados = $this->validator->getValidated();
        $resultado = service('conviteService')->concluirCadastro($dados);
        if ($resultado['sucesso']) {
            return redirect()->route('login')->with('success', $resultado['mensagem']);
        }

        $this->request->setGlobal('post', ['nome_completo' => $dados['nome_completo']]);

        return redirect()->to(url_to('finalizar_cadastro') . '?token=' . urlencode($dados['token']))
            ->withInput()
            ->with('error', $resultado['mensagem']);
    }

    public function emitir(): ResponseInterface
    {
        $grupos = $this->request->getPost('grupos');
        $email  = trim((string) $this->request->getPost('email'));
        $convites = model(\App\Models\ConviteModel::class);

        if (
            (! is_null($grupos) && ! is_array($grupos))
            || ! $this->validateData(
                ['email' => $email],
                $convites->getValidationRules(['only' => ['email']]),
                $convites->getValidationMessages()
            )
        ) {
            return $this->responder([
                'sucesso'  => false,
                'tipo'     => 'validacao',
                'codigo'   => 'CONVITE_DADOS_INVALIDOS',
                'mensagem' => 'Verifique os dados informados.',
            ], 422);
        }

        $resultado = service('conviteService')->emitirConvite(
            $this->validator->getValidated()['email'],
            is_array($grupos) ? $grupos : []
        );

        $statusHttp = $resultado['sucesso'] ? 201 : match ($resultado['tipo']) {
            'permissao' => 403,
            'inesperado' => 500,
            default => 422,
        };

        return $this->responder($resultado, $statusHttp);
    }

    private function erroValidacaoListagem(): ResponseInterface
    {
        return $this->response->setStatusCode(422)->setJSON([
            'sucesso'  => false,
            'tipo'     => 'validacao',
            'codigo'   => 'LISTAGEM_CONVITES_INVALIDA',
            'mensagem' => 'Parâmetros de listagem inválidos.',
        ]);
    }

    /** @param array<string, mixed> $resultado */
    private function responder(array $resultado, int $statusHttp): ResponseInterface
    {
        $resultado['csrf'] = [
            'nome' => csrf_token(),
            'hash' => csrf_hash(),
        ];

        return $this->response->setStatusCode($statusHttp)->setJSON($resultado);
    }
}
