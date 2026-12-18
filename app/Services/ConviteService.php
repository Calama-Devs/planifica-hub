<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ConviteModel;
use Config\AuthGroups;
use Config\Email as EmailConfig;
use CodeIgniter\Shield\Entities\User;
use Throwable;

class ConviteService
{
    private const VALIDADE_CONVITE_MINUTOS = 30;
    private const LIMITE_REENVIOS                  = 3;
    private const INTERVALO_MINIMO_REENVIO_MINUTOS = 5;

    public const ESTADO_VALIDO = 'valido';
    public const ESTADO_EXPIRADO = 'expirado';
    public const ESTADO_INVALIDO = 'invalido';
    public const ESTADO_UTILIZADO = 'utilizado';

    private AuditoriaService $auditoria;

    public function __construct(?AuditoriaService $auditoria = null)
    {
        $this->auditoria = $auditoria ?? service('auditoriaService');
    }

    public function contarPendentes(): int
    {
        return (int) model(ConviteModel::class, false)
            ->filtrarPorSituacao('pendente', date('Y-m-d H:i:s'))
            ->countAllResults();
    }

    /**
     * @return array{
     *     total: int,
     *     filtrados: int,
     *     convites: list<array{
     *         id: int, email: string, grupos: list<string>,
     *         status: string, expira_em: string, emitido_em: string,
     *         total_reenvios: int, ultimo_reenvio_em: string|null,
     *         em_intervalo: bool, segundos_restantes: int, pode_reenviar: bool
     *     }>
     * }
     */
    public function listarConvites(
        int $inicio = 0,
        int $limite = 10,
        string $pesquisa = '',
        string $situacao = ''
    ): array {
        $inicio   = max(0, $inicio);
        $limite   = max(1, min($limite, 100));
        $pesquisa = trim($pesquisa);

        $agora = date('Y-m-d H:i:s');
        // recordsTotal do DataTables: todos os convites, sem situação nem pesquisa.
        $total = model(ConviteModel::class, false)->countAllResults();

        $modeloFiltrado = model(ConviteModel::class, false)->filtrarPorSituacao($situacao, $agora);
        if ($pesquisa !== '') {
            $modeloFiltrado->like('email', $pesquisa);
        }

        $filtrados = $modeloFiltrado->countAllResults(false);

        $registros = $modeloFiltrado
            ->select('id, email, grupos, status, expira_em, created_at, total_reenvios, ultimo_reenvio_em')
            // Mesma data exibida como "Emitido em": o último reenvio, ou a criação se nunca houve reenvio.
            ->orderBy('COALESCE(ultimo_reenvio_em, created_at)', 'DESC', false)
            ->orderBy('id', 'DESC')
            ->findAll($limite, $inicio);

        $configGrupos = config(AuthGroups::class)->groups;
        $usuario      = auth()->user();
        $podeReenviar = $usuario !== null && $usuario->can('contas.criar');

        $convites = array_map(function (array $convite) use ($configGrupos, $podeReenviar, $agora): array {
            // O prazo vencido define a situação exibida, mesmo que o registro ainda esteja como pendente.
            $vencido = strtotime((string) $convite['expira_em']) <= strtotime($agora);
            $status  = $convite['status'] === 'pendente' && $vencido ? 'expirado' : (string) $convite['status'];

            $grupos = [];
            if (! empty($convite['grupos'])) {
                $slugs = json_decode((string) $convite['grupos'], true);
                if (is_array($slugs)) {
                    foreach ($slugs as $slug) {
                        $grupos[] = $configGrupos[$slug]['title'] ?? $slug;
                    }
                }
            }

            $segundosRestantes = $this->segundosParaNovoReenvio($convite['ultimo_reenvio_em']);

            return [
                'id'                => (int)    $convite['id'],
                'email'             => (string) $convite['email'],
                'grupos'            => $grupos,
                'status'            => $status,
                'expira_em'         => (string) $convite['expira_em'],
                'emitido_em'        => (string) ($convite['ultimo_reenvio_em'] ?? $convite['created_at']),
                'total_reenvios'    => (int)    $convite['total_reenvios'],
                'ultimo_reenvio_em' => $convite['ultimo_reenvio_em'],
                'em_intervalo'       => $segundosRestantes > 0,
                'segundos_restantes' => $segundosRestantes,
                // Durante o intervalo o botão continua visível, mas desativado; o reenvio é recusado no servidor.
                'pode_reenviar'     => $podeReenviar
                    && in_array($status, ['pendente', 'expirado'], true)
                    && (int) $convite['total_reenvios'] < self::LIMITE_REENVIOS,
            ];
        }, $registros);

        return [
            'total'     => $total,
            'filtrados' => $filtrados,
            'convites'  => $convites,
        ];
    }

