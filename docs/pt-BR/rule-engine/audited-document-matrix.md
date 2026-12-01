# Mudanças Auditadas na Matriz de Documentos: Grupos, Exigências e Histórico

### 25.4. Versões de Grupos e Exigências (Módulo 52)

Desde a v2.17.0 a matriz de documentos exigidos que o `PdoRuleCatalog::findDocumentRules()` lê tem o mesmo caminho de escrita auditado das regras ([Mudanças auditadas](audited-changes.md), exemplo 25): o `DocumentRequirementEditor`. Cada mudança de um grupo (`document_requirement_group`) ou de uma exigência (`document_requirement`) cria uma nova **versão** da linha, com a **foto** completa dela, o hash dessa foto e o **motivo**, numa transação. "A versão 2 da exigência RG do grupo rent_docs" passa a ser uma linha do histórico, que se pode citar como era quando valeu.

```php
use Antevemus\ASpecification\Engine\DocumentRequirementEditor;
use Antevemus\ASpecification\Engine\DocumentRequirementKey;
use Antevemus\ASpecification\Engine\Exceptions\StaleRuleChangeException;
use Antevemus\ASpecification\Engine\PdoDocumentRequirementStore;
use Antevemus\ASpecification\Engine\PdoRuleCatalog;

// $pdo: as tabelas de resources/sql/rule_catalog.ansi.sql, depois da migração 2.17.0 do cabeçalho;
// o grupo rent_docs (escopo contract) exige RG, e CPF ou CNH (qualquer um do conjunto alternativo identity)
$catalog = new PdoRuleCatalog($pdo);
$editor = new DocumentRequirementEditor(PdoDocumentRequirementStore::forCatalog($pdo, $catalog));

$rg = new DocumentRequirementKey('rent_docs', 'RG');
$v2 = $editor->updateRequirement($rg, ['condition_expression' => 'person_type=individual'], 'RG only for individuals', actor: 'ana');

$r1 = $v2->version;                                                       // 2: a versão 1 é a linha de base gravada antes
$r2 = $v2->changedFields;                                                 // ['condition_expression']
$r3 = $editor->revision($rg, 1)?->definition()?->getConditionExpression(); // null: a versão 1 como era
$r4 = $v2->entityKey;                                                     // '["rent_docs","RG",null]'

$editor->setGroupActive('rent_docs', false, 'Matrix under review by the legal team', actor: 'bia');
$r5 = count($editor->history($rg));               // 2: desligar o grupo não gravou revisão da RG
$r6 = $catalog->findDocumentRules('contract');    // []: o grupo está desligado, e as exigências dele também

try {
    $editor->updateRequirement($rg, ['sort_order' => 5], 'A screen opened before the last change', expectedVersion: 1);
} catch (StaleRuleChangeException $e) {
    $r7 = $e->getMessage(); // Document requirement "RG" of group "rent_docs" changed since it was read (version 1, now 2): reload and try again.
}
```

