# Documentação do Sistema de Permissões (`admin/permissoes-v2`)

Este documento descreve a **regra de negócio atual de grupos e permissões** do PlanIFica Hub (CodeIgniter 4 + Shield), a **tela** `/admin/permissoes-v2` e o **contrato completo da API** que ela consome.

---

## 1. Visão Geral da Arquitetura

O modelo novo (`permissoes-v2`) separa claramente **o que é definição fixa de código** do **que é vínculo por usuário no banco**:

- **Grupos nativos e catálogo base de permissões são definidos em código** em [`app/Config/AuthGroups.php`](../../app/Config/AuthGroups.php). O catálogo de permissões também carrega permissões ativas do banco. A API v2 não cria, edita nem exclui definições de grupos.
- **Vínculos de usuários ficam no banco (tabelas nativas do Shield)**:
  - `auth_groups_users`: grupos vinculados a cada usuário.
  - `auth_permissions_users`: permissões **avulsas** (diretas) concedidas a cada usuário.
- **Permissões avulsas são estritamente aditivas**:
  - Um usuário tem as permissões herdadas dos seus grupos **+ (união)** as suas permissões avulsas.
  - Não existe "permissão negativa" para remover uma permissão que veio de um grupo. Se um usuário não pode ter uma permissão de determinado grupo, ele não deve pertencer àquele grupo (e deve receber apenas as permissões permitidas como avulsas).
- **Convivência temporária com o legado**: as rotas antigas `/admin/permissoes/*` e os métodos legados de `AuthGroups.php` permanecem ativos até a migração completa das telas para `/admin/permissoes-v2/*`.

```mermaid
flowchart LR
    A["AuthGroups.php (código)"] --> G["Catálogo de Grupos ($groups)"]
    A --> P["Catálogo de Permissões ($permissions)"]
    A --> M["Matriz Grupo → Permissões ($matrix)"]

    U["Usuário (Shield)"] --> UG["Grupos do Usuário (auth_groups_users)"]
    U --> UP["Permissões Avulsas (auth_permissions_users)"]

    UG --> M
    M --> EF["Permissões Efetivas do Usuário"]
    UP --> EF
```

---

## 2. Catálogo Atual (`AuthGroups.php`)

### 2.1 Grupos

| Identificador | Título | Descrição | Permissões na Matriz (`$matrix`) |
| :--- | :--- | :--- | :--- |
| `superadmin` | Superadministrador | Acesso total ao sistema. Único que gerencia o grupo Administrador. Criado apenas via seeder. | `contas.*`, `acessos.*`, `grupos.*`, `permissoes.*`, `gerenciar.*` |
| `admin` | Administrador | Gerencia contas de usuário e vincula grupos e permissões avulsas, exceto o grupo Administrador. | `contas.consultar`, `contas.criar`, `contas.editar`, `grupos.consultar`, `grupos.atribuir`, `permissoes.consultar`, `permissoes.atribuir`, `gerenciar.refeicoes`, `gerenciar.horarios`, `gerenciar.developer`, `gerenciar.user`, `gerenciar.beta` |
| `refeicoes` | Refeições | Equipe responsável pelas funcionalidades de refeições (RIF). | *(vazia `[]` no momento)* |
| `horarios` | Gestão de horários | Equipe responsável pela montagem e manutenção dos horários de aula. | *(vazia `[]` no momento)* |
| `developer` | Desenvolvedor | Sem permissões administrativas configuradas. | *(vazia `[]` no momento)* |
| `user` | Usuário | Grupo padrão (`$defaultGroup`), sem permissões administrativas. | *(vazia `[]` no momento)* |
| `beta` | Usuário beta | Sem permissões configuradas no momento. | *(vazia `[]` no momento)* |

> [!NOTE]
> Grupos que ainda estão com a matriz vazia (`refeicoes`, `horarios`, `developer`, `user`, `beta`) já existem no catálogo e já possuem sua respectiva permissão `gerenciar.<grupo>`, aguardando apenas o cadastro das permissões específicas de cada módulo.

### 2.2 Categorias de Permissões

