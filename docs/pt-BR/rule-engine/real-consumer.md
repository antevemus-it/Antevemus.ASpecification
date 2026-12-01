# Motor de Regras para um Consumidor Real: Tipos Só Consulta, a Regra Mais Específica e Rótulos do Alvo

### 22. Motor de Regras para um Consumidor Real: Tipos Só Consulta, a Regra Mais Específica e Rótulos do Alvo (Módulo 36)

Desde a v2.5.0 o motor de regras cobre três coisas que um consumidor do catálogo escrevia à mão (forward 048, medido no consumidor real). **Tipos de regra "só consulta"**: um catálogo mistura regras que validam com linhas que só guardam um valor lido pela aplicação (janela do aviso, dia de pagamento, chave liga/desliga); o `registerLookupOnly()` declara esses tipos no código, o motor pula as regras deles em vez de derrubar o escopo inteiro com `MissingRuleHandlerException`, e o `getSkippedRules()` as lista. **A regra mais específica de um tipo**: o `RulePrecedence` escolhe, entre as regras ativas de um tipo, a do cenário pedido antes da genérica do escopo, depois restrição de plano antes de produto antes de nenhuma, depois a prioridade maior, depois o `code` menor; o `findRulesByType()` lê todos os cenários de um tipo numa consulta. **Um rótulo humano para o alvo**: o `labelled()` reporta cada falha contra um texto feito para o usuário, sem subclasse.

```php
use Antevemus\ASpecification\Engine\DynamicSpecificationEngine;
use Antevemus\ASpecification\Engine\InMemoryRuleCatalog;
use Antevemus\ASpecification\Engine\RuleDefinition;
use Antevemus\ASpecification\Engine\RulePrecedence;
use Antevemus\ASpecification\Engine\RuleSpecificationRegistry;
use Antevemus\ASpecification\Spec;

$catalog = new InMemoryRuleCatalog([
    new RuleDefinition(code: 'max_claims', name: 'Ongoing claims', ruleType: 'claim_max', intValue: 2, violationMessage: 'Too many ongoing claims.', scope: 'claim'),
    // Valores que a aplicação lê: não validam nada
    new RuleDefinition(code: 'notice_days', name: 'Notice window', ruleType: 'claim_notice', intValue: 30, scope: 'claim'),
    new RuleDefinition(code: 'notice_days_vacant', name: 'Notice window, vacant', ruleType: 'claim_notice', intValue: 45, scope: 'claim', scenario: 'vacant'),
]);
$facts = ['ongoing' => 3];

$registry = (new RuleSpecificationRegistry())
    ->registerClosure('claim_max', fn(RuleDefinition $rule) => Spec::property('ongoing', Spec::lessThanOrEqualTo($rule->getIntValue()))
        ->withCode($rule->getCode())
        ->because($rule->getViolationMessage())
        ->labelled("Ongoing claims: {$facts['ongoing']} (maximum {$rule->getIntValue()})"))
    ->registerLookupOnly('claim_notice');                       // sem isto: MissingRuleHandlerException

$engine = new DynamicSpecificationEngine($catalog, $registry);
$verdict = $engine->validate($facts, 'claim');
$failure = $verdict->getBlockingFailures()[0];
$failure->property;                                             // 'Ongoing claims: 3 (maximum 2)'
$failure->metadata['property_path'];                            // 'ongoing'
$engine->getSkippedRules()[0]->getCode();                       // 'notice_days'

// A regra mais específica de um tipo: a do cenário, senão a genérica do escopo
RulePrecedence::findRule($catalog, 'claim', 'claim_notice', 'vacant')->getIntValue();     // 45
RulePrecedence::findRule($catalog, 'claim', 'claim_notice', 'occupied')->getIntValue();   // 30
$byScenario = RulePrecedence::byScenario($catalog->findRulesByType('claim', 'claim_notice'), 'claim_notice');
array_map(fn(RuleDefinition $rule): int => $rule->getIntValue(), $byScenario);           // ['vacant' => 45]: uma leitura
```

