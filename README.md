![Screenshot](https://raw.githubusercontent.com/tomatophp/filament-payments/master/arts/3x1io-tomato-payments.jpg)

# Filament Payment Manager

[![Latest Stable Version](https://poser.pugx.org/tomatophp/filament-payments/version.svg)](https://packagist.org/packages/tomatophp/filament-payments)
[![License](https://poser.pugx.org/tomatophp/filament-payments/license.svg)](https://packagist.org/packages/tomatophp/filament-payments)
[![Downloads](https://poser.pugx.org/tomatophp/filament-payments/d/total.svg)](https://packagist.org/packages/tomatophp/filament-payments)

Manage your payments inside FilamentPHP app with multi payment gateway integration

## Screenshots

![Payments](https://raw.githubusercontent.com/tomatophp/filament-payments/master/arts/payments-light.png)
![Payments Dark](https://raw.githubusercontent.com/tomatophp/filament-payments/master/arts/payments-dark.png)
![View Payment](https://raw.githubusercontent.com/tomatophp/filament-payments/master/arts/view-payment-light.png)
![View Payment Dark](https://raw.githubusercontent.com/tomatophp/filament-payments/master/arts/view-payment-dark.png)
![Payment Gateways](https://raw.githubusercontent.com/tomatophp/filament-payments/master/arts/gateways-light.png)
![Payment Gateways Dark](https://raw.githubusercontent.com/tomatophp/filament-payments/master/arts/gateways-dark.png)
![Edit Gateway](https://raw.githubusercontent.com/tomatophp/filament-payments/master/arts/edit-gateway-light.png)
![Edit Gateway Dark](https://raw.githubusercontent.com/tomatophp/filament-payments/master/arts/edit-gateway-dark.png)
![Payment Page](https://raw.githubusercontent.com/tomatophp/filament-payments/master/arts/payment-page-light.png)
![Payment Page Dark](https://raw.githubusercontent.com/tomatophp/filament-payments/master/arts/payment-page-dark.png)

## Features

- [x] Payments List
- [x] Payment View
- [x] Payment Filter And Groups by Status
- [x] Payment Gates
- [x] Payment Gate Options
- [x] Payment Action
- [x] Payment Facade Method
- [x] Payment Page
- [x] Payment Drivers
- [x] StripeV3 Integration
- [x] Plisio Integration
- [x] Paypal Integration
- [x] Paymob Integration
- [x] Tap Integration
- [x] Myfatoorah Integration
- [x] Creptomus Integration
- [x] Nano (XNO) Integration
- [ ] Paddle Integration
- [ ] Lemon Squeezy Integration
- [ ] Binance Integration
- [ ] PayTabs Integration
- [ ] Moyaser Integration
- [ ] Payfort Integration
- [ ] Fawery Integration

## Compatibility

| Package version | Filament | Laravel | PHP  |
|-----------------|----------|---------|------|
| 5.x             | 5.x      | 12 / 13 | 8.2+ |
| 1.x (`v3` branch) | 3.x    | 10 / 11 | 8.1+ |

## Installation

```bash
composer require tomatophp/filament-payments
```

we need the Media Library plugin to be installed and migrated you can use this command to publish the migration

```bash
php artisan vendor:publish --provider="Spatie\MediaLibrary\MediaLibraryServiceProvider" --tag="medialibrary-migrations"
```

after install your package please run this command

```bash
php artisan filament-payments:install
```

finally register the plugin on `/app/Providers/Filament/AdminPanelProvider.php`

```php
->plugin(\TomatoPHP\FilamentPayments\FilamentPaymentsPlugin::make())
```

## Using

you can use payment with the very easy way just use Facade `FilamentPayments` like this

```php
use TomatoPHP\FilamentPayments\Facades\FilamentPayments;
use TomatoPHP\FilamentPayments\Services\Contracts\PaymentBillingInfo;
use TomatoPHP\FilamentPayments\Services\Contracts\PaymentCustomer;
use TomatoPHP\FilamentPayments\Services\Contracts\PaymentRequest;
use TomatoPHP\FilamentPayments\Services\Contracts\PaymentShippingInfo;
use TomatoPHP\FilamentSubscriptions\Facades\FilamentSubscriptions;

return redirect()->to(
        FilamentPayments::pay(
            data: PaymentRequest::make(Plan::class)
                ->model_id($data['new']->id)
                ->currency('USD')
                ->amount($data['new']->price)
                ->details('Subscription Payment')
                ->success_url(url('/success'))
                ->cancel_url(url('/cancel'))
                ->customer(
                    PaymentCustomer::make('John Doe')
                        ->email('john@gmail.com')
                        ->mobile('+201207860084')
                )
                ->billing_info(
                    PaymentBillingInfo::make('123 Main St')
                        ->area('Downtown')
                        ->city('Cairo')
                        ->state('Cairo')
                        ->postcode('12345')
                        ->country('EG')
                )
                ->shipping_info(
                    PaymentShippingInfo::make('123 Main St')
                        ->area('Downtown')
                        ->city('Cairo')
                        ->state('Cairo')
                        ->postcode('12345')
                        ->country('EG'
                        )
                )),
    );
```

if you want to return it as json you can just make `json: true`, this method return a URL for you with the payment, you can share this signed link with the customer to make the payment done (see [Payment Links](#payment-links)).

## Use Payment Action

you can use a Table Action to make it easy to link Payment with your table like this

```php
use TomatoPHP\FilamentPayments\Filament\Actions\PaymentAction;

public function table(Table $table): $table
{
    return $table
        ->actions([
             PaymentAction::make('payment')
                ->request(function ($record){
                    return PaymentRequest::make(Order::class)
                        ->model_id($record->id)
                        ->currency('USD')
                        ->amount($record->total)
                        ->details($record->ordersItems()->pluck('product_id')->implode(', '))
                        ->success_url(url('/success'))
                        ->cancel_url(url('/cancel'))
                        ->customer(
                            PaymentCustomer::make($record->name)
                                ->email($record->account->email)
                                ->mobile($record->phone)
                        )
                        ->billing_info(
                            PaymentBillingInfo::make($record->address)
                                ->area($record->area->name)
                                ->city($record->city->name)
                                ->state($record->city->name)
                                ->postcode('12345')
                                ->country($record->country->iso3)
                        )
                        ->shipping_info(
                            PaymentShippingInfo::make($record->address)
                                ->area($record->area->name)
                                ->city($record->city->name)
                                ->state($record->city->name)
                                ->postcode('12345')
                                ->country($record->country->iso3)
                        );
                })
                ->pay(),
        ]);
}
```

## Integrate With Filament Subscription

if you like to use this package with [Filament Subscription](https://www.github.com/tomatophp/filament-subscriptions) you can use this code

```php
use TomatoPHP\FilamentPayments\Facades\FilamentPayments;
use TomatoPHP\FilamentPayments\Services\Contracts\PaymentBillingInfo;
use TomatoPHP\FilamentPayments\Services\Contracts\PaymentCustomer;
use TomatoPHP\FilamentPayments\Services\Contracts\PaymentRequest;
use TomatoPHP\FilamentPayments\Services\Contracts\PaymentShippingInfo;
use TomatoPHP\FilamentSubscriptions\Facades\FilamentSubscriptions;

public function boot(): void
    {
        FilamentSubscriptions::afterSubscription(function ($data) {
            //Payment Here
            return redirect()->to(FilamentPayments::pay(
                data: PaymentRequest::make(Plan::class)
                    ->model_id($data['new']->id)
                    ->currency('USD')
                    ->amount($data['new']->price)
                    ->details('Subscription Payment')
                    ->success_url(url('/success'))
                    ->cancel_url(url('/cancel'))
                    ->customer(
                        PaymentCustomer::make('John Doe')
                            ->email('john@gmail.com')
                            ->mobile('+201207860084')
                    )
                    ->billing_info(
                        PaymentBillingInfo::make('123 Main St')
                            ->area('Downtown')
                            ->city('Cairo')
                            ->state('Cairo')
                            ->postcode('12345')
                            ->country('EG')
                    )
                    ->shipping_info(
                        PaymentShippingInfo::make('123 Main St')
                            ->area('Downtown')
                            ->city('Cairo')
                            ->state('Cairo')
                            ->postcode('12345')
                            ->country('EG')
                    )
            ));
        });
    }
```

it will redirect you to payment after the hook is called.

## Payment Page Guard

The payment page (`/pay/{trx}`) requires an authenticated user. Since v5 it uses `config('filament-payments.guard')`, which defaults to your app's default guard (before v5 it was hard-coded to `auth:accounts`). To use another guard, or to get the old behaviour back, publish the config and set:

```php
// config/filament-payments.php
'guard' => 'accounts',
```

## Payment Links

The payment page (`/pay/{trx}`) and the gateway cancel return (`GET /pay/{trx}/cancel`) are protected by Laravel signed URLs, and only the payment owner can open or cancel a payment. Route names are unchanged, but **links must now come from the package**: `FilamentPayments::pay()`, the `PaymentAction` and the `pay/initiate` API already return signed links; if you build one yourself use the payment model:

```php
$payment->payUrl();       // signed link to the payment page
$payment->cancelUrl();    // signed link a gateway can redirect the customer back to
```

A plain `route('payment.index', $trx)` (or a hand-written `/pay/{trx}` link) is rejected with a 403. Breaking changes:

- Payment page links expire (default 24 hours) and cancel return links expire (default 3 days). Change it, or pass `null` to never expire, in the published config:

```php
// config/filament-payments.php
'links' => [
    'pay_expires' => 60 * 24,      // minutes
    'cancel_expires' => 60 * 24 * 3,
],
```

- Cancelling from the payment page is now a CSRF protected `POST /pay/{trx}/cancel` (route `payment.cancel.submit`). The signed `GET` cancel route is only meant for gateway redirects; custom drivers must use `$payment->cancelUrl()` for their cancel/return URL (extra query parameters go in `cancelUrl(['session' => $payment->trx])` so they are part of the signature).
- The signed-in user must own the payment: the payment `model` is the user, the user can access the payment `model` as a team/tenant (`canAccessTenant()` / `belongsToTeam()`), or the payment `customer.email` matches the user's email. Anyone else gets a 403. If your payment links are meant to be paid by a different account, set `'enforce_owner' => false` in the config (the signed link is then the only check).

## Gateway Secrets

Gateway parameters are stored encrypted with your `APP_KEY`, and secret parameters are never sent to the browser: in the gateway edit modal they are empty password inputs, and leaving one blank keeps the current value. Each driver declares its secret keys; a custom driver opts in like this:

```php
public static function secretKeys(): array
{
    return ['secret_key'];
}
```

If you rotate `APP_KEY`, re-enter your gateway keys.

## Nano (XNO)

The Nano gateway takes payments straight to your own `nano_` address, with no provider account, API key or webhook. It is seeded switched off: set `address` in the gateway settings, then enable it. `node_url` defaults to a public node (`https://rainstorm.city/api`) and can point at your own; `ttl_minutes` is how long a quote stays valid (default 60).

On the payment page the customer sees the exact XNO amount (the price at the CoinGecko rate, rounded up to 0.0001 XNO, plus a small per-payment tag so every open payment has its own amount), your address and a `nano:` link for their wallet. "I have paid, check now" calls the gateway callback, which looks on the node for a confirmed send of exactly that amount to the address the quote showed. The send's own time must fall between 60 seconds before the quote was made (clock skew) and 10 minutes after it expired (a grace period), so a send made just after expiry still completes the payment. Found: the payment completes, and the hash of that send is stored as the payment's `method_code`, so one send never settles two payments. Not yet: the customer goes back to the payment page, and choosing Nano again shows the same quote until it expires, or a new one once it has expired or the address was changed; the previous quote is kept and still checked.

Nothing is cancelled on a timer: an unpaid payment is cancelled only when someone runs the check after the grace period and the node answers that no matching send exists. A node that does not answer, or answers with an error, leaves the payment pending.

## Publish Assets

you can publish config file by use this command

```bash
php artisan vendor:publish --tag="filament-payments-config"
```

you can publish views file by use this command

```bash
php artisan vendor:publish --tag="filament-payments-views"
```

you can publish languages file by use this command

```bash
php artisan vendor:publish --tag="filament-payments-lang"
```

you can publish migrations file by use this command

```bash
php artisan vendor:publish --tag="filament-payments-migrations"
```


## Other Filament Packages

Checkout our [Awesome TomatoPHP](https://github.com/tomatophp/awesome)