- **Contas**: `contas.consultar`, `contas.criar`, `contas.editar`, `contas.desativar`, `contas.reativar`
- **Grupos e permissões (v2)**: `grupos.consultar`, `grupos.atribuir`, `permissoes.consultar`, `permissoes.atribuir`
- **Gerenciamento por grupo (hierarquia)**: `gerenciar.admin`, `gerenciar.refeicoes`, `gerenciar.horarios`, `gerenciar.developer`, `gerenciar.user`, `gerenciar.beta`
- **Legado** *(mantidas por compatibilidade com telas antigas)*: `acessos.administrar`, `grupos.criar`, `grupos.editar`, `grupos.desativar`, `grupos.reativar`, `grupos.permissoes_contas`, `grupos.permissoes_acessos`, `grupos.permissoes_grupos`

> [!IMPORTANT]
> **Invariante garantida por teste automatizado ([`tests/unit/AuthGroupsTest.php`](../../tests/unit/AuthGroupsTest.php)):**
> 1. Toda permissão usada na `$matrix` (ou correspondida por curinga `*`) precisa existir em `$permissions`.
> 2. Todo grupo nativo em `$groups` — exceto `superadmin` — **precisa** ter uma permissão correspondente `gerenciar.<grupo>` declarada em `$permissions`.

---

## 3. Regras de Negócio e Hierarquia (`PermissionService`)

Toda a regra de autorização de negócio fica em [`app/Services/PermissionService.php`](../../app/Services/PermissionService.php).

### 3.1 Proteções Absolutas (sempre bloqueiam com `403`)

1. **Alvo `superadmin` é intocável**: ninguém (nem outro `superadmin`) pode editar grupos ou permissões avulsas de um usuário que pertence ao grupo `superadmin`.
2. **`superadmin` não é atribuível pela API**: nenhuma requisição pode incluir `'superadmin'` na lista de grupos de um usuário. `superadmin` é gerenciado exclusivamente via seeder.
3. **Autoedição proibida**: nenhum usuário pode alterar os próprios grupos ou as próprias permissões (`$operador->id === $alvo->id`).
4. **Não é possível criar um `superadmin` através de permissões avulsas**: `gerenciar.admin` não é atribuível como avulsa; nenhuma requisição (nem de `superadmin`) pode incluir `'gerenciar.admin'` nas permissões avulsas de um usuário.

### 3.2 Hierarquia por `gerenciar.<grupo>`

A verificação é feita **apenas sobre o diff (o que entrou e o que saiu)** em relação ao estado atual do usuário alvo. Assim, um operador pode alterar um grupo que gerencia sem ser barrado por outros grupos que o usuário já possuía e que não foram modificados.

- **Ao alterar grupos (`podeAlterarGrupoDoUsuario`)**:
  - Calcula as alterações (`grupos adicionados ∪ grupos removidos`).
  - Para **cada** grupo alterado, o operador precisa ter `$operador->can("gerenciar.<grupo>")` (com `superadmin` sempre bloqueado).
  - Exemplo: um `admin` tem `gerenciar.horarios`, mas **não** tem `gerenciar.admin`. Logo, consegue adicionar/remover `horarios`, mas recebe `403` se tentar adicionar ou remover `admin`. Apenas o `superadmin` (via `gerenciar.*`) consegue adicionar/remover o grupo `admin`.
  - Se o alvo possuir `gerenciar.<grupo>` e esse `<grupo>` estiver sendo removido:
    - Operadores comuns (que não são `admin` nem `superadmin`) recebem `403`.
    - `admin` e `superadmin` conseguem remover (quando gerenciarem o grupo), e a permissão `gerenciar.<grupo>` é removida das avulsas em cascata.

- **Ao alterar permissões avulsas (`podeAlterarPermissaoDoUsuario`)**:
  - Se o operador for `superadmin` ou `admin` (e o alvo não for `superadmin`), pode conceder ou remover qualquer permissão do catálogo **exceto** `gerenciar.admin`.
  - Para os demais operadores:
    - Calcula as alterações (`permissões adicionadas ∪ permissões removidas`).
    - Para **cada** permissão alterada, o sistema verifica quais grupos **não-`superadmin`** possuem essa permissão na `$matrix`.
    - O operador precisa ter `gerenciar.<grupo>` de **pelo menos um** desses grupos.
    - Consequência prática: um operador que gerencia apenas `horarios` não consegue conceder permissões exclusivas de outros grupos que não gerencia.
  - Ao salvar uma permissão `gerenciar.<grupo>`, o usuário é incluído automaticamente no `<grupo>` correspondente caso ainda não faça parte.