    /** @return array{sucesso: bool, tipo: string, codigo: string, mensagem: string, convite_id?: int} */
    public function reenviarConvite(int $conviteId): array
    {
        $usuario = auth()->user();
        if ($usuario === null || ! $usuario->can('contas.criar')) {
            return [
                'sucesso'  => false,
                'tipo'     => 'permissao',
                'codigo'   => 'CONTAS_SEM_PERMISSAO',
                'mensagem' => 'Sem permissão para reenviar convites.',
            ];
        }

        $convite = model(ConviteModel::class, false)->find($conviteId);

        if ($convite === null) {
            return [
                'sucesso'  => false,
                'tipo'     => 'nao_encontrado',
                'codigo'   => 'CONVITE_NAO_ENCONTRADO',
                'mensagem' => 'Convite não encontrado.',
            ];
        }

        if (! in_array($convite['status'], ['pendente', 'expirado'], true)) {
            return [
                'sucesso'  => false,
                'tipo'     => 'regra_negocio',
                'codigo'   => 'CONVITE_NAO_REENVIVEL',
                'mensagem' => 'Este convite não pode ser reenviado.',
            ];
        }

        if (auth()->getProvider()->findByCredentials(['email' => (string) $convite['email']]) !== null) {
            return [
                'sucesso'  => false,
                'tipo'     => 'regra_negocio',
                'codigo'   => 'CONVITE_CONTA_EXISTENTE',
                'mensagem' => 'Este e-mail já possui cadastro concluído.',
            ];
        }

        if ((int) $convite['total_reenvios'] >= self::LIMITE_REENVIOS) {
            return [
                'sucesso'  => false,
                'tipo'     => 'regra_negocio',
                'codigo'   => 'CONVITE_LIMITE_REENVIOS',
                'mensagem' => 'Limite de reenvios atingido para este convite.',
            ];
        }

        $segundosRestantes = $this->segundosParaNovoReenvio($convite['ultimo_reenvio_em']);
        if ($segundosRestantes > 0) {
            return [
                'sucesso'  => false,
                'tipo'     => 'regra_negocio',
                'codigo'   => 'CONVITE_INTERVALO',
                'mensagem' => $this->mensagemIntervaloReenvio($segundosRestantes),
            ];
        }

        $grupos = [];
        if (! empty($convite['grupos'])) {
            $decodificado = json_decode((string) $convite['grupos'], true);
            if (is_array($decodificado)) {
                $grupos = array_values(array_filter($decodificado, 'is_string'));
            }
        }

        $gruposResolvidos       = $this->resolverGrupos($grupos, $usuario);
        if (isset($gruposResolvidos['sucesso'])) {
            return $gruposResolvidos;
        }

        return $this->registrarEEnviar(
            (string) $convite['email'],
            self::VALIDADE_CONVITE_MINUTOS,
            $gruposResolvidos,
            'reenviar_convite',
            $conviteId
        );
    }

    /** @return array{sucesso: bool, tipo: string, codigo: string, mensagem: string} */
    public function emitirConvite(string $emailInformado, array $gruposInformados = []): array
    {
        $usuario = auth()->user();
        if ($usuario === null || ! $usuario->can('contas.criar')) {
            return [
                'sucesso'  => false,
                'tipo'     => 'permissao',
                'codigo'   => 'CONTAS_SEM_PERMISSAO',
                'mensagem' => 'Sem permissão para emitir convites.',
            ];
        }

        $grupos = $this->resolverGrupos($gruposInformados, $usuario);
        if (isset($grupos['sucesso'])) {
            return $grupos;
        }

        $email = strtolower(trim($emailInformado));
        if (auth()->getProvider()->findByCredentials(['email' => $email]) !== null) {
            return [
                'sucesso'  => false,
                'tipo'     => 'regra_negocio',
                'codigo'   => 'CONVITE_CONTA_EXISTENTE',
                'mensagem' => 'Já existe uma conta cadastrada para este e-mail.',
            ];
        }

        return $this->registrarEEnviar($email, self::VALIDADE_CONVITE_MINUTOS, $grupos);
    }

