<div class="flex flex-col items-center w-full min-h-screen p-4">
    <div class="flex flex-col md:flex-row w-full max-w-5xl gap-4">
        <div class="bg-white rounded-lg shadow-md p-6 w-full md:w-2/3">
            <h2 class="text-xl font-bold mb-2">{{ trans('filament-payments::messages.view.nano.title') }}</h2>
            <p class="text-sm text-gray-600 mb-4">{{ trans('filament-payments::messages.view.nano.instructions') }}</p>

            <div class="mb-4">
                <span class="text-sm text-gray-600">{{ trans('filament-payments::messages.view.nano.exact_amount') }}</span>
                <div class="text-2xl font-bold text-black">{{ $response->amount }} XNO</div>
            </div>

            <div class="mb-4">
                <span class="text-sm text-gray-600">{{ trans('filament-payments::messages.view.nano.address') }}</span>
                <div class="font-medium text-gray-800" style="word-break: break-all;">{{ $response->address }}</div>
            </div>

            <p class="text-sm text-gray-600 mb-4">{{ trans('filament-payments::messages.view.nano.expires', ['time' => $response->expires_at]) }}</p>

            <div class="flex flex-col md:flex-row gap-2">
                <a href="{{ $response->uri }}"
                    class="py-3 px-4 inline-flex justify-center items-center gap-x-2 text-sm font-medium rounded-lg border border-transparent bg-teal-600 text-white hover:bg-teal-700 focus:outline-none focus:bg-teal-700">
                    {{ trans('filament-payments::messages.view.nano.open_wallet') }}
                </a>
                <a href="{{ $response->check_url }}"
                    class="py-3 px-4 inline-flex justify-center items-center gap-x-2 text-sm font-medium rounded-lg border border-gray-200 text-gray-800">
                    {{ trans('filament-payments::messages.view.nano.check_payment') }}
                </a>
            </div>
        </div>
        <div class="bg-white rounded-lg shadow-md p-6 w-full md:w-1/3">
            <div class="flex flex-col items-center">
                <h2 class="text-xl font-bold mb-2">{{ $payment->model->name }}</h2>
                <h3 class="text-lg font-semibold mb-4">{{ $payment->detail }}</h3>
                <div class="w-full border-t border-gray-200 my-4"></div>
                <div class="flex justify-between w-full mb-2">
                    <span class="text-gray-600">{{ trans('filament-payments::messages.view.amount') }}</span>
                    <span class="text-gray-800">{{ Number::currency($payment->amount, $payment->method_currency) }}</span>
                </div>
                <div class="flex justify-between w-full mb-2">
                    <span class="text-gray-600">{{ trans('filament-payments::messages.view.payment_gateway_fee') }}</span>
                    <span class="text-gray-800">{{ Number::currency($payment->charge, $payment->method_currency) }}</span>
                </div>
                <div class="w-full border-t border-gray-200 my-4"></div>
                <div class="flex justify-between w-full">
                    <span class="text-lg font-bold">{{ trans('filament-payments::messages.view.total') }}</span>
                    <span class="text-2xl font-bold text-black">{{ Number::currency($payment->amount + $payment->charge, $payment->method_currency) }}</span>
                </div>
            </div>
        </div>
    </div>
</div>
