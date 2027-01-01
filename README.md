# laravel-eupago

Referências Multibanco e pedidos MB WAY através da API REST do [EuPago](https://eupago.pt), com confirmação por Webhooks 2.0. O pacote não conhece encomendas nem faturação: recebe um modelo Eloquent (o "payable"), um valor em cêntimos e devolve uma tentativa de pagamento; quando o EuPago confirma, chama a tua aplicação.

Requisitos: PHP `^8.3`, Laravel 13. Filament v5 é opcional (só para o painel). A suite corre em SQLite e em PostgreSQL.

## Instalação

```bash
composer require noopstudios/laravel-eupago
php artisan migrate   # as migrações são carregadas pelo pacote
php artisan vendor:publish --tag=eupago-config   # opcional
```

## Configuração

```dotenv
EUPAGO_API_KEY=
EUPAGO_WEBHOOK_SECRET=   # a "chave criptográfica" dos Webhooks 2.0 do canal
EUPAGO_SANDBOX=false     # true usa sandbox.eupago.pt em vez de clientes.eupago.pt
EUPAGO_PREFIX=           # prefixo do identificador ("PREFIXO-ULID"); permite várias apps no mesmo canal
```

Opções só em `config/eupago.php`:

| Chave | Por omissão | Significado |
| --- | --- | --- |
| `multibanco_days` | `3` | Dias de validade da referência (até ao fim desse dia, Europe/Lisbon); `null`: sem data-limite |
| `mbway_minutes` | `5` | Minutos que o cliente tem para aprovar o pedido MB WAY |
| `max_attempts` | `5` | Tentativas por payable em 24 horas (ver [regras](#pedir-pagamentos)) |
| `allow_transactions_in_tests` | `true` | Isenta os testes da verificação de transação (ver [Testes](#testes)) |
| `webhook_path` | `eupago/webhook` | Caminho do webhook |
| `permissions` | ver [Filament](#filament-opcional) | Abilities do painel |

## O que a aplicação tem de ter

- **Um queue worker**: os eventos do webhook são processados por um job.
- **Um `HandlesEupagoPayments` registado no container** (ver [Receber pagamentos](#receber-pagamentos)): sem ele os eventos do webhook ficam `pending` e o `eupago:expire` reporta um erro em cada execução.
- **O scheduler a correr**: o pacote agenda `eupago:expire` (cada minuto) e `eupago:recover` (cada cinco minutos). Sem eles as tentativas não expiram e os eventos perdidos não são recuperados. O `eupago:expire` só fecha uma tentativa 2 minutos depois de `expires_at` e espera enquanto houver um evento do webhook `pending` para ela, para não expirar um pagamento feito a tempo.
- **Uma cache com locks partilhada por todos os servidores e processos** (Redis, base de dados…): o lock por payable evita referências duplicadas. `array` e `file` não servem com mais de um processo.
- **Nada de `Eupago::multibanco()` / `mbway()` dentro de uma transação de base de dados**: o pacote lança uma exceção, porque um rollback apagaria o registo que impede uma segunda referência para o mesmo payable. Se a tua ação corre numa transação, grava a intenção e pede a referência num job despachado depois do commit.
- **A mesma `APP_KEY`**: os corpos dos webhooks são guardados encriptados com ela; se a rodares, os eventos antigos deixam de ser legíveis.
- **Trusted proxies configurados**, se estiveres atrás de um proxy ou load balancer: a rota do webhook tem throttle por IP (120 pedidos por minuto).

## Pedir pagamentos

```php
use Noop\Eupago\Facades\Eupago;

$attempt = Eupago::multibanco($order, 1250);            // 12,50 €, válida multibanco_days dias
$attempt = Eupago::multibanco($order, 1250, $invoice->due_on);   // válida até ao fim desse dia (Lisboa)
$attempt = Eupago::mbway($order, 1250, '912345678');    // o pedido segue para a app MB WAY do cliente
```

Ambos devolvem um `PaymentAttempt` com `entity`, `reference`, `amount_cents`, `identifier`, `expires_at` e `status`, e `payable` para voltar ao modelo. Só devolvem quando a tentativa está `pending`.

Regras:

- A validade (`$expiresOn`) é um dia: a hora e o fuso do valor são ignorados e a referência paga-se até às 23:59:59 desse dia em Lisboa (`data_fim` do EuPago). Hoje é aceite; um dia passado é recusado (`Rejected`) sem chamar o EuPago. Sem ela, vale `multibanco_days`.
- **Sem data-limite:** com `multibanco_days` a `null` e sem `$expiresOn`, a referência paga-se sem prazo e `$attempt->expires_at` é `null` (verifica-o antes de o formatares). Não uses uma data muito distante: o EuPago aceita-a, mas corta-a a 5 anos sem o dizer.
- Uma tentativa Multibanco `pending` do mesmo valor e ainda válida é reutilizada tal como está, mesmo que a validade pedida seja outra (nunca duas referências pagáveis do mesmo valor): lê sempre `$attempt->expires_at`. A exceção é um pedido sem data-limite, que só reutiliza uma referência também sem data-limite: uma que ainda vai expirar fica pagável até lá e cria-se outra. Um valor diferente cria uma nova referência.
- MB WAY envia sempre um pedido novo.
- Se a resposta se perder, a tentativa fica `unknown`: pode existir uma referência no EuPago, por isso nunca é repetida automaticamente e **bloqueia novos pedidos desse payable** até o webhook a completar, expirar, ou um operador a marcar como falhada. Sem data-limite nunca expira: só o webhook ou um operador a resolve.
- Um payable não passa de `max_attempts` tentativas criadas nas últimas 24 horas; uma recusa explícita sem referência (chave errada, telemóvel inválido) só conta 15 minutos. Uma rajada de pedidos fica limitada, mas as referências antigas ainda pagáveis (de outros valores ou sem data-limite) nunca bloqueiam. Para mudar o limite, publica a configuração e altera `max_attempts` em `config/eupago.php`.

Os erros são `EupagoException`, com `->type` (`FailureType`) e, quando existe, `->attempt`:

```php
use Noop\Eupago\Enums\FailureType;
use Noop\Eupago\Exceptions\EupagoException;

try {
    $attempt = Eupago::mbway($order, 1250, $phone);
} catch (EupagoException $e) {
    match ($e->type) {
        FailureType::Rejected => /* recusado (ou valor/telemóvel inválido): podes tentar outra vez */,
        FailureType::Unknown => /* resultado incerto: não repitas, pode já existir referência */,
        FailureType::Blocked => /* pedido em curso, tentativa por resolver ou limite atingido */,
    };
}
```

## Adotar uma referência existente

Para importar referências Multibanco em aberto criadas fora do pacote (por outra aplicação no mesmo canal), sem chamar o EuPago:

```php
$attempt = Eupago::adoptMultibanco(
    $invoice,
    identifier: '1234',        // o `id` com que a referência foi criada: o webhook encontra a tentativa por ele
    entity: '12345',
    reference: '123 456 789',  // espaços ignorados
    amountCents: 1250,         // o valor com que a referência foi criada, não o total atual
    expiresOn: $limitDate,     // um dia, como em multibanco()
);
```

- Fica uma tentativa `pending` do payable, igual às outras: o webhook dela marca-a paga, e `multibanco()` do mesmo valor devolve-a enquanto for válida (um pedido sem data-limite só a devolve se ela também não tiver data-limite). Conta para o `max_attempts` dos pedidos das 24 horas seguintes, mas a adoção em si não é limitada por ele nem pelo lock do payable, e pode correr dentro de uma transação.
- Idempotente pelo identificador: repetir com os mesmos dados devolve a mesma tentativa (em qualquer estado), sem comparar a validade; o mesmo identificador com outros dados é recusado (`Rejected`), tal como a mesma referência já em aberto com outro identificador. Uma tentativa existente nunca é alterada.
- **Um identificador, uma referência.** O EuPago aceita o mesmo `id` em várias referências; só uma pode ser adotada por identificador. Se a outra aplicação gerou várias referências para o mesmo `id`, adota a que está em vigor: o pagamento de outra chega como evento `rejected` (referência diferente) e tem de ser tratado à mão.
- Um evento `orphaned` com esse identificador (pagamento chegado antes da adoção) é reprocessado quando a tentativa é criada.
- Corre a importação num só processo e antes de a aplicação pedir referências para esses payables: a adoção não usa o lock do payable, e duas adoções da mesma referência em paralelo com identificadores diferentes não se detetam.
- Entidade com 5 dígitos, referência com 9 e valor positivo; caso contrário, `Rejected`.
- **Validade:** um dia passado é aceite. A tentativa fecha no próximo `eupago:expire` (com `expired()`), mas um pagamento tardio continua a marcá-la paga. Para uma referência criada sem data-limite, passa `expiresOn: null`.
- **Canal:** o EuPago entrega o webhook no endpoint e com a chave criptográfica do canal onde a referência foi criada. A aplicação tem de usar esse canal (a mesma `EUPAGO_API_KEY` e o mesmo `EUPAGO_WEBHOOK_SECRET`), com os Webhooks 2.0 ativos. Um `identifier` numérico no corpo do webhook é aceite. **Não provado:** que uma referência criada por outro meio (SOAP, com o callback antigo) é entregue pelos Webhooks 2.0 com o mesmo identificador; confirma na sandbox antes de depender disto.

## Receber pagamentos

Implementa `HandlesEupagoPayments` e regista-o no container:

```php
use Noop\Eupago\Contracts\HandlesEupagoPayments;
use Noop\Eupago\Data\ConfirmedPayment;
use Noop\Eupago\Models\PaymentAttempt;

class OrderPayments implements HandlesEupagoPayments
{
    public function canReceive(PaymentAttempt $attempt): bool
    {
        return $attempt->payable->isAwaitingPayment();
    }

    public function received(PaymentAttempt $attempt, ConfirmedPayment $payment): void
    {
        $attempt->payable->markPaid($payment->amountCents, $payment->paidAt);
    }

    public function expired(PaymentAttempt $attempt): void
    {
        // a tentativa terminou sem pagamento (expirou, foi cancelada ou falhou)
    }
}

// AppServiceProvider::register()
$this->app->bind(HandlesEupagoPayments::class, OrderPayments::class);
```

- `canReceive()` devolve `false` quando a aplicação já não aceita o pagamento (encomenda cancelada, por exemplo). A tentativa fica na mesma `paid` e é despachado `PaymentNeedsReview`: o dinheiro entrou e alguém tem de o tratar.
- `expired()` é chamado por tentativa, não por payable: outras tentativas do mesmo payable podem estar ainda `pending` ou já `paid`, por isso não canceles a encomenda às cegas. E um `expired()` ainda pode ser seguido de um PAID tardio dessa tentativa, que passa então por `canReceive()`.
- `received()` e `expired()` correm dentro da transação do pacote: se lançarem uma exceção, tudo é revertido e o evento é repetido.
- Eventos (todos com `->attempt`, despachados depois do commit): `PaymentConfirmed`, `PaymentNeedsReview`, `PaymentAttemptExpired`.

## Webhook

No backoffice do EuPago, no canal, em **Webhooks 2.0**:

- Endpoint: `https://a-tua-app.pt/eupago/webhook` (tem de ser acessível publicamente por HTTPS).
- **Encriptar Webhook: Não**. Com "Sim", o EuPago assina a string encriptada `data` e a entrega falha a verificação da assinatura (401).
- Tipos de evento: Pagamento, Cancelamento, Expiração, Erro.
- Copia a chave criptográfica do canal para `EUPAGO_WEBHOOK_SECRET`.

Verificação: o cabeçalho `X-Signature` é o HMAC-SHA256 do corpo bruto, com essa chave, em base64. Respostas: `200` (guardado, ou duplicado), `401` assinatura inválida, `422` corpo assinado sem `identifier` ou `status`, `503` segredo não configurado. O mesmo corpo é guardado uma só vez, por isso reenvios são inofensivos; o EuPago volta a tentar durante 24 h.

> **Nota:** o formato da assinatura foi confirmado com uma entrega real na sandbox do EuPago. Uma entrega recusada por assinatura inválida ou em falta fica registada nos logs como warning (sem o corpo nem a assinatura).

Estados de um evento, úteis para quem opera:

| Estado | Significado |
| --- | --- |
| `pending` | À espera de processamento (ou a falhar e a ser repetido) |
| `processed` | Aplicado à tentativa |
| `rejected` | Pagamento com valor, referência ou entidade diferentes da tentativa, ou sem referência de nenhum dos lados; é comunicado ao exception handler da aplicação |
| `orphaned` | Nenhuma tentativa com esse identificador |
| `dismissed` | Fechado à mão sem ser processado (`DismissWebhookEvent`); final |

### Fechar um evento sem o processar

Um evento `rejected` ou `orphaned` que não deve ser aplicado (por exemplo, dinheiro de outro valor já devolvido fora da aplicação) fecha-se com uma nota:

```php
use Noop\Eupago\Actions\DismissWebhookEvent;

DismissWebhookEvent::run($event, 'Devolvido por transferência a 4 de dezembro.', auth()->user());
```

- Devolve `true` quando o fecha e `false` quando já estava fechado (nada muda: ficam a primeira nota e o primeiro autor). Compara `dismissal_note` se uma repetição com outra nota te interessar.
- Um evento noutro estado (ou que já não existe) lança `EupagoException` `Rejected`. Uma nota vazia ou com mais de `DismissWebhookEvent::NOTE_MAX_LENGTH` (1000) caracteres, ou um autor por gravar, lança `InvalidArgumentException`.
- O autor é opcional e guarda-se como `dismissed_by_type` (o `getMorphClass()`) e `dismissed_by_id` (a chave, em texto), lidos por `$event->dismissedBy`. O pacote não conhece o modelo de utilizador da aplicação.
- Grava `dismissed_at`, mantém a tentativa, `error_message` e `processed_at`, e não despacha nenhum evento Laravel (as mudanças de estado dos eventos de webhook nunca despacham).
- Não chama o EuPago, por isso pode correr dentro de uma transação da aplicação. Bloqueia só o evento: não bloqueies antes a tentativa nem o payable (o job bloqueia o evento e depois a tentativa).
- Um evento `dismissed` nunca é reprocessado (`ReprocessWebhookEvent::run` devolve `false`), nem pelo `eupago:recover` nem pela adoção de uma referência com o mesmo identificador.

## Filament (opcional)

```php
->plugins([\Noop\Eupago\Filament\EupagoPlugin::make()])
```

Mostra as tentativas e os eventos (traduções só para o locale `pt`). O acesso segue as quatro abilities de `config('eupago.permissions')`, que concedes via Gate ou um pacote de permissões:

| Chave | Ability por omissão |
| --- | --- |
| `view_attempts` | `view eupago attempts` |
| `view_events` | `view eupago events` |
| `reprocess_events` | `reprocess eupago events` |
| `abandon_attempts` | `abandon eupago attempts` |

Uma permissão `null` não concede nada. Duas ações:

- **Reprocessar** um evento `pending`, `rejected` ou `orphaned`: volta a `pending` e é processado de novo. Um evento `processed` nunca é reprocessado.
- **Dar como falhada** uma tentativa `unknown`: só depois de confirmares no backoffice do EuPago que não existe referência nem pedido para esse identificador. Liberta o payable e fecha a tentativa como as outras (`expired()` e `PaymentAttemptExpired`). Se afinal existir e for paga mais tarde, o webhook continua a marcá-la como paga.

## Testes

Nos testes da tua aplicação, `Eupago::fake()` impede qualquer pedido à rede mas mantém todas as regras; `pay()` e `expire()` simulam o webhook através do processamento real, por isso o teu handler e os eventos disparam como em produção:

```php
$fake = Eupago::fake();

$attempt = Eupago::multibanco($order, 1250);
$fake->pay($attempt);   // ou $fake->expire($attempt)

expect($order->fresh()->isPaid())->toBeTrue();
```

Para os testes da aplicação apanharem um pedido feito dentro de uma transação, desliga a isenção num teste (ou em todos):

```php
config(['eupago.allow_transactions_in_tests' => false]);
```

Com `false`, só a transação com que o `RefreshDatabase` ou o `DatabaseTransactions` envolve o teste é ignorada; um pedido dentro de uma transação aberta pela aplicação lança a `LogicException`, como em produção. Por omissão (`true`) os testes estão isentos.

A suite do pacote: `vendor/bin/pest` (SQLite em memória). Em PostgreSQL, numa base dedicada e vazia (todas as tabelas são apagadas antes de cada teste):

```bash
EUPAGO_TEST_DB=pgsql EUPAGO_TEST_PGSQL_DATABASE=laravel_eupago_test vendor/bin/pest
```

Também lê `EUPAGO_TEST_PGSQL_HOST`, `_PORT`, `_USERNAME` e `_PASSWORD` (por omissão `127.0.0.1`, `5432`, `postgres`, vazio). A suite contra a sandbox real (cria três referências Multibanco e um pedido MB WAY reais na sandbox; ver `.env.sandbox.example`):

```bash
EUPAGO_SANDBOX_ENV=/caminho/para/ficheiro vendor/bin/pest --group=sandbox
```

## Fora do âmbito

Cartão, débito direto, reembolsos, consulta do estado à API (polling) e webhooks encriptados.

## Licença

MIT.
