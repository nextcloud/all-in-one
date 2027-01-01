<?php
declare(strict_types=1);

namespace AIO\Controller;

use AIO\Auth\AuthManager;
use AIO\Container\Container;
use AIO\Container\ContainerState;
use AIO\ContainerDefinitionFetcher;
use AIO\Desec\DesecManager;
use AIO\Docker\DockerActionManager;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use AIO\Data\ConfigurationManager;
use AIO\Data\OfficeSuite;
use Slim\Psr7\NonBufferedBody;

readonly class DockerController {
    private const string TOP_CONTAINER = 'nextcloud-aio-apache';
    private const string LATEST_MAJOR_VERSION = '35';

    public function __construct(
        private DockerActionManager           $dockerActionManager,
        private ContainerDefinitionFetcher    $containerDefinitionFetcher,
        private ConfigurationManager $configurationManager,
        private DesecManager $desecManager,
    ) {
    }

    private function PerformRecursiveContainerStart(string $id, bool $pullImage = true, ?\Closure $addToStreamingResponseBody = null) : void {
        $container = $this->containerDefinitionFetcher->GetContainerById($id);

        // Start all dependencies first and then itself
        foreach($container->dependsOn as $dependency) {
            $this->PerformRecursiveContainerStart($dependency, $pullImage, $addToStreamingResponseBody);
        }

        // Don't start if container is already running
        // This is expected to happen if a container is defined in depends_on of multiple containers
        if ($container->GetRunningState() === ContainerState::Running) {
            error_log('Not starting ' . $id . ' because it was already started.');
            return;
        }

        $this->dockerActionManager->DeleteContainer($container);
        $this->dockerActionManager->CreateVolumes($container);
        $this->dockerActionManager->PullImage($container, $pullImage, $addToStreamingResponseBody);
        $this->dockerActionManager->CreateContainer($container);
        $this->dockerActionManager->StartContainer($container, $addToStreamingResponseBody);
        $this->dockerActionManager->ConnectContainerToNetwork($container);
    }

    private function PerformRecursiveImagePull(string $id, ?\Closure $addToStreamingResponseBody = null) : void {
        $container = $this->containerDefinitionFetcher->GetContainerById($id);

        // Pull all dependencies first and then itself
        foreach($container->dependsOn as $dependency) {
            $this->PerformRecursiveImagePull($dependency, $addToStreamingResponseBody);
        }

        $this->dockerActionManager->PullImage($container, true, $addToStreamingResponseBody);
    }

    public function PullAllContainerImages(): void {

        $id = self::TOP_CONTAINER;

        $this->PerformRecursiveImagePull($id);
    }

    public function PullImages(Request $request, Response $response, array $args) : Response {
        // Get streaming response start and closure
        $nonbufResp = $this->startStreamingResponse($response);
        $addToStreamingResponseBody = $this->getAddToStreamingResponseBody($nonbufResp);

        $id = self::TOP_CONTAINER;
        $this->PerformRecursiveImagePull($id, $addToStreamingResponseBody);

        // End streaming response
        $this->finalizeStreamingResponse($nonbufResp);
        return $nonbufResp;
    }

    public function GetLogs(Request $request, Response $response, array $args) : Response
    {
        $requestParams = $request->getQueryParams();
        $id = '';
        if (isset($requestParams['id']) && is_string($requestParams['id'])) {
            $id = $requestParams['id'];
        }
        if (str_starts_with($id, 'nextcloud-aio-')) {
            $since = $this->getTimestampForDockerLogsApiSince($requestParams['since'] ?? '');
            $logs = $this->dockerActionManager->GetLogs($id, $since);
        } else {
            $logs = 'Container not found.';
        }

        $body = $response->getBody();
        $body->write($logs);

        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Content-Disposition', 'inline');
    }

    public function StartBackupContainerBackup(Request $request, Response $response, array $args) : Response {
        // Get streaming response start and closure
        $nonbufResp = $this->startStreamingResponse($response);
        $addToStreamingResponseBody = $this->getAddToStreamingResponseBody($nonbufResp);

        $forceStopNextcloud = true;
        $this->startBackup($forceStopNextcloud, $addToStreamingResponseBody);

        // End streaming response
        $this->finalizeStreamingResponse($nonbufResp);
        return $nonbufResp;
    }

    public function startBackup(bool $forceStopNextcloud = false, ?\Closure $addToStreamingResponseBody = null) : void {
        $this->configurationManager->backupMode = 'backup';

        $id = self::TOP_CONTAINER;
        $this->PerformRecursiveContainerStop($id, $forceStopNextcloud, $addToStreamingResponseBody);

        $id = 'nextcloud-aio-borgbackup';
        $this->PerformRecursiveContainerStart($id, true, $addToStreamingResponseBody);
    }

    public function StartBackupContainerCheck(Request $request, Response $response, array $args) : Response {
        // Get streaming response start and closure
        $nonbufResp = $this->startStreamingResponse($response);
        $addToStreamingResponseBody = $this->getAddToStreamingResponseBody($nonbufResp);

        $this->checkBackup($addToStreamingResponseBody);

        // End streaming response
        $this->finalizeStreamingResponse($nonbufResp);
        return $nonbufResp;
    }

    public function StartBackupContainerList(Request $request, Response $response, array $args) : Response {
        // Get streaming response start and closure
        $nonbufResp = $this->startStreamingResponse($response);
        $addToStreamingResponseBody = $this->getAddToStreamingResponseBody($nonbufResp);

        $this->listBackup($addToStreamingResponseBody);

        // End streaming response
        $this->finalizeStreamingResponse($nonbufResp);
        return $nonbufResp;
    }

    public function checkBackup(?\Closure $addToStreamingResponseBody = null) : void {
        $this->configurationManager->backupMode = 'check';

        $id = 'nextcloud-aio-borgbackup';
        $this->PerformRecursiveContainerStart($id, true, $addToStreamingResponseBody);
    }

    private function listBackup(?\Closure $addToStreamingResponseBody = null) : void {
        $this->configurationManager->backupMode = 'list';

        $id = 'nextcloud-aio-borgbackup';
        $this->PerformRecursiveContainerStart($id, true, $addToStreamingResponseBody);
    }

    public function StartBackupContainerRestore(Request $request, Response $response, array $args) : Response {
        $parsedBody = $request->getParsedBody();
        if (!is_array($parsedBody)) {
            $parsedBody = [];
        }
        $this->configurationManager->startTransaction();
        $this->configurationManager->backupMode = 'restore';
        $this->configurationManager->selectedRestoreTime = $parsedBody['selected_restore_time'] ?? '';
        $this->configurationManager->restoreExcludePreviews = isset($parsedBody['restore-exclude-previews']);
        $this->configurationManager->commitTransaction();

        // Get streaming response start and closure
        $nonbufResp = $this->startStreamingResponse($response);
        $addToStreamingResponseBody = $this->getAddToStreamingResponseBody($nonbufResp);

        $id = self::TOP_CONTAINER;
        $forceStopNextcloud = true;
        $this->PerformRecursiveContainerStop($id, $forceStopNextcloud, $addToStreamingResponseBody);

        $id = 'nextcloud-aio-borgbackup';
        $this->PerformRecursiveContainerStart($id, true, $addToStreamingResponseBody);

        // End streaming response
        $this->finalizeStreamingResponse($nonbufResp);
        return $nonbufResp;
    }

    public function StartBackupContainerCheckRepair(Request $request, Response $response, array $args) : Response {
        $this->configurationManager->backupMode = 'check-repair';

        // Get streaming response start and closure
        $nonbufResp = $this->startStreamingResponse($response);
        $addToStreamingResponseBody = $this->getAddToStreamingResponseBody($nonbufResp);

        $id = 'nextcloud-aio-borgbackup';
        $this->PerformRecursiveContainerStart($id, true, $addToStreamingResponseBody);

        // Restore to backup check which is needed to make the UI logic work correctly
        $this->configurationManager->backupMode = 'check';

        // End streaming response
        $this->finalizeStreamingResponse($nonbufResp);
        return $nonbufResp;
    }

    public function StartBackupContainerTest(Request $request, Response $response, array $args) : Response {
        $this->configurationManager->startTransaction();
        $this->configurationManager->backupMode = 'test';
        $this->configurationManager->instanceRestoreAttempt = false;
        $this->configurationManager->commitTransaction();

        // Get streaming response start and closure
        $nonbufResp = $this->startStreamingResponse($response);
        $addToStreamingResponseBody = $this->getAddToStreamingResponseBody($nonbufResp);

        $id = self::TOP_CONTAINER;
        $this->PerformRecursiveContainerStop($id, true, $addToStreamingResponseBody);

        $id = 'nextcloud-aio-borgbackup';
        $this->PerformRecursiveContainerStart($id, true, $addToStreamingResponseBody);

        // End streaming response
        $this->finalizeStreamingResponse($nonbufResp);
        return $nonbufResp;
    }

    public function StartContainer(Request $request, Response $response, array $args) : Response
    {
        $parsedBody = $request->getParsedBody();
        if (!is_array($parsedBody)) {
            $parsedBody = [];
        }
        $uri = $request->getUri();
        $host = $uri->getHost();
        $port = $uri->getPort();
        $path = $parsedBody['base_path'] ?? '';
        if ($port === 8000) {
            error_log('The AIO_URL-port was discovered to be 8000 which is not expected. It is now set to 443.');
            $port = 443;
        }

        if (isset($parsedBody['install_latest_major'])) {
            $installLatestMajor = self::LATEST_MAJOR_VERSION;
        } else {
            $installLatestMajor = '';
        }
        
        $this->configurationManager->startTransaction();
        $this->configurationManager->installLatestMajor = $installLatestMajor;
        // set AIO_URL
        $this->configurationManager->aioUrl = $host . ':' . (string)$port . $path;
        // set wasStartButtonClicked
        $this->configurationManager->wasStartButtonClicked = true;
        $this->configurationManager->commitTransaction();
        
        // Do not pull container images in case 'bypass_container_update' is set via url params
        // Needed for local testing
        $pullImage = !isset($parsedBody['bypass_container_update']);
        if ($pullImage === false) {
            error_log('WARNING: Not pulling container images. Instead, using local ones.');
        }
        
        // Get streaming response start and closure
        $nonbufResp = $this->startStreamingResponse($response);
        $addToStreamingResponseBody = $this->getAddToStreamingResponseBody($nonbufResp);
        
        // Start container
        $this->startTopContainer($pullImage, $addToStreamingResponseBody);

        // Clear apcu cache in order to check if container updates are available
        // Temporarily disabled as it leads much faster to docker rate limits
        // apcu_clear_cache();

        // End streaming response
        $this->finalizeStreamingResponse($nonbufResp);
        return $nonbufResp;
    }

    public function startTopContainer(bool $pullImage, ?\Closure $addToStreamingResponseBody = null) : void {
        $this->configurationManager->aioToken = bin2hex(random_bytes(24));
        [$this->configurationManager->aioUnblockLoginPrivateKey, $this->configurationManager->aioUnblockLoginPublicKey] = AuthManager::generateKeyPair();

        // Stop domaincheck since apache would not be able to start otherwise
        $this->StopDomaincheckContainer();

        // Refresh the deSEC DNS record with the current public IP before starting containers
        $this->desecManager->updateIpIfDesecDomain();

        $id = self::TOP_CONTAINER;

        $this->PerformRecursiveContainerStart($id, $pullImage, $addToStreamingResponseBody);
    }

    public function StartWatchtowerContainer(Request $request, Response $response, array $args) : Response {
        // Get streaming response start and closure
        $nonbufResp = $this->startStreamingResponse($response);
        $addToStreamingResponseBody = $this->getAddToStreamingResponseBody($nonbufResp);

        $this->startWatchtower($addToStreamingResponseBody);

        // End streaming response
        $this->finalizeStreamingResponse($nonbufResp);
        return $nonbufResp;
    }

    public function startWatchtower(?\Closure $addToStreamingResponseBody = null) : void {
        $id = 'nextcloud-aio-watchtower';

        $this->PerformRecursiveContainerStart($id, true, $addToStreamingResponseBody);
    }

    private function PerformRecursiveContainerStop(string $id, bool $forceStopNextcloud = false, ?\Closure $addToStreamingResponseBody = null) : void
    {
        $container = $this->containerDefinitionFetcher->GetContainerById($id);

        // This is a hack but no better solution was found for the meantime
        // Stop Collabora first to make sure it force-saves
        // See https://github.com/nextcloud/richdocuments/issues/3799
        if ($id === self::TOP_CONTAINER && $this->configurationManager->officeSuite === OfficeSuite::Collabora) {
            $this->PerformRecursiveContainerStop('nextcloud-aio-collabora', false, $addToStreamingResponseBody);
        }

        if ($addToStreamingResponseBody !== null) {
            $addToStreamingResponseBody("Stopping container", $container);
        }

        // Stop itself first and then all the dependencies
        if ($id !== 'nextcloud-aio-nextcloud') {
            $this->dockerActionManager->StopContainer($container);
        } else {
            // We want to stop the Nextcloud container after 10s and not wait for the configured stop_grace_period
            $this->dockerActionManager->StopContainer($container, $forceStopNextcloud);
        }
        foreach($container->dependsOn as $dependency) {
            $this->PerformRecursiveContainerStop($dependency, $forceStopNextcloud, $addToStreamingResponseBody);
        }
    }

    public function StopContainer(Request $request, Response $response, array $args) : Response
    {
        // Get streaming response start and closure
        $nonbufResp = $this->startStreamingResponse($response);
        $addToStreamingResponseBody = $this->getAddToStreamingResponseBody($nonbufResp);

        $id = self::TOP_CONTAINER;
        $forceStopNextcloud = true;
        $this->PerformRecursiveContainerStop($id, $forceStopNextcloud, $addToStreamingResponseBody);

        // End streaming response
        $this->finalizeStreamingResponse($nonbufResp);
        return $nonbufResp;
    }

    public function DeleteBorgBackupConfig(Request $request, Response $response, array $args) : Response {
        $this->dockerActionManager->deleteBorgBackupConfig();
        return $response->withStatus(201)->withHeader('Location', '.');
    }

    public function RunNextcloudUpgradeToLatestMajor(Request $request, Response $response, array $args) : Response {
        $this->configurationManager->installLatestMajor = self::LATEST_MAJOR_VERSION;

        // Get streaming response start and closure
        $nonbufResp = $this->startStreamingResponse($response);
        $addToStreamingResponseBody = $this->getAddToStreamingResponseBody($nonbufResp);

        $this->dockerActionManager->RunNextcloudUpgradeToLatestMajor($addToStreamingResponseBody);

        // We automatically reload after 10s so that the output can be read or copied if necessary 
        $addToStreamingResponseBody("Automatically reloading the page after 10s."); 
        sleep(10); 
 
        // End streaming response
        $this->finalizeStreamingResponse($nonbufResp);
        return $nonbufResp;
    }

    public function SystemPrune(Request $request, Response $response, array $args) : Response {
        // Get streaming response start and closure
        $nonbufResp = $this->startStreamingResponse($response);

        $body = $nonbufResp->getBody();
        $addToStreamingResponseBody = $this->getAddToStreamingResponseBody($nonbufResp);

        $this->dockerActionManager->SystemPrune($addToStreamingResponseBody);

        // End streaming response
        $this->finalizeStreamingResponse($nonbufResp);
        return $nonbufResp;
    }

    public function stopTopContainer() : void {
        $id = self::TOP_CONTAINER;
        $this->PerformRecursiveContainerStop($id);
    }

    public function StartDomaincheckContainer() : void
    {
        # Don't start if domain is already set
        if ($this->configurationManager->domain !== '' || $this->configurationManager->wasStartButtonClicked) {
            return;
        }

        $id = 'nextcloud-aio-domaincheck';

        $cacheKey = 'domaincheckWasStarted';

        $domaincheckContainer = $this->containerDefinitionFetcher->GetContainerById($id);
        $apacheContainer = $this->containerDefinitionFetcher->GetContainerById(self::TOP_CONTAINER);
        // Don't start if apache is already running
        if ($apacheContainer->GetRunningState() === ContainerState::Running) {
            return;
        // Don't start if domaincheck is already running
        } elseif ($domaincheckContainer->GetRunningState() === ContainerState::Running) {
            $domaincheckWasStarted = apcu_fetch($cacheKey);
            // Start domaincheck again when 10 minutes are over by not returning here
            if($domaincheckWasStarted !== false && is_string($domaincheckWasStarted)) {
                return;
            }
        }

        $this->StopDomaincheckContainer();
        try {
            $this->PerformRecursiveContainerStart($id);
        } catch (\Exception $e) {
            error_log('Could not start domaincheck container: ' . $e->getMessage());
        }

        // Cache the start for 10 minutes
        apcu_add($cacheKey, '1', 600);
    }

    private function StopDomaincheckContainer() : void
    {
        $id = 'nextcloud-aio-domaincheck';
        $this->PerformRecursiveContainerStop($id);
    }

    private function getStreamingResponseHtmlStart() : string {
        return <<<END
        <!DOCTYPE html>
        <html lang="en" class="overlay-iframe">
            <head>
                <link rel="stylesheet" href="../../style.css?v12" media="all" />
                <script type="text/javascript" src="../../apply-theme.js?v1"></script>
                <script type="text/javascript" src="../../scroll-into-view.js?v1"></script>
            </head>
            <body>
            
        END;
    }

    private function startStreamingResponse(Response $response) : Response {
        // Ensure the script keeps running even if the client connection drops (e.g. due to a
        // reverse proxy read timeout during a long image pull). Without this, PHP would abort
        // on the first write after the connection is gone, leaving only some containers started.
        ignore_user_abort(true);

        $nonbufResp = $response
            ->withBody(new NonBufferedBody())
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('X-Accel-Buffering', 'no')
            ->withHeader('Content-Length', '-1')
            ->withHeader('Cache-Control', 'no-cache');
            
        // Text written into this body is immediately sent to the client, without waiting for later content.
        $streamingResponseBody = $nonbufResp->getBody();
        
        $streamingResponseBody->write($this->getStreamingResponseHtmlStart());

        return $nonbufResp;
    }

    private function getAddToStreamingResponseBody(Response $nonbufResp) : \Closure {
        // Create a closure to pass around to the code, which should to the logging (because it e.g. decides
        // if it'll actually pull an image), but which should not need to know anything about the
        // wanted markup or formatting.
        $addToStreamingResponseBody = function (string $message, ?Container $container = null) use ($nonbufResp) : void {
            // If the message is a single dot we treat it as a progress indicator and send a specific, empty
            // HTML element, which gets special treatment by the Javascript code.
            if ($message === '.') {
                $html = "<span class='progress-indicator'></span>";
            } else {
                // Strip ANSI codes. If the operation fails, use the unchanged $message as fallback.
                $text = preg_replace('/\e[[][A-Za-z0-9];?[0-9]*m?/', '', $message) ?? $message;
                if ($container) {
                    $text = sprintf("%s: %s", $container->displayName, $text);
                }
                $html = sprintf("<div>%s</div>", htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            }
            $nonbufResp->getBody()->write($html);
        };

        return $addToStreamingResponseBody;
    }

    private function finalizeStreamingResponse(Response $nonbufResp) : void {
        $nonbufResp->getBody()->write($this->getStreamingResponseHtmlEnd());
    }

    private function getStreamingResponseHtmlEnd() : string {
        return "\n  </body>\n</html>";
    }

    private function getTimestampForDockerLogsApiSince(string $input) : string
    {
        if ($input === '') {
            return '';
        }

        // We expect an RFC3339Nano string with Timezone UTC here, as docker will put out.
        // Unfortunately PHP doesn't support this format with nanoseconds, so we have to help
        // ourselves a little bit.
        // First we split off the nanoseconds.
        preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})\.(\d{9}).*/', $input, $match);
        if (count($match) !== 3) {
            // The input doesn't match our expectations, it might be manipulated, we ignore it.
            return '';
        }

        $datetime = \DateTimeImmutable::createFromFormat("Y-m-d\\TH:i:s", $match[1]);
        $nanoseconds = $match[2];

        if ($datetime === false) {
            // Input was not parseable, it might be manipulated, we ignore it.
            return '';
        }

        // Format the datetime as unix timestamp.
        $timestamp = $datetime->format('U');

        // Increase the nanoseconds by 1, so we don't get the line with exactly the original datetime again.
        $nanoseconds = strval(intval($nanoseconds) + 1);

        // Now append the nanoseconds to the timestamp-string.
        return "{$timestamp}.{$nanoseconds}";
    }
}
