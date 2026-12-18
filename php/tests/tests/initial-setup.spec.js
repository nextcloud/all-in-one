import { test, expect } from '@playwright/test';
import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import { createPrivateKey, sign } from 'node:crypto'
import { request } from 'node:http'
import { logInToContainersPage } from './helpers.js';

// The tests build on each other, so skip the remaining ones once one fails
test.describe.configure({ mode: 'serial' });

test('Initial setup', async ({ page: setupPage, browser }) => {
  test.setTimeout(10 * 60 * 1000)

  const containersPage = await logInToContainersPage(setupPage);

  // Reject IP addresses
  await containersPage.locator('#domain').click();
  await containersPage.locator('#domain').fill('1.1.1.1');
  await containersPage.getByRole('button', { name: 'Submit domain' }).click();
  await expect(containersPage.locator('body')).toContainText('Please enter a domain and not an IP-address!');

  // Accept example.com (requires disabled domain validation)
  await containersPage.locator('#domain').click();
  await containersPage.locator('#domain').fill('example.com');
  await containersPage.getByRole('button', { name: 'Submit domain' }).click();
  // Wait for either an error or the reloaded page, so that a rejected domain fails here with its error message
  const errorToast = containersPage.locator('.toast.error');
  const optionalContainersHeading = containersPage.getByRole('heading', { name: 'Optional containers', exact: true });
  await expect(errorToast.or(optionalContainersHeading)).toBeVisible({ timeout: 30 * 1000 });
  expect(await errorToast.allTextContents()).toEqual([]);
  await expect(optionalContainersHeading).toBeVisible();

  // Disable all additional containers
  await containersPage.locator('#talk').uncheck();
  await containersPage.getByRole('checkbox', { name: 'Whiteboard' }).uncheck();
  await containersPage.getByRole('checkbox', { name: 'Imaginary' }).uncheck();
  await containersPage.getByText('Disable office suite').click();
  await containersPage.getByRole('button', { name: 'Save changes' }).last().click();
  await expect(containersPage.locator('#talk')).not.toBeChecked()
  await expect(containersPage.getByRole('checkbox', { name: 'Whiteboard' })).not.toBeChecked()
  await expect(containersPage.getByRole('checkbox', { name: 'Imaginary' })).not.toBeChecked()
  await expect(containersPage.locator('#office-none')).toBeChecked()

  // Reject invalid time zones
  await containersPage.locator('#timezone').click();
  await containersPage.locator('#timezone').fill('Invalid time zone');
  containersPage.once('dialog', dialog => {
    dialog.accept()
  });
  await containersPage.getByRole('button', { name: 'Submit timezone' }).click();
  await expect(containersPage.locator('body')).toContainText('The entered timezone does not seem to be a valid timezone!')

  // Accept valid time zone
  await containersPage.locator('#timezone').click();
  await containersPage.locator('#timezone').fill('Europe/Berlin');
  containersPage.once('dialog', dialog => {
    dialog.accept()
  });
  await containersPage.getByRole('button', { name: 'Submit timezone' }).click();

  // Start containers and wait for starting message
  await containersPage.getByRole('button', { name: 'Download and start containers' }).click();
  await expect(containersPage.getByRole('main')).toContainText('Containers are currently starting.', { timeout: 5 * 60 * 1000 });
  await expect(containersPage.getByRole('link', { name: 'Open your Nextcloud ↗' })).toBeVisible({ timeout: 3 * 60 * 1000 });
  await expect(containersPage.getByRole('link', { name: 'Open your Nextcloud ↗' })).toHaveAttribute('href', 'https://example.com');

  // AIO updates its containers itself, so Dozzle may only report available updates for them
  const aioContainers = await getFromDockerApi('/containers/json?filters=' + encodeURIComponent(JSON.stringify({ label: ['com.docker.compose.project=nextcloud-aio'] })));
  expect(aioContainers.length).toBeGreaterThan(0);
  for (const container of aioContainers) {
    expect(container.Labels['dev.dozzle.update'], container.Names[0]).toBe('check');
  }

  // While Nextcloud is running, the direct login is blocked...
  const blockedPage = await (await browser.newContext()).newPage();
  await blockedPage.goto('./login');
  await expect(blockedPage.locator('body')).toContainText('The direct login is blocked since Nextcloud is running.');
  await expect(blockedPage.locator('#master-password')).toHaveCount(0);

  // Extract initial nextcloud password
  await expect(containersPage.getByRole('main')).toContainText('Initial Nextcloud password:')
  const initialNextcloudPassword = await containersPage.locator('#initial-nextcloud-password').innerText();

  // Reject backup location with relative path segments
  await containersPage.locator('#borg_backup_host_location').click();
  await containersPage.locator('#borg_backup_host_location').fill('/tmp/test/../aio');
  await containersPage.getByRole('button', { name: 'Submit backup location' }).click();
  await expect(containersPage.locator('body')).toContainText("must not contain '//', '/./', '/../' or '/,/'");

  // Reject backup location with '/,/'
  await containersPage.locator('#borg_backup_host_location').click();
  await containersPage.locator('#borg_backup_host_location').fill('/tmp/test/,/aio');
  await containersPage.getByRole('button', { name: 'Submit backup location' }).click();
  await expect(containersPage.locator('body')).toContainText("must not contain '//', '/./', '/../' or '/,/'");

  // Reject backup location inside /var/lib/docker
  await containersPage.locator('#borg_backup_host_location').click();
  await containersPage.locator('#borg_backup_host_location').fill('/var/lib/docker/volumes/aio');
  await containersPage.getByRole('button', { name: 'Submit backup location' }).click();
  await expect(containersPage.locator('body')).toContainText("Please use the docker volume name 'nextcloud_aio_backupdir' instead.");

  // Reject backup location inside a system directory
  await containersPage.locator('#borg_backup_host_location').click();
  await containersPage.locator('#borg_backup_host_location').fill('/etc/aio');
  await containersPage.getByRole('button', { name: 'Submit backup location' }).click();
  await expect(containersPage.locator('body')).toContainText("must not be a children of or equal to the system directory '/etc'");

  // Set backup location and create backup
  const borgBackupLocation = `/tmp/test/aio-${Math.floor(Math.random() * 2147483647)}`
  await containersPage.locator('#borg_backup_host_location').click();
  await containersPage.locator('#borg_backup_host_location').fill(borgBackupLocation);
  await containersPage.getByRole('button', { name: 'Submit backup location' }).click();
  await expect(containersPage.locator('#borg-backup-password')).toBeVisible();
  containersPage.once('dialog', dialog => {
    dialog.accept()
  });
  await containersPage.getByRole('button', { name: 'Create backup' }).click();
  await expect(containersPage.getByRole('main')).toContainText('Backup container is currently running:', { timeout: 3 * 60 * 1000 });
  await expect(containersPage.getByRole('main')).toContainText('Last backup successful on', { timeout: 3 * 60 * 1000 });
  await containersPage.getByText('Click here to reveal all backup options').click();
  await containersPage.getByText('Reveal your encryption password for backups').click();
  await expect(containersPage.locator('#borg-backup-password')).toBeVisible();
  const borgBackupPassword = await containersPage.locator('#borg-backup-password').innerText();

  // Daily backup: a single day of the week can be selected for a weekly backup
  const dailyBackupTimeFile = '/mnt/docker-aio-config/data/daily_backup_time';
  const submitDailyBackup = async (weekday) => {
    await containersPage.locator('input[name="daily_backup_time"]').fill('04:00');
    await containersPage.locator('#backup_weekday').selectOption(weekday);
    await containersPage.getByRole('button', { name: 'Submit daily backup time and settings' }).click();
  };

  // Every successful submission reloads the page, which collapses the backup options again
  const revealBackupOptions = async () => {
    const backupOptions = containersPage.locator('details', { hasText: 'Click here to reveal all backup options' });
    if (!(await backupOptions.evaluate(details => details.open))) {
      await backupOptions.locator('summary').first().click();
    }
  };

  // Accept a weekly backup, which is stored on a 4th line
  await submitDailyBackup('2');
  await expect(containersPage.locator('body')).toContainText('Weekly backups will be created on Tuesdays at 04:00 UTC');
  expect(readFileSync(dailyBackupTimeFile, 'utf8')).toBe('04:00\n\n\n2');

  // Selecting every day keeps the file identical to the one written before the weekday could be selected
  await revealBackupOptions();
  await containersPage.getByRole('button', { name: 'Disable or change daily backup settings' }).click();
  await expect(containersPage.locator('input[name="daily_backup_time"]')).toBeAttached();
  await revealBackupOptions();
  await submitDailyBackup('0');
  await expect(containersPage.locator('body')).toContainText('Daily backups will be created at 04:00 UTC');
  expect(readFileSync(dailyBackupTimeFile, 'utf8')).toBe('04:00\n\n');

  // Disable the daily backup again so that the following tests are not affected
  await revealBackupOptions();
  await containersPage.getByRole('button', { name: 'Disable or change daily backup settings' }).click();
  await expect(containersPage.locator('input[name="daily_backup_time"]')).toBeAttached();

  // Reject additional backup directories with '.' or '..' segments
  await revealBackupOptions();
  for (const additionalBackupDirectory of ['/tmp/test/../aio', '/tmp/test/./aio', '..']) {
    await containersPage.locator('#additional_backup_directories').fill(additionalBackupDirectory);
    await containersPage.getByRole('button', { name: 'Submit additional backup locations' }).click();
    await expect(containersPage.locator('body')).toContainText(`are not allowed as directory names! Problematic is ${additionalBackupDirectory}`);
  }

  // Accept additional backup directories with dots inside of names and strip trailing slashes
  await containersPage.locator('#additional_backup_directories').fill('/tmp/test/my.dir..name/\nmy_volume..1');
  await Promise.all([
    containersPage.waitForEvent('load'),
    containersPage.getByRole('button', { name: 'Submit additional backup locations' }).click(),
  ]);
  await containersPage.getByText('Click here to reveal all backup options').click();
  await expect(containersPage.locator('#additional_backup_directories')).toHaveValue('/tmp/test/my.dir..name\nmy_volume..1\n');
  await expect(containersPage.getByRole('main')).toContainText('This option is currently set.');

  // Clear additional backup directories again so that they do not end up in later backups
  await containersPage.locator('#additional_backup_directories').fill('');
  await Promise.all([
    containersPage.waitForEvent('load'),
    containersPage.getByRole('button', { name: 'Submit additional backup locations' }).click(),
  ]);
  await containersPage.getByText('Click here to reveal all backup options').click();
  await expect(containersPage.locator('#additional_backup_directories')).toHaveValue('');
  await expect(containersPage.getByRole('main')).not.toContainText('This option is currently set.');

  // Assert that all containers are stopped
  await expect(containersPage.getByRole('button', { name: 'Start containers' })).toBeVisible();

  // Save passwords for restore backup test
  writeFileSync('test_data.json', JSON.stringify({
    initialNextcloudPassword,
    borgBackupLocation,
    borgBackupPassword,
  }))
});

