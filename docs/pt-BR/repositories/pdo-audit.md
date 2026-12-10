# Entidades Auditadas: a Trilha de Alterações de Cada Escrita

### 17.4. Entidades Auditadas: a Trilha de Alterações de Cada Escrita (Módulo 55)

`#[Audited]` numa entidade faz cada escrita pelo `PdoRepository` deixar um registro: a operação e, para cada coluna, o valor antes e o valor depois, dentro da transação da escrita. A aplicação dá a trilha (uma tabela, pelo `PdoAuditTrail`) e quem está escrevendo; a biblioteca não conhece sessão nem tenant. Desde a 2.20.0.

```php
use Antevemus\ASpecification\Auditing\PdoAuditTrail;
use Antevemus\ASpecification\Auditing\StaticAuditActorProvider;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Audited;

#[Table('customer')]
#[Audited]
class Customer extends AbstractEntity
{
    #[Id(strategy: IdStrategy::Auto)]
    private ?int $id = null;

    public function __construct(
        #[Column] public string $name,
        #[Column] public string $email,
        #[Column('password_hash')] public string $passwordHash,
    ) {
        parent::__construct();
    }

    public function getEntityId(): ?int
    {
        return $this->id;
    }
}

$trail = new PdoAuditTrail($pdo);              // tabela de resources/sql/audit_trail.ansi.sql
$customers = PdoRepository::forEntity($pdo, Customer::class)
    ->withAuditTrail($trail, new StaticAuditActorProvider('ana.lima', ['tenant' => 'acme']));

$customer = new Customer('Ana', 'ana@example.com', 'x1');
$customers->put($customer);                    // inserção
$customer->email = 'ana@acme.test';
$customer->passwordHash = 'x2';
$customers->put($customer);                    // alteração: o e-mail e a senha
$customers->put($customer);                    // nada mudou: nenhum registro

foreach ($trail->recordsOf(Customer::class, (string) $customer->getEntityId()) as $change) {
    echo $change->operation->value, ': ', implode(', ', $change->columns()), PHP_EOL;
}
// insert: id, name, email, password_hash
// update: email, password_hash

$change->oldValue('email');                    // 'ana@example.com'
$change->isRedacted('password_hash');          // true
$change->newValue('password_hash');            // RedactedValue: mudou, os valores não ficam
$change->actor;                                // 'ana.lima'
```

- **O que é registrado.** Um `insert` leva os valores novos; um `delete` (um `DELETE`, ou a exclusão lógica de uma linha viva), os anteriores; um `update`, só as colunas que mudaram, com os dois valores. Uma alteração que não muda nada, ou só colunas excluídas, não registra nada. Uma linha marcada que volta a ser gravada é um `update` da marca. Os valores são os guardados nas colunas, como o driver os devolve, então a trilha não depende da classe PHP.
- **Dado sensível.** Uma coluna sensível é registrada como alterada, com `RedactedValue` no lugar dos valores: a trilha diz quem trocou a senha e quando, nunca a senha. São sensíveis as colunas de `#[Audited(sensitive: [...])]`, as que a `SensitiveNamePolicy` reconhece pelo nome da coluna ou da propriedade (ligada por padrão, nada a configurar: `password`, `senha`, `secret`, `token`, `salt`, `pin`, `otp`, `cvv`, `credential`, `api key`, `private key` e as variações, em snake_case ou camelCase) e as que uma política sua reconhece pelo nome ou pelo valor, dada a `withSensitiveData(ISensitiveDataPolicy $policy)` (`replaceDefault: true` tira os nomes; o mapeamento continua valendo). Uma política que reconhece valor esconde a coluna quando o valor antigo ou o novo é sensível, então um documento escrito numa coluna de texto livre também fica escondido; é assim que um satélite acrescenta os documentos do seu país. `exclude: [...]` deixa a coluna fora dos registros de vez (um conteúdo grande). Os mesmos registros chegam ao `onChange()`.
- **Todos os caminhos de escrita.** `put()`, `putAll()`, `update()`, `insertAll()`, `remove()`, `forceRemove()`, `updateWhere()` e `removeAllEntitiesSpecifiedBy()` (compilada ou avaliada em memória) registram uma alteração por linha, e as cascatas também, pelo repositório dos filhos (dê a ele a trilha dele). Os vínculos de um `ManyToMany` não são entidades e não são registrados (para registrá-los, veja o exemplo 17.5).
- **Dentro da transação.** Os registros são gravados na transação da escrita: com o `PdoAuditTrail` na mesma conexão, um rollback da escrita leva os registros junto, e uma falha da trilha desfaz a escrita. Entidade auditada sem `withAuditTrail()` é recusada (`AuditTrailMissingException`) antes de qualquer comando.
- **O custo.** As linhas são lidas antes e depois dos comandos (no `put()`, a leitura de antes substitui a conferência de existência que já existia). Uma entidade que não é auditada, e não tem ouvinte `onChange()`, roda exatamente os comandos de antes.
- **Quem e onde.** `IAuditActorProvider` responde `actor()` e `context()` a cada escrita: numa requisição web, o login e o tenant da sessão; `StaticAuditActorProvider` para jobs e testes. Sem ele, o autor é `null` e o contexto, vazio.
- **A trilha.** `IAuditTrail::record(ChangeRecord)`; `PdoAuditTrail` (tabela, esquema e mapa de colunas como os outros armazenamentos da biblioteca; alterações e contexto em JSON, um valor binário como `{"$base64": ...}`) e `InMemoryAuditTrail` são legíveis (`recordsOf()`, o mais antigo primeiro). `Auditing\Testing\AuditTrailContractTestCase` é a bateria para uma trilha sua.
- **`onChange()`.** `$repository->onChange(fn(ChangeRecord $change, PdoRepository $repository) => ...)` recebe todo registro de alteração do repositório, auditado ou não (para uma entidade não auditada, com todas as colunas), depois da trilha e dentro da transação.