- **Ao alterar grupos e permissões juntos (`POST .../grupos-permissoes`)**:
  - Ambas as permissões de negócio (`podeAlterarPermissaoDoUsuario` **e** `podeAlterarGrupoDoUsuario`) são validadas **antes** de gravar qualquer coisa. Se qualquer uma falhar, nada é salvo (`403`).

### 3.3 Descarte Automático de Permissões Avulsas Duplicadas

Para evitar redundância em `auth_permissions_users`, toda gravação executa `filtrarAvulsasDuplicadas()`:

1. **Ao atualizar permissões avulsas**: qualquer permissão enviada que já seja concedida por algum grupo atual do usuário é **descartada** antes de salvar.
2. **Ao atualizar grupos**: após sincronizar os grupos do usuário, as permissões avulsas que ele já tinha e que passaram a ser cobertas pelos novos grupos são **removidas automaticamente** de `auth_permissions_users`.
3. **Ao atualizar grupos e permissões juntos**: os **grupos são sincronizados primeiro** e as permissões avulsas logo em seguida (usando os grupos já atualizados). As descartadas de ambas as etapas são mescladas na resposta.

Sempre que houver descarte, a resposta `200` inclui dois campos extras:
- `avulsas_descartadas`: mapa `{ "<permissao>": "<grupo_que_ja_concede>" }`
- `mensagem`: `"Permissões avulsas já concedidas pelos grupos do usuário foram descartadas."`

Se não houver nenhuma permissão descartada, `avulsas_descartadas` **não aparece** e `mensagem` traz o texto padrão de sucesso.

### 3.4 Confirmação de Senha e Auditoria

Toda alteração passa pelos métodos de operação do `PermissionService` (`alterarGruposDoUsuario`, `alterarPermissoesDoUsuario` e `alterarGruposEPermissoesDoUsuario`), nesta ordem:

1. **Confirmação da senha do operador** pelo `ConfirmacaoAdministrativaService` ([guia](confirmacao-administrativa.md)). Ações cadastradas: `alterar_grupos_conta` (exige `grupos.atribuir`) e `alterar_permissoes_conta` (exige `permissoes.atribuir`). O endpoint combinado confirma com `alterar_grupos_conta` e o Service confere também `permissoes.atribuir`.
2. **Conta alvo** (404 se não existir) e **hierarquia** (seção 3.2).
3. **Gravação e auditoria na mesma transação.** O evento usa `modulo = permissoes`, `entidade_tipo = conta`, `entidade_id = <id do alvo>` e `acao` igual a `alterar_grupos_conta`, `alterar_permissoes_conta` ou `alterar_grupos_permissoes_conta`. A `descricao` traz os grupos e as avulsas antes e depois, além das avulsas descartadas. Se a escrita ou a auditoria falhar, nada é confirmado e a resposta é `500` com mensagem genérica.

---

## 4. Como o Front-end Deve Consumir a API

### 4.1 Autenticação, Filtros e Sessão

- Todas as rotas `/admin/permissoes-v2/*` estão dentro do grupo protegido por `['conta-ativa', 'session']` em [`app/Config/Routes.php`](../../app/Config/Routes.php).
- **Usuário deslogado / sessão expirada**: o filtro `session` responde com **`302 Found`** redirecionando para a tela de login (`route_to('login')`).
- **Usuário logado sem permissão de rota**: o filtro `permissao-json` ([`app/Filters/PermissaoJsonFilter.php`](../../app/Filters/PermissaoJsonFilter.php)) responde com **`403 Forbidden`** em JSON:
  ```json
  {
    "sucesso": false,
    "tipo": "permissao",
    "codigo": "CONTA_SEM_PERMISSAO",
    "mensagem": "Sem permissão para editar contas.",
    "csrf_hash": "<novo_hash>"
  }
  ```
- Quando uma rota lista vários filtros `permissao-json:...` em array, a regra é **E (AND)**: o usuário precisa ter **todas** as permissões listadas.

