# BluePass — Backend

API centralizada para la venta y gestión de boletos digitales de BluePass.

**TU ENTRADA A GRANDES MOMENTOS**

## Tecnologías

- Laravel 12.
- PHP 8.3 o superior, compatible con las dependencias del proyecto.
- Composer.
- Firebase Authentication.
- Cloud Firestore.
- Firestore Emulator.
- Dompdf para documentos PDF.
- BaconQrCode para códigos QR.
- PHPUnit para pruebas automatizadas.
- SMTP para correos de confirmación.

## Funcionalidades

- Registro, autenticación y gestión de usuarios.
- Administración de roles y permisos.
- Gestión de eventos y tipos de boletos.
- Control centralizado de inventario.
- Reservas temporales y pedidos.
- Emisión de boletos digitales.
- Validación de códigos QR y control de acceso.
- Noticias, favoritos y reseñas.
- Solicitudes de soporte.
- Indicadores, ventas y reportes.
- Ventas presenciales en efectivo y terminal externa.
- Compras con cuenta, como invitado y anónimas.
- Recuperación y vinculación de compras.
- Generación de boletos PDF.
- Confirmaciones de compra por correo electrónico.

La integración comercial de pagos en línea, devoluciones y
envíos generales de correo requiere autorización y configuración
adicional.

## Requisitos

- PHP 8.3.
- Composer 2.
- Extensiones PHP requeridas por Composer, incluyendo GD.
- Firebase CLI para pruebas con el emulador.
- Java 21 o superior para el entorno actual de Firebase Emulator.
- Credenciales autorizadas para utilizar Firebase real.

## Instalación

Instalar las dependencias:

```bash
composer install
```

Crear el archivo de configuración local a partir de `.env.example`
si todavía no existe.

En PowerShell:

```powershell
if (-not (Test-Path ".env")) {
    Copy-Item ".env.example" ".env"
    php artisan key:generate
}
```

No regenerar la clave de una instalación existente sin revisar
previamente los datos cifrados.

Comprobar los requisitos de PHP:

```bash
composer check-platform-reqs
```

Comprobar la extensión GD:

```bash
php --ri gd
```

Limpiar la configuración:

```bash
php artisan config:clear
```

Iniciar el servidor:

```bash
php artisan serve
```

La API estará disponible de manera predeterminada en:

http://127.0.0.1:8000/api

## Firebase

BluePass utiliza Cloud Firestore como almacenamiento principal.

Las credenciales deben configurarse localmente mediante las
opciones correspondientes de Firebase.

No incluir archivos de credenciales, claves privadas ni archivos
.env reales en el repositorio.

### Firestore Emulator

El entorno de pruebas utiliza:

| Configuración | Valor |
|---|---|
| Proyecto | demo-bluepass-hu04 |
| Host | 127.0.0.1 |
| Puerto Firestore | 8080 |
| Puerto de interfaz | 4000 |

Verificar que Java sea compatible antes de iniciar el emulador.

En equipos con varias instalaciones de Java, configurar JAVA_HOME
y PATH con la instalación correspondiente.

```powershell
java -version

firebase emulators:start --only firestore --project demo-bluepass-hu04
```

En una segunda terminal:

```powershell
$env:FIRESTORE_EMULATOR_HOST = "127.0.0.1:8080"
$env:GOOGLE_CLOUD_PROJECT = "demo-bluepass-hu04"
$env:APP_ENV = "testing"
$env:MAIL_MAILER = "array"

$env:BLUEPASS_PURCHASE_EMAILS_ENABLED = "false"
$env:BLUEPASS_PURCHASE_EMAIL_AUTOMATION_ENABLED = "false"

php artisan config:clear
```

El proveedor central de Firestore utiliza el proyecto del emulador
cuando este se encuentra autorizado.

El entorno testing bloquea las conexiones mediante el proveedor
central cuando no existe un emulador autorizado.

Esta protección no sustituye las validaciones de otros clientes
de Firebase que pudieran utilizarse directamente.

### Firebase real

Fuera del entorno de pruebas, la conexión utiliza el identificador
del proyecto incluido en las credenciales autorizadas.

