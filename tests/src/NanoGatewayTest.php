<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use TomatoPHP\FilamentPayments\Livewire\PaymentProcess;
use TomatoPHP\FilamentPayments\Models\Payment;
use TomatoPHP\FilamentPayments\Models\PaymentGateway;
use TomatoPHP\FilamentPayments\Services\Drivers\Nano;
use TomatoPHP\FilamentPayments\Tests\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

function nanoAddress(): string
{
    return 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3';
}

// $100 at $0.80 = 125 XNO; the first payment (id 1) gets tag 2.
function nanoRaw(): string
{
    return '125000000000200000000000000000000';
}

beforeEach(function () {
    config()->set('filament-payments.drivers', [Nano::class]);

    $this->user = User::factory()->create(['name' => 'Acme Store']);

    actingAs($this->user, 'testing');

    $this->gateway = PaymentGateway::query()->create([
        ...(new Nano)->integration(),
        'status' => 1,
        'sort_order' => 1,
        'gateway_parameters' => ['address' => nanoAddress(), 'node_url' => '', 'ttl_minutes' => 60],
    ]);

    $this->node = [];
    $this->rate = 0.8;

    Http::fake([
        'api.coingecko.com/*' => fn () => Http::response(['nano' => ['usd' => $this->rate, 'eur' => $this->rate]]),
        'rainstorm.city/*' => function (Request $request) {
            $answer = $this->node[$request->data()['action'] ?? ''] ?? Http::response(['error' => 'unexpected'], 500);

            return $answer instanceof Closure ? $answer($request) : $answer;
        },
    ]);
});

function processNano($test): Payment
{
    $payment = createPayment($test->user);

    livewire(PaymentProcess::class, ['trx' => $payment->trx])->call('process');

    return $payment->refresh();
}

function nanoReceivable(array $blocks): array
{
    return ['blocks' => $blocks === [] ? '' : $blocks];
}

it('quotes a unique amount rounded up to 0.0001 XNO', function () {
    // 10 / 0.88 = 11.36363.. -> 11.3637 XNO, plus tag 42 for payment id 41.
    $units = Nano::quoteUnits(10, 0.88, 41);

    expect(Nano::formatXno($units))->toBe('11.3637000042')
        ->and(Nano::raw($units))->toBe('11363700004200000000000000000000')
        ->and(Nano::formatXno(Nano::quoteUnits(10, 0.88, 42)))->not->toBe(Nano::formatXno($units));
});

it('shows the exact amount, the address and a nano: link', function () {
    $payment = createPayment($this->user);

    livewire(PaymentProcess::class, ['trx' => $payment->trx])
        ->call('process')
        ->assertSee('125.0000000002 XNO')
        ->assertSee(nanoAddress())
        ->assertSee('nano:'.nanoAddress().'?amount='.nanoRaw(), false)
        ->assertSee(route('payments.callback', 'Nano').'?session='.$payment->trx, false);

    expect($payment->refresh()->method_code)->toStartWith('1250000000002:');
});

it('keeps the same quote when the payment page is opened again', function () {
    $payment = processNano($this);
    $first = $payment->method_code;

    $this->rate = 0.5;

    livewire(PaymentProcess::class, ['trx' => $payment->trx])->call('process')->assertSee('125.0000000002 XNO');

    expect($payment->refresh()->method_code)->toBe($first);
});

it('makes a new quote once the old one has expired', function () {
    $payment = processNano($this);

    $this->rate = 0.5;
    $this->travel(61)->minutes();

    livewire(PaymentProcess::class, ['trx' => $payment->trx])->call('process')->assertSee('200.0000000002 XNO');
});

it('does not process without a valid nano address', function () {
    $this->gateway->update(['gateway_parameters' => ['address' => 'nano_not-an-address']]);
    $payment = createPayment($this->user);

    livewire(PaymentProcess::class, ['trx' => $payment->trx])->call('process')->assertDontSee('Exact amount');

    expect($payment->refresh()->method_code)->toBeNull();
});

it('accepts the legacy xrb_ prefix', function () {
    expect(Nano::address(['address' => ' XRB_'.substr(nanoAddress(), 5)]))->toBe(nanoAddress())
        ->and(Nano::address(['address' => '']))->toBeNull()
        ->and(Nano::address(['address' => substr(nanoAddress(), 0, -1)]))->toBeNull();
});

