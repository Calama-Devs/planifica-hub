<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\UsuarioAutenticacaoModel;
use App\Validation\ValidadorNomeCompleto;
use CodeIgniter\Shield\Entities\User;
use Config\AuthGroups;
use RuntimeException;
use Throwable;

class PerfilService
{
    private UsuarioAutenticacaoModel $usuarios;

    private AuditoriaService $auditoria;

    private ValidadorNomeCompleto $validadorNome;

    public function __construct(?UsuarioAutenticacaoModel $usuarios = null, ?AuditoriaService $auditoria = null)
    {
        $this->usuarios      = $usuarios ?? model(UsuarioAutenticacaoModel::class);
        $this->auditoria     = $auditoria ?? new AuditoriaService();
        $this->validadorNome = new ValidadorNomeCompleto();
    }

    public function podeEditarEmail(): bool
    {
        return false;
    }

    public function podeEditarGrupos(): bool
    {
        return false;
    }

    /**
     * @return string[]
     */
    public function obterGruposDoUsuario(User $usuario): array
    {
        $configGrupos = config(AuthGroups::class);
        $grupos       = [];

        foreach ($usuario->getGroups() ?? [] as $chave) {
            $grupos[] = $configGrupos->groups[$chave]['title'] ?? $chave;
        }

        return $grupos;
    }

    public function obterComprimentoMinimoNome(): int
    {
        return ValidadorNomeCompleto::COMPRIMENTO_MINIMO;
    }

    public function obterComprimentoMaximoNome(): int
    {
        return ValidadorNomeCompleto::COMPRIMENTO_MAXIMO;
    }

    /**
     * @return array{sucesso: bool, tipo: string, codigo: string, mensagem: string, erros?: array<string, string>}
     */
    public function atualizarNome(User $usuario, string $nome): array
    {
        $nome = $this->validadorNome->normalizar($nome);

        $nomeAtual = (string) ($usuario->nome_completo ?? $usuario->username);

        if ($nome === $this->validadorNome->normalizar($nomeAtual)) {
            return $this->erroValidacao('PERFIL_NOME_SEM_ALTERACAO', 'Informe um nome diferente do atual.');
        }

        $erroNome = $this->validadorNome->obterErro($nome);

        if ($erroNome !== null) {
            return $this->erroValidacao('PERFIL_NOME_INVALIDO', $erroNome);
        }

        if (! $this->salvarNome($usuario, $nome)) {
            return [
                'sucesso'  => false,
                'tipo'     => 'inesperado',
                'codigo'   => 'PERFIL_NOME_NAO_ATUALIZADO',
                'mensagem' => 'Não foi possível atualizar seu nome. Tente novamente.',
            ];
        }

        return [
            'sucesso'  => true,
            'tipo'     => 'sucesso',
            'codigo'   => 'PERFIL_NOME_ATUALIZADO',
            'mensagem' => 'Nome atualizado com sucesso.',
        ];
    }

    /**
     * Grava o nome e o evento de auditoria na mesma transação: sem o evento, a alteração é desfeita.
     */
    private function salvarNome(User $usuario, string $nome): bool
    {
        $banco = db_connect();

        if (! $banco->transBegin()) {
            log_message('error', '[PerfilService::salvarNome] Não foi possível iniciar a transação.');

            return false;
        }

        try {
            if (! $this->usuarios->update($usuario->id, ['nome_completo' => $nome])) {
                throw new RuntimeException('O nome não foi gravado.');
            }

            $this->auditoria->registrar([
                'modulo'        => 'perfil',
                'acao'          => 'alterar_nome',
                'entidade_tipo' => 'usuario',
                'entidade_id'   => (string) $usuario->id,
                'descricao'     => $this->descreverAlteracaoNome($usuario->nome_completo, $nome),
                'resultado'     => 'concluida',
            ]);

            if ($banco->transStatus() === false || ! $banco->transCommit()) {
                throw new RuntimeException('Falha na transação.');
            }
        } catch (Throwable $erro) {
            $banco->transRollback();
            log_message('error', '[PerfilService::salvarNome] Falha ao atualizar o nome da conta {id}: {erro}', [
                'id'   => $usuario->id,
                'erro' => $erro->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    private function descreverAlteracaoNome(?string $nomeAnterior, string $nomeNovo): string
    {
        if ($nomeAnterior === null || trim($nomeAnterior) === '') {
            return 'Nome de exibição definido como "' . $nomeNovo . '".';
        }

        return 'Nome de exibição alterado de "' . $nomeAnterior . '" para "' . $nomeNovo . '".';
    }

    /**
     * @return array{sucesso: false, tipo: string, codigo: string, mensagem: string, erros: array<string, string>}
     */
    private function erroValidacao(string $codigo, string $mensagem): array
    {
        return [
            'sucesso'  => false,
            'tipo'     => 'validacao',
            'codigo'   => $codigo,
            'mensagem' => $mensagem,
            'erros'    => ['nome' => $mensagem],
        ];
    }
}
