<?php

namespace App\Services;

use App\Models\IdentidadeRecuperacaoModel;
use CodeIgniter\Shield\Authentication\Authenticators\Session;
use CodeIgniter\Shield\Authentication\Passwords;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\I18n\Time;
use CodeIgniter\Throttle\Throttler;
use RuntimeException;
use Throwable;

class RedefinirSenhaService
{
    public const LIMITE_SOLICITACOES_POR_ALVO = 1;
    private const JANELA_SOLICITACOES_ALVO_SEGUNDOS = 180;

    private IdentidadeRecuperacaoModel $modeloIdentidade;

    private AuditoriaService $auditoria;

    private Throttler $limitador;

    public function __construct(
        ?IdentidadeRecuperacaoModel $modeloIdentidade = null,
        ?AuditoriaService $auditoria = null,
        ?Throttler $limitador = null
    ) {
        $this->modeloIdentidade = $modeloIdentidade ?? model(IdentidadeRecuperacaoModel::class);
        $this->auditoria        = $auditoria ?? new AuditoriaService();
        $this->limitador        = $limitador ?? service('throttler');
    }

    /**
     * @return array{sucesso: bool, tipo: string, codigo: string, mensagem: string}
     */
    public function alterarPeloPerfil(
        User $usuario,
        string $senhaAtual,
        string $senhaNova,
        string $confirmacao
    ): array {
        if ($senhaAtual === '') {
            return $this->erro('validacao', 'SENHA_ATUAL_OBRIGATORIA', 'Informe sua senha atual.');
        }

        try {
            $identidade = $this->modeloIdentidade->getIdentityByType(
                $usuario,
                Session::ID_TYPE_EMAIL_PASSWORD
            );

            if ($identidade === null || ! is_string($identidade->secret2)) {
                log_message(
                    'error',
                    '[RedefinirSenhaService::alterarPeloPerfil] Usuário {id} não possui identidade email_password.',
                    ['id' => $usuario->id]
                );

                return $this->erro(
                    'regra_negocio',
                    'IDENTIDADE_NAO_ENCONTRADA',
                    'Não foi possível alterar a senha desta conta.'
                );
            }

            /** @var Passwords $senhas */
            $senhas = service('passwords');

            if (!$senhas->verify($senhaAtual, $identidade->secret2)) {
                return $this->erro(
                    'validacao',
                    'SENHA_ATUAL_INCORRETA',
                    'A senha atual informada está incorreta.'
                );
            }
        } catch (Throwable $erro) {
            log_message(
                'error',
                '[RedefinirSenhaService::alterarPeloPerfil] Erro ao validar senha do usuário {id}: {erro}',
                ['id' => $usuario->id, 'erro' => $erro->getMessage()]
            );

            return $this->erro(
                'inesperado',
                'ERRO_AO_VALIDAR_SENHA_ATUAL',
                'Ocorreu um erro ao validar sua senha atual. Tente novamente.'
            );
        }

        return $this->gravarNovaSenha($usuario, $senhaNova, $confirmacao, [
            'modulo'        => 'perfil',
            'acao'          => 'alterar_senha',
            'entidade_tipo' => 'conta',
            'entidade_id'   => (string) $usuario->id,
            'descricao'     => 'Senha alterada pelo próprio usuário na área Meu Perfil.',
            'resultado'     => 'concluida',
        ]);
    }

    public function solicitarRedefinicao(string $email): void
    {
        try {
            /** @var UserModel $modeloUsuario */
            $modeloUsuario = model(UserModel::class);
            $usuario       = $modeloUsuario->findByCredentials(['email' => $email]);

            if (! $this->contaElegivelParaRedefinicao($usuario)) {
                return;
            }

            // Fluxo público: sem sessão, o responsável fica nulo e a conta é identificada em entidade_id.
            $this->gerarTokenEEnviarEmail($usuario, [
                'modulo'        => 'autenticacao',
                'acao'          => 'solicitar_redefinicao_senha',
                'entidade_tipo' => 'conta',
                'entidade_id'   => (string) $usuario->id,
                'descricao'     => 'Link de redefinição de senha gerado na recuperação de senha '
                    . 'para envio ao e-mail cadastrado.',
                'resultado'     => 'concluida',
            ]);
        } catch (Throwable $erro) {
            log_message(
                'error',
                '[RedefinirSenhaService::solicitarRedefinicao] Erro inesperado: {erro}',
                ['erro' => $erro->getMessage()]
            );
        }
    }