- **A migração** é aditiva e opcional, no cabeçalho de `resources/sql/rule_catalog.ansi.sql`, independente da 2.13.0: `ALTER TABLE document_requirement_group ADD COLUMN version INTEGER DEFAULT 1 NOT NULL CHECK (version >= 1)`, o mesmo em `document_requirement`, e `CREATE TABLE IF NOT EXISTS document_requirement_change (...)`. Sem ela nada da biblioteca muda: o `PdoRuleCatalog` lê a matriz com o mesmo SQL de antes, e o editor se recusa a trabalhar com uma mensagem que aponta esse cabeçalho (ele confere antes de cada chamada). O `PdoDocumentRequirementStore::forCatalog()` grava as tabelas e as colunas que aquele catálogo lê, com o mesmo mapa de colunas (inclusive os nomes em português da 1.6.x); o `InMemoryDocumentRequirementStore` é o mesmo contrato em memória.
- **Identidade.** Um grupo é o código dele. Uma exigência é a chave natural dela, `DocumentRequirementKey`: o código do grupo, o tipo de documento e o conjunto alternativo (null quando não tem), o único do DDL de referência com o código do grupo no lugar do `group_id`. O id numérico nunca é a identidade: uma recarga da matriz por script não o preserva. No histórico, uma exigência é o texto canônico da chave, o array JSON `["rent_docs","RG",null]` (`toString()`, lido de volta por `fromString()`); a forma é contrato. Um conjunto alternativo NULL não é único na maioria dos bancos: uma chave com duas linhas é recusada, nunca gravada.
- **Escrita.** `setGroupActive($code, $active, $reason)`, `updateGroup($code, $changes, $reason)` para a descrição e a ordem do grupo (`description`, `sort_order`), `setRequirementActive($key, $active, $reason)` e `updateRequirement($key, $changes, $reason)` para `requirement_mode`, `condition_expression` e `sort_order`. Não há criação nem exclusão, e as colunas que identificam uma linha ou definem o alcance dela (o código, o escopo e o cenário de um grupo; o grupo, o tipo de documento e o conjunto alternativo de uma exigência) nunca mudam: vêm por uma migration da aplicação, e depois `adopt()`. Qualquer outra coluna, `active` num update ou um valor do tipo errado é `InvalidArgumentException`, que cita a linha e a coluna e nunca repete o valor.
- **Conferido antes de gravar**, dentro da transação: um modo diferente de `all` exige conjunto alternativo (o `CHECK` do DDL, dito antes de o banco recusar); a condição é aparada, vazia vira null, tem até 255 caracteres e precisa ser uma guarda que o motor avalia (`<propriedade>=<valor>`, `<propriedade><><valor>`, `<propriedade>!=<valor>`: a gramática do `DocumentLeafSpecification`). Uma mudança que deixa a linha como está, e uma linha já no estado pedido, são `StaleRuleChangeException`.
- **Compare-and-set da versão.** Toda mudança é `UPDATE ... SET ..., version = version + 1 WHERE ... AND version = ?`: de duas mudanças da mesma versão, uma vence e a outra recebe `StaleRuleChangeException`. O `expectedVersion` é a versão que a tela mostrou (null = a lida na transação).
- **Um grupo e as exigências dele.** O estado efetivo de uma exigência é o dela E o do grupo, como o catálogo lê. Desligar um grupo é uma versão só do grupo: a foto das exigências não muda, então nenhuma revisão delas é gravada.
- **A foto** (`DocumentRequirementSnapshot`) é o JSON de todas as colunas da linha, `version` e `active` inclusive, chaves em ordem alfabética, null escrito; a foto de uma exigência leva também o código, o escopo e o cenário do grupo, para a revisão ser legível sozinha. A foto de um grupo sempre tem a chave `description`: a descrição do grupo quando o store a guarda, null quando não (abaixo). O hash é `sha256:` e 64 dígitos hexadecimais, o mesmo em todo banco e na memória; mudar a forma é MAJOR. O `DocumentRequirementRevision::isIntact()` recalcula o hash, e o `definition()` dá a exigência daquela versão como o catálogo a lê.
- **A descrição do grupo** é a coluna opcional da mesma versão (`ALTER TABLE document_requirement_group ADD COLUMN description VARCHAR(255)` no cabeçalho do DDL; lida pelo catálogo com `PdoRuleCatalog::COLUMNS_SINCE_2_17`, que mapeia para ela o canônico `group_description`). O store a guarda quando o mapa de colunas tem `group_description`: o `forCatalog()` o pega de um catálogo montado com `COLUMNS_SINCE_2_17` (`supportsGroupDescription()`; o store em memória sempre a guarda). Aí o `updateGroup($code, ['description' => ...])` a apara, vazia vira null, e ela tem até 255 caracteres (`DESCRIPTION_MAX_LENGTH`); a mensagem de uma recusa nunca a repete. Sem o mapa, a foto fica com a descrição nula e o `updateGroup()` recusa `description` com uma mensagem que diz que o mapa falta.
- **Mapear a descrição depois que o histórico existe.** As fotos gravadas sem o mapa têm a descrição nula. Ligado o mapa, um grupo que já tem descrição deixa de ser a foto da versão dele: o `findDrift()` o mostra como `modified`, e o editor se recusa a mudá-lo até a versão subir. A saída, só com a API que já existe: levantar à mão a versão desses grupos (`UPDATE document_requirement_group SET version = version + 1 WHERE description IS NOT NULL`) e depois o `adopt(null, ...)` grava a linha de base de cada um, com a descrição. Os grupos sem descrição, e todas as exigências (cuja foto não leva a descrição do grupo), não são afetados.
- **Em comum com o editor de regras:** o motivo (de 10 a 1000 caracteres, espaços em sequência viram um), a origem (`ORIGIN_UI`, `ORIGIN_MIGRATION`, `ORIGIN_SCRIPT` ou a da aplicação), o autor e três exceções com o mesmo sentido, `StaleRuleChangeException`, `InvalidRuleChangeReasonException` e `RuleCatalogStoreException` (a operação e o SQLSTATE; a mensagem do driver fica na exceção anterior). O `getRuleCode()` de qualquer exceção da matriz é a chave do grupo ou da exigência no histórico.
- **Histórico.** `currentGroup($code)`, `currentRequirement($key)`, `revision($codeOrKey, $version)` e `history()`: de um grupo (o código), de uma exigência (a chave), de todos os grupos ou de todas as exigências (`DocumentRequirementEntity::Group`, `::Requirement`) ou da matriz inteira (null), da mais recente para a mais antiga. O histórico de um grupo não inclui as revisões das exigências dele.

### 25.5. Linhas de Antes, Mudanças Feitas à Mão e uma Guarda da Mudança

Uma linha da matriz que existia antes da migração tem a versão 1 e nenhum histórico. A primeira mudança dela pelo editor grava, na mesma transação e antes da linha da mudança, uma revisão `baseline` com a foto da versão atual; o `adopt()` grava essas linhas de base sem mudar nada. O `findDrift()` lista todo grupo e toda exigência cuja linha não é a foto da última versão do histórico, e a guarda da mudança decide, antes de qualquer gravação, se uma mudança pode passar.