### 4.2 CSRF (Obrigatório em todos os `POST`)

Em [`app/Config/Security.php`](../../app/Config/Security.php), a proteção CSRF está ativa globalmente com `csrfProtection = 'session'` e **`$regenerate = true`** (o token é regenerado a cada requisição `POST`).

- **Como enviar**:
  - Via header `X-CSRF-TOKEN` (lido de `<meta name="X-CSRF-TOKEN" content="...">` gerado por `csrf_meta()`). O [`public/assets/js/custom.js`](../../public/assets/js/custom.js) já injeta esse header automaticamente em chamadas jQuery `$.ajax`. Se usar `fetch`, envie o header manualmente.
  - Ou no corpo de form-data com o campo `csrf_test_name` (nome retornado em `csrf.nome`).
- **Como renovar após cada resposta**:
  - **Todas** as respostas JSON do `PermissionController` (`200`, `400`, `403`, `404`, `422`, `429`, `500`) vêm com header `Cache-Control: no-store` e incluem:
    ```json
    {
      "csrf": {
        "nome": "csrf_test_name",
        "hash": "<novo_hash>"
      },
      "csrf_hash": "<novo_hash>"
    }
    ```
  - O front-end **deve atualizar** `<meta name="X-CSRF-TOKEN">` (e inputs hidden de CSRF, se houver) usando `resposta.csrf?.hash ?? resposta.csrf_hash` após **toda** resposta de `POST` — tanto em sucesso quanto em erro — para que o próximo `POST` na mesma tela não falhe por token expirado.

### 4.3 Formatos de Envio (`POST`) e Semântica `sync`

- Os endpoints `POST` exigem a senha do operador no campo **`senha_admin`**, lido **somente** do corpo em `application/x-www-form-urlencoded` ou `multipart/form-data` (`grupos[]=...`, `permissoes[]=...`, `senha_admin=...`). A URL nunca é lida.
- O corpo JSON continua aceito para as listas, mas a senha não é lida dele: um `POST` em JSON é recusado na confirmação (`422`). Use form-data.
- **Semântica `sync` (estado completo)**:
  - O front deve sempre enviar a **lista completa final** que o usuário deve ter.
  - Enviar array vazio `[]` — ou **omitir a chave** `grupos`/`permissoes` — é interpretado como `[]` e **remove todos os vínculos** daquele tipo (desde que o operador tenha permissão para remover cada item).
  - Enviar qualquer valor que não seja array nem `null` (ex.: string `"admin"`, número `123`, booleano) ou JSON malformado retorna `400`.
  - Enviar qualquer grupo ou permissão que não exista no catálogo de `AuthGroups.php` retorna `400` (tudo ou nada — nenhuma alteração parcial é aplicada).

---

## 5. Contrato Completo das Rotas (`/admin/permissoes-v2`)

### 5.1 Tabela Resumo

| Método | Rota | Permissões Exigidas no Filtro (AND) | Descrição |
| :--- | :--- | :--- | :--- |
| `GET` | `/admin/permissoes-v2` | `grupos.consultar`, `permissoes.consultar`, `contas.consultar` (filtro `permission`) | Tela de gestão (rota `permissoes-v2.index`) |
| `GET` | `/admin/permissoes-v2/grupos` | `grupos.consultar`, `contas.consultar`, `permissoes.consultar` | Lista os grupos com descrição, permissões expandidas e usuários vinculados |
| `GET` | `/admin/permissoes-v2/permissoes` | `permissoes.consultar` | Lista todas as permissões do catálogo |
| `GET` | `/admin/permissoes-v2/usuarios` | `grupos.consultar`, `permissoes.consultar`, `contas.consultar` | Lista todos os usuários com seus grupos e permissões **avulsas** |
| `GET` | `/admin/permissoes-v2/poderes` | `grupos.consultar`, `permissoes.consultar` | Lista os grupos e permissões que o operador logado pode alterar |
| `POST` | `/admin/permissoes-v2/usuarios/{id}/grupos` | `grupos.consultar`, `grupos.atribuir`, `contas.consultar` | Sincroniza os grupos do usuário |
| `POST` | `/admin/permissoes-v2/usuarios/{id}/permissoes` | `permissoes.consultar`, `permissoes.atribuir`, `contas.consultar` | Sincroniza as permissões avulsas do usuário |
| `POST` | `/admin/permissoes-v2/usuarios/{id}/grupos-permissoes` | `grupos.consultar`, `grupos.atribuir`, `permissoes.consultar`, `permissoes.atribuir`, `contas.consultar` | Sincroniza grupos e permissões avulsas do usuário em conjunto |

