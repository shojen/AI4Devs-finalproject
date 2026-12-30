<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Customers Index Screen
    |--------------------------------------------------------------------------
    |
    | Copy for the Customers list screen (App\Livewire\Customers\Index, story
    | 0044). The file 0041 deliberately deferred to this story (D-14).
    |
    */

    'index' => [
        'summary' => ':count customer|:count customers',
        'empty' => 'No customers found.',
        'shipping_location' => 'Shipping location',
        'action_not_allowed' => 'Action not allowed',
    ],

    /*
    |--------------------------------------------------------------------------
    | Create / Edit Form
    |--------------------------------------------------------------------------
    |
    | Copy for the create/edit modal's shipping/billing address blocks and the
    | "same as shipping" copy affordance (D-1).
    |
    */

    'form' => [
        'tax_id' => 'Tax ID',
        'tax_id_hint' => 'Optional. Printed on the customer\'s invoices. Letters, digits and - . / only; spaces are removed.',
        'shipping_heading' => 'Shipping address',
        'billing_heading' => 'Billing address',
        'same_as_shipping' => 'Same as shipping',
        'address_line1' => 'Address line 1',
        'address_line2' => 'Address line 2',
        'city' => 'City',
        'postal_code' => 'Postal code',
        'province' => 'Province',
        'country' => 'Country',
        'country_hint' => 'Two-letter country code (ISO 3166-1 alpha-2), e.g. ES.',
        'country_placeholder' => 'example: ES',
    ],

    /*
    |--------------------------------------------------------------------------
    | Delete Confirmation
    |--------------------------------------------------------------------------
    */

    'delete' => [
        'confirm_title' => 'Delete customer',
        'confirm_body' => 'Are you sure you want to delete ":name"? This cannot be undone.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Detail Screen
    |--------------------------------------------------------------------------
    |
    | Copy for the customer detail screen (App\Livewire\Customers\Show, story
    | 0047): the identity header, the order-history section and the list's
    | "view detail" row action. Generic chrome (Order, Status, Total, Date,
    | Email, Phone) stays as bare __('…') literals matching users.blade.php;
    | only the copy specific to this screen lives here.
    |
    */

    'detail' => [
        'tax_id' => 'Tax ID',
        'tax_id_not_provided' => 'Not provided',
        'back_to_list' => 'Back to customers',
        'order_history_heading' => 'Order history',
        'no_orders' => 'This customer has no orders yet.',
        'view_detail' => 'View :name',
    ],

    /*
    |--------------------------------------------------------------------------
    | Validation Attribute Names
    |--------------------------------------------------------------------------
    |
    | Localised field names used in validation messages (story 0100a).
    |
    */

    'attributes' => [
        'name' => 'name',
        'email' => 'email',
        'phone' => 'phone',
        'shipping_address_line1' => 'shipping address (line 1)',
        'shipping_address_line2' => 'shipping address (line 2)',
        'shipping_city' => 'shipping city',
        'shipping_postal_code' => 'shipping postal code',
        'shipping_province' => 'shipping province',
        'shipping_country' => 'shipping country',
        'billing_address_line1' => 'billing address (line 1)',
        'billing_address_line2' => 'billing address (line 2)',
        'billing_city' => 'billing city',
        'billing_postal_code' => 'billing postal code',
        'billing_province' => 'billing province',
        'billing_country' => 'billing country',
        'tax_id' => 'tax ID',
    ],

    /*
    |--------------------------------------------------------------------------
    | Customer Report
    |--------------------------------------------------------------------------
    |
    | Copy for the customer report screen (App\Livewire\Customers\Report,
    | story 0112). Range errors otherwise reuse `dashboard.errors.*`.
    |
    */

    'report' => [
        'heading' => 'Report: :name',
        'back' => 'Back to the customer',
        'button' => 'Customer report',
        'button_for' => 'Report for :name',
        'subtitle' => 'From :from to :to',
        'filters_label' => 'Report filters',
        'updating' => 'Updating…',
        'granularity' => [
            'label' => 'Group by',
            'day' => 'Day',
            'month' => 'Month',
            'year' => 'Year',
        ],
        'presets' => [
            'label' => 'Quick ranges',
            'last_7_days' => 'Last 7 days',
            'last_30_days' => 'Last 30 days',
            'this_month' => 'This month',
            'this_year' => 'This year',
        ],
        'range' => [
            'from' => 'From',
            'to' => 'To',
            'apply' => 'Apply',
        ],
        'kpi' => [
            'orders' => 'Orders',
            'spent' => 'Total spent',
            'collected' => 'Collected: :amount',
            'average' => 'Average spend',
            'average_none' => 'No orders to average',
            'owes_now' => 'Owes now',
            'owed' => 'owed',
            'debt_in_range' => 'Debt in this period: :amount',
            'definitions' => [
                'orders' => 'Orders placed in the period, without cancelled ones.',
                'spent' => 'Total of those orders, net of refunds, paid or not.',
                'average' => 'Total spent divided by the number of orders.',
                'owes_now' => 'What the customer still has to pay on every order, whatever the selected period.',
            ],
        ],
        'chart' => [
            'title' => 'Spent, collected and debt',
            'loading' => 'Loading chart',
            'empty' => 'No orders in this period',
            'data_toggle' => 'Show chart data',
            'table_caption' => 'Spent, collected and debt per period',
            'period' => 'Period',
            'series' => [
                'spent' => 'Spent',
                'collected' => 'Collected',
                'debt' => 'Debt',
            ],
        ],
        'table' => [
            'title' => 'Orders in this period',
            'order' => 'Order',
            'date' => 'Date',
            'status' => 'Status',
            'payment' => 'Payment',
            'total' => 'Total',
            'billable' => 'Net of refunds',
            'debt' => 'Debt',
            'empty' => 'There are no orders in this period.',
            'truncated' => 'Showing the :shown newest of :total orders. The figures above count them all.',
        ],
        'no_orders' => 'This customer has no orders yet.',
        'summary_sentence' => 'From :from to :to: :orders orders, :spent spent, :average on average. The customer owes :owed now.',
        'errors' => [
            'range_both_bounds' => 'Provide both the start and the end date, or neither.',
        ],
    ],

];
