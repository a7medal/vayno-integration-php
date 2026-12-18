<?php

/** A stand-in for the API, used by run.php to try the real curl transport on this machine. */

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/redirect') {
    header('Location: /echo', true, 302);
} elseif ($path === '/slow') {
    usleep(1_500_000);
} else {
    header('Content-Type: application/json');
    echo json_encode([
        'method' => $_SERVER['REQUEST_METHOD'],
        'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
        'body' => file_get_contents('php://input'),
    ]);
}