    /** @return array<string, mixed> */
    public function validarConvite(?string $token): array
    {
        if ($token === null || ! preg_match('/^[a-zA-Z0-9_-]{8,128}$/', trim($token))) {
            return $this->estado(
                self::ESTADO_INVALIDO,
                'CONVITE_INVALIDO',
                'Este link de convite não está disponível para utilização.'
            );
        }
        try {
            $convite = model(ConviteModel::class)->where('token_hash', hash('sha256', trim($token)))->first();
        } catch (Throwable $erro) {
            log_message('error', 'Falha na consulta do convite. Exceção {tipo}.', ['tipo' => $erro::class]);
            return $this->estado(
                'erro_temporario',
                'CONVITE_ERRO',
                'Não foi possível consultar o convite. Tente novamente.'
            );
        }
        if ($convite === null) {
            return $this->estado(
                self::ESTADO_INVALIDO,
                'CONVITE_NAO_ENCONTRADO',
                'Este link de convite não está disponível para utilização.'
            );
        }
        if ($convite['status'] === 'consumido') {
            return $this->estado(self::ESTADO_UTILIZADO, 'CONVITE_UTILIZADO', 'Este convite já foi utilizado.');
        }
        if ($convite['status'] === 'expirado') {
            return $this->estado(self::ESTADO_EXPIRADO, 'CONVITE_EXPIRADO', 'O prazo deste convite terminou.');
        }
        if ($convite['status'] !== 'pendente') {
            return $this->estado(
                self::ESTADO_INVALIDO,
                'CONVITE_INDISPONIVEL',
                'Este link de convite não está disponível para utilização.'
            );
        }
        if (strtotime($convite['expira_em']) <= time()) {
            return $this->estado(self::ESTADO_EXPIRADO, 'CONVITE_EXPIRADO', 'O prazo deste convite terminou.');
        }
        try {
            $contaExistente = auth()->getProvider()->findByCredentials(['email' => $convite['email']]);
        } catch (Throwable $erro) {
            log_message('error', 'Falha na consulta da conta convidada. Exceção {tipo}.', ['tipo' => $erro::class]);
            return $this->estado(
                'erro_temporario',
                'CONVITE_ERRO',
                'Não foi possível consultar o convite. Tente novamente.'
            );
        }
        if ($contaExistente !== null) {
            return $this->estado(
                self::ESTADO_INVALIDO,
                'CONVITE_CONTA_EXISTENTE',
                'Este link de convite não está disponível para utilização.'
            );
        }
        $grupos = $this->gruposDoConvite($convite['grupos']);
        if ($grupos === null) {
            return $this->estado(
                self::ESTADO_INVALIDO,
                'CONVITE_GRUPO_INVALIDO',
                'Este link de convite não está disponível para utilização.'
            );
        }
        $gruposDisponiveis = config(AuthGroups::class)->groups;
        return [
            'sucesso'  => true,
            'tipo'     => 'sucesso',
            'codigo'   => 'CONVITE_VALIDO',
            'estado'   => self::ESTADO_VALIDO,
            'mensagem' => 'Convite válido.',
            'dados'    => [
                'token'  => trim($token),
                'email'  => $convite['email'],
                'grupos' => array_map(
                    static fn (string $grupo): array => [
                        'codigo' => $grupo,
                        'rotulo' => $gruposDisponiveis[$grupo]['title'] . ' (' . $grupo . ')',
                    ],
                    $grupos
                ),
            ],
        ];
    }

