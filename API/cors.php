<?php
declare(strict_types=1);

function configureApiCors(array $config): void
{
    $configuredOrigins = getenv('FRONTEND_ORIGINS')
        ?: ($config['FRONTEND_ORIGINS'] ?? getenv('FRONTEND_ORIGIN')
            ?: ($config['FRONTEND_ORIGIN'] ?? 'http://localhost:3000'));
    $allowedOrigins = array_filter(array_map('trim', explode(',', (string) $configuredOrigins)));
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $isAllowed = in_array($origin, $allowedOrigins, true);

    if (!$isAllowed && $origin !== '') {
        $originParts = parse_url($origin);
        $requestHost = parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
        if (is_array($originParts) && isset($originParts['scheme'], $originParts['host'])) {
            foreach ($allowedOrigins as $allowedOrigin) {
                $allowedParts = parse_url($allowedOrigin);
                if (
                    !is_array($allowedParts) ||
                    !isset($allowedParts['scheme'], $allowedParts['host']) ||
                    !in_array(strtolower($allowedParts['host']), ['localhost', '127.0.0.1', '::1'], true)
                ) {
                    continue;
                }

                $allowedPort = $allowedParts['port']
                    ?? (strtolower($allowedParts['scheme']) === 'https' ? 443 : 80);
                $originPort = $originParts['port']
                    ?? (strtolower($originParts['scheme']) === 'https' ? 443 : 80);
                if (
                    strtolower($originParts['scheme']) === strtolower($allowedParts['scheme']) &&
                    strtolower($originParts['host']) === strtolower((string) $requestHost) &&
                    $originPort === $allowedPort
                ) {
                    $isAllowed = true;
                    break;
                }
            }
        }
    }

    if ($isAllowed) {
        header("Access-Control-Allow-Origin: {$origin}");
        header('Vary: Origin');
    }
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Allow-Credentials: true');
}
