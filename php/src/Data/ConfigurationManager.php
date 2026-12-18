<?php
declare(strict_types=1);

namespace AIO\Data;

use AIO\Auth\PasswordGenerator;
use AIO\Controller\DockerController;
use AIO\Helper\NetworkHelper;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;

class ConfigurationManager
{
    public const string DEDYN_SUFFIX = '.dedyn.io';

    private array $secrets = [];

    private array $config = [];

    // This doesn't get saved to the config because it's only needed inside the Nextcloud container, to which
    // it gets handed via AIO_UNBLOCK_LOGIN_PRIVATE_KEY.
    public string $aioUnblockLoginPrivateKey = '';

    private bool $noWrite = false;

    private string $dailyBackupFileCache = '';

    private int $dailyBackupFileMtime = 0;

    public string $aioToken {
        get => $this->get('AIO_TOKEN', '');
        set { $this->set('AIO_TOKEN', $value); }
    }

    public string $aioUnblockLoginPublicKey {
        get => $this->get('AIO_UNBLOCK_LOGIN_PUBLIC_KEY', '');
        set { $this->set('AIO_UNBLOCK_LOGIN_PUBLIC_KEY', $value); }
    }

    public string $password {
        get => $this->get('password', '');
        set { $this->set('password', $value); }
    }

    public bool $isDockerSocketProxyEnabled {
        // Type-cast because old configs could have 1/0 for this key.
        get => (bool) $this->get('isDockerSocketProxyEnabled', false);
        set { $this->setDockerSocketProxyEnabled($value); }
    }

    public bool $isHarpEnabled {
        get => $this->get('isHarpEnabled', false);
        set { $this->set('isHarpEnabled', $value); }
    }

    public bool $isWhiteboardEnabled {
        // Type-cast because old configs could have 1/0 for this key.
        get => (bool) $this->get('isWhiteboardEnabled', true);
        set { $this->set('isWhiteboardEnabled', $value); }
    }

    public bool $restoreExcludePreviews {
        // Type-cast because old configs could have '1'/'' for this key.
        get => (bool) $this->get('restore-exclude-previews', false);
        set { $this->set('restore-exclude-previews', $value); }
    }

    public string $selectedRestoreTime {
        get => $this->get('selected-restore-time', '');
        set { $this->set('selected-restore-time', $value); }
    }

    public string $backupMode {
        get => $this->get('backup-mode', '');
        set { $this->set('backup-mode', $value); }
    }

    public bool $instanceRestoreAttempt {
        // Type-cast because old configs could have 1/'' for this key.
        get => (bool) $this->get('instance_restore_attempt', false);
        set { $this->set('instance_restore_attempt', $value); }
    }

    public string $aioUrl {
        get => $this->get('AIO_URL', '');
        set { $this->set('AIO_URL', $value); }
    }

    public bool $wasStartButtonClicked {
        // Type-cast because old configs could have 1/0 for this key.
        get => (bool) $this->get('wasStartButtonClicked', false);
        set { $this->set('wasStartButtonClicked', $value); }
    }

    public string $installLatestMajor {
        // Type-cast because old configs could have integers for this key.
        get => (string) $this->get('install_latest_major', '');
        set { $this->set('install_latest_major', $value); }
    }

    public bool $isClamavEnabled {
        // Type-cast because old configs could have 1/0 for this key.
        get => (bool) $this->get('isClamavEnabled', false);
        set { $this->set('isClamavEnabled', $value); }
    }

    public OfficeSuite $officeSuite {
        get  => $this->readOfficeSuite();
        set  { $this->writeOfficeSuite($value); }
    }

    public bool $isTalkEnabled {
        // Type-cast because old configs could have 1/0 for this key.
        get => (bool) $this->get('isTalkEnabled', true);
        set { $this->set('isTalkEnabled', $value); }
    }

    public bool $isTalkRecordingEnabled {
        // Type-cast because old configs could have 1/0 for this key.
        get => $this->isTalkEnabled && (bool) $this->get('isTalkRecordingEnabled', false);
        set { $this->set('isTalkRecordingEnabled', $this->isTalkEnabled && $value); }
    }

    public bool $isImaginaryEnabled {
        // Type-cast because old configs could have 1/0 for this key.
        get => (bool) $this->get('isImaginaryEnabled', true);
        set { $this->set('isImaginaryEnabled', $value); }
    }

    public bool $isFulltextsearchEnabled {
        // Type-cast because old configs could have 1/0 for this key.
        get => (bool) $this->get('isFulltextsearchEnabled', false);
        // Elasticsearch does not work on kernels without seccomp anymore. See https://github.com/nextcloud/all-in-one/discussions/5768
        set { $this->set('isFulltextsearchEnabled', (!$this->collaboraSeccompDisabled && $value)); }
    }

    public string $domain {
        get => $this->get('domain', '');
        set { $this->setDomain($value, true); }
    }

    public string $borgBackupHostLocation {
        get => $this->get('borg_backup_host_location', '');
        set { $this->set('borg_backup_host_location', $value); }
    }

    public string $borgRemoteRepo {
        get => $this->get('borg_remote_repo', '');
        set { $this->set('borg_remote_repo', $value); }
    }

    public string $borgRestorePassword {
        get => $this->get('borg_restore_password', '');
        set { $this->set('borg_restore_password', $value); }
    }

    public string $apacheIpBinding {
        get => $this->getEnvironmentalVariableOrConfig('APACHE_IP_BINDING', 'apache_ip_binding', '');
        set { $this->set('apache_ip_binding', $value); }
    }

    /**
     * @throws InvalidSettingConfigurationException
     */
    public string $timezone {
        get => $this->get('timezone', '');
        set {
            // This throws an exception if the validation fails.
            $this->validateTimezone($value);
            $this->set('timezone', $value);
        }
    }

    /**
     * @throws InvalidSettingConfigurationException
     */
    public string $collaboraDictionaries {
        get => $this->get('collabora_dictionaries', '');
        set {
            // This throws an exception if the validation fails.
            $this->validateCollaboraDictionaries($value);
            $this->set('collabora_dictionaries', $value);
        }
    }

    /**
     * @throws InvalidSettingConfigurationException
     */
    public string $collaboraAdditionalOptions {
        get => $this->get('collabora_additional_options', '');
        set {
            // This throws an exception if the validation fails.
            $this->validateCollaboraAdditionalOptions($value);
            $this->set('collabora_additional_options', $value);
        }
    }

    public array $aioCommunityContainers {
        get => explode(' ', $this->get('aio_community_containers', ''));
        set { $this->set('aio_community_containers', implode(' ', $value)); }
    }

    public string $turnDomain {
        get => $this->get('turn_domain', '');
        set { $this->set('turn_domain', $value); }
    }

    public string $desecEmail {
        get => $this->get('desec_email', '');
        set { $this->set('desec_email', $value); }
    }

    /**
     * The subdomain slug the user last requested. Persisted across the multi-step
     * registration flow so the slug input can be pre-filled when the form re-renders
     * (e.g. after email verification). Not a secret; cleared once a domain is set.
     */
    public string $desecSlug {
        get => $this->get('desec_slug', '');
        set { $this->set('desec_slug', $value); }
    }

    /**
     * Base URL of the deSEC API. Configurable via the 'desec_api_base' config key
     * (configuration.json) only — intentionally NOT an environment variable — so the
     * endpoint can be pointed at a mock during automated tests without any risk of a
     * stray env var redirecting it in production.
     */
    public string $desecApiBase {
        get => $this->getEnvironmentalVariableOrConfig('TESTING___DESEC_API_BASE', 'desec_api_base', 'https://desec.io/api/v1');
    }

