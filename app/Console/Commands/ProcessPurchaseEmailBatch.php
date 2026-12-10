<?php

namespace App\Console\Commands;

use App\Services\PurchaseEmailProcessorService;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Console\Command;
use Throwable;

class ProcessPurchaseEmailBatch extends Command
{
    protected $signature = 'bluepass:emails-process
        {--limit=10 : Cantidad maxima de correos}
        {--execute : Autorizar el procesamiento}';

    protected $description =
        'Procesar confirmaciones de compra pendientes de forma controlada.';

    /**
     * Consultar y procesar un lote de correos.
     */
    public function handle(): int
    {
        if (
            config(
                'bluepass.purchase_email_automation_enabled',
                false
            ) !== true
        ) {
            $this->info(
                'La automatizacion de correos esta deshabilitada.'
            );

            return self::SUCCESS;
        }

        if (
            config(
                'bluepass.purchase_emails_enabled',
                false
            ) !== true
        ) {
            $this->warn(
                'El envio de correos esta deshabilitado.'
            );

            return self::FAILURE;
        }

        $limitOption = $this->option('limit');

        if (
            !is_string($limitOption) ||
            preg_match('/^[0-9]{1,2}$/D', $limitOption) !== 1
        ) {
            $this->error('El limite no es valido.');

            return self::INVALID;
        }

        $limit = (int) $limitOption;

        if ($limit < 1 || $limit > 10) {
            $this->error(
                'El limite debe estar entre 1 y 10.'
            );

            return self::INVALID;
        }

        $recipient = config(
            'bluepass.purchase_email_automation_recipient'
        );

        if (
            !is_string($recipient) ||
            filter_var(
                $recipient,
                FILTER_VALIDATE_EMAIL
            ) === false
        ) {
            $this->error(
                'Debe configurarse un destinatario autorizado.'
            );

            return self::INVALID;
        }

        $startValue = config(
            'bluepass.purchase_email_automation_start_at'
        );

        if (
            !is_string($startValue) ||
            preg_match(
                '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/D',
                $startValue
            ) !== 1
        ) {
            $this->error(
                'Debe configurarse una fecha de inicio valida.'
            );

            return self::INVALID;
        }

        try {
            $startAt = new DateTimeImmutable($startValue);

            $dateErrors = DateTimeImmutable::getLastErrors();

            if (
                $dateErrors !== false &&
                (
                    $dateErrors['warning_count'] > 0 ||
                    $dateErrors['error_count'] > 0
                )
            ) {
                $this->error(
                    'La fecha de inicio no es valida.'
                );

                return self::INVALID;
            }

            // Verificar el entorno antes de procesar.
            if (!$this->authorizedEnvironment($recipient)) {
                return self::FAILURE;
            }

            $firestore = app(FirestoreClient::class);

            $processor = app(
                PurchaseEmailProcessorService::class
            );

            $execute = $this->option('execute') === true;

            // Consultar solamente los correos autorizados.
            $query = $firestore
                ->collection('purchaseEmailOutbox')
                ->where('status', '=', 'pending')
                ->where('recipientEmail', '=', $recipient)
                ->where(
                    'createdAt',
                    '>=',
                    new Timestamp($startAt)
                )
                ->orderBy('createdAt', 'ASC');

            $processed = 0;
            $accepted = 0;
            $review = 0;
            $retry = 0;
            $skipped = 0;

            $cursor = null;

            $pageSize = 50;
            $maxPages = 20;

            // Recorrer registros sin procesar mas del limite.
            for (
                $page = 0;
                $page < $maxPages && $processed < $limit;
                $page++
            ) {
                $pageQuery = $query;

                if ($cursor !== null) {
                    $pageQuery = $pageQuery->startAfter($cursor);
                }

                $documents = $pageQuery
                    ->limit($pageSize)
                    ->documents();

                $pageCount = 0;

                foreach ($documents as $document) {
                    $pageCount++;
                    $cursor = $document;

                    if (!$document->exists()) {
                        continue;
                    }

                    $data = $document->data();

                    if (
                        !is_array($data) ||
                        ($data['type'] ?? null)
                            !== 'purchase_confirmation' ||
                        ($data['status'] ?? null) !== 'pending' ||
                        ($data['recipientEmail'] ?? null)
                            !== $recipient
                    ) {
                        $skipped++;

                        continue;
                    }

                    $nextAttemptAt =
                        $data['nextAttemptAt'] ?? null;

                    if (
                        $nextAttemptAt instanceof Timestamp &&
                        $nextAttemptAt->get()
                            > new DateTimeImmutable()
                    ) {
                        $skipped++;

                        continue;
                    }

                    // El modo predeterminado no envia correos.
                    if (!$execute) {
                        $this->line(
                            'Correo elegible: ' . $document->id()
                        );

                        $processed++;
                    } else {
                        try {
                            $result = $processor->process(
                                $document->id(),
                                $recipient,
                                $startAt
                            );

                            $status = $result['status']
                                ?? 'unknown';

                            $alreadyProcessed =
                                $result['alreadyProcessed']
                                ?? false;

                            if (
                                $status === 'accepted' &&
                                !$alreadyProcessed
                            ) {
                                $accepted++;
                            } elseif (
                                in_array(
                                    $status,
                                    ['uncertain', 'failed'],
                                    true
                                )
                            ) {
                                $review++;
                            } elseif ($status === 'pending') {
                                $retry++;
                            } else {
                                $skipped++;
                            }

                            $this->line(
                                $document->id() .
                                ' | ' . $status
                            );

                        } catch (Throwable $exception) {
                            // No mostrar credenciales ni datos privados.
                            $review++;

                            $this->warn(
                                $document->id() .
                                ' | requiere revision'
                            );
                        }

                        $processed++;
                    }

                    if ($processed >= $limit) {
                        break;
                    }
                }

                if ($pageCount < $pageSize) {
                    break;
                }
            }

            $this->newLine();

            $this->info(
                'Registros revisados: ' . $processed
            );

            $this->info(
                'Correos aceptados: ' . $accepted
            );

            $this->info(
                'Reintentos programados: ' . $retry
            );

            $this->info(
                'Registros omitidos: ' . $skipped
            );

            $this->info(
                'Registros que requieren revision: ' . $review
            );

            if (!$execute) {
                $this->info(
                    'Modo consulta: no se enviaron correos.'
                );
            }

            return $review > 0
                ? self::FAILURE
                : self::SUCCESS;

        } catch (Throwable $exception) {
            $this->error(
                'No fue posible completar el procesamiento del lote.'
            );

            if (
                str_contains(
                    $exception->getMessage(),
                    'requires an index'
                )
            ) {
                $this->warn(
                    'La consulta requiere un indice compuesto en Firestore.'
                );
            }

            return self::FAILURE;
        }
    }