    /** @param array{token:string,nome_completo:string,password:string,password_confirm:string} $dados */
    public function concluirCadastro(array $dados): array
    {
        if (auth()->loggedIn()) {
            return [
                'sucesso' => false,
                'tipo' => 'regra_negocio',
                'codigo' => 'SESSAO_ATIVA',
                'mensagem' => 'Você já está conectado em outra conta. Saia dessa conta e abra o convite novamente, '
                    . 'ou abra o link em uma janela anônima.',
            ];
        }
        $db = db_connect();
        $convites = model(ConviteModel::class);
        $tokenHash = hash('sha256', trim($dados['token']));
        try {
            $db->transException(true)->transBegin();
            $agora = date('Y-m-d H:i:s');
            if (! $convites->consumirPendente($tokenHash, $agora)) {
                $db->transRollback();
                return [
                    'sucesso' => false,
                    'tipo' => 'regra_negocio',
                    'codigo' => 'CONVITE_INDISPONIVEL',
                    'mensagem' => 'Este convite é inválido, expirou ou já foi utilizado. '
                        . 'Confira o link ou solicite um novo convite ao responsável.',
                ];
            }
            $convite = $convites->where('token_hash', $tokenHash)->first();
            if (
                $convite === null
                || auth()->getProvider()->findByCredentials(['email' => $convite['email']]) !== null
            ) {
                throw new \RuntimeException('Convite ou e-mail indisponível.');
            }
            $provider = auth()->getProvider();
            $grupos = $this->gruposDoConvite($convite['grupos']);
            if ($grupos === null) {
                throw new \RuntimeException('Grupos do convite inválidos.');
            }
            $user = $provider->createNewUser([
                'nome_completo' => $dados['nome_completo'],
                'email' => $convite['email'],
                'password' => $dados['password'],
                'active' => true,
            ]);
            $validacaoSenha = service('passwords')->check($dados['password'], $user);
            if (! $validacaoSenha->isOK()) {
                $db->transRollback();

                $minimo = (int) config('Auth')->minimumPasswordLength;
                $mensagemSenha = mb_strlen((string) $dados['password']) < $minimo
                    ? "A senha deve ter pelo menos {$minimo} caracteres."
                    : 'A senha não atende aos requisitos de segurança. '
                        . 'Não use senhas comuns nem dados pessoais, como seu nome ou e-mail.';

                return [
                    'sucesso'  => false,
                    'tipo'     => 'validacao',
                    'codigo'   => 'SENHA_INVALIDA',
                    'mensagem' => $mensagemSenha,
                ];
            }
            if (! $provider->save($user)) {
                throw new \RuntimeException('Falha ao criar usuário.');
            }
            $user = $provider->findById((int) $provider->getInsertID());
            if ($user === null) {
                throw new \RuntimeException('Usuário criado não encontrado.');
            }
            $user->addGroup(...$grupos);
            $this->auditoria->registrar([
                'modulo' => 'convites',
                'acao' => 'concluir_cadastro',
                'entidade_tipo' => 'usuario',
                'entidade_id' => (string) $user->id,
                'descricao' => 'Cadastro concluído por convite ' . $convite['id']
                    . ', emitido por ' . $convite['emissor_id'] . '.',
                'resultado' => 'concluida',
            ]);
            if ($db->transStatus() === false || ! $db->transCommit()) {
                throw new \RuntimeException('Falha na transação.');
            }
            return [
                'sucesso' => true,
                'tipo' => 'sucesso',
                'codigo' => 'CADASTRO_CONCLUIDO',
                'mensagem' => 'Cadastro concluído. Faça login para continuar.',
            ];
        } catch (Throwable $erro) {
            $db->transRollback();
            log_message('error', 'Falha ao concluir cadastro por convite. Exceção {tipo}.', ['tipo' => $erro::class]);
            return [
                'sucesso' => false,
                'tipo' => 'inesperado',
                'codigo' => 'CADASTRO_FALHOU',
                'mensagem' => 'Não foi possível concluir o cadastro. Tente novamente.',
            ];
        }
    }

    private function estado(string $estado, string $codigo, string $mensagem): array
    {
        return [
            'sucesso' => false,
            'tipo' => 'regra_negocio',
            'codigo' => $codigo,
            'estado' => $estado,
            'mensagem' => $mensagem,
            'dados' => null,
        ];
    }

    /** @return list<string>|null */
    private function gruposDoConvite(?string $gruposJson): ?array
    {
        if ($gruposJson === null) {
            return [config(AuthGroups::class)->defaultGroup];
        }
        $grupos = json_decode($gruposJson, true);
        if (! is_array($grupos) || ! array_is_list($grupos) || $grupos === []) {
            return null;
        }
        foreach ($grupos as $grupo) {
            if (! is_string($grupo) || ! isset(config(AuthGroups::class)->groups[$grupo])) {
                return null;
            }
        }
        return $grupos;
    }

