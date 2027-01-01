# noopstudios/laravel-commerce

Encomendas, pagamentos e imputações para projetos Laravel 13 novos. Liga o [`noopstudios/laravel-eupago`](https://github.com/noopstudios/laravel-eupago) (opcional: Multibanco e MB WAY) ao [`noopstudios/laravel-moloni`](https://github.com/noopstudios/laravel-moloni) (obrigatório: documentos fiscais): uma encomenda paga ou faturada acaba com os documentos certos no Moloni, sem que o pagamento dependa deles.

Requisitos: PHP `^8.3`, Laravel 13, MySQL/MariaDB (InnoDB) ou PostgreSQL, `noopstudios/laravel-moloni` `^0.3.1` (instala-se com o pacote). Filament v5 é opcional (só para o painel). Licença: MIT.

## O que faz

- **Encomendas** com linhas, totais calculados como o Moloni os calcula e um estado que só o pacote escreve.
- **Pagamentos e imputações.** Um pagamento é dinheiro recebido; as imputações dizem o que ele pagou. A dívida de uma encomenda é o total menos as imputações de pagamentos não anulados e menos o que notas de crédito vivas abatem às suas faturas.
- **Dois circuitos de faturação** (ver [Os dois circuitos](#os-dois-circuitos)): pagar primeiro (fatura-recibo) ou faturar primeiro (fatura e um recibo por pagamento).
- **Fila de revisão** para o dinheiro que não se pode aplicar sozinho (tardio, duplicado, a mais, moeda errada): fica registado, sem imputação, à espera de uma decisão humana.
- **Plugin Filament** opcional para operar tudo isto.

As tabelas são `orders`, `order_items`, `payments` e `payment_allocations`.

## Instalação

```bash
composer require noopstudios/laravel-commerce
php artisan migrate   # as migrações são carregadas pelo pacote
php artisan vendor:publish --tag=commerce-config   # opcional
```

O `laravel-eupago` só é preciso para Multibanco e MB WAY (`composer require noopstudios/laravel-eupago`, versão `0.2` ou `0.3`; o pacote recusa versões anteriores); o Filament, só para o painel.

```dotenv
COMMERCE_ORDER_PREFIX=ORD   # prefixo do número da encomenda: ORD-<id>
```

Opções só em `config/commerce.php`: `models.order` (ver [Estender](#2-estender-subclasse-de-order)) e `permissions` (ver [Plugin Filament](#plugin-filament)).

### O que a aplicação tem de ter

O que vem dos pacotes irmãos não se repete aqui; ver os respetivos README.

- **laravel-moloni:** as credenciais e as definições gravadas e validadas (`php artisan moloni:check`), uma fila `database` com worker, e cache com locks partilhada. Nas definições do Moloni, em **métodos de pagamento**, mapeia as chaves que este pacote usa, os valores de `PaymentMethod`: `multibanco`, `mbway`, `transfer`, `cash` e `check`. Para o circuito B é preciso uma **data de vencimento** configurada para cada `payment_terms_days` que usares (o prazo `0` incluído).
- **laravel-eupago** (se o instalares): a chave da API, o webhook configurado no EuPago e o scheduler a correr. O pacote liga-se sozinho: regista o seu `HandlesEupagoPayments` (ver [Limites](#limites-e-notas-de-operação) se tiveres o teu).
- **Scheduler, fila e cache:** o pacote agenda `commerce:recover` de cinco em cinco minutos, por isso o `schedule:run` tem de estar ativo e o worker da fila do Moloni a correr. Uma cache `array` ou `file` não serve com mais de um processo.

## Adaptar a encomenda: três níveis

| Nível | Quando | O que fazes |
| --- | --- | --- |
| 1. Usar | A encomenda do pacote chega | Nada. Os extras vão para `meta` (JSON). |
| 2. Estender | Precisas de colunas ou métodos teus | Subclasse de `Order`, `commerce.models.order` e uma migração tua. |
| 3. Substituir | Já tens um modelo que se paga (reserva, inscrição) | `Commerce::ignoreOrderMigrations()` e implementar `Payable` e `Invoiceable` no teu modelo. |

### 1. Usar

```php
use Noop\Commerce\Models\Order;

$order = Order::create([
    'billing_name' => 'Ana Silva',
    'billing_vat' => '509999999',
    'is_business' => true,
    'meta' => ['campaign' => 'black-friday'],
]);
```

`meta` (encomenda e linhas) é um array JSON livre.

### 2. Estender (subclasse de `Order`)

```php
namespace App\Models;

use Noop\Commerce\Models\Order as BaseOrder;

class Order extends BaseOrder
{
    public function __construct(array $attributes = [])
    {
        $this->mergeFillable(['channel']);

        parent::__construct($attributes);
    }
}
```

```php
// config/commerce.php (publicado): definido antes de o pacote arrancar
'models' => ['order' => \App\Models\Order::class],
```

Acrescenta as colunas numa migração tua (`Schema::table('orders', ...)`; a tabela continua a ser `orders`). O alias morph continua a ser `order`: o `getMorphClass()` do pacote é fixo, por isso os documentos do Moloni e as imputações não dependem do nome da tua classe.

- **Campos congelados.** `billing_flow`, `currency` e `payment_terms_days` só mudam enquanto a encomenda é `draft`; depois lança `CommerceException`. As linhas também só mudam em `draft`. `status`, `paid_at`, `number`, `public_token` e os totais não são `fillable`: só o pacote os escreve.
- **`customerKey()`.** É o id estável do cliente no Moloni (o número do cliente é construído a partir dele). Por omissão, uma encomenda com comprador (`buyer`) usa a inicial do tipo do comprador mais o seu id (`U15`) e uma encomenda sem comprador usa `0` mais o id da encomenda. Se dois tipos de comprador partilharem a inicial (`Customer` e `Company`), sobrepõe o método:

```php
public function customerKey(): string
{
    return $this->buyer_type === null
        ? parent::customerKey()
        : strtoupper(substr(class_basename($this->buyer_type), 0, 2)).$this->buyer_id;   // duas letras em vez de uma
}
```

### 3. Substituir

Quando as tabelas e o modelo já são teus, diz ao pacote para não criar `orders` nem `order_items`, num `register()` ou `boot()` de um service provider teu:

```php
use Noop\Commerce\Facades\Commerce;

Commerce::ignoreOrderMigrations();
```

As tabelas `payments` e `payment_allocations` carregam sempre. O teu modelo implementa `Noop\Commerce\Contracts\Payable` e `Noop\Moloni\Contracts\Invoiceable` (ver o README do `laravel-moloni`: `toInvoiceData()`, `invoiceReference()`, `customerKey()`) e tem chave primária inteira.

```php
use Illuminate\Database\Eloquent\Model;
use Noop\Commerce\Contracts\Payable;
use Noop\Commerce\Enums\BillingFlow;
use Noop\Moloni\Contracts\Invoiceable;

class Booking extends Model implements Invoiceable, Payable
{
    public function totalCents(): int { return $this->total_cents; }

    public function currency(): string { return 'EUR'; }

    public function billingFlow(): BillingFlow { return BillingFlow::PayFirst; }

    public function canReceivePayment(): bool { return $this->status === 'awaiting_payment'; }

    public function onDueChanged(int $dueCents): void
    {
        $this->forceFill(['status' => $dueCents === 0 ? 'paid' : 'awaiting_payment'])->save();
    }

    public function onExpired(): void
    {
        $this->forceFill(['status' => 'expired'])->save();
    }

    public function paymentLabel(): string { return "Reserva {$this->id}"; }

    // toInvoiceData(), invoiceReference() e customerKey(): ver o README do laravel-moloni.
}
```

Cada método de `Payable` e quando o pacote o chama:

| Método | Quando |
| --- | --- |
| `totalCents()` | Sempre que calcula a dívida. Um total `0` não gera documentos. |
| `currency()` | Ao criar um pagamento manual (fica no pagamento), ao pedir Multibanco/MB WAY, que só cobram `EUR`, e quando o EuPago confirma um pagamento: um payable que não seja em `EUR` manda o pagamento para revisão (`currency_mismatch`). |
| `billingFlow()` | Decide o circuito: `PayFirst` (A) ou `InvoiceFirst` (B). |
| `canReceivePayment()` | Antes de um pagamento manual, antes de pedir Multibanco/MB WAY, e quando o EuPago confirma um pagamento: `false` manda o pagamento para revisão (`not_accepting_payments`). |
| `onDueChanged(int $dueCents)` | **Dentro da transação, com a linha do payable bloqueada**, depois de cada imputação e de cada anulação de pagamento. É aqui que o teu modelo atualiza o estado. Quando a dívida chega a zero o pacote dispara `PayableSettled`. |
| `onExpired()` | Dentro da transação do EuPago, quando uma referência Multibanco expirada era a última tentativa em aberto (ver [Validade](#validade-das-referências)). Decide se fecha o modelo; se fechar, dispara o `PayableExpired` tu. |
| `paymentLabel()` | Só nas mensagens de erro e no painel. |

Para o morph do teu modelo vale o que o README do `laravel-moloni` diz sobre o morph map: define-o antes do primeiro documento e não o mudes.

**O total é o que o Moloni vai faturar.** Guarda em `total_cents` o `toInvoiceData()->totalCents()` do momento em que fechas o modelo, nunca uma conta tua. `Commerce::multibanco()` e `mbway()` recusam (`DocumentNotIssuable`) um payable cujo total não é o do documento, ou que o Moloni não poderia emitir; para o saberes logo ao fechar o modelo, chama `app(\Noop\Commerce\Billing::class)->assertIssuable($model)`. Enquanto não há documento, estas chamadas correm o teu `toInvoiceData()` e o teu `invoiceReference()`, e o pedido ao Moloni volta a lê-los: têm de dar sempre o mesmo e não ter efeitos.

O pacote não pede a fatura do circuito B de um payable que não seja a sua `Order`: o teu modelo pede-a quando quiser, com `Moloni::invoice($model, $payment_terms_days)`, e o pacote trata dos recibos. No circuito A o pacote emite a fatura-recibo sozinho quando o payable fica pago (ou o recibo, se já tiver uma fatura). O plugin Filament foi pensado para o `Order` do pacote (níveis 1 e 2). No nível 3 o alias de morph `order` e o recurso **Encomendas** do plugin continuam a existir, mas só o recurso **Pagamentos** tem utilidade.

## Criar uma encomenda

```php
use Noop\Commerce\Enums\BillingFlow;
use Noop\Commerce\Models\Order;

$order = Order::create([
    'billing_name' => 'Ana Silva',
    'billing_vat' => '509999999',          // sem NIF: consumidor final
    'billing_email' => 'ana@example.com',
    'billing_country' => 'PT',
    'is_business' => true,
    'billing_flow' => BillingFlow::PayFirst,   // por omissão
    'payment_terms_days' => 0,                 // circuito B: dias até ao vencimento da fatura
    'buyer_type' => User::class,               // opcional: o comprador
    'buyer_id' => $user->id,
]);

$order->addItem([
    'name' => 'Consultoria',
    'reference' => 'CONS-1',
    'unit_net_price' => '10.00',   // sem IVA, até 5 casas decimais
    'tax_rate' => 23,
    'quantity' => 2,               // opcional; 1 por omissão
]);

$order->confirm();
```

- **Linhas.** `addItem()` aceita um array com os atributos da linha (`name`, `unit_net_price`, `tax_rate`, `quantity`, `reference`, `description`, `exemption_reason`, `moloni_product_id`, `meta`) ou um `Purchasable`. A quantidade é o argumento, senão a chave `quantity` do item, senão 1. Só se acrescentam linhas a uma encomenda `draft`.

```php
use Illuminate\Database\Eloquent\Model;
use Noop\Commerce\Contracts\Purchasable;

class Workshop extends Model implements Purchasable
{
    public function toOrderItem(): array
    {
        return [
            'name' => $this->title,
            'reference' => "WS-{$this->id}",
            'unit_net_price' => number_format($this->price_cents / 100, 5, '.', ''),
            'tax_rate' => 23,
        ];
    }
}

$order->addItem($workshop, 2);   // a linha fica ligada ao workshop (relação `purchasable`)
```

- **Totais.** São calculados a partir das linhas de fatura, linha a linha, como o Moloni os calcula (arredondamento half-up a duas casas; ver "Valores e totais" no README do `laravel-moloni`), por isso o valor cobrado é o valor faturado. `subtotal_cents`, `tax_cents` e `total_cents` atualizam-se a cada linha. Uma linha sem IVA precisa de `exemption_reason`.
- **O que o Moloni recusaria.** `confirm()` lança `DocumentNotIssuable` (uma `CommerceException`), e a encomenda fica em rascunho, se a plataforma do Moloni configurada nunca pudesse emitir o documento (no Moloni ON: textos longos de mais, ver [Moloni clássico ou Moloni ON](#moloni-clássico-ou-moloni-on)) ou se o total das linhas não for o do documento: o de uma fatura já adotada ou, numa subclasse, o do teu `toInvoiceData()`.
  - **O que não se verifica.** Com um documento vivo só se comparam os totais. Sem ele, ficam de fora a moeda, uma referência vazia, um motivo de isenção em falta e o que só o Moloni sabe (produtos, taxas, séries): isso falha ao pedir o documento, e o painel mostra-o em falta.
  - **Exceções.** O que o teu `toInvoiceData()` ou `invoiceReference()` lançar na verificação chega dentro da `DocumentNotIssuable` (`getPrevious()`). Só os erros de concorrência da base de dados (deadlock, serialização, espera por um bloqueio) passam como são, para poderes repetir a transação. O `invoiceReference()` é chamado já no `confirm()`: a referência tem de existir nessa altura.
- **`confirm()`** fecha o rascunho: passa a `pending_payment`, ou a `paid` logo (com `PayableSettled`, e sem documentos) quando o total é zero e não há um documento com outro total. Falha se não houver linhas. No circuito B pede ainda a fatura ao Moloni, depois do commit e sem nunca falhar por causa disso.
- **`cancel()`** só se a encomenda for `draft`, `pending_payment` ou `expired` e não tiver pagamentos imputados. Não toca nos documentos do Moloni nem nas referências já pedidas: um pagamento que chegue depois vai para a fila de revisão.
- **Número.** `PREFIX-<id>` (`COMMERCE_ORDER_PREFIX`). Há também um `public_token` (ULID) para URLs públicos.

### Estados

Só o pacote escreve o estado (`status` não é `fillable`).

| Estado | Quando |
| --- | --- |
| `draft` | Ao criar; as linhas ainda mudam. |
| `pending_payment` | `confirm()` com total > 0; também quando a anulação de um pagamento devolve a dívida toda. |
| `partially_paid` | Depois de uma imputação, ou de uma anulação, que deixa a dívida entre zero e o total. |
| `paid` | A dívida chegou a zero (ou `confirm()` de um total zero). Guarda `paid_at`. |
| `expired` | Circuito A: a última referência Multibanco em aberto expirou sem pagamento. |
| `cancelled` | `cancel()`. |

Uma imputação a uma encomenda `expired` ou `cancelled` (decisão de um operador, ver [`allocate`](#fila-de-revisão)) reabre-a.

## Os dois circuitos

| | A. Pagar primeiro | B. Faturar primeiro |
| --- | --- | --- |
| `billing_flow` | `PayFirst` (por omissão) | `InvoiceFirst` |
| Documento | Fatura-recibo, quando está paga | Fatura no `confirm()`, e um recibo por pagamento |
| Valor de cada pagamento | A dívida exata, num só pagamento | Qualquer valor até à dívida |
| Vários pagamentos | Não | Sim, e um pagamento pode pagar várias encomendas |
| Expira | Sim, com a última referência Multibanco | Não: a dívida mantém-se |

**A. Pagar primeiro.** `confirm()` → pedes a referência (ou registas o pagamento) pelo valor exato da dívida → o pagamento é imputado e a encomenda fica `paid` → o pacote pede ao Moloni a fatura-recibo, com o método e a data do pagamento. Um valor diferente da dívida é recusado ao pedir, e um pagamento do EuPago de outro valor vai para revisão (`amount_mismatch`). Se a encomenda já tem uma fatura normal (adotada, ou convertida de uma pró-forma), o pacote pede um recibo dela em vez da fatura-recibo.

```php
use Noop\Commerce\Facades\Commerce;
use Noop\Commerce\Models\Order;

$order = Order::create(['billing_vat' => '509999999', 'is_business' => true]);
$order->addItem(['name' => 'Consultoria', 'unit_net_price' => '10', 'tax_rate' => 23]);
$order->confirm();                                  // 12,30 € a pagar

$attempt = Commerce::multibanco($order);            // entidade e referência para o cliente
// o EuPago confirma → encomenda paga → fatura-recibo pedida ao Moloni
```

**B. Faturar primeiro.** `confirm()` pede a fatura, com o vencimento de `payment_terms_days` → cada pagamento (parcial ou total) é imputado → o pacote pede um recibo por pagamento, **assim que a fatura estiver emitida** (um pagamento recebido antes disso só recebe o recibo quando o Moloni emitir a fatura). Um pagamento que pague várias faturas tem um só recibo.

```php
use Noop\Commerce\Enums\BillingFlow;
use Noop\Commerce\Enums\PaymentMethod;
use Noop\Commerce\Facades\Commerce;
use Noop\Commerce\Models\Order;

$order = Order::create([
    'billing_flow' => BillingFlow::InvoiceFirst,
    'payment_terms_days' => 30,
    'billing_vat' => '509999999',
    'is_business' => true,
]);
$order->addItem(['name' => 'Projeto', 'unit_net_price' => '1000', 'tax_rate' => 23]);
$order->confirm();                                  // fatura a 30 dias pedida ao Moloni

Commerce::multibanco($order, 50000);                // 500,00 € agora; o resto mais tarde
Commerce::recordPayment([[$order, 73000]], PaymentMethod::Transfer, now());
```

### O pagamento não depende da faturação

Nada do que pede documentos corre dentro da transação de um pagamento, e nenhuma exceção da faturação chega a quem pagou. Se o Moloni falhar:

- a encomenda continua `paid` e o `PayableSettled` já foi disparado;
- o documento fica `failed` (ou `unknown`, ver o README do `laravel-moloni`) e **os caminhos automáticos nunca o repetem**;
- no painel aparece "Documento em falta" e a ação **Emitir documentos** (`Billing::sync($order, retryFailed: true)`) volta a pedir tudo o que falta, falhados incluídos: uma fatura ou fatura-recibo nova com os dados atuais da encomenda, um recibo falhado reenviado, e um recibo anulado no Moloni substituído por um novo.

`commerce:recover` corre de cinco em cinco minutos e, para as encomendas `pending_payment`, `partially_paid` ou `paid` mexidas nas últimas 24 horas (exceto no nível 3, em que as tabelas das encomendas são tuas) e para os payables com imputações das últimas 24 horas, pede o que falta e nunca existiu: a fatura do circuito B, a fatura-recibo do circuito A, os recibos. Apanha o processo que morreu entre o commit e o pedido, e tenta outra vez o pedido que o Moloni recusou antes de existir documento. Não repete documentos falhados. O que só se resolve com alguém a agir (`DocumentNotIssuable`: total diferente do do documento, documento de outra plataforma do Moloni) é reportado uma vez por problema, não a cada corrida. Também se corre à mão: `php artisan commerce:recover`.

## Moloni clássico ou Moloni ON

O `laravel-moloni` emite por uma de duas plataformas, escolhida em `MOLONI_PLATFORM` (`classic`, por omissão, ou `on`; ver "Moloni ON" no README dele). Aqui não há nada a configurar: os totais, os limites e os documentos seguem essa escolha.

- **Totais.** As duas arredondam o IVA de forma diferente, e o mesmo carrinho pode diferir em cêntimos. O pacote usa sempre a regra da plataforma configurada, por isso o valor cobrado é o faturado em ambas.
- **Limites.** O Moloni ON aceita 250 caracteres no nome da linha e na referência do cliente e 50 na referência do produto. `confirm()` recusa o que não couber, antes de alguém pagar.
- **Resposta perdida.** No Moloni ON, um documento por confirmar só volta a ser enviado 5 minutos depois. Entretanto conta como vivo: o pacote não pede outro nem o dá por falhado, e os recibos esperam por ele.
- **PDF.** O Moloni ON não dá ligações: a ação do painel serve o próprio PDF. No teu código usa `Moloni::pdfBytes()`, que funciona nas duas.

### Mudar de plataforma

Muda **sem encomendas confirmadas por pagar nem referências por pagar**, sem faturas por liquidar, sem documentos por emitir ou por confirmar, e com a fila vazia. As encomendas em rascunho sem documento podem ficar, porque `confirm()` volta a calcular os valores, **mas não os produtos**: um `moloni_product_id` é um id da plataforma antiga e na nova pode ser outro produto. Antes de mudar, limpa-o (`null`) ou volta a mapeá-lo nas linhas em rascunho e nos teus próprios produtos. Um rascunho que já tem uma fatura ou fatura-recibo adotada tem de ser confirmado (e pago) **antes** de mudar: depois, o total calculado pela nova plataforma pode não ser o desse documento e `confirm()` recusa-o. O que ficar para trás nunca é cobrado nem faturado por outro valor em silêncio:

| O que ficou | O que acontece | O que fazer |
| --- | --- | --- |
| Encomenda confirmada, sem documento, cujo total muda | Pedir Multibanco ou MB WAY, a pró-forma e o documento são recusados (`DocumentNotIssuable`, com os dois totais) | Cancelar e criar outra |
| A mesma, mas já paga (referência antiga, pagamento manual) | O pagamento fica registado; o documento não sai, o erro é reportado e o painel mostra "Documento em falta" | Emitir o documento à mão no Moloni pelo total da encomenda e adotá-lo. Circuito A, uma fatura-recibo: `Moloni::adopt(DocumentType::InvoiceReceipt, $id, $order)`. Circuito B, uma fatura: `Moloni::adopt(DocumentType::Invoice, $id, $order)`, e depois **Emitir documentos** para o recibo |
| Fatura da outra plataforma por pagar | Continua a valer: não se emite outra, e as notas de crédito dela continuam a abater à dívida. Os pagamentos ficam registados, mas sem recibo; o erro é reportado e o painel diz de que documento se trata. Não entra em pagamentos de várias encomendas | Voltar à plataforma antiga e usar **Emitir documentos** |
| Documento por confirmar na outra plataforma | Bloqueia a encomenda, porque pode existir; o painel di-lo | Voltar à plataforma antiga e reconciliá-lo |

Voltar à plataforma antiga é repor `MOLONI_PLATFORM` e as definições dela.

## Pagamentos

### Multibanco e MB WAY

```php
use Noop\Commerce\Facades\Commerce;

$attempt = Commerce::multibanco($order);                  // a dívida toda
$attempt = Commerce::multibanco($order, 50000);           // circuito B: uma parte
$attempt = Commerce::multibanco($order, null, now()->addDays(3)); // válida até ao fim desse dia
$attempt = Commerce::mbway($order, '912345678');
```

Devolvem a tentativa do `laravel-eupago` (`PaymentAttempt`, com `entity`, `reference`, `amount_cents`, `expires_at`). Regras:

- Exigem o `laravel-eupago` instalado, a encomenda em `EUR` e a aceitar pagamentos (`pending_payment` ou `partially_paid`).
- O total da encomenda tem de ser o do documento emitido ou por emitir, e o documento tem de poder ser emitido; senão lança `DocumentNotIssuable` e nada se pede ao EuPago. Um documento adotado pode ter cêntimos de diferença.
- Nunca se pede mais do que o documento vivo ainda deve, contando os pagamentos que ainda não têm recibo. No circuito B, passa esse valor em `$amountCents`; no A, que só aceita a dívida exata, uma fatura que deva menos do que a encomenda não se cobra, e `recordPayment()` também recusa um valor que não seja o da encomenda. Antes de receber, cancela essa fatura no Moloni (`Moloni::cancel()`, e primeiro os recibos e notas de crédito dela): a encomenda volta a cobrar-se por inteiro e sai uma fatura-recibo. Se a fatura tiver de ficar, ou estiver registada por `Moloni::adoptKnown()` (o pacote não a cancela), corrige as linhas da encomenda enquanto é rascunho, até somarem o total da fatura: sem isso, `confirm()` recusa-a nos dois circuitos. Uma fatura-recibo não deve nada, seja adotada, convertida ou pedida.
- Se o Moloni já dava parte de uma fatura adotada como liquidada e isso não está registado aqui, essa parte não se cobra. Adota as notas de crédito, importa os pagamentos e adota os recibos deles; até lá, um pagamento importado sem recibo desconta à parte, porque pode ser outro (ver [Importar pagamentos antigos](#importar-pagamentos-antigos)).
- Se o Moloni emitiu o documento com outro total (`error_type = total_mismatch`), não se cobra até alguém o ver no Moloni. O aviso não sai sozinho: cancela o documento no Moloni (`Moloni::cancel()` ou a ação do painel) e usa **Emitir documentos** (no circuito A, por pagar, basta cancelar). Se tiver recibos ou notas de crédito, cancela-os primeiro. Evita reemiti-lo: o original continua emitido no Moloni e ficas com dois; se já o fizeste, cancela também o substituído. Se o novo sair com a mesma diferença, cancela-o, emite-o à mão no Moloni pelo total da encomenda e adota-o. Entretanto, um pagamento recebido regista-se na mesma.
- Sem valor, pede-se a dívida. No circuito A só se aceita a dívida exata; no B, mais de zero e até à dívida.
- O `$expiresOn` (opcional) é uma data: a referência vale até ao fim desse dia em Lisboa (hora e fuso ignorados; um dia passado é recusado). Com `null` vale o `multibanco_days` do EuPago; se também for `null` (`laravel-eupago` 0.3), a referência não tem data-limite e o `expires_at` fica `null`. Uma referência pendente ainda válida e do mesmo valor volta sem mudar: lê o `expires_at` da tentativa devolvida. A exceção é um pedido sem data-limite, que só reutiliza uma referência também sem data-limite: se a que existe ainda vai expirar, cria outra e as duas ficam pagáveis até lá.
- **Nunca dentro de uma transação de base de dados** (o `laravel-eupago` recusa).
- Os erros são `Noop\Eupago\Exceptions\EupagoException` com `->type`: `Rejected` (podes tentar outra vez), `Unknown` (resultado incerto: não repitas, a encomenda fica bloqueada até o webhook, a expiração ou um operador a resolverem) e `Blocked` (pedido em curso, tentativa por resolver ou limite atingido). O detalhe está no README do `laravel-eupago`.
- Quando o EuPago confirma, o pacote regista o pagamento e imputa-o (ver [Fila de revisão](#fila-de-revisão) para o que não se pode imputar).

### Pagamento manual

```php
use Noop\Commerce\Enums\PaymentMethod;
use Noop\Commerce\Facades\Commerce;

$payment = Commerce::recordPayment(
    allocations: [[$order, 73000]],            // [payable, cêntimos]
    method: PaymentMethod::Transfer,           // Multibanco, Mbway, Transfer, Cash ou Check (cheque)
    paidAt: now(),
    recordedBy: $user,                         // opcional; só se guarda o id
    notes: 'Transferência de 12/11',
    idempotencyKey: 'transfer-2026-11-12-001',
);
```

O pagamento é imputado de imediato, na mesma transação, e a encomenda atualiza-se. Cada valor tem de ser maior que zero e caber na dívida; no circuito A é a dívida exata. A encomenda tem de aceitar pagamentos.

**Chave de idempotência.** Sem chave, cada chamada é um pagamento novo (gera-se um ULID). Com chave, repetir a chamada devolve o pagamento já registado, desde que seja manual, não esteja anulado e tenha o mesmo total; qualquer outro caso lança `CommerceException`. Duas chamadas simultâneas com a mesma chave registam um só pagamento.

### Um recibo para várias encomendas

Um pagamento pode pagar várias encomendas do circuito B, com um só recibo no Moloni. As regras, verificadas antes de gravar nada:

- todas em circuito B (o circuito A não partilha pagamentos);
- cada uma com a **fatura já emitida**, na plataforma do Moloni configurada;
- todas faturadas ao **mesmo cliente do Moloni**;
- nenhuma faturada a consumidor final (sem NIF);
- no máximo 25 payables por pagamento.

```php
Commerce::recordPayment(
    allocations: [
        [$orderA, 123_00],      // liquida a encomenda
        [$orderB, 50_00],       // parcial
    ],
    method: PaymentMethod::Transfer,
    paidAt: now(),
    idempotencyKey: 'transfer-2026-11-12-002',
);
```

Se alguma regra falhar, nada é gravado e a exceção diz qual. O recibo é pedido quando todas as faturas estão emitidas.

### Dívida

```php
Commerce::dueCents($order);   // int, cêntimos
```

É o total menos as imputações de pagamentos **não anulados**, menos o que as notas de crédito **vivas** (pendentes, a emitir, emitidas ou por confirmar) abatem às faturas vivas do payable, nunca abaixo de zero. É uma leitura simples, para mostrar.

### Fila de revisão

Quando o EuPago confirma um pagamento que não se pode imputar à encomenda inteira, o pacote **regista o pagamento sem imputação**, com `needs_review = true` e um `review_reason`, dispara `PaymentNeedsReview` e deixa a encomenda como estava. O webhook fica processado: não há reenvios.

| `review_reason` | Quando |
| --- | --- |
| `not_accepting_payments` | A encomenda já não aceita pagamentos: tardio (`expired`, `cancelled`, ainda `draft`) ou duplicado (já `paid`). |
| `exceeds_due` | Circuito B: valor acima da dívida de agora (excesso). |
| `amount_mismatch` | Circuito A: valor diferente da dívida. |
| `currency_mismatch` | Encomenda noutra moeda que não `EUR`. |
| `duplicate_transaction` | O identificador de transação do EuPago já estava registado noutro pagamento. |

Quem decide:

```php
// Aplicar a uma encomenda, uma só vez; reabre uma encomenda expirada ou cancelada
$allocation = Commerce::allocate($payment, $order);          // até ao que o pagamento tem e a encomenda deve
$allocation = Commerce::allocate($payment, $order, 5000);    // ou um valor

// Tirar da fila sem aplicar (reembolsado, tratado fora)
Commerce::resolveReview($payment, 'Reembolsado por transferência a 14/11');
```

- `allocate()` aplica o pagamento a **uma** encomenda, **uma só vez**: recusa se o pagamento já não está em revisão, está anulado, já foi imputado, ou a encomenda é `draft`; no circuito A tem de ser pela dívida toda. Se o valor imputado for menos que o pagamento, o resto continua em revisão até `resolveReview()`.
- `resolveReview()` acrescenta a nota ao pagamento e tira-o da fila.

### Importar pagamentos antigos

```php
$payment = Commerce::importPayment(
    allocations: [[$order, 73000]],            // [payable, cêntimos]
    method: PaymentMethod::Transfer,
    paidAt: Carbon::parse('2025-03-14'),
    externalId: 'legacy-payment-1042',         // obrigatório; identifica o pagamento no sistema antigo
    notes: 'Importado do sistema anterior',    // opcional
);
```

Para pagamentos anteriores ao pacote. Importa por esta ordem:

1. adota a fatura ou fatura-recibo de cada encomenda: `Moloni::adopt(...)`; a `Order` do pacote adota-se ainda em rascunho;
2. confirma a encomenda (`$order->confirm()`): confirmar uma encomenda sem fatura pede uma no circuito B, e uma com fatura adotada só se confirma se o total for o dela (acerta as linhas enquanto é rascunho);
3. `Commerce::importPayment(...)`;
4. adota o recibo com o pagamento como `invoiceable`: `Moloni::adopt(DocumentType::Receipt, $id, $payment)`.

A ordem importa: um recibo adotado antes, com outro `invoiceable`, já não se readota, e `voidPayment()` só vê os recibos do próprio pagamento.

- Cada encomenda tem de ter uma FT ou FR adotada e emitida. O valor tem de caber na dívida; no circuito A, é a dívida toda de uma só encomenda. O estado da encomenda não conta, mas uma encomenda em rascunho é recusada.
- **Nunca pede documentos:** `Billing::sync()` e `commerce:recover` ignoram pagamentos com `source = import`. Não dispara `PayableSettled`; o `onDueChanged()` corre como de costume.
- **Idempotente pelo `externalId`:** repetir com as mesmas imputações devolve o pagamento já importado; com outras imputações, ou se foi anulado, lança `CommerceException` (numa repetição em lote, conta-se como ignorado).
- Não faz chamadas externas: pode correr dentro de uma transação tua.
- A `Order` do pacote que fica paga recebe a data do pagamento como `paid_at`; um `Payable` próprio só é avisado da nova dívida em `onDueChanged()` (sem data).
- Anula-se com `voidPayment()`, como um manual.
- **Faturas registadas com `Moloni::adoptKnown()`.** O Moloni recusa sempre recibos do pacote para elas. Passa o recibo fora do pacote e regista-o da mesma forma, com o pagamento como dono (`Moloni::adopt()` não o liga a uma fatura destas): `Moloni::adoptKnown(new KnownDocument(type: DocumentType::Receipt, ..., allocations: [[$invoice, 73000]]), $payment)`. Isto vale também para pagamentos normais. No circuito A o pacote não pede esse recibo sozinho; o painel mostra-o em falta até o registares.
- Uma importação parcial numa encomenda com uma FR adotada e viva não se anula nem se volta a importar com outras imputações: anula primeiro a FR no Moloni.
- No circuito B, se a fatura adotada de uma `Order` do pacote for anulada mais tarde, **Emitir documentos** (`Billing::sync($order, retryFailed: true)`) pede uma fatura nova: anula primeiro o pagamento importado.

### Anular um pagamento

```php
Commerce::voidPayment($payment, 'Enganei-me no valor', $user);
```

Só pagamentos **manuais** ou **importados**. As encomendas que ele pagou voltam a dever esse valor (e o estado atualiza-se: `pending_payment` ou `partially_paid`). É recusado enquanto existir um recibo vivo desse pagamento ou uma fatura-recibo viva de alguma das encomendas (em qualquer circuito): cancela primeiro o documento no Moloni. Os documentos nunca se tocam por ele. O pagamento seguinte recebe o seu documento automaticamente: no circuito A, a fatura-recibo cancelada ou falhada do pagamento anulado já não impede que o pacote peça uma nova, com o método e a data do novo pagamento; no circuito B cada pagamento tem o seu recibo.

### Validade das referências

Só uma referência **Multibanco expirada** que fosse a **última tentativa em aberto** fecha uma encomenda do circuito A que ainda esteja `pending_payment` (passa a `expired` e dispara `PayableExpired`). Um pedido MB WAY que expira ou é recusado nunca fecha nada: o cliente pode pedir outro pagamento. No circuito B nada expira. Uma encomenda `expired` já não aceita novos pedidos; um pagamento tardio vai para revisão e pode ser aplicado com `allocate()`.

## Eventos

Todos despachados depois do commit (`ShouldDispatchAfterCommit`), com a propriedade pública indicada:

| Evento | Propriedade | Quando |
| --- | --- | --- |
| `Noop\Commerce\Events\PayableSettled` | `payable` | A dívida chegou a zero (também uma encomenda de total zero ao confirmar). Pode voltar a disparar se um pagamento for anulado e a encomenda for paga outra vez: o listener deve ser idempotente. |
| `Noop\Commerce\Events\PayableExpired` | `payable` | Uma encomenda do circuito A expirou. |
| `Noop\Commerce\Events\PaymentNeedsReview` | `payment` | Um pagamento foi para a fila de revisão. |

Exemplo, entregar o produto quando a encomenda está paga:

```php
namespace App\Listeners;

use Noop\Commerce\Events\PayableSettled;
use Noop\Commerce\Models\Order;

class DeliverPurchase
{
    public function handle(PayableSettled $event): void
    {
        if (! $event->payable instanceof Order) {
            return;
        }

        foreach ($event->payable->items()->with('purchasable')->get() as $item) {
            $item->purchasable?->deliverTo($event->payable);   // o teu código; idempotente
        }
    }
}
```

O Laravel descobre o listener pelo tipo do argumento de `handle()`. O evento é independente do Moloni: dispara mesmo que a fatura-recibo ainda não exista.

## Plugin Filament

```php
use Noop\Commerce\Filament\CommercePlugin;
use Noop\Moloni\Filament\MoloniPlugin;

$panel->plugins([CommercePlugin::make(), MoloniPlugin::make()]);
```

O `MoloniPlugin` é obrigatório no mesmo painel: sem ele, o `CommercePlugin` lança uma exceção ao arrancar.

Acrescenta o recurso **Encomendas** e o recurso **Pagamentos** (só de leitura: nada se cria, edita ou apaga diretamente). As traduções para `pt` vêm com o pacote. O acesso segue duas habilitações, verificadas com `$user->can()`:

```php
// config/commerce.php
'permissions' => [
    'view' => 'view orders',      // vê as encomendas e os pagamentos
    'manage' => 'manage orders',  // corre as ações (e também vê)
],
```

Define-as no teu `Gate` ou no teu pacote de permissões. Uma permissão `null` (ou vazia) nunca concede nada. O pacote regista as suas policies, exceto para um modelo em que já tenhas registado uma; um host que registe a sua própria policy para o modelo da encomenda ou para `Payment` tem de definir nela a habilitação `manage`, senão todas as ações ficam escondidas.

- **Encomendas.** Lista com número, nome, total, dívida, estado e circuito, e filtro por estado. A página da encomenda mostra os dados, as linhas, os pagamentos (aplicados, em revisão, anulados), as tentativas do EuPago e os documentos do Moloni, e um aviso "Documento em falta" quando falta um, que diz qual é o documento quando a causa está noutra plataforma do Moloni. Ações: **Registar pagamento** (inclui pagar outras encomendas em aberto do mesmo cliente, com um só recibo), **Gerar referência Multibanco**, **Pedir MB WAY**, **Emitir documentos**, **Pró-forma** e **Cancelar encomenda**.
- **Pagamentos.** Lista com filtro "em revisão" ligado por omissão. Ações: **Imputar a uma encomenda** (`allocate`), **Dar como tratado** (`resolveReview`) e **Anular** (`voidPayment`, só manuais sem recibo vivo).
- **Documentos.** As ações das linhas (PDF, reemitir, nota de crédito, cancelar) são as do `laravel-moloni` e seguem as **permissões do Moloni**, não estas.
- **Ações do EuPago.** As ações Multibanco e MB WAY e a tabela de tentativas só aparecem com o `laravel-eupago` instalado.
- Nenhuma ação abre uma transação de base de dados, mesmo num painel com `databaseTransactions()`; o que o pacote recusa aparece como notificação de erro.

## Testar na aplicação

Com `Moloni::fake()` e `Eupago::fake()` não há rede nem credenciais, e as regras e os eventos funcionam como em produção:

```php
use Noop\Commerce\Enums\OrderStatus;
use Noop\Commerce\Facades\Commerce;
use Noop\Commerce\Models\Order;
use Noop\Eupago\Facades\Eupago;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Facades\Moloni;

it('settles the order and issues the invoice-receipt', function () {
    $moloni = Moloni::fake();
    $eupago = Eupago::fake();

    $order = Order::create(['billing_vat' => '509999999', 'is_business' => true]);
    $order->addItem(['name' => 'Consultoria', 'unit_net_price' => '10', 'tax_rate' => 23]);
    $order->confirm();

    $attempt = Commerce::multibanco($order);
    $eupago->pay($attempt);

    expect($order->refresh()->status)->toBe(OrderStatus::Paid);
    $moloni->assertIssued(DocumentType::InvoiceReceipt, fn ($document) => $document->invoiceable->is($order));
});
```

`$eupago->expire($attempt)` simula a expiração, e `Moloni::fake()->failNext(...)` o falhanço de um documento. A tabela `settings` do spatie tem de existir na base de dados de testes (ver o README do `laravel-moloni`).

## Limites e notas de operação

- **Dinheiro que só aparece nas tabelas do EuPago.** Uma segunda transação numa tentativa já paga, um payable apagado e eventos `rejected` do webhook não passam pela fila de revisão deste pacote. Escuta `Noop\Eupago\Events\PaymentNeedsReview` e vigia o painel do EuPago.
- **Um `HandlesEupagoPayments` teu** substitui o do pacote (que só se regista se nada estiver ligado). Para o manteres, delega nele:

```php
use Noop\Commerce\Eupago\EupagoPayments;
use Noop\Eupago\Contracts\HandlesEupagoPayments;
use Noop\Eupago\Data\ConfirmedPayment;
use Noop\Eupago\Models\PaymentAttempt;

class HostPayments implements HandlesEupagoPayments
{
    public function __construct(private readonly EupagoPayments $commerce) {}

    public function canReceive(PaymentAttempt $attempt): bool
    {
        return $this->commerce->canReceive($attempt);
    }

    public function received(PaymentAttempt $attempt, ConfirmedPayment $payment): void
    {
        $this->commerce->received($attempt, $payment);
    }

    public function expired(PaymentAttempt $attempt): void
    {
        $this->commerce->expired($attempt);
    }
}
```

- **Não uses o "reenviar" da página de documentos do próprio Moloni** para recibos ou faturas-recibo de encomendas: reenvia os dados congelados, mesmo que o pagamento tenha sido anulado entretanto. Usa **Emitir documentos**.
- **Uma nota de crédito reduz a dívida mas não muda o estado da encomenda.** Cancela-a à mão se for o caso.
- **Uma nota de crédito emitida entre um pagamento e o seu recibo** pode fazer o Moloni recusar o recibo.
- **Ids.** `recorded_by_id`, `voided_by_id` e os ids dos morphs (`payable_*`, `buyer_*`, `purchasable_*`) são colunas inteiras: o utilizador e os modelos têm de ter chave primária inteira.
- **Só `EUR`.** O Moloni e o EuPago só trabalham com euros.
- **MySQL/MariaDB (InnoDB) e PostgreSQL.** Os bloqueios de linha (`SELECT … FOR UPDATE`) dependem deles, como no `laravel-moloni`. No PostgreSQL só em `READ COMMITTED` (o nível por omissão): não uses transações tuas em `REPEATABLE READ` ou `SERIALIZABLE`. Dentro de uma transação tua, um deadlock chega-te já com a transação anulada: repete a unidade de trabalho.
- **Sem integração com pacotes de auditoria.** Quem registou ou anulou um pagamento fica só no id do utilizador.

## Testes do pacote

```bash
vendor/bin/pest
```

Usam SQLite em memória por omissão. A suite toda também corre em PostgreSQL:

```bash
COMMERCE_TEST_DB=pgsql COMMERCE_TEST_PGSQL_DATABASE=laravel_commerce_test vendor/bin/pest
```

Os testes dos bloqueios de linha correm em cada servidor com base configurada (MySQL, PostgreSQL ou os dois); sem nenhuma, ficam saltados:

```bash
COMMERCE_TEST_MYSQL_DATABASE=laravel_commerce_test COMMERCE_TEST_PGSQL_DATABASE=laravel_commerce_test \
vendor/bin/pest tests/Feature/LedgerLockingTest.php
```

As outras variáveis são `COMMERCE_TEST_{MYSQL,PGSQL}_{HOST,PORT,USERNAME,PASSWORD}` (ver `tests/Concurrency.php`). As bases têm de ser **dedicadas** (apaga todas as tabelas). O segundo cliente é um processo bifurcado: precisa das extensões `pcntl` e `posix`.

## Desenvolvimento

O `composer.json` publicado pede os pacotes irmãos ao Packagist, por isso o CI e os outros programadores não precisam de mais nada.

Para testar contra alterações locais ainda não publicadas nos irmãos, clona os três repositórios lado a lado (`laravel-commerce`, `laravel-moloni`, `laravel-eupago`) e corre `bin/link-siblings` depois de `composer install` (repete depois de um `composer update` que os reinstale). `bin/link-siblings --undo` volta às versões publicadas.

Para uma alteração que abrange dois pacotes: altera e testa localmente com as ligações, publica primeiro o pacote base (tag), depois sobe aqui a versão exigida e publica este.

## Licença

MIT.
