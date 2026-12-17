@if (($commercialAccess['source'] ?? null) === 'seat_map')

    <section
        style="
            margin: 14px 0;
            padding: 14px;
            background: #f1f7ff;
            border: 1px solid #c5d9f1;
            border-radius: 10px;
            color: #041451;
            break-inside: avoid;
            page-break-inside: avoid;
        "
        aria-label="Ubicacion del acceso"
    >

        @if ($commercialAccess['accessKind'] === 'numbered')

            <div style="font-size: 12px; font-weight: bold; margin-bottom: 10px;">
                ASIENTO ASIGNADO
            </div>

            <table style="width: 100%; table-layout: fixed; border-collapse: collapse;">
                <tr>
                    <td style="padding: 5px; overflow-wrap: anywhere;">
                        <small>Secci&oacute;n</small>
                        <br>
                        <strong>
                            {{ $commercialAccess['seat']['sectionName'] }}
                        </strong>
                    </td>

                    <td style="padding: 5px;">
                        <small>Fila</small>
                        <br>
                        <strong>
                            {{ $commercialAccess['seat']['row'] }}
                        </strong>
                    </td>

                    <td style="padding: 5px;">
                        <small>Asiento</small>
                        <br>
                        <strong>
                            {{ $commercialAccess['seat']['number'] }}
                        </strong>
                    </td>
                </tr>
            </table>

        @else

            <div style="font-size: 12px; font-weight: bold;">
                ACCESO GENERAL
            </div>

            <p style="margin: 8px 0 0;">
                Sin asiento asignado
            </p>

        @endif

    </section>

@endif