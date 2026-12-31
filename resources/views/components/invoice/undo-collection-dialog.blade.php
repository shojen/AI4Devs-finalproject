{{--
    Story 0109b FD-10 -- the "undo the collection" dialog shared by the order detail and Billing (0110a): a thin
    wrapper over <x-confirm-dialog>, so its hooks are the ones confirm-dialog generates
    (confirm-dialog-undo-collection, -confirm, -dismiss).

    CONSUMER CONTRACT. The host is a Livewire component that owns, with exactly these names: the bool
    `showUndoDialog` and the methods `undoCollection` and `cancelUndo`, plus the pending invoice id and its
    authorization. The host passes `:show` (its `showUndoDialog`) and `:invoice-number`.
--}}
@props(['show', 'invoiceNumber' => ''])

<x-confirm-dialog
    :show="$show"
    model="showUndoDialog"
    confirm-action="undoCollection"
    dismiss-action="cancelUndo"
    test-prefix="undo-collection"
    :heading="__('invoices.undo.title', ['number' => (string) $invoiceNumber])"
    :body="__('invoices.undo.warning')"
    :confirm-label="__('invoices.undo.confirm')"
    :dismiss-label="__('invoices.undo.dismiss')"
    variant="danger"
/>
