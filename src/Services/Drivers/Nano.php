<?php

namespace TomatoPHP\FilamentPayments\Services\Drivers;

use Illuminate\Foundation\Application;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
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
 * then looks for a confirmed receive of exactly that amount inside the quote's time window.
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

    /** A send seen this long before the quote was made still counts (clock skew). */
    public const EARLY_SECONDS = 60;

    /** A send seen this long after the quote expired still counts, and the payment is cancelled only after it. */
    public const GRACE_SECONDS = 600;

    public const ADDRESS_PATTERN = '/^nano_[13][13456789abcdefghijkmnopqrstuwxyz]{59}$/';

    public static function process(Payment $payment): false|string
    {
        $parameters = $payment->gateway->gateway_parameters ?? [];
        $address = self::address($parameters);

        if ($address === null) {
            return json_encode(['error' => true, 'message' => 'Nano address is not set or is not a valid nano_ address']);
        }

        $quote = self::parseQuote($payment->method_code);

        // Reopening the page shows the same quote until it expires, so a payment already sent still matches.
        if ($quote === null || $quote['expires'] <= now()->timestamp) {
            $price = self::price((string) $payment->method_currency);

            if ($price === null) {
                return json_encode(['error' => true, 'message' => 'Could not get the XNO rate for '.$payment->method_currency]);
            }

            $created = now()->timestamp;
            $quote = [
                'units' => self::quoteUnits((float) $payment->amount + (float) $payment->charge, $price, (int) $payment->id),
                'created' => $created,
                'expires' => $created + self::ttlMinutes($parameters) * 60,
            ];
        }

        $code = $quote['units'].':'.$quote['created'].':'.$quote['expires'];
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
        $quote = self::parseQuote($payment->method_code);

        abort_if($quote === null, 404);

        $parameters = $payment->gateway?->gateway_parameters
            ?? PaymentGatewayModel::where('alias', 'Nano')->orderBy('id', 'desc')->firstOrFail()->gateway_parameters;
        $address = self::address($parameters ?? []);

        abort_if($address === null, 404);

        $received = self::received(self::node($parameters), $address, $quote);

        if ($received === true) {
            self::paymentDataUpdate($payment);

            return redirect($payment->success_url);
        }

        if ($received === false && now()->timestamp > $quote['expires'] + self::GRACE_SECONDS) {
            self::paymentDataUpdate($payment, true);

            return redirect($payment->failed_url);
        }

        // Not paid yet (or the node did not answer): back to the payment page.
        return redirect($payment->payUrl());
    }

    /**
     * Whether a confirmed receive of exactly the quoted amount reached the address inside the quote's
     * window: first among sends not yet received, then in the account history (wallets that receive
     * automatically). Null when the node could not be asked.
     *
     * @param  array{units: int, created: int, expires: int}  $quote
     */
    public static function received(string $node, string $address, array $quote): ?bool
    {
        $raw = self::raw($quote['units']);
        $from = $quote['created'] - self::EARLY_SECONDS;
        $until = $quote['expires'] + self::GRACE_SECONDS;
        $inWindow = fn ($timestamp): bool => (int) $timestamp >= $from && (int) $timestamp <= $until;

        try {
            $receivable = self::rpc($node, [
                'action' => 'receivable',
                'account' => $address,
                'count' => '100',
                'threshold' => $raw,
                'source' => 'true',
            ]);

            if (isset($receivable['error']) && $receivable['error'] !== 'Account not found') {
                return null;
            }

            $blocks = is_array($receivable['blocks'] ?? null) ? $receivable['blocks'] : [];
            $hashes = array_keys(array_filter($blocks, fn ($block): bool => is_array($block) && ($block['amount'] ?? null) === $raw));

            if ($hashes !== []) {
                $info = self::rpc($node, ['action' => 'blocks_info', 'hashes' => $hashes, 'json_block' => 'true']);

                foreach (($info['blocks'] ?? []) as $block) {
                    if (($block['confirmed'] ?? null) === 'true' && $inWindow($block['local_timestamp'] ?? 0)) {
                        return true;
                    }
                }
            }

            $history = self::rpc($node, ['action' => 'account_history', 'account' => $address, 'count' => '100']);

            if (isset($history['error'])) {
                return $history['error'] === 'Account not found' ? false : null;
            }

            foreach ((is_array($history['history'] ?? null) ? $history['history'] : []) as $entry) {
                if (($entry['type'] ?? null) === 'receive' && ($entry['amount'] ?? null) === $raw && $inWindow($entry['local_timestamp'] ?? 0)) {
                    return true;
                }
            }

            return false;
        } catch (Throwable) {
            return null;
        }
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
     * @return array{units: int, created: int, expires: int}|null
     */
    public static function parseQuote(?string $code): ?array
    {
        if ($code === null || ! preg_match('/^(\d{1,18}):(\d{1,12}):(\d{1,12})$/', $code, $parts)) {
            return null;
        }

        return ['units' => (int) $parts[1], 'created' => (int) $parts[2], 'expires' => (int) $parts[3]];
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
