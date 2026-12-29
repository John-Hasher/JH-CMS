<?php
declare(strict_types=1);
namespace JH\Common;
use JH\Common\Config;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;
use JH\Log;
use JH\Mail\MailQueue;
use JH\Mail\Message\SendEmail;

class Mail
{

    private static ?string $lastError = null;

    public static function lastError(): ?string
    {
        return self::$lastError;
    }

    /**
     * Queues the email via the background Messenger worker when online,
     * falling back to immediate synchronous delivery when the worker is offline.
     */
    public static function send(string $toEmail, string $toName, string $subject, string $htmlBody, string $altBody = '', array $attachments = []): bool
    {
        if (MailQueue::enqueue(new SendEmail($toEmail, $toName, $subject, $htmlBody, $altBody, $attachments))) {
            return true;
        }
        return self::sendNow($toEmail, $toName, $subject, $htmlBody, $altBody, $attachments);
    }

    /**
     * Core method to send emails immediately with SMTP or Native Mail fallback.
     */
    public static function sendNow(string $toEmail, string $toName, string $subject, string $htmlBody, string $altBody = '', array $attachments = []): bool
    {
        self::$lastError = null;
        $mail = new PHPMailer(true);
        $config = Config::siteConfig();
        $driver = strtolower((string) ($config["mail_type"] ?? 'mail'));
        try {
            $mail->CharSet = 'UTF-8';
            if ($driver === 'smtp') {
                // Configure PHPMailer to use dedicated SMTP server
                $mail->SMTPDebug  = SMTP::DEBUG_OFF; //SMTP::DEBUG_SERVER
                $mail->isSMTP();
                $mail->Timeout    = 10;
                $mail->Host       = (string) ($config['mail_smtp_host'] ?? '127.0.0.1');
                $mail->SMTPAuth   = (bool) ($config['mail_smtp_auth'] ?? false);
                $mail->Username   = (string) ($config['mail_smtp_user'] ?? '');
                $mail->Password   = (string) ($config['mail_smtp_pass'] ?? '');
                $encryption       = (string) ($config['mail_smtp_encryption'] ?? '');
                $mail->SMTPSecure = $encryption;
                if ($encryption === '' && in_array(strtolower($mail->Host), ['127.0.0.1', 'localhost', '::1'], true)) {
                    $mail->SMTPAutoTLS = false;
                }
                $mail->Port       = (int) ($config['mail_smtp_port'] ?? 25);
                /*
                $mail->SMTPOptions = [
                                        'ssl' => [
                                            'verify_peer'       => false,
                                            'verify_peer_name'  => false,
                                            'allow_self_signed' => true,
                                        ],
                                    ];
                */

            } else {
                //using php mail()
                $mail->isMail();
            }

            // --- SENDER & RECIPIENT SETTINGS ---
            $mail->setFrom($config['SITEEMAIL'], $config['SITENAME']);
            $mail->addReplyTo($config['SITEEMAIL']);
            $mail->addAddress($toEmail, $toName);
            /*
            // --- ATTACHMENTS PARSING ---
            foreach ($attachments as $filePath => $customName) {
                if (\is_int($filePath)) {
                    $mail->addAttachment($customName);
                } else {
                    $mail->addAttachment($filePath, $customName);
                }
            }
            */

            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $htmlBody;
            $mail->AltBody = $altBody ?: strip_tags($htmlBody);

            $mail->send();
            return true;

        } catch (\Throwable $e) {
            self::$lastError = $mail->ErrorInfo !== '' ? $mail->ErrorInfo : $e->getMessage();
            (new Log())->error('mail', "EmailService Error [Driver: {$driver}]", [
                'error' => $e->getMessage(),
                'info'  => $mail->ErrorInfo,
            ]);
            return false;
        }
    }


}
