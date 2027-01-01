# Expense Manager

![Version](https://img.shields.io/badge/version-5.0.0-blue.svg)
![License](https://img.shields.io/badge/license-MIT-green.svg)
![PHP](https://img.shields.io/badge/PHP-8.1%2B-777BB4.svg)
![MariaDB](https://img.shields.io/badge/MariaDB-10.3%2B-003545.svg)

Expense Manager is a self-hosted finance tracker for families. It records spending, income, bank balances, credit cards, budgets, loans and net worth. It also has Islamic finance tools (Zakath, Sadaqa and interest purification) and optional open banking for UAE banks.

It is written in plain PHP with MariaDB and Bootstrap 5. There is no build step, and there are no Composer or npm packages to install.

**Contents:** [Screenshots](#screenshots) · [Features](#features) · [Requirements](#requirements) · [Installation](#installation) · [Upgrading](#upgrading) · [Configuration](#configuration) · [Scheduled jobs](#scheduled-jobs) · [Phone notifications](#phone-notifications) · [Open banking](#open-banking-lean) · [Zakath](#zakath) · [Balances and currencies](#balances-and-currencies) · [Roles](#roles-and-permissions) · [Security](#security) · [Backups](#backups-and-archiving) · [Project structure](#project-structure) · [Tests](#tests) · [Troubleshooting](#troubleshooting) · [Contributing](#contributing) · [Licence](#licence)

---

## Screenshots

All names and amounts are made up.

![Dashboard with the amount that is safe to spend, upcoming payments and budgets](docs/screenshots/dashboard.png)

| Dark mode | Expense list |
|---|---|
| ![Dashboard in dark mode](docs/screenshots/dashboard-dark.png) | ![Expense list of one month with filters and budgets](docs/screenshots/expenses.png) |

| Cards | Loans and instalments |
|---|---|
| ![Cards with statement dates, amounts due and utilisation](docs/screenshots/cards.png) | ![Loan with paid, remaining and overdue instalments](docs/screenshots/installments.png) |

| Family Split | Zakath |
|---|---|
| ![Who owes whom in the family](docs/screenshots/family-split.png) | ![Zakath due date, nisab and history](docs/screenshots/zakath.png) |

On a phone:

<p>
  <img src="docs/screenshots/phone-dashboard.png" width="30%" alt="Dashboard on a phone">
  <img src="docs/screenshots/phone-expenses.png" width="30%" alt="Expense list on a phone">
  <img src="docs/screenshots/phone-add.png" width="30%" alt="Short form for adding an expense on a phone">
</p>

---

## Features

### Expenses and income

- Add several expenses at once, with category, payment method, card, tags, fixed or variable type, and cashback.
- **Category suggestion:** the category is filled in from what your family used before for the same description or merchant. You can always change it.
- **Saved Spends:** keep a list of names you record often, each with its category.
- **Refunds:** record a full or part refund against an expense. Totals, budgets, cashback and the bank balance are corrected by the refunded amount.
- Income with recurring entries and a pay day.
- Bulk delete and bulk category change, filters, advanced search, CSV export and a printable monthly statement.

### Subscriptions and regular payments

- **Weekly, monthly, quarterly and yearly subscriptions**, with the next due date, paid or pending status, and the average cost per month.
- **Loans and instalments:** car loans, personal loans and card instalment plans, with a schedule, progress, overdue instalments and reminder emails. Paying an instalment creates a normal expense.
- Reminders (one-off, daily, weekly, monthly or yearly) and a calendar.

### Banks

- Several accounts per family, in AED or INR, with a dated balance history.
- Debit card spending, income and card payments move the right balance, and editing or deleting the entry reverses the change.
- **Transfers between your own accounts**, with an optional fee and different currencies. A transfer is not counted as income or spending.
- Monthly reconciliation that compares recorded balances with income and spending.
- Optional [open banking](#open-banking-lean) for UAE banks.

### Cards

- Statement and due dates, amount still due, utilisation, and expected against recorded cashback.
- Cashback rates and offers read from the bank's public card page, refreshed weekly.
- Suggestions when another of your cards would have earned more cashback.
- Record a card payment from a bank account, and **undo a card payment** to give the money back to that account.

### Budgets and goals

- Monthly budget per category, with a 50/30/20 needs and wants view.
- **Budget rollover:** the unused part of a budget can be carried into the next month. Overspending is not carried.
- Alerts when a category reaches a warning level (80% by default) or its limit (100% by default).
- Savings goals with target dates.

### Family

- Every family has its own separate data. Members can have edit or read-only access.
- **Family Split:** divide expenses equally or by custom amounts, see who owes whom, and record settlements.
- **Lending:** money lent to others, with **part repayments** and the remaining amount.

### Overview and reports

- **Dashboard** with balances, upcoming payments, budget status, a cash flow forecast and spending charts.
- Net worth with monthly snapshots, and year-on-year reports.
- Travel planner with trip costs and optional flight details, and an incentive tracker.
- Display in AED or INR, dark mode on every page, and a privacy mode that hides amounts, also in charts and confirmation messages.
- Layouts for phones, including a compact expense list and a short form for adding an expense.
- Installable as an app (PWA) on a phone or computer.
- **Notifications** by email and, if you set it up, on [phones and browsers](#phone-notifications).
- **Full backup** of your family's data as a ZIP file. See [Backups](#backups-and-archiving).

### Islamic finance

- **Zakath** calculator and history. See [Zakath](#zakath).
- **Sadaqa** records by category.
- **Interest** tracker that shows how much interest is still to be given away.

---

## Requirements

| | |
|---|---|
| PHP | 8.1 or newer |
| PHP extensions, required | `pdo_mysql`, `curl`, `mbstring`, `openssl` |
| PHP extensions, recommended | `dom` (card offers), `intl` (Hijri dates), `zip` (without it a backup is one JSON file) |
| Database | MariaDB 10.3 or newer. **MySQL is not supported**, because the migrations use `ADD COLUMN IF NOT EXISTS` |
| Web server | Apache or LiteSpeed with `.htaccess` enabled. See the note for other servers under [Security](#security) |
| Email | A working PHP `mail()` function |
| Scheduler | One daily cron job |
| Address | HTTPS. The app must run at the root of a domain or in a folder named `/expenses/`; other folder names are not supported |

Pages load Bootstrap, Font Awesome and Chart.js from jsDelivr. The server itself contacts these services:

| Service | Used for |
|---|---|
| `api.frankfurter.dev` | Exchange rates |
| `api.gold-api.com` or `api.metalpriceapi.com` | Gold and silver prices |
| The bank page you enter for a card | Card offers |
| Lean | Open banking, when configured |
| `api.aviationstack.com` | Flight details, when configured |
| The browser's push service | Phone notifications, when configured |

---

## Installation

### With the installer

1. Get the code and put it in your web root, or in a folder named `expenses` inside it:

   ```bash
   git clone https://github.com/basimibrahim-git/Expense-Manager.git expenses
   ```

2. Create an empty MariaDB database and a user with full rights on it. Use `utf8mb4`.
3. Make sure PHP can write to the app folder (for `.env`) and to `logs/`.
4. Open `https://your-domain/install/install.php`, or `https://your-domain/expenses/install/install.php`. The installer:
   - checks the PHP version, the extensions and the database version,
   - writes `.env`, including a random `CRON_SECRET`,
   - creates the tables and runs every dated file in `migrations/`,
   - creates your family and its first admin account.
5. Press **Go to Sign In** on the last page. This deletes the installer scripts. Then delete what is left of the `install/` folder.
6. Complete `.env` with at least `MAIL_FROM`. See [Configuration](#configuration).
7. Add the [cron job](#scheduled-jobs).

The installer refuses to run once `.env` exists. If an installation stopped halfway, delete `.env` and start again.

> **Sign-up is open.** Anyone who can reach `signup.php` can create a new, separate family on your server. If the site is only for your own family, block that page in your web server. For Apache, add this to `.htaccess`:
>
> ```apache
> <Files "signup.php">
>     Require all denied
> </Files>
> ```

### Manual setup

The base tables are defined in `install/install.php`, so a new database always needs the installer once. Everything else can be done by hand:

1. Run the installer on any machine that can reach the database. For example, on your own computer:

   ```bash
   php -S localhost:8000
   ```

   Open `http://localhost:8000/install/install.php` and enter the database details.
2. Upload the app without the `install/` folder.
3. Copy `.env.example` to `.env` on the server and fill it in. Set `APP_ENV=production` and the real `APP_URL`.

PHP's built-in server ignores `.htaccess`. Use it only on your own computer, never for a public site.

---

## Upgrading

1. **Back up the database**, for example with `mysqldump` or phpMyAdmin. The ZIP backup in the app cannot be restored automatically, so it is not enough here.
2. Run the files in `migrations/` that you have not run yet, in the order below, with phpMyAdmin (SQL tab) or the `mariadb` command line client. Every dated file is safe to run again.
3. Upload **all** application files. Do not overwrite `.env`, and do not upload `install/`.
4. Add new keys from `.env.example` to your `.env` if you want the features that use them.
5. Increase `APP_VERSION` in `.env` so browsers load the new CSS and JavaScript.

| Order | File | Adds |
|---|---|---|
| 1 | `2026_10_04_bugfix_release.sql` | Password resets, Sadaqa categories, balance links |
| 2 | `2026_10_05_feature_release.sql` | Open banking, Zakath settings, budget alerts, family split |
| 3 | `2026_10_06_expense_presets.sql` | Saved Spends |
| 4 | `2026_11_01_auth.sql` | Login and sign-up limits |
| 5 | `2026_11_01_balances.sql` | Removes balances of deleted banks |
| 6 | `2026_11_01_expenses.sql` | Exact reversal of currency conversions |
| 7 | `2027_01_01_bugfix_release.sql` | Revoked members, reminders at the end of a month |
| 8 | `2027_01_02_alerts_budgets.sql` | Phone notifications, budget rollover |
| 9 | `2027_01_02_expenses.sql` | Subscription billing cycles, refunds |
| 10 | `2027_01_02_loans.sql` | Instalment plans, part repayments |
| 11 | `2027_01_02_transfers.sql` | Bank transfers, undo of card payments |

Files 8 to 11 do not depend on each other. The two files without a date (`add_google_id_to_users.sql` and `reminder_email_log.sql`) belong to older versions. New installations do not need them.

**After upgrading to 5.0.0:** members whose access you revoked before this version become active again, because older versions did not record it. Open **Administration > Family Settings** and revoke them once more.

---

## Configuration

Settings are read from `.env` in the app folder. `.env.example` lists every key. Values may be quoted, and an unquoted value may be followed by ` # a comment`. A value cannot start or end with a quote character of its own.

| Key | Default | Purpose |
|---|---|---|
| `DB_HOST` | `localhost` | Database server |
| `DB_NAME`, `DB_USER`, `DB_PASS` | none | Database name and login |
| `APP_ENV` | `production` | `production` redirects every request to HTTPS. Use `development` for local HTTP |
| `APP_URL` | none | Public address, including `/expenses` if used. Needed for links in emails and for open banking |
| `APP_TIMEZONE` | `Asia/Dubai` | Any PHP time zone name |
| `APP_VERSION` | `1.0.0` | Added to CSS and JavaScript addresses. Increase it after an upgrade |
| `MAIL_FROM` | `noreply@expense-manager.local` | Sender address. Use one from your own domain |
| `MAIL_FROM_NAME` | `Expense Manager` | Sender name |
| `MAIL_RECIPIENTS` | none | Comma-separated addresses for reminders of a family that has no member with an email address |
| `CRON_SECRET` | none | Needed to start the cron job over HTTP |
| `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, `VAPID_SUBJECT` | none | [Phone notifications](#phone-notifications). The feature is off until all three are set |
| `LEAN_CLIENT_ID`, `LEAN_CLIENT_SECRET` | none | [Open banking](#open-banking-lean). The feature is off until both are set |
| `LEAN_APP_TOKEN` | `LEAN_CLIENT_ID` | App token for the bank connection window |
| `LEAN_ENV` | `sandbox` | `sandbox` or `production` |
| `LEAN_WEBHOOK_SECRET` | none | Checks that webhooks come from Lean. Webhooks are refused without it |
| `LEAN_API_BASE` | by environment | Different Lean API address |
| `ZAKATH_METALS_PROVIDER` | `gold-api` | `gold-api` (no key), `metalpriceapi` or `none` (manual prices only) |
| `ZAKATH_METALS_API_KEY` | none | Key for `metalpriceapi` |
| `AVIATIONSTACK_KEY` | none | Flight details in the travel planner. Without it you enter them yourself |

---

## Scheduled jobs

One daily job does everything:

```bash
0 9 * * * php /path/to/expenses/cron/reminder_emails.php >> /dev/null 2>&1
```

| Task | When it acts |
|---|---|
| Reminders | 7 and 3 days before, on the day, and 3 days after. Weekly and daily reminders send fewer emails |
| Monthly summary for family admins | On the 1st, or up to the 5th if a run was missed |
| Budget alerts | When a category passes its warning level or limit |
| Card payments | 5 days before, 1 day before and on the due date, while an amount is unpaid |
| Instalments | 3 days before the due date |
| Zakath | 30 days before, 7 days before and on the due date |
| Card offers | Cards that were last refreshed more than 7 days ago |
| Open banking | Balances and new transactions |
| Clean-up | Deletes activity log entries older than 90 days |

If your host cannot run PHP from cron, call the address with the secret in a header:

```bash
curl -fsS -H "X-Cron-Key: YOUR_CRON_SECRET" https://your-domain/expenses/cron/reminder_emails.php
```

`?key=YOUR_CRON_SECRET` also works, but it leaves the secret in server logs. The job writes its own log to `logs/cronlog.txt`.

---

## Phone notifications

Alerts can also appear on phones and computers through Web Push. This needs HTTPS and the `openssl` and `curl` extensions.

1. Create a key pair on the command line. The email address is a contact for the push services:

   ```bash
   php tools/generate_vapid.php you@example.com
   ```

2. Copy the three printed lines into `.env`. Keep the private key secret. New keys disconnect every device, so do this only once.
3. Each person opens **Notifications** in the app on each device and turns them on. On an iPhone or iPad, first add the app to the Home Screen.

The push message contains no text. The device fetches the alert from your server with the person's own session, so no family data passes through Google, Apple, Mozilla or Microsoft. A signed-out device shows only a general message. Email stays the main channel.

---

## Open banking (Lean)

This optional feature uses [Lean Technologies](https://www.leantech.me/) to read balances and transactions from UAE banks. It cannot move money.

1. Create an application in the Lean dashboard, starting with the sandbox, and put its credentials in `.env`.
2. Set `APP_URL`.
3. In the Lean dashboard, set the redirect address to `<APP_URL>/lean_return.php` and allow your site as a web origin.
4. Set the webhook address to `<APP_URL>/lean_webhook.php`, with the events `entity.created`, `entity.reconnected`, `entity.data.refresh.updated` and `consent.status.updated`. Put its secret in `LEAN_WEBHOOK_SECRET`.
5. A family admin opens **Open Banking**, connects a bank, and links each account to a bank in the app.

Balances of linked accounts are saved when they change. Transactions wait in **Bank Transactions** until you import or ignore them. The first sync covers up to 90 days. An imported transaction does not change the balance, because the synced balance already includes it. A bank connection must be renewed after a year at most, and the app sends an email when that is needed.

---

## Zakath

- **Nisab** is based on silver (default, 612.36 g) or gold (85 g). Each family can change the metal and the weight.
- **Prices** of gold and silver are fetched at most every 12 hours. If that fails, the app uses your manual price, or the last known price.
- **Wealth** is cash, gold and silver, investments and money lent to others, minus debts due within a year. Bank balances, net worth items and lending are filled in for you, and you can change every figure.
- **Amount due** is 2.5% of the whole net wealth when it reaches the nisab, otherwise nothing.
- **Due date** is one lunar year (hawl) after the start date in Zakath Settings. Hijri dates need the `intl` extension.

Scholars differ on several of these points. The calculator is a help, not a ruling. Please ask someone you trust about your own situation.

---

## Balances and currencies

- A bank's balance is its latest dated balance record. Each transaction that touches a bank adds a new record with the new balance, so the history stays visible.
- These entries change a bank balance: debit card spending, income with a bank selected, card payments from a bank, and transfers. Cash and credit card spending do not. Lending and repayments do not either.
- The app stores the exact amount it moved, in the bank's currency. Editing or deleting the entry reverses that amount, even if the exchange rate has changed since. Entries from before this was recorded use today's rate.
- An entry with an old date still changes today's balance. An entry with a future date changes the balance now.
- Expenses are stored in AED, with the original amount and currency next to it. Income keeps its own currency (AED or INR) and is converted for totals. Banks and loans use AED or INR.
- Exchange rates come from the European Central Bank through Frankfurter and are kept for 6 hours. The dirham is calculated from its fixed rate of 3.6725 to the US dollar. If no rate can be fetched, the last known rate is used.

---

## Roles and permissions

| Role | Can do |
|---|---|
| Member (`user`) | Everything in the family's data that their permission allows |
| Family admin (`family_admin`) | Also: manage members, connect banks, change Zakath and budget alert settings, download the backup, and see the security audit |
| Root admin (`root_admin`) | Also: see and manage every family on the server, and read and clear the error logs |

| Permission | Meaning |
|---|---|
| `edit` | Can add, change and delete entries |
| `read_only` | Can view and export, but not change anything. This also applies to admins |

Everyone who signs up becomes the admin of a new family. Family admins add members under **Administration > Family Settings**. Revoking a member signs them out and blocks sign-in, password reset and emails. Their entries are kept.

No page can create a root admin. If you need one, change the role in the database:

```sql
UPDATE users SET role = 'root_admin' WHERE email = 'you@example.com';
```

Root admins do not receive family alerts, so use a separate account for this.

---

## Security

- Each family sees only its own data. Ids sent by the browser are checked against the family on the server.
- Passwords are hashed with PHP's `password_hash()`. Password reset links work once, for 60 minutes, and only a hash of the link is stored.
- Sign-in is limited by email address and IP address. Sign-up and password reset are limited too.
- Forms carry CSRF tokens. Output is escaped, database queries use prepared statements, and a Content Security Policy allows scripts only with a per-request nonce, from the app itself or from jsDelivr.
- Sessions end after one hour without activity, and when the password changes or access is revoked. Session cookies are `HttpOnly`, `SameSite=Strict`, and `Secure` on HTTPS.
- A sign-in from a new IP address sends an email to the account owner.
- Changes are recorded in an activity log.
- Links in emails are built from `APP_URL` only, never from the request.

What you need to do:

- Serve the site over HTTPS and delete `install/` after setup.
- Check that `https://your-domain/.env` and `https://your-domain/logs/php_errors.log` are refused.
- **On nginx or another server without `.htaccess`**, add the same rules yourself: refuse dotfiles, `*.sql`, `*.log`, `*.md` and similar files, and the folders `src/`, `includes/`, `migrations/`, `logs/`, `tests/`, `tools/` and `cron/jobs/`. The bundled [.htaccess](.htaccess) is the reference.
- Bank and card details are stored in the database without extra encryption. Protect the database and its backups.

To report a vulnerability, see [SECURITY.md](SECURITY.md).

---

## Backups and archiving

**Settings > Backup** gives a family admin a ZIP file with one CSV file per table and a `data.json` file with the same rows. Passwords, tokens and connection ids are left out. Card pictures are not included.

- **There is no automatic restore.** The app cannot load this file back in. It is a copy for your own records.
- The file is not encrypted and holds private financial data. Store it safely.
- PHP's temporary folder must be outside the website, otherwise the backup is refused.

For a backup you can restore, use `mysqldump` or your host's database backup, and keep a copy of `.env`.

`php v3_archive_engine.php` is an optional command line script that moves entries older than two years, for all families, into archive tables. Archived entries no longer appear in the app. Back up the database first. If an archive table lacks a column that an upgrade added to the live table, the script stops and names it before it moves anything.

> **Archiving can change what a card or a family member owes.** A purchase from just before the cut-off date is moved, while a later payment or refund for it stays. Compare the amounts due before and after, and restore the database if they differ. Most families never need this script.

---

## Project structure

| Path | Contents |
|---|---|
| `*.php` | Pages, and the `*_actions.php` files that handle their forms |
| `admin/` | Root admin pages |
| `assets/` | CSS, JavaScript and icons. `assets/js/app.js` connects buttons through `data-*` attributes, because the security policy blocks inline handlers |
| `cron/` | The daily job and its parts in `cron/jobs/` |
| `docs/screenshots/` | Pictures for this README. They are not needed on a server |
| `includes/` | Header, sidebar and footer templates |
| `install/` | Web installer |
| `migrations/` | Database changes, by date |
| `src/Core/Bootstrap.php` | Loads `config.php` and requires a sign-in on every page that is not public |
| `src/Helpers/` | Shared logic, for example `BalanceHelper`, `CardCycleHelper`, `BudgetHelper`, `SubscriptionHelper`, `InstallmentHelper`, `TransferHelper`, `ZakathHelper`, `LeanSync`, `PushHelper` and `BackupHelper` |
| `tests/` | Command line tests |
| `tools/` | Command line tools, such as the notification key generator |
| `config.php`, `autoload.php` | Settings, session and class loading |
| `manifest.json`, `sw.js`, `offline.html` | Installable app, notifications and offline page |

---

## Tests

The tests are plain PHP scripts that check dates and calculations. They need no database server. Some of them use the `pdo_sqlite` extension.

```bash
for t in tests/*_test.php; do php "$t" || exit 1; done
```

GitHub Actions checks the syntax of every PHP file and runs these tests on each push and pull request to `main`. CodeQL scans the JavaScript. It does not support PHP.

---

## Troubleshooting

| Problem | What to check |
|---|---|
| "Service temporarily unavailable" on every page | Database settings in `.env`. The details are in the PHP error log |
| Endless redirects | The server does not tell PHP that the request used HTTPS, which is common behind a proxy. Let the proxy or web server set `HTTPS=on`, and keep `APP_ENV=production` |
| Redirected to HTTPS on a local computer | Set `APP_ENV=development` |
| Styles or links are broken | The app is in a folder with another name. Use the domain root or `/expenses/` |
| "Already Installed" before setup was finished | Delete `.env` and `install/.installed`, then open the installer again |
| A feature is missing, or a page says a migration is pending | Run the missing files from `migrations/` |
| No emails | `mail()` must work on the server, `MAIL_FROM` should be an address of your own domain, and `APP_URL` must be set. Also check the email switch in My Profile |
| No reminders | Look in `logs/cronlog.txt`. If it is missing, the cron job is not running |
| Cron answers "Forbidden" | `CRON_SECRET` is empty or different |
| Notifications page says it is not set up | All three `VAPID_*` keys, and `2027_01_02_alerts_budgets.sql` |
| Old design after an upgrade | Increase `APP_VERSION` and reload the page |

Errors are written to `logs/php_errors.log`, or to `.error.log` if `logs/` is not writable.

---

## Contributing

Bug reports and pull requests are welcome.

- Open an issue first for larger changes.
- **Never include real financial data**, names, email addresses, hosts, logs or `.env` values in an issue, screenshot, test or commit.
- Limit every query to the family (`tenant_id`), check the `read_only` permission before changes, verify the CSRF token on every POST, and escape output with `Html::e()`.
- Put database changes in a new dated file in `migrations/`. It must be safe to run twice, and the app should keep working until it has been run.
- Run the tests, and add one for new date or money calculations.
- Describe the change in [CHANGELOG.md](CHANGELOG.md).

---

## Licence

[MIT](LICENSE)
