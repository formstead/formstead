<?php
declare(strict_types=1);

namespace Formstead;

const EXPORT_SUBMISSIONS_LIMIT = 1000;
const EXPORT_BYTES_LIMIT = 16 * 1024 * 1024;

function exportInbox(\PDO $pdo, string $form, string $from, string $to, string $language): never
{
    $formId = filter_var($form, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($formId === false) {
        throw new \InvalidArgumentException(translate($language, 'error.export_form'));
    }
    $start = exportDate($from, $language);
    $end = exportDate($to, $language);
    if ($start > $end) {
        throw new \InvalidArgumentException(translate($language, 'error.export_range'));
    }
    formRecord($pdo, $formId, $language);

    // Keep the bounded export private and check its size before sending any headers.
    $stream = fopen('php://memory', 'w+b');
    if ($stream === false) {
        throw new \RuntimeException('Nie można otworzyć tymczasowego pliku eksportu.');
    }
    try {
        writeInboxExport($pdo, $stream, $formId, $start, $end->modify('+1 day'), $language);
        if (!rewind($stream)) {
            throw new \RuntimeException('Nie można odczytać tymczasowego pliku eksportu.');
        }
        session_write_close();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="formstead-zgloszenia-' . $formId . '-' . $from . '-' . $to . '.csv"');
        fpassthru($stream);
    } finally {
        fclose($stream);
    }
    exit;
}

function exportDate(string $value, string $language): \DateTimeImmutable
{
    if (!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value) || $value < '1000-01-01' || $value > '9999-12-30') {
        throw new \InvalidArgumentException(translate($language, 'error.export_date_format'));
    }
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
    if ($date === false || $date->format('Y-m-d') !== $value) {
        throw new \InvalidArgumentException(translate($language, 'error.export_date_invalid'));
    }
    return $date;
}

function writeInboxExport(\PDO $pdo, $stream, int $formId, \DateTimeImmutable $start, \DateTimeImmutable $end, string $language): void
{
    if (fwrite($stream, "\xEF\xBB\xBF") !== 3) {
        throw new \RuntimeException('Nie można zapisać eksportu CSV.');
    }
    writeExportRow($stream, ['ID zgłoszenia', 'Otrzymano (UTC)', 'Rewizja formularza',
        'Nazwa pola', 'Etykieta pola', 'Wartość', 'Stan pola'], $language);
    $limit = EXPORT_SUBMISSIONS_LIMIT + 1;
    $pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, false);
    try {
        $statement = $pdo->prepare("SELECT id, created_at, form_revision, fields_snapshot, values_json FROM fs_submissions
            WHERE form_id = ? AND created_at >= ? AND created_at < ? ORDER BY id LIMIT $limit");
        $statement->execute([$formId, $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')]);
        $count = 0;
        while ($submission = $statement->fetch()) {
            if (++$count > EXPORT_SUBMISSIONS_LIMIT) {
                throw new \InvalidArgumentException(translate($language, 'error.export_row_limit'));
            }
            $metadata = [$submission['id'], $submission['created_at'], $submission['form_revision']];
            $fields = inboxFields($submission);
            if ($fields === []) {
                writeExportRow($stream, [...$metadata, '', '', '', 'Brak pól'], $language);
            }
            foreach ($fields as $field) {
                writeExportRow($stream, [
                    ...$metadata,
                    exportCell($field['name']),
                    exportCell($field['label']),
                    exportCell($field['value'] ?? ''),
                    $field['value'] === null ? 'Pominięte' : 'Przesłane',
                ], $language);
            }
        }
    } finally {
        unset($statement);
        $pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, true);
    }
}

function writeExportRow($stream, array $cells, string $language): void
{
    $bytes = fputcsv($stream, $cells, ';', '"', '', "\r\n");
    if ($bytes === false) {
        throw new \RuntimeException('Nie można zapisać eksportu CSV.');
    }
    if (ftell($stream) > EXPORT_BYTES_LIMIT) {
        throw new \InvalidArgumentException(translate($language, 'error.export_size_limit'));
    }
}

function exportCell(string $value): string
{
    // Include Unicode spaces, invisible format characters and fullwidth operators.
    return preg_match('/\A[\p{Z}\p{Cf}]*[\p{Cc}=+\-@＝＋－＠]/u', $value) === 1 ? 'Tekst: ' . $value : $value;
}
