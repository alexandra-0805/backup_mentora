const { test, expect } = require('@playwright/test');
const { PASSWORD, WORKING_ACCOUNTS } = require('../../helpers/accounts');
const { signIn, onPage } = require('../../helpers/sign_in');

const SIGN_IN_PAGE = '/auth/signin.php';
const WRONG_LOGIN = 'The username, email or password you entered is incorrect.';

test('the sign-in page opens', async ({ page }) => {
    await page.goto(SIGN_IN_PAGE);
    await expect(page.getByRole('heading', { name: 'Welcome back.' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Forgot your password?' })).toBeVisible();
});

test.describe('signing in', () => {
    for (const { who, username, home } of WORKING_ACCOUNTS) {
        test(`${who} lands on the right page`, async ({ page }) => {
            await signIn(page, username);
            await expect(page).toHaveURL(onPage(home));
            // Still signed in after reloading.
            await page.reload();
            await expect(page).toHaveURL(onPage(home));
        });
    }

    test('works with an email address', async ({ page }) => {
        await signIn(page, 'agent@mentora.test');
        await expect(page).toHaveURL(onPage('/agent/dashboard.php'));
    });

    test('opening the sign-in page again goes back to the workspace', async ({ page }) => {
        await signIn(page, 'test.agent');
        await expect(page).toHaveURL(onPage('/agent/dashboard.php'));
        await page.goto(SIGN_IN_PAGE);
        await expect(page).toHaveURL(onPage('/agent/dashboard.php'));
    });
});

test.describe('signing in is refused', () => {
    test('with a wrong password, and the right one still works afterwards', async ({ page }) => {
        await signIn(page, 'test.newemployee', 'not-the-password');
        await expect(page.getByText(WRONG_LOGIN)).toBeVisible();
        await expect(page).toHaveURL(onPage(SIGN_IN_PAGE));

        await signIn(page, 'test.newemployee');
        await expect(page).toHaveURL(onPage('/applicant/employee/form.php'));
    });

    test('with an unknown username, with the same message as a wrong password', async ({ page }) => {
        await signIn(page, `nobody.${Date.now()}`);
        await expect(page.getByText(WRONG_LOGIN)).toBeVisible();
    });

    test('for someone still waiting for HR', async ({ page }) => {
        await signIn(page, 'pending@mentora.test');
        await expect(page.getByText('Your application is still waiting for confirmation by HR.')).toBeVisible();
        await expect(page).toHaveURL(onPage(SIGN_IN_PAGE));
    });

    test('for an account HR turned off', async ({ page }) => {
        await signIn(page, 'test.disabled');
        await expect(page.getByText('This account has been turned off by HR.')).toBeVisible();
        await expect(page).toHaveURL(onPage(SIGN_IN_PAGE));
    });

    test('after 5 wrong passwords, even with the right one', async ({ page }) => {
        for (let i = 0; i < 5; i++) {
            await signIn(page, 'test.lockout', 'not-the-password');
            await expect(page.locator('.auth-card .alert')).toBeVisible();
        }
        await signIn(page, 'test.lockout', PASSWORD);
        await expect(page.getByText('Too many sign-in attempts.')).toBeVisible();
        await expect(page).toHaveURL(onPage(SIGN_IN_PAGE));
    });

    test('when the form is left empty', async ({ page }) => {
        await page.goto(SIGN_IN_PAGE);
        await page.getByRole('button', { name: 'Sign in', exact: true }).click();
        await expect(page.locator('#email:invalid')).toBeVisible();
        await expect(page).toHaveURL(onPage(SIGN_IN_PAGE));
    });
});

test('signing out really signs you out', async ({ page }) => {
    await signIn(page, 'test.agent');
    await expect(page).toHaveURL(onPage('/agent/dashboard.php'));

    await page.locator('a.sidebar-signout').click();
    await expect(page).toHaveURL(onPage(SIGN_IN_PAGE));

    await page.goto('/agent/dashboard.php');
    await expect(page).toHaveURL(onPage(SIGN_IN_PAGE));
});

test.describe('without signing in', () => {
    for (const path of ['/admin/dashboard.php', '/agent/dashboard.php']) {
        test(`${path} asks you to sign in`, async ({ page }) => {
            await page.goto(path);
            await expect(page).toHaveURL(onPage(SIGN_IN_PAGE));
        });
    }

    // Applicant pages are open to visitors on purpose (includes/applicant_layout.php), but only as a preview.
    for (const path of ['/applicant/intern/profile.php', '/applicant/employee/profile.php']) {
        test(`${path} is only a preview, with no real person in it`, async ({ page }) => {
            await page.goto(path);
            await expect(page.getByText('You’re viewing a preview.')).toBeVisible();
            for (const detail of ['@mentora.test', 'Ivy', 'Eli Employee']) {
                expect(await page.content()).not.toContain(detail);
            }
        });
    }
});
