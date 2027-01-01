# Security Policy

## Supported versions

Only the latest release receives security fixes.

| Version | Supported |
| ------- | --------- |
| 5.0.x   | Yes       |
| < 5.0   | No        |

## Reporting a vulnerability

**Do not describe the vulnerability in a public issue, pull request or discussion.**

1. Open the **Security** tab of this repository and choose **Report a vulnerability**. Only the maintainer can see the report.
2. If that button is not available, open a public issue that says only that you have a security report and need a private contact. Do not include any details.

Please include:

- the version or commit,
- the steps to reproduce the problem,
- what an attacker could do with it.

Use made-up data. Never send real financial data, passwords, `.env` files or logs.

## What to expect

- An acknowledgement within 48 hours.
- Regular updates while the problem is investigated and fixed.
- A public note once the fix is available, with credit to you if you want it.

## Running the app safely

- Serve the app over HTTPS only, and keep PHP and MariaDB up to date.
- Delete the `install/` folder after setup.
- Keep `.env` out of version control and out of reach of the web. The bundled `.htaccess` blocks it on Apache and LiteSpeed. Other web servers need their own rules.
- Use a database user that has rights on this database only.
- Block `signup.php` if nobody else should create a family on your server.
- Treat database dumps and the ZIP files from the Backup page as private. They are not encrypted.
- If a secret may have leaked, replace it: `DB_PASS`, `CRON_SECRET`, `LEAN_CLIENT_SECRET`, `LEAN_WEBHOOK_SECRET`, `VAPID_PRIVATE_KEY` and the other API keys.

The security features of the app are described in the [README](README.md#security).