Todos os `POST` exigem `senha_admin` (seção 4.3). As rotas têm nomes (`permissoes-v2.grupos`, `permissoes-v2.usuarios.grupos` etc.) para a view gerar as URLs com `url_to()`.

---

### 5.2 Endpoints de Consulta (`GET`)

#### 1) `GET /admin/permissoes-v2/grupos`
Retorna todos os grupos configurados em `AuthGroups`, já trazendo suas permissões expandidas (curingas resolvidos) e os usuários relacionados ao grupo (membros diretos com `no_grupo: true` e usuários fora do grupo que possuem alguma permissão avulsa daquele grupo com `no_grupo: false`).

> [!WARNING]
> **Atenção a grupos sem permissões na matriz:**
> Grupos cuja matriz atual é vazia (como `user`, `beta`, `developer`, `refeicoes`, `horarios`) retornam `"permissoes": []` (array vazio) em vez de `{}`. O front deve tratar ambos (`Array.isArray(x) ? [] : Object.keys(x)`).

- **Resposta `200 OK`**:
```json
{
  "sucesso": true,
  "tipo": "sucesso",
  "codigo": "OPERACAO_REALIZADA",
  "grupos": {
    "admin": {
      "title": "Administrador",
      "description": "Gerencia contas de usuário e vincula grupos e permissões avulsas, exceto o grupo Administrador.",
      "permissoes": {
        "contas.consultar": "Consultar a lista de contas de usuário e seus dados",
        "grupos.consultar": "Consultar os grupos do sistema e as permissões de cada um"
      },
      "usuarios": [
        {
          "id": 2,
          "username": "maria.admin",
          "nome_completo": "Maria Silva",
          "active": 1,
          "no_grupo": true,
          "permissoes_avulsas": []
        },
        {
          "id": 5,
          "username": "joao.user",
          "nome_completo": "João Souza",
          "active": 1,
          "no_grupo": false,
          "permissoes_avulsas": ["contas.consultar"]
        }
      ]
    },
    "horarios": {
      "title": "Gestão de horários",
      "description": "Equipe responsável pela montagem e manutenção dos horários de aula.",
      "permissoes": [],
      "usuarios": []
    }
  },
  "csrf": { "nome": "csrf_test_name", "hash": "..." },
  "csrf_hash": "..."
}
```

---

#### 2) `GET /admin/permissoes-v2/permissoes`
Retorna o catálogo completo de permissões (`identificador => descricao`).

- **Resposta `200 OK`**:
```json
{
  "sucesso": true,
  "tipo": "sucesso",
  "codigo": "OPERACAO_REALIZADA",
  "permissoes": {
    "contas.consultar": "Consultar a lista de contas de usuário e seus dados",
    "contas.criar": "Criar contas de usuário",
    "gerenciar.horarios": "Incluir e remover integrantes do grupo Gestão de horários e conceder ou retirar suas permissões como avulsas"
  },
  "csrf": { "nome": "csrf_test_name", "hash": "..." },
  "csrf_hash": "..."
}
```

---

#### 3) `GET /admin/permissoes-v2/usuarios`
Retorna todos os usuários ativos/cadastrados (não excluídos), com seus grupos e suas **permissões avulsas** (`auth_permissions_users`).

> [!TIP]
> O campo `permissoes_avulsas` contém **somente as avulsas**. Para exibir na tela quais permissões o usuário herda de cada grupo, o front cruza `grupos` desse endpoint com `grupos[grupo].permissoes` de `GET /admin/permissoes-v2/grupos`.

- **Resposta `200 OK`**:
```json
{
  "sucesso": true,
  "tipo": "sucesso",
  "codigo": "OPERACAO_REALIZADA",
  "usuarios": [
    {
      "id": 5,
      "username": "joao.user",
      "nome_completo": "João Souza",
      "active": 1,
      "grupos": ["horarios", "user"],
      "permissoes_avulsas": ["contas.consultar"]
    }
  ],
  "csrf": { "nome": "csrf_test_name", "hash": "..." },
  "csrf_hash": "..."
}
```

