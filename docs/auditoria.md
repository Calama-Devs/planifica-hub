# Infraestrutura de auditoria

## Quando registrar

No PlanIFica Hub e nos módulos integrados, toda criação, atualização ou exclusão de dados implementada ou alterada deve usar a auditoria centralizada (`AuditoriaService` e tabela `eventos_auditoria`). Isso inclui exclusão lógica, alterações administrativas de grupos e permissões e escritas em lote ou executadas em segundo plano. Reaproveite o mecanismo do Hub; não crie tabela ou serviço paralelo para a mesma finalidade.

## O que registrar

| Informação | Campo | Orientação |
|---|---|---|
| Responsável | `usuario_id` | O `AuditoriaService` obtém o identificador da autenticação do Shield; não o aceite do formulário ou da requisição. Pode ser `NULL` em processos automáticos sem usuário autenticado. Quando preenchido, referencia `users.id` com `RESTRICT` para preservar o vínculo histórico. |
| Módulo e ação | `modulo`, `acao` | Use identificadores estáveis e descritivos da operação, como `turmas` e `alterar_situacao`. |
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

## Ações de conta auditadas

As operações administrativas de conta abaixo registram eventos na tabela `eventos_auditoria`, por meio do `AuditoriaService`:

| Ação | Identificador (`acao`) | Quando é registrada |
|---|---|---|
| Alteração administrativa do nome | `alterar_nome_conta` | Após a atualização do nome e o registro da auditoria administrativa correspondente. |
| Desativação de conta | `desativar_conta` | Após a alteração do estado da conta e a revogação das credenciais persistentes. |
| Reativação de conta | `reativar_conta` | Após a alteração do estado da conta para ativa. |

Os três eventos utilizam o módulo `contas` e identificam a entidade afetada como `conta`. O responsável é obtido pela autenticação do Shield, conforme as regras gerais desta documentação.

As operações são registradas na mesma transação das alterações de negócio. Em caso de falha na persistência da auditoria, a operação deve ser revertida.

## Falhas de auditoria

Se a escrita de negócio ou o registro da auditoria falhar, o Service responsável deve reverter a transação. Não confirme a operação sem o evento obrigatório nem reporte sucesso antes do commit. Trate o erro conforme o [padrão de back-end](padroes/arquitetura-backend.md), sem expor detalhes técnicos ao usuário.

Toda escrita efetivada gera um evento `concluida`. Tentativa que não altera dados não é auditada por padrão; quando a regra da operação exigir preservá-la, registre um evento separado, após o rollback da transação principal se ela chegou a ser iniciada. Use o valor conforme o motivo:

| Valor | Quando usar | Exemplo de `descricao` |
|---|---|---|
| `recusada` | A operação foi negada **antes** de qualquer escrita: falta de permissão, registro fora do escopo do usuário ou regra de negócio impediu a execução. | `Exclusão recusada: a turma possui alunos vinculados.` |
| `erro` | A operação começou a ser processada e falhou por exceção ou falha técnica, inclusive na gravação da auditoria obrigatória. | `Falha técnica ao excluir a turma.` |

Uma negativa barrada pelo filtro de rota não chega ao Service e, por isso, não gera evento automaticamente. Se precisar preservá-la, registre-a no ponto em que o motivo é confiável, sem confiar em dados enviados pelo cliente. Em qualquer caso, operação revertida ou não executada nunca é `concluida`, o evento `erro` não recebe detalhes técnicos nem dados sensíveis, e o registro da tentativa não deve executar a escrita recusada nem mudar o resultado devolvido ao usuário.

## Consulta dos registros

A página **Auditoria** (`/admin/auditoria`) lê os eventos pelo `AuditoriaController`, que valida os parâmetros e entrega a consulta à `EventoAuditoriaModel`. Filtragem, ordenação e paginação acontecem no banco. As rotas exigem sessão, conta ativa e `acessos.administrar`. A consulta só lê: não grava evento, não altera dados e, por isso, não usa CSRF.

| Rota | Nome | Devolve |
|---|---|---|
| `GET /admin/auditoria` | `auditoria.index` | A página, com `urlConsulta` e `urlFiltros` para a interface. |
| `GET /admin/auditoria/consultar` | `auditoria.consultar` | Os registros, no formato do DataTables. |
| `GET /admin/auditoria/filtros` | `auditoria.filtros` | As opções que preenchem os filtros. |

### Parâmetros da consulta

Todos são opcionais e os filtros se combinam (todos precisam valer). Valor fora do formato, lista no lugar de texto, `length` acima de 100 e campo de ordenação fora da lista permitida recebem **422** com `codigo` `LISTAGEM_AUDITORIA_INVALIDA`, sem consultar a tabela de auditoria.

