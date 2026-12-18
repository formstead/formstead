<?php
declare(strict_types=1);

namespace Formstead;

const FIELD_NAME_PATTERN = '/\A[a-z][a-z0-9_]{0,63}\z/';
const FIELD_TYPES = ['text', 'email', 'textarea'];

function publicFormField(array $field): array
{
    return [
        'name' => $field['name'],
        'label' => $field['label'],
        'type' => $field['type'],
        'required' => $field['required'],
        'maxLength' => $field['max_length'],
    ];
}

function defaultForm(string $language): array
{
    return ['name' => '', 'active' => '1', 'origins' => '', 'revision' => '0', 'notification_recipient' => '', 'embed_language' => '', 'fields' => [
        ['name' => 'name', 'label' => translate($language, 'forms.default_name'), 'type' => 'text', 'required' => '1', 'max_length' => '200'],
        ['name' => 'email', 'label' => translate($language, 'account.email'), 'type' => 'email', 'required' => '1', 'max_length' => '254'],
        ['name' => 'message', 'label' => translate($language, 'forms.default_message'), 'type' => 'textarea', 'required' => '1', 'max_length' => '5000'],
    ]];
}

function formInput(string $language, string $tab, array $draft): array
{
    if ($tab === 'fields') {
        $input = $draft;
        $input['revision'] = post('revision');
    } else {
        $input = ['name' => post('name'), 'active' => post('active'), 'origins' => post('origins'), 'revision' => post('revision')];
        $embedLanguage = $_POST['embed_language'] ?? $draft['embed_language'];
        if ($embedLanguage !== '' && supportedLanguage($embedLanguage) === null) {
            throw new \InvalidArgumentException(translate($language, 'error.language'));
        }
        $input['embed_language'] = $embedLanguage;
        if (array_key_exists('notification_recipient', $_POST)) {
            if (!is_string($_POST['notification_recipient'])) {
                throw new \InvalidArgumentException(translate($language, 'error.form_recipient_single'));
            }
            $input['notification_recipient'] = $_POST['notification_recipient'];
        }
        if ($tab === 'settings') {
            $input['fields'] = $draft['fields'];
            return $input;
        }
    }
    $input['fields'] = [];
    $fields = $_POST['fields'] ?? [];
    if (!is_array($fields) || !array_is_list($fields) || count($fields) > 20) {
        throw new \InvalidArgumentException(translate($language, 'error.form_field_count'));
    }
    foreach ($fields as $field) {
        if (!is_array($field)) {
            throw new \InvalidArgumentException(translate($language, 'error.form_field_definition'));
        }
        $row = [];
        foreach (['name', 'label', 'type', 'required', 'max_length'] as $key) {
            if (!is_string($field[$key] ?? '')) {
                throw new \InvalidArgumentException(translate($language, 'error.form_field_text'));
            }
            $row[$key] = $field[$key] ?? '';
        }
        $input['fields'][] = $row;
    }
    return $input;
}

function formText(string $value): string
{
    return trim(str_replace(["\r\n", "\r", "\n", "\0"], ' ', $value));
}

function normalizedOrigin(string $origin, string $language = DEFAULT_LANGUAGE): string
{
    // parse_url() can reinterpret a malformed port such as :80foo as :80.
    if (!preg_match('~\Ahttps?://(?:\[[a-f0-9:.]+\]|[a-z0-9.-]+)(?::[0-9]{1,5})?\z~i', $origin)) {
        throw new \InvalidArgumentException(translate($language, 'error.origin_path'));
    }
    $parts = parse_url($origin);
    if ($parts === false || !isset($parts['scheme'], $parts['host'])
        || array_diff(array_keys($parts), ['scheme', 'host', 'port']) !== []) {
        throw new \InvalidArgumentException(translate($language, 'error.origin_path'));
    }
    $scheme = strtolower($parts['scheme']);
    $host = strtolower($parts['host']);
    $ip = trim($host, '[]');
    if ((!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) && !filter_var($ip, FILTER_VALIDATE_IP))
        || !in_array($scheme, ['https', 'http'], true)
        || ($scheme === 'http' && !in_array($host, ['localhost', '127.0.0.1', '[::1]'], true))) {
        throw new \InvalidArgumentException(translate($language, 'error.origin_scheme'));
    }
    $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
    if ($port < 1 || $port > 65535) {
        throw new \InvalidArgumentException(translate($language, 'error.origin_port'));
    }
    $suffix = $port === ($scheme === 'https' ? 443 : 80) ? '' : ':' . $port;
    return $scheme . '://' . $host . $suffix;
}