    /**
     * Base URL of the deSEC dynamic-DNS update endpoint. Configurable via the
     * 'desec_update_url' config key (configuration.json) only — see desecApiBase.
     */
    public string $desecUpdateUrl {
        get => $this->getEnvironmentalVariableOrConfig('TESTING___DESEC_UPDATE_URL', 'desec_update_url', 'https://update.dedyn.io/');
    }

    /**
     * URLs of deSEC's check-IP services, which answer with the caller's public IPv4/IPv6
     * address as plain text. Overridable for automated tests only — see desecApiBase.
     */
    public string $desecCheckIpv4Url {
        get => $this->getEnvironmentalVariableOrConfig('TESTING___DESEC_CHECKIPV4_URL', 'desec_checkipv4_url', 'https://checkipv4.dedyn.io/');
    }

    public string $desecCheckIpv6Url {
        get => $this->getEnvironmentalVariableOrConfig('TESTING___DESEC_CHECKIPV6_URL', 'desec_checkipv6_url', 'https://checkipv6.dedyn.io/');
    }

    /**
     * deSEC's authoritative nameservers, queried directly so that the comparison is not
     * affected by caching or split-brain DNS of the local resolver. Comma-separated;
     * overridable for automated tests only — see desecApiBase.
     *
     * @return list<string>
     */
    public array $desecNameservers {
        get => array_values(array_filter(array_map('trim', explode(',',
            $this->getEnvironmentalVariableOrConfig('TESTING___DESEC_NAMESERVERS', 'desec_nameservers', 'ns1.desec.io,ns2.desec.org')
        ))));
    }

    /**
     * The address families ('ipv4', 'ipv6') whose dynDNS record AIO itself published
     * for the configured domain. Only these records are removed by AIO when the
     * corresponding public address can no longer be determined.
     *
     * @var list<'ipv4'|'ipv6'>
     */
    public array $desecPublishedIpFamilies {
        get {
            $value = $this->get('desec_published_ip_families', []);
            return is_array($value) ? array_values(array_intersect(['ipv4', 'ipv6'], $value)) : [];
        }
        set { $this->set('desec_published_ip_families', $value); }
    }

    public string $desecToken {
        get {
            $secrets = $this->get('secrets', []);
            return isset($secrets['DESEC_TOKEN']) && is_string($secrets['DESEC_TOKEN']) ? $secrets['DESEC_TOKEN'] : '';
        }
        set {
            $secrets = $this->get('secrets', []);
            $secrets['DESEC_TOKEN'] = $value;
            $this->set('secrets', $secrets);
        }
    }

    /**
     * When AIO last tried to renew a deSEC token that deSEC rejected (Unix timestamp).
     */
    public int $desecTokenRenewalAttemptedAt {
        get => (int) ($this->readDesecState()['token_renewal_attempted_at'] ?? 0);
        set { $this->writeDesecState('token_renewal_attempted_at', $value); }
    }

    /**
     * When AIO last checked whether deSEC still accepts the stored token (Unix timestamp).
     */
    public int $desecTokenCheckedAt {
        get => (int) ($this->readDesecState()['token_checked_at'] ?? 0);
        set { $this->writeDesecState('token_checked_at', $value); }
    }

    /**
     * Whether the deSEC token changed since the containers were started. The Caddy
     * community container only picks up the new token when it is recreated.
     */
    public bool $desecContainersRestartRecommended {
        get => ($this->readDesecState()['containers_restart_recommended'] ?? false) === true;
        set { $this->writeDesecState('containers_restart_recommended', $value); }
    }

    /**
     * Whether deSEC rejected the stored token. Only a hash of the rejected token is kept,
     * so replacing the token clears this without any further step.
     */
    public function isDesecTokenRejected(): bool {
        return $this->desecToken !== '' && ($this->readDesecState()['rejected_token_hash'] ?? '') === hash('sha256', $this->desecToken);
    }

    public function markDesecTokenRejected(): void {
        $this->writeDesecState('rejected_token_hash', hash('sha256', $this->desecToken));
    }

    /**
     * @return array<string, mixed>
     */
    private function readDesecState(): array {
        $content = @file_get_contents(DataConst::GetDesecStateFile());
        $state = $content === false ? null : json_decode($content, true);
        return is_array($state) ? $state : [];
    }

    private function writeDesecState(string $key, mixed $value): void {
        $state = $this->readDesecState();
        $state[$key] = $value;
        $tempFile = DataConst::GetDesecStateFile() . '.tmp';
        if (file_put_contents($tempFile, json_encode($state, JSON_THROW_ON_ERROR)) === false
            || !rename($tempFile, DataConst::GetDesecStateFile())) {
            @unlink($tempFile);
            error_log('Could not write ' . DataConst::GetDesecStateFile());
        }
    }

    public string $desecPassword {
        get {
            $secrets = $this->get('secrets', []);
            return isset($secrets['DESEC_PASSWORD']) && is_string($secrets['DESEC_PASSWORD']) ? $secrets['DESEC_PASSWORD'] : '';
        }
        set {
            $secrets = $this->get('secrets', []);
            $secrets['DESEC_PASSWORD'] = $value;
            $this->set('secrets', $secrets);
        }
    }

    public function isDesecDomain(): bool {
        return str_ends_with($this->domain, self::DEDYN_SUFFIX) && $this->desecToken !== '';
    }

    public function isDesecAccountRegistered(): bool {
        return $this->desecToken !== '' && $this->desecEmail !== '' && $this->domain === '';
    }

    /**
     * True when a new deSEC account was created (email + generated password stored) but
     * its email has not been verified yet, so no API token could be obtained and no
     * domain is set. Derived from the stored credentials rather than a separate flag:
     * once verification succeeds a token is stored and isDesecAccountRegistered() takes
     * over; once a domain is set the deSEC setup is complete.
     */
    public function isDesecAwaitingVerification(): bool {
        return $this->desecToken === '' && $this->desecEmail !== '' && $this->desecPassword !== '' && $this->domain === '';
    }

    public string $apachePort {
        get => $this->getEnvironmentalVariableOrConfig('APACHE_PORT', 'apache_port', '443');
        set { $this->set('apache_port', $value); }
    }

    public string $talkPort {
        get => $this->getEnvironmentalVariableOrConfig('TALK_PORT', 'talk_port', '3478');
        set { $this->set('talk_port', $value); }
    }

    public string $talkMaxStreamBitrate {
        get => $this->getEnvironmentalVariableOrConfig('TALK_MAX_STREAM_BITRATE', 'talk_max_stream_bitrate', '1048576');
        set { $this->set('talk_max_stream_bitrate', $value); }
    }

    public string $talkMaxScreenBitrate {
        get => $this->getEnvironmentalVariableOrConfig('TALK_MAX_SCREEN_BITRATE', 'talk_max_screen_bitrate', '2097152');
        set { $this->set('talk_max_screen_bitrate', $value); }
    }

    public string $nextcloudMount {
        get => $this->getEnvironmentalVariableOrConfig('NEXTCLOUD_MOUNT', 'nextcloud_mount', '');
        set { $this->set('nextcloud_mount', $value); }
    }

    public string $nextcloudDatadirMount {
        get => $this->getEnvironmentalVariableOrConfig('NEXTCLOUD_DATADIR', 'nextcloud_datadir', 'nextcloud_aio_nextcloud_data');
        set { $this->set('nextcloud_datadir_mount', $value); }
    }

