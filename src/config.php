<?php
declare(strict_types=1);

/** A single private configuration source for web, installer and Cron. */
function envv(string $key, string $default = ''): string
{
    static $local = null;
    if ($local === null) {
        $file = dirname(__DIR__) . '/config.local.php';
        $local = is_file($file) ? require $file : [];
        if (!is_array($local)) {
            throw new RuntimeException('ARAM_CONFIG: config.local.php must return an array.');
        }
    }
    $value = function_exists('getenv') ? getenv($key) : false;
    if ($value !== false && $value !== '') {
        return $value;
    }
    if (!array_key_exists($key, $local)) {
        return $default;
    }
    if (!is_scalar($local[$key]) && $local[$key] !== null) {
        throw new RuntimeException('ARAM_CONFIG: configuration values must be scalar.');
    }
    return (string) $local[$key];
}

function demo(): bool
{
    $mode = envv('APP_ENV', 'production');
    if (!in_array($mode, ['production', 'demo', 'test'], true)) {
        throw new RuntimeException('ARAM_CONFIG: APP_ENV must be production, demo or test.');
    }
    return $mode !== 'production';
}

function validateConfiguration(): void
{
    if (PHP_VERSION_ID < 80200) {
        throw new RuntimeException('ARAM_PHP: PHP 8.2 or later is required.');
    }
    foreach (['PDO', 'mbstring', 'dom', 'fileinfo', 'curl', 'session', 'openssl'] as $extension) {
        if (!extension_loaded($extension)) {
            throw new RuntimeException('ARAM_EXTENSION: missing PHP extension ' . $extension);
        }
    }
    $dsn = envv('DB_DSN', demo() ? 'sqlite:' . dirname(__DIR__) . '/var/aram.sqlite' : '');
    if (!demo()) {
        if (!str_starts_with($dsn, 'mysql:') || !preg_match('/(?:^|;)dbname=[^;]+/', substr($dsn, 6))) {
            throw new RuntimeException('ARAM_CONFIG: production requires a MySQL DB_DSN with dbname.');
        }
        $url = envv('APP_URL');
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || !in_array($parts['path'] ?? '', ['', '/'], true)
            || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('ARAM_CONFIG: APP_URL must be an HTTPS domain root, not a subdirectory.');
        }
        foreach (['DB_USER', 'DB_PASSWORD'] as $key) {
            if (envv($key) === '' || str_starts_with(envv($key), 'CHANGE_ME')) {
                throw new RuntimeException('ARAM_CONFIG: configure ' . $key . ' in the private configuration.');
            }
        }
    }
    if (!demo()) {
        $smsDriver=envv('SMS_DRIVER','disabled');
        if (!in_array($smsDriver,['disabled','melipayamak'],true))throw new RuntimeException('ARAM_SMS: production permits only disabled or melipayamak.');
        $key=envv('APP_KEY');
        if ($key!==''&&!preg_match('/^[a-fA-F0-9]{64}$/D',$key))throw new RuntimeException('ARAM_KEY: APP_KEY must be 64 random hexadecimal characters.');
        if ($smsDriver==='melipayamak'&&!preg_match('/^[a-fA-F0-9]{64}$/D',$key))throw new RuntimeException('ARAM_KEY: configure APP_KEY before enabling SMS/OTP.');
        if (!in_array('aes-256-gcm',openssl_get_cipher_methods(),true))throw new RuntimeException('ARAM_CRYPTO: AES-256-GCM is unavailable.');
    }
    $driver = str_starts_with($dsn, 'mysql:') ? 'mysql' : (str_starts_with($dsn, 'sqlite:') ? 'sqlite' : '');
    if ($driver === '' || !in_array($driver, PDO::getAvailableDrivers(), true)) {
        throw new RuntimeException('ARAM_EXTENSION: the selected PDO database driver is unavailable.');
    }
    foreach (['var', 'var/uploads', 'var/backups', 'var/sessions', 'var/clinical'] as $relative) {
        $directory = dirname(__DIR__) . '/' . $relative;
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('ARAM_STORAGE: cannot create private directory ' . $relative);
        }
        if (!is_writable($directory)) {
            throw new RuntimeException('ARAM_STORAGE: PHP must have write access to ' . $relative);
        }
    }
}