- **Tipos só consulta** (`ILookupOnlyRuleTypes`, implementada pelo `RuleSpecificationRegistry`). A declaração fica no código, nunca no catálogo: uma coluna "este tipo não valida nada" deixaria quem edita uma linha desligar uma validação. Um tipo que ninguém declarou e ninguém trata continua `MissingRuleHandlerException` (um `rule_type` digitado errado, ou o handler esquecido de uma regra de bloqueio, nunca vira aprovação). Um tipo não pode ser só consulta e ter handler ao mesmo tempo: closure para tipo só consulta, ou o contrário, é recusada no registro (`RuleEngineException`), e um handler de classe cujo `supports()` aceite um tipo só consulta é "tipo de regra ambíguo" quando uma regra dele é compilada. Uma regra de tipo só consulta que tenha `spec_json` (exemplo 21) é validação: o documento vence o tipo. O `getSkippedRules()` é preenchido em toda compilação, em qualquer modo de validação do catálogo, na ordem do catálogo.
- **Precedência** (`RulePrecedence`, estática e pura). `mostSpecific($rules, $type, $scenario)` sobre regras já lidas; `findRule($catalog, $scope, $type, $scenario, $filters)` as lê numa consulta de um catálogo que implemente `IRuleTypeCatalog` (`InMemoryRuleCatalog`, `PdoRuleCatalog`), ou pelo `findRules()` filtrado pelo tipo em qualquer outro catálogo (mesma resposta, mais linhas lidas); `byScenario()` dá a regra mais específica de cada cenário (sem as genéricas) e `scenariosOf()` os cenários, em ordem de bytes. O desempate pelo `code` (a chave primária) torna a resposta independente da ordem em que as regras foram adicionadas ou lidas: antes, o catálogo em memória desempatava pela inserção e o PDO pelo `code`. O `findRulesByType($scope, $type, $filters)` aplica os mesmos filtros de escopo, produto, plano e vigência do `findRules()`, sem o cenário, em ordem de prioridade e depois `code`. A `IRuleCatalog` não ganha método, e o `findRules()` mantém a ordem dele (a ordem das falhas num veredito).
- **Rótulos** (`LabelledSpecification`; `$spec->labelled($label)` ou `Spec::labelled($label, $spec)`). Cada falha do resultado, de regra ou de erro de avaliação, recebe `property` = o rótulo e `metadata['label']`; a propriedade técnica vai para `metadata['property_path']`. A resposta, o `isError` e a exceção nunca mudam, e o rótulo nunca é SQL: o `toSql()`, o `toCriteria()`, o compilador ALinq e a álgebra veem a especificação rotulada. Rótulos aninhados: vence o de dentro (`allOf($a->labelled('A'), $b->labelled('B'))->labelled('Group')` reporta A e B, e Group só nomeia as falhas sem rótulo). `because()`/`withCode()` sobre o rótulo trocam a mensagem e o código de cada falha de regra, nunca de um erro de avaliação. O `simplify()` mantém o nó, o codec o grava como `{"t": "labelled", "label": "...", "s": {...}}` (documento que a 2.4.0 não lê), e uma regra vinculada reportada uma vez só (nenhuma falha com código) lista dois ou mais rótulos distintos em `metadata['labels']`.

### 22.4. O Estado de uma Regra e o Rótulo de um Grupo de Documentos (Módulo 51)

Desde a v2.17.0 o catálogo responde mais duas perguntas que um consumidor respondia à mão (forward 066, medido no consumidor real). **A regra está ligada, desligada ou ausente?** O `findRule()` lê só regras ativas, então uma regra desligada e uma que não existe eram o mesmo `null`, e uma aplicação que trata as duas de forma diferente (desligada é escolha de quem configura o catálogo e desliga a conferência; ausente, ou ligada só fora da vigência, é falta de configuração e barra a operação) lia a tabela por conta própria e refazia os filtros de escopo, cenário, produto e plano. O `RulePrecedence::findRuleState()` responde um `RuleState`: `kind` (`RuleStateKind::Active`, `Inactive` ou `Missing`), `rule` (exatamente a regra que o `findRule()` responde com os mesmos argumentos) e `inactive` (quando nenhuma regra vale, as regras desligadas que valeriam, na ordem da precedência; vazia quando o estado é Active). Desde a v2.18.0 (forward 068) a regra genérica decide entre desligada e ausente. **O rótulo de um documento pendente**: a descrição de um grupo de exigência de documentos, lida junto com as exigências.

