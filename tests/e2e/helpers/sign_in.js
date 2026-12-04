const { PASSWORD } = require('./accounts');

/** Fill in the sign-in form and submit it, the way a person would. */
async function signIn(page, login, password = PASSWORD) {
    await page.goto('/auth/signin.php');
    await page.getByLabel('Username or email').fill(login);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
}

/** True when the browser is on this page of the test site. */
const onPage = (path) => (url) => url.pathname === path;

module.exports = { signIn, onPage };
