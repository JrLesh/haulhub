<?php

namespace App\Support\Deployment;

final class ProductionReadiness
{
    /** Return fixed descriptions only; never return configuration values or credentials. */
    public static function checks(array $config, string $environment): array
    {
        $app = $config['app'] ?? [];
        $session = $config['session'] ?? [];
        $database = $config['database'] ?? [];
        $pg = $database['connections']['pgsql'] ?? [];
        $mail = $config['mail'] ?? [];
        $cors = $config['cors'] ?? [];
        $key = $app['key'] ?? '';
        $decoded = is_string($key) && str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : false;
        $url = is_string($app['url'] ?? null) ? parse_url($app['url']) : false;
        $host = strtolower((string) ($url['host'] ?? ''));
        $secureUrl = ($url['scheme'] ?? '') === 'https' && $host !== '' && !in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true) && !isset($url['user']) && !isset($url['pass']);
        $mailer = (string) ($mail['default'] ?? '');
        $transport = $mail['mailers'][$mailer]['transport'] ?? null;
        return [
            ['Application environment is production', $environment === 'production' && ($app['env'] ?? null) === 'production'],
            ['Debug mode is disabled', ($app['debug'] ?? null) === false],
            ['Application URL uses HTTPS and is not loopback', $secureUrl],
            ['Application encryption key has expected format and length', ($app['cipher'] ?? null) === 'AES-256-CBC' && is_string($decoded) && strlen($decoded) === 32],
            ['Session storage uses the HaulHub database table', ($session['driver'] ?? null) === 'database' && ($session['table'] ?? null) === 'haulhub_sessions'],
            ['Session cookies are Secure and HttpOnly', ($session['secure'] ?? null) === true && ($session['http_only'] ?? null) === true],
            ['Session cookies use host-only scope and Lax or Strict SameSite', empty($session['domain']) && ($session['path'] ?? null) === '/' && in_array($session['same_site'] ?? null, ['lax', 'strict'], true)],
            ['PostgreSQL configured without development/test database or account', ($database['default'] ?? null) === 'pgsql' && empty($pg['url']) && !empty($pg['database']) && !empty($pg['username']) && !in_array(strtolower((string) $pg['database']), ['haulhub_dev','haulhub_test'], true) && !in_array(strtolower((string) $pg['username']), ['haulhub_dev','haulhub_test','postgres','root'], true)],
            ['PostgreSQL TLS peer verification configured', ($pg['sslmode'] ?? null) === 'verify-full'],
            ['Database-backed cache and queue configured', ($config['cache']['default'] ?? null) === 'database' && ($config['queue']['default'] ?? null) === 'database' && (int) ($config['queue']['connections']['database']['retry_after'] ?? 0) > 60],
            ['Same-origin API policy configured', ($cors['allowed_origins'] ?? null) === [] && ($cors['allowed_origins_patterns'] ?? null) === [] && ($cors['supports_credentials'] ?? null) === false],
            ['Identity mail uses an approved private transport configuration', in_array($transport, ['smtp','ses','postmark','resend'], true)],
        ];
    }

    /** Release blockers are intentionally not configurable bypass switches. */
    public static function blockers(): array
    {
        return [
            'Production privileged provisioning requires staging validation, operator access controls and an approved recovery procedure.',
            'Trusted ClamAV development integration requires production staging validation, enforced signature freshness, scanner limits, isolated network and supervised scheduling before production enablement.',
            'Production encrypted off-site backups, key recovery, retention and isolated restoration require staging validation.',
            'Finance operations are restricted to local/testing.',
            'Notification processing is restricted to local/testing.',
            'Production monitoring, centralised log redaction, alert delivery and worker supervision require validation.',
        ];
    }
}
