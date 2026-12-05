# Changelog

Todas as alterações relevantes deste pacote ficam documentadas aqui. O formato segue o [Keep a Changelog](https://keepachangelog.com/pt-PT/1.1.0/).

## 0.2.1 — por publicar

### Adicionado

- `DismissWebhookEvent::run(PaymentWebhookEvent $event, string $note, ?Model $author = null): bool`: fecha um evento `rejected` ou `orphaned` sem o processar (por exemplo, dinheiro de outro valor devolvido fora da aplicação), com uma nota obrigatória (aparada, até 1000 caracteres) e, opcionalmente, quem o fez. Devolve `false` se o evento já estava fechado assim (nada muda). Outro estado: `EupagoException` `Rejected`; nota inválida: `InvalidArgumentException`.
- Estado `EventStatus::Dismissed` (`dismissed`), final: o evento nunca mais é processado nem reprocessado.
- Colunas anuláveis em `payment_webhook_events`: `dismissed_at`, `dismissal_note`, `dismissed_by_type` e `dismissed_by_id` (relação `dismissedBy()`), numa migração nova carregada pelo pacote.
- Filament: o estado `dismissed` ("Tratado") e, na página do evento, a data e a nota.

### Corrigido

- O job só marca um evento `orphaned` se ele ainda estiver `pending`: uma leitura antiga já não sobrepõe um evento entretanto processado ou fechado.

### Notas

- Compatível com a 0.2.0. Corre `php artisan migrate`. Um `match` exaustivo sobre `EventStatus` na aplicação precisa de um braço para `Dismissed` (o PHPStan assinala-o); o pacote só produz este estado quando a aplicação chama `DismissWebhookEvent`.
- Voltar à 0.2.0 depois de fechar um evento não é suportado: a 0.2.0 não conhece o estado `dismissed`.

## 0.2.0 — 2026-12-03

### Adicionado

- Validade por pedido: `Eupago::multibanco($payable, $cents, ?CarbonInterface $expiresOn = null)`. A referência paga-se até ao fim desse dia em Lisboa; sem data, vale `multibanco_days`; um dia passado é recusado sem chamar o EuPago.
- `Eupago::adoptMultibanco($payable, $identifier, $entity, $reference, $amountCents, $expiresOn)`: regista uma referência Multibanco criada fora do pacote como tentativa `pending`, sem chamar o EuPago, idempotente pelo identificador. Um evento `orphaned` com esse identificador (pagamento chegado antes) é reprocessado.
- `allow_transactions_in_tests` (por omissão `true`): com `false`, os testes da aplicação só ignoram a transação do `RefreshDatabase`/`DatabaseTransactions` e apanham um pedido feito dentro de uma transação.
- Suite e CI em PostgreSQL (`EUPAGO_TEST_DB=pgsql`).

### Alterado

- `max_attempts` conta uma tentativa enquanto se pode pagar ou nas 24 horas depois de criada (antes contava todas, incluindo as expiradas). Lembretes durante meses deixam de bloquear o payable; nunca bloqueia mais do que antes.
- O webhook aceita um `identifier` numérico (convertido em texto).

### Notas

- 0.2.0 porque `Eupago::multibanco()` ganhou um parâmetro numa classe que não é `final`; quem a estende tem de acompanhar a assinatura.

## 0.1.0 — 2026-11-18

### Adicionado

- Referências Multibanco e pedidos MB WAY pela API REST do EuPago (`Eupago::multibanco()` e `Eupago::mbway()`), registados como `PaymentAttempt` com um identificador próprio.
- Sem referências duplicadas: lock por payable, reutilização da referência Multibanco pendente do mesmo valor e limite de tentativas. Uma resposta perdida deixa a tentativa em `unknown`, nunca é repetida e bloqueia novos pedidos até ser resolvida.
- Webhooks 2.0: assinatura HMAC-SHA256 verificada sobre o corpo bruto, eventos guardados uma só vez e processados por um job, com validação do valor, da referência e da entidade (`pending`, `processed`, `rejected`, `orphaned`).
- Contrato `HandlesEupagoPayments` (`canReceive`, `received`, `expired`) e eventos `PaymentConfirmed`, `PaymentNeedsReview` e `PaymentAttemptExpired`.
- `eupago:expire` (cada minuto, com 2 minutos de margem e à espera dos eventos `pending` da tentativa) e `eupago:recover` (cada cinco minutos), agendados pelo pacote.
- Plugin Filament v5 opcional: tentativas e eventos, com as ações "Reprocessar" e "Dar como falhada" e permissões configuráveis.
- `Eupago::fake()` com `pay()` e `expire()` para os testes da aplicação, e suite opcional contra a sandbox do EuPago (`--group=sandbox`).
- README em português europeu.

### Notas

- O formato da assinatura do webhook foi confirmado com uma entrega real na sandbox do EuPago. As entregas recusadas por assinatura ficam registadas como warning.
- Requisitos: PHP `^8.3`, Laravel `^13.0`; Filament `^5.0` só para o painel. Licença MIT.