    public string $nextcloudUploadLimit {
        get => $this->getEnvironmentalVariableOrConfig('NEXTCLOUD_UPLOAD_LIMIT', 'nextcloud_upload_limit', '1G');
        set { $this->set('nextcloud_upload_limit', $value); }
    }

    public string $nextcloudMemoryLimit {
        get => $this->getEnvironmentalVariableOrConfig('NEXTCLOUD_MEMORY_LIMIT', 'nextcloud_memory_limit', '512M');
        set { $this->set('nextcloud_memory_limit', $value); }
    }

    public function getApacheMaxSize() : int {
        $uploadLimit = (int)rtrim($this->nextcloudUploadLimit, 'G');
        return $uploadLimit * 1024 * 1024 * 1024;
    }

    public string $nextcloudMaxTime {
        get => $this->getEnvironmentalVariableOrConfig('NEXTCLOUD_MAX_TIME', 'nextcloud_max_time', '3600');
        set { $this->set('nextcloud_max_time', $value); }
    }

    public string $borgRetentionPolicy {
        get => $this->getEnvironmentalVariableOrConfig('BORG_RETENTION_POLICY', 'borg_retention_policy', '--keep-within=7d --keep-weekly=4 --keep-monthly=6');
        set { $this->set('borg_retention_policy', $value); }
    }

    public bool $borgAppendOnly {
        get => $this->booleanize($this->getEnvironmentalVariableOrConfig('BORG_APPEND_ONLY', 'borg_append_only', ''));
        set { $this->set('borg_append_only', $value); }
    }

    public string $fulltextsearchJavaOptions {
        get => $this->getEnvironmentalVariableOrConfig('FULLTEXTSEARCH_JAVA_OPTIONS', 'fulltextsearch_java_options', '-Xms512M -Xmx512M');
        set { $this->set('fulltextsearch_java_options', $value); }
    }

    public string $dockerSocketPath {
        get => $this->getEnvironmentalVariableOrConfig('WATCHTOWER_DOCKER_SOCKET_PATH', 'docker_socket_path', '/var/run/docker.sock');
        set { $this->set('docker_socket_path', $value); }
    }

    public string $aioLogLevel {
        get => $this->getEnvironmentalVariableOrConfig('AIO_LOG_LEVEL', 'aio_log_level', 'warn');
        set { $this->set('aio_log_level', $value); }
    }

    public string $trustedCacertsDir {
        get => $this->getEnvironmentalVariableOrConfig('NEXTCLOUD_TRUSTED_CACERTS_DIR', 'trusted_cacerts_dir', '');
        set { $this->set('trusted_cacerts_dir', $value); }
    }

    public string $nextcloudAdditionalApks {
        get => trim($this->getEnvironmentalVariableOrConfig('NEXTCLOUD_ADDITIONAL_APKS', 'nextcloud_additional_apks', 'imagemagick'));
        set { $this->set('nextcloud_addtional_apks', $value); }
    }

    public string $nextcloudAdditionalPhpExtensions {
        get => trim($this->getEnvironmentalVariableOrConfig('NEXTCLOUD_ADDITIONAL_PHP_EXTENSIONS', 'nextcloud_additional_php_extensions', 'imagick'));
        set { $this->set('nextcloud_additional_php_extensions', $value); }
    }

    public bool $collaboraSeccompDisabled {
        get => $this->booleanize($this->getEnvironmentalVariableOrConfig('COLLABORA_SECCOMP_DISABLED', 'collabora_seccomp_disabled', ''));
        set { $this->set('collabora_seccomp_disabled', $value); }
    }

    public bool $disableBackupSection {
        get => $this->booleanize($this->getEnvironmentalVariableOrConfig('AIO_DISABLE_BACKUP_SECTION', 'disable_backup_section', ''));
        set { $this->set('disable_backup_section', $value); }
    }

    public bool $nextcloudEnableDriDevice{
        get => $this->booleanize($this->getEnvironmentalVariableOrConfig('NEXTCLOUD_ENABLE_DRI_DEVICE', 'nextcloud_enable_dri_device', ''));
        set { $this->set('nextcloud_enable_dri_device', $value); }
    }

    public string $driDeviceGid {
        get {
            $gid = getenv('NEXTCLOUD_DRI_GID');
            return $gid === false || $gid === '0' ? '' : $gid;
        }
    }

    public bool $enableNvidiaGpu {
        get => $this->booleanize($this->getEnvironmentalVariableOrConfig('NEXTCLOUD_ENABLE_NVIDIA_GPU', 'enable_nvidia_gpu', ''));
        set { $this->set('enable_nvidia_gpu', $value); }
    }

    public bool $nextcloudKeepDisabledApps {
        get => $this->booleanize($this->getEnvironmentalVariableOrConfig('NEXTCLOUD_KEEP_DISABLED_APPS', 'nextcloud_keep_disabled_apps', ''));
        set { $this->set('nextcloud_keep_disabled_apps', $value); }
    }

    private function getConfig() : array
    {
        if ($this->config === [] && file_exists(DataConst::GetConfigFile()))
        {
            $configContent = (string)file_get_contents(DataConst::GetConfigFile());
            if ($configContent === '') {
                throw new \RuntimeException("The config file " . DataConst::GetConfigFile() . " is empty. It may have been truncated due to low disk space. Please restore it from a backup.");
            }
            $this->config = json_decode($configContent, true, 512, JSON_THROW_ON_ERROR);
        }

        return $this->config;
    }

    private function get(string $key, mixed $fallbackValue = null) : mixed {
        return $this->getConfig()[$key] ?? $fallbackValue;
    }

    private function set(string $key, mixed $value) : void {
        $this->getConfig();
        $this->config[$key] = $value;
        // Only write if this isn't called in between startTransaction() and commitTransaction().
        if ($this->noWrite !== true) {
            $this->writeConfig();
        }
    }

    private function has(string $key) : bool {
        return array_key_exists($key, $this->getConfig());
    }

    /**
     * The docker socket proxy is deprecated in favor of HaRP. It may stay enabled where it already is, but
     * must not get enabled anew.
     */
    private function setDockerSocketProxyEnabled(bool $value) : void {
        // Read via get() because accessing the property inside its own set hook does not invoke the get
        // hook. Type-cast because old configs could have 1/0 for this key.
        $isEnabled = (bool) $this->get('isDockerSocketProxyEnabled', false);
        // ANDing only ever moves the value towards false: disabling always works, while enabling is
        // ignored unless it is already enabled.
        $this->set('isDockerSocketProxyEnabled', ($isEnabled && $value));
    }

    private function unset(string ...$keys) : void {
        $changed = false;
        $this->getConfig();
        foreach ($keys as $key) {
            if ($this->has($key)) {
                unset($this->config[$key]);
                $changed = true;
            }
        }
        // Only write if this isn't called in between startTransaction() and commitTransaction().
        if ($changed && $this->noWrite !== true) {
            $this->writeConfig();
        }
    }

    private function writeOfficeSuite(OfficeSuite $officeSuite) : void
    {
        // Onlyoffice is deprecated in favor of Eurooffice. It may stay selected where it already is, but must
        // not get selected anew.
        if ($officeSuite === OfficeSuite::Onlyoffice && $this->readOfficeSuite() !== OfficeSuite::Onlyoffice) {
            return;
        }
        $this->set('officeSuite', $officeSuite->value);
        // Remove the deprecated options.
        $this->unset('isCollaboraEnabled', 'isOnlyofficeEnabled', 'isEuroofficeEnabled');
    }