### 17.5. Auditando um Vínculo: a Entidade de Associação (Módulo 55)

Um `#[ManyToMany]` grava só a tabela de junção, então vincular ou desvincular duas entidades auditadas não registra nada: as linhas delas não mudam. Quando um vínculo precisa de trilha (quem pôs um usuário num projeto, com que papel, quem o tirou), transforme a tabela de junção numa entidade própria, uma entidade de associação, e marque-a com `#[Audited]`. Cada vínculo passa a ser uma linha com identificador próprio: criado, alterado e desfeito pelo repositório dele, um registro de alteração para cada um.

```php
#[Table('project_member')]
#[Audited]
class ProjectMember extends AbstractEntity
{
    #[Id(strategy: IdStrategy::Auto)]
    private ?int $id = null;

    public function __construct(
        #[Column('project_id')] public int $projectId,
        #[Column('user_id')] public int $userId,
        #[Column] public string $role,
    ) {
        parent::__construct();
    }

    public function getEntityId(): ?int
    {
        return $this->id;
    }
}

$members = PdoRepository::forEntity($pdo, ProjectMember::class)
    ->withAuditTrail($trail, new StaticAuditActorProvider('ana.lima'));

$link = new ProjectMember(projectId: 7, userId: 42, role: 'editor');
$members->put($link);                          // inserção: o vínculo foi criado
$link->role = 'owner';
$members->put($link);                          // alteração: o papel
$members->remove($link);                       // exclusão: o vínculo foi desfeito

foreach ($trail->recordsOf(ProjectMember::class, (string) $link->getEntityId()) as $change) {
    echo $change->operation->value, ': ', implode(', ', $change->columns()), PHP_EOL;
}
// insert: id, project_id, user_id, role
// update: role
// delete: id, project_id, user_id, role
```

- **A tabela.** A tabela de junção ganha um identificador próprio (aqui `IdStrategy::Auto`; um ULID funciona igual) e mantém uma restrição `UNIQUE (project_id, user_id)`, para que um par continue vinculado uma vez só.
- **Chegando aos vínculos.** No lugar do `#[ManyToMany]`, o projeto chega aos vínculos por `#[OneToMany(ProjectMember::class, mappedBy: 'projectId')]`, e cada vínculo chega ao usuário por um `#[ManyToOne]`; o `with()` carrega os dois em lote, como no exemplo 17.3.
- **Colunas do vínculo.** O vínculo pode carregar o que uma tabela de junção não carrega: um papel, quem convidou, desde quando. Essas colunas são auditadas como qualquer outra, inclusive as sensíveis.
