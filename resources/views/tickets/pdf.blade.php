
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Boletos BluePass</title>

    <style>
        @page {
            size: A4;
            margin: 18mm;
        }

        body {
            margin: 0;
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
            color: #172b4d;
        }

        .ticket {
            border: 1px solid #cbd9eb;
        }

        .header {
            padding: 20px;
            background: #052D80;
            color: #ffffff;
            text-align: center;
            border-bottom: 4px solid #08BCEB;
        }

        .brand-logo {
            width: 270px;
            height: auto;
        }

        .brand {
            font-size: 32px;
            font-weight: bold;
            color: #ffffff;
        }

        .brand span {
            color: #08BCEB;
        }

        .slogan {
            margin-top: 10px;
            font-size: 9px;
            font-weight: bold;
            letter-spacing: 0.7px;
            color: #ffffff;
        }

        .body {
            padding: 20px 24px;
        }

        .eyebrow {
            color: #052D80;
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.7px;
        }

        .event-name {
            margin: 10px 0 18px;
            font-size: 24px;
            color: #052D80;
            line-height: 1.3;
            word-wrap: break-word;
        }

        .details {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            border-top: 1px solid #dbe5f2;
        }

        .details td {
            width: 50%;
            padding: 10px 8px 10px 0;
            vertical-align: top;
            border-bottom: 1px solid #e7edf5;
            word-wrap: break-word;
        }

        .label {
            font-size: 9px;
            color: #526580;
            text-transform: uppercase;
        }

        .value {
            margin-top: 5px;
            font-size: 11px;
            font-weight: bold;
            color: #172b4d;
        }

        /* BLUEPASS_PDF_SEAT_DETAILS */

        .seat-information {
            margin-top: 12px;
            padding: 12px;
            border: 1px solid #c8dff5;
            background: #f0f7ff;
            color: #052D80;
        }

        .seat-information-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }

        .seat-information-table td {
            padding: 5px;
            vertical-align: top;
            word-wrap: break-word;
        }

        .seat-information .value {
            font-size: 13px;
        }

        .ticket-number {
            margin-top: 14px;
            background: #edf3fb;
            border-left: 4px solid #08BCEB;
            padding: 10px 12px;
        }

        .ticket-number-table {
            width: 100%;
            border-collapse: collapse;
        }

        .ticket-number-value {
            color: #052D80;
            font-size: 18px;
            font-weight: bold;
            text-align: right;
        }

        .qr-section {
            border-top: 2px dashed #94a3b8;
            padding: 16px 24px 18px;
            text-align: center;
        }

        .qr-image {
            width: 180px;
            height: 180px;
            background: #ffffff;
        }

        .qr-title {
            margin-top: 6px;
            color: #052D80;
            font-size: 12px;
            font-weight: bold;
        }

        .identifier {
            font-size: 8px;
            word-wrap: break-word;
            color: #475569;
            line-height: 1.5;
        }

        .warning {
            margin-top: 10px;
            font-size: 10px;
            line-height: 1.6;
            color: #475569;
        }

        .notice {
            padding: 12px;
            background: #edf3fb;
            border-left: 4px solid #08BCEB;
            margin-top: 16px;
        }

        .footer {
            background: #052D80;
            color: #ffffff;
            padding: 14px 20px;
            font-size: 9px;
            text-align: center;
            word-wrap: break-word;
        }

        .footer p {
            margin: 6px 0 0;
            font-size: 8px;
            line-height: 1.5;
        }

        .private-code {
            background: #edf3fb;
            border: 1px solid #dbe5f2;
            padding: 18px;
            text-align: center;
            font-size: 15px;
            font-weight: bold;
            color: #052D80;
            word-wrap: break-word;
        }

        .private-label {
            background: #edf3fb;
            color: #052D80;
            padding: 12px;
            font-size: 11px;
            font-weight: bold;
            text-align: center;
        }

        .page-break {
            page-break-after: always;
        }
    </style>
</head>

<body>

@php
    $logoPath = public_path('images/logo.png');
    $logoData = null;

    if (is_file($logoPath) && is_readable($logoPath)) {
        $logoBytes = file_get_contents($logoPath);

        if ($logoBytes !== false && $logoBytes !== '') {
            $logoData = 'data:image/png;base64,' . base64_encode($logoBytes);
        }
    }
@endphp

