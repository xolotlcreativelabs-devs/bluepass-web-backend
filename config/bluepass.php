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

    // Procesamiento automatico de correos.
    'purchase_email_automation_enabled' => env(
        'BLUEPASS_PURCHASE_EMAIL_AUTOMATION_ENABLED',
        false
    ),

    // Destinatario autorizado durante las pruebas.
    'purchase_email_automation_recipient' => env(
        'BLUEPASS_PURCHASE_EMAIL_AUTOMATION_RECIPIENT'
    ),

    // Fecha de inicio autorizada para procesar correos.
    'purchase_email_automation_start_at' => env(
        'BLUEPASS_PURCHASE_EMAIL_AUTOMATION_START_AT'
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

    // Consultas administrativas de devoluciones simuladas.
    'admin_refund_read_enabled' => env(
        'BLUEPASS_ADMIN_REFUND_READ_ENABLED',
        false
    ),

    // Decisiones administrativas exclusivamente simuladas.
    'admin_refund_simulation_enabled' => env(
        'BLUEPASS_ADMIN_REFUND_SIMULATION_ENABLED',
        false
    ),

    // Proyecto autorizado para la integracion de devoluciones.
    'admin_refund_demo_project' => env(
        'BLUEPASS_ADMIN_REFUND_DEMO_PROJECT'
    ),

];