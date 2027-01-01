# Changelog

Notable changes to Expense Manager, newest first. The repository has no release tags. Versions before 5.0.0 were put together from the commit history and the version number in the README, so they are less detailed.

## 5.0.0 (January 2027)

### Before you upgrade

- **PHP 8.1 or newer is required.**
- The database must be MariaDB. MySQL was listed as supported before, but the migrations never worked on it.
- Back up the database, then run these files in this order. They are safe to run again.
  1. `migrations/2027_01_01_bugfix_release.sql`
  2. `migrations/2027_01_02_alerts_budgets.sql`
  3. `migrations/2027_01_02_expenses.sql`
  4. `migrations/2027_01_02_loans.sql`
  5. `migrations/2027_01_02_transfers.sql`
- Coming from a version before November 2026? Run the older dated files first. The README has the full list.
- Upload all application files, then increase `APP_VERSION` in `.env`.
- Revoke former members again under **Administration > Family Settings**. Older versions did not record that they were revoked, so they count as active after the upgrade.
- For phone notifications, run `php tools/generate_vapid.php you@example.com` and add the three `VAPID_*` keys to `.env`.

### Added

- New dashboard: what is safe to spend, what is due in the next 10 days, budgets, and a 30-day bank forecast.
- Arrows for the previous and next month on the expense list.
- Transfers between your own bank accounts, with fees and different currencies.
- Undo of a card payment, which returns the money to the bank account.
- Weekly, quarterly and yearly subscriptions next to monthly ones.
- Loans and instalment plans, with a schedule and reminder emails.
- Refunds, in full or in part.
- Part repayments on money lent to others.
- Category suggestions based on what the family used before.
- Budget rollover: unused budget can be added to the next month.
- Phone and browser notifications (Web Push).
- Full backup of a family's data as a ZIP file. There is no automatic restore.
- Licence file, this changelog, and automatic syntax checks and tests on GitHub.

### Changed

- The menu is grouped, and shows the name "Expense Manager".
- Dark mode works on every page. Text has enough contrast in both themes.
- The expense list, its filters and the Add Expense form are shorter on phones.
- "Spent By" starts with the person who is signed in.
- Privacy mode also hides amounts in charts and confirmation messages.
- Pages use the full width of large screens.
- Buttons stay inside their cards on tablets and small laptops.
- Gold and silver prices: the daily job waits longer and tries once more. Card pages that keep refusing automatic visits are tried weekly instead of daily.
- The archive script stops when it would lose data of a new column.

### Fixed

- Error Logs are now limited to root admins, because they cover every family on the server.
- Revoked members can no longer get back in through a password reset, and no longer receive emails.
- Editing an entry without changing the money no longer moves the bank balance at today's exchange rate.
- Two balance changes at the same moment can no longer start from the same amount.
- Changing a bank's currency also converts the amounts that are needed to reverse old entries.
- Open banking: one manual entry no longer hides two bank transactions of the same amount, and accounts in other currencies than AED and INR are not counted as AED.
- Recurring reminders move to their next date even when an email failed or the cron job missed days, and keep their day at the end of a month.
- Weekly and daily reminders no longer send overlapping emails.
- One invalid email address no longer causes an email to be sent again to everyone.
- The monthly summary is sent up to the 5th when the run on the 1st was missed.
- Refused sign-in and password reset attempts no longer extend the waiting time.
- A card with an unpaid earlier statement is shown as overdue.
- Reports compare the current year with the same period of the year before.
- The budget page shows "n/a" instead of wrong percentages in a month without income.
- Flight status in the travel planner.

### Installer

- Works on a new database again: a migration statement that returns rows could stop the installation.
- Reads SQL files correctly when comments or texts contain a semicolon.
- Names the step that failed, and writes the exact error to the PHP error log.
- Checks the PHP version, the PHP extensions and the database version first.
- Accepts database passwords that contain a double quote.
- Keeps its session when the site runs on a port other than 80 or 443.
- Creates `CRON_SECRET`, and sets `APP_ENV` from the address you enter.
- Creates the archive tables last, so that they have all columns.
- The last button now really deletes the installer scripts.

## 4.0.0 (October and November 2026)

### Added

- Open banking for UAE banks through Lean, with review before import.
- Zakath with live gold and silver prices, nisab settings and lunar year due dates.
- Credit card cycles with due dates, utilisation and cashback, and due date reminders.
- Budget alerts, Family Split, and Saved Spends.
- Cashback rates and offers read from the bank's card page.
- Password reset by email, and password change in My Profile.
- Error Logs page.

### Changed

- The dashboard uses far fewer database queries.
- Banks and balances accept AED and INR only.
- The daily cron job runs separate feature jobs from `cron/jobs/`.

### Fixed

- Buttons and forms that the Content Security Policy had blocked.
- Monthly Sadaqa, interest and incentive pages.
- Exchange rates, including AED.
- Bank balances are reversed when an entry is edited or deleted.
- Credit card amounts due, interest totals, net worth and recurring dates at the end of a month.

### Security

- Logs and database dumps can no longer be downloaded from the web.
- Missing family checks on several records, stored and reflected XSS, and CSV formula injection.
- Every page that is not public now requires a sign-in centrally.
- Email links are built from `APP_URL` only. Sign-in and sign-up limits were tightened.

Migrations: `2026_10_04_bugfix_release.sql`, `2026_10_05_feature_release.sql`, `2026_10_06_expense_presets.sql` and the three `2026_11_01_*.sql` files.

## 3.1.0 (February to May 2026)

- Several security fixes.
- Classes moved to PSR-4 namespaces, with the app's own autoloader instead of Composer.
- Reminder emails from a daily cron job.
- Net worth page, activity log and exchange rate cache.

## 3.0.0 (2026-02-21)

- Separate data for each family, read-only members, sign-up and administration of families.
- Installation wizard.
- Budgets, advanced reports, security audit, and display in AED or INR.
- Bulk actions and CSV export.

## 2.0.0 (2026-01-24)

- First published version: expenses, income, banks, cards, Zakath, Sadaqa, interest, lending, incentives and reminders.
- Interest payments, the configurable time zone and the collapsible sidebar followed on 2026-01-31.
