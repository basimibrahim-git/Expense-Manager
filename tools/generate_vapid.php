<?php
/**
 * Creates the key pair for phone/browser notifications and prints the lines for .env.
 * Command line only:  php tools/generate_vapid.php you@example.com
 *
 * Run it once. New keys disconnect every device that already turned notifications on.
 * Nothing is saved: copy the three lines into .env and keep the private key secret.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../autoload.php';

use App\Helpers\PushHelper;

$email = $argv[1] ?? '';
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php tools/generate_vapid.php you@example.com\n(the address push services may contact about problems)\n");
    exit(1);
}

$options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
$key = @openssl_pkey_new($options);
if ($key === false) {
    // PHP for Windows does not always find its own openssl.cnf
    $config = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
    $key = is_file($config) ? @openssl_pkey_new($options + ['config' => $config]) : false;
}
if ($key === false) {
    fwrite(STDERR, "OpenSSL could not create a key: " . openssl_error_string() . "\n");
    exit(1);
}

$ec = openssl_pkey_get_details($key)['ec'];
$pad = fn(string $value): string => str_pad($value, 32, "\x00", STR_PAD_LEFT);

echo 'VAPID_PUBLIC_KEY=' . PushHelper::base64UrlEncode("\x04" . $pad($ec['x']) . $pad($ec['y'])) . "\n";
echo 'VAPID_PRIVATE_KEY=' . PushHelper::base64UrlEncode($pad($ec['d'])) . "\n";
echo "VAPID_SUBJECT=mailto:{$email}\n";
