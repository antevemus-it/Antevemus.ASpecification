<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

// 2.19.0: the suites share one process, and Module 26 measures find() over 10 000 rows with their relations, which already
// took between 124 and 128 MB of the 128 MB the CLI gives by default (the failure seen now and then "under load"); one more
// suite loaded made it fail every time. The default limit is raised to the one of phpunit.xml.dist (512M); a limit given
// on the command line (-d memory_limit=...) is kept.
if (ini_get('memory_limit') === '128M') {
    ini_set('memory_limit', '512M');
}

use Antevemus\ASpecification\Tests\Unit\Module1_SpecificationsTest;
use Antevemus\ASpecification\Tests\Unit\Module2_EntitiesTest;
use Antevemus\ASpecification\Tests\Unit\Module3_InMemoryRepositoriesTest;
use Antevemus\ASpecification\Tests\Unit\Module4_PartitionRepositoriesTest;
use Antevemus\ASpecification\Tests\Unit\Module5_FileRepositoriesTest;
use Antevemus\ASpecification\Tests\Unit\Module6_ConcurrencyTest;
use Antevemus\ASpecification\Tests\Unit\Module7_PredicatesAndFactoriesTest;
use Antevemus\ASpecification\Tests\Unit\Module8_SpecificationResultTest;
use Antevemus\ASpecification\Tests\Unit\Module9_FluentDslTest;
use Antevemus\ASpecification\Tests\Unit\Module10_JavaParityAndTelemetryTest;
use Antevemus\ASpecification\Tests\Unit\Module11_DynamicRuleEngineTest;
use Antevemus\ASpecification\Tests\Unit\Module12_SqlVisitorAndDialectsTest;
use Antevemus\ASpecification\Tests\Unit\Module13_TCriteriaBuilderTest;
use Antevemus\ASpecification\Tests\Unit\Module14_ALinqSynergyTest;
use Antevemus\ASpecification\Tests\Unit\Module15_AttributesTest;
use Antevemus\ASpecification\Tests\Unit\Module16_PdoRuleCatalogTest;
use Antevemus\ASpecification\Tests\Unit\Module17_StateMachineTest;
use Antevemus\ASpecification\Tests\Unit\Module18_StateMachineRunnerTest;
use Antevemus\ASpecification\Tests\Unit\Module19_UseCaseTest;
use Antevemus\ASpecification\Tests\Unit\Module20_SimplifyTest;
use Antevemus\ASpecification\Tests\Unit\Module21_ConcurrentDataResolutionTest;
use Antevemus\ASpecification\Tests\Unit\Module22_PdoRepositoryTest;
use Antevemus\ASpecification\Tests\Unit\Module23_DomainEventTriggersTest;
use Antevemus\ASpecification\Tests\Unit\Module24_TimeBasedDomainEventsTest;
use Antevemus\ASpecification\Tests\Unit\Module25_PdoRepositoryComplementsTest;
use Antevemus\ASpecification\Tests\Unit\Module26_PdoRelationshipsTest;

echo "====================================================================\n";
echo " ANTEVEMUS ASPECIFICATION - MASTER TEST RUNNER & REGRESSION WATCH\n";
echo "====================================================================\n\n";