function validatedForm(array $input, string $language): array
{
    $name = formText($input['name']);
    if (!mb_check_encoding($name, 'UTF-8') || mb_strlen($name, 'UTF-8') < 1 || mb_strlen($name, 'UTF-8') > 200) {
        throw new \InvalidArgumentException(translate($language, 'error.form_name'));
    }
    if (!in_array($input['active'], ['0', '1'], true)) {
        throw new \InvalidArgumentException(translate($language, 'error.form_active'));
    }
    $recipient = trim($input['notification_recipient'] ?? '', " \t");
    if ($recipient !== '' && (strlen($recipient) > 254 || !filter_var($recipient, FILTER_VALIDATE_EMAIL))) {
        throw new \InvalidArgumentException(translate($language, 'error.form_recipient_invalid'));
    }
    $origins = [];
    foreach (preg_split('/\R/', trim($input['origins'])) as $line) {
        if (trim($line) !== '') {
            $origins[] = normalizedOrigin(trim($line), $language);
        }
    }
    $origins = array_values(array_unique($origins));
    if (count($origins) < 1 || count($origins) > 20) {
        throw new \InvalidArgumentException(translate($language, 'error.form_origins'));
    }
    if (count($input['fields']) < 1 || count($input['fields']) > 20) {
        throw new \InvalidArgumentException(translate($language, 'error.form_fields_missing'));
    }
    $fields = [];
    $names = [];
    foreach ($input['fields'] as $index => $field) {
        $technicalName = trim($field['name']);
        $label = formText($field['label']);
        $number = $index + 1;
        if (!preg_match(FIELD_NAME_PATTERN, $technicalName) || isset($names[$technicalName])) {
            throw new \InvalidArgumentException(translate($language, 'error.form_field_name', $number));
        }
        if (!mb_check_encoding($label, 'UTF-8') || mb_strlen($label, 'UTF-8') < 1 || mb_strlen($label, 'UTF-8') > 120) {
            throw new \InvalidArgumentException(translate($language, 'error.form_field_label', $number));
        }
        $limit = filter_var($field['max_length'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        if (!$limit || !in_array($field['type'], FIELD_TYPES, true)
            || !in_array($field['required'], ['', '1'], true)) {
            throw new \InvalidArgumentException(translate($language, 'error.form_field_options', $number));
        }
        $names[$technicalName] = true;
        $fields[] = ['name' => $technicalName, 'label' => $label, 'type' => $field['type'], 'required' => $field['required'] === '1', 'max_length' => $limit];
    }
    return [
        'name' => $name,
        'active' => (int) $input['active'],
        'definition' => json_encode($fields, JSON_THROW_ON_ERROR),
        'allowed_origins' => json_encode($origins, JSON_THROW_ON_ERROR),
        'notification_recipient' => $recipient === '' ? null : $recipient,
        'embed_language' => supportedLanguage($input['embed_language']),
    ];
}

function formRecord(\PDO $pdo, int $id, string $language): array
{
    $statement = $pdo->prepare('SELECT * FROM fs_forms WHERE id = ?');
    $statement->execute([$id]);
    $record = $statement->fetch();
    if (!$record) {
        http_response_code(404);
        throw new \InvalidArgumentException(translate($language, 'error.form_not_found'));
    }
    return $record;
}

function formDraft(array $record): array
{
    $fields = json_decode($record['definition'], true, 32, JSON_THROW_ON_ERROR);
    foreach ($fields as &$field) {
        $field['required'] = $field['required'] ? '1' : '';
        $field['max_length'] = (string) $field['max_length'];
    }
    return ['name' => $record['name'], 'active' => (string) $record['active'], 'revision' => (string) $record['revision'],
        'origins' => implode("\n", json_decode($record['allowed_origins'], true, 32, JSON_THROW_ON_ERROR)),
        'notification_recipient' => $record['notification_recipient'] ?? '',
        'embed_language' => supportedLanguage($record['embed_language']) ?? '', 'fields' => $fields];
}

function saveForm(\PDO $pdo, int $id, array $input, string $language): int
{
    $form = validatedForm($input, $language);
    if ($id === 0) {
        $statement = $pdo->prepare('INSERT INTO fs_forms (public_id, name, active, definition, allowed_origins, notification_recipient, embed_language, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
        executeWithNewPublicId($statement, array_values($form));
        return (int) $pdo->lastInsertId();
    }
    $revision = filter_var($input['revision'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$revision) {
        throw new \InvalidArgumentException(translate($language, 'error.form_revision'));
    }
    $statement = $pdo->prepare('UPDATE fs_forms SET name = ?, active = ?, definition = ?, allowed_origins = ?,
        notification_recipient = ?, embed_language = ?, revision = revision + 1, updated_at = UTC_TIMESTAMP() WHERE id = ? AND revision = ?');
    $statement->execute([...array_values($form), $id, $revision]);
    if ($statement->rowCount() !== 1) {
        http_response_code(409);
        throw new \InvalidArgumentException(translate($language, 'error.form_conflict'));
    }
    return $id;
}
