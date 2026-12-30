<?php

namespace TomatoPHP\FilamentPayments\Services\Drivers;

use Illuminate\Foundation\Application;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;
use TomatoPHP\FilamentPayments\Models\Payment;
use TomatoPHP\FilamentPayments\Models\PaymentGateway as PaymentGatewayModel;
use TomatoPHP\FilamentPayments\Services\Contracts\PaymentCurrency;
use TomatoPHP\FilamentPayments\Services\Contracts\PaymentGateway;

/**
 * Nano (XNO): the customer pays straight to the merchant's own nano_ address. There is no
 * provider account, API key or webhook; the driver reads the account from a Nano node.
 *
 * Every payment gets its own exact amount: the price is converted at the CoinGecko rate, rounded
 * up to 0.0001 XNO, and a tag below that step (taken from the payment id) is added. The callback
 * then looks for a confirmed send of exactly that amount to the quoted address, made inside the
 * quote's time window, and records its hash so one send settles one payment.
 * Amounts are kept in units of 10^20 raw (1 XNO = 10^30 raw), which fit in a PHP integer.
 */
class Nano extends Driver
{
    public const DEFAULT_NODE = 'https://rainstorm.city/api';

    public const RATE_URL = 'https://api.coingecko.com/api/v3/simple/price';

    /** A quote step: 0.0001 XNO in units of 10^20 raw. */
    public const STEP_UNITS = 1_000_000;

    /** Distinct tags per step, so open quotes for the same price do not collide. */
    public const TAG_SPACE = 999_999;

    /** Sends read in one receivable call; a full page with no match is not a definitive answer. */
    public const RECEIVABLE_COUNT = 1000;

    /** History entries per page, and the most pages read back towards the quote window. */
    public const HISTORY_PAGE = 100;

    public const HISTORY_PAGES = 20;

    /** A send seen this long before the quote was made still counts (clock skew). */
    public const EARLY_SECONDS = 60;

    /** A send seen this long after the quote expired still counts, and the payment is cancelled only after it. */
    public const GRACE_SECONDS = 600;

    /** Quotes kept per payment: the current one and the one before it (two fit in method_code). */
    public const KEPT_QUOTES = 2;

    /** method_code of a settled payment: this prefix and the hash of the send that paid it. */
    public const SETTLED_PREFIX = 'nano-send:';

    public const ADDRESS_PATTERN = '/^nano_[13][13456789abcdefghijkmnopqrstuwxyz]{59}$/';

    public static function process(Payment $payment): false|string
    {
        $parameters = $payment->gateway->gateway_parameters ?? [];
        $address = self::address($parameters);

        if ($address === null) {
            return json_encode(['error' => true, 'message' => 'Nano address is not set or is not a valid nano_ address']);
        }

        $quotes = self::parseQuotes($payment->method_code);
        $quote = $quotes[0] ?? null;

        // Reopening the page shows the same quote until it expires, so a payment already sent still
        // matches. A new quote is made once it has expired or the gateway address has changed; the
        // previous quote is kept, with the address it showed, so a send made for it is still found.
        if ($quote === null || $quote['expires'] <= now()->timestamp || $quote['address'] !== $address) {
            $price = self::price((string) $payment->method_currency);

            if ($price === null) {
                return json_encode(['error' => true, 'message' => 'Could not get the XNO rate for '.$payment->method_currency]);
            }

            $created = now()->timestamp;
            $quote = [
                'units' => self::quoteUnits((float) $payment->amount + (float) $payment->charge, $price, (int) $payment->id),
                'created' => $created,
                'expires' => $created + self::ttlMinutes($parameters) * 60,
                'address' => $address,
            ];
            $quotes = array_slice([$quote, ...$quotes], 0, self::KEPT_QUOTES);
        }

        $code = self::formatQuotes($quotes);
        $payment->method_code = $code;
        $payment->save();

        $raw = self::raw($quote['units']);

        return json_encode([
            'view' => 'filament-payments::payment.Nano',
            'session' => $code,
            'address' => $address,
            'amount' => self::formatXno($quote['units']),
            'raw' => $raw,
            'uri' => 'nano:'.$address.'?amount='.$raw,
            'expires_at' => now()->setTimestamp($quote['expires'])->utc()->format('Y-m-d H:i').' UTC',
            'check_url' => route('payments.callback', 'Nano').'?session='.$payment->trx,
        ]);
    }

