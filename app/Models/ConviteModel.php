<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

class ConviteModel extends Model
{
    protected $table            = 'convites';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;
    protected $allowedFields    = [
        'emissor_id',
        'email',
        'email_pendente',
        'token_hash',
        'status',
        'expira_em',
        'utilizado_em',
        'grupos',
        'total_reenvios',
        'ultimo_reenvio_em',
    ];

    protected $validationRules = [
        'emissor_id'    => 'required|is_natural_no_zero',
        'email'          => 'required|valid_email|max_length[254]',
        'email_pendente' => 'permit_empty|valid_email|max_length[254]',
        'token_hash'     => 'required|regex_match[/^[a-f0-9]{64}$/]',
        'status'         => 'required|in_list[pendente,expirado,consumido]',
        'expira_em'      => 'required|valid_date[Y-m-d H:i:s]',
        'utilizado_em'   => 'permit_empty|valid_date[Y-m-d H:i:s]',
        'grupos'         => 'permit_empty',
        'total_reenvios'    => 'permit_empty|is_natural',
        'ultimo_reenvio_em' => 'permit_empty|valid_date[Y-m-d H:i:s]',
    ];

    protected $validationMessages = [
        'token_hash' => [
            'regex_match' => 'O hash do token deve possuir 64 caracteres hexadecimais.',
        ],
        'status' => [
            'in_list' => 'O estado do convite não é válido.',
        ],
    ];

    protected $cleanValidationRules = true;

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = '';

    /**
     * Filtra pela situação exibida ao administrador. Um convite pendente cujo prazo terminou
     * conta como expirado, sem depender de outra operação para atualizar o registro.
     */
    public function filtrarPorSituacao(string $situacao, string $agora): static
    {
        if ($situacao === 'pendente') {
            $this->pendentesValidos($agora);
        } elseif ($situacao === 'expirado') {
            $this->groupStart()->where('status', 'expirado')->orGroupStart();
            $this->pendentesVencidos($agora);
            $this->groupEnd()->groupEnd();
        } elseif ($situacao === 'consumido') {
            $this->where('status', 'consumido');
        }

        return $this;
    }

    /** @return array<string, mixed>|null */
    public function buscarPendenteValidoPorEmail(string $email, string $agora, ?int $ignorarId = null): ?array
    {
        $this->pendentesValidos($agora)->where('email_pendente', $email);

        if ($ignorarId !== null) {
            $this->where('id !=', $ignorarId);
        }

        return $this->first();
    }

    /**
     * Renova o próprio registro no reenvio: novo link, nova validade e situação pendente.
     *
     * @param array<string, mixed> $dados
     */
    public function renovarParaReenvio(int $conviteId, array $dados): bool
    {
        // Valida antes de montar a consulta: se a validação falhar, nenhuma condição fica pendente no builder.
        if (! $this->validate($dados)) {
            return false;
        }

        // O filtro de situação impede renovar um convite já consumido.
        return $this->builder()
            ->where('id', $conviteId)
            ->whereIn('status', ['pendente', 'expirado'])
            ->update($dados)
            && $this->db->affectedRows() === 1;
    }

    public function expirarPendentes(string $email, string $agora): bool
    {
        return $this->pendentesVencidos($agora)
            ->where('email_pendente', $email)
            ->builder()
            ->update([
                'status'         => 'expirado',
                'email_pendente' => null,
            ]);
    }

    public function consumirPendente(string $tokenHash, string $agora): bool
    {
        return $this->pendentesValidos($agora)
            ->where('token_hash', $tokenHash)
            ->builder()
            ->update(['status' => 'consumido', 'utilizado_em' => $agora, 'email_pendente' => null])
            && $this->db->affectedRows() === 1;
    }

    /** Convite pendente cujo prazo ainda não terminou: o único que pode ser usado. */
    private function pendentesValidos(string $agora): static
    {
        return $this->where('status', 'pendente')->where('expira_em >', $agora);
    }

    /** Convite que continua pendente no banco, mas cujo prazo já terminou. */
    private function pendentesVencidos(string $agora): static
    {
        return $this->where('status', 'pendente')->where('expira_em <=', $agora);
    }
}