Eliminar las variables del emulador antes de utilizar Firebase real.

```powershell
Remove-Item Env:FIRESTORE_EMULATOR_HOST -ErrorAction SilentlyContinue
Remove-Item Env:GOOGLE_CLOUD_PROJECT -ErrorAction SilentlyContinue
Remove-Item Env:APP_ENV -ErrorAction SilentlyContinue
Remove-Item Env:MAIL_MAILER -ErrorAction SilentlyContinue

php artisan config:clear
```

Verificar siempre el entorno antes de realizar modificaciones.

## Ventas presenciales

BluePass admite tres modalidades:

| Modalidad | Entrega |
|---|---|
| Registrada | Boletos asociados a la cuenta y confirmación por correo cuando el envío está autorizado. |
| Invitada | Boletos PDF y recuperación mediante correo electrónico verificado. |
| Anónima | Boletos PDF y comprobante privado de recuperación. |

Los cobros presenciales se registran mediante efectivo o terminal
externa, según los permisos del vendedor y la configuración
del evento.

El registro de una terminal externa no representa una integración
directa con una institución bancaria ni una conciliación financiera.

Las funcionalidades se controlan mediante:

```dotenv
BLUEPASS_PRESENTIAL_SALES_ENABLED=false
BLUEPASS_PRESENTIAL_GUEST_SALES_ENABLED=false
BLUEPASS_PRESENTIAL_PURCHASE_RECOVERY_ENABLED=false
```

## Boletos PDF

Los boletos contienen:

- Identidad visual de BluePass.
- Información del evento.
- Tipo de entrada.
- Identificadores del pedido y boleto.
- Código QR individual.
- Instrucciones de acceso.

La generación utiliza Dompdf y requiere la extensión GD.

El logotipo se encuentra en:

public/images/logo.png

El comprobante privado de recuperación únicamente se incluye cuando
se solicita explícitamente y la compra todavía permite recuperarse.

Los códigos de recuperación y los boletos PDF deben tratarse como
información privada.

## Correos de confirmación

Los pedidos confirmados que cumplen las condiciones correspondientes
pueden generar un registro en la colección:

purchaseEmailOutbox

El identificador del correo se genera de forma determinista a partir
del identificador del pedido, evitando registros duplicados.

Las compras anónimas no generan correos.

Las compras presenciales registradas e invitadas pueden incluir
sus boletos PDF como archivos adjuntos.

### Estados del correo

| Estado | Descripción |
|---|---|
| pending | Pendiente de procesamiento. |
| processing | Intento reservado mediante transacción. |
| accepted | El transporte aceptó la solicitud de envío. |
| uncertain | El resultado del envío requiere revisión. |
| failed | Se agotaron los intentos de preparación. |

El estado accepted indica aceptación por el transporte de correo,
no garantiza la entrega final en la bandeja del destinatario.

### Reintentos

Los errores durante la preparación del mensaje permiten reintentos
controlados cuando todavía no se ha contactado al proveedor.

- Primer fallo de preparación: reintento después de 5 minutos.
- Segundo fallo de preparación: reintento después de 10 minutos.
- Tercer fallo de preparación: estado failed.

Los mensajes aceptados, inciertos, en procesamiento o fallidos
no se reenvían automáticamente.

### Configuración segura

La configuración predeterminada mantiene los envíos deshabilitados.

```dotenv
BLUEPASS_PURCHASE_EMAILS_ENABLED=false
BLUEPASS_PURCHASE_EMAIL_AUTOMATION_ENABLED=false
BLUEPASS_PURCHASE_EMAIL_AUTOMATION_RECIPIENT=
BLUEPASS_PURCHASE_EMAIL_AUTOMATION_START_AT=
```

El destinatario y la fecha de inicio delimitan los registros
autorizados para el procesamiento.

La fecha debe incluir la zona horaria en formato ISO 8601.

### SMTP

Para pruebas controladas se utiliza una cuenta Gmail autorizada.

