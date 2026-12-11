<?php
declare(strict_types=1);

namespace Formstead;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

require_once ROOT . '/vendor/phpmailer/src/Exception.php';
require_once ROOT . '/vendor/phpmailer/src/PHPMailer.php';
require_once ROOT . '/vendor/phpmailer/src/SMTP.php';

final class NotificationSmtp extends SMTP
{
    public int $failureCode = 0;
    public bool $deliveryUncertain = false;

    public function __construct(private readonly int $deadline)
    {
    }

    protected function get_lines()
    {
        $secondsLeft = intdiv($this->deadline - hrtime(true), 1_000_000_000);
        if ($secondsLeft < 1) {
            return '';
        }
        $this->Timeout = $this->Timelimit = min(3, $secondsLeft);
        return parent::get_lines();
    }

    protected function sendCommand($command, $commandstring, $expect)
    {
        $accepted = parent::sendCommand($command, $commandstring, $expect);
        // PHPMailer can send cleanup commands after a rejection. Keep the delivery result.
        if ($command !== 'QUIT' && $command !== 'RSET') {
            $this->failureCode = $accepted ? 0 : (int) $this->getError()['smtp_code'];
            $this->deliveryUncertain = $command === 'DATA END' && !$accepted && $this->failureCode === 0;
        }
        return $accepted;
    }
}

function sendNotification(array $settings, string $id, string $receipt, string $language, int $deadline): ?string
{
    $url = $settings['panel_url'] . '/?view=inbox&id=' . $id;
    return sendNotificationMail(
        $settings,
        'formstead-' . $receipt,
        translate($language, 'mail.submission_subject', $id),
        translate($language, 'mail.submission_body', $id, $url),
        $deadline,
    );
}

/** Returns a safe error code, or null when SMTP has accepted the message. */
function sendNotificationMail(array $settings, string $messageId, string $subject, string $body, int $deadline): ?string
{
    $smtp = new NotificationSmtp($deadline);
    $message = new PHPMailer(true);
    $message->setSMTPInstance($smtp);
    $message->isSMTP();
    $message->Host = $settings['host'];
    $message->Port = $settings['port'];
    $message->Timeout = 3;
    $message->SMTPAutoTLS = false;
    $message->SMTPAuth = $settings['security'] !== 'none';
    $message->SMTPSecure = match ($settings['security']) {
        'starttls' => PHPMailer::ENCRYPTION_STARTTLS,
        'smtps' => PHPMailer::ENCRYPTION_SMTPS,
        default => '',
    };
    if ($message->SMTPAuth) {
        $message->Username = $settings['username'];
        $message->Password = $settings['password'];
        $message->SMTPOptions = ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]];
    }
    $message->CharSet = 'UTF-8';
    $message->MessageID = '<' . $messageId . '@formstead.invalid>';
    $message->Subject = $subject;
    $message->Body = $body;
    try {
        $message->setFrom($settings['from'], 'Formstead');
        $message->addAddress($settings['to']);
        if ($message->send()) {
            return null;
        }
    } catch (\PHPMailer\PHPMailer\Exception) {
        // The transport exception may contain addresses or protocol text.
    }
    return match (true) {
        $smtp->deliveryUncertain => 'result_unknown',
        $smtp->failureCode === 535, $smtp->failureCode === 530 => 'smtp_auth',
        $smtp->failureCode >= 500 => 'smtp_rejected',
        $smtp->failureCode >= 400 => 'smtp_temporary',
        default => 'smtp_unavailable',
    };
}