    /**
     * Autorizar exclusivamente los entornos de prueba.
     */
    private function authorizedEnvironment(
        string $recipient
    ): bool {
        $host = getenv('FIRESTORE_EMULATOR_HOST');

        $project = getenv('GOOGLE_CLOUD_PROJECT');

        $usingEmulator = $host !== false && $host !== '';

        if ($usingEmulator) {
            // Nunca utilizar SMTP real desde el emulador.
            if (
                $host !== '127.0.0.1:8080' ||
                $project !== 'demo-bluepass-hu04' ||
                !app()->environment('testing') ||
                config('mail.default') !== 'array'
            ) {
                $this->error(
                    'Entorno de emulacion no autorizado.'
                );

                return false;
            }

            return true;
        }

        // Por ahora no se permite ejecutar en produccion.
        if (!app()->environment('local')) {
            $this->error(
                'El entorno real no esta autorizado.'
            );

            return false;
        }

        $credentialsPath = config(
            'firebase.projects.app.credentials'
        );

        if (
            !is_string($credentialsPath) ||
            $credentialsPath === ''
        ) {
            $this->error(
                'No existe una configuracion Firebase autorizada.'
            );

            return false;
        }

        $path = base_path($credentialsPath);

        if (!is_readable($path)) {
            $this->error(
                'No se pudo verificar el proyecto Firebase.'
            );

            return false;
        }

        $credentials = json_decode(
            file_get_contents($path),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (
            ($credentials['project_id'] ?? null)
                !== 'servidor-prueba-e2bba' ||
            (
                $project !== false &&
                $project !== '' &&
                $project !== 'servidor-prueba-e2bba'
            )
        ) {
            $this->error(
                'Proyecto Firebase no autorizado.'
            );

            return false;
        }

        // Verificar el proveedor y destinatario de pruebas.
        if (
            config('mail.default') !== 'smtp' ||
            config('mail.mailers.smtp.host') !== 'smtp.gmail.com' ||
            config('mail.mailers.smtp.username')
                !== 'bluepass51@gmail.com' ||
            config('mail.from.address')
                !== 'bluepass51@gmail.com' ||
            empty(config('mail.mailers.smtp.password')) ||
            !empty(config('mail.mailers.smtp.url')) ||
            $recipient !== 'bluepass51@gmail.com'
        ) {
            $this->error(
                'Configuracion SMTP no autorizada.'
            );

            return false;
        }

        return true;
    }
}