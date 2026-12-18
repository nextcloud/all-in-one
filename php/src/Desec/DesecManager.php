<?php
declare(strict_types=1);

namespace AIO\Desec;

use AIO\Data\ConfigurationManager;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use Psr\Http\Message\ResponseInterface;

class DesecManager {
    private const int MAX_SLUG_ATTEMPTS = 5;
    private const int SLUG_BYTES = 5; // bin2hex → 10-char slug
    private const string SLUG_PATTERN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/';
    private const string API_TOKEN_NAME = 'Nextcloud AIO';
    private const int RENEWAL_INTERVAL = 24 * 60 * 60;

    private Client $guzzleClient;

    public function __construct(
        private readonly ConfigurationManager $configurationManager,
    ) {
        $this->guzzleClient = new Client([
            'timeout' => 15,
            'connect_timeout' => 10,
            'http_errors' => false,
        ]);
    }

    /**
     * Full registration flow: validates inputs, creates an account if needed,
     * registers the domain, enables required containers, and updates the DNS record.
     *
     * When $password is non-empty the user is logging into an existing deSEC account
     * rather than creating a new one. When $password is empty a new account is created
     * with a randomly generated password (unless an account was already registered in a
     * previous attempt).
     *
     * @return bool true when the domain was fully registered; false when a new account was
     *         just created and we are now awaiting the user's email verification (a normal,
     *         non-error outcome — the awaiting-verification UI explains the next step).
     * @throws \Exception on any validation or API error
     */
    public function register(string $email, string $slug, string $password = ''): bool {
        if ($this->configurationManager->domain !== '') {
            throw new \Exception('A domain is already configured. Reset the AIO instance first to register a new domain.');
        }

        // Persist the requested slug so the form can pre-fill it when it re-renders on the
        // next step of the flow. Cleared once a domain is set. While a new account is awaiting
        // verification the slug is fixed (the domain was requested together with the account),
        // so whatever the form posts is ignored in favour of the stored one.
        if (!$this->configurationManager->isDesecAwaitingVerification()) {
            $this->configurationManager->desecSlug = $this->validateSlug($slug);
        }

        [$token, $isNewAccount] = $this->obtainToken($email, $password);

        // An empty token means a brand-new account was created but its email is not yet
        // verified. That is not an error: the account state is already persisted, so report
        // "awaiting verification" to the caller and let it re-render the awaiting UI.
        if ($token === '') {
            return false;
        }

        // For an AIO-created account the domain was requested at signup and deSEC created it
        // when the user activated the account, so it already exists. The stored slug is the
        // actual slug then (a random one is drawn before signup). Confirm it with a single GET
        // and fall back to creating it only if it is missing (e.g. a registration that was
        // started with an older AIO version, where the domain was created after login).
        $domain = '';
        if ($isNewAccount && $this->configurationManager->desecSlug !== '') {
            $candidate = $this->configurationManager->desecSlug . ConfigurationManager::DEDYN_SUFFIX;
            if ($this->ownsDomain($token, $candidate)) {
                $domain = $candidate;
            }
        }
        if ($domain === '') {
            $domain = $this->registerDomain($token, $this->configurationManager->desecSlug);
        }

        if ($isNewAccount) {
            $this->createWildcardCname($token, $domain);
        }

        // Everything that needs the broad permissions of the login token is done. Replace it
        // with a long-lived, minimally privileged API token. The login token stays stored and
        // valid until the domain is set, so that a failure in between can simply be retried.
        ['id' => $apiTokenId, 'token' => $apiToken] = $this->createDynDnsToken($token, $domain);

        $this->configurationManager->aioCommunityContainers = ["caddy", "dnsmasq"];
        try {
            $this->configurationManager->setDomain($domain, true);
        } catch (\Exception $e) {
            $this->deleteTokenOrFail($token, $apiTokenId);
            throw $e;
        }

        $this->configurationManager->startTransaction();
        $this->configurationManager->desecToken = $apiToken;
        // Registration is complete; the stored slug is no longer needed.
        $this->configurationManager->desecSlug = '';
        $this->configurationManager->commitTransaction();

        $this->logout($token);
        $this->updateIpIfDesecDomain();

        return true;
    }

    /**
     * Abandons a registration that is awaiting email verification, so the user can start
     * over. Needed when the verification mail never arrived, the link expired, or deSEC
     * could not create the requested domain at activation time (the name was taken in the
     * meantime), in which case deSEC deletes the pending account and logging in will never
     * succeed. After such a deletion the same address can be reused right away. While an
     * account is still pending, however, deSEC sends no further registration mail to its
     * address for about a day, so starting over then needs a different address; the UI says so.
     *
     * @throws \Exception when there is no pending registration to abandon
     */
    public function resetPendingRegistration(): void {
        if (!$this->configurationManager->isDesecAwaitingVerification()) {
            throw new \Exception('There is no pending deSEC registration to reset.');
        }

        $this->configurationManager->startTransaction();
        $this->configurationManager->desecEmail    = '';
        $this->configurationManager->desecPassword = '';
        $this->configurationManager->desecSlug     = '';
        $this->configurationManager->commitTransaction();
    }