---

#### 4) `GET /admin/permissoes-v2/poderes`
Retorna quais grupos e permissões avulsas o **operador autenticado** pode alterar, para que o front desabilite controles fora da alçada dele. `operador_id` permite travar a autoedição, e `pode_remover_grupo_gerenciado` indica se o operador (admin ou superadmin) pode retirar de um grupo quem tem `gerenciar.<grupo>`.

- **Resposta `200 OK`**:
```json
{
  "sucesso": true,
  "tipo": "sucesso",
  "codigo": "OPERACAO_REALIZADA",
  "grupos_alterar": ["horarios"],
  "permissoes_alterar": ["contas.consultar"],
  "operador_id": 7,
  "pode_remover_grupo_gerenciado": false,
  "csrf": { "nome": "csrf_test_name", "hash": "..." },
  "csrf_hash": "..."
}
```

---

### 5.3 Endpoints de Alteração (`POST`)

#### 6) `POST /admin/permissoes-v2/usuarios/{id}/grupos`
Sincroniza a lista completa de grupos do usuário `{id}`. Remove automaticamente eventuais permissões avulsas que passarem a ficar redundantes com os novos grupos.

- **Body (form-urlencoded)**: `grupos[]=horarios&grupos[]=user&senha_admin=<senha do operador>`

- **Resposta `200 OK` (sem descartes)**:
```json
{
  "sucesso": true,
  "tipo": "sucesso",
  "codigo": "OPERACAO_REALIZADA",
  "mensagem": "Alteração salva com sucesso.",
  "grupos": ["horarios", "user"],
  "csrf": { "nome": "csrf_test_name", "hash": "..." },
  "csrf_hash": "..."
}
```

- **Resposta `200 OK` (quando avulsas redundantes foram descartadas)**:
```json
{
  "sucesso": true,
  "grupos": ["admin"],
  "avulsas_descartadas": {
    "contas.consultar": "admin"
  },
  "mensagem": "Permissões avulsas já concedidas pelos grupos do usuário foram descartadas.",
  "csrf": { "nome": "csrf_test_name", "hash": "..." },
  "csrf_hash": "..."
}
```

---

#### 7) `POST /admin/permissoes-v2/usuarios/{id}/permissoes`
Sincroniza a lista completa de permissões avulsas do usuário `{id}`. Descarta automaticamente permissões que já pertençam a algum grupo atual do usuário.

- **Body (form-urlencoded)**: `permissoes[]=contas.consultar&permissoes[]=contas.criar&senha_admin=<senha do operador>`

- **Resposta `200 OK` (exemplo com uma permissão descartada por já estar no grupo `admin`)**:
```json
{
  "sucesso": true,
  "permissoes": ["contas.desativar"],
  "avulsas_descartadas": {
    "contas.consultar": "admin"
  },
  "mensagem": "Permissões avulsas já concedidas pelos grupos do usuário foram descartadas.",
  "csrf": { "nome": "csrf_test_name", "hash": "..." },
  "csrf_hash": "..."
}
```

---

#### 8) `POST /admin/permissoes-v2/usuarios/{id}/grupos-permissoes`
Sincroniza grupos **e** permissões avulsas do usuário `{id}` na mesma requisição (valida ambos antes de gravar; grava grupos primeiro e permissões avulsas depois).

- **Body (form-urlencoded)**: `grupos[]=horarios&permissoes[]=contas.consultar&senha_admin=<senha do operador>`

- **Resposta `200 OK`**:
```json
{
  "sucesso": true,
  "permissoes": ["contas.consultar"],
  "grupos": ["horarios"],
  "csrf": { "nome": "csrf_test_name", "hash": "..." },
  "csrf_hash": "..."
}
```
*(Se houver permissões avulsas cobertas pelos grupos sincronizados, inclui também `avulsas_descartadas` e `mensagem`.)*

---

### 5.4 Matriz de Erros Comuns nos `POST`

