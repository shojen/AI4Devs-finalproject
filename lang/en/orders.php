<?php

// Story 0045 -- two key groups (statuses, payment_statuses), one leaf per case
// of App\Enums\OrderStatus and App\Enums\PaymentStatus, keyed by the enum's own
// backing value. No screen copy, no button labels -- those belong to story
// 0055, which extends this file rather than creating it. Neither enum declares
// label() yet (naming.md's "add label() when a second consumer appears" rule;
// story 0055 is that first consumer) -- this file ships now because this story
// is what fixes the two enums' backing values, and a translation file is only
// ever correct relative to the value set it covers.
//
// A third group, `errors`, was added at Phase 4 re-audit (finding N-1): every
// ValidationException::withMessages() call site in app/Actions/ routes its
// message through a translation key, and CreateOrder's column-ceiling guard
// (assertWithinColumnCeiling()) is no exception -- a hardcoded English literal
// there would have been the actual violation of this project's naming.md
// convention. This is the one deliberate exception to "no validation-message
// overrides" above; it exists because the story's own action needs it, not
// because a screen does.

return [

    'statuses' => [
        'pending' => 'Pending',
        'processing' => 'Processing',
        'shipped' => 'Shipped',
        'delivered' => 'Delivered',
        'cancelled' => 'Cancelled',
    ],

    'payment_statuses' => [
        'pending_payment' => 'Pending payment',
        'paid' => 'Paid',
        'refunded' => 'Refunded',
        'partially_refunded' => 'Partially refunded',
        'partially_paid' => 'Partially paid',
    ],

    // Phase 4 re-audit finding N-1: CreateOrder's column-ceiling guard
    // (assertWithinColumnCeiling()) must route through a translation key
    // like every other ValidationException::withMessages() call site in
    // app/Actions/, rather than a hardcoded English literal.
    // Story 0048: order_not_editable is OrderNotEditableException's constant
    // message (D-5) -- never interpolated with the order's id, number or
    // status. last_line_item_cannot_be_removed is D-1's ValidationException
    // message for RemoveOrderItem's own guard. too_many_line_items is Phase 4
    // security audit finding F-2's AddOrderItem ceiling guard message,
    // added against App\Concerns\OrderValidationRules::MAX_ITEMS.
    'errors' => [
        'total_exceeds_maximum' => 'One or more line items would produce a total that exceeds the maximum representable value.',
        'order_not_editable' => 'This order can no longer be edited.',
        'last_line_item_cannot_be_removed' => 'An order must keep at least one line item. Cancel the order instead of removing its last item.',
        'refunded_line_item_cannot_be_removed' => 'The line item cannot be removed because some of its units have already been refunded.',
        'quantity_below_refunded' => 'The quantity cannot be lower than the :refunded units already refunded.',
        'too_many_line_items' => 'An order cannot hold more than :max line items.',
    ],

    // Story 0049 -- App\Actions\Orders\TransitionOrderStatus's three refusals. No screen copy here
    // (story 0055 extends this group with button/dialog text, and does not rename these keys).
    'transitions' => [
        'payment_state_blocked' => 'This order\'s payment state does not allow that status.',
        'requires_confirmation' => 'Moving this order backward requires explicit confirmation.',
        'same_status' => 'This order already has that status.',
        'cancellation_unsupported' => 'Cancelling or reopening an order is not available here.',
        'confirm_backward_heading' => 'Move this order backward?',
        'confirm_backward_body' => 'This moves the order to an earlier status than its current one. Confirm only if that is what you intend.',
        'confirm_backward_action' => 'Move it back',
        'stale_confirmation' => 'This order was changed by someone else while you were confirming. Review its status and try again.',
    ],

    // Story 0051 -- App\Actions\Orders\RecordRefund's three ValidationException
    // refusals, all raised on the `items` field (D-5: never an AuthorizationException,
    // since none of the three is about who is asking). No screen copy here -- story
    // 0055 extends this group with button/dialog text and does not rename these keys.
    'refunds' => [
        'invalid_payment_state' => 'This order cannot be refunded in its current payment state.',
        'item_not_owned' => 'One or more line items do not belong to this order.',
        'exceeds_outstanding_units' => 'One or more line items would be refunded more units than remain outstanding.',
        'exceeds_collected' => 'Refunds are limited to the value of the goods collected so far (maximum :max).',
        'stock_return_not_in_refund' => 'Those units are not part of this refund.',
        'stock_return_exceeds_refunded' => 'You cannot return more units to stock than this refund covers.',
        'stock_return_not_out_of_stock' => 'Those units are not out of stock, so they cannot be returned to it.',
        'action' => 'Record refund',
        'modal_title' => 'Record a refund',
        'units_to_refund' => 'Units to refund',
        'outstanding' => ':count unit outstanding|:count units outstanding',
        'dismiss' => 'Cancel',
        'confirm' => 'Refund',
        'nothing_selected' => 'Enter at least one unit to refund.',
        'stock_return_label' => 'Return to stock',
        'stock_none' => 'None',
        'stock_all' => 'All refunded units',
        'stock_partial' => 'Some units',
        'stock_partial_hint' => 'Up to the units you refund on this line',
        'stock_units_label' => 'Units to return to stock',
        'stock_partial_empty' => 'Choose at least one unit to return, or pick None.',
        'stock_mode_invalid' => 'That choice is not valid.',
        'changed_meanwhile' => 'This order changed meanwhile. Review it and try again.',
        'stock_untracked' => 'This line has no stock to return, so no units will be returned for it.',
        'selected_total' => 'Refund total',
        'max_refundable' => 'Maximum refundable',
        'reduce_units' => 'Reduce the units: the refund cannot exceed :max.',
    ],

    'edit' => [
        'below_collected' => 'This change would leave the order below the :collected already collected. Record a refund first.',
    ],

    // Story 0050 -- App\Actions\Orders\CancelOrder's two refusals. No screen copy here (story 0055
    // extends this group with button/dialog text and does not rename these keys).
    'cancellation' => [
        'blocked' => 'This order can no longer be cancelled.',
        'already_cancelled' => 'This order is already cancelled.',
        'collected_invoices' => 'This order has collected invoices. Record a refund of the collected amount, or undo the collection if it was recorded by mistake.',
    ],

    // Story 0109c -- the out-of-date callout, the Regenerate button and its confirmation dialog on the order detail.
    'invoicing' => [
        'out_of_date' => 'The order changed after it was invoiced. Regenerate the invoices to continue.',
        'ask_regenerate' => 'Ask someone who can issue invoices to regenerate them.',
        'regenerate' => 'Regenerate invoices',
        'needs_create' => 'You need permission to issue invoices',
        'needs_collect' => 'This order has collected money: you also need permission to record collections',
        'regenerate_title' => 'Regenerate the invoices of order :number?',
        'regenerate_voids' => ':count invoice(s) totalling :voided are voided with corrective invoices.',
        'regenerate_collected' => 'A new invoice of :amount, already collected (carried over).',
        'regenerate_uncollected' => 'A new invoice of :amount, not collected.',
        'regenerate_warning' => 'New numbers are used; the previous documents stay on record.',
        'regenerated' => 'Invoices regenerated.',
    ],

    // Story 0109a -- the invoice send button and confirmation dialog on the orders list.
    'invoice_send' => [
        'issue_and_send' => 'Issue and send',
        'send' => 'Send invoice',
        'resend' => 'Resend (copy)',
        'needs_create' => 'You also need permission to issue invoices',
        'dialog_title' => 'Send the invoice of order :number?',
        'dialog_original' => 'The customer receives the invoice at :email.',
        'dialog_copy' => 'The customer receives a copy at :email.',
        'dialog_issue' => 'An invoice for :amount is issued (it takes the next number) and sent to :email.',
        'dialog_count' => ':count invoices in one e-mail',
        'queued' => 'Invoice :numbers queued for sending to :email.',
        'issued_not_queued' => 'The invoice was issued but could not be queued. Send it from the order.',
        'dialog_dismiss' => 'Cancel',
    ],

    // Story 0084 -- App\Actions\Orders\MarkOrderAsPaid's two state refusals.
    'payment' => [
        'already_paid' => 'This order has already been paid.',
        'cancelled_blocked' => 'A cancelled order cannot be marked as paid.',
        // Story 0106a -- the shortcut's extra refusals and the reworked dialogs.
        'out_of_date' => 'This order was edited after its invoices were issued; regenerate them before marking it as paid.',
        'refunded_blocked' => 'This order has refunds; collect its invoices one by one from the invoices screen if anything is still owed.',
        'settled' => 'Order :number: every invoice is collected. Payment status: :status.',
        // Story 0085 -- the "Mark as paid" control on the orders list and the order detail.
        'action' => 'Mark as paid',
        'dialog_heading' => 'Mark this order as paid?',
        'dialog_body_collect' => 'This marks every uncollected invoice of order :number as collected by bank transfer. It cannot be undone from here.',
        'dialog_amount_due' => 'Amount due',
        'dialog_issue_notice' => 'An invoice for the amount not yet invoiced will be issued first.',
        'dialog_confirm' => 'Mark as paid',
        'dialog_dismiss' => 'Cancel',
        'marked' => 'Order :number marked as paid.',
        'info' => 'Paid on :date (:type)',
        'info_by' => 'Paid on :date (:type), recorded by :user',
        'info_partial' => 'Last collection on :date (:type)',
        'info_partial_by' => 'Last collection on :date (:type), recorded by :user',
        'not_found' => 'This order no longer exists.',
        'types' => [
            'transfer' => 'Bank transfer',
            'card' => 'Card',
            'paypal' => 'PayPal',
        ],
    ],

    // Story 0054 -- tokens written to `orders.flag_reason` by
    // App\Actions\Orders\ResolveVirtualOrderSalesRegion, keyed by its REASON_* constants.
    'flag_reasons' => [
        'billing_ip_country_mismatch' => 'The billing country does not match the country derived from the purchaser\'s IP address.',
        'ip_country_missing' => 'No IP-derived country was captured for this order, so the billing address could not be validated.',
        'tax_total_below_collected' => 'Resolving the tax region would have left the order total below the amount already collected, so the totals were left unchanged.',
        'mixed_basket' => 'This order mixes physical and virtual products, so its tax region cannot be resolved automatically.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Screen copy (story 0055)
    |--------------------------------------------------------------------------
    |
    | The orders list and detail screens. Appended to the groups the backend stories
    | 0045/0049/0050/0051/0054 shipped, which are consumed unchanged.
    |
    */

    'index' => [
        'summary' => ':count order|:count orders',
        'empty' => 'No orders have been recorded yet.',
        // "Needs attention", never "error"/"invalid": on a freshly seeded catalog every order
        // shipping outside Spain is flagged, and copy implying a fault would train administrators
        // to dismiss the one signal the tax chain has (D-15).
        'flagged' => 'Needs attention',
        'flagged_generic' => 'Needs attention: this order is flagged for manual review.',
        'view_order' => 'View order :number',
        'columns' => [
            'order' => 'Order',
            'customer' => 'Customer',
            'status' => 'Status',
            'payment' => 'Payment',
            'total' => 'Total',
            'placed' => 'Placed',
            'actions' => 'Actions',
        ],
    ],

    'detail' => [
        'back_to_list' => 'Back to orders',
        'customer_heading' => 'Customer',
        'shipping_address' => 'Shipping address (as at order time)',
        'no_address' => 'No shipping address recorded.',
        'line_items_heading' => 'Line items',
        'lifecycle_heading' => 'Status & lifecycle',
        'totals_heading' => 'Totals',
        'tax_heading' => 'Tax',
        'action_not_allowed' => 'You are not allowed to do this, or the order is not in a state that allows it.',
        'flag_callout_heading' => 'Needs attention',
        'placed_at' => 'Placed :date',
        'subtotal' => 'Subtotal',
        'tax_amount' => 'Tax',
        'shipping_amount' => 'Shipping',
        'total' => 'Total',
        'refunded_amount' => 'Refunded',
        'tax_region' => 'Sales region',
        'tax_rate' => 'Rate',
        'tax_provisional' => 'Provisional: this order is flagged for review, so this basis has not been confirmed.',
        // Distinct from a real 0.000% rate (D-16).
        'tax_unresolved' => 'Not yet resolved',
    ],

    // Story 0094 -- the stock dialog on a line's quantity change.
    'stock' => [
        'dialog_heading' => 'Update stock?',
        'dialog_body' => 'Changing this quantity can also change the stock of the product.',
        'deduct' => '{1} Deduct :count unit from stock|[2,*] Deduct :count units from stock',
        'return' => '{1} Return :count unit to stock|[2,*] Return :count units to stock',
        'save_without_stock' => 'Save without changing stock',
        'keep_editing' => 'Keep editing',
        'current' => 'Current stock',
        'resulting' => 'Stock after this change',
        'negative_warning' => 'This leaves :name at :stock units.',
        'nothing_to_return' => 'No units of this line are currently out of stock',
        'changed_meanwhile' => 'This line changed while the dialog was open. Review the line and try again.',
        'remove_heading' => 'Remove this line?',
        'remove_body' => 'Removing this line can also return its units to the stock of the product.',
        'remove_without_stock' => 'Remove without changing stock',
        'cancel_and_return' => '{1} Cancel and return :count unit to stock|[2,*] Cancel and return :count units to stock',
        'cancel_without_stock' => 'Cancel without changing stock',
        'keep_order' => 'Keep order',
        'cancel_nothing_to_return' => 'No units of this order are currently out of stock',
        'cancel_changed_meanwhile' => 'This order changed meanwhile. Review it and try again.',
    ],

    'line_items' => [
        'product' => 'Product',
        'sku' => 'SKU',
        'quantity' => 'Quantity',
        'unit_price' => 'Unit price',
        'line_total' => 'Line total',
        'refunded' => 'Refunded',
        'variant' => 'Variant',
        'add' => 'Add line item',
        'remove' => 'Remove',
        'save_quantity' => 'Save quantity',
        'select_product' => 'Select a product',
        'select_variant' => 'Select a variant',
        'catalog_empty' => 'There are no products available to add.',
        'catalog_truncated' => 'Showing the first :max products only.',
        'remove_refunded_hint' => 'A line with refunded units cannot be removed.',
        'product_unavailable' => 'That product is not available to add.',
        'variant_required' => 'Choose a variant for this product.',
    ],

    'lifecycle' => [
        'status' => 'Status',
        'apply' => 'Apply',
        'cancel' => 'Cancel order',
        'cancel_dialog_heading' => 'Cancel this order?',
        'cancel_dialog_body' => 'Cancelling is final: an order cannot be reopened once it is cancelled. Its payment state is not changed and nothing is refunded automatically.',
        'dialog_dismiss' => 'Keep as it is',
    ],

    // Story 0109b: the debt line next to the payment badge of the order detail.
    'debt' => 'Debt',
];
