<?php

return [
    // Porcentaje de cargo por servicio.
    'service_fee_percent' => env(
        'BLUEPASS_SERVICE_FEE_PERCENT',
        '0'
    ),

    // Envio de correos de confirmacion.
    'purchase_emails_enabled' => env(
        'BLUEPASS_PURCHASE_EMAILS_ENABLED',
        false
    ),

    // Ventas presenciales.
    'presential_sales_enabled' => env(
        'BLUEPASS_PRESENTIAL_SALES_ENABLED',
        false
    ),

    // Compradores invitados y anonimos.
    'presential_guest_sales_enabled' => env(
        'BLUEPASS_PRESENTIAL_GUEST_SALES_ENABLED',
        false
    ),

    // Recuperacion de compras previamente pagadas.
    'presential_purchase_recovery_enabled' => env(
        'BLUEPASS_PRESENTIAL_PURCHASE_RECOVERY_ENABLED',
        false
    ),
];