@foreach ($entries as $entry)

    <div class="ticket">

        <!-- Encabezado -->
        <div class="header">

            @if ($logoData)
                <img
                    class="brand-logo"
                    src="{{ $logoData }}"
                    alt="BluePass"
                >
            @else
                <div class="brand">
                    Blue<span>Pass</span>
                </div>
            @endif

            <div class="slogan">
                "TU ENTRADA A GRANDES MOMENTOS"
            </div>

        </div>

        <!-- Informacion del evento -->
        <div class="body">

            <div class="eyebrow">
                Boleto individual de acceso
            </div>

            <h1 class="event-name">
                {{ $eventName }}
            </h1>

            <table class="details">

                <tr>
                    <td>
                        <div class="label">
                            Fecha y hora
                        </div>

                        <div class="value">
                            {{ $eventDate }}
                        </div>
                    </td>

                    <td>
                        <div class="label">
                            Lugar
                        </div>

                        <div class="value">
                            {{ $eventVenue }}
                        </div>
                    </td>
                </tr>

                <tr>
                    <td>
                        <div class="label">
                            Tipo de entrada
                        </div>

                        <div class="value">
                            {{ $entry['typeName'] }}
                        </div>
                    </td>

                    <td>
                        <div class="label">
                            Comprador
                        </div>

                        <div class="value">
                            {{ $buyerName }}
                        </div>
                    </td>
                </tr>

                <tr>
                    <td colspan="2">
                        <div class="label">
                            Zona horaria
                        </div>

                        <div class="value">
                            {{ $timezone }}
                        </div>
                    </td>
                </tr>

            </table>

            @if (($entry['accessKind'] ?? null) === 'numbered')

                <div class="seat-information">

                    <div class="eyebrow">
                        Asiento asignado
                    </div>

                    <table class="seat-information-table">
                        <tr>
                            <td>
                                <div class="label">Seccion</div>
                                <div class="value">
                                    {{ $entry['seat']['sectionName'] }}
                                </div>
                            </td>

                            <td>
                                <div class="label">Fila</div>
                                <div class="value">
                                    {{ $entry['seat']['row'] }}
                                </div>
                            </td>

                            <td>
                                <div class="label">Asiento</div>
                                <div class="value">
                                    {{ $entry['seat']['number'] }}
                                </div>
                            </td>
                        </tr>
                    </table>

                </div>

            @elseif (($entry['accessKind'] ?? null) === 'general')

                <div class="seat-information">

                    <div class="eyebrow">
                        Acceso general
                    </div>

                    <div class="value">
                        Sin asiento asignado
                    </div>

                </div>

            @endif

            <div class="ticket-number">

                <table class="ticket-number-table">
                    <tr>
                        <td>
                            <div class="eyebrow">
                                Número de boleto
                            </div>
                        </td>

                        <td class="ticket-number-value">
                            {{ $entry['position'] ?? 'Individual' }}
                        </td>
                    </tr>
                </table>

            </div>

        </div>

        <!-- Codigo QR de acceso -->
        <div class="qr-section">

            <img
                class="qr-image"
                src="{{ $entry['qrImage'] }}"
                alt="Código QR de acceso"
            >

            <div class="qr-title">
                CÓDIGO DE ACCESO
            </div>

            <p class="identifier">
                {{ $entry['id'] }}
            </p>

            <p class="warning">
                Presenta este código QR al ingresar al evento.
                Cada boleto permite un solo acceso.
                No compartas fotografías ni copias de tu código QR.
            </p>

        </div>

        <!-- Pie del boleto -->
        <div class="footer">

            <strong>
                Válido para un solo acceso
            </strong>

            <p>
                Pedido: {{ $orderId }}
            </p>

        </div>

    </div>

    @if (!$loop->last)
        <div class="page-break"></div>
    @endif

@endforeach

{{-- Comprobante privado de recuperacion --}}

@if (!empty($claimCode))

    <div class="page-break"></div>

    <div class="ticket">

        <div class="header">

            @if ($logoData)
                <img
                    class="brand-logo"
                    src="{{ $logoData }}"
                    alt="BluePass"
                >
            @else
                <div class="brand">
                    Blue<span>Pass</span>
                </div>
            @endif

            <div class="slogan">
                "TU ENTRADA A GRANDES MOMENTOS"
            </div>

        </div>

        <div class="private-label">
            COMPROBANTE PRIVADO DE COMPRA
        </div>

        <div class="body">

            <div class="eyebrow">
                Recuperación de compra presencial
            </div>

            <h1 class="event-name">
                Vincula tu compra
            </h1>

            <p style="line-height:1.7;">
                Conserva este comprobante si deseas asociar
                tus boletos a una cuenta posteriormente.
            </p>

            <div style="margin-top:24px;">

                <div class="label">
                    Número de pedido
                </div>

                <p class="identifier">
                    {{ $orderId }}
                </p>

            </div>

            <div style="margin-top:24px;">

                <div class="label">
                    Código privado de recuperación
                </div>

                <p class="private-code">
                    {{ $claimCode }}
                </p>

            </div>

            <div class="notice">

                <div class="eyebrow">
                    ¿Cómo recuperar tu compra?
                </div>

                <p style="line-height:1.7;">
                    1. Crea una cuenta.
                </p>

                <p style="line-height:1.7;">
                    2. Verifica tu correo electrónico.
                </p>

                <p style="line-height:1.7;">
                    3. Ingresa a la opción de vincular
                    una compra presencial.
                </p>

                <p style="line-height:1.7;">
                    4. Introduce tu número de pedido y
                    código privado de recuperación.
                </p>

            </div>

            <p class="warning">
                No compartas este comprobante. Cualquier persona
                que obtenga el código podría intentar vincular
                la compra antes que tú.
            </p>

            <p class="warning">
                Este documento no es un boleto de acceso.
                Presenta los códigos QR de tus entradas.
            </p>

        </div>

        <div class="footer">
            Documento privado. No compartir.
        </div>

    </div>

@endif

</body>
</html>