```php
use Antevemus\ASpecification\Engine\PdoRuleCatalog;
use Antevemus\ASpecification\Engine\RulePrecedence;

// $pdo: as tabelas de resources/sql/rule_catalog.ansi.sql, com a migration opcional 2.17.0 do cabeçalho
$pdo->exec("INSERT INTO business_rule (code, name, rule_type, int_value, scope, product_code, plan_code, valid_from, valid_until, active) VALUES
    ('notice', 'Notice window', 'claim_notice', 30, 'claim', NULL, NULL, NULL, NULL, 'Y'),
    ('notice_gold', 'Notice window, gold plan', 'claim_notice', 60, 'claim', 'RENT', 'GOLD', NULL, NULL, 'N'),
    ('income_check', 'Income check', 'income_ratio', 30, 'claim', NULL, NULL, NULL, NULL, 'N'),
    ('max_rent', 'Maximum rent', 'max_rent', 9000, 'claim', NULL, NULL, '2025-01-01', '2025-12-31', 'Y')");
$pdo->exec("INSERT INTO document_requirement_group (id, code, scope, description) VALUES (1, 'income', 'claim', 'Proof of income of the tenant')");
$pdo->exec("INSERT INTO document_requirement (id, group_id, document_type_code) VALUES (1, 1, 'payslip')");

$catalog = new PdoRuleCatalog($pdo, columns: PdoRuleCatalog::COLUMNS_SINCE_2_17);
$gold = ['product_code' => 'RENT', 'plan_code' => 'GOLD', 'reference_date' => '2026-12-01'];

$notice = RulePrecedence::findRuleState($catalog, 'claim', 'claim_notice', null, $gold);
$notice->kind;                                          // RuleStateKind::Active: a genérica, como o findRule() responde
$notice->rule->getIntValue();                           // 30: a notice_gold, desligada, não a anula
$notice->inactive;                                      // []: procuradas só quando nenhuma regra vale (aqui, uma leitura)
RulePrecedence::restrictionOf($notice->rule);           // RuleRestriction::None

$income = RulePrecedence::findRuleState($catalog, 'claim', 'income_ratio', null, $gold);
$income->kind;                                          // RuleStateKind::Inactive: a conferência está desligada
$income->inactive[0]->getCode();                        // 'income_check'
RulePrecedence::findRuleState($catalog, 'claim', 'max_rent', null, $gold)->kind;       // RuleStateKind::Missing: ligada, fora da vigência
RulePrecedence::findRuleState($catalog, 'claim', 'max_term', null, $gold)->kind;       // RuleStateKind::Missing: nenhuma regra

$catalog->findDocumentRules('claim')[0]->getGroupDescription();                        // 'Proof of income of the tenant'
```