    /**
     * Solicita o envio de link de redefinição para uma conta alvo por iniciativa de um operador autorizado.
     *
     * @return array{sucesso: bool, tipo: string, codigo: string, mensagem: string, espera_segundos?: int}
     */
    public function solicitarRedefinicaoAdministrativa(int $usuarioAlvoId): array
    {
        $modeloUsuario = model(UserModel::class);
        $alvo          = $modeloUsuario->findById($usuarioAlvoId);

        if (! $this->contaElegivelParaRedefinicao($alvo)) {
            $this->registrarAuditoriaAdministrativa(
                $usuarioAlvoId,
                'recusada',
                'Solicitação administrativa de redefinição de senha recusada: conta inexistente, inativa ou bloqueada.'
            );

            return $this->erro(
                'regra_negocio',
                'CONTA_INELEGIVEL',
                'Esta conta não está elegível para receber redefinição de senha no momento.'
            );
        }

        /** @var User $alvo */
        $chaveLimiteAlvo = 'redefinicao_senha_admin_alvo_' . (int) $alvo->id;
        $permitido       = $this->limitador->check(
            $chaveLimiteAlvo,
            self::LIMITE_SOLICITACOES_POR_ALVO,
            self::JANELA_SOLICITACOES_ALVO_SEGUNDOS
        );

        if (! $permitido) {
            $espera = max(1, $this->limitador->getTokenTime());

            $this->registrarAuditoriaAdministrativa(
                (int) $alvo->id,
                'recusada',
                'Solicitação administrativa de redefinição de senha bloqueada por excesso de pedidos para a conta.'
            );

            return $this->erro(
                'regra_negocio',
                'LIMITE_SOLICITACOES_EXCEDIDO',
                'Já existe uma solicitação recente para esta conta. Aguarde '
                    . trim($this->formatarEspera($espera))
                    . ' antes de enviar novamente.'
            ) + ['espera_segundos' => $espera];
        }

        // O evento de sucesso é gravado na mesma transação do token; a falha de envio já gera o próprio evento.
        $resultadoEnvio = $this->gerarTokenEEnviarEmail($alvo, [
            'modulo'        => 'contas',
            'acao'          => 'solicitar_redefinicao_senha_admin',
            'entidade_tipo' => 'conta',
            'entidade_id'   => (string) $alvo->id,
            'descricao'     => 'Solicitação administrativa de redefinição de senha registrada '
                . 'e link gerado para envio ao e-mail cadastrado.',
            'resultado'     => 'concluida',
        ]);

        if (! $resultadoEnvio['sucesso']) {
            // Libera o limite do alvo se o transporte falhou para não penalizar o operador por indisponibilidade SMTP
            $this->limitador->remove($chaveLimiteAlvo);

            if ($resultadoEnvio['codigo'] === 'FALHA_GERACAO_SOLICITACAO') {
                $this->registrarAuditoriaAdministrativa(
                    (int) $alvo->id,
                    'erro',
                    'Solicitação administrativa de redefinição de senha falhou ao gerar o token.'
                );
            }

            return $resultadoEnvio;
        }

        return [
            'sucesso'   => true,
            'tipo'      => 'sucesso',
            'codigo'    => 'SOLICITACAO_ENVIADA',
            'mensagem'  => 'Solicitação registrada. Um link temporário foi enviado ao e-mail cadastrado da conta.'
        ];
    }