| Parâmetro | Valor aceito | Comportamento |
|---|---|---|
| `draw` | inteiro de 0 a 999999999 | Devolvido como inteiro na resposta. |
| `start` | inteiro maior ou igual a 0 | Primeiro registro da página. Padrão: 0. |
| `length` | inteiro de 1 a 100 | Registros por página. Padrão: 25. O `-1` ("todos") do DataTables é recusado. |
| `order[0][column]`, `order[0][dir]`, `columns[i][data]` | índice, `asc` ou `desc`, nome do campo | Ordenação do DataTables; só a primeira regra vale. Campos: `data`, `usuario`, `modulo`, `entidade_tipo`, `acao` e `resultado` (`descricao` não ordena). Sem `order`, os mais recentes vêm primeiro. Empates saem do mais recente para o mais antigo, então as páginas não repetem nem pulam registros. |
| `modulo`, `entidade_tipo`, `acao` | texto de até 50 caracteres | Valor exato. |
| `resultado` | `concluida`, `recusada` ou `erro` | Valor exato. |
| `usuario` | texto de até 120 caracteres | Trecho do nome completo ou do `username` de quem executou. Evento de processo automático (sem usuário) não casa. |
| `data_inicial`, `data_final` | `AAAA-MM-DD` | Os dois dias entram no período. A inicial não pode ser posterior à final (422 com mensagem própria). |
| `descricao` | texto de até 255 caracteres | Trecho da descrição. |

Nos filtros de texto (`usuario` e `descricao`), `%`, `_` e `!` valem como texto comum, não como curingas; a comparação de caixa e de acentos segue a collation do banco. `search[value]`, a busca global do DataTables, é ignorada: use os filtros.

### Resposta da consulta

```json
{
  "draw": 3,
  "recordsTotal": 120,
  "recordsFiltered": 17,
  "data": [
    {
      "id": 1042,
      "data": "16/12/2026",
      "hora": "18:32:10",
      "usuario": "Maria Souza",
      "modulo": "contas",
      "entidade_tipo": "conta",
      "acao": "desativar_conta",
      "descricao": "Desativação recusada: a conta é a única do grupo.",
      "resultado": "recusada",
      "resultado_rotulo": "Recusada"
    }
  ]
}
```

`recordsTotal` é o total dos eventos que o operador pode consultar, sem filtros; `recordsFiltered`, o total com os filtros. `usuario` traz o nome completo ou, na falta dele, o `username`, e é `null` em evento sem usuário (a interface mostra "Sistema"). `data` e `hora` já saem formatadas no fuso da aplicação (`Config\App::$appTimezone`), o mesmo em que `created_at` é gravado e em que `data_inicial` e `data_final` são interpretadas. A resposta não é cacheada (`Cache-Control: no-store`).

Falha inesperada devolve 500 com `codigo` `LISTAGEM_AUDITORIA_INDISPONIVEL` e mensagem genérica; o detalhe técnico vai só para o log.

### Resposta dos filtros

```json
{
  "sucesso": true,
  "modulos": [
    {
      "modulo": "contas",
      "entidades": [
        {"entidade_tipo": "conta", "acoes": ["alterar_nome_conta", "desativar_conta", "reativar_conta"]}
      ]
    }
  ],
  "resultados": [
    {"resultado": "concluida", "rotulo": "Concluída"},
    {"resultado": "recusada", "rotulo": "Recusada"},
    {"resultado": "erro", "rotulo": "Erro"}
  ],
  "usuarios": ["Ana Lima", "Maria Souza"]
}
```

`modulos` traz só as combinações que existem na auditoria, em ordem alfabética: é a relação que permite filtrar tipos de entidade e ações em cascata. `usuarios` lista, sem repetição, o nome de quem tem ao menos um evento. As chaves coincidem com os nomes dos parâmetros da consulta. Falha inesperada devolve 500 com `codigo` `FILTROS_AUDITORIA_INDISPONIVEL`.

### Escopo por módulo

Hoje `acessos.administrar` dá acesso aos eventos de todos os módulos que o Hub registra. A consulta já está preparada para restringir por módulo: `EventoAuditoriaModel::consultar()` e `opcoesDeFiltros()` recebem a lista de módulos permitidos, e ela vale para os registros, os totais e as opções dos filtros. `null` não restringe; lista vazia não revela nada. A decisão fica em `AuditoriaController::modulosPermitidos()`, que devolve `null` para quem tem `acessos.administrar` e lista vazia para os demais.

### Índices e custo

Além da chave primária e do índice da chave estrangeira `usuario_id` (que atende ao filtro por usuário), a migration `AdicionaIndicesEmEventosAuditoria` cria:

- `created_at`: a ordenação padrão e o filtro de período saem do índice, sem ordenar a tabela a cada página.
- `modulo, entidade_tipo, acao`: as combinações dos filtros são lidas só do índice, e os filtros por esses campos (da esquerda para a direita) e suas contagens deixam de varrer a tabela.

Alguns usos continuam proporcionais ao tamanho da tabela, porque índice comum não os atende: a busca por trecho da descrição, a ordenação por usuário, módulo, tipo de entidade, ação ou resultado e as páginas muito distantes do início (o custo cresce com `start`). Em tabelas grandes, combine esses recursos com período ou módulo. Cache e paginação por cursor não fazem parte da consulta.

## Auditoria não é log técnico

A auditoria responde **quem fez o quê, em qual módulo e registro, quando e com qual resultado**. O log técnico (`log_message()`) serve ao diagnóstico de falhas e não substitui o evento obrigatório. Registre apenas contexto técnico seguro, como o código do erro e o nome da operação; não grave dados pessoais, segredos ou conteúdo bruto de requisições.
