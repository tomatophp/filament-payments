<?php

namespace TomatoPHP\FilamentPayments\Livewire;

use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Radio;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\InteractsWithFormActions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Log;
use Livewire\Component;
use Throwable;
use TomatoPHP\FilamentPayments\Models\Payment;
use TomatoPHP\FilamentPayments\Models\PaymentGateway;
use TomatoPHP\FilamentPayments\Services\Drivers\Driver;

class PaymentProcess extends Component implements HasActions, HasForms
{
    use InteractsWithActions;
    use InteractsWithFormActions;
    use InteractsWithForms;

    public $payment;

    public $gateways;

    public $userIp;

    public $selectedGateway;

    public $viewToRender;

    public $data;

    public $response;

    public function mount($trx)
    {
        $this->payment = Payment::where('trx', $trx)->where('status', 0)->firstOrFail();

        abort_unless($this->payment->allowsAccessBy(request()->user(config('filament-payments.guard'))), 403);

        $this->userIp = request()->ip();

        $gateways = PaymentGateway::where('status', 1)->orderBy('sort_order', 'asc')->get();

        $this->gateways = $gateways->filter(function ($gateway) {
            $supportedCurrencies = collect($gateway->supported_currencies);

            return $supportedCurrencies->contains('currency', $this->payment->method_currency);
        });

        $this->form->fill([
            'gateway' => $this->gateways->first()?->id,
        ]);

        $this->calculateFee();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(trans('filament-payments::messages.view.choose_payment_method'))
                ->schema([
                    Radio::make('gateway')
                        ->default($this->gateways->first()?->id)
                        ->live()
                        ->hiddenLabel()
                        ->afterStateUpdated(function () {
                            $this->calculateFee();
                        })
                        ->descriptions($this->gateways->pluck('description', 'id')->toArray())
                        ->options($this->gateways->pluck('name', 'id')->toArray())
                        ->view('filament-payments::forms.radio', ['gateways' => $this->gateways])
                        ->required(),
                ]),
        ])->statePath('data');
    }

    public function paymentAction(): Action
    {
        return Action::make('paymentAction')
            ->icon('heroicon-o-credit-card')
            ->label(trans('filament-payments::messages.view.choose_payment_method'))
            ->action(function () {
                $this->process();
            });
    }

    public function calculateFee()
    {
        if (! $this->data['gateway']) {
            return;
        }

        $this->selectedGateway = $this->data['gateway'];

        $selectedGateway = PaymentGateway::where('status', 1)->find($this->selectedGateway);

        if ($selectedGateway) {
            $supportedCurrencies = $selectedGateway->supported_currencies;
            $currencyCode = $this->payment->method_currency;
            $currencyData = collect($supportedCurrencies)->firstWhere('currency', $currencyCode);

            if ($currencyData) {
                $feeAmount = $this->calculateFeeAmount($currencyData);

                $this->payment->charge = $feeAmount;
                $this->payment->final_amount = round($this->payment->amount + $feeAmount, 2);
            }
        }
    }

    /**
     * Gateway fee (fixed + percentage of the amount), rounded to 2 decimals.
     *
     * @param  array{fixed_charge: float|int|string, percent_charge: float|int|string}  $currencyData
     */
    protected function calculateFeeAmount(array $currencyData): float
    {
        $fixedFee = (float) $currencyData['fixed_charge'];
        $percentageFee = (float) $currencyData['percent_charge'];

        return round($fixedFee + ($this->payment->amount * $percentageFee / 100), 2);
    }

    public function process()
    {
        $this->payment->refresh();

        abort_unless($this->payment->status == 0 && $this->payment->allowsAccessBy(request()->user(config('filament-payments.guard'))), 403);

        $this->validate([
            'selectedGateway' => 'required',
        ]);

        $gateway = PaymentGateway::where('id', $this->selectedGateway)->where('status', 1)->firstOrFail();

        $supportedCurrencies = $gateway->supported_currencies;
        $currencyCode = $this->payment->method_currency;
        $currencyData = collect($supportedCurrencies)->firstWhere('currency', $currencyCode);

        if (! $currencyData) {
            Notification::make()
                ->title(trans('filament-payments::messages.view.currency_not_supported'))
                ->danger()
                ->send();

            return;
        }

        $feeAmount = $this->calculateFeeAmount($currencyData);

        $this->payment->update([
            'method_id' => $this->selectedGateway,
            'method_name' => $gateway->name,
            'charge' => $feeAmount,
            'rate' => $currencyData['rate'],
            'final_amount' => round($this->payment->amount + $feeAmount, 2),
        ]);

        $driver = Driver::resolve((string) $gateway->alias);

        if ($driver === null) {
            Notification::make()
                ->title(trans('filament-payments::messages.view.driver_not_exists'))
                ->danger()
                ->send();

            return;
        }

        try {
            $data = $driver::process($this->payment);
            $this->response = json_decode($data, false, 512, JSON_THROW_ON_ERROR);

            if (isset($this->response->error)) {
                $title = trans('filament-payments::messages.view.gateway_error');
                Log::error($title, ['error' => $this->response->message]);

                Notification::make()
                    ->title($title)
                    ->danger()
                    ->send();

                return;
            }

            if (@$this->response->session) {
                $this->payment->method_code = $this->response->session;
                $this->payment->save();
            }

            if (isset($this->response->redirect)) {
                return redirect($this->response->redirect);
            } else {
                $this->viewToRender = $this->response->view;
            }
        } catch (Throwable $e) {
            Log::error($e->getMessage());

            Notification::make()
                ->title(trans('filament-payments::messages.view.gateway_error'))
                ->danger()
                ->send();
        }
    }

    public function render()
    {
        if ($this->viewToRender) {
            return view($this->viewToRender)
                ->with([
                    'payment' => $this->payment,
                    'data' => $this->data,
                    'response' => $this->response,
                ]);
        }

        return view('filament-payments::livewire.payment-process')
            ->extends('filament-payments::layouts.payment')
            ->section('content');
    }
}
