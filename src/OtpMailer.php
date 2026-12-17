<?php

/**
 * Delivers login codes through the configured SMTP relay over TLS.
 */
class OtpMailer
{
    /**
     * @param array<string, string> $settings
     */
    public function __construct(private array $settings)
    {
    }

    public function send(string $recipient, string $name, string $code, bool $isTest = false): bool
    {
        $safeName = str_replace(["\r", "\n"], '', $this->settings['fromName']);
        $sender = $this->settings['fromAddress'];
        $url = $this->settings['smtpUrl'];

        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL) || ! filter_var($sender, FILTER_VALIDATE_EMAIL)) {
            error_log('DATS OTP mail: configure a valid OTP_FROM_ADDRESS and recipient.');
            return false;
        }

        if (
            preg_match('~\Asmtps?://[a-z0-9.-]+:[0-9]{1,5}\z~i', $url) !== 1
            || $this->settings['smtpUsername'] === ''
            || $this->settings['smtpPassword'] === ''
            || ! function_exists('curl_init')
        ) {
            error_log('DATS OTP mail: a TLS SMTP URL, SMTP credentials and PHP cURL are required.');
            return false;
        }

        $subject = $isTest ? 'DATS OTP delivery test' : 'Your DATS verification code';
        $message = $isTest ? "Sample DATS code: {$code}\n\nThis code cannot be used to sign in.\n" :
            "Hello {$name},\n\n"
            . "Your DATS verification code is: {$code}\n\n"
            . "This code expires in 5 minutes and can be used only once. "
            . "If you did not try to sign in, you can ignore this email.\n";
        $headers = [
            'From: ' . $safeName . ' <' . $sender . '>',
            'To: ' . $recipient,
            'Subject: ' . $subject,
            'Date: ' . gmdate(DATE_RFC2822),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'X-Auto-Response-Suppress: All',
        ];

        $payload = implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n", "\r\n", $message);
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, $payload);
        rewind($stream);

        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_USERNAME => $this->settings['smtpUsername'],
            CURLOPT_PASSWORD => $this->settings['smtpPassword'],
            CURLOPT_USE_SSL => CURLUSESSL_ALL,
            CURLOPT_MAIL_FROM => $sender,
            CURLOPT_MAIL_RCPT => [$recipient],
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $stream,
            CURLOPT_INFILESIZE => strlen($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
        ]);

        $sent = curl_exec($handle) !== false;
        if (! $sent) {
            error_log('DATS OTP mail: SMTP delivery failed (cURL error ' . curl_errno($handle) . ').');
        }
        fclose($stream);

        return $sent;
    }
}
