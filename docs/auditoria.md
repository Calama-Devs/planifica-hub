# Infraestrutura de auditoria

## Quando registrar

No PlanIFica Hub e nos módulos integrados, toda criação, atualização ou exclusão de dados implementada ou alterada deve usar a auditoria centralizada (`AuditoriaService` e tabela `eventos_auditoria`). Isso inclui exclusão lógica, alterações administrativas de grupos e permissões e escritas em lote ou executadas em segundo plano. Reaproveite o mecanismo do Hub; não crie tabela ou serviço paralelo para a mesma finalidade.

## O que registrar

| Informação | Campo | Orientação |
|---|---|---|
| Responsável | `usuario_id` | O `AuditoriaService` obtém o identificador da autenticação do Shield; não o aceite do formulário ou da requisição. É `NULL` quando não há sessão: processos automáticos e fluxos públicos por link (recuperação de senha, confirmação de troca de e-mail, cadastro por convite), em que a conta afetada fica identificada em `entidade_tipo` e `entidade_id`. Quando preenchido, referencia `users.id` com `RESTRICT` para preservar o vínculo histórico. |
| Módulo e ação | `modulo`, `acao` | Use identificadores estáveis e descritivos da operação, como `turmas` e `alterar_situacao`, seguindo a [convenção de nomes](#convenção-de-nomes). |
| Entidade e registro | `entidade_tipo`, `entidade_id` | Identifique o tipo e o registro afetado. Informe o ID quando conhecido; ele pode ser nulo se ainda não houver registro identificado, como em uma criação que falhou antes de gerar o ID. |
| Data e horário | `created_at` | Preenchido automaticamente pela `EventoAuditoriaModel`. |
| Resultado | `resultado` | `concluida`, `recusada` ou `erro`. Use `concluida` apenas para escrita efetivada após o commit; os critérios dos demais valores estão em [Falhas de auditoria](#falhas-de-auditoria). |
| Detalhe da alteração | `descricao` | Texto legível, sem JSON. Quando aplicável, descreva o estado anterior e o posterior dos campos relevantes para a auditoria. |

Para atualização, compare valores persistidos antes da mudança com o novo estado, não com o que o cliente afirma ser o estado anterior. Em uma criação, descreva o novo estado relevante; na exclusão, identifique o registro e descreva seu estado anterior ou a mudança para removido, se isso for relevante. Exemplo: `Situação alterada de planejada para publicada.` Se o dado alterado for sensível, registre apenas o fato da alteração, como `Senha alterada.`, nunca o valor anterior ou posterior.

Não inclua senhas, hashes de senha, tokens, chaves, credenciais, dados pessoais desnecessários nem cópias completas de formulários, registros ou cabeçalhos. Selecione somente os campos seguros necessários para explicar a ação.

Eventos são somente de inclusão: não têm `updated_at`, `deleted_at`, `updated_by` ou `deleted_by`.

## Uso pelos Services

O Service de negócio verifica a [autorização](padroes/permissoes.md), coordena a persistência pelas Models e registra o evento **na mesma conexão e transação** da alteração, antes do commit. O `AuditoriaService` grava os eventos, mas não abre nem encerra transações. Neste exemplo, o Service já verificou o acesso à turma e `$banco` é a conexão usada também pela Model de turma:

```php
$auditoria = new AuditoriaService(new EventoAuditoriaModel($banco));

if (! $banco->transBegin()) {
    throw new RuntimeException('Não foi possível iniciar a transação.');
}

try {
    if (
        ! $turmas->where('situacao', 'planejada')->update($turmaId, ['situacao' => 'publicada'])
        || $banco->affectedRows() !== 1
    ) {
        throw new RuntimeException('Não foi possível atualizar a turma.');
    }

    $auditoria->registrar([
        'modulo'        => 'turmas',
        'acao'          => 'alterar_situacao',
        'entidade_tipo' => 'turma',
        'entidade_id'   => (string) $turmaId,
        'descricao'     => 'Situação alterada de planejada para publicada.',
        'resultado'     => 'concluida',
    ]);

    if ($banco->transStatus() === false || ! $banco->transCommit()) {
        throw new RuntimeException('Falha na transação.');
    }
} catch (Throwable $erro) {
    $banco->transRollback();
    throw $erro;
}
```

O evento do exemplo descreve a transição efetivamente realizada: se a situação anterior não for `planejada`, a escrita não afeta o registro e não gera evento de sucesso. Para registrar múltiplos eventos, utilize `registrarVarios()` na mesma transação. Se um módulo usar outra conexão ou persistência externa, valide a estratégia de integração com o responsável técnico antes de implementar: duas conexões não compartilham a mesma transação, e gravar o evento depois do commit não garante a integridade exigida.

## Convenção de nomes

| Campo | Regra | Exemplos |
|---|---|---|
| `modulo` | Área do sistema, em português, minúsculas, `snake_case`, no plural quando for um recurso. Máximo de 50 caracteres. | `contas`, `convites`, `permissoes`, `perfil`, `autenticacao` |
| `acao` | Verbo no infinitivo seguido do objeto, em `snake_case`. Use `alterar_` (não `editar_` nem `atualizar_`) para mudanças de dados. Máximo de 50 caracteres. | `alterar_grupos_conta`, `desativar_conta`, `emitir_convite` |
| `entidade_tipo` | Tipo do registro afetado, no singular. Registros de `users` são sempre `conta`. Máximo de 50 caracteres. | `conta`, `convite`, `grupo`, `permissao` |
| `entidade_id` | Identificador do registro como texto, com no máximo 100 caracteres. Se for maior, grave `NULL` e identifique o registro na `descricao`. | `42`, `admin` |

Identificadores já gravados não mudam: o histórico e os filtros da tela de Auditoria dependem deles. Eventos gravados antes da padronização podem trazer `usuario` em vez de `conta` como `entidade_tipo`.

## O que não é auditado

- **Leituras** (listagens, consultas, exportações) não geram evento, nem quando falham: a falha técnica vai para o log. Uma recusa de acesso a dados administrativos pode ser registrada como `recusada`, sem mudar a resposta ao usuário.
- **Tentativas sem alteração**: se o novo estado é igual ao persistido, não há escrita nem evento `concluida`. Compare com o estado gravado antes de registrar.

## Efeitos fora do banco

E-mails e outras integrações não são desfeitos por rollback e não devem ser disparados com a transação aberta: uma chamada lenta (SMTP, API externa) seguraria locks e a conexão, e num endpoint público qualquer pessoa poderia provocar isso.

1. Grave a escrita e o evento `concluida` na transação e confirme o commit. Se a auditoria falhar, o commit não acontece e o efeito não é disparado.
2. Dispare o efeito depois do commit. Descreva o evento pelo que foi gravado ("link gerado para envio"), não pelo efeito ainda incerto.
3. Se o efeito falhar, desfaça com uma nova escrita e o próprio evento `erro` na mesma transação (por exemplo, invalidar o link de redefinição de senha ou expirar o convite). Se essa compensação falhar, registre só no log e garanta que o dado restante expira sozinho.

## Construção do `AuditoriaService`

Passe a mesma conexão usada pela escrita de negócio: `new AuditoriaService(new EventoAuditoriaModel($banco))`. O construtor sem argumentos e o `service('auditoriaService')` usam a conexão padrão compartilhada. Eles só servem quando a escrita também usa a conexão padrão, como as Models do Shield (`DBGroup = null`).

## Catálogo de ações auditadas

| Módulo | Ação | Entidade | Quando |
|---|---|---|---|
| `contas` | `alterar_nome_conta` | `conta` | Administrador altera o nome de outra conta. |
| `contas` | `desativar_conta`, `reativar_conta` | `conta` | Administrador altera o estado da conta; a desativação revoga as credenciais persistentes. |
| `contas` | `solicitar_troca_email` | `conta` | Administrador solicita a troca excepcional de e-mail. |
| `contas` | `confirmar_troca_email` | `conta` | O novo endereço confirma a troca e o login é alterado. |
| `contas` | `encerrar_troca_email` | `conta` | A solicitação termina sem troca (link expirado, conflito, e-mail inválido, dados desatualizados ou substituída). |
| `contas` | `solicitar_redefinicao_senha_admin` | `conta` | Administrador gera link de redefinição; recusas viram `recusada`, e a falha de envio invalida o link com evento `erro`. |
| `perfil` | `alterar_nome`, `alterar_senha` | `conta` | O próprio usuário altera seus dados em Meu Perfil. |
| `autenticacao` | `solicitar_redefinicao_senha` | `conta` | Link de recuperação gerado pela tela pública; a falha de envio invalida o link com evento `erro`. |
| `autenticacao` | `usar_link_redefinicao_senha` | `conta` | Link de recuperação usado (é de uso único). |
| `autenticacao` | `redefinir_senha` | `conta` | Senha redefinida pelo link de recuperação. |
| `autenticacao` | `invalidar_link_acesso` | `conta` | Link de acesso por e-mail de conta inativa é invalidado. |
| `convites` | `emitir_convite`, `reenviar_convite` | `convite` | Convite registrado; a expiração por falha de envio gera evento `erro`. |
| `convites` | `concluir_cadastro` | `conta` | Cadastro concluído pelo link do convite. |
| `permissoes` | `editar_grupo`, `reativar_grupo` | `grupo` | Grupo alterado (com antes e depois) ou reativado; recusas de consulta podem gerar `listar_grupos`/`consultar_grupo` `recusada`. |
| `permissoes` | `alterar_grupos_conta`, `alterar_permissoes_conta` | `conta` | Grupos ou permissões avulsas da conta alterados, com antes e depois. |
| `permissoes` | `registrar_permissao_nativa` | `permissao` | Permissão do código cadastrada automaticamente no catálogo. |

Ao criar uma ação auditada, inclua-a nesta tabela.

## Tabelas legadas

- `auditoria_edicao_contas` guarda o histórico detalhado da edição de contas e o estado da troca de e-mail (`solicitacoes_troca_email.auditoria_id`). Ela complementa, mas não substitui, `eventos_auditoria`: todo desfecho também gera evento central. Não use essa tabela em novas funcionalidades.
- `auditoria_permissoes` não recebe mais gravações. A remoção das duas tabelas exige decisão sobre o histórico existente e migration própria.

## Como testar

Siga a tabela de [validação e testes](padroes/validacao-e-testes.md#autorização-e-auditoria-em-operações-de-escrita). Duas receitas usadas no projeto:

- **Falha da auditoria:** no banco de teste (SQLite), crie um gatilho que aborta a gravação e confira que a escrita de negócio foi revertida. Use aspas simples na mensagem e remova o gatilho no `tearDown()` (`DROP TRIGGER IF EXISTS falha_auditoria`); um gatilho esquecido quebra o rollback das migrations dos testes seguintes:

  ```php
  $tabela = $this->db->escapeIdentifiers($this->db->prefixTable('eventos_auditoria'));
  $this->db->query('CREATE TRIGGER falha_auditoria BEFORE INSERT ON ' . $tabela
      . " BEGIN SELECT RAISE(ABORT, 'falha de auditoria'); END");
  ```

- **Limpeza:** a migration de `eventos_auditoria` bloqueia o rollback com eventos gravados. Esvazie a tabela no `tearDown()` dos testes que geram eventos.

## Consulta dos eventos

A tela **Auditoria** (`/admin/auditoria`) lista os eventos da tabela `eventos_auditoria`. A tela e o endpoint JSON `/admin/auditoria/listar` exigem `acessos.administrar`, conferida na rota e novamente pelo `AuditoriaService::listarEventos()`.

- Filtros, ordenação e paginação são feitos no servidor. As opções de módulo, tipo de entidade e ação vêm dos valores já registrados; os identificadores são exibidos como rótulos legíveis (`alterar_nome_conta` → `Alterar nome conta`).
- Eventos sem `usuario_id` aparecem como **Sistema**.
- A consulta é somente leitura e não gera evento de auditoria.

## Falhas de auditoria

Se a escrita de negócio ou o registro da auditoria falhar, o Service responsável deve reverter a transação. Não confirme a operação sem o evento obrigatório nem reporte sucesso antes do commit. Trate o erro conforme o [padrão de back-end](padroes/arquitetura-backend.md), sem expor detalhes técnicos ao usuário.

Toda escrita efetivada gera um evento `concluida`. Tentativa que não altera dados não é auditada por padrão; quando a regra da operação exigir preservá-la, registre um evento separado, após o rollback da transação principal se ela chegou a ser iniciada. Use o valor conforme o motivo:

| Valor | Quando usar | Exemplo de `descricao` |
|---|---|---|
| `recusada` | A operação foi negada **antes** de qualquer escrita: falta de permissão, registro fora do escopo do usuário ou regra de negócio impediu a execução. | `Exclusão recusada: a turma possui alunos vinculados.` |
| `erro` | A operação começou a ser processada e falhou por exceção ou falha técnica, inclusive na gravação da auditoria obrigatória. | `Falha técnica ao excluir a turma.` |

Uma negativa barrada pelo filtro de rota não chega ao Service e, por isso, não gera evento automaticamente. Se precisar preservá-la, registre-a no ponto em que o motivo é confiável, sem confiar em dados enviados pelo cliente. Em qualquer caso, operação revertida ou não executada nunca é `concluida`, o evento `erro` não recebe detalhes técnicos nem dados sensíveis, e o registro da tentativa não deve executar a escrita recusada nem mudar o resultado devolvido ao usuário.

## Auditoria não é log técnico

A auditoria responde **quem fez o quê, em qual módulo e registro, quando e com qual resultado**. O log técnico (`log_message()`) serve ao diagnóstico de falhas e não substitui o evento obrigatório. Registre apenas contexto técnico seguro, como o código do erro e o nome da operação; não grave dados pessoais, segredos ou conteúdo bruto de requisições.
