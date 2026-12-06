# Permissões (CodeIgniter Shield)

Base: Manual Calama Devs, capítulo 6 (camadas e Filters) e item 11.3 (permissões). Em caso de dúvida, o manual prevalece.

## Onde ficam e Política de Precedência

| O quê | Onde | Finalidade e Precedência |
|---|---|---|
| Catálogo base do sistema (código versionado) | `app/Config/AuthGroups.php`, propriedade `$permissions` | **Fonte primária de verdade** para permissões nativas e estáveis (`origem = 'sistema'`). Identificadores integrados são soberanos e imutáveis. |
| Persistência e catálogo completo | tabela `permissoes` | Armazena permissões de sistema e comporta permissões customizadas (`origem = 'customizada'`), com campos de autoria e exclusão lógica. |
| Carga inicial de permissões | `app/Database/Seeds/PermissoesSeeder.php` | Seeder idempotente que popula a tabela `permissoes` a partir do código versionado. |
| Catálogo ativo em runtime (Shield) | `Config\AuthGroups` (merge em memória) | Mantém as permissões nativas do código e acrescenta as permissões ativas do banco cujos identificadores não estão no catálogo nativo. **Nunca grave `AuthGroups.permissions` via `setting()`**: isso pode sobrepor o catálogo versionado. |
| Matriz de grupos | `app/Config/AuthGroups.php`, propriedade `$matrix` | Concessão explícita por grupo; incluir uma permissão no catálogo não a concede automaticamente (menor privilégio). |
| Vínculos de usuário | tabelas do Shield `auth_groups_users` e `auth_permissions_users` | Associação individual ou por grupo. |

### Processo de Reconciliação e Prevenção de Inconsistências (Anti-drift)

O Shield recusa (`AuthorizationException`) qualquer permissão atribuída a um usuário que não conste em seu catálogo ativo. Para conciliar segurança, versionamento e flexibilidade administrativa:
1. **Prioridade absoluta do código:** Toda permissão definida em `AuthGroups.php` é soberana. O processo de reconciliação (`PermissaoService::sincronizarCatalogo()`) garante que permissões de código ausentes na tabela sejam cadastradas como `sistema`, sem jamais sobrepor as definições versionadas nem permitir alteração de identificadores.
2. **Merge em memória:** O construtor de `Config\AuthGroups` lê as permissões ativas da tabela `permissoes` e acrescenta a `$permissions` apenas as que não são nativas, independentemente do campo `origem`. O `sincronizarCatalogo()` remove a configuração residual `AuthGroups.permissions` de `settings`.
3. **Imutabilidade total e gerenciamento controlado:** Os identificadores e definições de permissão são estritamente controlados pelo sistema. A criação e a manutenção de permissões ocorrem por configurações em código (`Config\AuthGroups`), migrations e seeds, preservando permanentemente os vínculos de autorização e evitando bypass acidental ou inconsistências com regras de rotas.

## Área administrativa de grupos e permissões

As rotas desta área exigem sessão autenticada e conta ativa.

- **Consulta de grupos:** O item **Permissões** na barra lateral e a tela `/admin/permissoes` exigem `grupos.consultar`, assim como a listagem JSON e a consulta individual. Os links **Grupos ativos/inativos** abrem a mesma tela com outro filtro de situação e ficam sob a mesma permissão da rota.
- **Criação de grupo:** Abrir e enviar o formulário em `/admin/permissoes/grupos/novo` exige `grupos.criar`. O envio valida os dados e só permite atribuir permissões efetivas do operador. O grupo, os vínculos com as permissões e o evento de auditoria são gravados na mesma transação.
- **Reativação de grupo:** A operação exige `grupos.reativar`. Para acessá-la pela listagem de inativos, é preciso também ter `grupos.consultar`.
- **Catálogo de permissões:** O formulário de grupo usa `PermissaoService::listarPermissoes()` para carregar o catálogo e registrar as permissões nativas ausentes na tabela `permissoes` com `origem = 'sistema'`. A interface administrativa ainda não oferece criação nem edição de permissões.

## Área administrativa de contas e convites

