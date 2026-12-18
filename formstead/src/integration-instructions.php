<?php
declare(strict_types=1);

namespace Formstead;

function integrationInstructions(
    string $language,
    string $formLanguage,
    string $endpoint,
    int $revision,
    bool $active,
    array $origins,
    array $fields,
): string {
    $configuration = [
        'formsteadVersion' => VERSION,
        'revision' => $revision,
        'active' => $active,
        'language' => $formLanguage,
        'endpoint' => $endpoint,
        'allowedOrigins' => $origins,
        'fields' => array_map(publicFormField(...), $fields),
    ];
    $json = json_encode($configuration, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT
        | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
    // Keep backticks in labels from introducing Markdown fences.
    $json = str_replace('`', '\u0060', $json);

    return implode("\n\n", [
        translate($language, 'integration.ai_task'),
        translate($language, 'integration.ai_data'),
        "```json\n" . $json . "\n```",
        translate($language, 'integration.ai_request'),
        translate($language, 'integration.ai_retry'),
        translate($language, 'integration.ai_response'),
        translate($language, 'integration.ai_test'),
        translate($language, $active ? 'integration.ai_active' : 'integration.ai_inactive'),
        translate($language, 'integration.ai_docs') . ' https://formstead.dev/docs/api.md',
    ]);
}