| HTTP | Origem | Quando ocorre | Exemplo de Payload |
| :--- | :--- | :--- | :--- |
| `302` | Filtro `session` | Usuário deslogado ou sessão expirada | Redirect para `login` |
| `400` | Controller | JSON malformado, `grupos`/`permissoes` não é array/null, ou contém identificador inexistente no catálogo (verificado antes da senha) | `{"sucesso": false, "codigo": "DADOS_INVALIDOS", "mensagem": "Não foi possível processar a requisição. Verifique os dados enviados.", "csrf": {...}, "csrf_hash": "..."}` |
| `422` | Confirmação (`ConfirmacaoAdministrativaService`) | `senha_admin` ausente ou incorreta | `{"sucesso": false, "codigo": "CONFIRMACAO_INVALIDA", "mensagem": "...", "csrf": {...}}` |
| `429` | Confirmação | Limite de senhas incorretas do operador excedido; vem com `espera_segundos` e o cabeçalho `Retry-After` | `{"sucesso": false, "codigo": "CONFIRMACAO_LIMITE_EXCEDIDO", "espera_segundos": 180, ...}` |
| `403` | Confirmação | Operador sem `grupos.atribuir`/`permissoes.atribuir` | `{"sucesso": false, "codigo": "CONFIRMACAO_SEM_PERMISSAO", ...}` |
| `500` | Service | Falha na gravação ou na auditoria (tudo é revertido) | `{"sucesso": false, "codigo": "ERRO_INTERNO", "mensagem": "Não foi possível atualizar os grupos e permissões do usuário.", ...}` |
| `403` | Filtro `permissao-json` | Operador não tem as permissões de rota exigidas (ex.: `grupos.atribuir`) | `{"sucesso": false, "tipo": "permissao", "codigo": "CONTA_SEM_PERMISSAO", "mensagem": "Sem permissão para editar contas.", "csrf_hash": "..."}` |
| `403` | Service (`PermissionService`) | Autoedição, alvo `superadmin`, tentativa de atribuir `superadmin` ou `gerenciar.admin`, falta de `gerenciar.<grupo>`, ou tentativa de não-admin remover grupo de quem possui `gerenciar.<grupo>` | `{"sucesso": false, "mensagem": "Você não tem permissão para realizar esta ação.", "csrf": {...}, "csrf_hash": "..."}` |
| `403` | Filtro global `csrf` | Header `X-CSRF-TOKEN` (ou campo CSRF) ausente ou desatualizado | Erro padrão de validação CSRF do CodeIgniter |
| `404` | Service | `userId` não encontrado no banco (verificado depois da senha) | `{"sucesso": false, "codigo": "USUARIO_NAO_ENCONTRADO", "mensagem": "Usuário não encontrado.", "csrf": {...}, "csrf_hash": "..."}` |

---

## 6. Tela de Gestão (`/admin/permissoes-v2`)

A tela **Permissões dos usuários** fica em [`app/Views/permission/index.php`](../../app/Views/permission/index.php), com o script [`public/assets/js/permission/index.js`](../../public/assets/js/permission/index.js), e segue os [componentes de tela](../padroes/componentes-de-tela.md). O item do menu exige `grupos.consultar`; a barreira real são os filtros da rota.

### 6.1 Visões

As duas visões ficam na mesma página, em abas (`nav-tabs`) **Por usuário** e **Por grupo**. A troca de aba não recarrega a página e cada aba mantém o próprio item selecionado. O parâmetro `?visao=usuarios` (padrão) ou `?visao=grupos` define a aba aberta ao carregar a página; outro valor cai no padrão. O script atualiza o parâmetro ao trocar de aba, para que recarregar a página mantenha a aba atual.

- **Por usuário:** tabela (DataTables) com nome, usuário, grupos, quantidade de avulsas e situação. O botão **Gerenciar grupos e permissões** abre, abaixo da tabela, os cards **Grupos**, **Permissões avulsas** e **Permissões herdadas dos grupos** (com o selo "Herdada", sem remoção).
- **Por grupo:** tabela com os grupos de `grupos_alterar`, a descrição e as quantidades de membros e de usuários com avulsas do grupo. O botão **Gerenciar grupo** abre os cards **Membros**, **Permissões avulsas deste grupo** (usuários fora do grupo com avulsas dele, `no_grupo: false`) e **Permissões do grupo**.