$suites = [
    'Módulo 1: Especificações e Álgebra Booleana' => new Module1_SpecificationsTest(),
    'Módulo 2: Entidades e Identificadores' => new Module2_EntitiesTest(),
    'Módulo 3: Repositórios em Memória e Base' => new Module3_InMemoryRepositoriesTest(),
    'Módulo 4: Arquitetura de Particionamento DAG' => new Module4_PartitionRepositoriesTest(),
    'Módulo 5: Persistência em Arquivo e Decorator Híbrido' => new Module5_FileRepositoriesTest(),
    'Módulo 6: Utilitários de Concorrência e RW-Lock' => new Module6_ConcurrencyTest(),
    'Módulo 7: Predicados, Fábricas, Helpers e Visitor' => new Module7_PredicatesAndFactoriesTest(),
    'Módulo 8: Notification Pattern & SpecificationResult' => new Module8_SpecificationResultTest(),
    'Módulo 9: Facade Spec, Chaining Fluente & DSL' => new Module9_FluentDslTest(),
    'Módulo 10: Paridade Java, Telemetria & Remainder' => new Module10_JavaParityAndTelemetryTest(),
    'Módulo 11: Dynamic Rule Engine & Requisitos Documentais' => new Module11_DynamicRuleEngineTest(),
    'Módulo 12: SQL Query Visitor & Multi-SGBD Dialects' => new Module12_SqlVisitorAndDialectsTest(),
    'Módulo 13: TCriteria Builder & Adianti Database Bridge' => new Module13_TCriteriaBuilderTest(),
    'Módulo 14: ALinq Synergy & Coleções Fluentes LINQ' => new Module14_ALinqSynergyTest(),
    'Módulo 15: Attributes Declarativos PHP 8.4 (#[AssertSpec])' => new Module15_AttributesTest(),
    'Módulo 16: Catálogo Relacional de Regras (PdoRuleCatalog)' => new Module16_PdoRuleCatalogTest(),
    'Módulo 17: Máquina de Estados Dirigida por Especificações' => new Module17_StateMachineTest(),
    'Módulo 18: Runner e Persistência da Máquina de Estados' => new Module18_StateMachineRunnerTest(),
    'Módulo 19: Caso de Uso e Resultado Comum (UseCaseResult)' => new Module19_UseCaseTest(),
    'Módulo 20: Simplificação de Especificações (simplify)' => new Module20_SimplifyTest(),
    'Módulo 21: Resolução Concorrente de Dados (DataResolver)' => new Module21_ConcurrentDataResolutionTest(),
    'Módulo 22: Repositório sobre PDO (PdoRepository)' => new Module22_PdoRepositoryTest(),
    'Módulo 23: Eventos de Domínio por Especificação' => new Module23_DomainEventTriggersTest(),
    'Módulo 24: Eventos de Domínio pela Passagem do Tempo' => new Module24_TimeBasedDomainEventsTest(),
    'Módulo 25: Complementos do PdoRepository (log, tipos, ciclo de vida, lote, consultas em conjunto)' => new Module25_PdoRepositoryComplementsTest(),
    'Módulo 26: Relacionamentos do PdoRepository (ManyToOne, OneToMany, ManyToMany, carga ansiosa, composição)' => new Module26_PdoRelationshipsTest(),
    'Módulo 27: Feature Flags Declaradas, com Alvo e Histórico' => new \Antevemus\ASpecification\Tests\Unit\Module27_FeatureFlagsTest(),
    'Módulo 28: Comparação de Texto sem Acento (TextComparison::IgnoreCaseAndAccents)' => new \Antevemus\ASpecification\Tests\Unit\Module28_AccentInsensitiveTextTest(),
    'Módulo 29: Wildcard e Regex sem Acento (wildcard()/regex() com TextComparison)' => new \Antevemus\ASpecification\Tests\Unit\Module29_WildcardRegexAccentInsensitiveTest(),
    'Módulo 30: Feature Flags II (janela de validade pelo serviço e rollout percentual)' => new \Antevemus\ASpecification\Tests\Unit\Module30_FeatureFlagsIITest(),
    'Módulo 31: Serialização de Especificações e Alvo de Flag por Regra do Catálogo' => new \Antevemus\ASpecification\Tests\Unit\Module31_SpecificationSerializationTest(),
    'Módulo 36: Motor de Regras, TCriteria e Dados Assíncronos para um Consumidor Real (tipos só consulta, precedência, rótulos, sem acento, subquery, pendente)' => new \Antevemus\ASpecification\Tests\Unit\Module36_RuleEngineCriteriaAndAsyncDataTest(),
    'Módulo 40: Máquina de Estados para um Consumidor Real (códigos legados, definição versionada em PDO, tenant)' => new \Antevemus\ASpecification\Tests\Unit\Module40_StateMachineRealConsumerTest(),
    'Módulo 41: Prazos em Tempo Útil (calendários de dias úteis e de horário, feriados, pausa e paridade com o relógio de SLA)' => new \Antevemus\ASpecification\Tests\Unit\Module41_BusinessTimeDeadlinesTest(),
    'Módulo 42: Repositório Híbrido com Gravação Adiada (MemoryAsyncFile, persist(), registro do repositório)' => new \Antevemus\ASpecification\Tests\Unit\Module42_WriteBehindRepositoryTest(),
    'Módulo 43: Cache Distribuído PSR-16 (catálogo de regras, feature flags e clusters de roteamento do DAG)' => new \Antevemus\ASpecification\Tests\Unit\Module43_DistributedCacheTest(),
    'Módulo 44: Folhas Inteiras (asInteger(), Spec::int(), limites inteiros fechados entre folhas inteiras, tradução inalterada)' => new \Antevemus\ASpecification\Tests\Unit\Module44_IntegerLeavesTest(),
    'Módulo 45: Adoção da Máquina de Estados num Sistema em Produção (importação, contexto do efeito, painel de ações, motivo principal, colunas largas, sendMany())' => new \Antevemus\ASpecification\Tests\Unit\Module45_StateMachineAdoptionTest(),
    'Módulo 46: Motivo e Tempo de Espera do Erro HTTP (Retry-After, classificador de erro da fonte HTTP)' => new \Antevemus\ASpecification\Tests\Unit\Module46_HttpErrorReasonAndRetryAfterTest(),
    'Módulo 47: Escrita Auditada e Versionada do Catálogo de Regras (RuleCatalogEditor, foto e hash, linha de base, deriva, guarda da mudança, versão no veredito)' => new \Antevemus\ASpecification\Tests\Unit\Module47_AuditedRuleCatalogTest(),
    'Módulo 48: Mensageria Entre Módulos (Message, outbox e inbox em memória e PDO, relay, consumidor idempotente, transporte e fonte em memória, pontes)' => new \Antevemus\ASpecification\Tests\Unit\Module48_MessagingTest(),
    'Módulo 49: Bateria de Contrato da Mensageria (MessagingContractTestCase contra a referência em memória e o satélite didático em SQLite, falhas plantadas, guarda de cobertura, exemplos 27 a 27.4)' => new \Antevemus\ASpecification\Tests\Unit\Module49_MessagingContractBatteryTest(),
    'Módulo 50: Despachantes das Três Outboxes em Produção (trava com prazo para o relay, os eventos de domínio e os efeitos, marca de falha que não reabre entrega, retenção, propriedades com despachantes intercalados, exemplos 26.4, 26.5, 18.2 e 14.8)' => new \Antevemus\ASpecification\Tests\Unit\Module50_OutboxLockAndRetentionTest(),
    'Módulo 51: Estado da Regra, Rótulo do Grupo de Documentos e Versão do Catálogo Memorizada (ligada, desligada ou ausente contra um oráculo, memória = PDO = cache, guarda de cobertura, SQL de 2.16.0 preso, exemplos 22.4 e 23.2)' => new \Antevemus\ASpecification\Tests\Unit\Module51_RuleStateAndCatalogVersionTest(),
    'Módulo 52: Edição Auditada e Versionada da Matriz de Documentos (DocumentRequirementEditor, chave natural, foto e hash do grupo e da exigência, linha de base, deriva, guarda, validação da condição pela gramática, propriedades com mudanças por fora, exemplos 25.4 e 25.5)' => new \Antevemus\ASpecification\Tests\Unit\Module52_AuditedDocumentMatrixTest(),
    'Módulo 53: Estado da Matriz de Documentos e Estado da Regra pela Genérica (exigida, desligada ou não configurada contra um oráculo, memória = PDO = cache, o cache mantém toda capacidade, SQL de 2.17.0 preso, exemplo 22.5)' => new \Antevemus\ASpecification\Tests\Unit\Module53_DocumentMatrixStateTest(),
    'Módulo 54: Limite de Acessos por Operação (regra, política, chave em HMAC, armazenamento em memória e PDO com incremento condicional atômico, duas fases, espera crescente do login, catálogo de regras, propriedades contra modelos à parte, processos concorrentes num contador com controle negativo, exemplos 28 a 28.4)' => new \Antevemus\ASpecification\Tests\Unit\Module54_RateLimitingTest(),
    'Módulo 55: Entidade Auditada no PdoRepository (#[Audited] com exclusões e colunas sensíveis registradas sem valor, registro por escrita: inserção, alteração só das colunas mudadas, exclusão lógica e física, reviver; operações em conjunto, insertAll e cascata linha a linha; trilha em memória e PDO desfeita com a transação; recusa sem trilha; onChange(); custo zero sem rastreio, com controle; exemplos 17.4 e 17.5)' => new \Antevemus\ASpecification\Tests\Unit\Module55_AuditedEntityTest(),
    'Módulo 56: Conexões Persistentes do HttpDataSource (opção desligada por padrão; do PHP 8.5 em diante, o segundo lote reaproveita a conexão do primeiro, um share handle por processo, lote misturando chamadas com e sem a opção, idade máxima abre conexão nova; abaixo do 8.5, nada muda e nada avisa; só DNS, sessão TLS e conexão, nunca cookie; exemplo 16.3)' => new \Antevemus\ASpecification\Tests\Unit\Module56_PersistentConnectionsTest(),
];

