<?php
declare(strict_types=1);

namespace Formstead;

require_once __DIR__ . '/notifications.php';

final class SubmissionError extends \RuntimeException
{
    public function __construct(int $status, public readonly string $errorCode, ?string $messageKey = null, public readonly array $details = [])
    {
        parent::__construct($messageKey ?? 'submission.' . $errorCode, $status);
    }
}

function submissionResponse(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

function serveSubmission(string $publicId): never
{
    header('Content-Type: application/json; charset=UTF-8');
    $language = DEFAULT_LANGUAGE;
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    header($method === 'OPTIONS'
        ? 'Vary: Origin, Access-Control-Request-Method, Access-Control-Request-Headers'
        : 'Vary: Origin');

    try {
        if (!secureConnection() && !localConnection()) {
            throw new SubmissionError(403, 'https_required');
        }
        $configuration = configuration();
        $language = installationLanguage($configuration);
        if (!preg_match('/\A[' . PUBLIC_ID_ALPHABET . ']{8}\z/', $publicId)) {
            throw new SubmissionError(404, 'form_not_found');
        }

        if ($configuration === null || !privateDirectory() || !extension_loaded('mbstring')) {
            throw new SchemaException('Instalacja jest niedostępna.');
        }
        $pdo = database($configuration);
        requireCurrentSchema($pdo, $configuration);

        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $form = submissionForm($pdo, $publicId, $origin, $language);
        if ($method === 'OPTIONS') {
            header('Content-Language: ' . $language);
            submissionPreflight();
        }
        if ($method !== 'POST') {
            header('Allow: POST, OPTIONS');
            throw new SubmissionError(405, 'method_not_allowed');
        }

        countSubmissionAttempt($pdo, (int) $form['id'], $configuration['installation_id']);
        [$key, $fields, $website] = submissionPayload();
        $language = installationLanguage($configuration);
        $receipt = saveSubmission($pdo, $publicId, $origin, $key, $fields, $website, $language);
        header('Content-Language: ' . $language);
        submissionResponse(201, ['ok' => true, 'receipt' => $receipt]);
    } catch (SubmissionError $error) {
        header('Content-Language: ' . $language);
        submissionResponse($error->getCode(), [
            'ok' => false,
            'code' => $error->errorCode,
            'message' => translate($language, $error->getMessage()),
            ...$error->details,
        ]);
    } catch (\Throwable $error) {
        header('Content-Language: ' . $language);
        submissionResponse(503, [
            'ok' => false,
            'code' => 'unavailable',
            'message' => translate($language, 'submission.unavailable'),
            'reference' => reportFailure($error),
        ]);
    }
}

function submissionForm(\PDO $pdo, string $publicId, string $origin, string &$language, bool $lock = false): array
{
    $sql = 'SELECT id, active, revision, definition, allowed_origins, embed_language FROM fs_forms WHERE public_id = ?';
    $statement = $pdo->prepare($lock ? $sql . ' FOR UPDATE' : $sql);
    $statement->execute([$publicId]);
    $form = $statement->fetch();
    $allowed = $form && in_array($origin, json_decode($form['allowed_origins'], true, 32, JSON_THROW_ON_ERROR), true);
    if ($allowed) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Expose-Headers: Retry-After');
    } else {
        header_remove('Access-Control-Allow-Origin');
        header_remove('Access-Control-Expose-Headers');
    }
    if (!$form || (int) $form['active'] !== 1) {
        throw new SubmissionError(404, 'form_not_found');
    }
    $language = supportedLanguage($form['embed_language']) ?? $language;
    if (!$allowed) {
        throw new SubmissionError(403, 'origin_not_allowed');
    }
    return $form;
}

function submissionPreflight(): never
{
    $headers = $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] ?? '';
    $requested = $headers === '' ? [] : array_map(
        static fn (string $header): string => strtolower(trim($header)),
        explode(',', $headers),
    );
    if (($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'] ?? '') !== 'POST'
        || array_diff($requested, ['content-type', 'idempotency-key']) !== []) {
        throw new SubmissionError(400, 'invalid_preflight');
    }
    header('Access-Control-Allow-Methods: POST');
    header('Access-Control-Allow-Headers: Content-Type, Idempotency-Key');
    http_response_code(204);
    exit;
}

function submissionPayload(): array
{
    $type = explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0];
    if (strtolower(trim($type)) !== 'application/json') {
        throw new SubmissionError(415, 'unsupported_content_type');
    }
    $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
    if (!preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $key)) {
        throw new SubmissionError(400, 'invalid_idempotency_key');
    }

    $limit = 65536;
    $body = file_get_contents('php://input', false, null, 0, $limit + 1);
    if ($body === false) {
        throw new \RuntimeException('Nie można odczytać żądania.');
    }
    if (strlen($body) > $limit) {
        throw new SubmissionError(413, 'payload_too_large');
    }

    try {
        $data = json_decode($body, false, 8, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        throw new SubmissionError(400, 'invalid_json');
    }
    if (!$data instanceof \stdClass || !(($data->fields ?? null) instanceof \stdClass)
        || (property_exists($data, 'website') && !is_string($data->website))
        || array_diff(array_keys(get_object_vars($data)), ['fields', 'website']) !== []) {
        throw new SubmissionError(400, 'invalid_payload');
    }
    $fields = get_object_vars($data->fields);
    foreach ($fields as $value) {
        if (!is_string($value)) {
            throw new SubmissionError(400, 'invalid_payload', 'submission.fields_must_be_text');
        }
    }
    return [$key, $fields, $data->website ?? ''];
}

