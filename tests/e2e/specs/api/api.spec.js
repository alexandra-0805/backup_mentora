const { test, expect } = require('@playwright/test');
const { WORKING_ACCOUNTS } = require('../../helpers/accounts');
const { signIn, onPage } = require('../../helpers/sign_in');

const PRIVATE_PAGES = ['me', 'notifications', 'departments', 'summary'];
const api = (name) => `/api/v1/${name}.php`;

/** Sign in, then ask the API with the same browser's session: ask('me') -> { status, body, text, headers }. */
async function signedIn(page, username) {
    await signIn(page, username);
    await expect(page).toHaveURL(onPage(WORKING_ACCOUNTS.find((account) => account.username === username).home));
    return (name, query = '') => answer(page.request.get(api(name) + query));
}

/** Every answer must be JSON, must not be stored by the browser, and must not hold a password or its hash. */
async function answer(request) {
    const response = await request;
    const text = await response.text();
    expect(response.headers()['content-type']).toBe('application/json; charset=utf-8');
    expect(response.headers()['cache-control']).toContain('no-store');
    expect(text).not.toMatch(/password|\$2y\$/i);
    return { status: response.status(), text, body: JSON.parse(text), headers: response.headers() };
}

function expectError(result, status, code) {
    expect(result.status).toBe(status);
    expect(result.body).toEqual({ ok: false, error: { code, message: expect.any(String) } });
}

test.describe('without signing in', () => {
    test('status answers', async ({ request }) => {
        const result = await answer(request.get(api('status')));
        expect(result.status).toBe(200);
        expect(result.body).toEqual({ ok: true, data: { service: 'Mentora', api_version: 1 } });
    });

    for (const name of PRIVATE_PAGES) {
        test(`${name} asks you to sign in`, async ({ request }) => {
            expectError(await answer(request.get(api(name))), 401, 'not_signed_in');
        });
    }

    test('a made-up session cookie is refused', async ({ request }) => {
        const result = await answer(request.get(api('me'), { headers: { Cookie: 'PHPSESSID=abcdefghijklmnopqrstuvwxyz' } }));
        expectError(result, 401, 'not_signed_in');
    });
});

test.describe('who may use what', () => {
    const rules = [
        { username: 'test.admin', departments: 200, summary: 200 },
        { username: 'test.agent', departments: 200, summary: 403 },
        { username: 'test.intern', departments: 403, summary: 403 },
        { username: 'test.employee', departments: 403, summary: 403 },
    ];
    for (const { username, departments, summary } of rules) {
        test(username, async ({ page }) => {
            const ask = await signedIn(page, username);
            const allowed = { me: 200, notifications: 200, departments, summary };
            for (const [name, status] of Object.entries(allowed)) {
                const result = await ask(name);
                if (status === 403) {
                    expectError(result, 403, 'not_allowed');
                } else {
                    expect(result.status, name).toBe(200);
                    expect(result.body.ok, name).toBe(true);
                }
            }
        });
    }
});

test.describe('me', () => {
    test('gives an intern their own account, and only these fields', async ({ page }) => {
        const ask = await signedIn(page, 'test.intern');
        expect((await ask('me')).body.data).toEqual({
            id: expect.any(Number),
            code: expect.stringMatching(/^INT-\d+$/),
            username: 'test.intern',
            name: 'Ivy Intern',
            email: 'intern@mentora.test',
            role: 'applicant',
            pathway: 'internship',
        });
    });

    test('gives staff no pathway', async ({ page }) => {
        const ask = await signedIn(page, 'test.agent');
        expect((await ask('me')).body.data).toMatchObject({ username: 'test.agent', role: 'agent', pathway: null });
    });

    test('can’t be asked for someone else', async ({ page }) => {
        const ask = await signedIn(page, 'test.intern');
        expect((await ask('me', '?id=1&user_id=1&username=test.admin')).body.data.username).toBe('test.intern');
    });

    test('stops working after signing out', async ({ page }) => {
        const ask = await signedIn(page, 'test.agent');
        expect((await ask('me')).status).toBe(200);
        await page.locator('a.sidebar-signout').click();
        await expect(page).toHaveURL(onPage('/auth/signin.php'));
        expectError(await ask('me'), 401, 'not_signed_in');
    });
});