test('Log in via token-unblocked login form', async ({ page: containersPage, browser }) => {
  test.setTimeout(10 * 60 * 1000)

  const readConfig = () => JSON.parse(readFileSync('/mnt/docker-aio-config/data/configuration.json', 'utf8'));
  const { password } = readConfig();

  // The previous test left the containers stopped, so the direct login is allowed
  await containersPage.goto('./login');
  await containersPage.locator('#master-password').fill(password);
  await containersPage.getByRole('button', { name: 'Log in' }).click();
  await containersPage.waitForURL('./containers');

  // Start containers so that the direct login gets blocked
  await containersPage.getByRole('button', { name: 'Start containers' }).click();
  await expect(containersPage.getByRole('link', { name: 'Open your Nextcloud ↗' })).toBeVisible({ timeout: 5 * 60 * 1000 });

  // After logging out, the login form is blocked
  await containersPage.getByRole('button', { name: 'Log out' }).click();
  await containersPage.waitForURL('./login');
  await expect(containersPage.locator('body')).toContainText('The direct login is blocked since Nextcloud is running.');
  await expect(containersPage.locator('#master-password')).toHaveCount(0);

  // After a login, the session deduplicator deletes all other sessions within a few seconds, including ones created in the meantime.
  // The logged-out session of containersPage disappearing shows when that happened.
  const staleSessionFile = await getSessionFile(containersPage);
  expect(existsSync(staleSessionFile)).toBe(true);

  // Starting the containers generates a new token, so read it only now
  const { AIO_TOKEN } = readConfig();
  const tokenPage = await (await browser.newContext()).newPage();
  await tokenPage.goto(`./api/auth/getlogin?token=${AIO_TOKEN}`);
  await expect(tokenPage).toHaveURL(/\/login$/);
  await expect(tokenPage.locator('body')).toContainText('This login form is now available to you for up to 5 minutes and max. 5 attempts.');
  await expect(tokenPage.locator('#master-password')).toBeVisible();
  await tokenPage.locator('#master-password').fill(password);
  await tokenPage.getByRole('button', { name: 'Log in' }).click();
  await tokenPage.waitForURL('./containers');
  await expect(tokenPage.getByRole('link', { name: 'Open your Nextcloud ↗' })).toBeVisible();

  // Wait for the session deduplicator, so it does not delete the session of signaturePage
  await expect.poll(() => existsSync(staleSessionFile), { timeout: 10_000 }).toBe(false);

  // A signature made with the private key that was handed to the Nextcloud container unblocks the login form
  const signaturePage = await (await browser.newContext()).newPage();
  // Check that the login is blocked.
  await signaturePage.goto('./login');
  await expect(signaturePage.locator('body')).toContainText('The direct login is blocked since Nextcloud is running.');
  await expect(signaturePage.locator('#master-password')).toHaveCount(0);
  // Check that a request to the API with a valid signature redirects to the unblocked login.
  await signaturePage.goto(`./api/auth/getlogin?signature=${signTimestamp(await getUnblockLoginPrivateKey())}`);
  await expect(signaturePage).toHaveURL(/\/login$/);
  await expect(signaturePage.locator('body')).toContainText('This login form is now available to you for up to 5 minutes and max. 5 attempts.');
  await expect(signaturePage.locator('#master-password')).toBeVisible();
  // Check that the login actually works.
  await signaturePage.locator('#master-password').fill(password);
  await signaturePage.getByRole('button', { name: 'Log in' }).click();
  await signaturePage.waitForURL('./containers');
  await expect(signaturePage.getByRole('link', { name: 'Open your Nextcloud ↗' })).toBeVisible();

  // A signature is preferred over a token: an invalid signature fails even if the token is valid
  const preferredPage = await (await browser.newContext()).newPage();
  await preferredPage.goto(`./api/auth/getlogin?signature=invalid&token=${AIO_TOKEN}`);
  await expect(preferredPage.locator('body')).toContainText('The direct login is blocked since Nextcloud is running.');
  await expect(preferredPage.locator('#master-password')).toHaveCount(0);
});

