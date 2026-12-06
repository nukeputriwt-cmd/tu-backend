<?php

$respond = static function (int $status): never {
    http_response_code($status);
    exit;
};

$workingDirectory = getcwd();

if (!is_string($workingDirectory)) {
    $respond(500);
}

$publicRoot = realpath($workingDirectory);

if ($publicRoot === false) {
    $respond(500);
}

$requestUri = $_SERVER['REQUEST_URI'] ?? null;
$rawPath = is_string($requestUri)
    ? parse_url($requestUri, PHP_URL_PATH)
    : false;

if (!is_string($rawPath) || $rawPath === '' || $rawPath[0] !== '/') {
    $respond(400);
}

if (
    str_contains($rawPath, '\\') ||
    preg_match('/%(?![a-f0-9]{2})/i', $rawPath) === 1 ||
    preg_match('/%(?:2f|5c)/i', $rawPath) === 1 ||
    preg_match('/[\x00-\x1f\x7f]/', $rawPath) === 1
) {
    $respond(400);
}

$path = urldecode($rawPath);

if (
    str_contains($path, '\\') ||
    preg_match('/%(?![a-f0-9]{2})/i', $path) === 1 ||
    preg_match('/%[a-f0-9]{2}/i', $path) === 1 ||
    preg_match('/[\x00-\x1f\x7f]/', $path) === 1
) {
    $respond(400);
}

$path = preg_replace('~/+~', '/', $path);

if (!is_string($path) || $path === '' || $path[0] !== '/') {
    $respond(400);
}

if ($path !== '/') {
    foreach (explode('/', trim($path, '/')) as $segment) {
        if (
            $segment === '.' ||
            $segment === '..' ||
            rtrim($segment, " .") !== $segment ||
            preg_match('/[<>:"|?*]/', $segment) === 1
        ) {
            $respond(400);
        }
    }
}

if (preg_match('~\A/storage/(?:pengajuan|tamu)(?:/|\z)~i', $path) === 1) {
    $respond(404);
}

$storageRoot = realpath($publicRoot . DIRECTORY_SEPARATOR . 'storage');
$sensitiveRoots = [];

if ($storageRoot !== false) {
    foreach (['pengajuan', 'tamu'] as $directory) {
        $resolvedRoot = realpath($storageRoot . DIRECTORY_SEPARATOR . $directory);

        if ($resolvedRoot !== false) {
            $sensitiveRoots[] = $resolvedRoot;
        }
    }
}

$withinRoot = static function (string $file, string $root): bool {
    $file = rtrim($file, DIRECTORY_SEPARATOR);
    $root = rtrim($root, DIRECTORY_SEPARATOR);

    if (DIRECTORY_SEPARATOR === '\\') {
        if (strcasecmp($file, $root) === 0) {
            return true;
        }

        $prefix = $root . DIRECTORY_SEPARATOR;

        return strncasecmp($file, $prefix, strlen($prefix)) === 0;
    }

    return $file === $root ||
        str_starts_with($file, $root . DIRECTORY_SEPARATOR);
};

$relativePath = str_replace(
    '/',
    DIRECTORY_SEPARATOR,
    ltrim($path, '/')
);

$filePath = $publicRoot . DIRECTORY_SEPARATOR . $relativePath;

if ($path !== '/' && file_exists($filePath)) {
    $resolvedPath = realpath($filePath);

    if ($resolvedPath === false) {
        $respond(404);
    }

    foreach ($sensitiveRoots as $sensitiveRoot) {
        if ($withinRoot($resolvedPath, $sensitiveRoot)) {
            $respond(404);
        }
    }

    if (
        !$withinRoot($resolvedPath, $publicRoot) &&
        ($storageRoot === false || !$withinRoot($resolvedPath, $storageRoot))
    ) {
        $respond(404);
    }

    return false;
}

require_once $publicRoot . DIRECTORY_SEPARATOR . 'index.php';
