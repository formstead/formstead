<?php
declare(strict_types=1);

namespace Formstead;

require_once __DIR__ . '/notifications.php';

function inboxUrl(int $page, int $formId, int $submissionId = 0): string
{
    $query = ['view' => 'inbox'];
    if ($formId > 0) {
        $query['form'] = $formId;
    }
    if ($page > 1) {
        $query['page'] = $page;
    }
    if ($submissionId > 0) {
        $query['id'] = $submissionId;
    }
    return '/?' . http_build_query($query);
}

function inboxPage(\PDO $pdo, int $page, string $language): array
{
    $formId = filter_var($_GET['form'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $id = filter_var($_GET['id'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($id === false || $formId === false) {
        http_response_code(404);
        throw new \InvalidArgumentException(translate($language, 'error.inbox_invalid'));
    }

    $base = ['page' => $page, 'formId' => $formId];
    if ($id > 0) {
        $submission = inboxSubmission($pdo, $id, $language);
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            changeInboxSubmission($pdo, $id, $page, $formId, $language);
        }
        return $base + ['submission' => $submission, 'confirmDelete' => ($_GET['confirm'] ?? '') === 'delete'];
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        http_response_code(404);
        throw new \InvalidArgumentException(translate($language, 'error.inbox_select'));
    }

    $forms = $pdo->query('SELECT id, name FROM fs_forms ORDER BY name, id')->fetchAll();
    $sql = 'SELECT s.id, s.created_at, s.read_at, f.name AS form_name
        FROM fs_submissions s LEFT JOIN fs_forms f ON f.id = s.form_id';
    if ($formId > 0) {
        $sql .= ' WHERE s.form_id = :form';
    }
    $statement = $pdo->prepare($sql . ' ORDER BY s.id DESC LIMIT 26 OFFSET :offset');
    $statement->bindValue(':offset', ($page - 1) * 25, \PDO::PARAM_INT);
    if ($formId > 0) {
        $statement->bindValue(':form', $formId, \PDO::PARAM_INT);
    }
    $statement->execute();
    $rows = $statement->fetchAll();
    $deleted = !empty($_SESSION['inbox_deleted']);
    unset($_SESSION['inbox_deleted']);
    return $base + ['forms' => $forms, 'rows' => $rows, 'deleted' => $deleted];
}

function inboxSubmission(\PDO $pdo, int $id, string $language): array
{
    $statement = $pdo->prepare('SELECT s.*, f.name AS form_name, j.status AS notification_status,
            j.attempts AS notification_attempts, j.available_at AS notification_available_at,
            j.finished_at AS notification_finished_at, j.last_error AS notification_error
        FROM fs_submissions s LEFT JOIN fs_forms f ON f.id = s.form_id
        LEFT JOIN fs_notification_jobs j ON j.submission_id = s.id WHERE s.id = ?');
    $statement->execute([$id]);
    $submission = $statement->fetch();
    if (!$submission) {
        http_response_code(404);
        throw new \InvalidArgumentException(translate($language, 'error.inbox_not_found'));
    }
    return $submission;
}

function changeInboxSubmission(\PDO $pdo, int $id, int $page, int $formId, string $language): never
{
    $action = post('action');
    switch ($action) {
        case 'mark_read':
            $statement = $pdo->prepare('UPDATE fs_submissions SET read_at = COALESCE(read_at, UTC_TIMESTAMP()) WHERE id = ?');
            $statement->execute([$id]);
            break;
        case 'delete_submission':
            $statement = $pdo->prepare('DELETE FROM fs_submissions WHERE id = ?');
            $statement->execute([$id]);
            $_SESSION['inbox_deleted'] = true;
            $id = 0;
            break;
        case 'retry_notification':
            if (!retryFailedNotification($pdo, $id)) {
                http_response_code(409);
                throw new \InvalidArgumentException(translate($language, 'error.inbox_notification_changed'));
            }
            break;
        default:
            throw new \InvalidArgumentException(translate($language, 'error.inbox_action'));
    }
    header('Location: ' . inboxUrl($page, $formId, $id), true, 303);
    exit;
}

function inboxFields(array $submission): array
{
    $snapshot = json_decode($submission['fields_snapshot'], true, 32, JSON_THROW_ON_ERROR);
    $values = json_decode($submission['values_json'], true, 32, JSON_THROW_ON_ERROR);
    $fields = [];
    foreach ($snapshot as $field) {
        if (isset($field['name'], $field['label'])) {
            $fields[] = ['name' => $field['name'], 'label' => $field['label'], 'value' => $values[$field['name']] ?? null];
            unset($values[$field['name']]);
        }
    }
    foreach ($values as $name => $value) {
        $fields[] = ['name' => (string) $name, 'label' => (string) $name, 'value' => $value];
    }
    return $fields;
}