it('completes the payment when a confirmed send of the exact amount is receivable', function () {
    $payment = processNano($this);

    $this->node = [
        'receivable' => nanoReceivable(['AAA' => ['amount' => nanoRaw(), 'source' => 'nano_1src']]),
        'blocks_info' => ['blocks' => ['AAA' => ['confirmed' => 'true', 'amount' => nanoRaw(), 'local_timestamp' => (string) (now()->timestamp + 30)]]],
    ];

    $this->get(route('payments.callback', 'Nano').'?session='.$payment->trx)
        ->assertRedirect('https://shop.example.test/success');

    expect((int) $payment->refresh()->status)->toBe(1);

    Http::assertSent(fn (Request $request) => ($request->data()['action'] ?? null) === 'receivable'
        && $request->data()['account'] === nanoAddress()
        && $request->data()['threshold'] === nanoRaw()
        && $request->url() === Nano::DEFAULT_NODE);
});

it('completes the payment from the history when the wallet already received it', function () {
    $payment = processNano($this);

    // The wallet received the send long after the quote expired; the send itself was made in time.
    $this->node = [
        'receivable' => nanoReceivable([]),
        'account_history' => ['history' => [
            ['type' => 'state', 'subtype' => 'send', 'amount' => nanoRaw(), 'link' => 'SENT-BY-US', 'local_timestamp' => (string) (now()->timestamp + 10)],
            ['type' => 'state', 'subtype' => 'receive', 'amount' => nanoRaw(), 'link' => 'CCC', 'local_timestamp' => (string) (now()->timestamp + 86400)],
        ]],
        'blocks_info' => ['blocks' => ['CCC' => ['confirmed' => 'true', 'local_timestamp' => (string) (now()->timestamp + 20)]]],
    ];

    $this->get(route('payments.callback', 'Nano').'?session='.$payment->trx)
        ->assertRedirect('https://shop.example.test/success');

    expect((int) $payment->refresh()->status)->toBe(1)
        ->and($payment->method_code)->toBe(Nano::SETTLED_PREFIX.'CCC');

    Http::assertSent(fn (Request $request) => ($request->data()['action'] ?? null) === 'blocks_info' && $request->data()['hashes'] === ['CCC']);
});

it('does not count a received send made outside the quote window', function () {
    $payment = processNano($this);

    $this->node = [
        'receivable' => nanoReceivable([]),
        'account_history' => ['history' => [
            ['type' => 'state', 'subtype' => 'receive', 'amount' => nanoRaw(), 'link' => 'OLD', 'local_timestamp' => (string) (now()->timestamp + 20)],
        ]],
        'blocks_info' => ['blocks' => ['OLD' => ['confirmed' => 'true', 'local_timestamp' => (string) (now()->timestamp - 3600)]]],
    ];

    $this->get(route('payments.callback', 'Nano').'?session='.$payment->trx)
        ->assertRedirectContains('/pay/'.$payment->trx);

    expect((int) $payment->refresh()->status)->toBe(0);
});

it('still finds a send made for the previous quote after the quote was renewed', function () {
    $payment = processNano($this);
    $sentAt = now()->timestamp + 30;

    $this->rate = 0.5;
    $this->travel(61)->minutes();
    livewire(PaymentProcess::class, ['trx' => $payment->trx])->call('process')->assertSee('200.0000000002 XNO');

    expect(Nano::parseQuotes($payment->refresh()->method_code))->toHaveCount(2);

    // The customer had paid the first quote, 125.0000000002 XNO.
    $this->node = [
        'account_history' => ['history' => ''],
        'blocks_info' => ['blocks' => ['DDD' => ['confirmed' => 'true', 'local_timestamp' => (string) $sentAt]]],
    ];
    $this->node['receivable'] = nanoReceivable(['DDD' => ['amount' => nanoRaw()]]);

    $this->get(route('payments.callback', 'Nano').'?session='.$payment->trx)
        ->assertRedirect('https://shop.example.test/success');

    expect((int) $payment->refresh()->status)->toBe(1);
});

