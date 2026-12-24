<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\MailQueueRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\MailQueueDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

/**
 * Tenant mail queues. Each queue has exactly one email address (1:1 mailbox
 * association); all SMTP/IMAP/alias details are intentionally left to agents.
 */
final class MailQueueService
{
    public function __construct(
        private readonly MailQueueRepositoryInterface $queues,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /** @return MailQueueDTO[] */
    public function list(AuthContextDTO $ctx): array
    {
        $this->requireManage($ctx);
        return $this->queues->forTenant($ctx->tenant->id);
    }

    public function create(AuthContextDTO $ctx, array $input): MailQueueDTO
    {
        $this->requireManage($ctx);
        $now = Dates::now();
        $errors = [];
        $name = $this->validName($input, null, $errors);
        $email = $this->validEmail($ctx, $input, null, $errors);
        $enabled = array_key_exists('enabled', $input) ? Input::bool($input['enabled'], true) : true;
        $outbound = array_key_exists('outboundEnabled', $input) ? Input::bool($input['outboundEnabled'], true) : true;
        $inbound = array_key_exists('inboundEnabled', $input) ? Input::bool($input['inboundEnabled'], false) : false;
        $existing = $this->queues->forTenant($ctx->tenant->id);
        $isDefault = array_key_exists('isDefault', $input) ? Input::bool($input['isDefault'], false) : ($existing === []);
        if ($isDefault) {
            $this->clearDefault($ctx->tenant->id, null);
        }
        if (array_key_exists('capabilities', $input) && (!array_key_exists('outboundEnabled', $input) && !array_key_exists('inboundEnabled', $input))) {
            $caps = is_array($input['capabilities']) ? $input['capabilities'] : [];
            $outbound = in_array('outbound', $caps, true);
            $inbound = in_array('inbound', $caps, true);
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $queue = new MailQueueDTO(Ids::new('mq'), $ctx->tenant->id, $name, $email, $enabled, $now, $now, $isDefault, $outbound, $inbound);
        $this->queues->save($queue);
        return $queue;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): MailQueueDTO
    {
        $this->requireManage($ctx);
        $queue = $this->queues->find($ctx->tenant->id, $id);
        if ($queue === null) {
            throw HttpException::notFound('Mail queue not found.', 'mail_queue_not_found');
        }
        $errors = [];
        $name = $this->validName($input, $queue, $errors);
        $email = $this->validEmail($ctx, $input, $queue, $errors);
        $enabled = array_key_exists('enabled', $input) ? Input::bool($input['enabled'], $queue->enabled) : $queue->enabled;
        $outbound = array_key_exists('outboundEnabled', $input) ? Input::bool($input['outboundEnabled'], $queue->outboundEnabled) : $queue->outboundEnabled;
        $inbound = array_key_exists('inboundEnabled', $input) ? Input::bool($input['inboundEnabled'], $queue->inboundEnabled) : $queue->inboundEnabled;
        $isDefault = array_key_exists('isDefault', $input) ? Input::bool($input['isDefault'], $queue->isDefault) : $queue->isDefault;
        if (array_key_exists('capabilities', $input) && (!array_key_exists('outboundEnabled', $input) && !array_key_exists('inboundEnabled', $input))) {
            $caps = is_array($input['capabilities']) ? $input['capabilities'] : [];
            $outbound = in_array('outbound', $caps, true);
            $inbound = in_array('inbound', $caps, true);
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if ($isDefault && !$queue->isDefault) {
            $this->clearDefault($ctx->tenant->id, $queue->id);
        }
        $queue->name = $name;
        $queue->email = $email;
        $queue->enabled = $enabled;
        $queue->outboundEnabled = $outbound;
        $queue->inboundEnabled = $inbound;
        $queue->isDefault = $isDefault;
        $queue->updatedAt = Dates::now();
        $this->queues->save($queue);
        return $queue;
    }

    /**
     * Export tenant mail accounts as a portable CSV or JSON document (no ids,
     * tenant ids, timestamps or credentials).
     *
     * @return array{filename:string,contentType:string,content:string,count:int}
     */
    public function export(AuthContextDTO $ctx, string $format = 'csv'): array
    {
        $this->requireManage($ctx);
        $format = strtolower(trim($format));
        if (!in_array($format, ['csv', 'json'], true)) {
            throw HttpException::validation(['format' => 'Choose CSV or JSON export.']);
        }
        $rows = [];
        foreach ($this->queues->forTenant($ctx->tenant->id) as $queue) {
            $rows[] = $this->exportRow($queue);
        }
        $stamp = gmdate('Y-m-d');
        if ($format === 'json') {
            $content = json_encode([
                'format' => 'tiny-tickets-mail-accounts',
                'version' => 1,
                'exportedAt' => Dates::now(),
                'accounts' => $rows,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
            return [
                'filename' => 'mail-accounts-' . $stamp . '.json',
                'contentType' => 'application/json; charset=utf-8',
                'content' => $content . "\n",
                'count' => count($rows),
            ];
        }
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new HttpException(500, 'export_failed', 'Unable to prepare the mail account export.');
        }
        fputcsv($stream, ['name', 'email', 'enabled', 'isDefault', 'outboundEnabled', 'inboundEnabled'], ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($stream, [
                $row['name'], $row['email'],
                $row['enabled'] ? 'true' : 'false',
                $row['isDefault'] ? 'true' : 'false',
                $row['outboundEnabled'] ? 'true' : 'false',
                $row['inboundEnabled'] ? 'true' : 'false',
            ], ',', '"', '');
        }
        rewind($stream);
        $content = (string) stream_get_contents($stream);
        fclose($stream);
        return [
            'filename' => 'mail-accounts-' . $stamp . '.csv',
            'contentType' => 'text/csv; charset=utf-8',
            'content' => $content,
            'count' => count($rows),
        ];
    }

    /**
     * Import mail accounts from an uploaded CSV or JSON file. Rows are matched
     * to existing accounts by email address and updated; new addresses create
     * new accounts. Invalid rows are skipped with row-number errors.
     *
     * @param array{name?:string,tmp_name?:string,error?:int,size?:int,type?:string} $file
     * @return array{format:string,total:int,created:int,updated:int,skipped:int,errors:array<int,array{row:int,fields:array<string,string>,message:string}>,errorCount:int,dryRun:bool}
     */
    public function import(AuthContextDTO $ctx, array $file, bool $dryRun = false): array
    {
        $this->requireManage($ctx);
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw HttpException::validation(['file' => 'The import file is too large (maximum 2 MB).']);
        }
        if ($error !== UPLOAD_ERR_OK || $tmp === '' || !is_file($tmp)) {
            throw HttpException::validation(['file' => 'Choose a CSV or JSON file to import.']);
        }
        $size = filesize($tmp);
        if ($size === false || $size > 2 * 1024 * 1024) {
            throw HttpException::validation(['file' => 'The import file must be 2 MB or smaller.']);
        }
        $contents = file_get_contents($tmp);
        if ($contents === false) {
            throw HttpException::validation(['file' => 'The import file could not be read.']);
        }
        return $this->importContents($ctx, $contents, (string) ($file['name'] ?? ''), $dryRun);
    }

    /**
     * @return array{format:string,total:int,created:int,updated:int,skipped:int,errors:array<int,array{row:int,fields:array<string,string>,message:string}>,errorCount:int,dryRun:bool}
     */
    public function importContents(AuthContextDTO $ctx, string $contents, string $filename = '', bool $dryRun = false): array
    {
        $this->requireManage($ctx);
        $trimmed = ltrim($contents, "\xEF\xBB\xBF \t\r\n");
        if ($trimmed === '') {
            throw HttpException::validation(['file' => 'The import file is empty.']);
        }
        $format = str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[') ? 'json' : 'csv';
        $rows = $format === 'json' ? $this->parseJsonImport($trimmed) : $this->parseCsvImport($trimmed);
        if (count($rows) > 1000) {
            throw HttpException::validation(['file' => 'Import up to 1000 mail accounts at a time.']);
        }
        if ($rows === []) {
            throw HttpException::validation(['file' => 'No mail account rows were found in the file.']);
        }
        $tenantId = $ctx->tenant->id;
        $existing = [];
        $hasDefault = false;
        foreach ($this->queues->forTenant($tenantId) as $queue) {
            $existing[$queue->email] = $queue;
            if ($queue->isDefault) {
                $hasDefault = true;
            }
        }
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];
        foreach ($rows as $entry) {
            $rowNumber = (int) $entry['row'];
            $data = $entry['data'];
            $rowErrors = [];
            $email = strtolower(trim((string) ($data['email'] ?? '')));
            if (!Input::isEmail($email)) {
                $rowErrors['email'] = 'Enter a valid mailbox email address.';
            }
            $existingQueue = $email !== '' ? ($existing[$email] ?? null) : null;
            $name = array_key_exists('name', $data) ? trim((string) $data['name']) : '';
            if ($name === '' && $existingQueue !== null) {
                $name = $existingQueue->name;
            }
            if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
                $rowErrors['name'] = 'Account name must be between 2 and 100 characters.';
            }
            $enabled = $this->importBool($data, 'enabled', $existingQueue?->enabled ?? true, $rowErrors);
            $outbound = $this->importBool($data, 'outboundEnabled', $existingQueue?->outboundEnabled ?? true, $rowErrors);
            $inbound = $this->importBool($data, 'inboundEnabled', $existingQueue?->inboundEnabled ?? false, $rowErrors);
            $defaultFallback = $existingQueue !== null ? $existingQueue->isDefault : !$hasDefault;
            $isDefault = $this->importBool($data, 'isDefault', $defaultFallback, $rowErrors);
            if ($rowErrors !== []) {
                $skipped++;
                if (count($errors) < 100) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'fields' => $rowErrors,
                        'message' => (string) (reset($rowErrors) ?: 'Invalid mail account row.'),
                    ];
                }
                continue;
            }
            $now = Dates::now();
            if ($existingQueue !== null) {
                $updated++;
                if (!$dryRun) {
                    if ($isDefault && !$existingQueue->isDefault) {
                        $this->clearDefault($tenantId, $existingQueue->id);
                    }
                    $existingQueue->name = $name;
                    $existingQueue->email = $email;
                    $existingQueue->enabled = $enabled;
                    $existingQueue->outboundEnabled = $outbound;
                    $existingQueue->inboundEnabled = $inbound;
                    $existingQueue->isDefault = $isDefault;
                    $existingQueue->updatedAt = $now;
                    $this->queues->save($existingQueue);
                }
            } else {
                $created++;
                if (!$dryRun) {
                    if ($isDefault) {
                        $this->clearDefault($tenantId, null);
                    }
                    $queue = new MailQueueDTO(Ids::new('mq'), $tenantId, $name, $email, $enabled, $now, $now, $isDefault, $outbound, $inbound);
                    $this->queues->save($queue);
                    $existing[$email] = $queue;
                } else {
                    $existing[$email] = new MailQueueDTO('dry_' . $email, $tenantId, $name, $email, $enabled, $now, $now, $isDefault, $outbound, $inbound);
                }
            }
            if ($isDefault) {
                $hasDefault = true;
                if ($dryRun) {
                    foreach ($existing as $key => $candidate) {
                        if ($key !== $email && $candidate->isDefault) {
                            $existing[$key] = new MailQueueDTO($candidate->id, $candidate->tenantId, $candidate->name, $candidate->email, $candidate->enabled, $candidate->createdAt, $candidate->updatedAt, false, $candidate->outboundEnabled, $candidate->inboundEnabled);
                        }
                    }
                }
            }
        }
        return [
            'format' => $format,
            'total' => count($rows),
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'errors' => $errors,
            'errorCount' => $skipped,
            'dryRun' => $dryRun,
        ];
    }