async function getFromDockerApi(path) {
  const body = await new Promise((resolve, reject) => {
    request({ socketPath: '/var/run/docker.sock', path }, res => {
      let data = '';
      res.on('data', chunk => data += chunk);
      res.on('end', () => resolve(data));
    }).on('error', reject).end();
  });
  return JSON.parse(body);
}

async function getSessionFile(page) {
  const { value } = (await page.context().cookies()).find(cookie => cookie.name === '__Host-Http-PHPSESSID');
  return `/mnt/docker-aio-config/session/sess_${value}`;
}

// The private key only lives in the environment of the Nextcloud container, so read it via the Docker API.
async function getUnblockLoginPrivateKey() {
  const env = (await getFromDockerApi('/containers/nextcloud-aio-nextcloud/json')).Config.Env;
  return env.find(e => e.startsWith('AIO_UNBLOCK_LOGIN_PRIVATE_KEY=')).split('=')[1];
}

// Same as sodium_crypto_sign(): the Ed25519 signature followed by the signed message, url-safe base64 encoded.
// A libsodium secret key is the 32 byte seed followed by the 32 byte public key.
function signTimestamp(privateKeyBase64) {
  const secretKey = Buffer.from(privateKeyBase64, 'base64url');
  const key = createPrivateKey({
    key: { kty: 'OKP', crv: 'Ed25519', d: secretKey.subarray(0, 32).toString('base64url'), x: secretKey.subarray(32).toString('base64url') },
    format: 'jwk',
  });
  const message = Buffer.from(String(Math.floor(Date.now() / 1000)));
  return Buffer.concat([sign(null, message, key), message]).toString('base64url');
}
