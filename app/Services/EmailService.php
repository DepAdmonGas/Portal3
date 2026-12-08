<?php

namespace App\Services;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

class EmailService
{
private PHPMailer $mail;

public function __construct()
{
$this->mail = new PHPMailer(true);

$this->mail->isSMTP();
$this->mail->Host = $_ENV['SMTP_HOST'] ?? 'admongas.com.mx';
$this->mail->SMTPAuth = true;
$this->mail->Username = $_ENV['SMTP_USER'] ?? '';
$this->mail->Password = $_ENV['SMTP_PASS'] ?? '';
$this->mail->SMTPSecure = $_ENV['SMTP_ENCRYPTION'] ?? PHPMailer::ENCRYPTION_STARTTLS;
$this->mail->Port = (int) ($_ENV['SMTP_PORT'] ?? 587);
$this->mail->Timeout = 30;

$this->mail->SMTPOptions = [
'ssl' => [
'verify_peer' => false,
'verify_peer_name' => false,
'allow_self_signed' => true,
],
];

$this->mail->setFrom(
$_ENV['SMTP_FROM_EMAIL'] ?? 'portal@admongas.com.mx',
$_ENV['SMTP_FROM_NAME'] ?? 'Portal AdmonGas'
);

$this->mail->isHTML(true);
$this->mail->CharSet = 'UTF-8';
}

public function sendToken(string $email, string $token, string $modulo = 'Corte Diario'): bool
{
try {
$this->mail->clearAddresses();
$this->mail->addAddress($email);

$this->mail->Subject = 'Token web - ' . $modulo;
$this->mail->Body = 'AdmonGas: Usa el siguiente token para firmar la solicitud de ' . mb_strtolower($modulo) . '. Token: <b>' . $token . '</b>';
$this->mail->AltBody = 'AdmonGas: Usa el siguiente token para firmar la solicitud de ' . mb_strtolower($modulo) . '. Token: ' . $token;

$this->mail->send();
return true;

} catch (Exception $e) {
$errorMsg = 'Error SMTP: ' . $this->mail->ErrorInfo;
error_log('[EmailService] ' . $errorMsg);

return false;
}
}

/** Envía un correo HTML sencillo reutilizando la configuración SMTP del Portal. */
public function sendHtml(string $to, string $subject, string $bodyHtml, string $altBody = '', bool $verifyTls = false): bool
{
    $originalOptions = $this->mail->SMTPOptions;
    try {
        if ($verifyTls) {
            if (!in_array($this->mail->SMTPSecure, [PHPMailer::ENCRYPTION_STARTTLS, PHPMailer::ENCRYPTION_SMTPS], true)) {
                return false;
            }
            $this->mail->SMTPOptions = ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]];
        }

        $this->mail->clearAddresses();
        $this->mail->clearAttachments();
        $this->mail->addAddress($to);
        $this->mail->Subject = $subject;
        $this->mail->Body = $bodyHtml !== '' ? $bodyHtml : $subject;
        $this->mail->AltBody = $altBody !== '' ? $altBody : trim(strip_tags($bodyHtml));
        return $this->mail->send();
    } catch (Exception) {
        error_log($verifyTls ? '[EmailService] Falló un envío SMTP protegido.' : '[EmailService] Error SMTP: ' . $this->mail->ErrorInfo);
        return false;
    } finally {
        $this->mail->SMTPOptions = $originalOptions;
    }
}

public function getLastError(): string
{
return $this->mail->ErrorInfo;
}

public function sendWithPdf(
string $to,
string $subject,
string $bodyHtml,
string $pdfPath,
string $pdfName,
string $altBody = ''
): bool {
try {
$this->mail->clearAddresses();
$this->mail->clearAttachments();
$this->mail->addAddress($to);

$this->mail->Subject = $subject;
$this->mail->Body = $bodyHtml !== '' ? $bodyHtml : $subject;
$this->mail->AltBody = $altBody !== '' ? $altBody : htmlspecialchars(strip_tags($bodyHtml), ENT_QUOTES, 'UTF-8');

$this->mail->addAttachment($pdfPath, $pdfName);

$this->mail->send();
return true;

} catch (Exception $e) {
$errorMsg = 'Error SMTP: ' . $this->mail->ErrorInfo;
error_log('[EmailService] ' . $errorMsg);

return false;
}
}

/** Envía un PDF generado en memoria, sin dejar archivos temporales en disco. */
public function sendWithPdfContent(
string $to,
string $subject,
string $bodyHtml,
string $pdfContent,
string $pdfName,
string $altBody = ''
): bool {
try {
$this->mail->clearAddresses();
$this->mail->clearAttachments();
$this->mail->addAddress($to);

$this->mail->Subject = $subject;
$this->mail->Body = $bodyHtml !== '' ? $bodyHtml : $subject;
$this->mail->AltBody = $altBody !== '' ? $altBody : htmlspecialchars(strip_tags($bodyHtml), ENT_QUOTES, 'UTF-8');
$this->mail->addStringAttachment($pdfContent, $pdfName, PHPMailer::ENCODING_BASE64, 'application/pdf');

$this->mail->send();
return true;
} catch (Exception $e) {
$errorMsg = 'Error SMTP: ' . $this->mail->ErrorInfo;
error_log('[EmailService] ' . $errorMsg);
return false;
}
}
}
