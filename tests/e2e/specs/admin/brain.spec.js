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

// The Ask fields are dropdowns like the employee form's: click the field, then click a choice.
const field = (page, name) => page.getByRole('combobox', { name, exact: true });
async function pick(page, name, option) {
    await field(page, name).click();
    await page.getByRole('listbox').getByRole('option', { name: option }).first().click();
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

test('picking an applicant in the dropdown asks about them right away', async ({ page }) => {
    await openBrain(page);
    await page.getByRole('button', { name: 'Train now' }).click();
    await pick(page, 'Applicant', /Employee VA/);
    await expect(page.locator('#answer .bar-row')).not.toHaveCount(0);
});

test('screening needs an applicant, and a trained brain', async ({ page }) => {
    await openBrain(page);
    await page.getByRole('button', { name: 'Train now' }).click();
    await pick(page, 'Question', 'How likely is HR to approve? (Employee VA)');
    // Screening reads a whole application, so only the applicant field is shown.
    await expect(field(page, 'Applicant')).toBeVisible();
    await expect(page.locator('#brain-text')).toBeHidden();
    await page.getByRole('button', { name: 'Ask', exact: true }).click();
    // Seed data: too few HR decisions, so screening isn't trained.
    await expect(page.locator('#answer')).toContainText('The screening brain isn’t trained yet.');
});

test('HR can test the home page chatbot, and sees which company facts are missing', async ({ page }) => {
    await openBrain(page);
    await expect(page.getByText('Not filled in yet, so the chatbot says it doesn’t know')).toBeVisible();
    await pick(page, 'Question', 'How would the chatbot answer? (type a question)');
    await expect(field(page, 'Applicant')).toBeHidden();
    await page.getByLabel('Visitor’s question').fill('How does it work as a VA trainee?');
    await page.getByRole('button', { name: 'Ask', exact: true }).click();
    const answer = page.locator('#answer');
    await expect(answer).toContainText('What a visitor would see in the home page chat');
    await expect(answer).toContainText('How it works as an Employee VA');
});

test('the Question dropdown asks ready-made questions, grouped, with follow-ups after an answer', async ({ page }) => {
    await openBrain(page);
    await page.getByRole('button', { name: 'Train now' }).click();
    // Department questions are built from each department's own required skills.
    await field(page, 'Question').click();
    const list = page.getByRole('listbox');
    await expect(list.getByText('Departments', { exact: true })).toBeVisible();
    await expect(list.getByText('Chatbot', { exact: true })).toBeVisible();
    await list.getByRole('option', { name: /^Which department fits: / }).first().click();
    const answer = page.locator('#answer');
    await expect(answer.locator('.bar-row')).not.toHaveCount(0);
    await expect(answer).toContainText('Want to ask more?');
    await field(page, 'Question').click();
    await expect(page.getByRole('listbox').getByText('Ask more about this answer')).toBeVisible();
    // A chatbot question: asked right away, and the field shows which kind of question it was.
    await page.getByRole('listbox').getByRole('option', { name: 'Chatbot: “How do I apply?”' }).first().click();
    await expect(answer).toContainText('Applying takes a few minutes');
    await expect(field(page, 'Question')).toHaveValue('How would the chatbot answer? (type a question)');
    await expect(page.getByLabel('Visitor’s question')).toHaveValue('How do I apply?');
});

test('HR can add sample applicants to practise screening, and remove them again', async ({ page }) => {
    test.slow(); // six pages in a row on the one-request-at-a-time test server
    await openBrain(page);
    const samples = page.locator('#samples');
    await samples.getByRole('button', { name: 'Add sample applicants' }).click();
    await expect(page.getByRole('status')).toContainText('10 sample applicants were added to Screening.');
    await expect(samples).toContainText('10 fictional Employee VA applicants are in Screening.');
    // Reviewed straight away: the strong ones are Suitable, the weak ones For review.
    await page.goto('/admin/screening.php?view=suitable');
    await expect(page.getByRole('heading', { name: /Patricia Dela Cruz/ })).toBeVisible();
    await page.goto('/admin/screening.php?view=review');
    await expect(page.getByRole('heading', { name: /Kevin Bautista/ })).toBeVisible();
    // Removing asks first, then deletes them all.
    await page.goto('/admin/brain.php');
    await samples.getByRole('button', { name: 'Remove samples' }).click();
    await page.locator('[data-dialog-confirm]').click();
    await expect(page.getByRole('status')).toContainText('10 sample applicants were removed.');
    await expect(samples.getByRole('button', { name: 'Add sample applicants' })).toBeVisible();
    await page.goto('/admin/screening.php?view=review');
    await expect(page.getByRole('heading', { name: /Kevin Bautista/ })).toHaveCount(0);
});

test('the Question and Applicant dropdowns list A–Z, and the text box is a plain box', async ({ page }) => {
    await openBrain(page);
    // [[group, [choices…]], …] as the open list shows them.
    const listed = () => page.getByRole('listbox').evaluate((list) => {
        const groups = [];
        list.querySelectorAll('li').forEach((row) => {
            if (row.classList.contains('brain-combo-group') || !groups.length) {
                groups.push([row.classList.contains('brain-combo-group') ? row.textContent : '', []]);
            }
            if (row.classList.contains('brain-combo-option')) {
                groups[groups.length - 1][1].push(row.textContent);
            }
        });
        return groups;
    });
    const sorted = (names) => [...names].sort((a, b) => a.localeCompare(b, 'en', { sensitivity: 'base' }));
    await field(page, 'Question').click();
    const groups = await listed();
    expect(groups.length).toBeGreaterThan(1);
    expect(groups.map(([group]) => group)).toEqual(sorted(groups.map(([group]) => group)));
    for (const [, choices] of groups) {
        expect(choices).toEqual(sorted(choices));
    }
    await page.keyboard.press('Escape');
    // Applicants A–Z, after "Use the text below".
    await field(page, 'Applicant').click();
    const [[, people]] = await listed();
    expect(people[0]).toBe('— Use the text below —');
    expect(people.slice(1)).toEqual(sorted(people.slice(1)));
    await page.keyboard.press('Escape');
    // No dropdown on the text box.
    await expect(page.getByRole('textbox', { name: 'Or skills / resume text' })).toBeVisible();
    await page.getByLabel('Or skills / resume text').click();
    await expect(page.getByRole('listbox')).toHaveCount(0);
});
