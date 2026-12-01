# Limite de Acessos: Limites por Operação, Contados de Forma Atômica

Desde a v2.19.0 a biblioteca tem a base comum de um limite de acessos (namespace `RateLimiting\`, Módulo 54): regras com nome de "no máximo N operações por janela, por valor de uma partição", aplicadas juntas por uma política; contadores guardados no banco e incrementados de forma atômica, de modo que o limite vale com qualquer número de processos e servidores; chaves sob um HMAC, de modo que nenhum endereço, login ou telefone é guardado às claras; e um verificador que responde uma decisão com os números de que uma resposta HTTP precisa (`Retry-After`). Veio de um consumidor real que tinha escrito o mesmo limitador à mão em muitos módulos, cada um com uma tabela própria, definições diferentes de "uma hora", valores padrão no código e, em alguns deles, uma corrida entre a leitura do contador e a sua gravação.

## Limitar o pedido, limitar a operação

Duas camadas usam a mesma base, com objetivos diferentes:

- **O pedido HTTP** (o middleware de rate limiting do ASP.NET Core é o exemplo conhecido): uma guarda do host, antes de a página de uma rota rodar, protege cada ponto de entrada da aplicação pelo endereço do visitante ou pelo usuário, e responde `429 Too Many Requests` com `Retry-After`. Esse adaptador depende do framework do host, então fica na aplicação; o exemplo 28.3 mostra um em uma dúzia de linhas.
- **A operação** (o operation rate limiting do ABP é o modelo): o código de uma função de negócio (um login, o envio de um código por SMS, um convite, uma consulta paga) confere a sua política venha a chamada de onde vier: uma tela, uma API, uma rotina, uma ferramenta MCP. O limite acompanha a operação, não a rota.

As duas montam um `RateLimitContext` (o endereço do visitante, o login, o telefone), chamam um `RateLimiter` com uma `RateLimitPolicy` e leem uma `RateLimitDecision`.

## As peças

- **`RateLimitRule(name, limit, windowSeconds, partition)`**: no máximo `limit` operações por janela de `windowSeconds`, contadas por valor da partição (`ip`, `user`, `login`, `phone`, ...). O `name` é estável: faz parte da chave do contador, então mudar o limite ou a janela nunca zera um contador. `limit` 0 é banimento.
- **`RateLimitPolicy(name, rules, onStoreFailure, inactiveRules = [])`**: as regras aplicadas juntas (E) e o que responder quando o armazenamento falha, `RateLimitStoreFailure::Deny` ou `::Allow`, obrigatório e sem padrão (um login recusa; uma página pública de leitura pode deixar passar). Os nomes das regras desligadas ficam à parte: não limitam, e toda decisão diz isso.
- **`RateLimitContext`**: os valores das partições de uma chamada. Uma regra cuja partição não está no contexto é uma `RateLimitConfigurationException`, antes de qualquer leitura ou gravação, nunca uma regra pulada em silêncio. Os valores nunca são mostrados (o `var_dump()` lista só os nomes das partições).
- **`RateLimiter(store, hasher, reporter, clock)`**: `check()`, `checkOrThrow()`, `status()`, `consume()` e `reset()`.
- **`RateLimitDecision`**: `allowed`, `policy` e os números de uma regra (`rule`, `limit`, `windowSeconds`, `current`, `remaining`): a regra que recusou ou, quando permite, a que tem menos operações sobrando; `retryAfterSeconds` numa recusa (null no banimento); `inactiveRules`; `storeFailed`.
- **`IRateLimitStore`**, com `InMemoryRateLimitStore` (testes, um processo de vida longa) e `PdoRateLimitStore` sobre a tabela de `resources/sql/rate_limit.ansi.sql` (PostgreSQL, MySQL, MariaDB e SQLite); a retenção à parte, `IRateLimitStoreRetention`.
- **`CatalogRateLimitPolicyProvider`**: a política cujos limites e janelas moram no catálogo de regras (exemplo 28.2).

## A janela fixa, e o dobro na virada

A janela é fixa e alinhada ao relógio: a janela de um instante começa em `floor(now / windowSeconds) * windowSeconds` (segundos Unix), de modo que todo nó e todo processo contam na mesma janela, e uma janela nova é um contador novo. Uma janela fixa admite até **o dobro do limite em torno da virada**: o limite no último segundo de uma janela e o limite de novo no primeiro segundo da seguinte. Quando isso importa, some uma regra mais longa sobre a mesma partição (3 por minuto E 20 por hora): a segunda regra limita o que as viradas da primeira deixam passar. Janela deslizante, token bucket e limite de concorrência não fazem parte desta versão.

## Duas fases, e a corrida entre regras

O `check()` trabalha em duas fases. Primeiro lê o contador de cada regra e, quando uma está no limite, recusa **sem contar nada**: uma regra já estourada nunca gasta a cota das outras. Senão, conta cada regra, uma depois da outra, com um incremento condicional atômico (`tryIncrement()`: só conta abaixo do limite, num passo só). Dentro de uma regra o limite é exato sob qualquer concorrência. Entre regras a conferência não é atômica: quando outra chamada toma a última operação da segunda regra entre as duas fases, a segunda fase recusa e a decisão é uma recusa, mas a primeira regra já foi contada e fica contada. O custo é no máximo uma operação da cota das outras regras por corrida perdida, a mesma troca que o ABP documenta.

A regra que uma recusa nomeia é aquela pela qual quem chamou precisa esperar: um banimento primeiro; senão, a regra cuja janela vira por último (o `Retry-After` mais longo), empate para a primeira da política.

O `status()` lê sem contar, e o `consume()` conta sem recusar: um login lê o `status()` antes de conferir a senha e chama o `consume()` só numa falha, de modo que uma tentativa recusada durante a espera não conta nada e **não aumenta a espera**. Uma espera que cresce depois de cada rajada de falhas não precisa de algoritmo próprio: três regras sobre o login fazem isso (exemplo 28.1).

## A chave e o segredo do HMAC

O `HmacRateLimitKeyHasher($secret, $normalizers)` monta cada chave: o valor da partição, normalizado quando a partição tem um normalizador (minúsculas num login ou e-mail, dígitos e `+` num telefone), passa por HMAC-SHA-256 sob o segredo, e a chave é o SHA-256 (64 caracteres hexadecimais, um tamanho fixo que cabe num índice em qualquer banco) da política, da regra, da partição e desse HMAC. O valor nunca chega ao armazenamento, a uma exceção ou a uma mensagem, e não se recupera do armazenamento sem o segredo.

Guarde o segredo junto com os outros segredos da aplicação (no mínimo 16 bytes; 32 bytes aleatórios é uma boa escolha), o mesmo em todo nó que compartilha o armazenamento. **Trocar o segredo zera todos os contadores**: as chaves antigas não são mais achadas, e a retenção as remove quando as suas janelas acabam.

## O armazenamento, sob concorrência

O `PdoRateLimitStore` guarda uma linha por chave e janela e conta com um `UPDATE ... SET hits = hits + 1 WHERE ... AND hits < :limit` condicional, que o banco serializa na linha; a primeira operação de uma janela insere a linha, e quando duas chamadas a inserem ao mesmo tempo a chave primária recusa a segunda, que então roda o `UPDATE`. Funciona dentro de uma transação de quem chama (o `INSERT` roda num savepoint próprio), mas conte fora de uma transação longa: no MySQL e no MariaDB o `UPDATE` segura a linha até o commit. O Módulo 54 prova isso com seis processos PHP chamando `tryIncrement()` no mesmo contador ao mesmo tempo, num arquivo SQLite em modo WAL, no PostgreSQL 17, no MySQL 8.4 e no MariaDB 11.4: juntos, nunca contam mais que o limite; a mesma prova reprova um armazenamento que lê o contador e depois o grava.

Quando o armazenamento falha, a decisão é o `onStoreFailure` da política, `storeFailed` é verdadeiro, e a falha sempre vai para o `IRateLimitErrorReporter` (ligue um logger): uma falha nunca é silenciosa, e nunca vira recusa por engano sob `Allow`.

## Retenção

Toda janela é uma linha nova, então a tabela só cresce. O `purgeBefore($before, $limit)` (`IRateLimitStoreRetention`, no molde da retenção das outboxes) remove os contadores cuja janela acabou antes do instante, em lotes, o fim mais cedo primeiro; uma rotina que roda a cada poucos minutos com `new DateTimeImmutable()` mantém a tabela do tamanho das janelas correntes (exemplo 28.4).

## Exemplos

### 28. Uma Política, um Verificador, uma Decisão (Módulo 54)

Três conferências de um certificado por minuto e vinte por hora, por endereço do visitante, contadas no banco. O armazenamento falha aberto (`Allow`): é uma página pública de leitura.

```php
use Antevemus\ASpecification\RateLimiting\HmacRateLimitKeyHasher;
use Antevemus\ASpecification\RateLimiting\IRateLimitErrorReporter;
use Antevemus\ASpecification\RateLimiting\PdoRateLimitStore;
use Antevemus\ASpecification\RateLimiting\RateLimitContext;
use Antevemus\ASpecification\RateLimiting\RateLimiter;
use Antevemus\ASpecification\RateLimiting\RateLimitPolicy;
use Antevemus\ASpecification\RateLimiting\RateLimitRule;
use Antevemus\ASpecification\RateLimiting\RateLimitStoreFailure;

// $pdo: a tabela de resources/sql/rate_limit.ansi.sql; $secret: guardado com os outros segredos da aplicação
$reporter = new class implements IRateLimitErrorReporter {
    public function report(string $policy, \Throwable $error): void
    {
        error_log("rate limit {$policy}: " . $error->getMessage());
    }
};
$limiter = new RateLimiter(new PdoRateLimitStore($pdo), new HmacRateLimitKeyHasher($secret), $reporter);

$verify = new RateLimitPolicy('certificate.verify', [
    new RateLimitRule('per_minute', 3, 60, 'ip'),
    new RateLimitRule('per_hour', 20, 3600, 'ip'),
], RateLimitStoreFailure::Allow);

$visitor = new RateLimitContext(['ip' => '203.0.113.7']);
$first = $limiter->check($verify, $visitor);
$limiter->check($verify, $visitor);
$limiter->check($verify, $visitor);
$fourth = $limiter->check($verify, $visitor);

$allowed = [$first->allowed, $first->rule, $first->remaining];                              // [true, 'per_minute', 2]
$refused = [$fourth->allowed, $fourth->rule, $fourth->current, $fourth->retryAfterSeconds];  // [false, 'per_minute', 3, segundos até o próximo minuto]
$other = $limiter->check($verify, new RateLimitContext(['ip' => '198.51.100.20']))->allowed;  // true: outro endereço, outros contadores
```

A quarta conferência foi recusada sem ser contada: os contadores guardam 3 no minuto e 3 na hora para aquele endereço.

### 28.1. Um Login que Espera Mais a Cada Rajada de Falhas

Três regras sobre o login: 5 falhas em 5 minutos, 10 numa hora, 20 num dia. O `status()` antes da senha, o `consume()` só numa falha. O login é normalizado (minúsculas, sem espaços nas pontas), então `Alice` e `alice ` dividem um contador. O relógio é injetado aqui para mostrar o tempo passando; em produção, deixe-o de fora.

```php
$now = strtotime('2026-12-01 09:00:00 UTC');
$limiter = new RateLimiter(
    new PdoRateLimitStore($pdo),
    new HmacRateLimitKeyHasher($secret, ['login' => fn(string $login): string => mb_strtolower(trim($login))]),
    $reporter,
    function () use (&$now): int {
        return $now;
    }
);
$login = new RateLimitPolicy('auth.login', [
    new RateLimitRule('five_in_5_minutes', 5, 300, 'login'),
    new RateLimitRule('ten_in_an_hour', 10, 3600, 'login'),
    new RateLimitRule('twenty_in_a_day', 20, 86400, 'login'),
], RateLimitStoreFailure::Deny);

$attempt = function (string $user, bool $rightPassword) use ($limiter, $login): string {
    $context = new RateLimitContext(['login' => $user]);
    $status = $limiter->status($login, $context);
    if (!$status->allowed) {
        return 'wait ' . $status->retryAfterSeconds . ' s';
    }
    if ($rightPassword) {
        return 'welcome';
    }
    $limiter->consume($login, $context);

    return 'wrong password';
};

$log = [];
for ($i = 0; $i < 6; $i++) {
    $log[] = $attempt('Alice', false);   // 5 x 'wrong password', depois 'wait 300 s'
}
$now += 200;
$log[] = $attempt('alice ', true);       // 'wait 100 s': até a senha certa espera, e a espera não cresceu
$now += 100;
for ($i = 0; $i < 6; $i++) {
    $log[] = $attempt('alice', false);  // 5 x 'wrong password', depois 'wait 3300 s': dez na hora, até as 10:00
}
```

Depois de vinte falhas no dia, a espera vai até o fim do dia. A política recusa quando o armazenamento falha (`Deny`): um login nunca fica desprotegido.

### 28.2. Limites Vindos do Catálogo de Regras

O código nomeia as regras e as suas partições; os números moram no catálogo de regras: o limite é o valor inteiro da regra de cada tipo, a janela o seu parâmetro `window_seconds`. O estado de cada regra (`RulePrecedence::findRuleState()`, de modo que um plano, um produto ou um cenário podem ter limite próprio) decide:

| Estado | Efeito |
|---|---|
| `Active` | o limite e a janela da regra; uma regra ligada sem um dos dois é uma `RateLimitConfigurationException`, nunca um valor padrão |
| `Inactive` | a regra não limita, e a política e toda decisão a listam em `inactiveRules` |
| `Missing` | `RateLimitPolicyMissingException`: quem chama recusa a operação e registra |

```php
use Antevemus\ASpecification\Engine\InMemoryRuleCatalog;
use Antevemus\ASpecification\Engine\RuleDefinition;
use Antevemus\ASpecification\RateLimiting\CatalogRateLimitPolicyProvider;
use Antevemus\ASpecification\RateLimiting\CatalogRateLimitRule;
use Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitPolicyMissingException;

$catalog = new InMemoryRuleCatalog([
    new RuleDefinition('VERIFY_PER_MINUTE', 'Certificate checks per minute', 'rate_limit.verify_per_minute', intValue: 3, scope: 'public_site', parameters: ['window_seconds' => 60]),
    new RuleDefinition('VERIFY_PER_HOUR', 'Certificate checks per hour', 'rate_limit.verify_per_hour', intValue: 20, scope: 'public_site', parameters: ['window_seconds' => 3600], active: false),
]);
$policies = new CatalogRateLimitPolicyProvider($catalog);

$verify = $policies->policy('certificate.verify', 'public_site', [
    new CatalogRateLimitRule('per_minute', 'rate_limit.verify_per_minute', 'ip'),
    new CatalogRateLimitRule('per_hour', 'rate_limit.verify_per_hour', 'ip'),
], RateLimitStoreFailure::Allow);
$numbers = [$verify->rules[0]->limit, $verify->rules[0]->windowSeconds, $verify->inactiveRules];  // [3, 60, ['per_hour']]
$decision = $limiter->check($verify, new RateLimitContext(['ip' => '203.0.113.8']));               // permitida, inactiveRules ['per_hour']

try {
    $policies->policy('certificate.download', 'public_site', [
        new CatalogRateLimitRule('per_minute', 'rate_limit.download_per_minute', 'ip'),
    ], RateLimitStoreFailure::Deny);
    $missing = null;
} catch (RateLimitPolicyMissingException $e) {
    $missing = $e->getRuleType();   // 'rate_limit.download_per_minute': recuse a operação e registre
}
```

Mudar um limite no catálogo mantém o contador (a chave dele é o nome da regra). O provedor lê o catálogo a cada chamada: em produção, dê a ele o `CachedRuleCatalog::decorate()` sobre o catálogo, com uma `MemoizedCatalogVersion`, para que um pedido não leia o catálogo uma vez por regra ([cache](../caching/index.md), exemplo 23.2).

### 28.3. Um Adaptador HTTP do Host, e a Camada da Operação

A guarda abaixo não faz parte da biblioteca: é a forma do adaptador que um host escreve para o seu roteador (o framework dá o pedido e a resposta). Ela responde 429 com `Retry-After` antes de a página rodar. A mesma política pode também guardar a própria operação com `checkOrThrow()`, venha a chamada de onde vier.

```php
use Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitExceededException;

// Uma guarda do host, rodada antes da página de uma rota pública (ilustrativa: fica na aplicação)
$guard = function (array $server, callable $page) use ($limiter, $verify): array {
    $decision = $limiter->check($verify, new RateLimitContext(['ip' => $server['REMOTE_ADDR']]));
    if (!$decision->allowed) {
        $headers = $decision->retryAfterSeconds === null ? [] : ['Retry-After' => (string) $decision->retryAfterSeconds];

        return [429, $headers, 'Too many requests'];
    }

    return $page();
};
$page = fn(): array => [200, [], 'Certificate 2026-0042 is valid'];

$statuses = [];
for ($i = 0; $i < 4; $i++) {
    $statuses[] = $guard(['REMOTE_ADDR' => '192.0.2.10'], $page)[0];   // 200, 200, 200, 429
}
$tooMany = $guard(['REMOTE_ADDR' => '192.0.2.10'], $page);             // [429, ['Retry-After' => '60'], 'Too many requests']

// A mesma política em volta da própria operação, venha a chamada de onde vier (uma tela, uma API, uma rotina)
try {
    $limiter->checkOrThrow($verify, new RateLimitContext(['ip' => '192.0.2.10']));
    $refusal = null;
} catch (RateLimitExceededException $e) {
    $refusal = $e->getMessage();   // nomeia a política e a regra, nunca o endereço
}
```

Atrás de um proxy, o endereço do visitante é o que o servidor web resolveu a partir dos proxies confiáveis (o `mod_remoteip` do Apache, o `real_ip` do nginx), nunca um cabeçalho lido como chegou.

### 28.4. Retenção dos Contadores

```php
use Antevemus\ASpecification\RateLimiting\IRateLimitStoreRetention;

$purge = function (IRateLimitStoreRetention $store, DateTimeImmutable $before): int {
    $total = 0;
    do {
        $purged = $store->purgeBefore($before, 1000);
        $total += $purged;
    } while ($purged === 1000);

    return $total;
};

// Numa rotina que roda a cada poucos minutos, $before é new DateTimeImmutable()
$purged = $purge(new PdoRateLimitStore($pdo), new DateTimeImmutable('@' . ($now + 3600)));  // 5: as janelas que acabaram
$left = count((new PdoRateLimitStore($pdo))->counters());                                    // 1: o dia do login
```

Um contador só é removido depois que a sua janela acabou, então a retenção nunca muda uma decisão.