    /** @param list<string> $grupos */
    private function registrarEEnviar(
        string $email,
        int $validadeMinutos,
        array $grupos,
        string $acao = 'emitir_convite',
        ?int $conviteAnteriorId = null
    ): array {
        $configuracaoEmail = config(EmailConfig::class);
        $remetenteEmail    = trim($configuracaoEmail->fromEmail);
        $remetenteNome     = trim($configuracaoEmail->fromName);

        if (filter_var($remetenteEmail, FILTER_VALIDATE_EMAIL) === false) {
            log_message('error', 'Configuração do remetente de e-mail ausente ou inválida.');

            return [
                'sucesso'  => false,
                'tipo'     => 'inesperado',
                'codigo'   => 'CONVITE_REMETENTE_INVALIDO',
                'mensagem' => 'Não foi possível enviar o convite. Verifique a configuração de e-mail.',
            ];
        }

        $convites  = model(ConviteModel::class);
        $agora     = date('Y-m-d H:i:s');
        $expiraEm  = date('Y-m-d H:i:s', strtotime("+{$validadeMinutos} minutes"));
        $token     = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $db        = db_connect();
        $etapaEnvio              = false;
        $limpezaTransporteFeita  = false;
        $conviteId               = 0;
        $emissorId               = (int) auth()->id();

        $db->transException(true)->transBegin();

        try {
            if ($conviteAnteriorId !== null) {
                $sufixoBloqueio   = $db->DBDriver === 'MySQLi' ? ' FOR UPDATE' : '';
                $tabelaConvites   = $db->protectIdentifiers($db->prefixTable('convites'));
                $conviteBloqueado = $db->query(
                    'SELECT total_reenvios, ultimo_reenvio_em, status, expira_em FROM '
                    . $tabelaConvites . ' WHERE id = ?' . $sufixoBloqueio,
                    [$conviteAnteriorId]
                )->getRowArray();

                if (
                    $conviteBloqueado === null
                    || ! in_array($conviteBloqueado['status'], ['pendente', 'expirado'], true)
                ) {
                    $db->transRollback();

                    return [
                        'sucesso'  => false,
                        'tipo'     => 'regra_negocio',
                        'codigo'   => 'CONVITE_NAO_REENVIVEL',
                        'mensagem' => 'Este convite não pode mais ser reenviado.',
                    ];
                }

                if ((int) $conviteBloqueado['total_reenvios'] >= self::LIMITE_REENVIOS) {
                    $db->transRollback();

                    return [
                        'sucesso'  => false,
                        'tipo'     => 'regra_negocio',
                        'codigo'   => 'CONVITE_LIMITE_REENVIOS',
                        'mensagem' => 'Limite de reenvios atingido para este convite.',
                    ];
                }

                $segundosRestantes = $this->segundosParaNovoReenvio($conviteBloqueado['ultimo_reenvio_em']);
                if ($segundosRestantes > 0) {
                    $db->transRollback();

                    return [
                        'sucesso'  => false,
                        'tipo'     => 'regra_negocio',
                        'codigo'   => 'CONVITE_INTERVALO',
                        'mensagem' => $this->mensagemIntervaloReenvio($segundosRestantes),
                    ];
                }
            }

            if (! $convites->expirarPendentes($email, $agora)) {
                throw new \RuntimeException('Não foi possível expirar os convites anteriores.');
            }

            if ($convites->buscarPendenteValidoPorEmail($email, $agora, $conviteAnteriorId) !== null) {
                $db->transRollback();

                return [
                    'sucesso'  => false,
                    'tipo'     => 'regra_negocio',
                    'codigo'   => 'CONVITE_PENDENTE',
                    'mensagem' => 'Já existe um convite válido para este e-mail.',
                ];
            }

            if ($conviteAnteriorId !== null) {
                // O reenvio renova o mesmo registro: a listagem mantém uma única entrada por convite.
                $renovado = $convites->renovarParaReenvio($conviteAnteriorId, [
                    'email_pendente'    => $email,
                    'token_hash'        => hash('sha256', $token),
                    'status'            => 'pendente',
                    'expira_em'         => $expiraEm,
                    'grupos'            => json_encode($grupos, JSON_THROW_ON_ERROR),
                    'total_reenvios'    => (int) $conviteBloqueado['total_reenvios'] + 1,
                    'ultimo_reenvio_em' => $agora,
                ]);
                $conviteId = $renovado ? $conviteAnteriorId : false;
            } else {
                $conviteId = $convites->insert([
                    'emissor_id'     => $emissorId,
                    'email'          => $email,
                    'email_pendente' => $email,
                    'token_hash'     => hash('sha256', $token),
                    'status'         => 'pendente',
                    'expira_em'      => $expiraEm,
                    'grupos'         => json_encode($grupos, JSON_THROW_ON_ERROR),
                ], true);
            }

            if ($conviteId === false) {
                throw new \RuntimeException('Não foi possível preparar o convite.');
            }

            $this->auditoria->registrar([
                'modulo'        => 'convites',
                'acao'          => $acao,
                'entidade_tipo' => 'convite',
                'entidade_id'   => (string) $conviteId,
                'descricao'     => $conviteAnteriorId !== null
                    ? $this->descreverRenovacao($conviteBloqueado, $agora, $expiraEm)
                    : 'Convite registrado para envio.',
                'resultado'     => 'concluida',
            ]);

            if (! $db->transCommit()) {
                throw new \RuntimeException('Não foi possível confirmar a emissão do convite.');
            }
            $etapaEnvio    = true;
            $linkFinalizacao = site_url('finalizar-cadastro?token=' . rawurlencode($token));
            $emailService     = service('email');

            $emailService->clear();
            $emailService->setMailType('html');
            $emailService->setFrom($remetenteEmail, $remetenteNome);
            $emailService->setTo($email);
            $emailService->setSubject('Convite para cadastro no PlanIFica');
            $emailService->setMessage(view('emails/convite_cadastro', [
                'linkFinalizacao' => $linkFinalizacao,
                'validadeMinutos' => $validadeMinutos,
            ]));
            $emailService->setAltMessage(
                "Você recebeu um convite para cadastro no PlanIFica.\n\n"
                . "Finalize seu cadastro: {$linkFinalizacao}\n\n"
                . "Este convite é válido por {$validadeMinutos} minutos."
            );

            $envioAceito = $emailService->send();
            if (! $envioAceito) {
                $expirado = model(ConviteModel::class, false)
                    ->where('id', $conviteId)
                    ->set(['status' => 'expirado', 'email_pendente' => null])
                    ->update();

                if (! $expirado) {
                    log_message(
                        'error',
                        'ConviteService: falha ao expirar convite {id} após erro de transporte de e-mail.',
                        ['id' => $conviteId]
                    );
                }

                $this->auditoria->registrar([
                    'modulo'        => 'convites',
                    'acao'          => $acao,
                    'entidade_tipo' => 'convite',
                    'entidade_id'   => (string) $conviteId,
                    'descricao'     => 'Convite expirado por falha no transporte de e-mail.',
                    'resultado'     => 'erro',
                ]);

                $limpezaTransporteFeita = true;
                throw new \RuntimeException('Resultado do transporte de e-mail não confirmado.');
            }
        } catch (Throwable $erro) {
            if (! $etapaEnvio) {
                $db->transRollback();
            }

            log_message(
                'error',
                'Falha na emissão do convite. Operador {emissor_id}, exceção {tipo}.',
                [
                'emissor_id' => $emissorId,
                'tipo'       => $erro::class,
                ]
            );

            if ($etapaEnvio) {
                if (! $limpezaTransporteFeita && $conviteId > 0) {
                    $expirado = model(ConviteModel::class, false)
                        ->where('id', $conviteId)
                        ->set(['status' => 'expirado', 'email_pendente' => null])
                        ->update();

                    if (! $expirado) {
                        log_message(
                            'error',
                            'ConviteService: falha ao expirar convite {id} após exceção no transporte.',
                            ['id' => $conviteId]
                        );
                    } else {
                        $this->auditoria->registrar([
                            'modulo'        => 'convites',
                            'acao'          => $acao,
                            'entidade_tipo' => 'convite',
                            'entidade_id'   => (string) $conviteId,
                            'descricao'     => 'Convite expirado por exceção no transporte de e-mail.',
                            'resultado'     => 'erro',
                        ]);
                    }
                }

                return [
                    'sucesso'  => false,
                    'tipo'     => 'inesperado',
                    'codigo'   => 'CONVITE_ENVIO_FALHOU',
                    'mensagem' => 'Não foi possível confirmar o envio do convite.',
                ];
            }

            return [
                'sucesso'  => false,
                'tipo'     => 'inesperado',
                'codigo'   => 'CONVITE_PREPARO_FALHOU',
                'mensagem' => 'Não foi possível emitir o convite.',
            ];
        }

        return [
            'sucesso'    => true,
            'tipo'       => 'sucesso',
            'codigo'     => 'CONVITE_ENVIO_ACEITO',
            'mensagem'   => 'Convite enviado com sucesso.',
            'convite_id' => $conviteId,
        ];
    }