- **Acesso à tela:** A página `/admin/acessos` e o item **Acessos** na barra lateral exigem `contas.consultar` ou `contas.criar`.
- **Consulta de contas:** A tabela de usuários, os links de alternância entre ativos e inativos e a rota `/admin/acessos/listar` exigem `contas.consultar`. Quem tem apenas `contas.criar` pode abrir a tela para trabalhar com convites, sem carregar a listagem de contas.
- **Emissão e reenvio de convites:** O botão **Adicionar Usuário** e as operações de emitir ou reenviar convites exigem `contas.criar`. Para escolher grupos além do padrão ao emitir um convite, é preciso também ter `acessos.administrar`.
- **Consulta de convites:** A rota `/admin/convites/listar` aceita `contas.criar` ou `acessos.administrar`. O botão **Convites** segue essa mesma regra para quem pode abrir a tela **Acessos**.

## Convenção de nomes

- Formato `contexto.acao`: o contexto é o recurso, no plural (`contas`, `acessos`), e a ação é um verbo no infinitivo (`consultar`, `criar`, `administrar`).
- Português, minúsculas, sem acento; `snake_case` se uma parte tiver mais de uma palavra. O Shield converte a permissão consultada para minúsculas, então um identificador com maiúscula nunca seria reconhecido.
- Um identificador por ação. Não reaproveite uma permissão existente para outra ação.
- Descrição em português, curta, começando com verbo e dizendo o que a permissão libera.
- Identificador integrado é **estável**: não renomeie nem remova. O código e os vínculos gravados no banco dependem dele. Se precisar, abra uma issue própria com plano para atualizar `auth_permissions_users`.
- Só declare a permissão na issue que entrega a funcionalidade que a usa. Não declare permissões de módulos futuros.

## Catálogo atual

| Identificador | Descrição | Grupos |
|---|---|---|
| `contas.consultar` | Consultar a lista e os dados das contas de usuário | `superadmin`, `admin` |
| `contas.criar` | Criar novas contas de usuário | `superadmin`, `admin` |
| `contas.editar` | Editar nome de outras contas e solicitar troca excepcional de e-mail com justificativa e confirmação no novo endereço | `superadmin`, `admin` |
| `contas.desativar` | Desativar contas de usuário | `superadmin` |
| `contas.reativar` | Reativar contas de usuário | `superadmin` |
| `acessos.administrar` | Conceder e remover grupos e permissões das contas de usuário | `superadmin` |
| `grupos.consultar` | Consultar grupos e a quantidade de integrantes | `superadmin` |
| `grupos.criar` | Criar grupos de usuários | `superadmin` |
| `grupos.editar` | Editar o nome e a descrição de grupos | `superadmin` |
| `grupos.desativar` | Desativar grupos ativos | `superadmin` |
| `grupos.reativar` | Reativar grupos inativos | `superadmin` |

- `acessos.administrar` fica num contexto separado de `contas` para que uma concessão a `contas` nunca libere, por engano, a administração de acessos.
- `contas.consultar` protege a listagem de contas. Sem `acessos.administrar`, o operador pode consultar a própria conta e contas abaixo de seu nível na hierarquia, incluindo nas buscas e contagens.
- `grupos.criar` já protege o formulário de novo grupo. `grupos.editar` e `grupos.desativar` estão no catálogo, mas as operações correspondentes ainda não estão disponíveis.
- A matriz concede cada permissão de forma explícita, sem curinga (`contas.*`). Assim fica verificável quem tem cada permissão, e uma permissão nova só chega a um grupo por decisão registrada na entrega.
- Os grupos `developer`, `user` (grupo padrão de quem se cadastra) e `beta` não têm permissões administrativas (menor privilégio, manual 11.3).

## Como checar

### 1. Na rota, com o filtro `permission` (principal)

Proteja cada rota restrita do Hub e dos módulos integrados com os filtros do Shield, inclusive endpoints de formulário, AJAX e API. Use o autenticador apropriado (nas rotas web do Hub, `session`) e a permissão específica da ação quando exigida. No fluxo web, o filtro `permission` redireciona para `/login` sem login e, sem a permissão, para `Auth::$redirects['permission_denied']` (hoje, `/`) com a mensagem na chave `error`.