    public static function verify(Request $request): Application|RedirectResponse|Redirector
    {
        $payment = Payment::where('trx', $request->input('session'))->where('status', 0)->firstOrFail();
        $quotes = self::parseQuotes($payment->method_code);

        abort_if($quotes === [], 404);

        $parameters = $payment->gateway?->gateway_parameters
            ?? PaymentGatewayModel::where('alias', 'Nano')->orderBy('id', 'desc')->firstOrFail()->gateway_parameters;
        $node = self::node($parameters);
        $current = self::address($parameters ?? []);
        $taken = fn (string $hash): bool => Payment::where('method_code', self::SETTLED_PREFIX.$hash)->exists();

        $send = false;

        foreach ($quotes as $quote) {
            $address = $quote['address'] ?? $current;

            if ($address === null) {
                $send = null;

                continue;
            }

            $found = self::received($node, $address, $quote, $taken);

            if (is_string($found)) {
                $send = $found;

                break;
            }

            if ($found === null) {
                $send = null;
            }
        }

        if (is_string($send)) {
            $settled = DB::transaction(function () use ($payment, $send, $taken): bool {
                // Two checks running at once must not both deposit: the row is locked and read again.
                $locked = Payment::whereKey($payment->getKey())->lockForUpdate()->first();

                if ($locked === null || (int) $locked->status !== 0 || $taken($send)) {
                    return false;
                }

                $locked->method_code = self::SETTLED_PREFIX.$send;
                self::paymentDataUpdate($locked);

                return true;
            });

            if ($settled || (int) $payment->refresh()->status === 1) {
                return redirect($payment->success_url);
            }

            return redirect($payment->payUrl());
        }

        $latest = max(array_column($quotes, 'expires'));

        // Cancelled only when every quote was looked up and none was paid, after the grace period.
        if ($send === false && now()->timestamp > $latest + self::GRACE_SECONDS) {
            $cancelled = DB::transaction(function () use ($payment): bool {
                // A check settling the payment at the same moment wins: the row is locked and read again.
                $locked = Payment::whereKey($payment->getKey())->lockForUpdate()->first();

                if ($locked === null || (int) $locked->status !== 0) {
                    return false;
                }

                self::paymentDataUpdate($locked, true);

                return true;
            });

            if ($cancelled) {
                return redirect($payment->failed_url);
            }

            return (int) $payment->refresh()->status === 1 ? redirect($payment->success_url) : redirect($payment->payUrl());
        }

        // Not paid yet (or the node did not answer): back to the payment page.
        return redirect($payment->payUrl());
    }