    /** @return array{sucesso: bool, tipo: string, codigo: string, mensagem: string}|list<string> */
    private function resolverGrupos(array $gruposInformados, User $operador): array
    {
        $grupos = [];

        foreach ($gruposInformados as $grupo) {
            if (is_string($grupo)) {
                $grupo = trim($grupo);
            }
            if (! is_string($grupo) || $grupo === '') {
                return [
                    'sucesso'  => false,
                    'tipo'     => 'validacao',
                    'codigo'   => 'CONVITE_GRUPO_INVALIDO',
                    'mensagem' => 'Informe grupos válidos.',
                ];
            }

            $grupos[] = $grupo;
        }

        $grupos = array_values(array_unique($grupos));
        $grupos = $grupos === [] ? ['user'] : $grupos;

        $gruposDisponiveis = config(AuthGroups::class)->groups;
        foreach ($grupos as $grupo) {
            if (! array_key_exists($grupo, $gruposDisponiveis)) {
                return [
                    'sucesso'  => false,
                    'tipo'     => 'validacao',
                    'codigo'   => 'CONVITE_GRUPO_INVALIDO',
                    'mensagem' => 'Informe grupos válidos.',
                ];
            }
        }

        $permissionService = new PermissionService();
        foreach ($grupos as $grupo) {
            if ($grupo !== 'user' && ! $permissionService->podeGerenciarGrupo($operador, $grupo)) {
                return [
                    'sucesso'  => false,
                    'tipo'     => 'permissao',
                    'codigo'   => 'CONVITE_GRUPOS_SEM_PERMISSAO',
                    'mensagem' => 'Sem permissão para definir grupos no convite.',
                ];
            }
        }

        return $grupos;
    }

