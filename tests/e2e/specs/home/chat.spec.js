const { test, expect } = require('@playwright/test');

// The Mentora Brain chatbot in the home page's support chat (index.php → api/v1/chat.php).
// An answer arrives as a few short messages, one after another.

const botSays = (chat, text) => expect(chat.locator('.support-message-bot', { hasText: text }).last()).toBeVisible();

async function openChat(page) {
    await page.goto('/index.php');
    await page.getByRole('button', { name: 'Open Mentora support' }).click();
    const chat = page.locator('#support-chat');
    await expect(chat).toBeVisible();
    await botSays(chat, 'What would you like to know?');
    return chat;
}

async function ask(chat, question) {
    await chat.getByLabel('Ask a support question').fill(question);
    await chat.getByRole('button', { name: 'Send support question' }).click();
}

test('opening the chat plays a welcome, once', async ({ page }) => {
    const chat = await openChat(page);
    await botSays(chat, /Good (morning|afternoon|evening)! Welcome to Mentora PH\./);
    await botSays(chat, 'I’m Mentora’s virtual assistant');
    await expect(chat.locator('.support-suggestions').last().getByRole('button')).toHaveCount(4);
    await ask(chat, 'How do I apply?');
    await botSays(chat, 'Applying takes a few minutes');
    // × only hides it: opening again keeps the conversation, without a second welcome.
    await chat.getByRole('button', { name: 'Close support information' }).click();
    await expect(chat).toBeHidden();
    await page.getByRole('button', { name: 'Open Mentora support' }).click();
    await expect(chat.locator('.support-message-bot', { hasText: 'Applying takes a few minutes' })).toBeVisible();
    await expect(chat.locator('.support-message-bot', { hasText: 'Welcome to Mentora PH' })).toHaveCount(1);
});

test('End chat says goodbye, closes the conversation, and a new chat starts fresh', async ({ page }) => {
    const chat = await openChat(page);
    await ask(chat, 'are you hiring?');
    await botSays(chat, 'You can apply any time');
    await chat.getByRole('button', { name: 'End chat' }).click();
    await botSays(chat, 'Thanks for chatting with Mentora!');
    await expect(chat.getByText('Chat ended')).toBeVisible();
    await expect(chat.getByLabel('Ask a support question')).toBeDisabled();
    await expect(chat.getByRole('button', { name: 'End chat' })).toBeHidden();
    await chat.getByRole('button', { name: 'Start a new chat' }).click();
    await botSays(chat, 'What would you like to know?');
    await expect(chat.locator('.support-message-user')).toHaveCount(0);
    await expect(chat.getByLabel('Ask a support question')).toBeEnabled();
});

test('saying goodbye ends the chat too', async ({ page }) => {
    const chat = await openChat(page);
    await ask(chat, 'ok thanks, bye');
    await botSays(chat, 'Thanks for stopping by!');
    await expect(chat.getByText('Chat ended')).toBeVisible();
    await expect(chat.getByRole('button', { name: 'Start a new chat' })).toBeVisible();
});

test('answers a typed question in short messages, with the steps as a list', async ({ page }) => {
    const chat = await openChat(page);
    await ask(chat, 'How does it work as a VA trainee?');
    await expect(chat.locator('.support-message-user').last()).toHaveText('How does it work as a VA trainee?');
    await botSays(chat, 'how it works as an Employee VA');
    await expect(chat.locator('.support-message-bot ol li', { hasText: 'Interview & offer' })).toBeVisible();
    await botSays(chat, 'Your workspace always shows which step you\'re on');
    // Intro, steps and closing are three separate messages.
    const intro = chat.locator('.support-message-bot', { hasText: 'how it works as an Employee VA' });
    await expect(intro).not.toContainText('Interview & offer');
});

test('understands casual questions like a person would ask them', async ({ page }) => {
    const chat = await openChat(page);
    await ask(chat, 'are you robot?');
    await botSays(chat, 'I\'m a chatbot, not a person');
    await ask(chat, 'hi, how do i aplly?');
    await botSays(chat, 'Applying takes a few minutes');
});

test('an unclear question gets "Did you mean" choices', async ({ page }) => {
    const chat = await openChat(page);
    await ask(chat, 'requirements');
    await botSays(chat, 'Did you mean one of these?');
    await chat.locator('.support-suggestions').last().getByRole('button', { name: 'Internship requirements' }).click();
    await expect(chat.locator('.support-message-bot ul li', { hasText: 'enrolled in a college or university' })).toBeVisible();
});

test('a suggested question can be clicked', async ({ page }) => {
    const chat = await openChat(page);
    await chat.getByRole('button', { name: 'How do I apply?' }).first().click();
    await botSays(chat, 'Applying takes a few minutes');
    await expect(chat.getByRole('link', { name: /Apply now/ })).toHaveAttribute('href', 'auth/signup.php');
});

test('an unknown question gets an honest answer and questions to try', async ({ page }) => {
    const chat = await openChat(page);
    await ask(chat, 'What is the best pizza?');
    await botSays(chat, 'I didn\'t quite catch that');
    await expect(chat.getByRole('link', { name: 'hello@mentora.ph' }).last()).toHaveAttribute('href', 'mailto:hello@mentora.ph');
    await expect(chat.locator('.support-suggestions').last().getByRole('button')).toHaveCount(3);
});

test('a question is shown as text, never run as HTML', async ({ page }) => {
    const chat = await openChat(page);
    await ask(chat, '<img src=x onerror="document.body.dataset.hacked=1">hello');
    await expect(chat.locator('.support-message-user').last()).toContainText('<img src=x');
    await expect(page.locator('body')).not.toHaveAttribute('data-hacked', '1');
});
