<?php

return [
    /*
     * Porcentaje de cargo por servicio de BluePass.
     * Se aplica al subtotal del pedido.
     */
    'service_fee_percent' => env(
        'BLUEPASS_SERVICE_FEE_PERCENT',
        '0'
    ),

    /*
     * Habilitar ventas presenciales con Firebase real.
     * El emulador permanece disponible para pruebas.
     */
    'presential_sales_enabled' => env(
        'BLUEPASS_PRESENTIAL_SALES_ENABLED',
        false
    ),
];