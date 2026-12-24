<?php

namespace App\Controllers;

use App\Services\RedefinirSenhaService;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use App\Services\ConfirmacaoAdministrativaService;
use Config\ConfirmacaoAdministrativa;

class RedefinirSenhaController extends BaseController
{
    private const AUTORIZACAO_REDEFINICAO = 'autorizacaoRedefinicaoSenha';

    private RedefinirSenhaService $redefinirSenhaService;

    private ConfirmacaoAdministrativaService $confirmacaoAdminService;

    public function __construct()
    {
        /** @var RedefinirSenhaService $redefinirSenhaService */
        $redefinirSenhaService       = service('redefinirSenhaService');
        $this->redefinirSenhaService = $redefinirSenhaService;

        $confirmacaoAdminService    = service('confirmacaoAdministrativaService');
        $this->confirmacaoAdminService = $confirmacaoAdminService;
    }

    public function solicitarPeloAdmin(int $usuarioId): ResponseInterface
    {
        if ($usuarioId < 1) {
            return $this->responderJson([
                'sucesso'   => false,
                'tipo'      => 'validacao',
                'codigo'    => 'ALVO_INVALIDO',
                'mensagem'  => 'Conta destinatária inválida.',
            ], 422);
        }

        $operador = auth()->user();

        if (
            $operador instanceof User
            && $operador->inGroup('superadmin')
            && $usuarioId === (int) $operador->id
        ) {
            return $this->responderJson([
                'sucesso'  => false,
                'tipo'     => 'regra_negocio',
                'codigo'   => 'SUPERADMIN_REDEFINICAO_PROPRIA_CONTA',
                'mensagem' => 'Você não pode solicitar a redefinição de senha da própria conta de superadministrador. Para alterar sua senha, acesse Meu Perfil.',
            ], 422);
        }

        $senhaAdmin = (string) $this->request->getPost('senha_admin');

        $confirmacao = $this->confirmacaoAdminService->confirmar(
            'redefinir_senha',
            $usuarioId,
            $senhaAdmin
        );

        if (! $confirmacao instanceof User) {
            $codigo = (string) ($confirmacao['codigo'] ?? '');
            $status = config(ConfirmacaoAdministrativa::class)->statusDaRecusa($codigo) ?? 422;

            return $this->responderJson($confirmacao, $status);
        }

        $resultado = $this->redefinirSenhaService->solicitarRedefinicaoAdministrativa($usuarioId);

        if (! $resultado['sucesso']) {
            $status = match ($resultado['codigo'] ?? '') {
                'LIMITE_SOLICITACOES_EXCEDIDO' => 429,
                'FALHA_ENVIO_EMAIL'            => 502,
                'FALHA_GERACAO_SOLICITACAO'    => 500,
                default                        => 422,
            };

            return $this->responderJson($resultado, $status);
        }

        return $this->responderJson($resultado, 200);
    }

    /** @param array<string, mixed> $dados */
    private function responderJson(array $dados, int $status = 200): ResponseInterface
    {
        $dados['csrf'] = [
            'nome' => csrf_token(),
            'hash' => csrf_hash(),
        ];

        return $this->response->setStatusCode($status)->setJSON($dados);
    }

    public function solicitar(): string
    {
        return view('redefinirsenha/solicitar', ['rotaEnvio' => 'enviar-redefinicao']);
    }

    public function enviar(): RedirectResponse
    {
        if (! $this->validate(['email' => 'required|valid_email'])) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $this->redefinirSenhaService->solicitarRedefinicao((string) $this->request->getPost('email'));

        return redirect()->route('confirmacao-redefinicao');
    }

    public function confirmacao(): string
    {
        return view('redefinirsenha/solicitacao_recebida');
    }

    public function verificar(): RedirectResponse
    {
        $resultado = $this->redefinirSenhaService->validarTokenRedefinicao(
            $this->request->getGet('token')
        );

        if (! $resultado['sucesso']) {
            return redirect()
                ->route('solicitar-redefinicao')
                ->with('error', 'Não foi possível concluir a redefinição de senha. Solicite um novo link.');
        }

        /** @var \CodeIgniter\Shield\Entities\User $usuario */
        $usuario = $resultado['usuario'];
        session()->setTempdata(
            self::AUTORIZACAO_REDEFINICAO,
            ['usuario_id' => (int) $usuario->id, 'versao_sessao' => (int) $usuario->versao_sessao],
            setting('Auth.magicLinkLifetime')
        );

        return redirect()->to(site_url('reset-password'));
    }