```php
use Antevemus\ASpecification\Engine\DocumentRequirementChangeCandidate;
use Antevemus\ASpecification\Engine\DocumentRequirementDrift;
use Antevemus\ASpecification\Engine\DocumentRequirementRevision;
use Antevemus\ASpecification\Engine\Exceptions\DocumentRequirementChangeRefusedException;
use Antevemus\ASpecification\Engine\Exceptions\DocumentRequirementDriftException;
use Antevemus\ASpecification\Engine\RuleChangeKind;
use Antevemus\ASpecification\Spec;
use InvalidArgumentException;

try {
    $editor->updateRequirement($rg, ['requirement_mode' => 'any'], 'RG becomes an alternative');
} catch (InvalidArgumentException $e) {
    $r1 = $e->getMessage(); // Document requirement "RG" of group "rent_docs": a requirement_mode other than all needs an alternative_set_code, ...
}

$adopted = $editor->adopt(null, 'The matrix before the audited path');
$r2 = array_map(static fn(DocumentRequirementRevision $baseline): string => $baseline->entityKey . '@' . $baseline->version, $adopted);
// ['["rent_docs","CNH","identity"]@1', '["rent_docs","CPF","identity"]@1']: rent_docs e RG já tinham linha de base

$pdo->exec("UPDATE document_requirement SET sort_order = 9 WHERE document_type_code = 'CPF'"); // um UPDATE à mão
$r3 = array_map(static fn(DocumentRequirementDrift $drift): string => $drift->entityKey . ':' . $drift->kind->value, $editor->findDrift());
// ['["rent_docs","CPF","identity"]:modified']
try {
    $editor->setRequirementActive(new DocumentRequirementKey('rent_docs', 'CPF', 'identity'), false, 'CPF no longer accepted');
} catch (DocumentRequirementDriftException $e) {
    $r4 = $e->getDrift()->kind; // RuleDriftKind::Modified: a linha não é a foto da versão dela
}

$guarded = $editor->withChangeGuard(
    Spec::specify(DocumentRequirementChangeCandidate::class)->must(
        static fn(DocumentRequirementChangeCandidate $change): bool => $change->kind !== RuleChangeKind::Activate || $change->actor === 'compliance',
        'COMPLIANCE_ONLY',
        'Only the compliance team switches a part of the matrix back on'
    )
);
try {
    $guarded->setGroupActive('rent_docs', true, 'Review finished', actor: 'bia');
} catch (DocumentRequirementChangeRefusedException $e) {
    $r5 = $e->getResult()->getCodes(); // ['COMPLIANCE_ONLY']: nada foi gravado
}
$r6 = $guarded->setGroupActive('rent_docs', true, 'Review finished', actor: 'compliance')->version; // 3
```

- **Os quatro tipos** de deriva são os das regras (`RuleDriftKind`): `no_history`, `version_ahead` (a versão foi levantada fora do editor), `modified` (a linha não é a foto da versão dela: um `UPDATE` à mão que manteve ou baixou a versão) e `deleted` (o histórico tem a linha, a tabela não). Para uma exigência, mudar à mão o escopo ou o cenário do grupo dela também muda a foto dela: o grupo e as exigências aparecem como modificados. Uma exigência apagada e carregada de novo por script com a mesma chave e as mesmas colunas é a mesma exigência: sem deriva.
- **Linha modificada não muda** (`DocumentRequirementDriftException`): gravar por cima esconderia a mudança feita à mão. Levante a versão dela à mão (`UPDATE document_requirement SET version = version + 1 WHERE ...`): a mudança vira uma versão própria, cuja linha de base a próxima mudança (ou o `adopt()`) grava. Um script que muda a matriz e levanta a versão no mesmo comando não precisa de reparo.
- **A guarda da mudança.** O `withChangeGuard($specification)` devolve uma cópia cujas mudanças são avaliadas sobre um `DocumentRequirementChangeCandidate` (a entidade, o tipo, a chave, a linha antes e depois, as versões, as colunas mudadas, o autor, a origem e o motivo; o `afterDefinition()` dá a exigência depois da mudança). Não satisfeita, ou não avaliável, a mudança é recusada (`DocumentRequirementChangeRefusedException`, com o resultado da guarda) e nada é gravado, linha de base inclusive.
- **Cache.** O `PdoCatalogVersion::forRuleCatalog()` conta as linhas das três tabelas, então mudar uma coluna da matriz não o muda. Dê a um `CachedRuleCatalog` o histórico da matriz na versão dele: `new PdoCatalogVersion($pdo, ['business_rule' => null, 'document_requirement_group' => null, 'document_requirement' => null, 'document_requirement_change' => 'change_id'])` (com `'business_rule_change' => 'change_id'` também quando as regras são gravadas pelo `RuleCatalogEditor`): toda mudança pelo editor acrescenta uma linha a ele, então o cache a vê na hora. Veja [Cache](../caching/index.md).
- **O que fica com a aplicação**: criar e apagar linhas da matriz (pelas migrations dela, e depois `adopt()`), um gatilho que proíba gravar as tabelas fora do editor (não é portável) e o alerta quando o `findDrift()` acha alguma coisa. A descrição da matriz de documentos e do motor está em [Regras dinâmicas](dynamic-rules.md).
