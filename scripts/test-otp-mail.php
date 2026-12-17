<?php

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../src/OtpMailer.php';

$recipient = $argv[1] ?? '';
if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php scripts/test-otp-mail.php <recipient-email>\n");
    exit(2);
}

$config = require __DIR__ . '/../config.php';
$mailer = new OtpMailer($config['otpMail']);
$code = (string) random_int(100000, 999999);

if (! $mailer->send($recipient, '', $code, isTest: true)) {
    fwrite(STDERR, "Test email failed. See the mail diagnostic above.\n");
    exit(1);
}

fwrite(STDOUT, "SMTP server accepted the test email. Check the inbox and spam folder.\n");
