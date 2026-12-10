# Laboratory Equipment Reservation System

A web app for booking laboratory equipment. Students and researchers browse the catalog, pick a time on an availability calendar and send a request. A lab admin approves or rejects it. Admins also manage user accounts and equipment, and see utilization reports.

Built with plain PHP 8.2 and MySQL/MariaDB, served by XAMPP. There is no framework, Composer or build step.

## Setup

1. Start XAMPP (Apache and MySQL):

   ```bash
   sudo /Applications/XAMPP/xamppfiles/xampp start
   ```

2. Create the database and load the sample data:

   ```bash
   /Applications/XAMPP/xamppfiles/bin/mysql -u root < database/schema.sql
   /Applications/XAMPP/xamppfiles/bin/mysql -u root < database/seed.sql
   ```

   To update an existing database instead, apply the numbered files in `database/migrations/` that it doesn't have yet.

3. Open <http://localhost/lab_management/>. It redirects to `public/`, the login page.

The seed creates three accounts: `admin`, `researcher1` and `student1`. The admin must choose a new password at first sign-in.

The app connects as `root` with no password, XAMPP's default. To use other credentials, create `config/db.local.php` (git-ignored) and `define()` any of `DB_HOST`, `DB_NAME`, `DB_USER` or `DB_PASS` in it.

## Running the tests

The tests use [PHPUnit](https://phpunit.de) 11.5. It's a single file kept in the git-ignored `tools/` folder, so download it once:

```bash
mkdir -p tools && curl -fsSL -o tools/phpunit.phar https://phar.phpunit.de/phpunit-11.5.58.phar
```

Then run every test from the project folder. MySQL must be running.

```bash
/Applications/XAMPP/xamppfiles/bin/php tools/phpunit.phar --testdox
```

Add `--testsuite Unit` or `--testsuite Integration` to run one suite. To run part of a suite, use `--filter`:

- a unit case by its ID, such as `--filter UT-05`
- integration tests by class or method name, such as `--filter BookingTest` or `--filter testBookFreeSlot`. Their IDs (IT-01 to IT-30) are only labels, so `--filter IT-09` matches nothing.

- **Unit tests** (`tests/Unit/`, UT-01 to UT-53) check the validation rules in `src/includes/validation.php` directly: field formats and lengths, booking times, the per-role booking limit, and password rules. They don't need the database or a web server.
- **Integration tests** (`tests/Integration/`, IT-01 to IT-30) use the app the way a browser does: they sign in, post the real forms and check both the message the page shows and what was saved. They cover signing in, booking, cancelling, approvals, and the user and equipment management pages.

The integration tests never touch the `lab_management` database or Apache. They build a throwaway `lab_management_test` database from `database/schema.sql` and `seed.sql` before each test, run the app on PHP's built-in web server at `127.0.0.1:8765`, and drop the database at the end. Set `LAB_TEST_PORT` if that port is taken, or `LAB_MYSQL_BIN` if the `mysql` client is somewhere else.

Each run writes the test cases, with their input, expected result, actual result and pass/fail, to `tests/results/test-cases.md`. A partial run lists only its own cases, so run the whole suite before committing that file.

## Directory structure

```
lab_management/
├── config/
│   └── db.php              # PDO database connection and app timezone
├── database/
│   ├── schema.sql          # Table definitions and constraints
│   ├── seed.sql            # Sample users, equipment and reservations
│   └── migrations/         # Numbered updates for existing databases
├── public/                 # The only folder the web server serves
│   ├── index.php           # Login page
│   ├── dashboard.php       # Student/Researcher: catalog, calendar and request history
│   ├── admin_dashboard.php # Admin: user accounts and reports
│   ├── admin_equipment.php # Admin: equipment catalog
│   ├── admin_approvals.php # Admin: approval queue
│   ├── change_password.php
│   ├── availability.php    # JSON bookings for the availability calendar
│   ├── logout.php
│   └── process_*.php       # Form targets: each one loads its handler from src/controllers/
├── src/
│   ├── auth/
│   │   └── session.php     # Session timeout and sign-in guards
│   ├── controllers/        # Login, password, user, equipment, booking, cancel and approval handlers
│   └── includes/
│       └── validation.php  # Form validation rules shared by the handlers and the unit tests
├── tests/
│   ├── Unit/               # Validation rules, tested directly
│   ├── Integration/        # Whole requests against a throwaway database and a test web server
│   └── results/
│       └── test-cases.md   # Test-case table written by the last run
├── tools/                  # phpunit.phar (git-ignored, see "Running the tests")
├── phpunit.xml             # Test suites and settings
├── .htaccess               # Sends the app's address to public/ and refuses everything outside it
├── .gitignore
└── README.md
```
