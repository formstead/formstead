<?php
declare(strict_types=1);

namespace Formstead;

// Included only in the update package for the original 0.1.0 engine.
function migrate(\PDO $pdo, array $configuration): void
{
    requireCurrentSchema($pdo, $configuration);
    $record = file_get_contents(STORAGE . '/update-state.json');
    $job = json_decode($record, true, 64, JSON_THROW_ON_ERROR);
    $jobId = $job['job'] ?? '';
    $originalHash = '@ORIGINAL_UPDATER_HASH@';
    if (!is_string($jobId) || !preg_match('/\A[0-9a-f]{24}\z/', $jobId)
        || ($job['engine'] ?? null) !== 1
        || ($job['files']['formstead/updater.php']['hash'] ?? null) !== $originalHash) {
        throw new \RuntimeException('The updater transition requires its original update job.');
    }
    $directory = STORAGE . '/updates/' . $jobId;
    $journal = $directory . '/job.json';
    if (!is_file($journal) || file_get_contents($journal) !== $record) {
        throw new \RuntimeException('The update marker and job record differ.');
    }
    $path = \FormsteadUpdate\target('formstead/updater.php');
    $currentHash = hash_file('sha256', $path);
    $nextHash = '@NEW_UPDATER_HASH@';
    if ($currentHash === $nextHash) {
        return; // A previous attempt already installed the engine.
    }
    $contents = base64_decode('@NEW_UPDATER_BASE64@', true);
    if ($currentHash !== $originalHash || $contents === false || hash('sha256', $contents) !== $nextHash) {
        throw new \RuntimeException('The updater files do not match the transition package.');
    }

    $checksums = [];
    foreach ($job['files'] as $name => $file) {
        if ($file['existed']) {
            \FormsteadUpdate\target($name);
            $backup = $directory . '/backup/' . $name;
            $hash = is_file($backup) ? hash_file('sha256', $backup) : false;
            if ($hash === false) {
                throw new \RuntimeException('The updater transition requires completed backups.');
            }
            $checksums[$name] = $hash;
        }
    }
    if (!is_file($directory . '/database.sql') || ($checksums['formstead/updater.php'] ?? null) !== $originalHash) {
        throw new \RuntimeException('The updater transition requires completed backups.');
    }
    $ledger = $directory . '/backup-checksums.json';
    $encoded = json_encode($checksums, JSON_THROW_ON_ERROR);
    if (is_file($ledger) && file_get_contents($ledger) !== $encoded) {
        throw new \RuntimeException('A backup changed after preparing the updater transition.');
    }
    // The original updater has staged the ZIP, taken its backups and still holds the installation lock.
    \FormsteadUpdate\writeFile($ledger, $encoded);
    \FormsteadUpdate\writeFile($path, $contents, 0644);
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($path, true);
    }
}