    /** @return array<string, mixed> */
    private function exportRow(MailQueueDTO $queue): array
    {
        return [
            'name' => $queue->name,
            'email' => $queue->email,
            'enabled' => $queue->enabled,
            'isDefault' => $queue->isDefault,
            'outboundEnabled' => $queue->outboundEnabled,
            'inboundEnabled' => $queue->inboundEnabled,
        ];
    }

    /** @return array<int, array{row:int,data:array<string,mixed>}> */
    private function parseJsonImport(string $contents): array
    {
        $decoded = json_decode($contents, true);
        if (!is_array($decoded)) {
            throw HttpException::validation(['file' => 'The JSON import file is not valid JSON.']);
        }
        $list = null;
        if (array_is_list($decoded)) {
            $list = $decoded;
        } elseif (is_array($decoded['accounts'] ?? null) && array_is_list($decoded['accounts'])) {
            $list = $decoded['accounts'];
        } elseif (is_array($decoded['items'] ?? null) && array_is_list($decoded['items'])) {
            $list = $decoded['items'];
        } elseif (isset($decoded['email']) || isset($decoded['Email'])) {
            $list = [$decoded];
        }
        if ($list === null) {
            throw HttpException::validation(['file' => 'JSON must be an array of mail accounts or an object with an accounts array.']);
        }
        $rows = [];
        foreach ($list as $index => $item) {
            if (!is_array($item)) {
                $rows[] = ['row' => $index + 1, 'data' => []];
                continue;
            }
            $rows[] = ['row' => $index + 1, 'data' => $this->mapImportKeys($item)];
        }
        return $rows;
    }

