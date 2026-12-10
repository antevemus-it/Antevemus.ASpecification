# Audited Entities: the Change Trail of Every Write

### 17.4. Audited Entities: the Change Trail of Every Write (Module 55)

`#[Audited]` on an entity makes every write through `PdoRepository` leave a record: the operation, and for each column the value before and the value after, inside the transaction of the write. The application gives the trail (a table, through `PdoAuditTrail`) and who is writing; the library knows no session and no tenant. Since 2.20.0.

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

$trail = new PdoAuditTrail($pdo);              // table of resources/sql/audit_trail.ansi.sql
$customers = PdoRepository::forEntity($pdo, Customer::class)
    ->withAuditTrail($trail, new StaticAuditActorProvider('ana.lima', ['tenant' => 'acme']));

$customer = new Customer('Ana', 'ana@example.com', 'x1');
$customers->put($customer);                    // insert
$customer->email = 'ana@acme.test';
$customer->passwordHash = 'x2';
$customers->put($customer);                    // update: the email and the password
$customers->put($customer);                    // nothing changed: no record

foreach ($trail->recordsOf(Customer::class, (string) $customer->getEntityId()) as $change) {
    echo $change->operation->value, ': ', implode(', ', $change->columns()), PHP_EOL;
}
// insert: id, name, email, password_hash
// update: email, password_hash

$change->oldValue('email');                    // 'ana@example.com'
$change->isRedacted('password_hash');          // true
$change->newValue('password_hash');            // RedactedValue: it changed, its values are not kept
$change->actor;                                // 'ana.lima'
```

- **What is recorded.** An `insert` carries the new values; a `delete` (a `DELETE`, or the soft removal of a live row) the previous ones; an `update` only the columns that changed, both values. An update that changes nothing, or only excluded columns, records nothing. A soft-removed row written back again is an `update` of its mark. The values are the ones stored in the columns, as the driver returns them, so the trail does not depend on the PHP class.
- **Sensitive data.** A sensitive column is recorded as changed with `RedactedValue` in place of its values: the trail tells who changed the password and when, never the password. Sensitive are the columns of `#[Audited(sensitive: [...])]`, the ones `SensitiveNamePolicy` recognizes by the name of the column or the property (on by default, nothing to configure: `password`, `senha`, `secret`, `token`, `salt`, `pin`, `otp`, `cvv`, `credential`, `api key`, `private key` and their variants, in snake_case or camelCase) and the ones a policy of your own recognizes by name or by value, given to `withSensitiveData(ISensitiveDataPolicy $policy)` (`replaceDefault: true` drops the names; the mapping still applies). A policy that recognizes a value hides the column when the old or the new value is sensitive, so a document written in a free-text column is hidden too; a satellite adds the documents of its country this way. `exclude: [...]` leaves a column out of the records altogether (a large content). The same records reach `onChange()`.
- **Every write path.** `put()`, `putAll()`, `update()`, `insertAll()`, `remove()`, `forceRemove()`, `updateWhere()` and `removeAllEntitiesSpecifiedBy()` (compiled or evaluated in memory) record one change per row, and so do the cascades, through the repository of the children (give it its own trail). The links of a `ManyToMany` are not entities and are not recorded (to record them, see example 17.5).
- **Inside the transaction.** The records are written in the transaction of the write: with `PdoAuditTrail` on the same connection, a rollback of the write takes its records with it, and a failure of the trail rolls the write back. An audited entity without `withAuditTrail()` is refused (`AuditTrailMissingException`) before any statement.
- **The cost.** The rows are read before and after the statements (in `put()` the read before replaces the existence check that was already there). An entity that is not audited, and has no `onChange()` listener, runs exactly the statements it ran before.
- **Who and where.** `IAuditActorProvider` answers `actor()` and `context()` for each write: in a web request, the login and the tenant of the session; `StaticAuditActorProvider` for jobs and tests. Without one, the actor is `null` and the context empty.
- **The trail.** `IAuditTrail::record(ChangeRecord)`; `PdoAuditTrail` (table, schema and column map like the other stores of the library; changes and context in JSON, a binary value as `{"$base64": ...}`) and `InMemoryAuditTrail` are readable (`recordsOf()`, oldest first). `Auditing\Testing\AuditTrailContractTestCase` is the battery for a trail of your own.
- **`onChange()`.** `$repository->onChange(fn(ChangeRecord $change, PdoRepository $repository) => ...)` receives every change record of the repository, audited or not (for an entity that is not audited, with every column), after the trail and inside the transaction.

### 17.5. Auditing a Link: the Association Entity (Module 55)

A `#[ManyToMany]` writes only its join table, so linking or unlinking two audited entities records nothing: neither of their rows changes. When a link needs a trail (who added a user to a project, with which role, who removed them), make the join table an entity of its own, an association entity, and mark it `#[Audited]`. Each link is then a row with its own identifier: created, changed and undone through its repository, one change record each.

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
$members->put($link);                          // insert: the link was created
$link->role = 'owner';
$members->put($link);                          // update: role
$members->remove($link);                       // delete: the link was undone

foreach ($trail->recordsOf(ProjectMember::class, (string) $link->getEntityId()) as $change) {
    echo $change->operation->value, ': ', implode(', ', $change->columns()), PHP_EOL;
}
// insert: id, project_id, user_id, role
// update: role
// delete: id, project_id, user_id, role
```

- **The table.** The join table gains an identifier of its own (here `IdStrategy::Auto`; a ULID works the same) and keeps a `UNIQUE (project_id, user_id)` constraint, so a pair is still linked once.
- **Reaching the links.** In place of the `#[ManyToMany]`, the project reaches its links with `#[OneToMany(ProjectMember::class, mappedBy: 'projectId')]`, and each link reaches the user with a `#[ManyToOne]`; `with()` loads both in batch, as in example 17.3.
- **Columns of the link.** The link can carry what a join table cannot: a role, who invited, since when. Those columns are audited like any other, sensitive ones included.