    private function readOfficeSuite() : OfficeSuite
    {
        if ($this->has('officeSuite')) {
            $configValue = (string) $this->get('officeSuite', '');
            return OfficeSuite::tryFrom($configValue) ?? OfficeSuite::None;
        }

        // Check the three boolean legacy options. Convert to boolean because very old configs could have
        // `1`/`0` or even `"1"`/`"0"`/`""` as values.
        if (boolval($this->get('isCollaboraEnabled', false)) === true) {
            return OfficeSuite::Collabora;
        }
        if (boolval($this->get('isOnlyofficeEnabled', false)) === true) {
            return OfficeSuite::Onlyoffice;
        }
        if (boolval($this->get('isEuroofficeEnabled', false)) === true) {
            return OfficeSuite::Eurooffice;
        }

        // All offices disabled.
        if (
            $this->has('isCollaboraEnabled') && boolval($this->get('isCollaboraEnabled')) === false
            && $this->has('isOnlyofficeEnabled') && boolval($this->get('isOnlyofficeEnabled')) === false
            && (
                // Eurooffice can be unset, which should be treated as `false`, too, because it means that
                // the office choice wasn't ever saved after Eurooffice was introduced, but the user had
                // previously disabled both available options, which means they want no office.
                !$this->has('isEuroofficeEnabled')
                || boolval($this->get('isEuroofficeEnabled')) === false
            )
        ) {
            return OfficeSuite::None;
        }

        // Default
        return OfficeSuite::Eurooffice;
    }

    public function getOfficeSuiteString() : string
    {
        return $this->officeSuite->value;
    }

    /**
     * This allows to assign multiple attributes without saving the config to disk in between. It must be
     * followed by a call to commitTransaction(), which then writes all changes to disk.
     */
    public function startTransaction() : void {
        $this->getConfig();
        $this->noWrite = true;
    }

    /**
     * This allows to assign multiple attributes without saving the config to disk in between.
     */
    public function commitTransaction() : void {
        try {
            $this->writeConfig();
        } finally {
            $this->noWrite = false;
        }
    }

    public function getAndGenerateSecret(string $secretId) : string {
        if ($secretId === '') {
            return '';
        }

        $secrets = $this->get('secrets', []);
        if (!isset($secrets[$secretId])) {
            $secrets[$secretId] = bin2hex(random_bytes(24));
            $this->set('secrets', $secrets);
        }

        if ($secretId === 'BORGBACKUP_PASSWORD' && !file_exists(DataConst::GetBackupSecretFile())) {
            $this->doubleSafeBackupSecret($secrets[$secretId]);
        }

        return $secrets[$secretId];
    }

    public function getRegisteredSecret(string $secretId) : string {
        if (isset($this->secrets[$secretId])) {
            return $this->getAndGenerateSecret($secretId);
        }
        throw new \Exception("The secret " . $secretId . " was not registered. Please check if it is defined in secrets of containers.json.");
    }

    public function registerSecret(string $secretId) : void {
        $this->secrets[$secretId] = true;
    }

    private function doubleSafeBackupSecret(string $borgBackupPassword) : void {
        file_put_contents(DataConst::GetBackupSecretFile(), $borgBackupPassword);
    }

    public function hasBackupRunOnce() : bool {
        if (!file_exists(DataConst::GetBackupKeyFile())) {
            return false;
        } else {
            return true;
        }
    }

    public function getLastBackupTime() : string {
        if (!file_exists(DataConst::GetBackupArchivesList())) {
            return '';
        }

        $content = (string)file_get_contents(DataConst::GetBackupArchivesList());

        $lastBackupLines = explode("\n", $content);
        $lastBackupLine = "";
        if (count($lastBackupLines) >= 2) {
            $lastBackupLine = $lastBackupLines[sizeof($lastBackupLines) - 2];
        }
        if ($lastBackupLine === "") {
            return '';
        }

        $lastBackupTimes = explode(",", $lastBackupLine);
        $lastBackupTime = $lastBackupTimes[1];
        if ($lastBackupTime === "") {
            return '';
        }

        return $lastBackupTime;
    }

    public function getBackupTimes() : array {
        if (!file_exists(DataConst::GetBackupArchivesList())) {
            return [];
        }

        $content = (string)file_get_contents(DataConst::GetBackupArchivesList());

        $backupLines = explode("\n", $content);
        $backupTimes = [];
        foreach($backupLines as $lines) {
            if ($lines !== "") {
                $backupTimesTemp = explode(',', $lines);
                $backupTimes[] = $backupTimesTemp[1];
            }
        }

        // Reverse the array to list newest backup first
        $backupTimes = array_reverse($backupTimes);

        return $backupTimes;
    }

    public function getAioVersion() : string {
        $path = DataConst::GetAioVersionFile();
        if ($path !== '' && file_exists($path)) {
            return trim((string)file_get_contents($path));
        }
        return '';
    }

    /**
     * Ensures the value is a plain hostname without scheme, path or port.
     *
     * @throws InvalidSettingConfigurationException
     * @psalm-taint-escape ssrf
     */
    private function validateDomainFormat(string $domain) : string {
        // Validate that at least one dot is contained
        if (!str_contains($domain, '.')) {
            throw new InvalidSettingConfigurationException("Domain must contain at least one dot!");
        }

        // Validate that no slashes are contained
        if (str_contains($domain, '/')) {
            throw new InvalidSettingConfigurationException("Domain must not contain slashes!");
        }

        // Validate that no colons are contained
        if (str_contains($domain, ':')) {
            throw new InvalidSettingConfigurationException("Domain must not contain colons!");
        }

        // Validate domain
        if (filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            throw new InvalidSettingConfigurationException("Domain is not a valid domain!");
        }

        // Validate that it is not an IP-address
        if(filter_var($domain, FILTER_VALIDATE_IP)) {
            throw new InvalidSettingConfigurationException("Please enter a domain and not an IP-address!");
        }

        return $domain;
    }

