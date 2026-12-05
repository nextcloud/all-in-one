<?php
declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use AIO\Container\ContainerState;
use AIO\ContainerDefinitionFetcher;
use AIO\DependencyInjection;
use AIO\Docker\DockerActionManager;

require __DIR__ . '/../../vendor/autoload.php';

$services = DependencyInjection::GetContainer();
$docker = $services->get(DockerActionManager::class);
$nextcloud = $services->get(ContainerDefinitionFetcher::class)->GetContainerById('nextcloud-aio-nextcloud');

if ($docker->GetContainerStartingState($nextcloud) !== ContainerState::Running) {
    error_log('Could not send image pull notification because Nextcloud is not running. See the mastercontainer log for the image pull errors.');
    exit(1);
}

$message = stream_get_contents(STDIN);
$docker->sendNotification($nextcloud, 'Container image pull failed!', $message === false ? 'See the mastercontainer log for details.' : mb_substr($message, 0, 4000));
