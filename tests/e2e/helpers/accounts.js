// The fake accounts in fixtures/seed.sql.
const PASSWORD = 'Test-Only-2026!';

// Accounts that can sign in, and the page each one should land on.
const WORKING_ACCOUNTS = [
    { who: 'HR admin', username: 'test.admin', home: '/admin/dashboard.php' },
    { who: 'agent', username: 'test.agent', home: '/agent/dashboard.php' },
    { who: 'intern', username: 'test.intern', home: '/applicant/intern/overview.php' },
    { who: 'Employee VA', username: 'test.employee', home: '/applicant/employee/overview.php' },
    { who: 'intern with no form yet', username: 'test.newintern', home: '/applicant/intern/form.php' },
    { who: 'Employee VA with no form yet', username: 'test.newemployee', home: '/applicant/employee/form.php' },
];

module.exports = { PASSWORD, WORKING_ACCOUNTS };