La configuración SMTP se mantiene exclusivamente en el archivo .env
local.

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_ADDRESS=
MAIL_FROM_NAME="BluePass"
```

Las credenciales deben obtenerse mediante los responsables
autorizados del proyecto.

No guardar contraseñas, claves de aplicación ni credenciales
en archivos versionados.

El comando actual restringe el procesamiento real al proyecto
Firebase y a la cuenta SMTP de pruebas autorizados.

No se permite su ejecución en producción.

## Comandos de correo

Consultar correos pendientes en el emulador:

```bash
php artisan bluepass:emails-pending --limit=20
```

Consultar correos que requieren revisión en el emulador:

```bash
php artisan bluepass:emails-review --limit=20
```

Consultar un lote autorizado sin enviar mensajes:

```bash
php artisan bluepass:emails-process --limit=10
```

El procesamiento efectivo requiere la opción --execute, ambas
configuraciones de envío habilitadas y un entorno autorizado.

El límite permitido por lote es de 1 a 10 correos.

La consulta previa tampoco procesa registros cuando la automatización
está deshabilitada.

## Índice compuesto de Firestore

El procesamiento por lotes necesita el siguiente índice:

Colección: purchaseEmailOutbox

Alcance: colección.

| Campo | Orden |
|---|---|
| recipientEmail | Ascendente |
| status | Ascendente |
| createdAt | Ascendente |

Firestore puede incluir automáticamente el campo __name__.

El índice debe estar habilitado antes de utilizar el procesamiento
por lotes en Firebase real.

Su creación se realiza desde la consola de Firebase autorizada.

El archivo firebase.json configura exclusivamente el emulador
y no despliega automáticamente este índice.

## Programador de tareas

Laravel registra las siguientes tareas:

| Comando | Frecuencia |
|---|---|
| reservations:expire | Cada minuto |
| bluepass:emails-process --limit=10 --execute | Cada minuto |

La tarea de correos únicamente se ejecuta cuando las configuraciones
de envío y automatización están habilitadas.

Se utiliza withoutOverlapping para evitar ejecuciones simultáneas
del programador con el mismo mecanismo de bloqueo.

Consultar tareas registradas:

```bash
php artisan schedule:list
```

En un entorno de pruebas autorizado se puede ejecutar el programador
de forma controlada:

```bash
php artisan schedule:run
```

Este comando también puede ejecutar las demás tareas programadas,
incluyendo la liberación de reservas vencidas.

No ejecutar el programador contra Firebase real sin revisar
previamente las configuraciones y las operaciones autorizadas.

La instalación de un programador permanente en el servidor
queda pendiente de la configuración del despliegue.

## Pruebas automatizadas

Iniciar Firestore Emulator y configurar las variables correspondientes
antes de ejecutar las pruebas.

```bash
php artisan test
```

Ejecutar las pruebas específicas de correos y ventas presenciales:

```bash
php artisan test --filter="PurchaseEmailAutomationTest|PurchaseConfirmationMailTest|PresentialPaymentIntegrationTest"
```

Las pruebas no deben contactar proveedores reales de correo.

## Estado de la integración de correo

Se ha verificado:

- Procesamiento individual y por lotes.
- Recepción de correos de prueba mediante Gmail.
- Archivos PDF adjuntos.
- Compras registradas, invitadas y anónimas.
- Protección contra duplicados y concurrencia.
- Reintentos limitados.
- Ejecución controlada del programador.
- Conexiones independientes al emulador y Firebase real.

Antes de habilitar la operación comercial se requiere:

- Autorizar el proveedor definitivo de correo.
- Definir el tratamiento de registros pendientes inválidos.
- Implementar supervisión operativa y revisión de errores.
- Configurar el programador permanente.
- Revisar las credenciales y permisos del entorno definitivo.

## Seguridad

- No publicar archivos .env reales.
- No publicar credenciales de Firebase.
- No compartir contraseñas de aplicación.
- No publicar boletos ni comprobantes privados.
- No habilitar envíos generales durante el desarrollo.
- Utilizar el emulador para pruebas automatizadas.
- Revisar los archivos preparados antes de cada commit.

## Flujo de desarrollo

Las ramas individuales se utilizan para implementar y verificar
las funcionalidades.

Los cambios se integran a la rama pruebas mediante Pull Request.

La rama main se reserva para versiones autorizadas.

## Licencia

Proyecto propietario de BluePass.