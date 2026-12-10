
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Confirmación de compra - BluePass</title>
</head>

<body style="margin:0;padding:0;background:#edf2f8;font-family:Arial,Helvetica,sans-serif;color:#172b4d;">

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#edf2f8;">
        <tr>
            <td align="center" style="padding:28px 12px;">

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:600px;background:#ffffff;border-radius:12px;overflow:hidden;">

                    <!-- Encabezado -->
                    <tr>
                        <td align="center" style="background:#052D80;padding:28px 20px;">

                            @if (isset($message) && is_file(public_path('images/logo.png')))
                                <img
                                    src="{{ $message->embed(public_path('images/logo.png')) }}"
                                    alt="BluePass"
                                    width="280"
                                    style="display:block;width:280px;max-width:100%;height:auto;margin:0 auto;"
                                >
                            @else
                                <div style="font-size:32px;font-weight:bold;color:#ffffff;">
                                    Blue<span style="color:#08BCEB;">Pass</span>
                                </div>
                            @endif

                            <p style="margin:16px 0 0;color:#ffffff;font-size:11px;font-weight:bold;letter-spacing:0.8px;">
                                "TU ENTRADA A GRANDES MOMENTOS"
                            </p>

                        </td>
                    </tr>

                    <tr>
                        <td style="height:4px;background:#08BCEB;"></td>
                    </tr>

                    <!-- Contenido -->
                    <tr>
                        <td style="padding:32px 28px;">

                            <h1 style="margin:0 0 24px;color:#052D80;font-size:26px;line-height:1.3;">
                                ¡Tu compra fue confirmada!
                            </h1>

                            <p style="font-size:15px;line-height:1.7;">
                                Hola, <strong>{{ $buyerName }}</strong>.
                            </p>

                            <p style="font-size:14px;line-height:1.7;">
                                Tu compra se ha confirmado correctamente.
                            </p>

                            <!-- Resumen de compra -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:24px 0;background:#edf3fb;border:1px solid #dbe5f2;border-radius:8px;">

                                <tr>
                                    <td colspan="2" style="padding:16px;color:#052D80;font-size:13px;font-weight:bold;border-bottom:1px solid #dbe5f2;">
                                        RESUMEN DE TU COMPRA
                                    </td>
                                </tr>

                                <tr>
                                    <td colspan="2" style="padding:18px 16px 8px;">

                                        <p style="margin:0 0 8px;color:#526580;font-size:12px;">
                                            Número de pedido
                                        </p>

                                        <p style="margin:0;font-size:12px;font-weight:bold;color:#052D80;word-break:break-all;overflow-wrap:anywhere;">
                                            {{ $orderId }}
                                        </p>

                                    </td>
                                </tr>

                                <tr>
                                    <td style="padding:16px;font-size:14px;color:#526580;">
                                        Boletos adquiridos
                                    </td>

                                    <td align="right" style="padding:16px;font-size:22px;font-weight:bold;color:#052D80;">
                                        {{ $ticketCount }}
                                    </td>
                                </tr>

                            </table>

                            <!-- Boletos adjuntos -->
                            @if ($hasTicketPdf ?? false)

                                <h2 style="margin:26px 0 12px;font-size:19px;color:#052D80;">
                                    Tus boletos están adjuntos
                                </h2>

                                <p style="font-size:14px;line-height:1.7;">
                                    Descarga el archivo PDF adjunto a este
                                    correo. Puedes imprimir tus boletos o
                                    presentar sus códigos QR directamente
                                    desde tu teléfono al ingresar al evento.
                                </p>

                                <p style="font-size:13px;line-height:1.7;color:#526580;">
                                    No compartas tus códigos QR. Cada boleto
                                    permite un solo acceso.
                                </p>

                            @endif

                            <!-- Instrucciones para invitados -->
                            @if ($guestPurchase ?? false)

                                <div style="margin:26px 0;padding:20px;background:#edf3fb;border-left:4px solid #08BCEB;border-radius:6px;">

                                    <h3 style="margin:0 0 12px;color:#052D80;font-size:16px;">
                                        ¿Todavía no tienes una cuenta?
                                    </h3>

                                    <p style="font-size:14px;line-height:1.7;">
                                        Puedes crear una cuenta utilizando
                                        el mismo correo electrónico que
                                        proporcionaste al realizar tu compra.
                                    </p>

                                    <p style="font-size:14px;line-height:1.7;">
                                        Después de verificar tu correo,
                                        tus compras se asociarán automáticamente
                                        a tu cuenta.
                                    </p>

                                    <p style="margin-bottom:0;font-size:13px;line-height:1.7;">
                                        No necesitas registrarte para ingresar
                                        al evento con un boleto válido.
                                    </p>

                                </div>

                            @else

                                <p style="font-size:14px;line-height:1.7;">
                                    Ingresa a tu cuenta y visita la sección
                                    <strong>Mis boletos</strong> para consultar
                                    tus entradas.
                                </p>

                            @endif

                            <p style="font-size:14px;line-height:1.7;">
                                Conserva este mensaje como referencia
                                de tu compra.
                            </p>

                            <p style="margin:28px 0 0;font-size:16px;font-weight:bold;color:#052D80;">
                                ¡Gracias por tu compra!
                            </p>

                        </td>
                    </tr>

                    <!-- Pie del correo -->
                    <tr>
                        <td align="center" style="background:#052D80;padding:22px 20px;color:#ffffff;font-size:11px;">
                            Correo generado automáticamente.
                        </td>
                    </tr>

                </table>

            </td>
        </tr>
    </table>

</body>
</html>