As duas visões leem o mesmo estado (os quatro `GET`, carregados em paralelo) e montam a mesma requisição: a lista final completa de um usuário (estado atual mais ou menos um item), enviada a `/grupos` ou a `/permissoes`.

### 6.2 Regras de Habilitação

- Conta do próprio operador (`operador_id`) e contas do `superadmin`: tudo travado, com o motivo exibido.
- Grupo editável somente se estiver em `grupos_alterar`; avulsa editável somente se estiver em `permissoes_alterar` e não for herdada.
- Retirar do grupo quem tem `gerenciar.<grupo>`: desabilitado se `pode_remover_grupo_gerenciado` for falso; caso contrário, a confirmação avisa a remoção em cascata.
- Botão sem permissão aparece desabilitado, com o motivo no tooltip. Esconder ou desabilitar é conveniência: o servidor repete todas as regras.

### 6.3 Envio, CSRF e Erros

- Inclusões (grupo, membro, avulsa) abrem a modal [`modal-selecionar-acesso`](../../app/Views/permission/modals/modal-selecionar-acesso.php) para escolher o usuário e/ou o item e seguem por **Continuar para confirmação**. Remoções vão direto à confirmação.
- A confirmação usa a modal compartilhada `acesso/modals/modal-confirmar-senha-admin`, que envia um único `POST` form-urlencoded com `senha_admin`.
- Após **toda** resposta, o script atualiza a meta `X-CSRF-TOKEN` e os campos ocultos com `csrf.hash ?? csrf_hash`; o `custom.js` envia o cabeçalho a partir da meta.
- Sucesso só com `sucesso === true` no JSON. Se vier `avulsas_descartadas`, a página exibe um aviso listando cada permissão e o grupo que já a concede. Em seguida, os dados são recarregados e o item selecionado continua aberto.
- Recusas (`400`, `403`, `404`, `422`, `429`, `500`) mostram a `mensagem` do servidor na modal, sempre com `.text()`. Sem JSON: `401` ou redirecionamento ao login recarregam a página, e `403` (CSRF) pede para recarregar.

---

## 7. Referência dos Arquivos Implementados

- **Configuração e Catálogo**: [`app/Config/AuthGroups.php`](../../app/Config/AuthGroups.php)
- **Rotas**: [`app/Config/Routes.php`](../../app/Config/Routes.php)
- **Filtro de Permissão JSON**: [`app/Filters/PermissaoJsonFilter.php`](../../app/Filters/PermissaoJsonFilter.php)
- **Controller**: [`app/Controllers/PermissionController.php`](../../app/Controllers/PermissionController.php)
- **Service (Regras de Negócio)**: [`app/Services/PermissionService.php`](../../app/Services/PermissionService.php)
- **Model (Consultas de Grupos e Permissões)**: [`app/Models/GrupoUsuarioModel.php`](../../app/Models/GrupoUsuarioModel.php)
- **Helpers**: [`app/Helpers/autenticacao_helper.php`](../../app/Helpers/autenticacao_helper.php) e [`app/Helpers/validacao_de_request_helper.php`](../../app/Helpers/validacao_de_request_helper.php)
- **Tela**: [`app/Views/permission/index.php`](../../app/Views/permission/index.php), os partials `app/Views/permission/partials/_detalhe_usuario.php` e `_detalhe_grupo.php`, [`app/Views/permission/modals/modal-selecionar-acesso.php`](../../app/Views/permission/modals/modal-selecionar-acesso.php), [`public/assets/js/permission/index.js`](../../public/assets/js/permission/index.js) e [`public/assets/css/permission/index.css`](../../public/assets/css/permission/index.css)
- **Confirmação de senha**: [`app/Config/ConfirmacaoAdministrativa.php`](../../app/Config/ConfirmacaoAdministrativa.php)
- **Testes**: [`tests/unit/AuthGroupsTest.php`](../../tests/unit/AuthGroupsTest.php), [`tests/unit/PermissionServiceTest.php`](../../tests/unit/PermissionServiceTest.php) e [`tests/feature/PermissionRotasTest.php`](../../tests/feature/PermissionRotasTest.php)