- **A decisão** (`findRuleState($catalog, $scope, $type, $scenario, $filters)`). Active quando o `findRule()` com os mesmos argumentos responde uma regra, e `rule` é essa regra, então os dois nunca divergem. Senão **a regra genérica decide** (desde a v2.18.0, forward 068: a regra sem plano e sem produto, `restrictionOf()` = `RuleRestriction::None`; com cenário, a genérica daquele cenário): Missing quando uma candidata genérica está ligada fora da vigência (falta, não escolha); senão Inactive quando uma candidata genérica está desligada; senão Missing. Candidata é uma regra do tipo, do escopo (ou global), do cenário pedido ou de nenhum, cujas restrições de produto e plano os filtros satisfazem; uma regra desligada só conta dentro da própria vigência (fora dela não há configuração). **A regra específica (de plano ou de produto) não decide nada**: desligada, sem genérica desligada, o estado é Missing (na v2.17.0 era Inactive), e ligada fora da vigência ela cede à genérica, como a precedência faria se ela não existisse (na v2.17.0 o estado era Missing). **Desligar a específica também não anula a genérica ligada**: o estado é Active com a genérica, como o `findRule()` responde. `inactive` lista todas as candidatas desligadas, as específicas inclusive, na ordem da precedência, também quando o estado é Missing: o que ligar. Quando uma regra vale (o caso comum) o catálogo é lido uma vez, pelo `findRule()`, e `inactive` fica vazia; só quando nenhuma vale a leitura abaixo é feita, e `inactive` preenchida.
- **A capacidade** (`IRuleStateCatalog`, uma interface à parte que estende `IRuleTypeCatalog`; `IRuleCatalog` e `IRuleTypeCatalog` não ganham método). O `findRulesByTypeWithInactive($scope, $type, $filters)` devolve as regras de um tipo, ligadas e desligadas, com o recorte de escopo, produto e plano do `findRulesByType()`; a vigência (`reference_date` e `PdoRuleCatalog::withAsOf()`) recorta só as desligadas, para que uma regra ligada fora da vigência se distinga de nenhuma regra. `InMemoryRuleCatalog` e `PdoRuleCatalog` a implementam (uma consulta: os predicados do `findRulesByType()` sem o `active = 'Y'`, a janela do `withAsOf()` só para as linhas desligadas), e o `CachedRuleCatalog::decorate()` a mantém (exemplo 23.2). O `findRuleState()` sobre um catálogo sem ela lança `LogicException` com o nome da capacidade: nunca responde Missing sem ter como saber.
- **O nível de uma regra** (`RulePrecedence::restrictionOf($rule)`): `RuleRestriction::Plan`, `Product` ou `None`, a leitura que a precedência faz (restrição de plano antes de produto antes de nenhuma), para um relatório que mostra em que nível a regra está. A ordem da precedência não muda.
- **O rótulo de um grupo de documentos** (`IDescribedDocumentRuleDefinition::getGroupDescription()`, uma interface à parte que estende `IDocumentRuleDefinition`, implementada pelo `DocumentRuleDefinition`). O `PdoRuleCatalog` lê a coluna `description` de `document_requirement_group` quando mandado (`columns: PdoRuleCatalog::COLUMNS_SINCE_2_17`, ou `['group_description' => '<coluna real>']`); sem o mapeamento o SQL do `findDocumentRules()` é o da 2.16.0 e a descrição é `null`. A coluna vem da migration opcional 2.17.0 do cabeçalho do DDL de referência: `ALTER TABLE document_requirement_group ADD COLUMN description VARCHAR(255);`.

### 22.5. O Estado da Matriz de Documentos (Módulo 53)

Desde a v2.18.0 a matriz de exigência de documentos responde a pergunta que uma regra responde desde a v2.17.0 (forward 068, pedido do consumidor real). O `findDocumentRules()` lê os grupos e as exigências ligados, então um escopo e um cenário sem grupo nenhum e um escopo e um cenário com todos os grupos desligados davam a mesma lista vazia: a tela que diz "exigências não configuradas" dizia isso também a quem as desligou de propósito, e separar os dois exigia ler `document_requirement_group` à mão. O `findDocumentMatrixState()` responde um `DocumentMatrixState`: `kind` (o `RuleStateKind` de uma regra: `Active`, `Inactive` ou `Missing`), `rules` (exatamente o que o `findDocumentRules()` responde com os mesmos argumentos), `inactiveGroups` e `inactiveRequirements`.

