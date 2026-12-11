const { test, expect } = require('@playwright/test');
const { WORKING_ACCOUNTS } = require('../../helpers/accounts');
const { signIn, onPage } = require('../../helpers/sign_in');

// admin/brain.php: the Mentora Brain page for HR (see, train, ask). Training here writes the test site's
// own ai/models folder, never the real one.

async function openBrain(page, username = 'test.admin') {
    await signIn(page, username);
    await expect(page).toHaveURL(onPage(WORKING_ACCOUNTS.find((account) => account.username === username).home));
    await page.goto('/admin/brain.php');
}

test('HR can open it from Screening', async ({ page }) => {
    await signIn(page, 'test.admin');
    await page.goto('/admin/screening.php');
    await page.getByRole('link', { name: 'Mentora Brain' }).click();
    await expect(page).toHaveURL(onPage('/admin/brain.php'));
    await expect(page.getByRole('heading', { name: 'Mentora Brain', level: 1 })).toBeVisible();
    await expect(page.getByText('The Mentora Brain only advises.')).toBeVisible();
});

test('only HR can open it', async ({ page }) => {
    await openBrain(page, 'test.agent');
    await expect(page).not.toHaveURL(onPage('/admin/brain.php'));
});

test('Train now trains the department brain and shows how often it is right', async ({ page }) => {
    await openBrain(page);
    await page.getByRole('button', { name: 'Train now' }).click();
    await expect(page.getByRole('status')).toContainText('Department: trained on');
    // The seed data has too few HR decisions for screening, and the page says so.
    await expect(page.getByRole('status')).toContainText('Screening: not trained');
    const department = page.locator('section.admin-panel', { has: page.getByRole('heading', { name: /Department brain/ }) });
    await expect(department.getByText('Trained', { exact: true })).toBeVisible();
    await expect(department.locator('.bar-row', { hasText: 'Just guessing' })).toBeVisible();
    // Examples per department, listed by name.
    const learnsFrom = page.locator('section.admin-panel', { has: page.getByRole('heading', { name: 'What it learns from' }) });
    await expect(learnsFrom.locator('.list-row', { hasText: 'Universal Tax Professionals' })).toBeVisible();
});

test('asking about text shows the best department and why', async ({ page }) => {
    await openBrain(page);
    await page.getByRole('button', { name: 'Train now' }).click();
    await page.getByLabel('Or skills / resume text').fill('QuickBooks bookkeeping, payroll and invoices');
    await page.getByRole('button', { name: 'Ask', exact: true }).click();
    const answer = page.locator('#answer');
    await expect(answer.locator('.bar-row').first()).toContainText('Universal Tax Professionals');
    await expect(answer).toContainText('skill QuickBooks');
    // The question stays in the form, and isn't put in the address.
    await expect(page.getByLabel('Or skills / resume text')).toHaveValue('QuickBooks bookkeeping, payroll and invoices');
    await expect(page).toHaveURL(onPage('/admin/brain.php'));
});

test('asking about an applicant reads their application', async ({ page }) => {
    await openBrain(page);
    await page.getByRole('button', { name: 'Train now' }).click();
    const employee = page.locator('#brain-applicant option', { hasText: 'Employee VA' }).first();
    await page.getByLabel('Applicant').selectOption(await employee.getAttribute('value'));
    await page.getByRole('button', { name: 'Ask', exact: true }).click();
    await expect(page.locator('#answer .bar-row')).not.toHaveCount(0);
});

test('screening needs an applicant, and a trained brain', async ({ page }) => {
    await openBrain(page);
    await page.getByRole('button', { name: 'Train now' }).click();
    await page.getByLabel('Question').selectOption('screening');
    await page.getByRole('button', { name: 'Ask', exact: true }).click();
    // Seed data: too few HR decisions, so screening isn't trained.
    await expect(page.locator('#answer')).toContainText('The screening brain isn’t trained yet.');
});

test('HR can test the home page chatbot, and sees which company facts are missing', async ({ page }) => {
    await openBrain(page);
    await expect(page.getByText('Not filled in yet, so the chatbot says it doesn’t know')).toBeVisible();
    await page.getByLabel('Question').selectOption('chat');
    await page.getByLabel('Or skills / resume text').fill('How does it work as a VA trainee?');
    await page.getByRole('button', { name: 'Ask', exact: true }).click();
    const answer = page.locator('#answer');
    await expect(answer).toContainText('What a visitor would see in the home page chat');
    await expect(answer).toContainText('How it works as an Employee VA');
});