    /**
     * Verifica se a conta existe, está ativa, não possui bloqueio administrativo e tem identidade email_password.
     */
    private function contaElegivelParaRedefinicao(?User $usuario): bool
    {
        if ($usuario === null || (int) $usuario->active !== 1 || (int) $usuario->versao_sessao < 1) {
            return false;
        }

        if ($usuario->isBanned()) {
            return false;
        }

        $identidade = $this->modeloIdentidade->getIdentityByType(
            $usuario,
            Session::ID_TYPE_EMAIL_PASSWORD
        );

        if ($identidade === null || ! is_string($identidade->secret2) || $identidade->secret2 === '') {
            return false;
        }

        $email = $usuario->email;

        return is_string($email) && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
    /**
     * Grava o token de uso único e o evento numa transação e só envia o e-mail depois do commit,
     * para não segurar a transação durante o SMTP. Se a auditoria falhar, nada é enviado. Se o
     * envio falhar, o token é invalidado numa nova transação com um evento `erro`.
     *
     * @param array<string, string> $eventoAuditoria Evento `concluida` da solicitação.
     *
     * @return array{sucesso: bool, tipo: string, codigo: string, mensagem: string}
     */
    private function gerarTokenEEnviarEmail(User $usuario, array $eventoAuditoria): array
    {
        try {
            [$identidadeId, $token] = $this->gravarTokenAuditado($usuario, $eventoAuditoria);
        } catch (Throwable $erro) {
            log_message(
                'error',
                '[RedefinirSenhaService::gerarTokenEEnviarEmail] Falha ao gerar o token do usuário {id} ({tipo}).',
                ['id' => $usuario->id, 'tipo' => $erro::class]
            );

            return $this->erro(
                'inesperado',
                'FALHA_GERACAO_SOLICITACAO',
                'Não foi possível gerar a solicitação de redefinição de senha.'
            );
        }

        try {
            $enviado = $this->enviarEmailRedefinicao($usuario, $token);
        } catch (Throwable $erro) {
            $enviado = false;
            log_message(
                'error',
                '[RedefinirSenhaService::gerarTokenEEnviarEmail] Exceção no envio para o usuário {id} ({tipo}).',
                ['id' => $usuario->id, 'tipo' => $erro::class]
            );
        }

        if (! $enviado) {
            $this->invalidarTokenNaoEnviado($identidadeId, $eventoAuditoria);

            return $this->erro(
                'inesperado',
                'FALHA_ENVIO_EMAIL',
                'Não foi possível enviar o e-mail de redefinição no momento. Tente novamente mais tarde.'
            );
        }

        return [
            'sucesso'  => true,
            'tipo'     => 'sucesso',
            'codigo'   => 'EMAIL_ENVIADO',
            'mensagem' => 'E-mail de redefinição enviado.',
        ];
    }

    /**
     * Substitui os tokens anteriores pelo novo e grava o evento `concluida` na mesma transação.
     *
     * @param array<string, string> $eventoAuditoria
     *
     * @return array{0: int, 1: string} Identificador da identidade e token gerado.
     */
    private function gravarTokenAuditado(User $usuario, array $eventoAuditoria): array
    {
        $banco = db_connect();
        $profundidade = $banco->transDepth;

        if (! $banco->transBegin()) {
            throw new RuntimeException('Não foi possível iniciar a transação.');
        }

        try {
            $this->modeloIdentidade->deleteIdentitiesByType($usuario, IdentidadeRecuperacaoModel::TIPO_TOKEN);

            helper('text');
            $token = random_string('crypto', 20);

            $identidadeId = $this->modeloIdentidade->insert([
                'user_id' => $usuario->id,
                'type'    => IdentidadeRecuperacaoModel::TIPO_TOKEN,
                'secret'  => $token,
                'extra'   => (string) $usuario->versao_sessao,
                'expires' => Time::now()->addSeconds(setting('Auth.magicLinkLifetime')),
            ]);

            if ($identidadeId === false) {
                throw new RuntimeException('O token de redefinição não foi gravado.');
            }

            $this->auditoria->registrar($eventoAuditoria);

            if ($banco->transStatus() === false || ! $banco->transCommit()) {
                throw new RuntimeException('Falha na transação do token de redefinição.');
            }
        } catch (Throwable $erro) {
            if ($banco->transDepth > $profundidade) {
                $banco->transRollback();
            }
            if ($profundidade === 0) {
                $banco->resetTransStatus();
            }
            throw $erro;
        }

        return [(int) $identidadeId, $token];
    }

    /**
     * Compensa o envio que falhou: o link que não chegou ao usuário deixa de valer, com evento `erro`.
     * Uma falha aqui só vai para o log; o token restante expira sozinho e não foi entregue a ninguém.
     *
     * @param array<string, string> $eventoAuditoria Evento da solicitação, usado para módulo, ação e entidade.
     */
    private function invalidarTokenNaoEnviado(int $identidadeId, array $eventoAuditoria): void
    {
        $banco = db_connect();
        $profundidade = $banco->transDepth;

        try {
            if (! $banco->transBegin()) {
                throw new RuntimeException('Não foi possível iniciar a transação.');
            }

            if (! $this->modeloIdentidade->consumirToken($identidadeId)) {
                throw new RuntimeException('O token não enviado não foi invalidado.');
            }

            $this->auditoria->registrar([
                'modulo'        => $eventoAuditoria['modulo'],
                'acao'          => $eventoAuditoria['acao'],
                'entidade_tipo' => $eventoAuditoria['entidade_tipo'],
                'entidade_id'   => $eventoAuditoria['entidade_id'],
                'descricao'     => 'Falha ao enviar o e-mail de redefinição de senha; o link gerado foi invalidado.',
                'resultado'     => 'erro',
            ]);

            if ($banco->transStatus() === false || ! $banco->transCommit()) {
                throw new RuntimeException('Falha na transação de invalidação do token.');
            }
        } catch (Throwable $erro) {
            if ($banco->transDepth > $profundidade) {
                $banco->transRollback();
            }
            if ($profundidade === 0) {
                $banco->resetTransStatus();
            }
            log_message(
                'error',
                '[RedefinirSenhaService::invalidarTokenNaoEnviado] Falha ao invalidar o token {id} ({tipo}).',
                ['id' => $identidadeId, 'tipo' => $erro::class]
            );
        }
    }

    private function enviarEmailRedefinicao(User $usuario, string $token): bool
    {
        $emailRedefinicao = \Config\Services::email()->setMailType('html')
            ->setFrom(setting('Email.fromEmail'), setting('Email.fromName') ?? '')
            ->setTo((string) $usuario->email)
            ->setSubject('Redefinição de senha')
            ->setMessage(view('redefinirsenha/mensagem_email', [
                'token'          => $token,
                'user'           => $usuario,
                'date'           => Time::now()->toDateTimeString(),
                'urlVerificacao' => url_to('verificar-redefinicao'),
            ], ['debug' => false]));

        $enviado = $emailRedefinicao->send(false);
        $emailRedefinicao->clear();

        return $enviado !== false;
    }

    /**
     * Registra a recusa ou o erro da solicitação administrativa, separado da transação principal.
     * Uma falha aqui só vai para o log: o registro da tentativa não muda o resultado devolvido.
     */
    private function registrarAuditoriaAdministrativa(int $alvoId, string $resultado, string $descricao): void
    {
        try {
            $this->auditoria->registrar([
                'modulo'         => 'contas',
                'acao'           => 'solicitar_redefinicao_senha_admin',
                'entidade_tipo'  => 'conta',
                'entidade_id'    => (string) $alvoId,
                'descricao'      => $descricao,
                'resultado'      => $resultado,
            ]);
        } catch (Throwable $erro) {
            log_message(
                'error',
                '[RedefinirSenhaService::registrarAuditoriaAdministrativa] Falha ao auditar alvo {id}: {erro}',
                ['id' => $alvoId, 'erro' => $erro->getMessage()]
            );
        }
    }

    private function formatarEspera(int $segundos): string
    {
        if ($segundos < 60) {
            return $segundos . ($segundos === 1 ? ' segundo' : ' segundos');
        }

        $minutos = (int) ceil($segundos / 60);

        return $minutos . ($minutos === 1 ? ' minuto' : ' minutos');
    }

    /**
     * @return array{sucesso: bool, tipo: string, codigo: string, mensagem: string, usuario?: User}
     */
    public function validarTokenRedefinicao(?string $token): array
    {
        try {
            $identidade = $this->modeloIdentidade->getIdentityBySecret(IdentidadeRecuperacaoModel::TIPO_TOKEN, $token);

            if ($identidade === null || ! $this->consumirTokenAuditado($identidade->id, $identidade->user_id)) {
                return $this->erro('validacao', 'TOKEN_INVALIDO', 'Token de redefinição inválido ou expirado.');
            }

            if (Time::now()->isAfter($identidade->expires)) {
                return $this->erro('validacao', 'TOKEN_EXPIRADO', 'Token de redefinição inválido ou expirado.');
            }

            /** @var UserModel $modeloUsuario */
            $modeloUsuario = model(UserModel::class);
            $usuario       = $modeloUsuario->findById($identidade->user_id);

            if (
                $usuario === null || (int) $usuario->active !== 1 || (int) $usuario->versao_sessao < 1
                || $identidade->extra !== (string) $usuario->versao_sessao
            ) {
                return $this->erro('permissao', 'USUARIO_INDISPONIVEL', 'Não foi possível concluir a redefinição.');
            }

            return [
                'sucesso'  => true,
                'tipo'     => 'sucesso',
                'codigo'   => 'TOKEN_VALIDO',
                'mensagem' => 'Token validado com sucesso.',
                'usuario'  => $usuario,
            ];
        } catch (Throwable $erro) {
            log_message(
                'error',
                '[RedefinirSenhaService::validarTokenRedefinicao] Erro inesperado: {erro}',
                ['erro' => $erro->getMessage()]
            );

            return $this->erro('inesperado', 'ERRO_AO_VALIDAR_TOKEN', 'Não foi possível concluir a redefinição.');
        }
    }

    /**
     * O link é de uso único: a exclusão do token e o evento são confirmados juntos.
     */
    private function consumirTokenAuditado(int|string $identidadeId, int|string $usuarioId): bool
    {
        $banco = db_connect();

        $profundidade = $banco->transDepth;
        if (! $banco->transBegin()) {
            return false;
        }

        try {
            if (! $this->modeloIdentidade->consumirToken((int) $identidadeId)) {
                $banco->transRollback();

                return false;
            }

            $this->auditoria->registrar([
                'modulo'        => 'autenticacao',
                'acao'          => 'usar_link_redefinicao_senha',
                'entidade_tipo' => 'conta',
                'entidade_id'   => (string) $usuarioId,
                'descricao'     => 'Link de redefinição de senha utilizado e invalidado.',
                'resultado'     => 'concluida',
            ]);

            if ($banco->transStatus() === false || ! $banco->transCommit()) {
                throw new RuntimeException('Falha na transação do consumo do token.');
            }
        } catch (Throwable $erro) {
            if ($banco->transDepth > $profundidade) {
                $banco->transRollback();
            }
            if ($profundidade === 0) {
                $banco->resetTransStatus();
            }
            throw $erro;
        }

        return true;
    }

    /**
     * @return array{sucesso: bool, tipo: string, codigo: string, mensagem: string}
     */
    public function redefinir(User $usuario, string $senha, string $confirmacao): array
    {
        // Sem sessão autenticada, o responsável fica nulo; a conta afetada é identificada em entidade_id.
        return $this->gravarNovaSenha($usuario, $senha, $confirmacao, [
            'modulo'        => 'autenticacao',
            'acao'          => 'redefinir_senha',
            'entidade_tipo' => 'conta',
            'entidade_id'   => (string) $usuario->id,
            'descricao'     => 'Senha redefinida pelo link de recuperação enviado por e-mail.',
            'resultado'     => 'concluida',
        ]);
    }

    /**
     * @param array<string, string> $eventoAuditoria Evento gravado na mesma transação da nova senha.
     *
     * @return array{sucesso: bool, tipo: string, codigo: string, mensagem: string}
     */
    private function gravarNovaSenha(User $usuario, string $senha, string $confirmacao, array $eventoAuditoria): array
    {
        $validacao = $this->validarSenha($usuario, $senha, $confirmacao);

        if (!$validacao['sucesso']) {
            return $validacao;
        }

        try {
            $identidade = $this->modeloIdentidade->getIdentityByType(
                $usuario,
                Session::ID_TYPE_EMAIL_PASSWORD
            );

            if ($identidade === null || ! is_string($identidade->secret2)) {
                log_message(
                    'error',
                    '[RedefinirSenhaService::redefinir] Usuário {id} não possui identidade email_password.',
                    ['id' => $usuario->id]
                );

                return $this->erro(
                    'regra_negocio',
                    'IDENTIDADE_NAO_ENCONTRADA',
                    'Não foi possível redefinir a senha desta conta.'
                );
            }

            /** @var Passwords $senhas */
            $senhas = service('passwords');

            if ($senhas->verify($senha, $identidade->secret2)) {
                return $this->erro(
                    'validacao',
                    'NOVA_SENHA_IGUAL_ATUAL',
                    'A nova senha deve ser diferente da senha atual.'
                );
            }

            $hashSenha = $senhas->hash($senha);

            if (! is_string($hashSenha)) {
                log_message(
                    'error',
                    '[RedefinirSenhaService::redefinir] Não foi possível gerar hash para o usuário {id}.',
                    ['id' => $usuario->id]
                );

                return $this->erro('inesperado', 'HASH_NAO_GERADO', 'Erro ao redefinir senha.');
            }

            if (! $this->salvarCredencial($usuario, (int) $identidade->id, $hashSenha, $eventoAuditoria)) {
                log_message(
                    'error',
                    '[RedefinirSenhaService::redefinir] Falha ao atualizar a senha do usuário {id}.',
                    ['id' => $usuario->id]
                );

                return $this->erro('inesperado', 'SENHA_NAO_ATUALIZADA', 'Erro ao redefinir senha.');
            }

            log_message('info', '[RedefinirSenhaService::redefinir] Senha redefinida para o usuário {id}.', [
                'id' => $usuario->id,
            ]);

            return [
                'sucesso'  => true,
                'tipo'     => 'sucesso',
                'codigo'   => 'SENHA_REDEFINIDA',
                'mensagem' => 'Senha redefinida com sucesso.',
            ];
        } catch (Throwable $erro) {
            log_message(
                'error',
                '[RedefinirSenhaService::redefinir] Erro inesperado para o usuário {id}: {erro}',
                ['id' => $usuario->id, 'erro' => $erro->getMessage()]
            );

            return $this->erro(
                'inesperado',
                'ERRO_AO_REDEFINIR_SENHA',
                'Ocorreu um erro ao redefinir a senha, tente novamente.'
            );
        }
    }

    /**
     * Grava a credencial e o evento de auditoria na mesma transação: sem o evento, a senha não muda.
     *
     * @param array<string, string> $eventoAuditoria
     */
    private function salvarCredencial(
        User $usuario,
        int $identidadeId,
        string $hashSenha,
        array $eventoAuditoria
    ): bool {
        $banco = db_connect();

        if (! $banco->transBegin()) {
            return false;
        }

        try {
            if (! $this->modeloIdentidade->atualizarSenhaDaContaAtiva($usuario, $identidadeId, $hashSenha)) {
                throw new RuntimeException('A nova senha não foi gravada.');
            }

            $this->auditoria->registrar($eventoAuditoria);

            if ($banco->transStatus() === false || ! $banco->transCommit()) {
                throw new RuntimeException('Falha na transação.');
            }
        } catch (Throwable $erro) {
            $banco->transRollback();
            log_message('error', '[RedefinirSenhaService::salvarCredencial] {erro}', ['erro' => $erro->getMessage()]);

            return false;
        }

        return true;
    }

    /**
     * @return array{sucesso: bool, tipo: string, codigo: string, mensagem: string}
     */
    private function validarSenha(User $usuario, string $senha, string $confirmacao): array
    {
        if ($senha === '' || $confirmacao === '') {
            return $this->erro('validacao', 'SENHA_OBRIGATORIA', 'Informe e confirme a nova senha.');
        }

        if ($senha !== $confirmacao) {
            return $this->erro('validacao', 'CONFIRMACAO_DIVERGENTE', 'As senhas informadas devem ser iguais.');
        }

        /** @var Passwords $senhas */
        $senhas          = service('passwords');
        $resultadoShield = $senhas->check($senha, $usuario);

        if (!$resultadoShield->isOK()) {
            return $this->erro(
                'validacao',
                'SENHA_RECUSADA_PELO_SHIELD',
                $this->traduzirMotivoShield($resultadoShield->reason())
            );
        }

        return [
            'sucesso'  => true,
            'tipo'     => 'sucesso',
            'codigo'   => 'SENHA_VALIDA',
            'mensagem' => 'Senha válida.',
        ];
    }

    private function traduzirMotivoShield(?string $motivo): string
    {
        $tamanhoMinimo = config('Auth')->minimumPasswordLength;
        $mensagens = [
            lang('Auth.errorPasswordEmpty') => 'Informe a nova senha.',
            lang('Auth.errorPasswordLength', [$tamanhoMinimo]) =>
                'A senha deve ter pelo menos ' . $tamanhoMinimo . ' caracteres.',
            lang('Auth.errorPasswordCommon') => 'A senha informada é muito comum. Escolha outra senha.',
            lang('Auth.errorPasswordPersonal') =>
                'A senha não pode conter informações do nome de usuário ou do e-mail.',
            lang('Auth.errorPasswordTooSimilar') => 'A senha é muito semelhante ao nome de usuário.',
        ];

        return $mensagens[$motivo ?? ''] ?? 'A senha não atende às regras de segurança do sistema.';
    }

    /**
     * @return array{sucesso: false, tipo: string, codigo: string, mensagem: string}
     */
    private function erro(string $tipo, string $codigo, string $mensagem): array
    {
        return [
            'sucesso'  => false,
            'tipo'     => $tipo,
            'codigo'   => $codigo,
            'mensagem' => $mensagem,
        ];
    }
}