it('looks for the payment at the address the quote showed, and quotes again after an address change', function () {
    $payment = processNano($this);
    $other = 'nano_1111111111111111111111111111111111111111111111111111hifc8npp';

    $this->gateway->update(['gateway_parameters' => ['address' => $other, 'node_url' => '', 'ttl_minutes' => 60]]);

    $this->node = [
        'receivable' => nanoReceivable(['EEE' => ['amount' => nanoRaw()]]),
        'account_history' => ['history' => ''],
        'blocks_info' => ['blocks' => ['EEE' => ['confirmed' => 'true', 'local_timestamp' => (string) (now()->timestamp + 30)]]],
    ];

    $this->get(route('payments.callback', 'Nano').'?session='.$payment->trx)
        ->assertRedirect('https://shop.example.test/success');

    Http::assertSent(fn (Request $request) => ($request->data()['action'] ?? null) === 'receivable' && $request->data()['account'] === nanoAddress());

    // A payment still open when the address changes gets a quote for the new address.
    $next = processNano($this);
    $this->gateway->update(['gateway_parameters' => ['address' => nanoAddress(), 'node_url' => '', 'ttl_minutes' => 60]]);
    livewire(PaymentProcess::class, ['trx' => $next->trx])->call('process')->assertSee(nanoAddress());

    expect(array_column(Nano::parseQuotes($next->refresh()->method_code), 'address'))->toBe([nanoAddress(), $other]);
});

it('does not let one send settle two payments', function () {
    $payment = processNano($this);
    $other = createPayment($this->user);
    $other->update(['status' => 1, 'method_code' => Nano::SETTLED_PREFIX.'FFF']);

    $this->node = [
        'receivable' => nanoReceivable(['FFF' => ['amount' => nanoRaw()]]),
        'account_history' => ['history' => ''],
        'blocks_info' => ['blocks' => ['FFF' => ['confirmed' => 'true', 'local_timestamp' => (string) (now()->timestamp + 30)]]],
    ];

    $this->get(route('payments.callback', 'Nano').'?session='.$payment->trx)
        ->assertRedirectContains('/pay/'.$payment->trx);

    expect((int) $payment->refresh()->status)->toBe(0);
});

it('reads the history page by page back to the quote window', function () {
    $payment = processNano($this);
    $later = (string) (now()->timestamp + 120);

    $this->node = [
        'receivable' => nanoReceivable([]),
        'account_history' => fn (Request $request) => ($request->data()['head'] ?? null) === 'P1'
            ? ['history' => [
                ['type' => 'state', 'subtype' => 'receive', 'amount' => nanoRaw(), 'link' => 'HHH', 'local_timestamp' => (string) (now()->timestamp + 40)],
                ['type' => 'state', 'subtype' => 'send', 'amount' => '1', 'link' => 'x', 'local_timestamp' => (string) (now()->timestamp - 7200)],
            ]]
            : ['history' => array_fill(0, 100, ['type' => 'state', 'subtype' => 'send', 'amount' => '1', 'link' => 'x', 'local_timestamp' => $later]), 'previous' => 'P1'],
        'blocks_info' => ['blocks' => ['HHH' => ['confirmed' => 'true', 'local_timestamp' => (string) (now()->timestamp + 30)]]],
    ];

    $this->get(route('payments.callback', 'Nano').'?session='.$payment->trx)
        ->assertRedirect('https://shop.example.test/success');

    Http::assertSent(fn (Request $request) => ($request->data()['action'] ?? null) === 'account_history' && ($request->data()['head'] ?? null) === 'P1');
});

it('never cancels after a scan that did not reach the whole window', function (array $node) {
    $payment = processNano($this);
    $this->node = $node;

    $this->travel(3)->hours();
    $this->get(route('payments.callback', 'Nano').'?session='.$payment->trx)
        ->assertRedirectContains('/pay/'.$payment->trx);

    expect((int) $payment->refresh()->status)->toBe(0);
})->with([
    'a full receivable page with no match' => [[
        'receivable' => nanoReceivable(array_combine(
            array_map(fn (int $i): string => 'R'.$i, range(1, Nano::RECEIVABLE_COUNT)),
            array_fill(0, Nano::RECEIVABLE_COUNT, ['amount' => '125000000000200000000000000000001']),
        )),
        'account_history' => ['history' => ''],
    ]],
    'more history than the page limit' => [[
        'receivable' => nanoReceivable([]),
        'account_history' => ['history' => [['type' => 'state', 'subtype' => 'send', 'amount' => '1', 'link' => 'x', 'local_timestamp' => '0']], 'previous' => 'MORE'],
    ]],
]);