```php
use Antevemus\ASpecification\Engine\PdoRuleCatalog;
use Antevemus\ASpecification\Engine\RuleStateKind;

// $pdo: as tabelas de resources/sql/rule_catalog.ansi.sql
$pdo->exec("INSERT INTO document_requirement_group (id, code, scope, scenario, active) VALUES
    (1, 'pf_docs', 'person', 'pf', 'Y'),
    (2, 'pj_docs', 'person', 'pj', 'N'),
    (3, 'pj_partners', 'person', 'pj', 'Y'),
    (4, 'foreign_docs', 'person', 'foreigner', 'Y')");
$pdo->exec("INSERT INTO document_requirement (id, group_id, document_type_code, active) VALUES
    (1, 1, 'id_card', 'Y'),
    (2, 1, 'proof_of_address', 'N'),
    (3, 2, 'articles_of_association', 'Y'),
    (4, 3, 'partner_id', 'N')");

$catalog = new PdoRuleCatalog($pdo);

$pf = $catalog->findDocumentMatrixState('person', 'pf');
$pf->kind;                                              // RuleStateKind::Active
$pf->rules == $catalog->findDocumentRules('person', 'pf');                             // true: as mesmas exigências, na mesma ordem
$pf->inactiveRequirements[0]->label();                  // 'Document requirement "proof_of_address" of group "pf_docs"'

$pj = $catalog->findDocumentMatrixState('person', 'pj');
$pj->kind;                                              // RuleStateKind::Inactive: desligado, nada é exigido
$pj->inactiveGroups;                                    // ['pj_docs']
$pj->inactiveRequirements[0]->toString();               // '["pj_partners","partner_id",null]': a articles_of_association, num grupo desligado, não é listada
$catalog->findDocumentRules('person', 'pj');            // []: a mesma lista vazia de um cenário sem grupo nenhum

$message = fn(string $scenario): ?string => match ($catalog->findDocumentMatrixState('person', $scenario)->kind) {
    RuleStateKind::Active => null,
    RuleStateKind::Inactive => 'No document is required.',
    RuleStateKind::Missing => 'Document requirements are not configured.',
};
$message('pj');                                         // 'No document is required.'
$message('foreigner');                                  // 'Document requirements are not configured.': um grupo sem exigências
$message('mei');                                        // 'Document requirements are not configured.': nenhum grupo
```

- **A decisão.** Active quando `rules` não é vazia; senão Inactive quando um grupo que vale está desligado, ou uma exigência desligada pertence a um grupo que vale e está ligado (escolha de quem configura a matriz: nada é exigido); senão Missing (nenhum grupo vale, ou só grupos ligados sem exigência nenhuma: falta, não escolha). Escopo e cenário casam como no `findDocumentRules()`: o escopo exato, e o grupo sem cenário vale para todos os cenários. Ao contrário do estado de uma regra (exemplo 22.4) não há nível genérico: as exigências de todos os grupos que valem se somam, e desligar uma é sempre escolha.
- **As listas.** `inactiveGroups`: os códigos dos grupos que valem e estão desligados, em ordem de bytes. `inactiveRequirements`: as chaves (`DocumentRequirementKey`, a chave natural do editor auditado do exemplo 25.4) das exigências desligadas dentro de grupos que valem e estão ligados, ordenadas por grupo, tipo de documento e conjunto alternativo; a exigência de um grupo desligado não é listada, o que foi desligado é o grupo. As duas vêm preenchidas em qualquer estado, então uma matriz Active também diz o que mais foi desligado; o `DocumentRequirementEditor::setGroupActive()` e o `setRequirementActive()` as religam.
- **A capacidade** (`IDocumentMatrixStateCatalog`, uma interface à parte; o `IRuleCatalog` não ganha método e o `findDocumentRules()` não ganha parâmetro). O `PdoRuleCatalog` lê o estado numa consulta: os grupos do escopo e do cenário com LEFT JOIN nas exigências (o grupo sem exigência também vem), cada chave comparada pelo banco como no `WHERE` do `findDocumentRules()`, cujo SQL não muda; as linhas passam pelo `InMemoryRuleCatalog`, então `rules` é o `findDocumentRules()` por construção. O `InMemoryRuleCatalog` também a implementa, com `addDocumentGroup($code, $scope, $scenario, $active)` para declarar um grupo, desligado ou sem exigências (a exigência cujo grupo não foi declarado pertence a um grupo ligado, como antes; a de um grupo desligado sai do `findDocumentRules()`, como no join do banco). O `CachedRuleCatalog::decorate()` mantém toda capacidade do catálogo: `CachedRuleStateDocumentMatrixCatalog` para os dois catálogos da lib (ainda um `CachedRuleStateCatalog`), `CachedRuleTypeDocumentMatrixCatalog` e `CachedDocumentMatrixCatalog` para um catálogo seu; o estado vai para o cache com chaves próprias, e as entradas das outras leituras mantêm o formato.
