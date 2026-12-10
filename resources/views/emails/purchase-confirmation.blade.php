
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Confirmación de compra - BluePass</title>
</head>

<body style="margin:0;padding:30px 15px;background:#f1f5f9;font-family:Arial,sans-serif;color:#152238;">

    <div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;">

        <div style="background:#071a33;padding:32px 25px;text-align:center;">

            <h1 style="margin:0;color:#ffffff;font-size:32px;">
                Blue<span style="color:#00c8f8;">Pass</span>
            </h1>

            <p style="color:#d8e7f4;font-size:12px;letter-spacing:1px;">
                TU ENTRADA A GRANDES MOMENTOS
            </p>

        </div>

        <div style="padding:32px 25px;">

            <h2 style="color:#071a33;margin-top:0;">
                ¡Tu compra fue confirmada!
            </h2>

            <p>Hola, {{ $buyerName }}.</p>

            <p style="line-height:1.7;">
                Tu compra en BluePass se ha confirmado correctamente.
            </p>

            <div style="background:#f1f8fc;padding:20px;border-radius:8px;margin:24px 0;">

                <p>
                    <strong>Número de pedido:</strong>
                    {{ $orderId }}
                </p>

                <p>
                    <strong>Boletos adquiridos:</strong>
                    {{ $ticketCount }}
                </p>

            </div>

            @if ($hasTicketPdf ?? false)

                <h3 style="color:#087d9f;">
                    Tus boletos están adjuntos
                </h3>

                <p style="line-height:1.7;">
                    Descarga el archivo PDF adjunto a este correo.
                    Puedes imprimir tus boletos o presentar
                    sus códigos QR desde tu teléfono.
                </p>

                <p style="line-height:1.7;">
                    No compartas tus códigos QR.
                    Cada boleto permite un solo acceso.
                </p>

            @endif

            @if ($guestPurchase ?? false)

                <div style="background:#f1f8fc;padding:20px;border-left:4px solid #00c8f8;margin:24px 0;">

                    <strong>¿Todavía no tienes una cuenta?</strong>

                    <p style="line-height:1.7;">
                        Puedes crear una cuenta en BluePass
                        utilizando el mismo correo electrónico
                        que proporcionaste al realizar tu compra.
                    </p>

                    <p style="line-height:1.7;">
                        Después de verificar tu correo,
                        tus compras se asociarán automáticamente
                        a tu cuenta.
                    </p>

                    <p style="line-height:1.7;">
                        No necesitas registrarte para ingresar
                        al evento con un boleto válido.
                    </p>

                </div>

            @else

                <p style="line-height:1.7;">
                    Ingresa a tu cuenta de BluePass y visita
                    la sección <strong>Mis boletos</strong>
                    para consultar tus entradas.
                </p>

            @endif

            <p style="line-height:1.7;">
                Conserva este mensaje como referencia de tu compra.
            </p>

            <p style="margin-top:30px;">
                ¡Gracias por elegir BluePass!
            </p>

        </div>

        <div style="background:#071a33;color:#ffffff;padding:20px;text-align:center;font-size:12px;">

            BluePass - Tu entrada a grandes momentos.

        </div>

    </div>

</body>
</html>