it('never cancels on an answer that is not the expected shape', function (array $node) {
    $payment = processNano($this);
    $this->node = $node;

    $this->travel(3)->hours();
    $this->get(route('payments.callback', 'Nano').'?session='.$payment->trx)
        ->assertRedirectContains('/pay/'.$payment->trx);

    expect((int) $payment->refresh()->status)->toBe(0);
})->with([
    'answers without the fields' => [['receivable' => ['ok' => 'true'], 'account_history' => ['ok' => 'true']]],
    'receivable error' => [['receivable' => ['error' => 'unavailable'], 'account_history' => ['history' => '']]],
    'history error' => [['receivable' => nanoReceivable([]), 'account_history' => ['error' => 'unavailable']]],
    'blocks_info error' => [['receivable' => nanoReceivable(['GGG' => ['amount' => nanoRaw()]]), 'account_history' => ['history' => ''], 'blocks_info' => ['error' => 'unavailable']]],
]);

it('keeps waiting for a different amount, an unconfirmed send or one sent before the quote', function (array $block) {
    $payment = processNano($this);

    $this->node = [
        'receivable' => nanoReceivable(['BBB' => ['amount' => $block['amount'], 'source' => 'nano_1src']]),
        'blocks_info' => ['blocks' => ['BBB' => [
            'confirmed' => $block['confirmed'],
            'amount' => $block['amount'],
            'local_timestamp' => (string) (now()->timestamp + $block['offset']),
        ]]],
        'account_history' => ['history' => []],
    ];

    $this->get(route('payments.callback', 'Nano').'?session='.$payment->trx)
        ->assertRedirectContains('/pay/'.$payment->trx);

    expect((int) $payment->refresh()->status)->toBe(0);
})->with([
    'one raw more' => [['amount' => '125000000000200000000000000000001', 'confirmed' => 'true', 'offset' => 30]],
    'not confirmed' => [['amount' => nanoRaw(), 'confirmed' => 'false', 'offset' => 30]],
    'sent before the quote' => [['amount' => nanoRaw(), 'confirmed' => 'true', 'offset' => -3600]],
]);

it('keeps the payment open when the node does not answer', function () {
    $payment = processNano($this);

    $this->travel(3)->hours();

    $this->get(route('payments.callback', 'Nano').'?session='.$payment->trx)
        ->assertRedirectContains('/pay/'.$payment->trx);

    expect((int) $payment->refresh()->status)->toBe(0);
});

it('cancels the payment once the quote and its grace period have passed', function () {
    $payment = processNano($this);

    $this->node = ['receivable' => ['error' => 'Account not found'], 'account_history' => ['error' => 'Account not found']];

    $this->travel(65)->minutes();
    $this->get(route('payments.callback', 'Nano').'?session='.$payment->trx)
        ->assertRedirectContains('/pay/'.$payment->trx);

    $this->travel(10)->minutes();
    $this->get(route('payments.callback', 'Nano').'?session='.$payment->trx)
        ->assertRedirect('https://shop.example.test/cancel');

    expect((int) $payment->refresh()->status)->toBe(2);
});

it('uses the node set in the gateway settings', function () {
    $this->gateway->update(['gateway_parameters' => ['address' => nanoAddress(), 'node_url' => 'https://node.example.test/rpc']]);
    $payment = processNano($this);

    Http::fake(['node.example.test/*' => Http::response(['history' => []])]);

    $this->get(route('payments.callback', 'Nano').'?session='.$payment->trx);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://node.example.test/rpc');
});

it('ships in the default drivers, switched off until an address is set', function () {
    expect(require __DIR__.'/../../config/filament-payments.php')
        ->toHaveKey('drivers')
        ->and((require __DIR__.'/../../config/filament-payments.php')['drivers'])->toContain(Nano::class)
        ->and((new Nano)->integration())->toMatchArray(['alias' => 'Nano', 'status' => false, 'crypto' => true]);
});