    /** @return array<int, array{row:int,data:array<string,mixed>}> */
    private function parseCsvImport(string $contents): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $contents) ?: [];
        $headerIndex = null;
        $delimiter = ',';
        foreach ($lines as $index => $line) {
            if (trim($line) !== '') {
                $headerIndex = $index;
                $comma = substr_count($line, ',');
                $semicolon = substr_count($line, ';');
                $tab = substr_count($line, "\t");
                $delimiter = $tab > $comma && $tab >= $semicolon ? "\t" : ($semicolon > $comma ? ';' : ',');
                break;
            }
        }
        if ($headerIndex === null) {
            return [];
        }
        $headerCells = str_getcsv(ltrim($lines[$headerIndex], "\xEF\xBB\xBF"), $delimiter, '"', '');
        $headers = [];
        foreach ($headerCells as $cell) {
            $mapped = $this->mapImportKey((string) $cell);
            if ($mapped !== null) {
                $headers[] = $mapped;
            } else {
                $headers[] = null;
            }
        }
        if (!in_array('email', $headers, true)) {
            throw HttpException::validation(['file' => 'CSV must have a header row with an email column (name, email, enabled, isDefault, outboundEnabled, inboundEnabled).']);
        }
        $rows = [];
        for ($index = $headerIndex + 1; $index < count($lines); $index++) {
            $line = $lines[$index];
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, $delimiter, '"', '');
            $data = [];
            foreach ($headers as $column => $key) {
                if ($key !== null && array_key_exists($column, $cells) && !array_key_exists($key, $data)) {
                    $data[$key] = trim((string) $cells[$column]);
                }
            }
            $rows[] = ['row' => $index + 1, 'data' => $data];
        }
        return $rows;
    }

    /** @param array<string, mixed> $raw @return array<string, mixed> */
    private function mapImportKeys(array $raw): array
    {
        $out = [];
        foreach ($raw as $key => $value) {
            $mapped = $this->mapImportKey((string) $key);
            if ($mapped !== null && !array_key_exists($mapped, $out)) {
                $out[$mapped] = is_string($value) ? trim($value) : $value;
            }
        }
        return $out;
    }

    private function mapImportKey(string $key): ?string
    {
        $normalized = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '', $key));
        return match ($normalized) {
            'name', 'accountname', 'mailaccount', 'queuename', 'label' => 'name',
            'email', 'from', 'fromemail', 'mailbox', 'mailboxaddress', 'address' => 'email',
            'enabled', 'active' => 'enabled',
            'isdefault', 'default', 'defaultaccount' => 'isDefault',
            'outboundenabled', 'outbound', 'cansend' => 'outboundEnabled',
            'inboundenabled', 'inbound', 'canreceive' => 'inboundEnabled',
            default => null,
        };
    }

    /** @param array<string, mixed> $data @param array<string, string> $errors */
    private function importBool(array $data, string $field, bool $default, array &$errors): bool
    {
        if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
            return $default;
        }
        $value = $data[$field];
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }
        $text = strtolower(trim((string) $value));
        if (in_array($text, ['1', 'true', 'yes', 'y', 'on'], true)) {
            return true;
        }
        if (in_array($text, ['0', 'false', 'no', 'n', 'off'], true)) {
            return false;
        }
        $errors[$field] = 'Enter true/false, yes/no or 1/0.';
        return $default;
    }

    /** Default queue used when a tenant has not explicitly configured one. */
    public function ensureDefault(string $tenantId, string $tenantName, string $tenantSlug, ?string $supportEmail = null): MailQueueDTO
    {
        $existing = $this->queues->forTenant($tenantId);
        if ($existing !== []) {
            foreach ($existing as $queue) {
                if ($queue->isDefault && $queue->enabled && $queue->outboundEnabled) {
                    return $queue;
                }
            }
            foreach ($existing as $queue) {
                if ($queue->enabled && $queue->outboundEnabled) {
                    return $queue;
                }
            }
            foreach ($existing as $queue) {
                if ($queue->enabled) {
                    return $queue;
                }
            }
            return $existing[0];
        }
        $email = $supportEmail !== null && Input::isEmail(strtolower($supportEmail))
            ? strtolower($supportEmail)
            : 'no-reply@' . ($tenantSlug !== '' ? $tenantSlug : 'tenant') . '.example';
        $now = Dates::now();
        $queue = new MailQueueDTO(Ids::new('mq'), $tenantId, $tenantName . ' notifications', $email, true, $now, $now, true, true, false);
        $this->queues->save($queue);
        return $queue;
    }

    /** Clear the default flag from every other mail account in the tenant. */
    private function clearDefault(string $tenantId, ?string $keepId): void
    {
        foreach ($this->queues->forTenant($tenantId) as $other) {
            if ($other->id !== $keepId && $other->isDefault) {
                $other->isDefault = false;
                $other->updatedAt = Dates::now();
                $this->queues->save($other);
            }
        }
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_mail_account', 'manage')
            : ($ctx->isMasterAdmin() || $ctx->can('core:admin.mail'));
        if ($allowed && $ctx->can('core:delegated.mail') && !$ctx->isMasterAdmin() && !$ctx->tenantCan('core:admin.mail')) {
            $allowed = CorePolicies::hasDelegatedArea($ctx, 'mail', 'core:delegated.mail');
        }
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to manage mail queues.');
        }
    }

    private function validName(array $input, ?MailQueueDTO $existing, array &$errors): string
    {
        $name = Input::has($input, 'name') || $existing === null
            ? trim(Input::str($input, 'name', '') ?? '')
            : $existing->name;
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors['name'] = 'Queue name must be between 2 and 100 characters.';
        }
        return $name;
    }

    private function validEmail(AuthContextDTO $ctx, array $input, ?MailQueueDTO $existing, array &$errors): string
    {
        $email = Input::has($input, 'email') || $existing === null
            ? strtolower(trim(Input::str($input, 'email', '') ?? ''))
            : $existing->email;
        if (Input::isEmail($email) === false) {
            $errors['email'] = 'Enter a valid mailbox email address.';
            return $email;
        }
        $owner = $this->queues->findByEmail($ctx->tenant->id, $email);
        if ($owner !== null && $owner->id !== $existing?->id) {
            $errors['email'] = 'This mailbox is already associated with another queue in this tenant.';
        }
        return $email;
    }
}