    /**
     * Resolves the deSEC token to use for domain registration, creating or
     * logging into an account as needed.
     *
     * The token returned here is a *login* token: it carries the permissions domain
     * registration needs but expires after 7 days, so register() exchanges it for a
     * long-lived API token (see createDynDnsToken()) once the domain is set up.
     *
     * deSEC's POST /auth/ endpoint does NOT return a token: it replies 202 and
     * emails a verification link. A token can only be obtained from /auth/login/
     * once the email has been verified. This method therefore drives a small
     * state machine across multiple form submissions:
     *
     *  - A token is already stored (a previous attempt got past account setup but
     *    failed at domain registration) → reuse it.
     *  - The user supplied a password → log in to their existing, verified account.
     *  - We are awaiting verification of an account we created earlier → try to log
     *    in with the stored credentials; succeed once the email is verified,
     *    otherwise ask the user to verify and try again.
     *  - Otherwise → create a new account (requesting the domain along with it) and
     *    ask the user to verify their email.
     *
     * @return array{0: string, 1: bool} the token and whether it belongs to a
     *         freshly created (AIO-managed) account, which controls wildcard setup.
     * @throws \Exception with a user-facing message when verification is pending or on any API error
     */
    private function obtainToken(string $email, string $password): array {
        if ($this->configurationManager->isDesecAccountRegistered()) {
            return [$this->configurationManager->desecToken, false];
        }

        $validatedPassword = trim($password);

        // An account we created earlier is awaiting email verification.
        if ($this->configurationManager->isDesecAwaitingVerification()) {
            $storedEmail    = $this->configurationManager->desecEmail;
            // Prefer a freshly entered password (e.g. the user changed it), else the generated one.
            $userSuppliedPassword = $validatedPassword !== '';
            $loginPassword  = $userSuppliedPassword ? $validatedPassword : $this->configurationManager->desecPassword;
            $token          = $this->loginAfterVerification($storedEmail, $loginPassword);
            // Storing the token flips the state from "awaiting verification" to "account
            // registered" (see ConfigurationManager::isDesecAwaitingVerification()).
            $this->configurationManager->desecToken = $token;
            // If the user logged in with their own password (the email already had a deSEC
            // account, so no AIO account was created), the previously generated password is
            // wrong and must not be persisted or later revealed. Clear it so a stored,
            // non-empty password reliably means "AIO generated this account".
            if ($userSuppliedPassword) {
                $this->configurationManager->desecPassword = '';
            }
            return [$token, !$userSuppliedPassword];
        }

        $validatedEmail = $this->validateEmail($email);

        if ($validatedPassword !== '') {
            // The user supplied their existing deSEC password — log in instead of registering.
            // Store an empty password: the token is all we need; the user's password must not be persisted.
            $token = $this->loginAccount($validatedEmail, $validatedPassword);
            $this->saveAccountCredentials($token, '', $validatedEmail);
            return [$token, false];
        }

        $this->registerAccountWithDomain($validatedEmail, $this->configurationManager->desecSlug);

        // This is not an error: the account was requested successfully and we now wait for
        // the user to verify their email. Signal it with an empty token so register() can
        // stop cleanly and the caller can re-render the awaiting-verification UI (which
        // already explains the next step) instead of surfacing an error toast.
        return ['', true];
    }

    /**
     * Creates a new deSEC account and requests the dedyn.io domain along with it.
     *
     * deSEC validates the domain name as part of the signup request: when the name is
     * unavailable it answers 400 and creates no account, so the user gets immediate
     * feedback and can pick another name. When $slug is empty a random slug is drawn and
     * the signup is retried with a fresh one up to MAX_SLUG_ATTEMPTS times. The domain
     * itself is created by deSEC when the user activates the account via the emailed link.
     *
     * On success the generated password, the email and the slug that was actually
     * requested are persisted; that is exactly the "awaiting verification" state, see
     * ConfigurationManager::isDesecAwaitingVerification().
     *
     * @throws \Exception if the requested slug is unavailable, on network failure, or after exhausting random attempts
     */
    private function registerAccountWithDomain(string $email, string $slug): void {
        // 24 random bytes → 48-char hex password; satisfies deSEC's minimum length and lets
        // the user log in at desec.io if they ever need to.
        $generatedPassword = bin2hex(random_bytes(24));

        $random   = $slug === '';
        $attempts = $random ? self::MAX_SLUG_ATTEMPTS : 1;

        for ($i = 0; $i < $attempts; $i++) {
            $candidate = $random ? bin2hex(random_bytes(self::SLUG_BYTES)) : $slug;
            $domain    = $candidate . ConfigurationManager::DEDYN_SUFFIX;

            try {
                $this->registerAccount($email, $generatedPassword, $domain);
            } catch (DomainUnavailableException $e) {
                if ($random) {
                    // Random slug collided with an existing name — try another.
                    continue;
                }
                throw new \Exception('"' . $domain . '" is not available: ' . $e->getMessage() . ' Please choose a different subdomain and try again.');
            }

            $this->configurationManager->startTransaction();
            $this->configurationManager->desecPassword = $generatedPassword;
            $this->configurationManager->desecEmail    = $email;
            $this->configurationManager->desecSlug     = $candidate;
            $this->configurationManager->commitTransaction();
            return;
        }

        throw new \Exception('Could not find a free dedyn.io domain after ' . self::MAX_SLUG_ATTEMPTS . ' attempts. Please try again.');
    }

