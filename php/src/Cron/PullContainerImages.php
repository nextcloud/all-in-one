<?php
declare(strict_types=1);

// increase memory limit to 2GB
ini_set('memory_limit', '2048M');

// Log whole log messages
ini_set('log_errors_max_len', '0');

use DI\Container;

require __DIR__ . '/../../vendor/autoload.php';

$container = \AIO\DependencyInjection::GetContainer();

/** @var \AIO\Controller\DockerController $dockerController */
$dockerController = $container->get(\AIO\Controller\DockerController::class);

// Pull all containers
$failures = $dockerController->PullAllContainerImages();
if ($failures !== []) {
    $message = implode(PHP_EOL, $failures);
    error_log("Container image pull failed!" . PHP_EOL . $message);
    $report = getenv('IMAGE_PULL_REPORT');
    if ($report !== false && $report !== '') {
        file_put_contents($report, mb_substr($message, 0, 4000));
    }
    exit(1);
}
