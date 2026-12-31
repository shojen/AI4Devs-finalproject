<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Pantalla de listado de clientes
    |--------------------------------------------------------------------------
    |
    | Textos para la pantalla de listado de clientes (App\Livewire\Customers\Index,
    | historia 0044). El archivo que la historia 0041 dejó deliberadamente
    | pendiente para esta historia (D-14).
    |
    */

    'index' => [
        'summary' => ':count cliente|:count clientes',
        'empty' => 'No se han encontrado clientes.',
        'shipping_location' => 'Ubicación de envío',
        'action_not_allowed' => 'Acción no permitida',
    ],

    /*
    |--------------------------------------------------------------------------
    | Formulario de creación / edición
    |--------------------------------------------------------------------------
    |
    | Textos para los bloques de dirección de envío/facturación del modal de
    | creación/edición y la opción de copia "igual que el envío" (D-1).
    |
    */

    'form' => [
        'tax_id' => 'Identificador fiscal',
        'tax_id_hint' => 'Opcional. Se imprime en las facturas del cliente. Solo letras, dígitos y - . /; los espacios se eliminan.',
        'shipping_heading' => 'Dirección de envío',
        'billing_heading' => 'Dirección de facturación',
        'same_as_shipping' => 'Igual que el envío',
        'address_line1' => 'Dirección línea 1',
        'address_line2' => 'Dirección línea 2',
        'city' => 'Ciudad',
        'postal_code' => 'Código postal',
        'province' => 'Provincia',
        'country' => 'País',
        'country_hint' => 'Código de país de dos letras (ISO 3166-1 alfa-2), por ejemplo ES.',
        'country_placeholder' => 'ejemplo: ES',
    ],

    /*
    |--------------------------------------------------------------------------
    | Confirmación de borrado
    |--------------------------------------------------------------------------
    */

    'delete' => [
        'confirm_title' => 'Eliminar cliente',
        'confirm_body' => '¿Seguro que quieres eliminar a ":name"? Esta acción no se puede deshacer.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Pantalla de detalle
    |--------------------------------------------------------------------------
    |
    | Textos para la pantalla de detalle de cliente (App\Livewire\Customers\Show,
    | historia 0047): la cabecera de identidad, la sección de historial de
    | pedidos y la acción de fila "ver detalle" del listado.
    |
    */

    'detail' => [
        'tax_id' => 'Identificador fiscal',
        'tax_id_not_provided' => 'No indicado',
        'back_to_list' => 'Volver a clientes',
        'order_history_heading' => 'Historial de pedidos',
        'no_orders' => 'Este cliente todavía no tiene pedidos.',
        'view_detail' => 'Ver :name',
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
        'name' => 'nombre',
        'email' => 'correo electrónico',
        'phone' => 'teléfono',
        'shipping_address_line1' => 'dirección de envío (línea 1)',
        'shipping_address_line2' => 'dirección de envío (línea 2)',
        'shipping_city' => 'ciudad de envío',
        'shipping_postal_code' => 'código postal de envío',
        'shipping_province' => 'provincia de envío',
        'shipping_country' => 'país de envío',
        'billing_address_line1' => 'dirección de facturación (línea 1)',
        'billing_address_line2' => 'dirección de facturación (línea 2)',
        'billing_city' => 'ciudad de facturación',
        'billing_postal_code' => 'código postal de facturación',
        'billing_province' => 'provincia de facturación',
        'billing_country' => 'país de facturación',
        'tax_id' => 'NIF/CIF',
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
        'heading' => 'Informe: :name',
        'back' => 'Volver al cliente',
        'button' => 'Informe del cliente',
        'button_for' => 'Informe de :name',
        'subtitle' => 'Del :from al :to',
        'filters_label' => 'Filtros del informe',
        'updating' => 'Actualizando…',
        'granularity' => [
            'label' => 'Agrupar por',
            'day' => 'Día',
            'month' => 'Mes',
            'year' => 'Año',
        ],
        'presets' => [
            'label' => 'Rangos rápidos',
            'last_7_days' => 'Últimos 7 días',
            'last_30_days' => 'Últimos 30 días',
            'this_month' => 'Este mes',
            'this_year' => 'Este año',
        ],
        'range' => [
            'from' => 'Desde',
            'to' => 'Hasta',
            'apply' => 'Aplicar',
        ],
        'kpi' => [
            'orders' => 'Pedidos',
            'spent' => 'Gasto total',
            'collected' => 'Cobrado: :amount',
            'average' => 'Gasto medio',
            'average_none' => 'No hay pedidos con los que calcular la media',
            'owes_now' => 'Debe ahora',
            'owed' => 'pendiente',
            'debt_in_range' => 'Deuda de este periodo: :amount',
            'definitions' => [
                'orders' => 'Pedidos realizados en el periodo, sin contar los cancelados.',
                'spent' => 'Total de esos pedidos, descontando reembolsos, estén pagados o no.',
                'average' => 'Gasto total dividido entre el número de pedidos.',
                'owes_now' => 'Lo que el cliente tiene pendiente de pagar en todos sus pedidos, sea cual sea el periodo elegido.',
            ],
        ],
        'chart' => [
            'title' => 'Gasto, cobros y deuda',
            'loading' => 'Cargando el gráfico',
            'empty' => 'No hay pedidos en este periodo',
            'data_toggle' => 'Mostrar los datos del gráfico',
            'table_caption' => 'Gasto, cobros y deuda por periodo',
            'period' => 'Periodo',
            'series' => [
                'spent' => 'Gastado',
                'collected' => 'Cobrado',
                'debt' => 'Deuda',
            ],
        ],
        'table' => [
            'title' => 'Pedidos de este periodo',
            'order' => 'Pedido',
            'date' => 'Fecha',
            'status' => 'Estado',
            'payment' => 'Pago',
            'total' => 'Total',
            'billable' => 'Neto de reembolsos',
            'debt' => 'Deuda',
            'empty' => 'No hay pedidos en este periodo.',
            'truncated' => 'Se muestran los :shown pedidos más recientes de :total. Las cifras de arriba los cuentan todos.',
        ],
        'no_orders' => 'Este cliente todavía no tiene pedidos.',
        'summary_sentence' => 'Del :from al :to: :orders pedidos, :spent gastados, :average de media. El cliente debe :owed ahora.',
        'errors' => [
            'range_both_bounds' => 'Indica la fecha de inicio y la de fin, o ninguna.',
        ],
    ],

];