    /**
     * The hash of a confirmed send of exactly the quoted amount to the address, made inside the
     * quote's window: first among sends not yet received, then among sends the account has already
     * received (wallets that receive automatically). In both cases the window is checked against the
     * send block's own time. A send that already settled another payment ($taken) is skipped.
     * False when there is none; null when the node could not be asked or gave an answer that is not
     * the expected shape, so an outage is never read as "not paid".
     *
     * @param  array{units: int, created: int, expires: int, address?: ?string}  $quote
     * @param  (callable(string): bool)|null  $taken
     */
    public static function received(string $node, string $address, array $quote, ?callable $taken = null): string|false|null
    {
        $raw = self::raw($quote['units']);
        $from = $quote['created'] - self::EARLY_SECONDS;
        $until = $quote['expires'] + self::GRACE_SECONDS;

        try {
            $receivable = self::rpc($node, [
                'action' => 'receivable',
                'account' => $address,
                'count' => (string) self::RECEIVABLE_COUNT,
                'threshold' => $raw,
                'source' => 'true',
            ]);

            $blocks = self::listField($receivable, 'blocks');

            if ($blocks === null) {
                return null;
            }

            $sends = array_keys(array_filter($blocks, fn ($block): bool => is_array($block) && ($block['amount'] ?? null) === $raw));

            // A full page may hide the send further down: a match still counts, a miss is not definitive.
            $complete = count($blocks) < self::RECEIVABLE_COUNT;

            try {
                $entries = self::historySince($node, $address, $from);
            } catch (Throwable) {
                $entries = null;
            }

            // Without the whole history back to the window a match still counts, but a miss is not definitive.
            $complete = $complete && $entries !== null;

            foreach ($entries ?? [] as $entry) {
                $receive = is_array($entry) && (
                    in_array($entry['type'] ?? null, ['receive', 'open'], true)
                    || (($entry['type'] ?? null) === 'state' && in_array($entry['subtype'] ?? null, ['receive', 'open'], true))
                );
                $source = $receive ? ($entry['link'] ?? $entry['source'] ?? null) : null;

                if (($entry['amount'] ?? null) === $raw && is_string($source) && $source !== '') {
                    $sends[] = $source;
                }
            }

            $sends = array_values(array_unique(array_filter($sends, fn ($hash): bool => is_string($hash) && $hash !== '' && ! ($taken && $taken($hash)))));

            if ($sends === []) {
                return $complete ? false : null;
            }

            $info = self::rpc($node, ['action' => 'blocks_info', 'hashes' => $sends, 'json_block' => 'true']);

            if (isset($info['error']) || ! is_array($info['blocks'] ?? null)) {
                return null;
            }

            foreach ($sends as $hash) {
                $block = $info['blocks'][$hash] ?? null;
                $time = is_array($block) ? (int) ($block['local_timestamp'] ?? 0) : 0;

                if (is_array($block) && ($block['confirmed'] ?? null) === 'true' && $time >= $from && $time <= $until) {
                    return $hash;
                }
            }

            return $complete ? false : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The account's history, newest first, page by page until an entry older than $from (the earliest
     * time a matching send may have) or the account's first block. A receive cannot come before its
     * send, so older entries cannot hold the payment. Null when the node fails, answers in another
     * shape, or HISTORY_PAGES pages do not reach that far back.
     *
     * @return list<mixed>|null
     */
    protected static function historySince(string $node, string $address, int $from): ?array
    {
        $entries = [];
        $head = null;

        for ($page = 0; $page < self::HISTORY_PAGES; $page++) {
            $body = ['action' => 'account_history', 'account' => $address, 'count' => (string) self::HISTORY_PAGE, 'raw' => 'true'];

            if ($head !== null) {
                $body['head'] = $head;
            }

            $response = self::rpc($node, $body);
            $list = self::listField($response, 'history');

            if ($list === null) {
                return null;
            }

            $reachedWindowStart = false;

            foreach ($list as $entry) {
                $entries[] = $entry;
                $time = is_array($entry) ? (int) ($entry['local_timestamp'] ?? 0) : 0;
                // A zero time is unknown (an old bootstrapped block), so it never ends the scan.
                $reachedWindowStart = $reachedWindowStart || ($time > 0 && $time < $from);
            }

            $previous = $response['previous'] ?? null;

            if ($reachedWindowStart || ! is_string($previous) || $previous === '') {
                return $entries;
            }

            $head = $previous;
        }

        return null;
    }

    /**
     * A node list field: the list, an empty list for an account the node has never seen, or null
     * for an error or an answer without the field. An empty list arrives as "".
     *
     * @param  array<string, mixed>  $response
     * @return array<mixed>|null
     */
    protected static function listField(array $response, string $field): ?array
    {
        if (isset($response['error'])) {
            return $response['error'] === 'Account not found' ? [] : null;
        }

        if (! array_key_exists($field, $response)) {
            return null;
        }

        return match (true) {
            is_array($response[$field]) => $response[$field],
            $response[$field] === '' => [],
            default => null,
        };
    }

    /**
     * The quote in units of 10^20 raw: the price in XNO rounded up to 0.0001 XNO, plus this payment's tag.
     */
    public static function quoteUnits(float $total, float $price, int $paymentId): int
    {
        $steps = (int) ceil(round($total / $price * 10_000, 6));

        return $steps * self::STEP_UNITS + ($paymentId % self::TAG_SPACE) + 1;
    }

    public static function raw(int $units): string
    {
        return $units.str_repeat('0', 20);
    }

    public static function formatXno(int $units): string
    {
        return intdiv($units, 10_000_000_000).'.'.str_pad((string) ($units % 10_000_000_000), 10, '0', STR_PAD_LEFT);
    }

    /**
     * The quotes kept in method_code, newest first: "units:created:expires:address", separated by ";".
     * A quote written before the address was kept has no address and is checked against the current one.
     *
     * @return list<array{units: int, created: int, expires: int, address: ?string}>
     */
    public static function parseQuotes(?string $code): array
    {
        $quotes = [];

        foreach (explode(';', (string) $code) as $part) {
            if (! preg_match('/^(\d{1,18}):(\d{1,12}):(\d{1,12})(?::(nano_[13][13456789abcdefghijkmnopqrstuwxyz]{59}))?$/', $part, $m)) {
                return [];
            }

            $quotes[] = ['units' => (int) $m[1], 'created' => (int) $m[2], 'expires' => (int) $m[3], 'address' => ($m[4] ?? '') ?: null];
        }

        return $quotes;
    }

    /**
     * @param  list<array{units: int, created: int, expires: int, address: ?string}>  $quotes
     */
    public static function formatQuotes(array $quotes): string
    {
        return implode(';', array_map(
            fn (array $quote): string => $quote['units'].':'.$quote['created'].':'.$quote['expires'].($quote['address'] ? ':'.$quote['address'] : ''),
            $quotes,
        ));
    }

    public static function price(string $currency): ?float
    {
        $currency = strtolower($currency);

        try {
            $price = Http::timeout(10)->acceptJson()
                ->get(self::RATE_URL, ['ids' => 'nano', 'vs_currencies' => $currency])
                ->json('nano.'.$currency);
        } catch (Throwable) {
            return null;
        }

        return is_numeric($price) && (float) $price > 0 ? (float) $price : null;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public static function address(array $parameters): ?string
    {
        $address = strtolower(trim((string) ($parameters['address'] ?? '')));

        if (str_starts_with($address, 'xrb_')) {
            $address = 'nano_'.substr($address, 4);
        }

        return preg_match(self::ADDRESS_PATTERN, $address) ? $address : null;
    }

    /**
     * @param  array<string, mixed>|null  $parameters
     */
    public static function node(?array $parameters): string
    {
        $node = trim((string) ($parameters['node_url'] ?? ''));

        return $node !== '' ? $node : self::DEFAULT_NODE;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public static function ttlMinutes(array $parameters): int
    {
        $minutes = (int) ($parameters['ttl_minutes'] ?? 60);

        return min(max($minutes, 5), 1440);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    protected static function rpc(string $node, array $body): array
    {
        return (array) Http::timeout(15)->acceptJson()->post($node, $body)->throw()->json();
    }

    public function integration(): array
    {
        return PaymentGateway::make('Nano (XNO)')
            ->alias('Nano')
            // Off until an address is set in the gateway settings.
            ->status(false)
            ->crypto(true)
            ->gateway_parameters([
                'address' => '',
                'node_url' => self::DEFAULT_NODE,
                'ttl_minutes' => 60,
            ])
            ->supported_currencies([
                PaymentCurrency::make('USD')
                    ->symbol('$')
                    ->rate(1)
                    ->minimum_amount(1)
                    ->maximum_amount(1000)
                    ->fixed_charge(0)
                    ->percent_charge(0)
                    ->toArray(),
                PaymentCurrency::make('EUR')
                    ->symbol('€')
                    ->rate(1)
                    ->minimum_amount(1)
                    ->maximum_amount(1000)
                    ->fixed_charge(0)
                    ->percent_charge(0)
                    ->toArray(),
            ])
            ->toArray();
    }
}
