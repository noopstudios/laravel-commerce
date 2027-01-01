# Registo de alterações

Todas as alterações relevantes deste pacote ficam aqui. O formato segue o [Keep a Changelog](https://keepachangelog.com/pt-PT/1.1.0/).

## 0.3.1 — 2027-01-01

### Alterado

- Testado com o `laravel-eupago` 0.3, que permite referências Multibanco sem data-limite: o `expires_at` de uma tentativa de pagamento pode ser `null` e o painel mostra `-`. O `laravel-eupago` 0.2 continua a servir.

## 0.3.0 — 2026-12-31

Acrescenta o suporte ao Moloni ON e passa a exigir o `laravel-moloni` `^0.3.1`, também na plataforma clássica. Não foi retirado nem mudou de nome nenhum método público, evento, configuração ou estado, mas há encomendas que antes passavam e agora são recusadas, e recibos que antes não saíam e agora saem: vê a tabela.

### Atualizar da 0.2

1. Lê também a secção `0.3.0` do CHANGELOG do `laravel-moloni`.
2. `composer require noopstudios/laravel-commerce:^0.3 -W`. Se o projeto também pede o `laravel-moloni` no `composer.json`, junta `noopstudios/laravel-moloni:^0.3.1` ao mesmo comando.
3. `php artisan migrate`, **antes** de o código novo receber pedidos ou de os workers arrancarem. A migração é do `laravel-moloni`; este pacote não traz nenhuma.
4. `php artisan config:cache`, se usas a cache de configuração, e `php artisan queue:restart`.
5. `php artisan moloni:check`.

O `.env`, a configuração e as definições ficam como estão.

### O que pode exigir alterações no projeto

| Se o teu projeto… | Então |
|---|---|
| importa encomendas com faturas já adotadas | `Order::confirm()` recusa a encomenda se as linhas não somarem o total da fatura, mesmo que somem zero. Trata a `DocumentNotIssuable` e corrige as linhas, que continuam editáveis. |
| cobra encomendas com faturas adotadas | `multibanco()` e `mbway()` recusam o que o Moloni já dava como liquidado na adoção e não está registado aqui. Acaba a importação antes de cobrar: adota as notas de crédito, importa os pagamentos e adota os recibos deles. Um pagamento importado cujo recibo falta adotar conta à parte. |
| tem encomendas do circuito A com uma fatura adotada que deve menos do que elas | O circuito A só cobra a encomenda inteira, por isso `multibanco()` e `mbway()` recusam. O README diz o que fazer. |
| tem encomendas do circuito A com uma fatura normal (adotada, ou convertida de uma pró-forma) | O pagamento delas passa a pedir um recibo; antes a fatura ficava por liquidar no Moloni sem aviso. O `commerce:recover` pede também os das últimas 24 horas, e **Emitir documentos** os mais antigos, que o painel mostra em falta. Se já passaste algum desses recibos à mão, adota-o **antes** de atualizar: `Moloni::adopt(DocumentType::Receipt, $id, $payment)`. Se é o teu código que chama `Moloni::receipt()` para estas encomendas (num listener do `PayableSettled`, por exemplo), retira essa chamada: a segunda a chegar é recusada. |
| tem encomendas do circuito A com uma fatura registada por `Moloni::adoptKnown()` | O Moloni recusa sempre o recibo dela, por isso o pacote não o pede sozinho, mas o painel mostra-o em falta. Passa-o fora do pacote e regista-o com `Moloni::adoptKnown()`, com o pagamento como dono (ver o README). |
| muda `toInvoiceData()` numa subclasse ou num modelo próprio | O total desses dados tem de ser o da encomenda; senão `confirm()`, `multibanco()`, `mbway()`, a pró-forma e a fatura do circuito B da `Order` lançam `DocumentNotIssuable`. É lido mais do que uma vez (na verificação e outra vez no pedido ao Moloni): tem de dar sempre o mesmo e não pode ter efeitos. |
| só gera a referência de `invoiceReference()` depois de confirmar | `confirm()` já a chama, dentro da transação: a referência tem de existir nessa altura. O mesmo vale para `multibanco()`, `mbway()` e a pró-forma. |
| apanha ou espera nos testes a exceção original do teu `toInvoiceData()` | Na verificação (`confirm()`, `multibanco()`, `mbway()`, pró-forma, `Billing::sync()`) chega dentro de uma `DocumentNotIssuable`, com a original em `getPrevious()`; o mesmo para `invoiceReference()`. Passam como são os erros de concorrência da base de dados (deadlock, serialização, espera por um bloqueio), para a transação se poder repetir, e o que for lançado já dentro do pedido ao Moloni. |
| vai mudar de plataforma do Moloni | Limpa ou volta a mapear antes os `moloni_product_id` das linhas em rascunho e dos teus produtos: são ids da plataforma antiga. |
| simula toda a facade `Moloni` nos testes | O pacote chama agora `Moloni::referenceFor()`. Usa `Moloni::fake()` ou `Moloni::partialMock()`. |

### Adicionado

- Moloni ON: com `MOLONI_PLATFORM=on` no `laravel-moloni`, os totais, os limites, os recibos e as notas de crédito seguem a plataforma configurada. O README diz como mudar de plataforma e o que acontece ao que ficar para trás.
- `Noop\Commerce\Exceptions\DocumentNotIssuable`, uma `CommerceException`: o documento não pode ser emitido sem alguém agir. `Billing::assertIssuable($payable)` verifica-o para um modelo próprio.
- Documentos de outra plataforma do Moloni: nunca se emite outro em seu lugar, não se pede um recibo que só pode sair lá, não entram num recibo de várias encomendas, e o painel e **Emitir documentos** dizem qual é o documento.

### Alterado

- **Ao atualizar, também na plataforma clássica:**
  - `Order::confirm()` recusa uma encomenda cujas linhas não somem o total do documento: o de uma fatura já adotada (também quando a encomenda é de total zero) ou, sem documento, o do `toInvoiceData()`, que chama. Uma encomenda de total zero sem documento confirma-se como antes, sem verificação. Uma importação com diferenças de cêntimos passa a parar aqui, com as linhas ainda editáveis.
  - `Commerce::multibanco()`, `Commerce::mbway()` e a ação **Pró-forma** recusam um payable cujo total não é o do seu documento, ou o que o Moloni faturaria. Um `toInvoiceData()` que lança uma exceção dá também `DocumentNotIssuable`, com a original em `getPrevious()` (exceto os erros de concorrência da base de dados). Os pagamentos já recebidos registam-se sempre.
  - A verificação tem limites. Com um documento vivo, `confirm()`, `multibanco()` e `mbway()` só comparam totais: o `toInvoiceData()` não é lido (a pró-forma lê-o sempre). Sem ele, verificam-se o total e os limites de texto do Moloni ON, mas não a moeda, uma referência vazia, o motivo de isenção em falta nem o que só o Moloni sabe (produtos, taxas, séries): isso só falha ao pedir o documento.
  - `multibanco()` e `mbway()` recusam um valor acima do que o documento vivo ainda deve, contando os pagamentos que ainda não têm recibo. No circuito B, uma fatura adotada com cêntimos a menos cobra-se até ao valor dela, menos o que o Moloni já dava como liquidado na adoção e não está registado aqui; no A, que só cobra a encomenda inteira, não se cobra. Uma encomenda com uma fatura-recibo viva, adotada, convertida ou pedida, já não se cobra.
  - `multibanco()` e `mbway()` recusam uma encomenda cujo documento o Moloni emitiu com outro total (`error_type = total_mismatch`), até alguém o cancelar no Moloni e emitir outro. O README diz como.
  - No circuito A, uma encomenda que já tem uma fatura normal recebe um recibo pelo seu pagamento, e o painel avisa quando falta. Os pagamentos importados ficam de fora.
  - Um recibo que falhou numa fatura entretanto substituída já se pode pedir para a nova, com **Emitir documentos**, nos dois circuitos.
  - `Billing::sync()` recusa a fatura do circuito B de uma `Order` cujo total não é o que o Moloni faturaria, em vez de a emitir por outro valor. Se o documento pedido ficar mesmo assim com outro total (o `toInvoiceData()` mudou entretanto), `sync()` lança `DocumentNotIssuable`, que os caminhos automáticos reportam; o documento fica como está. A ação **Pró-forma** avisa da mesma forma.
- `Order::confirm()` volta a calcular também os valores guardados em cada linha, e só grava as linhas que mudam.
- `commerce:recover` reporta uma só vez cada problema que só se resolve com alguém a agir.

## 0.2.0 — 2026-12-03

### Adicionado

- Suporte a PostgreSQL (em `READ COMMITTED`) além de MySQL/MariaDB, com a suite e os testes de bloqueios a correr também em PostgreSQL no CI.
- `Commerce::multibanco()` aceita `$expiresOn`: a referência vale até ao fim desse dia em Lisboa; sem ele vale o `multibanco_days` do EuPago. Uma referência pendente válida do mesmo valor volta sem mudar a validade.
- `PaymentMethod::Check` (cheque): a chave `check` tem de estar mapeada nos métodos de pagamento do Moloni.
- `Commerce::importPayment()` e `PaymentSource::Import`, para pagamentos anteriores ao pacote: exige faturas ou faturas-recibo adotadas, é idempotente pelo `externalId`, nunca pede documentos, não dispara `PayableSettled` e põe a data do pagamento em `paid_at` da `Order` que fica paga.

### Alterado

- `Commerce::voidPayment()` aceita também pagamentos importados e recusa sempre que uma encomenda do pagamento tem uma fatura-recibo viva (em qualquer circuito, não só no A).
- O pacote passa a exigir `noopstudios/laravel-moloni` `^0.2` e, se usado, `noopstudios/laravel-eupago` `^0.2` (conflito com versões anteriores).
- `allocateLocked()` ganha um parâmetro final com valor por omissão (interno, sem impacto na API pública).
- **Ao atualizar:** a ação **Registar pagamento** do Filament passa a oferecer Cheque. Mapeia a chave `check` em `payment_methods` nas definições do Moloni; sem ela, o pedido do recibo de um pagamento em cheque falha (o pagamento fica registado na mesma).

## 0.1.3 — 2026-12-03

### Alterado

- Aceita também `noopstudios/laravel-moloni` `^0.2` (além de `^0.1.2`), para instalar ao lado de projetos que já usam a 0.2.

## 0.1.2 — 2026-11-21

### Alterado

- O pacote passa a exigir `noopstudios/laravel-moloni` `^0.1.2` e `noopstudios/laravel-eupago` `^0.1` do Packagist, em vez de caminhos locais.

## 0.1.1 — 2026-11-21

### Alterado

- O `CommercePlugin` passa a exigir o `MoloniPlugin` no mesmo painel (a página da encomenda usa as ações de documentos do Moloni, e o PDF é uma rota que o `MoloniPlugin` regista).

### Corrigido

- As ações da tabela de documentos da encomenda atuavam sobre o primeiro documento da encomenda em vez do escolhido.

## 0.1.0 — 2026-11-18

### Adicionado

- Encomendas (`Order`) com linhas (`OrderItem`), totais calculados como o Moloni os calcula, estados `draft`, `pending_payment`, `partially_paid`, `paid`, `expired` e `cancelled` (escritos só pelo pacote), `confirm()` e `cancel()`, e número `PREFIXO-<id>`.
- Três níveis de adaptação: usar a encomenda do pacote (`meta`), estendê-la (`commerce.models.order`, alias morph `order`) ou substituí-la por um modelo próprio (`Commerce::ignoreOrderMigrations()`, contrato `Payable` e `Invoiceable` do `laravel-moloni`).
- Pagamentos e imputações (`Payment`, `PaymentAllocation`): `Commerce::recordPayment()` com chave de idempotência, um recibo para várias encomendas, `Commerce::dueCents()`, `Commerce::voidPayment()` (só pagamentos manuais).
- Fila de revisão para pagamentos que não se podem imputar (tardio, duplicado, em excesso, valor diferente no circuito A, moeda errada, transação repetida): `Commerce::allocate()`, `Commerce::resolveReview()` e o evento `PaymentNeedsReview`.
- Dois circuitos de faturação: pagar primeiro (fatura-recibo) e faturar primeiro (fatura no `confirm()` e um recibo por pagamento). Pagar nunca depende de faturar: se o Moloni falhar, a encomenda fica paga e o documento pode ser pedido de novo.
- Ligação opcional ao `laravel-eupago`: `Commerce::multibanco()` e `Commerce::mbway()`, `EupagoPayments` como `HandlesEupagoPayments`, e expiração do circuito A pela última referência Multibanco em aberto.
- `commerce:recover`, agendado de cinco em cinco minutos, para os documentos que um processo interrompido deixou por pedir.
- Eventos `PayableSettled`, `PayableExpired` e `PaymentNeedsReview`, despachados depois do commit.
- Plugin Filament v5 opcional (`CommercePlugin`): encomendas e pagamentos, com as ações de pagamento, referências, documentos, revisão e anulação, guardado pelas permissões `commerce.permissions.view` e `commerce.permissions.manage`; traduções em `pt`.
- README em português europeu.

### Notas

- Só `EUR`. MySQL/MariaDB (InnoDB) para os bloqueios de linha.
- Os ids de utilizador (`recorded_by_id`, `voided_by_id`) e dos morphs são colunas inteiras.
