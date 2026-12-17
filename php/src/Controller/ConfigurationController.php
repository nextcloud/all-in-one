<?php
declare(strict_types=1);

namespace AIO\Controller;

use AIO\Data\ConfigurationManager;
use AIO\Data\InvalidSettingConfigurationException;
use AIO\Data\OfficeSuite;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

readonly class ConfigurationController {
    public function __construct(
        private ConfigurationManager $configurationManager,
    ) {
    }

    public function SetConfig(Request $request, Response $response, array $args): Response {
        $parsedBody = $request->getParsedBody();
        if (!is_array($parsedBody)) {
            $parsedBody = [];
        }
        try {
            $this->configurationManager->startTransaction();
            if (isset($parsedBody['domain'])) {
                $domain = $parsedBody['domain'] ?? '';
                $skipDomainValidation = isset($parsedBody['skip_domain_validation']);
                $this->configurationManager->setDomain($domain, $skipDomainValidation);
            }

            if (isset($parsedBody['current-master-password']) || isset($parsedBody['new-master-password'])) {
                $currentMasterPassword = $parsedBody['current-master-password'] ?? '';
                $newMasterPassword = $parsedBody['new-master-password'] ?? '';
                $this->configurationManager->changeMasterPassword($currentMasterPassword, $newMasterPassword);
            }

            if (isset($parsedBody['borg_backup_host_location']) || isset($parsedBody['borg_remote_repo'])) {
                $location = $parsedBody['borg_backup_host_location'] ?? '';
                $borgRemoteRepo = $parsedBody['borg_remote_repo'] ?? '';
                $this->configurationManager->setBorgLocationVars($location, $borgRemoteRepo);
            }

            if (isset($parsedBody['borg_restore_host_location']) || isset($parsedBody['borg_restore_remote_repo']) || isset($parsedBody['borg_restore_password'])) {
                $restoreLocation = $parsedBody['borg_restore_host_location'] ?? '';
                $borgRemoteRepo = $parsedBody['borg_restore_remote_repo'] ?? '';
                $borgPassword = $parsedBody['borg_restore_password'] ?? '';
                $this->configurationManager->setBorgRestoreLocationVarsAndPassword($restoreLocation, $borgRemoteRepo, $borgPassword);
            }

            if (isset($parsedBody['daily_backup_time'])) {
                if (isset($parsedBody['automatic_updates'])) {
                    $enableAutomaticUpdates = true;
                } else {
                    $enableAutomaticUpdates = false;
                }
                if (isset($parsedBody['success_notification'])) {
                    $successNotification = true;
                } else {
                    $successNotification = false;
                }
                $dailyBackupTime = $parsedBody['daily_backup_time'] ?? '';
                $backupWeekday = $parsedBody['backup_weekday'] ?? '0';
                $this->configurationManager->setDailyBackupTime($dailyBackupTime, $enableAutomaticUpdates, $successNotification, $backupWeekday);
            }

            if (isset($parsedBody['delete_daily_backup_time'])) {
                $this->configurationManager->deleteDailyBackupTime();
            }

            if (isset($parsedBody['additional_backup_directories'])) {
                $additionalBackupDirectories = $parsedBody['additional_backup_directories'] ?? '';
                $this->configurationManager->setAdditionalBackupDirectories($additionalBackupDirectories);
            }

            if (isset($parsedBody['delete_timezone'])) {
                $this->configurationManager->deleteTimezone();
            }

            if (isset($parsedBody['timezone'])) {
                $timezone = $parsedBody['timezone'] ?? '';
                $this->configurationManager->timezone = $timezone;
            }

            if (isset($parsedBody['options-form'])) {
                if (isset($parsedBody['office_suite_choice'])) {
                    $inputValue = strval($parsedBody['office_suite_choice'] ?? '');
                    $officeSuite = OfficeSuite::tryFrom($inputValue) ?? OfficeSuite::None;
                    $this->configurationManager->officeSuite = $officeSuite;
                }
                $this->configurationManager->isClamavEnabled = isset($parsedBody['clamav']);
                $this->configurationManager->isTalkEnabled = isset($parsedBody['talk']);
                $this->configurationManager->isTalkRecordingEnabled = isset($parsedBody['talk-recording']);
                $this->configurationManager->isImaginaryEnabled = isset($parsedBody['imaginary']);
                $this->configurationManager->isFulltextsearchEnabled = isset($parsedBody['fulltextsearch']);
                $this->configurationManager->isDockerSocketProxyEnabled = isset($parsedBody['docker-socket-proxy']);
                $this->configurationManager->isHarpEnabled = isset($parsedBody['harp']);
                $this->configurationManager->isWhiteboardEnabled = isset($parsedBody['whiteboard']);
            }

            if (isset($parsedBody['community-form'])) {
                $cc = $this->configurationManager->listAvailableCommunityContainers();
                $enabledCC = [];
                foreach ($parsedBody as $item) {
                    if (array_key_exists($item , $cc)) {
                        $enabledCC[] = $cc[$item]['id'];
                    }
                }
                $this->configurationManager->aioCommunityContainers = $enabledCC;
            }

            if (isset($parsedBody['delete_collabora_dictionaries'])) {
                $this->configurationManager->deleteCollaboraDictionaries();
            }

            if (isset($parsedBody['collabora_dictionaries'])) {
                $collaboraDictionaries = $parsedBody['collabora_dictionaries'] ?? '';
                $this->configurationManager->collaboraDictionaries = $collaboraDictionaries;
            }

            if (isset($parsedBody['delete_collabora_additional_options'])) {
                $this->configurationManager->deleteAdditionalCollaboraOptions();
            }

            if (isset($parsedBody['collabora_additional_options'])) {
                $additionalCollaboraOptions = $parsedBody['collabora_additional_options'] ?? '';
                $this->configurationManager->collaboraAdditionalOptions = $additionalCollaboraOptions;
            }

            return $response->withStatus(201)->withHeader('Location', '.');
        } catch (InvalidSettingConfigurationException $ex) {
            $response->getBody()->write($ex->getMessage());
            return $response->withStatus(422);
        } finally {
            $this->configurationManager->commitTransaction();
        }
    }
}