$startTime = microtime(true);
$totalSuites = count($suites);
$passedSuites = 0;
$totalAssertions = 0;
$failures = [];

// Every suite runs, even after a failure: a regression in one module must not hide the
// state of the others. The exit code reports the aggregate at the end.
foreach ($suites as $title => $suite) {
    echo "• [SUITE] {$title}... ";
    try {
        $suite->run();
        $assertions = $suite->getAssertionCount();
        $totalAssertions += $assertions;
        $passedSuites++;
        echo "✅ PASS ({$assertions} asserções)\n";
    } catch (Throwable $e) {
        $totalAssertions += $suite->getAssertionCount();
        $failures[$title] = $e;
        echo "❌ FAIL: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine() . "\n";
    }
}

$elapsed = round((microtime(true) - $startTime) * 1000, 2);
$regressions = count($failures);
$passRate = $totalSuites > 0 ? (int) floor($passedSuites * 100 / $totalSuites) : 0;

if ($regressions > 0) {
    echo "\n[REGRESSÃO DETECTADA] {$regressions} suíte(s) com falha:\n";
    foreach ($failures as $title => $e) {
        echo "  - {$title}: " . get_class($e) . ": " . $e->getMessage() . "\n";
    }
}

echo "\n====================================================================\n";
echo " RESULTADO FINAL: {$passedSuites}/{$totalSuites} SUÍTES APROVADAS ({$passRate}% PASS)\n";
echo " TOTAL DE ASSERÇÕES: {$totalAssertions} | TEMPO: {$elapsed}ms | REGRESSÕES: {$regressions}\n";
echo "====================================================================\n";
exit($regressions > 0 ? 1 : 0);
