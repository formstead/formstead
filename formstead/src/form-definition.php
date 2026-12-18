<?php
declare(strict_types=1);

namespace Formstead;

const DEFINITION_MAX_BYTES = 48 * 1024;

function exportFormDefinition(array $record): never
{
    $json = json_encode([
        'schemaVersion' => 1,
        'name' => formText($record['name']),
        'language' => $record['embed_language'],
        'allowedOrigins' => json_decode($record['allowed_origins'], true, 32, JSON_THROW_ON_ERROR),
        'fields' => array_map(static function (array $field): array {
            $field['label'] = formText($field['label']);
            return publicFormField($field);
        }, json_decode($record['definition'], true, 32, JSON_THROW_ON_ERROR)),
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="formstead.json"');
    header('Cache-Control: no-store');
    exit($json . "\n");
}

function definitionInput(string $language): string
{
    $text = $_POST['definition'] ?? '';
    $file = $_FILES['definition_file'] ?? null;
    $hasFile = $file !== null && $file['error'] !== UPLOAD_ERR_NO_FILE;
    if (array_diff(array_keys($_FILES), ['definition_file']) !== [] || !is_string($text)
        || (trim($text) !== '') === $hasFile) {
        throw new \InvalidArgumentException(translate($language, 'definition.source'));
    }
    if ($hasFile) {
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new \InvalidArgumentException(translate($language, 'definition.upload'));
        }
        $text = file_get_contents($file['tmp_name'], false, null, 0, DEFINITION_MAX_BYTES + 1);
        if ($text === false) {
            throw new \InvalidArgumentException(translate($language, 'definition.upload'));
        }
    }
    if (strlen($text) > DEFINITION_MAX_BYTES) {
        http_response_code(413);
        throw new \InvalidArgumentException(translate($language, 'definition.size'));
    }
    return $text;
}

function definitionError(string $language, string $path, string $reason = ''): never
{
    throw new \InvalidArgumentException($path . ' — ' . ($reason ?: translate($language, 'definition.invalid')));
}

function definitionObject(mixed $value, array $keys, string $path, string $language): void
{
    if (!$value instanceof \stdClass) {
        definitionError($language, $path);
    }
    foreach ($keys as $key) {
        if (!property_exists($value, $key)) {
            definitionError($language, $path . '.' . $key);
        }
    }
    if (count(get_object_vars($value)) !== count($keys)) {
        definitionError($language, $path, translate($language, 'definition.extra'));
    }
}

function definitionDraft(string $text, string $language): array
{
    try {
        $data = json_decode($text, false, 8, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        throw new \InvalidArgumentException(translate($language, 'definition.json'));
    }
    definitionObject($data, ['schemaVersion', 'name', 'language', 'allowedOrigins', 'fields'], '$', $language);
    if ($data->schemaVersion !== 1) {
        definitionError($language, 'schemaVersion', translate($language, 'definition.version'));
    }
    if (!is_string($data->name)) {
        definitionError($language, 'name');
    }
    if ($data->language !== null && supportedLanguage($data->language) === null) {
        definitionError($language, 'language');
    }
    foreach (['allowedOrigins', 'fields'] as $key) {
        if (!is_array($data->$key) || count($data->$key) < 1 || count($data->$key) > 20) {
            definitionError($language, $key, translate($language, 'definition.count'));
        }
    }

    $origins = [];
    foreach ($data->allowedOrigins as $index => $origin) {
        if (!is_string($origin)) {
            definitionError($language, "allowedOrigins[$index]");
        }
        try {
            $origins[] = normalizedOrigin($origin, $language);
        } catch (\InvalidArgumentException $error) {
            definitionError($language, "allowedOrigins[$index]", $error->getMessage());
        }
    }

    $fields = [];
    $names = [];
    foreach ($data->fields as $index => $field) {
        $path = "fields[$index]";
        definitionObject($field, ['name', 'label', 'type', 'required', 'maxLength'], $path, $language);
        if (!is_string($field->name) || !preg_match(FIELD_NAME_PATTERN, $field->name) || isset($names[$field->name])) {
            definitionError($language, "$path.name", translate($language, 'error.form_field_name', $index + 1));
        }
        $names[$field->name] = true;
        if (!is_string($field->label)) {
            definitionError($language, "$path.label", translate($language, 'error.form_field_label', $index + 1));
        }
        if (!in_array($field->type, FIELD_TYPES, true)) {
            definitionError($language, "$path.type");
        }
        if (!is_bool($field->required)) {
            definitionError($language, "$path.required");
        }
        if (!is_int($field->maxLength) || $field->maxLength < 1 || $field->maxLength > 10000) {
            definitionError($language, "$path.maxLength", translate($language, 'error.form_field_options', $index + 1));
        }
        $fields[] = [
            'name' => $field->name,
            'label' => $field->label,
            'type' => $field->type,
            'required' => $field->required ? '1' : '',
            'max_length' => (string) $field->maxLength,
        ];
    }

    $validated = validatedForm([
        'name' => $data->name,
        'active' => '0',
        'origins' => implode("\n", $origins),
        'embed_language' => $data->language ?? '',
        'fields' => $fields,
    ], $language);
    return formDraft($validated + ['revision' => 0]);
}
