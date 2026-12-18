import { test, expect } from '@playwright/test';
import { DESEC_MOCK_URL, execInMastercontainer, logInToContainersPage, readDesecState, readMastercontainerConfig } from './helpers.js';

// Exercises the deSEC "I already have a verified account" login path: supplying a valid
// password logs straight in and registers the domain in one step (no email-verification
// round-trip). See desec-register.spec.js for the full setup notes.
//
// As in the register flow, the form is driven inside the modal iframe (the /desec view);
// on success the iframe reloads the parent containers page.
//
// This flow also ends by registering a domain, so it is run as its own CI step with the
// deSEC state re-seeded beforehand (configuration.json must have no domain set for the
// registration UI to render).

test('deSEC existing-account login flow', async ({ page: setupPage }) => {
  test.setTimeout(5 * 60 * 1000);

  // Pre-create a verified account in the mock so the password (login) path is exercised
  // directly, without the verification round-trip.
  await fetch(`${DESEC_MOCK_URL}/__control/reset`, { method: 'POST' });
  const email = `existing-${Math.floor(Math.random() * 2147483647)}@example.com`;
  const password = 'correct horse battery staple';
  await fetch(`${DESEC_MOCK_URL}/api/v1/auth/`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ email, password }),
  });
  await fetch(`${DESEC_MOCK_URL}/__control/verify`, { method: 'POST' });

  const containersPage = await logInToContainersPage(setupPage);

  const slug = `aio-existing-${Math.floor(Math.random() * 2147483647)}`;

  // Open the deSEC registration entry point and launch the modal.
  await containersPage.getByText("Don't have a domain? Get a free one from deSEC").click();
  await containersPage.getByRole('button', { name: 'Register free domain via deSEC' }).click();

  const frame = containersPage.frameLocator('#desec-frame');
  await frame.locator('input[name="desec_email"]').fill(email);
  await frame.locator('input[name="desec_password"]').fill(password);
  await frame.locator('input[name="desec_slug"]').first().fill(slug);
  await frame.getByRole('button', { name: 'Register free domain via deSEC' }).click();

  // Supplying a valid password logs straight in and registers the domain in one step; the
  // modal view then reloads the parent containers page.
  await expect(containersPage.getByRole('button', { name: 'Download and start containers' })).toBeVisible({ timeout: 60 * 1000 });
  await expect(
    containersPage.getByText("Don't have a domain? Get a free one from deSEC"),
  ).toHaveCount(0);

  // The login token is exchanged for a long-lived API token here as well; only that one
  // remains on the account and it is what AIO stores.
  const tokensOf = async (address) => {
    const state = await (await fetch(`${DESEC_MOCK_URL}/__control/state`)).json();
    return state.tokens.filter((t) => t.email === address);
  };
  const tokens = await tokensOf(email);
  expect(tokens.map((t) => t.kind)).toEqual(['api']);
  expect(readMastercontainerConfig().secrets.DESEC_TOKEN).toBe(tokens[0].token);
  expect(tokens[0].policies).toEqual([
    { domain: null, subname: null, type: null, perm_write: false },
    { domain: `${slug}.dedyn.io`, subname: '', type: 'A', perm_write: true },
    { domain: `${slug}.dedyn.io`, subname: '', type: 'AAAA', perm_write: true },
    { domain: `${slug}.dedyn.io`, subname: null, type: 'TXT', perm_write: true },
  ]);

  // The user's own password is never stored, so if deSEC rejects the token it cannot be
  // renewed automatically. The public IP stays the same, so no update is sent, but the daily
  // token check notices the rejection: it logs how to fix it, but only once, leaves the token
  // untouched, and the AIO interface shows a warning.
  await fetch(`${DESEC_MOCK_URL}/__control/invalidate-tokens`, { method: 'POST' });
  // The mastercontainer's own updater may have run the daily check already; start afresh.
  await execInMastercontainer(['rm', '-f', '/mnt/docker-aio-config/data/desec_state.json']);
  const updateIp = () => execInMastercontainer(['php', '/var/www/docker-aio/php/src/Cron/UpdateDesecIp.php']);
  const run = await updateIp();
  expect(run.exitCode, run.output).toBe(0);
  expect(run.output).toContain('AIO cannot renew it');
  const rerun = await updateIp();
  expect(rerun.exitCode, rerun.output).toBe(0);
  expect(rerun.output).not.toContain('deSEC rejected the stored token');
  expect((await tokensOf(email)).filter((t) => t.valid)).toHaveLength(0);
  const config = readMastercontainerConfig();
  expect(config.secrets.DESEC_TOKEN).toBe(tokens[0].token);
  expect(readDesecState().rejected_token_hash).toBeDefined();
  expect(config.desec_rejected_token_hash).toBeUndefined();
  await containersPage.reload();
  await expect(containersPage.getByText('deSEC rejects the token that AIO stored')).toBeVisible();

  // The user replaces the token from the AIO interface. A token that deSEC rejects is not
  // stored; a valid one is, which clears the warning and updates the DNS records right away.
  const tokenInput = containersPage.getByLabel('New deSEC token');
  await tokenInput.fill('not-a-valid-token');
  await containersPage.getByRole('button', { name: 'Save deSEC token' }).click();
  await expect(containersPage.locator('.toast.error')).toContainText('deSEC rejected the token', { timeout: 8 * 1000 });
  expect(readMastercontainerConfig().secrets.DESEC_TOKEN).toBe(tokens[0].token);

  const login = await (await fetch(`${DESEC_MOCK_URL}/api/v1/auth/login/`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ email, password }),
  })).json();
  const created = await (await fetch(`${DESEC_MOCK_URL}/api/v1/auth/tokens/`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: `Token ${login.token}` },
    body: JSON.stringify({ name: 'Nextcloud AIO' }),
  })).json();
  // A token that may not write the DNS records is not accepted either.
  await fetch(`${DESEC_MOCK_URL}/api/v1/auth/tokens/${created.id}/policies/rrsets/`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: `Token ${login.token}` },
    body: JSON.stringify({ domain: null, subname: null, type: null, perm_write: false }),
  });
  await tokenInput.fill(created.token);
  await containersPage.getByRole('button', { name: 'Save deSEC token' }).click();
  await expect(containersPage.locator('.toast.error').last()).toContainText('did not accept a DNS update', { timeout: 8 * 1000 });
  expect(readMastercontainerConfig().secrets.DESEC_TOKEN).toBe(tokens[0].token);

  const writable = await (await fetch(`${DESEC_MOCK_URL}/api/v1/auth/tokens/`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: `Token ${login.token}` },
    body: JSON.stringify({ name: 'AIO' }),
  })).json();
  const updatesBefore = (await (await fetch(`${DESEC_MOCK_URL}/__control/state`)).json()).updates.length;
  await tokenInput.fill(writable.token);
  await containersPage.getByRole('button', { name: 'Save deSEC token' }).click();
  await expect(containersPage.getByText('deSEC rejects the token that AIO stored')).toHaveCount(0, { timeout: 30 * 1000 });
  expect(readMastercontainerConfig().secrets.DESEC_TOKEN).toBe(writable.token);
  expect(readDesecState().containers_restart_recommended).toBe(true);
  const updatesAfter = (await (await fetch(`${DESEC_MOCK_URL}/__control/state`)).json()).updates;
  expect(updatesAfter).toHaveLength(updatesBefore + 1);
  expect(updatesAfter.at(-1).hostname).toBe(`${slug}.dedyn.io`);
});
