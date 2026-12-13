const { test, expect } = require('@playwright/test');
const { signIn } = require('../../helpers/sign_in');

// Department status (includes/department_health.php): Good / Warning / Not set from each team's VA skills, and
// Too low / Enough / Overloaded from its size and the limits HR sets (a minimum, and a maximum for VA employees and
// one for interns: 10 + 10 by default). HR sees every department; an agent only their own one.

const STATUS = /^(Good|Warning|Not set)$/;

test('HR sees a VA-skills status for every department', async ({ page }) => {
    await signIn(page, 'test.admin');
    await page.goto('/admin/department.php');
    const rows = page.locator('table.admin-table').first().locator('tbody tr[id^="dept-"]');
    await expect(rows).not.toHaveCount(0);
    for (const row of await rows.all()) {
        await expect(row.locator('.badge', { hasText: STATUS })).toHaveCount(1);
        await expect(row.locator('.badge', { hasText: /^(Too low|Enough|Overloaded)$/ })).toHaveCount(1);
    }
    // The skill gaps table says why, and that HR and the agent are notified when it changes.
    const gaps = page.locator('#department-health');
    await expect(gaps.getByRole('columnheader', { name: 'Status' })).toBeVisible();
    await expect(gaps).toContainText('HR and the department’s agent are notified when the status changes.');
});

test('HR sets a department’s team size limits, and sees Too low / Enough / Overloaded', async ({ page }) => {
    test.slow(); // three saves in a row on the one-request-at-a-time test server
    await signIn(page, 'test.admin');
    await page.goto('/admin/department.php');
    const row = page.locator('tbody tr[id^="dept-"]').first();
    const edit = row.getByRole('button', { name: 'Edit' });
    const dialog = page.locator('#department-dialog');
    const fill = async (min, employees, interns) => {
        await dialog.getByLabel('Minimum people').fill(min);
        await dialog.getByLabel('Maximum VA employees').fill(employees);
        await dialog.getByLabel('Maximum interns').fill(interns);
        await dialog.getByRole('button', { name: 'Save changes' }).click();
    };
    // A minimum above both maximums together is refused.
    await edit.click();
    await fill('5', '2', '2');
    await expect(page.getByRole('status')).toContainText('The minimum team size can’t be more than the maximum VA employees and interns together.');
    // A minimum above the team's size: Too low. The team's maximum is the two maximums together.
    await page.goto('/admin/department.php');
    await edit.click();
    await fill('50', '30', '30');
    await expect(row).toContainText('limit 50–60 (30 employees, 30 interns)');
    await expect(row.getByText('Too low', { exact: true })).toBeVisible();
    // Empty every box again: back to the defaults, 10 VA employees and 10 interns.
    await edit.click();
    await expect(dialog.getByLabel('Minimum people')).toHaveValue('50');
    await expect(dialog.getByLabel('Maximum interns')).toHaveValue('30');
    await fill('', '', '');
    await expect(row).toContainText('limit 2–20 (10 employees, 10 interns)');
    await expect(row.locator('.badge', { hasText: /^(Too low|Enough|Overloaded)$/ })).toBeVisible();
});

test('Screening can’t accept an employee into a department full for VA employees', async ({ page }) => {
    test.slow(); // adds and removes the sample applicants, and saves a department twice
    const department = 'Universal Tax Professionals';
    const setLimits = async (min, employees, interns) => {
        await page.goto('/admin/department.php');
        await page.locator('tbody tr[id^="dept-"]', { hasText: department }).getByRole('button', { name: 'Edit' }).click();
        const dialog = page.locator('#department-dialog');
        await dialog.getByLabel('Minimum people').fill(min);
        await dialog.getByLabel('Maximum VA employees').fill(employees);
        await dialog.getByLabel('Maximum interns').fill(interns);
        await dialog.getByRole('button', { name: 'Save changes' }).click();
    };
    await signIn(page, 'test.admin');
    await page.goto('/admin/brain.php');
    await page.getByRole('button', { name: 'Add sample applicants' }).click();
    try {
        // Room for no other VA employee: as many as it has now (the seed has 1 employee joining it). Interns still fit.
        await setLimits('0', '1', '');
        await expect(page.locator('tbody tr[id^="dept-"]', { hasText: department }))
            .toContainText('limit 0–11 (1 employee, 10 interns) · employees full');
        await page.goto('/admin/screening.php?view=suitable');
        const card = page.locator('article.screening-card', { hasText: 'Patricia Dela Cruz' });
        const picker = card.getByRole('combobox', { name: 'Department for Patricia Dela Cruz' });
        // Listed as full, can't be picked, and not preselected even though it's her best fit.
        const full = picker.locator('option', { hasText: department });
        await expect(full).toHaveText(`${department} · full (1/1 employees)`);
        await expect(full).toBeDisabled();
        await expect(picker).toHaveValue('');
        // Even if the page is changed to send it anyway, the server refuses.
        await full.evaluate((option) => { option.disabled = false; option.selected = true; });
        await card.getByRole('button', { name: 'Accept' }).click();
        await page.locator('[data-dialog-confirm]').click();
        await expect(page.getByRole('status')).toContainText(`${department} is full for VA employees (1 of 1), so no other VA employee can join it.`);
        await page.goto('/admin/screening.php?view=accepted');
        await expect(page.getByRole('heading', { name: /Patricia Dela Cruz/ })).toHaveCount(0);
    } finally {
        await setLimits('', '', '');
        await page.goto('/admin/brain.php');
        await page.getByRole('button', { name: 'Remove samples' }).click();
        await page.locator('[data-dialog-confirm]').click();
        await expect(page.getByRole('status')).toContainText('sample applicants were removed');
    }
});

test('an agent sees only their own department’s VA-skills status', async ({ page }) => {
    await signIn(page, 'test.agent');
    await page.goto('/agent/dashboard.php');
    const health = page.locator('#department-health');
    await expect(health).toContainText('People and VA skills');
    await expect(health.locator('.badge', { hasText: /^(Too low|Enough|Overloaded)$/ })).toBeVisible();
    await expect(health.locator('.badge', { hasText: STATUS })).toHaveCount(1);
    await health.getByRole('link').click();
    // Department candidates: one department, theirs.
    const gaps = page.locator('#department-health');
    await expect(gaps.getByRole('heading', { name: 'Your department’s VA skills' })).toBeVisible();
    await expect(gaps.locator('tbody tr')).toHaveCount(1);
});