```php
// app/Config/Routes.php (exemplo)
$routes->group('', ['filter' => 'session'], static function (\CodeIgniter\Router\RouteCollection $routes): void {
    $routes->get('contas', 'ContaController::index', ['filter' => 'permission:contas.consultar']);
    $routes->post('contas', 'ContaController::salvar', ['filter' => 'permission:contas.criar']);
});
```

Com mais de uma permissão (`permission:contas.consultar,contas.criar`), basta o usuário ter **uma** delas. Não use esse formato se a operação exigir todas: verifique cada permissão requerida no back-end.

### 2. No Service, em operação sensível

Em operações sensíveis, valide novamente no Service **antes de executar a regra de negócio ou escrever dados**. Use a permissão efetiva do Shield com `can()`: o usuário pode recebê-la pela matriz do grupo ou por concessão individual, desde que ela esteja no catálogo ativo. Não substitua essa verificação por uma checagem de nome de grupo, dado enviado pelo cliente ou flag da interface. Devolva o retorno padronizado (manual 6.10.2).

```php
if (! auth()->user()?->can('acessos.administrar')) {
    return [
        'sucesso'  => false,
        'tipo'     => 'permissao',
        'codigo'   => 'ACESSOS_SEM_PERMISSAO',
        'mensagem' => 'Sem permissão para administrar acessos.',
    ];
}
```

Permissão para a ação não garante acesso a todos os registros. Quando houver escopo por usuário, vínculo ou módulo, confira-o no servidor antes de consultar, alterar, excluir ou devolver o registro. Em ações que administram acessos, confira também se o ator pode alterar o alvo e conceder ou revogar os grupos e permissões solicitados; não permita autoelevação nem concessões além do escopo autorizado.

Operações que alteram a conta de outra pessoa exigem ainda a confirmação da senha do próprio operador. O `ConfirmacaoAdministrativaService` confere a sessão, a permissão da ação, a senha e o limite de tentativas na mesma requisição, antes de qualquer escrita; a senha correta nunca substitui a permissão. Veja o [guia de confirmação administrativa](../autorizacao/confirmacao-administrativa.md).

### 3. Na View, só para exibir ou esconder

O Controller entrega o resultado pronto para apresentação. A View só usa `if` (manual 9.4). Ocultar menu, botão ou formulário não protege a operação contra requisições diretas.

```php
// Controller
return view('contas/index', ['podeCriarConta' => auth()->user()->can('contas.criar')]);
```

```php
<!-- View -->
<?php if ($podeCriarConta) : ?>
    <a href="<?= site_url('contas/cadastrar') ?>" class="btn btn-primary">Nova conta</a>
<?php endif ?>
```

### 4. Para atribuir a um usuário

Prefira atribuir pelo grupo. Use a permissão individual só como exceção justificada.

```php
$usuario->addGroup('admin');
$usuario->addPermission('contas.consultar');
```

No ambiente local, também dá para usar o comando do Shield: `php spark shield:user addgroup -n nome.usuario -g admin`.

## Como acrescentar uma permissão

As permissões nativas são declaradas e versionadas no código.

1. Confirme que a issue entrega a funcionalidade que vai usar a permissão.
2. Escolha o identificador seguindo a convenção e confira no catálogo que ainda não existe permissão para a mesma ação.
3. Acrescente em `$permissions` (`app/Config/AuthGroups.php`), com descrição em português.
4. Conceda aos grupos em `$matrix`, explicitamente e pelo menor privilégio.
5. Execute o seeder (`php spark db:seed PermissoesSeeder`) para atualizar a tabela local. A consulta ao catálogo de permissões no formulário de novo grupo também reconcilia permissões de código ausentes na base.
6. Proteja a rota com `permission:` e repita a checagem no Service quando a operação for sensível.
7. Teste (automatizado e manual), inclusive acesso direto negado, conforme o [roteiro de testes](validacao-e-testes.md), e atualize a tabela deste documento.
8. Na descrição da entrega, marque "Altera permissões ou regras de acesso" e informe quais grupos receberam a permissão.
