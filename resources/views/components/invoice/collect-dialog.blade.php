{{--
    Story 0109b FD-10 -- the "mark invoice as collected" dialog shared by the order detail and Billing (0110a).

    CONSUMER CONTRACT. The host is a Livewire component that owns, with exactly these names: the bool
    `showCollectModal`, the strings `collectPaymentMethodId` and `collectType`, the nullable `collectError`, and
    the methods `collectInvoice` and `closeCollectModal`. The host also owns the pending invoice id, its
    authorization and the validation of the two selections. An anonymous component cannot read the host's
    property, so the host passes `:show` (its `showCollectModal`), `:invoice-number`, `:methods` (the rows of
    ListCollectionPaymentMethods: id, name), `:types` (OrderPaymentType::cases()) and `:error` (its `collectError`).

    Binding markup rule (as confirm-dialog): the data-test hooks sit on INNER content inside @if ($show),
    never on <flux:modal>, so a closed dialog leaves no hook in the DOM.
--}}
@props(['show', 'invoiceNumber' => '', 'methods' => [], 'types' => [], 'error' => null])

<flux:modal name="collect-invoice-modal" class="max-w-md md:min-w-md" wire:model="showCollectModal" @close="closeCollectModal">
    @if ($show)
        <div class="space-y-6" data-test="collect-invoice-modal">
            <flux:heading size="lg">{{ __('invoices.collect.title', ['number' => (string) $invoiceNumber]) }}</flux:heading>

            @if (filled($error))
                <flux:callout variant="danger" icon="exclamation-circle" data-test="collect-error">
                    <flux:callout.text>{{ $error }}</flux:callout.text>
                </flux:callout>
            @endif

            <div class="space-y-4">
                <flux:select wire:model.live="collectPaymentMethodId" :label="__('invoices.collect.method')" data-test="collect-method">
                    @foreach ($methods as $method)
                        <flux:select.option :value="$method['id']">{{ $method['name'] }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:error name="collectPaymentMethodId" />

                <flux:select wire:model="collectType" :label="__('invoices.collect.type')" data-test="collect-type">
                    @foreach ($types as $type)
                        <flux:select.option :value="$type->value">{{ $type->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:error name="collectType" />
            </div>

            <div class="flex gap-3 justify-end">
                <flux:button variant="outline" wire:click="closeCollectModal" data-test="collect-dismiss">
                    {{ __('invoices.collect.dismiss') }}
                </flux:button>
                <flux:button
                    variant="primary"
                    wire:click="collectInvoice"
                    wire:loading.attr="disabled"
                    wire:target="collectInvoice"
                    data-test="collect-submit"
                >
                    {{ __('invoices.collect.confirm') }}
                </flux:button>
            </div>
        </div>
    @endif
</flux:modal>