    /** Segundos que faltam para o próximo reenvio ser permitido; 0 quando já é permitido. */
    private function segundosParaNovoReenvio(?string $ultimoReenvioEm): int
    {
        if ($ultimoReenvioEm === null) {
            return 0;
        }

        $decorridos = time() - (int) strtotime($ultimoReenvioEm);

        return max(0, self::INTERVALO_MINIMO_REENVIO_MINUTOS * 60 - $decorridos);
    }

    /**
     * Descrição da renovação para a auditoria: situação anterior, nova validade e número do reenvio,
     * sem e-mail nem token.
     *
     * @param array<string, mixed> $conviteAnterior Registro lido com bloqueio antes da renovação.
     */
    private function descreverRenovacao(array $conviteAnterior, string $agora, string $expiraEm): string
    {
        $situacaoAnterior = (string) $conviteAnterior['status'];
        $prazoVencido     = strtotime((string) $conviteAnterior['expira_em']) <= strtotime($agora);
        if ($situacaoAnterior === 'pendente' && $prazoVencido) {
            $situacaoAnterior = 'pendente com prazo vencido';
        }

        return sprintf(
            'Convite renovado: situação alterada de %s para pendente, validade até %s, reenvio %d de %d.',
            $situacaoAnterior,
            date('d/m/Y H:i', (int) strtotime($expiraEm)),
            (int) $conviteAnterior['total_reenvios'] + 1,
            self::LIMITE_REENVIOS
        );
    }

    /**
     * Mensagem de espera no mesmo formato das demais do sistema: motivo e tempo por extenso.
     */
    private function mensagemIntervaloReenvio(int $segundosRestantes): string
    {
        $minutos = max(1, (int) ceil($segundosRestantes / 60));
        $espera  = $minutos . ($minutos === 1 ? ' minuto' : ' minutos');

        return 'Este convite foi reenviado recentemente. Aguarde ' . $espera . ' para reenviar novamente.';
    }
}