function countSubmissionAttempt(\PDO $pdo, int $formId, string $installationId): void
{
    $window = intdiv(time(), 60) * 60;
    $expires = gmdate('Y-m-d H:i:s', $window + 60);
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $buckets = [
        hash_hmac('sha256', "submission:$formId:$window:ip:$ip", $installationId) => 10,
        hash_hmac('sha256', "submission:$formId:$window:all", $installationId) => 100,
    ];

    $pdo->beginTransaction();
    try {
        $increment = $pdo->prepare('INSERT INTO fs_submission_limits (bucket, attempts, window_started, expires_at)
            VALUES (?, 1, ?, ?) ON DUPLICATE KEY UPDATE attempts = LEAST(attempts + 1, 101)');
        $read = $pdo->prepare('SELECT attempts FROM fs_submission_limits WHERE bucket = ?');
        $limited = false;
        foreach ($buckets as $bucket => $limit) {
            $increment->execute([$bucket, $window, $expires]);
            $read->execute([$bucket]);
            $limited = (int) $read->fetchColumn() > $limit || $limited;
            $read->closeCursor();
        }
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    if ($limited) {
        header('Retry-After: ' . max(1, $window + 60 - time()));
        throw new SubmissionError(429, 'rate_limited');
    }
}

function validateSubmissionFields(array $fields, array $definition, string $language): void
{
    $errors = [];
    foreach ($definition as $field) {
        $name = $field['name'];
        $value = $fields[$name] ?? '';
        if (preg_match('/\A\s*\z/u', $value) && $field['required']) {
            $errors[$name] = translate($language, 'submission.field_required');
        } elseif (mb_strlen($value, 'UTF-8') > $field['max_length']) {
            $errors[$name] = translate($language, 'submission.field_too_long', $field['max_length']);
        } elseif ($field['type'] === 'email' && trim($value) !== '' && !filter_var(trim($value), FILTER_VALIDATE_EMAIL)) {
            $errors[$name] = translate($language, 'submission.field_invalid_email');
        }
    }
    $unknown = array_diff(array_keys($fields), array_column($definition, 'name')) !== [];
    if ($errors !== [] || $unknown) {
        throw new SubmissionError(422, 'validation_failed',
            $unknown ? 'submission.unknown_field' : null,
            ['errors' => (object) $errors]);
    }
}

function saveSubmission(\PDO $pdo, string $publicId, string $origin, string $key, array $fields, string $website, string &$language): string
{
    ksort($fields, SORT_STRING);
    $values = json_encode((object) $fields, JSON_THROW_ON_ERROR);
    $hash = hash('sha256', $values);
    $pdo->beginTransaction();
    try {
        $form = submissionForm($pdo, $publicId, $origin, $language, true);
        $marker = STORAGE . '/update-state.json';
        clearstatcache(true, $marker);
        if (is_file($marker)) {
            header('Retry-After: 60');
            throw new SubmissionError(503, 'unavailable');
        }
        if ($website !== '') {
            return bin2hex(random_bytes(16));
        }
        $read = $pdo->prepare('SELECT payload_hash, receipt FROM fs_submission_keys
            WHERE form_id = ? AND request_key = ? AND expires_at > UTC_TIMESTAMP() FOR UPDATE');
        $read->execute([$form['id'], $key]);
        $previous = $read->fetch();
        if ($previous) {
            if (!hash_equals($previous['payload_hash'], $hash)) {
                throw new SubmissionError(409, 'idempotency_conflict');
            }
            return $previous['receipt'];
        }

        $definition = json_decode($form['definition'], true, 32, JSON_THROW_ON_ERROR);
        validateSubmissionFields($fields, $definition, $language);
        $receipt = bin2hex(random_bytes(16));
        $insert = $pdo->prepare('INSERT INTO fs_submissions (form_id, receipt, values_json, fields_snapshot, form_revision, created_at)
            VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())');
        $insert->execute([$form['id'], $receipt, $values, $form['definition'], $form['revision']]);
        $submissionId = $pdo->lastInsertId();
        $remember = $pdo->prepare('INSERT INTO fs_submission_keys (form_id, request_key, payload_hash, receipt, expires_at)
            VALUES (?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL 24 HOUR)
            ON DUPLICATE KEY UPDATE payload_hash = VALUES(payload_hash), receipt = VALUES(receipt), expires_at = VALUES(expires_at)');
        $remember->execute([$form['id'], $key, $hash, $receipt]);
        if (notificationsEnabled()) {
            $enqueue = $pdo->prepare("INSERT INTO fs_notification_jobs (submission_id, status, attempts, available_at)
                VALUES (?, 'pending', 0, UTC_TIMESTAMP())");
            $enqueue->execute([$submissionId]);
        }
        $pdo->commit();
        return $receipt;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

function pruneSubmissionState(\PDO $pdo, string $databaseName): array
{
    $lockName = 'formstead-submissions-' . substr(hash('sha256', $databaseName), 0, 40);
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$lockName]);
    if ((int) $lock->fetchColumn() !== 1) {
        throw new SchemaException('Inne czyszczenie zgłoszeń już trwa.');
    }
    try {
        return [
            'expired_keys_removed' => $pdo->exec('DELETE FROM fs_submission_keys
                WHERE expires_at <= UTC_TIMESTAMP() ORDER BY expires_at LIMIT 1000'),
            'expired_limits_removed' => $pdo->exec('DELETE FROM fs_submission_limits
                WHERE expires_at <= UTC_TIMESTAMP() ORDER BY expires_at LIMIT 1000'),
        ];
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }
}