test.describe('notifications', () => {
    // The titles are in fixtures/seed.sql.
    const titles = (result) => result.body.data.items.map((item) => item.title);

    test('gives your own and the ones for everyone, never someone else’s', async ({ page }) => {
        const ask = await signedIn(page, 'test.agent');
        const result = await ask('notifications');
        expect(titles(result)).toContain('Only for the test agent');
        expect(titles(result)).toContain('For everyone: <b>é</b>');

        // test.intern sees the shared one, but not the agent's or the employee's.
        await page.context().clearCookies();
        const askAsIntern = await signedIn(page, 'test.intern');
        const other = await askAsIntern('notifications', '?user_id=2');
        expect(titles(other)).toContain('For everyone: <b>é</b>');
        expect(other.text).not.toContain('Only for the test agent');
        expect(other.text).not.toContain('Test notification');
    });

    test('come 20 per page, newest first, with none repeated', async ({ page }) => {
        const ask = await signedIn(page, 'test.employee');
        const first = (await ask('notifications')).body.data;
        const second = (await ask('notifications', '?page=2')).body.data;

        expect(first).toMatchObject({ page: 1, per_page: 20 });
        expect(first.items).toHaveLength(20);
        expect(first.total).toBeGreaterThanOrEqual(26); // 25 of their own + 1 for everyone
        expect(second.items).toHaveLength(Math.min(20, first.total - 20));

        const items = [...first.items, ...second.items];
        expect(new Set(items.map((item) => item.id)).size).toBe(items.length);
        const times = items.map((item) => item.created_at);
        expect(times).toEqual([...times].sort().reverse());
    });

    test('a page past the end is empty', async ({ page }) => {
        const ask = await signedIn(page, 'test.employee');
        expect((await ask('notifications', '?page=1000')).body.data.items).toEqual([]);
    });

    test('a wrong page number is refused', async ({ page }) => {
        const ask = await signedIn(page, 'test.employee');
        for (const bad of ['?page=0', '?page=-1', '?page=abc', '?page=', '?page[]=1', '?page=1%20OR%201=1', '?page=99999999999']) {
            expectError(await ask('notifications', bad), 400, 'bad_page');
        }
    });

    test('reading them doesn’t mark them as read', async ({ page }) => {
        const ask = await signedIn(page, 'test.agent');
        for (let i = 0; i < 2; i++) {
            const mine = (await ask('notifications')).body.data.items.find((item) => item.title === 'Only for the test agent');
            expect(mine.read).toBe(false);
        }
    });
});

test('departments come with their skills as a list', async ({ page }) => {
    const ask = await signedIn(page, 'test.agent');
    const departments = (await ask('departments')).body.data;
    expect(departments.length).toBeGreaterThan(0);
    for (const department of departments) {
        expect(Object.keys(department)).toEqual(['id', 'name', 'description', 'required_skills']);
        expect(Array.isArray(department.required_skills)).toBe(true);
    }
    expect(departments.find((department) => department.name === 'Arkiste').required_skills).toContain('PHP');
});

test('summary gives numbers only, no names or emails', async ({ page }) => {
    const ask = await signedIn(page, 'test.admin');
    const { body, text } = await ask('summary');
    const counts = { pending: expect.any(Number), approved: expect.any(Number), active: expect.any(Number), rejected: expect.any(Number), disabled: expect.any(Number) };
    expect(body.data).toEqual({
        people: { admins: counts, agents: counts, interns: counts, employee_vas: counts },
        departments: expect.any(Number),
    });
    expect(body.data.people.admins.active).toBeGreaterThanOrEqual(1);
    expect(body.data.people.employee_vas.disabled).toBeGreaterThanOrEqual(1);
    expect(text).not.toMatch(/@|Ivy|Ada|Eli/);
});

test.describe('safety', () => {
    for (const method of ['POST', 'PUT', 'PATCH', 'DELETE']) {
        test(`${method} is refused, even for an admin`, async ({ page }) => {
            await signedIn(page, 'test.admin');
            for (const name of ['status', ...PRIVATE_PAGES]) {
                const result = await answer(page.request.fetch(api(name), { method }));
                expectError(result, 405, 'method_not_allowed');
                expect(result.headers.allow).toBe('GET');
            }
        });
    }

    test('other websites aren’t allowed to read the answers', async ({ page }) => {
        await signedIn(page, 'test.admin');
        const result = await answer(page.request.get(api('me'), { headers: { Origin: 'https://other-site.test' } }));
        expect(Object.keys(result.headers).filter((name) => name.startsWith('access-control-'))).toEqual([]);
        expect(result.headers['x-content-type-options']).toBe('nosniff');
    });
});