    /**
     * Validates an email address string.
     *
     * @throws \Exception if the email is empty or syntactically invalid
     */
    private function validateEmail(string $email): string {
        $email = trim($email);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \Exception('Please provide a valid email address.');
        }
        return $email;
    }

    /**
     * Validates an optional subdomain slug.
     * Returns an empty string when the caller wants a randomly generated slug.
     *
     * @throws \Exception if the slug is non-empty but does not match the allowed pattern
     * @psalm-taint-escape ssrf
     */
    private function validateSlug(string $slug): string {
        $slug = trim($slug);
        if ($slug !== '' && !preg_match(self::SLUG_PATTERN, $slug)) {
            throw new \Exception(
                'The desired subdomain must contain only lowercase letters, digits and hyphens, '
                . 'be between 1 and 63 characters long, and must not start or end with a hyphen.'
            );
        }
        return $slug;
    }

    /**
     * Requests creation of a new deSEC account together with a domain.
     *
     * deSEC replies 202 Accepted and emails a verification link; no API token is
     * returned here and the account is unusable until the email is verified. The
     * domain is created by deSEC once the user activates the account. For privacy
     * reasons deSEC also returns 202 when the email is already registered (without
     * sending a mail or touching the domain), so a 202 cannot be treated as proof of a
     * new account. The captcha field is omitted; deSEC requires it only at
     * email-verification time, which the user completes in the browser via the emailed link.
     *
     * @throws DomainUnavailableException if deSEC rejects the domain name (no account is created then)
     * @throws \Exception on network failure or an unexpected HTTP response
     */
    public function registerAccount(string $email, string $password, string $domain): void {
        try {
            $res = $this->guzzleClient->post($this->configurationManager->desecApiBase . '/auth/', [
                'json' => ['email' => $email, 'password' => $password, 'domain' => $domain],
            ]);
        } catch (TransferException $e) {
            throw new \Exception('Could not reach the deSEC API: ' . $e->getMessage());
        }

        $code = $res->getStatusCode();

        if ($code === 202) {
            return;
        }

        $body = $res->getBody()->getContents();

        if ($code === 400) {
            // Validation errors are keyed by field; a problem with the domain name (taken,
            // reserved, ...) is reported under "domain".
            $data = json_decode($body, true);
            if (is_array($data) && isset($data['domain']) && is_array($data['domain'])) {
                throw new DomainUnavailableException(implode(' ', array_map('strval', $data['domain'])));
            }
        }

        throw new \Exception('Unexpected response from deSEC during account registration (HTTP ' . $code . '): ' . $body);
    }

    /**
     * Attempts to log in after the user was asked to verify a freshly created account.
     *
     * A login failure here has three common causes that we cannot tell apart, because
     * deSEC returns 202 both for a genuinely new account and for one whose email was
     * already registered (to prevent email enumeration):
     *   1. The account is new but its email has not been verified yet.
     *   2. The email already belonged to an existing deSEC account, so no new account
     *      (and no verification mail) was created and our generated password is wrong.
     *   3. The requested domain could not be created when the user clicked the link
     *      (e.g. the name was taken in the meantime), so deSEC deleted the pending account.
     * The message covers all three and points to the fix for each.
     *
     * @throws \Exception with a friendly hint when login is not yet possible
     */
    private function loginAfterVerification(string $email, string $password): string {
        try {
            return $this->loginAccount($email, $password);
        } catch (\Exception $e) {
            throw new \Exception(
                'Could not log in to deSEC for ' . $email . ' yet. Things to check:' . "\n"
                . '• If deSEC emailed you a verification link, please click it and then try again.' . "\n"
                . '• If this email already had a deSEC account, no new account was created. '
                . 'In that case, enter your existing deSEC password in the password field below and try again.' . "\n"
                . '• If the verification link reported that the domain could not be created, the pending '
                . 'account was deleted by deSEC. Use "Start over" below to try again with a different subdomain.'
            );
        }
    }

    /**
     * Authenticates with an existing deSEC account and returns the API token issued for it.
     *
     * @throws \Exception on invalid credentials, network failure, or an unexpected HTTP response
     */
    public function loginAccount(string $email, string $password): string {
        try {
            $res = $this->guzzleClient->post($this->configurationManager->desecApiBase . '/auth/login/', [
                'json' => ['email' => $email, 'password' => $password],
            ]);
        } catch (TransferException $e) {
            throw new \Exception('Could not reach the deSEC API: ' . $e->getMessage());
        }

        $code = $res->getStatusCode();
        $body = $res->getBody()->getContents();

        if ($code === 400 || $code === 403) {
            throw new \Exception('Could not log in to deSEC: invalid email address or password.');
        }

        if ($code !== 200 && $code !== 201) {
            throw new \Exception('Unexpected response from deSEC during login (HTTP ' . $code . '): ' . $body);
        }

        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !isset($data['token']) || !is_string($data['token'])) {
            throw new \Exception('Could not extract the API token from the deSEC login response. Please try again.');
        }

        return $data['token'];
    }

    /**
     * Creates a long-lived API token scoped to the dynamic-DNS update of $domain.
     *
     * Login tokens expire 7 days after creation (or after 1 hour unused) and carry broad
     * permissions (token management, domain creation and deletion). The DNS record update
     * that runs every 10 minutes only needs to write the apex A and AAAA records of the
     * registered domain, so create a dedicated token with deSEC's defaults — no expiry, no
     * account-level permissions — and restrict it to exactly those two records. The caller
     * logs the login token out once the new token is stored.
     *
     * @return array{id: string, token: string}
     * @throws \Exception on network failure or an unexpected HTTP response
     */
    private function createDynDnsToken(string $loginToken, string $domain): array {
        $apiToken = $this->createApiToken($loginToken);
        try {
            $this->restrictTokenToDynDns($loginToken, $apiToken['id'], $domain);
        } catch (\Exception $e) {
            // Do not leave a half-restricted (or unrestricted) token behind.
            $this->deleteTokenOrFail($loginToken, $apiToken['id']);
            throw $e;
        }
        return $apiToken;
    }

    /**
     * Creates a new API token with deSEC's default settings (never expires, may not manage
     * tokens or create/delete domains). Returns its id and its secret, which deSEC reveals
     * only once.
     *
     * @return array{id: string, token: string}
     * @throws \Exception on network failure or an unexpected HTTP response
     */
    private function createApiToken(string $loginToken): array {
        try {
            $res = $this->guzzleClient->post($this->configurationManager->desecApiBase . '/auth/tokens/', [
                'headers' => ['Authorization' => 'Token ' . $loginToken],
                'json'    => ['name' => self::API_TOKEN_NAME],
            ]);
        } catch (TransferException $e) {
            throw new \Exception('Could not reach the deSEC API: ' . $e->getMessage());
        }

        $code = $res->getStatusCode();
        $body = $res->getBody()->getContents();

        if ($code !== 201) {
            throw new \Exception('Unexpected response from deSEC while creating an API token (HTTP ' . $code . '): ' . $body);
        }

        $data  = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $id    = is_array($data) && isset($data['id']) && is_string($data['id']) ? $data['id'] : '';
        $token = is_array($data) && isset($data['token']) && is_string($data['token']) ? $data['token'] : '';
        // The id becomes part of request paths; deSEC token ids are UUIDs, so accept only that shape.
        if ($token === '' || !preg_match('/^[0-9a-f-]{1,64}$/', $id)) {
            throw new \Exception('Could not extract the API token from the deSEC response. Please try again.');
        }

        /** @psalm-taint-escape ssrf */
        $safeId = $id;

        return ['id' => $safeId, 'token' => $token];
    }

    /**
     * Scopes a token to writing the apex A and AAAA records of one domain, which the
     * dynamic-DNS update needs, and its TXT records, which the Caddy community container
     * needs for the ACME DNS-01 challenge (_acme-challenge records of the domain and its
     * subdomains). deSEC requires a default policy (all fields null) before any
     * specific one; making it deny-by-default turns the token into a restricted one that
     * cannot touch other records, other domains, or the account.
     *
     * @throws \Exception on network failure or an unexpected HTTP response
     */
    private function restrictTokenToDynDns(string $loginToken, string $tokenId, string $domain): void {
        $policies = [
            ['domain' => null,    'subname' => null, 'type' => null,   'perm_write' => false],
            ['domain' => $domain, 'subname' => '',   'type' => 'A',    'perm_write' => true],
            ['domain' => $domain, 'subname' => '',   'type' => 'AAAA', 'perm_write' => true],
            ['domain' => $domain, 'subname' => null, 'type' => 'TXT',  'perm_write' => true],
        ];

        foreach ($policies as $policy) {
            try {
                $res = $this->guzzleClient->post($this->configurationManager->desecApiBase . '/auth/tokens/' . $tokenId . '/policies/rrsets/', [
                    'headers' => ['Authorization' => 'Token ' . $loginToken],
                    'json'    => $policy,
                ]);
            } catch (TransferException $e) {
                throw new \Exception('Could not reach the deSEC API: ' . $e->getMessage());
            }

            $code = $res->getStatusCode();
            if ($code !== 201) {
                throw new \Exception('Unexpected response from deSEC while restricting the API token (HTTP ' . $code . '): ' . $res->getBody()->getContents());
            }
        }
    }

    /**
     * Deletes a token that AIO created but must not keep, trying twice. If it cannot be
     * deleted, the user has to do so, since it may not be restricted yet.
     *
     * @throws \Exception naming the token when it could not be deleted
     */
    private function deleteTokenOrFail(string $loginToken, string $tokenId): void {
        if ($this->deleteToken($loginToken, $tokenId) || $this->deleteToken($loginToken, $tokenId)) {
            return;
        }
        throw new \Exception(
            'Setting up the deSEC API token failed, and AIO could not delete the unfinished token again. '
            . 'Please log in at https://desec.io, delete the token named "' . self::API_TOKEN_NAME . '" with the id '
            . $tokenId . ' under "Token Management", and try again.'
        );
    }

    /**
     * Deletes a token.
     *
     * @return bool whether the token is gone
     */
    private function deleteToken(string $loginToken, string $tokenId): bool {
        try {
            $res = $this->guzzleClient->delete($this->configurationManager->desecApiBase . '/auth/tokens/' . $tokenId . '/', [
                'headers' => ['Authorization' => 'Token ' . $loginToken],
            ]);
        } catch (TransferException $e) {
            error_log('Could not delete the deSEC token ' . $tokenId . ': ' . $e->getMessage());
            return false;
        }

        $code = $res->getStatusCode();
        if ($code !== 204) {
            error_log('Unexpected response from deSEC while deleting token ' . $tokenId . ' (HTTP ' . $code . '): ' . $res->getBody()->getContents());
            return false;
        }
        return true;
    }

    /**
     * Deletes the account's API tokens that AIO created earlier, except $keepTokenId.
     * Best effort: a leftover token is restricted to the dynDNS update and only logged.
     */
    private function deleteOtherAioTokens(string $loginToken, string $keepTokenId): void {
        try {
            $res = $this->guzzleClient->get($this->configurationManager->desecApiBase . '/auth/tokens/', [
                'headers' => ['Authorization' => 'Token ' . $loginToken],
            ]);
            $code = $res->getStatusCode();
            $body = $res->getBody()->getContents();
            if ($code !== 200) {
                throw new \Exception('HTTP ' . $code . ': ' . $body);
            }
            $tokens = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Exception $e) {
            error_log('Could not list the deSEC tokens to delete outdated ones: ' . $e->getMessage());
            return;
        }

        foreach (is_array($tokens) ? $tokens : [] as $token) {
            if (!is_array($token) || ($token['name'] ?? null) !== self::API_TOKEN_NAME
                || !is_string($token['id'] ?? null) || !preg_match('/^[0-9a-f-]{1,64}$/', $token['id'])
                || $token['id'] === $keepTokenId) {
                continue;
            }
            /** @psalm-taint-escape ssrf */
            $tokenId = $token['id'];
            $this->deleteToken($loginToken, $tokenId);
        }
    }

    /**
     * Invalidates a login token. Best effort: a login token expires on its own within 7 days,
     * so failing to revoke it early is logged but does not abort the registration.
     */
    private function logout(string $loginToken): void {
        try {
            $res = $this->guzzleClient->post($this->configurationManager->desecApiBase . '/auth/logout/', [
                'headers' => ['Authorization' => 'Token ' . $loginToken],
            ]);
        } catch (TransferException $e) {
            error_log('Could not log out of deSEC: ' . $e->getMessage());
            return;
        }

        $code = $res->getStatusCode();
        if ($code < 200 || $code >= 300) {
            error_log('Unexpected response from deSEC during logout (HTTP ' . $code . '): ' . $res->getBody()->getContents());
        }
    }

    /**
     * Registers a dedyn.io domain for the authenticated account.
     * When $slug is empty a random 10-character slug is tried up to MAX_SLUG_ATTEMPTS times.
     *
     * Used for existing deSEC accounts the user logged into (an AIO-created account gets
     * its domain at signup instead, see registerAccountWithDomain()).
     *
     * When a specific slug is requested and creation fails because the name is unavailable
     * (HTTP 400/409) or the account's domain limit is reached (HTTP 403), the domain may
     * already belong to this very account — a user reusing a slug they registered earlier.
     * In that case we reuse the existing domain instead of failing, so an existing-account
     * login can point AIO at a domain the user already owns. (deSEC returns 400 when a name
     * conflicts with another user's zone and 403 once the per-account domain limit is hit;
     * both look like a failure here even though the user owns the name.)
     *
     * deSEC also answers 400 when the account already holds a dedyn.io domain under another
     * name (only one is allowed per account). It states the reason in the response, which is
     * passed on to the user.
     *
     * @return string the fully-qualified domain name that was registered
     * @throws \Exception if deSEC rejects the name, on network failure, or after exhausting random attempts
     */
    public function registerDomain(string $token, string $slug): string {
        $random   = $slug === '';
        $attempts = $random ? self::MAX_SLUG_ATTEMPTS : 1;

        for ($i = 0; $i < $attempts; $i++) {
            $domain = ($random ? bin2hex(random_bytes(self::SLUG_BYTES)) : $slug) . ConfigurationManager::DEDYN_SUFFIX;

            try {
                $res = $this->guzzleClient->post($this->configurationManager->desecApiBase . '/domains/', [
                    'headers' => ['Authorization' => 'Token ' . $token],
                    'json'    => ['name' => $domain],
                ]);
            } catch (TransferException $e) {
                throw new \Exception('Could not reach the deSEC API: ' . $e->getMessage());
            }

            $code = $res->getStatusCode();

            if ($code === 201) {
                return $domain;
            }

            $body = $res->getBody()->getContents();

            // For a user-specified slug, the name may be unavailable (400/409) or the account's
            // domain limit may be reached (403) precisely because the user already owns this
            // domain. Reuse it rather than failing.
            if (!$random && ($code === 400 || $code === 403 || $code === 409)) {
                if ($this->ownsDomain($token, $domain)) {
                    return $domain;
                }
                if ($code === 403) {
                    throw new \Exception(
                        'Your deSEC account has reached its domain limit and "' . $domain . '" is not '
                        . 'one of your existing domains. Remove an unused domain at desec.io, or contact '
                        . 'deSEC support to raise the limit, then try again.'
                    );
                }
            }

            // A 400 has several causes (name taken or reserved, or the account already has its
            // one dedyn.io domain) that only deSEC's message tells apart. Retrying with another
            // random slug cannot fix the latter, so this ends the attempts either way.
            if ($code === 400) {
                $reason = $this->nameRejectionReason($body);
                if ($reason !== '') {
                    throw new \Exception('deSEC could not register "' . $domain . '": ' . $reason);
                }
            }

            if ($code === 409) {
                if (!$random) {
                    throw new \Exception('"' . $domain . '" is already taken. Please choose a different subdomain and try again.');
                }
                // Random slug collided with an existing name — try another.
                continue;
            }

            throw new \Exception('Unexpected response from deSEC during domain registration (HTTP ' . $code . '): ' . $body);
        }

        throw new \Exception('Could not register a free dedyn.io domain after ' . self::MAX_SLUG_ATTEMPTS . ' attempts. Please try again.');
    }

    /**
     * Extracts deSEC's explanation from the body of a 400 response to a domain creation.
     * Validation errors are keyed by field; those about the domain name are under "name".
     *
     * @return string the explanation, or an empty string when the body carries none
     */
    private function nameRejectionReason(string $body): string {
        $data = json_decode($body, true);
        if (!is_array($data) || !isset($data['name']) || !is_array($data['name'])) {
            return '';
        }
        return implode(' ', array_map('strval', $data['name']));
    }

    /**
     * Checks whether the authenticated account already owns the given domain.
     *
     * GET /domains/{name}/ returns 200 only for a domain the token's account owns, 404
     * otherwise. Used to confirm the domain deSEC created at account activation, and to
     * recover from a failed creation when the user is reusing a slug they registered earlier.
     *
     * @throws \Exception on network failure or an unexpected HTTP response
     */
    private function ownsDomain(string $token, string $domain): bool {
        try {
            $res = $this->guzzleClient->get($this->configurationManager->desecApiBase . '/domains/' . $domain . '/', [
                'headers' => ['Authorization' => 'Token ' . $token],
            ]);
        } catch (TransferException $e) {
            throw new \Exception('Could not reach the deSEC API: ' . $e->getMessage());
        }

        $code = $res->getStatusCode();

        if ($code === 200) {
            return true;
        }

        if ($code === 404) {
            return false;
        }

        throw new \Exception('Unexpected response from deSEC while checking domain ownership (HTTP ' . $code . '): ' . $res->getBody()->getContents());
    }

    /**
     * Creates a wildcard CNAME rrset (*.domain → domain.) for a newly registered domain.
     * Errors are logged but do not abort the overall registration.
     */
    private function createWildcardCname(string $token, string $domain): void {
        try {
            $res = $this->guzzleClient->post($this->configurationManager->desecApiBase . '/domains/' . $domain . '/rrsets/', [
                'headers' => ['Authorization' => 'Token ' . $token],
                'json'    => [
                    'subname' => '*',
                    'type'    => 'CNAME',
                    'ttl'     => 3600,
                    'records' => [$domain . '.'],
                ],
            ]);
        } catch (TransferException $e) {
            error_log('Could not create wildcard CNAME for ' . $domain . ': ' . $e->getMessage());
            return;
        }

        $code = $res->getStatusCode();
        if ($code !== 201) {
            error_log('Unexpected response when creating wildcard CNAME for ' . $domain . ' (HTTP ' . $code . '): ' . $res->getBody()->getContents());
        }
    }

    /**
     * Persists deSEC account credentials to the AIO configuration atomically.
     */
    public function saveAccountCredentials(string $token, string $password, string $email): void {
        $this->configurationManager->startTransaction();
        $this->configurationManager->desecToken    = $token;
        $this->configurationManager->desecPassword = $password;
        $this->configurationManager->desecEmail    = $email;
        $this->configurationManager->commitTransaction();
    }

    /**
     * Replaces the stored token with one the user created at desec.io. The token is only
     * stored when deSEC accepts a dynamic-DNS update with it, which also brings the DNS
     * records up to date right away.
     *
     * @throws \Exception with a user-facing message when the token is not usable
     */
    public function replaceToken(string $token): void {
        if (!$this->configurationManager->isDesecDomain()) {
            throw new \Exception('The configured domain is not managed via deSEC.');
        }

        $token  = trim($token);
        $domain = $this->configurationManager->domain;
        if (!preg_match('/^[A-Za-z0-9._~+\/=-]{1,256}$/', $token)) {
            throw new \Exception('Please enter the token that deSEC showed when you created it.');
        }

        $myIps = $this->prepareIpUpdate($domain)['ips'] ?? null;
        if ($myIps === null) {
            throw new \Exception('Could not determine the public IP address of this server, so the token cannot be tested. Please try again later.');
        }

        try {
            $res = $this->sendIpUpdate($domain, $myIps, $token);
        } catch (\Exception $e) {
            throw new \Exception('Could not reach deSEC: ' . $e->getMessage());
        }
        $status = trim($res->getBody()->getContents());

        if ($res->getStatusCode() === 401) {
            throw new \Exception('deSEC rejected the token. Please check that it was copied completely.');
        }
        if (!$this->isSuccessfulUpdate($res->getStatusCode(), $status)) {
            throw new \Exception('deSEC did not accept a DNS update for ' . $domain . ' with this token (HTTP '
                . $res->getStatusCode() . '). Please check that the token belongs to the deSEC account that owns the domain '
                . 'and that it may write the A, AAAA and TXT records of the domain.');
        }

        $this->configurationManager->desecToken = $token;
        $this->configurationManager->desecContainersRestartRecommended = true;
        $this->recordIpUpdate($domain, $myIps, $status);
    }

    /**
     * Updates the deSEC dynamic-DNS records with the current public IPs, but only when
     * they differ from what DNS currently answers for the domain.
     *
     * deSEC's terms of use ask clients to only send update requests when there is
     * something to update (https://github.com/nextcloud/all-in-one/discussions/8997).
     * We therefore look up the current public addresses via deSEC's check-IP services
     * and compare them to the domain's A/AAAA records.
     *
     * Does nothing when the configured domain is not a deSEC-managed dedyn.io domain.
     *
     * When deSEC rejects the stored token, it is renewed if possible (see renewToken()) and
     * the update is retried. Since the Caddy community container relies on the token for its
     * certificates, the token is also checked once a day while no update is needed.
     */
    public function updateIpIfDesecDomain(): void {
        if (!$this->configurationManager->isDesecDomain()) {
            return;
        }

        $domain = $this->configurationManager->domain;

        $update = $this->prepareIpUpdate($domain);
        if ($update === null) {
            error_log('Could not determine the public IP address, skipping the deSEC DNS update for ' . $domain);
            return;
        }

        if (!$update['needed']) {
            $this->checkTokenDaily($domain);
            return;
        }

        $myIps = $update['ips'];
        try {
            $res = $this->sendIpUpdate($domain, $myIps, $this->configurationManager->desecToken);
            if ($res->getStatusCode() === 401 && $this->renewToken($domain)) {
                $res = $this->sendIpUpdate($domain, $myIps, $this->configurationManager->desecToken);
            }
            $status = trim($res->getBody()->getContents());
        } catch (\Exception $e) {
            error_log('Could not update deSEC DNS record for ' . $domain . ': ' . $e->getMessage());
            return;
        }

        if ($res->getStatusCode() === 401) {
            $this->reportRejectedToken($domain);
            return;
        }

        if (!$this->isSuccessfulUpdate($res->getStatusCode(), $status)) {
            error_log('deSEC IP update for ' . $domain . ' returned unexpected response (HTTP ' . $res->getStatusCode() . '): ' . $status);
            return;
        }

        $this->recordIpUpdate($domain, $myIps, $status);
    }

    /**
     * Determines what a dynamic-DNS update would send and whether DNS is out of date.
     *
     * Both address families are sent together in one request, each with its current
     * address. A family whose address could not be determined is sent empty, which
     * removes the record, if AIO itself published it earlier (e.g. the host lost IPv6).
     * Otherwise it is sent as 'preserve', so a record that AIO never published (e.g. a
     * manually added AAAA record while the container has no IPv6 connectivity) is kept.
     *
     * @return array{ips: array{ipv4: string, ipv6: string}, needed: bool}|null null when no
     *         public address could be determined
     */
    private function prepareIpUpdate(string $domain): ?array {
        $currentIps = [
            'ipv4' => $this->getPublicIp($this->configurationManager->desecCheckIpv4Url, 'v4'),
            'ipv6' => $this->getPublicIp($this->configurationManager->desecCheckIpv6Url, 'v6'),
        ];

        if ($currentIps['ipv4'] === null && $currentIps['ipv6'] === null) {
            return null;
        }

        $publishedFamilies = $this->configurationManager->desecPublishedIpFamilies;
        $myIps = ['ipv4' => 'preserve', 'ipv6' => 'preserve'];
        $needsUpdate = false;
        foreach ($currentIps as $family => $currentIp) {
            if ($currentIp === null && !in_array($family, $publishedFamilies, true)) {
                continue;
            }
            $myIps[$family] = $currentIp ?? '';
            $expectedRecords = $currentIp === null ? [] : [$currentIp];
            if ($this->getDnsRecords($domain, $family) !== $expectedRecords) {
                $needsUpdate = true;
            }
        }

        return ['ips' => $myIps, 'needed' => $needsUpdate];
    }

    private function isSuccessfulUpdate(int $code, string $status): bool {
        return $code === 200 && (str_starts_with($status, 'good') || str_starts_with($status, 'nochg'));
    }

    /**
     * Logs a successful dynamic-DNS update and remembers which records AIO published.
     *
     * @param array{ipv4: string, ipv6: string} $myIps
     */
    private function recordIpUpdate(string $domain, array $myIps, string $status): void {
        error_log('deSEC IP update for ' . $domain . ' (IPv4: ' . ($myIps['ipv4'] === '' ? 'removed' : $myIps['ipv4'])
            . ', IPv6: ' . ($myIps['ipv6'] === '' ? 'removed' : $myIps['ipv6']) . '): ' . $status);

        $publishedFamilies = $this->configurationManager->desecPublishedIpFamilies;
        foreach ($myIps as $family => $sent) {
            if ($sent === '') {
                $publishedFamilies = array_diff($publishedFamilies, [$family]);
            } elseif ($sent !== 'preserve') {
                $publishedFamilies[] = $family;
            }
        }
        $this->configurationManager->desecPublishedIpFamilies = array_values(array_unique($publishedFamilies));
    }

    /**
     * Checks once a day whether deSEC still accepts the stored token, with a read-only
     * request, and renews or reports it like a rejected update would.
     */
    private function checkTokenDaily(string $domain): void {
        if (time() - $this->configurationManager->desecTokenCheckedAt < self::RENEWAL_INTERVAL) {
            return;
        }
        $this->configurationManager->desecTokenCheckedAt = time();

        try {
            $res = $this->guzzleClient->get($this->configurationManager->desecApiBase . '/domains/' . $domain . '/', [
                'headers' => ['Authorization' => 'Token ' . $this->configurationManager->desecToken],
            ]);
        } catch (TransferException $e) {
            error_log('Could not check the deSEC token for ' . $domain . ': ' . $e->getMessage());
            return;
        }

        if ($res->getStatusCode() === 401 && !$this->renewToken($domain)) {
            $this->reportRejectedToken($domain);
        }
    }

    /**
     * Queries deSEC's nameservers for the domain's A ('ipv4') or AAAA ('ipv6') records.
     * drill is run without a shell, so the arguments need no escaping, and is limited
     * to 5 seconds per nameserver since this also runs during web requests.
     *
     * @param 'ipv4'|'ipv6' $family
     * @return list<string>|null the sorted addresses, or null when no nameserver answered
     */
    private function getDnsRecords(string $domain, string $family): ?array {
        foreach ($this->configurationManager->desecNameservers as $nameserver) {
            $process = @proc_open(
                ['timeout', '5', 'drill', '-Q', '@' . $nameserver, $domain, $family === 'ipv4' ? 'A' : 'AAAA'],
                [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
            );
            if (!is_resource($process)) {
                return null;
            }
            $output = (string)stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            if (proc_close($process) !== 0) {
                continue;
            }

            // Besides the addresses, the output contains e.g. the target of a CNAME
            $flag = $family === 'ipv4' ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;
            $ips  = array_values(array_filter(
                array_map(fn (string $line) => $this->parseIp($line, $flag), explode("\n", $output)),
                fn (?string $ip) => $ip !== null,
            ));
            sort($ips);

            return $ips;
        }

        return null;
    }

    /**
     * Asks a deSEC check-IP service for this host's public address of the given family.
     *
     * @param 'v4'|'v6' $family
     * @return string|null the address, or null when it could not be determined
     */
    private function getPublicIp(string $url, string $family): ?string {
        try {
            $res = $this->guzzleClient->get($url, [
                'force_ip_resolve' => $family,
                'timeout'          => 5,
                'connect_timeout'  => 5,
            ]);
        } catch (\Exception) {
            // Common for IPv6 when the container has no IPv6 connectivity; not worth logging.
            return null;
        }

        if ($res->getStatusCode() !== 200) {
            return null;
        }

        return $this->parseIp(trim($res->getBody()->getContents()), $family === 'v4' ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6);
    }

    /**
     * Validates an address of the family given by $flag (FILTER_FLAG_IPV4/IPV6) and
     * brings it into its canonical notation (e.g. compressed IPv6), so that addresses
     * from the check-IP services and from DNS can be compared as strings.
     *
     * @return string|null the canonical address, or null when $value is not one
     */
    private function parseIp(string $value, int $flag): ?string {
        $packed = filter_var($value, FILTER_VALIDATE_IP, $flag) === false ? false : inet_pton($value);
        $ip     = $packed === false ? false : inet_ntop($packed);

        return $ip === false ? null : $ip;
    }

    /**
     * Sends one dynamic-DNS update request.
     *
     * @param array{ipv4: string, ipv6: string} $myIps
     * @throws \Exception on network failure
     */
    private function sendIpUpdate(string $domain, array $myIps, string $token): ResponseInterface {
        return $this->guzzleClient->get($this->configurationManager->desecUpdateUrl, [
            'query'   => ['hostname' => $domain, 'myipv4' => $myIps['ipv4'], 'myipv6' => $myIps['ipv6']],
            'headers' => ['Authorization' => 'Token ' . $token],
        ]);
    }

    /**
     * Replaces a stored token that deSEC rejected as invalid (HTTP 401).
     *
     * Instances set up before AIO exchanged login tokens for API tokens still hold a login
     * token, which expires 7 days after it was issued; from then on every DNS update fails.
     * For an AIO-created account the generated password is stored, so log in again, create
     * a new API token and delete the ones AIO created before. For an existing account the
     * user's password was never stored, so the user has to replace the token.
     *
     * Renewal is attempted at most once per RENEWAL_INTERVAL, so that a token that deSEC
     * keeps rejecting neither piles up tokens on the account nor trips deSEC's login rate limit.
     *
     * @return bool whether a new token was stored
     */
    private function renewToken(string $domain): bool {
        $email    = $this->configurationManager->desecEmail;
        $password = $this->configurationManager->desecPassword;

        if ($email === '' || $password === ''
            || time() - $this->configurationManager->desecTokenRenewalAttemptedAt < self::RENEWAL_INTERVAL) {
            return false;
        }
        $this->configurationManager->desecTokenRenewalAttemptedAt = time();

        try {
            $loginToken = $this->loginAccount($email, $password);
            ['id' => $tokenId, 'token' => $token] = $this->createDynDnsToken($loginToken, $domain);
        } catch (\Exception $e) {
            error_log('deSEC rejected the stored token for ' . $domain . ' and renewing it failed: ' . $e->getMessage());
            return false;
        }

        $this->configurationManager->desecToken = $token;
        $this->configurationManager->desecContainersRestartRecommended = true;
        $this->deleteOtherAioTokens($loginToken, $tokenId);
        $this->logout($loginToken);
        error_log('deSEC rejected the stored token for ' . $domain . '; replaced it with a new API token.');
        return true;
    }

    /**
     * Records that deSEC rejects the stored token, which the AIO interface then points out.
     * Logs it only once per token, since the update runs every 10 minutes.
     */
    private function reportRejectedToken(string $domain): void {
        if ($this->configurationManager->isDesecTokenRejected()) {
            return;
        }
        $this->configurationManager->markDesecTokenRejected();

        error_log(
            'deSEC rejected the stored token for ' . $domain . ', so its DNS records cannot be updated. '
            . ($this->configurationManager->desecPassword === ''
                ? 'AIO cannot renew it because the domain was set up with an existing deSEC account. '
                : 'AIO will try to renew it again in a day. ')
            . 'See https://github.com/nextcloud/all-in-one#how-to-replace-a-rejected-desec-token for how to replace it manually.'
        );
    }
}