    public function redefinir(): string|RedirectResponse
    {
        if ($this->buscarUsuarioRedefinicao() === null) {
            $this->removerAutorizacaoTemporaria();

            return redirect()->route('solicitar-redefinicao');
        }

        return view('redefinirsenha/redefinir');
    }

    public function cancelar(): RedirectResponse
    {
        if (session()->getTempdata(self::AUTORIZACAO_REDEFINICAO) === null) {
            return redirect()->to(site_url('/'));
        }

        $this->removerAutorizacaoTemporaria();

        return redirect()->route('login');
    }

    public function atualizar(): RedirectResponse
    {
        $usuario = $this->buscarUsuarioRedefinicao();

        if ($usuario === null) {
            $this->removerAutorizacaoTemporaria();

            return redirect()
                ->route('solicitar-redefinicao')
                ->with('error', 'Não foi possível concluir a redefinição de senha. Solicite um novo link.');
        }

        $resultado = $this->redefinirSenhaService->redefinir(
            $usuario,
            (string) $this->request->getPost('senha-nova'),
            (string) $this->request->getPost('confirmar-senha-nova')
        );

        if (!$resultado['sucesso']) {
            return redirect()->back()->with('error', $resultado['mensagem']);
        }

        $this->removerAutorizacaoTemporaria();

        return redirect()
            ->route('login')
            ->with('success', 'Senha redefinida com sucesso. Acesse com sua nova senha.');
    }

    public function atualizarPeloPerfil(): ResponseInterface
    {
        $usuario = auth()->user();

        if ($usuario === null || (int) $usuario->active !== 1) {
            $mensagemContaInativa = 'Sua conta está inativa e sua sessão foi encerrada. '
                . 'Entre em contato com o administrador para reativação do acesso.';

            auth()->logout();
            session()->setFlashdata('error', $mensagemContaInativa);

            return $this->responderPerfil([
                'sucesso' => false,
                'tipo' => 'permissao',
                'codigo' => 'USUARIO_INDISPONIVEL',
                'mensagem' => $mensagemContaInativa,
                'redirecionamento' => url_to('login'),
            ], 403, true);
        }

        $resultado = $this->redefinirSenhaService->alterarPeloPerfil(
            $usuario,
            (string) $this->request->getPost('senha-atual'),
            (string) $this->request->getPost('senha-nova'),
            (string) $this->request->getPost('confirmar-senha-nova')
        );

        if (!$resultado['sucesso']) {
            return $this->responderPerfil($resultado, $resultado['tipo'] === 'inesperado' ? 500 : 422);
        }

        auth()->logout();

        session()->setFlashdata('success', 'Senha alterada com sucesso. Acesse com sua nova senha.');

        return $this->responderPerfil(
            $resultado + ['redirecionamento' => url_to('login')],
            200,
            true
        );
    }

    /** @param array<string, mixed> $resultado */
    private function responderPerfil(
        array $resultado,
        int $status = 200,
        bool $sessaoEncerrada = false
    ): ResponseInterface {
        if (! $sessaoEncerrada) {
            $resultado['csrf'] = ['nome' => csrf_token(), 'hash' => csrf_hash()];
        }

        return $this->response->setStatusCode($status)->setJSON($resultado);
    }

    private function buscarUsuarioRedefinicao(): ?User
    {
        $autorizacao = session()->getTempdata(self::AUTORIZACAO_REDEFINICAO);
        $usuarioId = $autorizacao['usuario_id'] ?? null;
        $versao = $autorizacao['versao_sessao'] ?? null;

        if (! is_int($usuarioId) || $usuarioId < 1 || ! is_int($versao) || $versao < 1) {
            return null;
        }

        /** @var UserModel $modeloUsuario */
        $modeloUsuario = model(UserModel::class);

        $usuario = $modeloUsuario->findById($usuarioId);

        if ($usuario === null || (int) $usuario->active !== 1 || (int) $usuario->versao_sessao !== $versao) {
            return null;
        }

        return $usuario;
    }

    private function removerAutorizacaoTemporaria(): void
    {
        session()->removeTempdata(self::AUTORIZACAO_REDEFINICAO);
    }
}
