
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Boletos BluePass</title>

    <style>
        @page {
            size: A4;
            margin: 20mm;
        }

        body {
            margin: 0;
            font-family: DejaVu Sans, sans-serif;
            font-size: 12px;
            color: #071a33;
        }

        .ticket {
            border: 1px solid #cbd5e1;
        }

        .header {
            padding: 25px;
            background: #071a33;
            color: white;
            border-bottom: 4px solid #00c8f8;
        }

        .brand {
            font-size: 30px;
            font-weight: bold;
        }

        .brand span {
            color: #00c8f8;
        }

        .slogan {
            margin-top: 5px;
            font-size: 9px;
            letter-spacing: 1px;
            color: #cbd5e1;
        }

        .body {
            padding: 25px;
        }

        .eyebrow {
            color: #087d9f;
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        h1 {
            margin: 10px 0 24px;
            font-size: 23px;
        }

        .details {
            width: 100%;
            border-collapse: collapse;
        }

        .details td {
            width: 50%;
            padding: 10px 12px 10px 0;
            vertical-align: top;
        }

        .label {
            font-size: 9px;
            color: #64748b;
            text-transform: uppercase;
        }

        .value {
            margin-top: 5px;
            font-weight: bold;
        }

        .qr-section {
            border-top: 2px dashed #94a3b8;
            padding: 25px;
        }

        .qr-table {
            width: 100%;
        }

        .qr-cell {
            width: 180px;
            vertical-align: middle;
        }

        .qr-image {
            width: 165px;
            height: 165px;
        }

        .qr-info {
            vertical-align: middle;
            padding-left: 15px;
        }

        .identifier {
            font-size: 8px;
            word-wrap: break-word;
            color: #334155;
        }

        .warning {
            margin-top: 15px;
            font-size: 10px;
            line-height: 1.6;
            color: #475569;
        }

        .footer {
            background: #102747;
            color: white;
            padding: 16px;
            font-size: 9px;
            text-align: center;
        }

        .page-break {
            page-break-after: always;
        }
    </style>
</head>

<body>

@foreach ($entries as $entry)

    <div class="ticket">

        <div class="header">
            <div class="brand">
                Blue<span>Pass</span>
            </div>

            <div class="slogan">
                TU ENTRADA A GRANDES MOMENTOS
            </div>
        </div>

        <div class="body">

            <div class="eyebrow">
                Entrada confirmada
            </div>

            <h1>{{ $eventName }}</h1>

            <table class="details">
                <tr>
                    <td>
                        <div class="label">Fecha y hora</div>
                        <div class="value">{{ $eventDate }}</div>
                    </td>

                    <td>
                        <div class="label">Lugar</div>
                        <div class="value">{{ $eventVenue }}</div>
                    </td>
                </tr>

                <tr>
                    <td>
                        <div class="label">Tipo de entrada</div>
                        <div class="value">{{ $entry['typeName'] }}</div>
                    </td>

                    <td>
                        <div class="label">Comprador</div>
                        <div class="value">{{ $buyerName }}</div>
                    </td>
                </tr>

                <tr>
                    <td>
                        <div class="label">Número de boleto</div>
                        <div class="value">
                            {{ $entry['position'] ?? 'Individual' }}
                        </div>
                    </td>

                    <td>
                        <div class="label">Zona horaria</div>
                        <div class="value">{{ $timezone }}</div>
                    </td>
                </tr>
            </table>

        </div>

        <div class="qr-section">

            <table class="qr-table">
                <tr>
                    <td class="qr-cell">
                        <img
                            class="qr-image"
                            src="{{ $entry['qrImage'] }}"
                            alt="Código QR"
                        >
                    </td>

                    <td class="qr-info">

                        <div class="eyebrow">
                            Código de acceso
                        </div>

                        <p class="identifier">
                            {{ $entry['id'] }}
                        </p>

                        <p class="warning">
                            Presenta este código QR al ingresar.
                            Cada boleto permite un solo acceso.
                            No compartas fotografías ni copias
                            de tu código QR.
                        </p>

                    </td>
                </tr>
            </table>

        </div>

        <div class="footer">
            BluePass · Boleto individual de acceso

            <p>
                Pedido: {{ $orderId }}
            </p>
        </div>

    </div>

    @if (!$loop->last)
        <div class="page-break"></div>
    @endif

@endforeach

@if (!empty($claimCode))

    <div class="page-break"></div>

    <div class="ticket">

        <div class="header">
            <div class="brand">
                Blue<span>Pass</span>
            </div>

            <div class="slogan">
                TU ENTRADA A GRANDES MOMENTOS
            </div>
        </div>

        <div class="body">

            <div class="eyebrow">
                Comprobante privado
            </div>

            <h1>Vincula tu compra a BluePass</h1>

            <p>
                Conserva este comprobante si deseas asociar
                tus boletos a una cuenta posteriormente.
            </p>

            <div class="label">
                Numero de pedido
            </div>

            <p class="identifier">
                {{ $orderId }}
            </p>

            <div class="label">
                Codigo privado de recuperacion
            </div>

            <p style="font-size:16px;font-weight:bold;color:#087d9f;">
                {{ $claimCode }}
            </p>

            <p>
                Crea una cuenta en BluePass, verifica tu correo
                electronico e introduce estos datos en la
                opcion de vincular una compra presencial.
            </p>

            <p class="warning">
                No compartas este comprobante. Cualquier persona
                que obtenga el codigo podria intentar vincular
                la compra antes que tu.
            </p>

            <p class="warning">
                Este documento no es un boleto de acceso.
                Presenta los codigos QR de tus entradas.
            </p>

        </div>

        <div class="footer">
            BluePass - Comprobante privado de compra
        </div>

    </div>

@endif

</body>
</html>