    /**
     * @throws InvalidSettingConfigurationException
     *
     * We can't turn this into a private validation method because of the second argument.
     */
    public function setDomain(string $domain, bool $skipDomainValidation) : void {
        $domain = $this->validateDomainFormat($domain);

        // Skip domain validation if opted in to do so
        if ($this->shouldDomainValidationBeSkipped($skipDomainValidation)) {
            error_log('Skipping domain validation');
        } else {
            $dnsRecordIP = gethostbyname($domain);
            if ($dnsRecordIP === $domain) {
                $dnsRecordIP = '';
            }

            if (empty($dnsRecordIP)) {
                $record = dns_get_record($domain, DNS_AAAA);
                if (isset($record[0]['ipv6']) && !empty($record[0]['ipv6'])) {
                    $dnsRecordIP = $record[0]['ipv6'];
                }
            }

            // Validate IP
            if (!filter_var($dnsRecordIP, FILTER_VALIDATE_IP)) {
                throw new InvalidSettingConfigurationException("DNS config is not set for this domain or the domain is not a valid domain! (It was found to be set to '" . $dnsRecordIP . "')");
            }

            // Get the apache port
            $port = $this->apachePort;

            if (!filter_var($dnsRecordIP, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                if ($port === '443') {
                    throw new InvalidSettingConfigurationException("It seems like the ip-address of the domain is set to an internal or reserved ip-address. This is not supported by the domain validation. (It was found to be set to '" . $dnsRecordIP . "'). Please set it to a public ip-address so that the domain validation can work or skip the domain validation!");
                } else {
                    error_log("Info: It seems like the ip-address of " . $domain . " is set to an internal or reserved ip-address. (It was found to be set to '" . $dnsRecordIP . "')");
                }
            }

            // Check if port 443 is open
            $connection = @fsockopen($domain, 443, $errno, $errstr, 10);
            if ($connection) {
                fclose($connection);
            } else {
                throw new InvalidSettingConfigurationException("The domain is not reachable on Port 443 from within this container. Have you opened port 443/tcp in your router/firewall? If yes is the problem most likely that the router or firewall forbids local access to your domain. Or in other words: NAT loopback (Hairpinning) does not seem to work in your network. You can work around that by setting up a local DNS server and utilizing Split-Brain-DNS and configuring the daemon.json file of your docker daemon to use the local DNS server.");
            }

            // Get Instance ID
            $instanceID = $this->getAndGenerateSecret('INSTANCE_ID');

            // set protocol
            if ($port !== '443') {
                $protocol = 'https://';
            } else {
                $protocol = 'http://';
            }

            // Check if response is correct
            $testUrl = $protocol . $domain . ':443';
            $errorMessage = '';
            $guzzleClient = new Client(['connect_timeout' => 10, 'timeout' => 10, 'http_errors' => false]);
            try {
                $guzzleResponse = $guzzleClient->get($testUrl);
                # Get rid of trailing \n
                $response = str_replace("\n", "", (string)$guzzleResponse->getBody());
            } catch (TransferException $e) {
                $response = '';
                $errorMessage = 'The error message was: ' . $e->getMessage();
            }

            if ($response !== $instanceID) {
                error_log('The response of the connection attempt to "' . $testUrl . '" was: ' . $response);
                error_log('Expected was: ' . $instanceID);
                error_log($errorMessage);
                $notice = "Domain does not point to this server or the reverse proxy is not configured correctly. See the mastercontainer logs for more details. ('sudo docker logs -f nextcloud-aio-mastercontainer')";
                if ($port === '443') {
                    $notice .= " If you should be using Cloudflare, make sure to disable the Cloudflare Proxy feature as it might block the domain validation. Same for any other firewall or service that blocks unencrypted access on port 443.";
                } else {
                    error_log('Please follow https://github.com/nextcloud/all-in-one/blob/main/reverse-proxy.md#how-to-debug in order to debug things!');
                }
                throw new InvalidSettingConfigurationException($notice);
            }
        }

        $this->startTransaction();
        // Write domain
        // Don't set the domain via the attribute, or we create a loop.
        $this->set('domain', $domain);
        // Reset the borg restore password when setting the domain
        $this->borgRestorePassword = '';
        // Records published for a previous domain say nothing about the new one
        $this->desecPublishedIpFamilies = [];
        $this->commitTransaction();
    }

    public function getBaseDN() : string {
        $domain = $this->domain;
        if ($domain === "") {
            return "";
        }
        return 'dc=' . implode(',dc=', explode('.', $domain));
    }

    /**
     * @throws InvalidSettingConfigurationException
     */
    public function setBorgLocationVars(string $location, string $repo) : void {
        $this->validateBorgLocationVars($location, $repo);
        $this->startTransaction();
        $this->borgBackupHostLocation = $location;
        $this->borgRemoteRepo = $repo;
        $this->commitTransaction();
    }

    private function validateBorgLocationVars(string $location, string $repo) : void {
        if ($location === '' && $repo === '') {
            throw new InvalidSettingConfigurationException("Please enter a path or a remote repo url!");
        } elseif ($location !== '' && $repo !== '') {
            throw new InvalidSettingConfigurationException("Location and remote repo url are mutually exclusive!");
        }

        if ($location !== '') {
            $isValidPath = false;
            if (str_starts_with($location, '/') && !str_ends_with($location, '/')) {
                // Reject '//', '/./', '/../' and '/,/' so that the checks below cannot be bypassed
                $isValidPath = !str_contains($location, '//') && !str_contains($location . '/', '/./') && !str_contains($location . '/', '/../') && !str_contains($location . '/', '/,/');
            } elseif ($location === 'nextcloud_aio_backupdir') {
                $isValidPath = true;
            }

            if (!$isValidPath) {
                throw new InvalidSettingConfigurationException("The path must start with '/', must not end with '/' and must not contain '//', '/./', '/../' or '/,/'! Another option is to use the docker volume name 'nextcloud_aio_backupdir'.");
            }

            // Prevent backup to be contained in Nextcloud Datadir as this will delete the backup archive upon restore
            // See https://github.com/nextcloud/all-in-one/issues/6607
            if (str_starts_with($location . '/', rtrim($this->nextcloudDatadirMount, '/') . '/')) {
                throw new InvalidSettingConfigurationException("The path must not be a children of or equal to NEXTCLOUD_DATADIR, which is currently set to " . $this->nextcloudDatadirMount);
            }

            foreach (['/var/lib/docker', '/var/snap/docker', '/var/lib/containerd'] as $dockerDir) {
                if (str_starts_with($location . '/', $dockerDir . '/')) {
                    throw new InvalidSettingConfigurationException("The path must not be a children of or equal to '" . $dockerDir . "'! Please use the docker volume name 'nextcloud_aio_backupdir' instead.");
                }
            }

            // Prevent backup to be written into system directories
            foreach (['/bin', '/boot', '/dev', '/etc', '/lib', '/lib32', '/lib64', '/libx32', '/proc', '/sbin', '/sys', '/usr'] as $systemDir) {
                if (str_starts_with($location . '/', $systemDir . '/')) {
                    throw new InvalidSettingConfigurationException("The path must not be a children of or equal to the system directory '" . $systemDir . "'!");
                }
            }

        } else {
            $this->validateBorgRemoteRepo($repo);
        }
    }

    private function validateBorgRemoteRepo(string $repo) : void {
        $commonMsg = "For valid urls, see the remote examples at https://borgbackup.readthedocs.io/en/stable/usage/general.html#repository-urls";
        if ($repo === "") {
            // Ok, remote repo is optional
        } elseif (!str_contains($repo, "@")) {
            throw new InvalidSettingConfigurationException("The remote repo must contain '@'. $commonMsg");
        } elseif (!str_contains($repo, ":")) {
            throw new InvalidSettingConfigurationException("The remote repo must contain ':'. $commonMsg");
        }
    }

    public function deleteBorgBackupLocationItems() : void {
        // Delete the variables
        $this->startTransaction();
        $this->borgBackupHostLocation = '';
        $this->borgRemoteRepo = '';
        $this->commitTransaction();

        // Also delete the borg config file to be able to start over
        if (file_exists(DataConst::GetBackupKeyFile())) {
            if (unlink(DataConst::GetBackupKeyFile())) {
                error_log('borg.config file deleted to be able to start over.');
            }
        }
    }

    /**
     * @throws InvalidSettingConfigurationException
     */
    public function setBorgRestoreLocationVarsAndPassword(string $location, string $repo, string $password) : void {
        $this->validateBorgLocationVars($location, $repo);

        if ($password === '') {
            throw new InvalidSettingConfigurationException("Please enter the password!");
        }

        $this->startTransaction();
        $this->borgBackupHostLocation = $location;
        $this->borgRemoteRepo = $repo;
        $this->borgRestorePassword = $password;
        $this->instanceRestoreAttempt = true;
        $this->commitTransaction();
    }

    /**
     * @throws InvalidSettingConfigurationException
     */
    public function changeMasterPassword(string $currentPassword, string $newPassword) : void {
        if ($currentPassword === '') {
            throw new InvalidSettingConfigurationException("Please enter your current password.");
        }

        if (!hash_equals($this->password, $currentPassword)) {
            throw new InvalidSettingConfigurationException("The entered current password is not correct.");
        }

        if ($newPassword === '') {
            throw new InvalidSettingConfigurationException("Please enter a new password.");
        }

        if (strlen($newPassword) < 24) {
            throw new InvalidSettingConfigurationException("New passwords must be >= 24 digits.");
        }

        if (!preg_match("#^[a-zA-Z0-9 ]+$#", $newPassword)) {
            throw new InvalidSettingConfigurationException('Not allowed characters in the new password.');
        }

        // All checks pass so set the password
        $this->set('password', $newPassword);
    }

    /**
     * @throws InvalidSettingConfigurationException
     */
    private function writeConfig() : void {
        if(!is_dir(DataConst::GetDataDirectory())) {
            throw new InvalidSettingConfigurationException(DataConst::GetDataDirectory() . " does not exist! Something was set up falsely!");
        }
        // Shouldn't happen, but as a precaution we won't write an empty config to disk.
        if ($this->config === []) {
            return;
        }
        $df = disk_free_space(DataConst::GetDataDirectory());
        $content = json_encode($this->config, JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
        $size = strlen($content) + 10240;
        if ($df !== false && (int)$df < $size) {
            throw new InvalidSettingConfigurationException(DataConst::GetDataDirectory() . " does not have enough space for writing the config file! Not writing it back!");
        }
        // Write to a temp file first to avoid truncating the config file if the
        // disk fills up mid-write. rename() is atomic on POSIX filesystems, so the
        // original config is never touched until the new content is fully on disk.
        $tempFile = DataConst::GetConfigFile() . '.tmp';
        if (file_put_contents($tempFile, $content) === false) {
            // The file probably wasn't created, but better check nonetheless.
            if (file_exists($tempFile)) {
                unlink($tempFile);
            }
            throw new InvalidSettingConfigurationException("Failed to write temporary config file: " . $tempFile);
        }
        if (!rename($tempFile, DataConst::GetConfigFile())) {
            unlink($tempFile);
            throw new InvalidSettingConfigurationException("Failed to rename " . $tempFile . " to " . DataConst::GetConfigFile());
        }
        $this->config = [];
    }

    private function getEnvironmentalVariableOrConfig(string $envVariableName, string $configName, string $defaultValue) : string {
        $envVariableOutput = getenv($envVariableName);
        $configValue = $this->get($configName, '');
        if ($envVariableOutput === false) {
            if ($configValue === '') {
                return $defaultValue;
            }
            return $configValue;
        }

        if (file_exists(DataConst::GetConfigFile())) {
            if ($envVariableOutput !== $configValue) {
                $this->set($configName, $envVariableOutput);
            }
        }

        return $envVariableOutput;
    }

    public function getBorgPublicKey() : string {
        if (!file_exists(DataConst::GetBackupPublicKey())) {
            return "";
        }

        return trim((string)file_get_contents(DataConst::GetBackupPublicKey()));
    }

    public function getCollaboraSeccompPolicy() : string {
        $defaultString = '--o:security.seccomp=';
        if (!$this->collaboraSeccompDisabled) {
            return $defaultString . 'true';
        }
        return $defaultString . 'false';
    }

    /**
     * Translates AIO's global log level into the log levels that coolwsd accepts.
     */
    public function getCollaboraLogLevel() : string {
        return match ($this->aioLogLevel) {
            'warn' => 'warning',
            'info' => 'notice',
            default => $this->aioLogLevel,
        };
    }

    /**
     * @throws InvalidSettingConfigurationException
     */
    public function setDailyBackupTime(string $time, bool $enableAutomaticUpdates, bool $successNotification, string $weekday = '0') : void {
        if ($time === "") {
            throw new InvalidSettingConfigurationException("The daily backup time must not be empty!");
        }

        if (!preg_match("#^([0-1][0-9]|2[0-3]):[0-5][0-9]$#", $time)) {
            throw new InvalidSettingConfigurationException("You did not enter a correct time! One correct example is '04:00'!");
        }

        // 0 means every day, 1 (Monday) to 7 (Sunday) a weekly backup on that day
        if (!preg_match("#^[0-7]$#", $weekday)) {
            throw new InvalidSettingConfigurationException("You did not select a correct day of the week!");
        }

        if ($enableAutomaticUpdates === false) {
            $time .= PHP_EOL . 'automaticUpdatesAreNotEnabled';
        } else {
            $time .= PHP_EOL;
        }
        if ($successNotification === false) {
            $time .= PHP_EOL . 'successNotificationsAreNotEnabled';
        } else {
            $time .= PHP_EOL;
        }
        // Only stored for a weekly backup so that the file stays unchanged for a daily one
        if ($weekday !== '0') {
            $time .= PHP_EOL . $weekday;
        }
        file_put_contents(DataConst::GetDailyBackupTimeFile(), $time);
        $this->dailyBackupFileCache = '';
        $this->dailyBackupFileMtime = 0;
    }

    private function getDailyBackupFileContent() : string {
        $file = DataConst::GetDailyBackupTimeFile();
        if (!file_exists($file)) {
            $this->dailyBackupFileCache = '';
            $this->dailyBackupFileMtime = 0;
            return '';
        }
        $mtime = filemtime($file);
        if ($mtime !== false && $this->dailyBackupFileMtime === $mtime && $this->dailyBackupFileCache !== '') {
            return $this->dailyBackupFileCache;
        }
        $content = file_get_contents($file);
        if ($content === false || $content === '') {
            return '';
        }
        if ($mtime !== false) {
            $this->dailyBackupFileCache = $content;
            $this->dailyBackupFileMtime = $mtime;
        }
        return $content;
    }

    public function getDailyBackupTime() : string {
        $content = $this->getDailyBackupFileContent();
        if ($content === '') {
            return '';
        }
        $dailyBackupFileArray = explode("\n", $content);
        return $dailyBackupFileArray[0];
    }

    /**
     * Returns the ISO-8601 weekday (1 = Monday ... 7 = Sunday) of the weekly backup, or 0 for a backup on every day.
     */
    public function getBackupWeekday() : int {
        $content = $this->getDailyBackupFileContent();
        $dailyBackupFileArray = explode("\n", $content);
        if (isset($dailyBackupFileArray[3]) && preg_match("#^[1-7]$#", trim($dailyBackupFileArray[3]))) {
            return (int)$dailyBackupFileArray[3];
        }
        return 0;
    }

    public function areAutomaticUpdatesEnabled() : bool {
        $content = $this->getDailyBackupFileContent();
        if ($content === '') {
            return false;
        }
        $dailyBackupFileArray = explode("\n", $content);
        if (isset($dailyBackupFileArray[1]) && $dailyBackupFileArray[1] === 'automaticUpdatesAreNotEnabled') {
            return false;
        } else {
            return true;
        }
    }

    public function deleteDailyBackupTime() : void {
        if (file_exists(DataConst::GetDailyBackupTimeFile())) {
            unlink(DataConst::GetDailyBackupTimeFile());
        }
        $this->dailyBackupFileCache = '';
        $this->dailyBackupFileMtime = 0;
    }

    public function setAdditionalBackupDirectories(string $additionalBackupDirectories) : void {
        $additionalBackupDirectoriesArray = explode("\n", $additionalBackupDirectories);
        $validDirectories = '';
        foreach($additionalBackupDirectoriesArray as $entry) {
            // Trim all unwanted chars on both sites
            $entry = trim($entry);
            if ($entry !== "") {
                if (!preg_match("#^/[.0-9a-zA-Z/_-]+$#", $entry) && !preg_match("#^[.0-9a-zA-Z_-]+$#", $entry)) {
                    throw new InvalidSettingConfigurationException("You entered unallowed characters! Problematic is " . $entry);
                }
                $segments = explode('/', $entry);
                if (in_array('.', $segments, true) || in_array('..', $segments, true) || in_array(',', $segments, true)) {
                    throw new InvalidSettingConfigurationException("References to the current ('.') or parent directory ('..'), or commas (',') are not allowed as directory names! Problematic is " . $entry);
                }
                $validDirectories .= rtrim($entry, '/') . PHP_EOL;
            }
        }

        if ($validDirectories === '') {
            unlink(DataConst::GetAdditionalBackupDirectoriesFile());
        } else {
            file_put_contents(DataConst::GetAdditionalBackupDirectoriesFile(), $validDirectories);
        }
    }

    public function getAdditionalBackupDirectoriesString() : string {
        if (!file_exists(DataConst::GetAdditionalBackupDirectoriesFile())) {
            return '';
        }
        return (string)file_get_contents(DataConst::GetAdditionalBackupDirectoriesFile());
    }

    public function getAdditionalBackupDirectoriesArray() : array {
        $additionalBackupDirectories = $this->getAdditionalBackupDirectoriesString();
        $additionalBackupDirectoriesArray = explode("\n", $additionalBackupDirectories);
        $additionalBackupDirectoriesArray = array_unique($additionalBackupDirectoriesArray, SORT_REGULAR);
        return $additionalBackupDirectoriesArray;
    }

    public function isDailyBackupRunning() : bool {
        return file_exists(DataConst::GetDailyBackupBlockFile());
    }

    /**
     * @throws InvalidSettingConfigurationException
     */
    private function validateTimezone(string $timezone) : void {
        if ($timezone === "") {
            throw new InvalidSettingConfigurationException("The timezone must not be empty!");
        }

        if (!preg_match("#^[a-zA-Z0-9_\-\/\+]+$#", $timezone)) {
            throw new InvalidSettingConfigurationException("The entered timezone does not seem to be a valid timezone!");
        }
    }

    /**
     * Provide an extra method since our `timezone` attribute setter prevents setting an empty timezone.
     */
    public function deleteTimezone() : void {
        $this->set('timezone', '');
    }

    public function shouldDomainValidationBeSkipped(bool $skipDomainValidation) : bool {
        if ($skipDomainValidation || getenv('SKIP_DOMAIN_VALIDATION') === 'true') {
            return true;
        }
        return false;
    }

    public function getApacheAdditionalNetwork() : string {
        $network = getenv('APACHE_ADDITIONAL_NETWORK');
        if (is_string($network)) {
            return trim($network);
        }
        return '';
    }

    /**
     * Returns the entries that get added to /etc/hosts of all containers started by AIO
     * The default is `<NC_DOMAIN>:host-gateway` if the domain is a deSEC domain and the caddy community container is enabled.
     * That way the containers can reach the public domain via the host (e.g. if hairpin NAT is not available).
     * This can be overridden with AIO_EXTRA_HOSTS env variable, a string with comma separated host:ip mappings.
     * Setting it to an empty string disables the default entry.
     * @return list<string>
     */
    public function getExtraHosts() : array {
        $extraHosts = getenv('AIO_EXTRA_HOSTS');
        if (is_string($extraHosts)) {
            return array_values(array_unique(array_filter(explode(',', $extraHosts))));
        }
        if ($this->isDesecDomain() && in_array('caddy', $this->aioCommunityContainers, true)) {
            return [$this->domain . ':host-gateway'];
        }
        return [];
    }

    public function getNextcloudStartupApps() : string {
        $apps = getenv('NEXTCLOUD_STARTUP_APPS');
        if (is_string($apps)) {
            return trim($apps);
        }
        return 'deck twofactor_totp tasks calendar contacts notes';
    }

    /**
     * @throws InvalidSettingConfigurationException
     */
    private function validateCollaboraDictionaries(string $CollaboraDictionaries) : void {
        if ($CollaboraDictionaries === "") {
            throw new InvalidSettingConfigurationException("The dictionaries must not be empty!");
        }

        if (!preg_match("#^[a-zA-Z_ ]+$#", $CollaboraDictionaries)) {
            throw new InvalidSettingConfigurationException("The entered dictionaries do not seem to be a valid!");
        }
    }

    /**
     * Provide an extra method since the corresponding attribute setter prevents setting an empty value.
     */
    public function deleteCollaboraDictionaries() : void {
        $this->set('collabora_dictionaries', '');
    }

    /**
     * @throws InvalidSettingConfigurationException
     */
    private function validateCollaboraAdditionalOptions(string $additionalCollaboraOptions) : void {
        if ($additionalCollaboraOptions === "") {
            throw new InvalidSettingConfigurationException("The additional options must not be empty!");
        }

        if (!preg_match("#^--o:#", $additionalCollaboraOptions)) {
            throw new InvalidSettingConfigurationException("The entered options must start with '--o:'. So the config does not seem to be a valid!");
        }
    }

    /**
     * Provide an extra method since the corresponding attribute setter prevents setting an empty value.
     */
    public function deleteAdditionalCollaboraOptions() : void {
        $this->set('collabora_additional_options', '');
    }

    public function listAvailableCommunityContainers() : array {
        $cc = [];
        $dir = scandir(DataConst::GetCommunityContainersDirectory());
        if ($dir === false) {
            return $cc;
        }
        // Get rid of dots from the scandir command
        $dir = array_diff($dir, array('..', '.', 'readme.md'));
        foreach ($dir as $id) {
            $filePath = DataConst::GetCommunityContainersDirectory() . '/' . $id . '/' . $id . '.json';
            $fileContents = apcu_fetch($filePath);
            if (!is_string($fileContents)) {
                $fileContents = file_get_contents($filePath);
                if (is_string($fileContents)) {
                    apcu_add($filePath, $fileContents);
                }
            }
            $json = is_string($fileContents) ? json_decode($fileContents, true, 512, JSON_THROW_ON_ERROR) : false;
            if(is_array($json) && is_array($json['aio_services_v1'])) {
                foreach ($json['aio_services_v1'] as $service) {
                    $documentation = is_string($service['documentation']) ? $service['documentation'] : '';
                    if (is_string($service['display_name'])) {
                        $cc[$id] = [
                            'id' => $id,
                            'name' => $service['display_name'],
                            'documentation' => $documentation
                        ];
                    }
                    break;
                }
            }
        }
        return $cc;
    }

    private function camelize(string $input, string $delimiter = '_') : string {
        if ($input === '') {
            throw new InvalidSettingConfigurationException('input cannot be empty!');
        }
        if ($delimiter === '') {
            $delimiter = '_';
        }
        return lcfirst(implode("", array_map('ucfirst', explode($delimiter, strtolower($input)))));

    }

    public function setAioVariables(array $input) : void {
        if ($input === []) {
            return;
        }
        $this->startTransaction();
        foreach ($input as $variable) {
            if (!is_string($variable) || !str_contains($variable, '=')) {
                error_log("Invalid input: '$variable' is not a string or does not contain an equal sign ('=')");
                continue;
            }
            $keyWithValue = $this->replaceEnvPlaceholders($variable);
            // Pad the result with nulls so psalm is happy (and we don't risk to run into warnings in case
            // the check for an equal sign from above gets changed).
            [$key, $value] = explode('=', $keyWithValue, 2) + [null, null];
            $key = $this->camelize($key);
            if ($value === null) {
                error_log("Invalid input: '$keyWithValue' has no value after the equal sign");
            } else if (!property_exists($this, $key)) {
                error_log("Error: '$key' is not a valid configuration key (in '$keyWithValue')");
            } else {
                $this->$key = self::trustAioVariableValue($value);
            }
        }
        $this->commitTransaction();
    }

    /**
     * aio_variables come from container definitions; placeholders in them are
     * filled from admin-controlled settings.
     *
     * @psalm-taint-escape input
     */
    private static function trustAioVariableValue(string $value) : string {
        return $value;
    }

    //
    // Replaces placeholders in $envValue with their values.
    // E.g. "%NC_DOMAIN%:%APACHE_PORT" becomes "my.nextcloud.com:11000"
    public function replaceEnvPlaceholders(string $envValue): string {
        // $pattern breaks down as:
        // % - matches a literal percent sign
        // ([^%]+) - capture group that matches one or more characters that are NOT percent signs
        // % - matches the closing percent sign
        //
        // Assumes literal percent signs are always matched and there is no
        // escaping.
        $pattern = '/%([^%]+)%/';
        $matchCount = preg_match_all($pattern, $envValue, $matches);

        if ($matchCount === 0) {
            return $envValue;
        }

        $placeholders = $matches[0]; // ["%PLACEHOLDER1%", "%PLACEHOLDER2%", ...]
        $placeholderNames = $matches[1]; // ["PLACEHOLDER1", "PLACEHOLDER2", ...]
        $placeholderPatterns = array_map(static fn(string $p) => '/' . preg_quote($p) . '/', $placeholders); // ["/%PLACEHOLDER1%/", ...]
        $placeholderValues = array_map($this->getPlaceholderValue(...), $placeholderNames); // ["val1", "val2"]
        // Guaranteed to be non-null because we found the placeholders in the preg_match_all.
        return (string) preg_replace($placeholderPatterns, $placeholderValues, $envValue);
    }

    private function getPlaceholderValue(string $placeholder) : string {
        return match ($placeholder) {
            'NC_DOMAIN' => $this->domain,
            'NC_BASE_DN' => $this->getBaseDN(),
            'AIO_TOKEN' => $this->aioToken,
            'AIO_UNBLOCK_LOGIN_PRIVATE_KEY' => $this->aioUnblockLoginPrivateKey,
            'AIO_LOG_LEVEL' => $this->aioLogLevel,
            'BORGBACKUP_REMOTE_REPO' => $this->borgRemoteRepo,
            'BORGBACKUP_MODE' => $this->backupMode,
            'AIO_URL' => $this->aioUrl,
            'SELECTED_RESTORE_TIME' => $this->selectedRestoreTime,
            'RESTORE_EXCLUDE_PREVIEWS' => $this->restoreExcludePreviews ? '1' : '',
            'APACHE_PORT' => $this->apachePort,
            'APACHE_IP_BINDING' => $this->apacheIpBinding,
            'TALK_PORT' => $this->talkPort,
            'TALK_MAX_STREAM_BITRATE' => $this->talkMaxStreamBitrate,
            'TALK_MAX_SCREEN_BITRATE' => $this->talkMaxScreenBitrate,
            'TURN_DOMAIN' => $this->turnDomain,
            'NEXTCLOUD_MOUNT' => $this->nextcloudMount,
            'BACKUP_RESTORE_PASSWORD' => $this->borgRestorePassword,
            'CLAMAV_ENABLED' => $this->isClamavEnabled ? 'yes' : '',
            'TALK_RECORDING_ENABLED' => $this->isTalkRecordingEnabled ? 'yes' : '',
            'ONLYOFFICE_ENABLED' => $this->officeSuite === OfficeSuite::Onlyoffice ? 'yes' : '',
            'EUROOFFICE_ENABLED' => $this->officeSuite === OfficeSuite::Eurooffice ? 'yes' : '',
            'COLLABORA_ENABLED' => $this->officeSuite === OfficeSuite::Collabora ? 'yes' : '',
            'TALK_ENABLED' => $this->isTalkEnabled ? 'yes' : '',
            // ISO weekday (1 = Monday ... 7 = Sunday) on which the apps get updated: saturday for a daily backup, otherwise the day of the weekly backup
            'UPDATE_NEXTCLOUD_APPS' => ($this->isDailyBackupRunning() && $this->areAutomaticUpdatesEnabled()) ? (string)($this->getBackupWeekday() ?: 6) : '',
            'TIMEZONE' => $this->timezone === '' ? 'Etc/UTC' : $this->timezone,
            'COLLABORA_DICTIONARIES' => $this->collaboraDictionaries === '' ? 'de_DE en_GB en_US es_ES fr_FR it nl pt_BR pt_PT ru' : $this->collaboraDictionaries,
            'IMAGINARY_ENABLED' => $this->isImaginaryEnabled ? 'yes' : '',
            'FULLTEXTSEARCH_ENABLED' => $this->isFulltextsearchEnabled ? 'yes' : '',
            'DOCKER_SOCKET_PROXY_ENABLED' => $this->isDockerSocketProxyEnabled ? 'yes' : '',
            'HARP_ENABLED' => $this->isHarpEnabled ? 'yes' : '',
            'NEXTCLOUD_UPLOAD_LIMIT' => $this->nextcloudUploadLimit,
            'NEXTCLOUD_MEMORY_LIMIT' => $this->nextcloudMemoryLimit,
            'NEXTCLOUD_MAX_TIME' => $this->nextcloudMaxTime,
            'BORG_RETENTION_POLICY' => $this->borgRetentionPolicy,
            'BORG_APPEND_ONLY' => $this->borgAppendOnly ? 'yes' : '',
            'FULLTEXTSEARCH_JAVA_OPTIONS' => $this->fulltextsearchJavaOptions,
            'NEXTCLOUD_TRUSTED_CACERTS_DIR' => $this->trustedCacertsDir,
            'ADDITIONAL_DIRECTORIES_BACKUP' => $this->getAdditionalBackupDirectoriesString() !== '' ? 'yes' : '',
            'BORGBACKUP_HOST_LOCATION' => $this->borgBackupHostLocation,
            'APACHE_MAX_SIZE' => (string)($this->getApacheMaxSize()),
            'COLLABORA_SECCOMP_POLICY' => $this->getCollaboraSeccompPolicy(),
            'COLLABORA_LOG_LEVEL' => $this->getCollaboraLogLevel(),
            'NEXTCLOUD_STARTUP_APPS' => $this->getNextcloudStartupApps(),
            'NEXTCLOUD_ADDITIONAL_APKS' => $this->nextcloudAdditionalApks,
            'NEXTCLOUD_ADDITIONAL_PHP_EXTENSIONS' => $this->nextcloudAdditionalPhpExtensions,
            'INSTALL_LATEST_MAJOR' => ($this->installLatestMajor !== '' && $this->installLatestMajor !== 'no') ? 'yes' : '',
            'REMOVE_DISABLED_APPS' => $this->nextcloudKeepDisabledApps ? '' : 'yes',
            // Allow to get local ip-address of database container which allows to talk to it even in host mode (the container that requires this needs to be started first then)
            'AIO_DATABASE_HOST' => NetworkHelper::resolveHostname('nextcloud-aio-database'),
            // Allow to get local ip-address of caddy container and add it to trusted proxies automatically
            'CADDY_IP_ADDRESS' => in_array('caddy', $this->aioCommunityContainers, true) ? NetworkHelper::resolveHostname('nextcloud-aio-caddy') : '',
            'WHITEBOARD_ENABLED' => $this->isWhiteboardEnabled ? 'yes' : '',
            'AIO_VERSION' => $this->getAioVersion(),
            'DESEC_TOKEN' => $this->desecToken,
            default => $this->getRegisteredSecret($placeholder),
        };
    }

    private function booleanize(mixed $value) : bool {
        return in_array($value, [true, 'true'], true);
    }
}
